<?php
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/Fun_Phases.inc.php');

CheckTourSession(true);
$PAGE_TITLE= "Prints Helper";

// ── Données tournoi pour les feuilles de marque ───────────────────────────────
$_tourRow = null;
$_rs = safe_r_sql('SELECT ToNumDist, ToType FROM Tournament WHERE ToId=' . StrSafe_DB($_SESSION['TourId']));
if (safe_num_rows($_rs) == 1) {
	$_tourRow = safe_fetch($_rs);
	safe_free_result($_rs);
}
$_numDist  = $_tourRow ? intval($_tourRow->ToNumDist) : 1;
// ToType=3 : TAE 70m/50m - 2 distances → afficher les liens spécifiques TAEDI/TAEDN
$_isTae    = $_tourRow ? (intval($_tourRow->ToType) === 3) : false;

// ── ClIds TAE : groupés par type (TAEDI = last char F/H, TAEDN = last char W/M) ──
// Les divisions = armes (CL/CO/BB…), le genre est encodé dans les Classes (S1F, U18H, S2W, S1M…)
// $_taeClsIds['TAEDI'] = ClIds se terminant par F ou H
// $_taeClsIds['TAEDN'] = ClIds se terminant par W ou M
$_taeClsIds = array('TAEDI' => array(), 'TAEDN' => array());
if ($_isTae) {
	$_taeRs = safe_r_sql(
		"SELECT ClId FROM Classes"
		. ' WHERE ClTournament=' . StrSafe_DB($_SESSION['TourId'])
		. " AND ClAthlete=1"
		. " AND (ClId LIKE '%F' OR ClId LIKE '%H' OR ClId LIKE '%W' OR ClId LIKE '%M')"
		. " ORDER BY ClId"
	);
	while ($_tRow = safe_fetch($_taeRs)) {
		$_lc = strtoupper(substr(trim($_tRow->ClId), -1));
		if ($_lc === 'F' || $_lc === 'H') $_taeClsIds['TAEDI'][] = $_tRow->ClId;
		else                               $_taeClsIds['TAEDN'][] = $_tRow->ClId;
	}
	safe_free_result($_taeRs);
}

$_sessions = GetSessions('Q');

// ── Mode ISK-NG ──────────────────────────────────────────────────────────────
$_iskMode     = getModuleParameter('ISK-NG', 'Mode', '');
$_iskIsNgLite = ($_iskMode === 'ng-lite');

/**
 * Codes d'épreuve dans l'ordre d'ianseo (ordre des épreuves = EvProgr), puis par code.
 * $progr : EvCode => EvProgr
 */
function _prnEventOrder($progr) {
	$codes = array_map('strval', array_keys($progr));
	usort($codes, function($a, $b) use ($progr) {
		return ($progr[$a] - $progr[$b]) ?: strcmp($a, $b);
	});
	return $codes;
}

// ── Données pour le tableau des feuilles de marque des finales ───────────────
// Filtres venant des checkboxes
$_fscOnlyToday  = !empty($_GET['fsc_today']);
$_fscUnfinished = !empty($_GET['fsc_unfinished']);
$_fscFilled     = !empty($_GET['fsc_filled']);

// Date du jour pour le filtre OnlyToday
$_fscToday = date('Y-m-d');

// Colonnes = sessions planifiées du programme (FinSchedule), triées par date/heure
// Lignes   = épreuves individuelles, dans l'ordre d'ianseo (EvProgr) — chaque cellule a sa propre phase
$_fscWhere = 'FSTournament=' . StrSafe_DB($_SESSION['TourId']) . ' AND FSScheduledDate>0';
if ($_fscOnlyToday)  $_fscWhere .= ' AND FSScheduledDate=\'' . $_fscToday . '\'';
if ($_fscUnfinished) $_fscWhere .=
	' AND (FSEvent, FSMatchNo) IN ('
	. ' SELECT f1.FinEvent, f1.FinMatchNo FROM Finals f1'
	. ' INNER JOIN Finals f2 ON f2.FinEvent=f1.FinEvent AND f2.FinMatchNo=f1.FinMatchNo+1 AND f2.FinTournament=f1.FinTournament'
	. ' INNER JOIN Events ON EvTournament=f1.FinTournament AND EvCode=f1.FinEvent AND EvTeamEvent=0'
	. ' INNER JOIN Grids ON GrMatchNo=f1.FinMatchNo'
	. ' WHERE f1.FinTournament=' . StrSafe_DB($_SESSION['TourId'])
	. '   AND f1.FinMatchNo%2=0'
	. '   AND ((GREATEST(f1.FinAthlete,f2.FinAthlete)=0 AND GrPhase<=EvFinalFirstPhase)'
	. '     OR (GREATEST(f1.FinWinLose,f2.FinWinLose,f1.FinTie,f2.FinTie)=0 AND GREATEST(f1.FinAthlete,f2.FinAthlete)>0))'
	. ')';

$_fscQuery = 'SELECT'
	. ' CONCAT(\'I\', DATE_FORMAT(FSScheduledDate,\'%Y-%m-%d\'), DATE_FORMAT(FSScheduledTime,\'%H:%i:%s\')) AS SessionKey,'
	. ' CONCAT(DATE_FORMAT(FSScheduledDate,\'%e %b \'), DATE_FORMAT(FSScheduledTime,\'%H:%i\')) AS SessionLabel,'
	. ' CONCAT(FSScheduledDate, \' \', FSScheduledTime) AS dtOrder,'
	. ' FSEvent AS Event,'
	. ' MAX(EvProgr) AS EvProgr,'
	. ' MAX(EvFinalFirstPhase) AS FirstPhase,'
	. ' GrPhase AS Phase,'
	. ' MAX(IF(f1.FinAthlete=0,0,1)) AS Printable,'
	. ' CASE WHEN MAX(IF(f1.FinAthlete=0,0,1))=0 THEN \'waiting\''
	. '      WHEN MAX(IF(GREATEST(f1.FinWinLose,COALESCE(f2.FinWinLose,0),f1.FinTie,COALESCE(f2.FinTie,0))=0,1,0))=0 THEN \'done\''
	. '      ELSE \'ongoing\' END AS Status'
	. ' FROM FinSchedule'
	. ' INNER JOIN Finals AS f1 ON f1.FinEvent=FSEvent AND f1.FinMatchNo=FSMatchNo AND f1.FinTournament=FSTournament AND (FSTeamEvent=0 OR FSTeamEvent IS NULL)'
	. ' LEFT JOIN Finals AS f2 ON f2.FinEvent=FSEvent AND f2.FinMatchNo=FSMatchNo^1 AND f2.FinTournament=FSTournament'
	. ' INNER JOIN Grids ON GrMatchNo=f1.FinMatchNo'
	. ' INNER JOIN Events ON EvCode=FSEvent AND EvTournament=FSTournament AND EvTeamEvent=0'
	. ' WHERE ' . $_fscWhere
	. ' GROUP BY SessionKey, FSEvent, GrPhase'
	. ' ORDER BY dtOrder ASC, FSEvent ASC';
$_fscRs = safe_r_sql($_fscQuery);

// $_fscSessions[SessionKey] = ['label'=>..., 'dtOrder'=>..., 'cells'=>[EvCode => ['phases'=>[], 'printable'=>bool]]]
$_fscSessions = array();
$_fscEvProgr  = array(); // EvCode => EvProgr, pour l'ordre des lignes
while ($_fscRow = safe_fetch($_fscRs)) {
	$_sk = $_fscRow->SessionKey;
	if (!isset($_fscSessions[$_sk])) {
		$_fscSessions[$_sk] = array(
			'label'  => $_fscRow->SessionLabel,
			'dtOrder'=> $_fscRow->dtOrder,
			'cells'  => array(),
		);
	}
	$_ev = $_fscRow->Event;
	$_fscEvProgr[$_ev] = intval($_fscRow->EvProgr);
	if (!isset($_fscSessions[$_sk]['cells'][$_ev])) {
		$_fscSessions[$_sk]['cells'][$_ev] = array(
			'first'     => intval($_fscRow->FirstPhase),
			'phases'    => array(),
			'printable' => false,
			'statuses'  => array(),
		);
	}
	$_fscSessions[$_sk]['cells'][$_ev]['phases'][]    = intval($_fscRow->Phase);
	$_fscSessions[$_sk]['cells'][$_ev]['statuses'][]  = $_fscRow->Status;
	// Printable = true dès qu'au moins un match de cette cellule a un athlète
	if ($_fscRow->Printable) $_fscSessions[$_sk]['cells'][$_ev]['printable'] = true;
}

// Toutes les épreuves présentes dans au moins une session, dans l'ordre d'ianseo
$_fscAllEvents = _prnEventOrder($_fscEvProgr);

// Printable global par session + statut visuel de chaque cellule et de la session
foreach ($_fscSessions as $_sk => $_s) {
	$_fscSessions[$_sk]['printable'] = false;
	$_fscSessions[$_sk]['status']    = 'done';
	foreach ($_s['cells'] as $_cev => $_cell) {
		if ($_cell['printable']) $_fscSessions[$_sk]['printable'] = true;
		// Statut de la cellule = le pire statut parmi ses phases
		$_cst = 'done';
		foreach ($_cell['statuses'] as $_st) {
			if ($_st === 'waiting') { $_cst = 'waiting'; break; }
			if ($_st === 'ongoing') $_cst = 'ongoing';
		}
		$_fscSessions[$_sk]['cells'][$_cev]['status'] = $_cst;
		// Statut session = le pire parmi les cellules
		if ($_fscSessions[$_sk]['status'] !== 'waiting') {
			if ($_cst === 'waiting') $_fscSessions[$_sk]['status'] = 'waiting';
			elseif ($_cst === 'ongoing') $_fscSessions[$_sk]['status'] = 'ongoing';
		}
	}
}

$_fscQRParam     = ($_iskIsNgLite && !$_fscFilled) ? '&amp;QRCode[]=ISK-NG' : '';
$_fscFilledParam = $_fscFilled ? '&amp;ScoreFilled=1' : '';

// ── Données pour le tableau des feuilles de marque des finales PAR ÉQUIPE ────
$_fstOnlyToday  = !empty($_GET['fst_today']);
$_fstUnfinished = !empty($_GET['fst_unfinished']);
$_fstFilled     = !empty($_GET['fst_filled']);

$_fstToday = date('Y-m-d');

$_fstWhere = 'FSTournament=' . StrSafe_DB($_SESSION['TourId']) . ' AND FSScheduledDate>0 AND FSTeamEvent!=0';
if ($_fstOnlyToday)  $_fstWhere .= ' AND FSScheduledDate=\'' . $_fstToday . '\'';
if ($_fstUnfinished) $_fstWhere .=
	' AND (FSEvent, FSMatchNo) IN ('
	. ' SELECT f1.TfEvent, f1.TfMatchNo FROM TeamFinals f1'
	. ' INNER JOIN TeamFinals f2 ON f2.TfEvent=f1.TfEvent AND f2.TfMatchNo=f1.TfMatchNo+1 AND f2.TfTournament=f1.TfTournament'
	. ' INNER JOIN Events ON EvTournament=f1.TfTournament AND EvCode=f1.TfEvent AND EvTeamEvent!=0'
	. ' INNER JOIN Grids ON GrMatchNo=f1.TfMatchNo'
	. ' WHERE f1.TfTournament=' . StrSafe_DB($_SESSION['TourId'])
	. '   AND f1.TfMatchNo%2=0'
	. '   AND ((GREATEST(f1.TfTeam,f2.TfTeam)=0 AND GrPhase<=EvFinalFirstPhase)'
	. '     OR (GREATEST(f1.TfWinLose,f2.TfWinLose,f1.TfTie,f2.TfTie)=0 AND GREATEST(f1.TfTeam,f2.TfTeam)>0))'
	. ')';

$_fstQuery = 'SELECT'
	. ' CONCAT(\'T\', DATE_FORMAT(FSScheduledDate,\'%Y-%m-%d\'), DATE_FORMAT(FSScheduledTime,\'%H:%i:%s\')) AS SessionKey,'
	. ' CONCAT(DATE_FORMAT(FSScheduledDate,\'%e %b \'), DATE_FORMAT(FSScheduledTime,\'%H:%i\')) AS SessionLabel,'
	. ' CONCAT(FSScheduledDate, \' \', FSScheduledTime) AS dtOrder,'
	. ' FSEvent AS Event,'
	. ' MAX(EvProgr) AS EvProgr,'
	. ' MAX(EvFinalFirstPhase) AS FirstPhase,'
	. ' GrPhase AS Phase,'
	. ' MAX(IF(tf1.TfTeam=0,0,1)) AS Printable,'
	. ' CASE WHEN MAX(IF(tf1.TfTeam=0,0,1))=0 THEN \'waiting\''
	. '      WHEN MAX(IF(GREATEST(tf1.TfWinLose,COALESCE(tf2.TfWinLose,0),tf1.TfTie,COALESCE(tf2.TfTie,0))=0,1,0))=0 THEN \'done\''
	. '      ELSE \'ongoing\' END AS Status'
	. ' FROM FinSchedule'
	. ' INNER JOIN TeamFinals AS tf1 ON tf1.TfEvent=FSEvent AND tf1.TfMatchNo=FSMatchNo AND tf1.TfTournament=FSTournament AND FSTeamEvent!=0'
	. ' LEFT JOIN TeamFinals AS tf2 ON tf2.TfEvent=FSEvent AND tf2.TfMatchNo=FSMatchNo^1 AND tf2.TfTournament=FSTournament'
	. ' INNER JOIN Grids ON GrMatchNo=tf1.TfMatchNo'
	. ' INNER JOIN Events ON EvCode=FSEvent AND EvTournament=FSTournament AND EvTeamEvent!=0'
	. ' WHERE ' . $_fstWhere
	. ' GROUP BY SessionKey, FSEvent, GrPhase'
	. ' ORDER BY dtOrder ASC, FSEvent ASC';
$_fstRs = safe_r_sql($_fstQuery);

$_fstSessions = array();
$_fstEvProgr  = array(); // EvCode => EvProgr, pour l'ordre des lignes
while ($_fstRow = safe_fetch($_fstRs)) {
	$_sk = $_fstRow->SessionKey;
	if (!isset($_fstSessions[$_sk])) {
		$_fstSessions[$_sk] = array(
			'label'  => $_fstRow->SessionLabel,
			'dtOrder'=> $_fstRow->dtOrder,
			'cells'  => array(),
		);
	}
	$_ev = $_fstRow->Event;
	$_fstEvProgr[$_ev] = intval($_fstRow->EvProgr);
	if (!isset($_fstSessions[$_sk]['cells'][$_ev])) {
		$_fstSessions[$_sk]['cells'][$_ev] = array(
			'first'     => intval($_fstRow->FirstPhase),
			'phases'    => array(),
			'printable' => false,
			'statuses'  => array(),
		);
	}
	$_fstSessions[$_sk]['cells'][$_ev]['phases'][]   = intval($_fstRow->Phase);
	$_fstSessions[$_sk]['cells'][$_ev]['statuses'][] = $_fstRow->Status;
	if ($_fstRow->Printable) $_fstSessions[$_sk]['cells'][$_ev]['printable'] = true;
}

$_fstAllEvents = _prnEventOrder($_fstEvProgr);

foreach ($_fstSessions as $_sk => $_s) {
	$_fstSessions[$_sk]['printable'] = false;
	$_fstSessions[$_sk]['status']    = 'done';
	foreach ($_s['cells'] as $_cev => $_cell) {
		if ($_cell['printable']) $_fstSessions[$_sk]['printable'] = true;
		$_cst = 'done';
		foreach ($_cell['statuses'] as $_st) {
			if ($_st === 'waiting') { $_cst = 'waiting'; break; }
			if ($_st === 'ongoing') $_cst = 'ongoing';
		}
		$_fstSessions[$_sk]['cells'][$_cev]['status'] = $_cst;
		if ($_fstSessions[$_sk]['status'] !== 'waiting') {
			if ($_cst === 'waiting') $_fstSessions[$_sk]['status'] = 'waiting';
			elseif ($_cst === 'ongoing') $_fstSessions[$_sk]['status'] = 'ongoing';
		}
	}
}

$_fstFilledParam = $_fstFilled ? '&amp;ScoreFilled=1' : '';
$_fstQRParam     = ($_iskIsNgLite && !$_fstFilled) ? '&amp;QRCode[]=ISK-NG' : '';

// ── Données pour « Résultats Finales » ─────────────────────────────────────────
// Seules les épreuves principales (sans épreuve parente) sont listées. Le PDF
// PrnBracketFull.php gère tout le reste : poules Round Robin s'il y en a, puis
// le tableau complet avec toutes les sous-épreuves de classement.
$_resRoots  = array(0 => array(), 1 => array());
$_resEvents = array(0 => array(), 1 => array());
$_resRs = safe_r_sql(
	'SELECT EvCode, EvEventName, EvTeamEvent, EvCodeParent'
	. ' FROM Events'
	. ' WHERE EvTournament=' . StrSafe_DB($_SESSION['TourId'])
	. '   AND (EvFinalFirstPhase!=0 OR EvElimType=5)'
	. ' ORDER BY EvProgr, EvCode'
);
while ($_resRow = safe_fetch($_resRs)) {
	$_resEvents[$_resRow->EvTeamEvent ? 1 : 0][$_resRow->EvCode] = $_resRow;
}
safe_free_result($_resRs);
foreach ($_resEvents as $_resTeam => $_resList) {
	foreach ($_resList as $_resCode => $_resEv) {
		$_resParent = (string)$_resEv->EvCodeParent;
		if ($_resParent === '' || $_resParent === (string)$_resCode || !isset($_resList[$_resParent])) {
			$_resRoots[$_resTeam][$_resCode] = $_resEv;
		}
	}
	// Parentés en boucle (données incohérentes) : tout afficher plutôt que rien
	if (!$_resRoots[$_resTeam] && $_resList) $_resRoots[$_resTeam] = $_resList;
}

// ── Données pour les Poules (Round Robin) : feuilles de marque et tableaux croisés ──
// Filtres : rri_* (individuels) et rrt_* (équipes), comme fsc_* / fst_* pour les finales
require_once(__DIR__ . '/PrnPoolGrid.inc.php');
$_rrFilters = array();
$_rrGrids   = array();
$_rrEvents  = array();
$_rrQr      = pg_qrApis(); // QR code ISK : API disponibles + coché par défaut (comme l'écran ianseo)
$_rrPoolsFirst = array(); // true : les poules s'affichent avant les finales (ordre du programme)
foreach (array(0 => 'rri', 1 => 'rrt') as $_rrTeam => $_rrSec) {
	$_rrFilters[$_rrTeam] = array(
		'today'      => !empty($_GET[$_rrSec . '_today']),
		'unfinished' => !empty($_GET[$_rrSec . '_unfinished']),
		'filled'     => !empty($_GET[$_rrSec . '_filled']),
		'qr'         => pg_qrChecked($_rrSec, $_rrQr),
		'qrApis'     => $_rrQr['apis'],
	);
	$_rrEvents[$_rrTeam] = pg_poolEvents($_SESSION['TourId'], $_rrTeam);
	$_rrRows = $_rrEvents[$_rrTeam] ? pg_fetchMatchRows($_SESSION['TourId'], $_rrTeam) : array();
	$_rrGrids[$_rrTeam]  = $_rrEvents[$_rrTeam]
		? pg_buildScoreGrid($_rrRows, array(
			'today'      => $_rrFilters[$_rrTeam]['today'] ? date('Y-m-d') : '',
			'unfinished' => $_rrFilters[$_rrTeam]['unfinished'],
		))
		: array('rows' => array(), 'rounds' => array(), 'cells' => array(), 'events' => array());

	// Ordre du programme : les poules passent avant les finales si leur premier match
	// commence avant (ou en même temps que) le premier match de finale. Sans horaire
	// d'un côté ou de l'autre, poules d'abord (elles précèdent les finales dans ianseo).
	$_rrPoolsFirst[$_rrTeam] = true;
	if ($_rrRows) {
		$_rrFirst = '';
		foreach ($_rrRows as $_r) {
			$_d = substr((string)$_r->SchDate, 0, 10);
			if ($_d === '' || $_d === '0000-00-00') continue;
			$_dt = $_d . ' ' . substr((string)$_r->SchTime, 0, 8);
			if ($_rrFirst === '' || $_dt < $_rrFirst) $_rrFirst = $_dt;
		}
		$_q = safe_r_sql("SELECT MIN(CONCAT(FSScheduledDate, ' ', FSScheduledTime)) AS First FROM FinSchedule"
			. ' WHERE FSTournament=' . StrSafe_DB($_SESSION['TourId']) . ' AND FSScheduledDate>0'
			. ' AND IFNULL(FSTeamEvent,0)' . ($_rrTeam ? '!=0' : '=0'));
		$_finFirst = ($_r = safe_fetch($_q)) ? (string)$_r->First : '';
		safe_free_result($_q);
		if ($_rrFirst !== '' && $_finFirst !== '' && $_finFirst < $_rrFirst) $_rrPoolsFirst[$_rrTeam] = false;
	}
}

/**
 * Liste « Résultats Finales » sur une seule ligne, comme les autres sections :
 * « Toutes les épreuves », puis un lien par épreuve principale (nom complet en
 * info-bulle). Le PDF contient Round Robin, tableau complet et sous-épreuves.
 */
function _prnResList($roots, $team, $pdfImg) {
	if (empty($roots)) {
		echo '<em class="pr-empty-msg">Aucune épreuve avec tableau ou Round Robin.</em>';
		return;
	}
	$url = 'PrnBracketFull.php?Team=' . ($team ? 1 : 0);
	echo '<div class="pr-list">';
	echo '<a href="' . $url . '" class="pr-btn" target="PrintOut">' . $pdfImg . ' Toutes les épreuves</a>';
	foreach ($roots as $code => $ev) {
		
		echo '	<a href="' . $url . '&amp;Event[]=' . rawurlencode($code) . '" class="pr-btn" target="PrintOut"'
			. ' title="' . htmlspecialchars($code . ' - ' . get_text($ev->EvEventName, '', '', true)) . '">'
			. $pdfImg . ' ' . htmlspecialchars($code) . '</a>';
	}
	echo '</div>';
}

// ── Affichage ────────────────────────────────────────────────────────────────

$pdf_img   = '<span class="pr-pdf" aria-hidden="true">PDF</span>';
$pdf_mini  = '<span class="pr-pdf pr-pdf-mini" aria-hidden="true">PDF</span>';
$pdf_empty = '<span class="pr-pdf pr-pdf-mini pr-pdf-off" aria-hidden="true">PDF</span>';

/**
 * Ouvre un bloc dépliable : $class = 'pr-group' (grande section) ou 'pr-sub'.
 * data-acc sert de clé pour conserver l'état replié (paramètre d'URL acc=).
 */
function _prnOpen($class, $title, $collapsed = false) {
	$t = htmlspecialchars($title);
	echo '<section class="' . $class . ($collapsed ? ' collapsed' : '') . '" data-acc="' . $t . '">'
		. '<button type="button" class="pr-head" aria-expanded="' . ($collapsed ? 'false' : 'true') . '">'
		. '<span class="pr-chevron" aria-hidden="true"></span>'
		. '<span class="pr-title">' . $t . '</span>'
		. '<span class="pr-toggle" aria-hidden="true"></span>'
		. '</button>'
		. '<div class="pr-body">';
}

function _prnClose() {
	echo '</div></section>';
}

/** Bouton d'ouverture d'un PDF dans un nouvel onglet ($url déjà échappée). */
function _prnLink($url, $label, $attrs = '') {
	global $pdf_img;
	echo '<a href="' . $url . '" class="pr-btn" target="PrintOut"' . $attrs . '>' . $pdf_img . ' ' . $label . '</a>';
}

/** En-tête du tableau des finales : une colonne par session (date puis heure). */
function _prnGridHead($sessions, $firstLabel) {
	echo '<tr><th>' . $firstLabel . '</th>';
	foreach ($sessions as $ses) {
		$parts = explode(' ', trim($ses['label']), 3);
		$time = array_pop($parts);
		echo '<th>' . htmlspecialchars(implode(' ', $parts)) . '<br>' . htmlspecialchars($time) . '</th>';
	}
	echo '</tr>';
}

/**
 * Filtres + tableau des feuilles de marque de finales (individuel ou équipe).
 * $c : section ('ind'|'team'), prefix ('fsc'|'fst'), formId, sessions, events,
 *      today, unfinished, filled, keep (filtres de l'autre tableau à préserver),
 *      baseUrl, qrParam, filledParam, bottomLabel.
 */
function _prnFinalsSheets($c) {
	global $pdf_img, $pdf_mini, $pdf_empty;
	$p = $c['prefix'];

	echo '<form method="get" action="" id="' . $c['formId'] . '" class="pr-options">';
	$filters = array(
		'today'      => 'Programme du jour',
		'unfinished' => 'Masquer les tours terminés',
		'filled'     => 'Avec scores',
	);
	foreach ($filters as $key => $label) {
		echo '<label><input type="checkbox" name="' . $p . '_' . $key . '" value="1"' . ($c[$key] ? ' checked' : '')
			. ' onchange="accSaveAndSubmit(\'' . $c['formId'] . '\')">' . $label . '</label>';
	}
	foreach ($c['keep'] as $name => $active) {
		if ($active) echo '<input type="hidden" name="' . $name . '" value="1">';
	}
	echo pg_hiddenFilters(array('rri_', 'rrt_')); // filtres des poules
	echo '<button type="submit" class="pr-refresh">Actualiser</button>';
	echo '</form>';

	if (empty($c['sessions'])) {
		echo '<p class="pr-empty-msg">Aucune session à afficher.</p>';
		return;
	}

	echo '<div class="pr-legend">'
		. '<span class="cell-done">&#10003;&nbsp;Terminé</span>'
		. '<span class="cell-ongoing">&#9654;&nbsp;En cours</span>'
		. '<span class="cell-waiting">&#9679;&nbsp;En attente</span>'
		. '<span class="pr-note">' . $pdf_empty . ' Archers pas encore connus</span>'
		. '</div>';

	echo '<div class="pr-scroll"><table class="pr-grid">';
	_prnGridHead($c['sessions'], 'Catégorie');

	// Une ligne par catégorie
	foreach ($c['events'] as $evCode) {
		echo '<tr><td class="pr-cat">'
			. '<a href="' . $c['baseUrl'] . '?Event=' . urlencode($evCode) . '&amp;ScoreFilled=1" target="PrintOut" title="' . htmlspecialchars($evCode) . '">'
			. htmlspecialchars($evCode) . ' ' . $pdf_mini . '</a></td>';
		foreach ($c['sessions'] as $sesKey => $ses) {
			if (!isset($ses['cells'][$evCode])) {
				echo '<td class="pr-empty">&mdash;</td>';
				continue;
			}
			$cell = $ses['cells'][$evCode];
			$phases = $cell['phases'];
			$phPart = count($phases) === 1
				? '&amp;Phase=' . $phases[0]
				: '&amp;Phase[]=' . implode('&amp;Phase[]=', $phases);
			// Phase(s) de cette cellule, nommées d'après la première phase de l'épreuve (14 archers → 1/7, 28 → 1/14…)
			$first = $cell['first'];
			$tip = implode('+', array_map(function($ph) use ($first) {
				return get_text(namePhase($first, $ph) . '_Phase');
			}, $phases));
			$url = $c['baseUrl'] . '?Event=' . urlencode($evCode) . $phPart . '&amp;Barcode=1' . $c['qrParam'] . $c['filledParam'];
			echo '<td class="cell-' . ($cell['status'] ?? 'waiting') . '" data-section="' . $c['section'] . '" data-ses="' . htmlspecialchars($sesKey) . '" data-ev="' . htmlspecialchars($evCode) . '">'
				. '<a href="' . $url . '" target="PrintOut" title="' . htmlspecialchars($tip) . '">'
				. ($cell['printable'] ? $pdf_img : $pdf_empty)
				. '<small>' . htmlspecialchars($tip) . '</small>'
				. '</a></td>';
		}
		echo '</tr>';
	}

	_prnGridHead($c['sessions'], $c['bottomLabel']);

	// Ligne du bas : toutes catégories, par session (x_Session suffit à PDFScoreMatch)
	echo '<tr class="pr-total"><td class="pr-cat">'
		. '<a href="' . $c['baseUrl'] . '?ScoreFilled=1" target="PrintOut" title="Toutes catégories">Toutes catégories ' . $pdf_mini . '</a></td>';
	foreach ($c['sessions'] as $sesKey => $ses) {
		$url = $c['baseUrl'] . '?x_Session=' . urlencode($sesKey) . '&amp;Barcode=1' . $c['qrParam'] . $c['filledParam'];
		echo '<td class="cell-' . ($ses['status'] ?? 'waiting') . '" data-section="' . $c['section'] . '" data-ses="' . htmlspecialchars($sesKey) . '" data-ses-total="1">'
			. '<a href="' . $url . '" target="PrintOut">' . ($ses['printable'] ? $pdf_img : $pdf_empty) . '</a></td>';
	}
	echo '</tr></table></div>';
}

$IncludeJquery = true;
include('Common/Templates/head.php');

echo '<link rel="stylesheet" type="text/css" href="prints.css?v=' . filemtime(__DIR__ . '/prints.css') . '">';
echo '<script>
$(function(){

    // ── État replié conservé dans l\'URL (acc=, liste des titres repliés) ────
    function getCollapsedFromUrl() {
        var raw = new URLSearchParams(window.location.search).get("acc");
        if (!raw) return [];
        try { return JSON.parse(decodeURIComponent(raw)); } catch(e) { return []; }
    }

    function setCollapsed($block, state) {
        $block.toggleClass("collapsed", state);
        $block.children(".pr-head").attr("aria-expanded", state ? "false" : "true");
    }

    var collapsed = getCollapsedFromUrl();
    $(".prn [data-acc]").each(function(){
        if (collapsed.indexOf($(this).attr("data-acc")) !== -1) setCollapsed($(this), true);
    });

    $(".prn .pr-head").on("click", function(){
        var $block = $(this).parent();
        setCollapsed($block, !$block.hasClass("collapsed"));
    });

    // ── Injection du paramètre acc= dans les formulaires de filtres ──────────
    $("#frmFscFilters, #frmFstFilters").on("submit", function(){
        injectAccParam(this);
    });
});

function injectAccParam(form) {
    var collapsed = [];
    document.querySelectorAll(".prn [data-acc].collapsed").forEach(function(el){
        collapsed.push(el.getAttribute("data-acc"));
    });
    var existing = form.querySelector("input[name=\'acc\']");
    if (existing) existing.parentNode.removeChild(existing);
    var inp = document.createElement("input");
    inp.type = "hidden"; inp.name = "acc";
    inp.value = encodeURIComponent(JSON.stringify(collapsed));
    form.appendChild(inp);
}

// Appelé par onchange des checkboxes (inline) — injecte acc= puis soumet
function accSaveAndSubmit(formId) {
    var form = document.getElementById(formId);
    injectAccParam(form);
    form.submit();
}
</script>';

echo '<div class="prn">';

// ═════════════════════════════════════════════════════════════════════════════
_prnOpen('pr-group', 'Impressions');

// ── Général ───────────────────────────────────────────────────────────────────
_prnOpen('pr-sub', 'Général');
echo '<div class="pr-list">';
_prnLink('../../../Scheduler/PrnScheduler.php?PageBreaks=&Finalists=1', 'Programme');
_prnLink('../../../Partecipants/PrnStatClasses.php', 'Statistiques Catégories');
_prnLink('../../../Partecipants/PrnStatEvents.php', 'Statistiques Épreuves');
_prnLink('../../../Tournament/PrnStaffField.php', 'Liste Arbitres');
_prnLink('../../../Partecipants/PrnBirthday.php', 'Anniversaires');
echo '</div>';
echo '<div class="pr-options pr-gap">';
_prnLink('../../../Partecipants/PrnCategory.php', 'Liste Archers', ' id="generalCatLink"');
echo '<label>Région/Dépt : <input type="text" id="generalCoFilter" maxlength="4" pattern="\d{2}(\d{2})?" class="pr-code" placeholder="ex:&nbsp;0893"></label>';
echo '</div>';
_prnClose();
echo '<script>
(function(){
    function _updateCatLink() {
        var cf = (document.getElementById("generalCoFilter") || {}).value || "";
        var a = document.getElementById("generalCatLink");
        if (!a) return;
        if (cf.trim()) {
            a.href = "PrnCategoryRegion.php?CoFilter=" + encodeURIComponent(cf.trim());
        } else {
            a.href = "../../../Partecipants/PrnCategory.php";
        }
    }
    var inp = document.getElementById("generalCoFilter");
    if (inp) inp.addEventListener("input", _updateCatLink);
})();
</script>';

// ── Greffe ────────────────────────────────────────────────────────────────────
_prnOpen('pr-sub', 'Greffe');
echo '<div class="pr-list">';
_prnLink('../../../Partecipants/PrnAlphabetical.php?tf=1', 'Tous les départs');
foreach ($_sessions as $s) {
	_prnLink('../../../Partecipants/PrnAlphabetical.php?Session=' . $s->SesOrder . '&amp;tf=1', htmlspecialchars($s->Descr));
}
echo '</div>';
_prnClose();

// ── Paiements ─────────────────────────────────────────────────────────────────
_prnOpen('pr-sub', 'Status Paiements', true);
echo '<div class="pr-list">';
_prnLink('../../../Accreditation/PrnAlphabetical.php?OperationType=Payments&Submit=Ok', 'Tous les départs');
foreach ($_sessions as $s) {
	_prnLink('../../../Accreditation/PrnAlphabetical.php?OperationType=Payments&Submit=Ok&Session=' . $s->SesOrder, htmlspecialchars($s->Descr));
}
echo '</div>';
_prnClose();

// ── Contrôle matériel ─────────────────────────────────────────────────────────
_prnOpen('pr-sub', 'Control matériel', true);
echo '<div class="pr-list">';
_prnLink('../../../Accreditation/PrnSession.php?OperationType=ControlMaterial&Submit=Ok', 'Tous les départs');
foreach ($_sessions as $s) {
	_prnLink('../../../Accreditation/PrnSession.php?OperationType=ControlMaterial&Submit=Ok&Session=' . $s->SesOrder, htmlspecialchars($s->Descr));
}
echo '</div>';
_prnClose();

_prnClose(); // Impressions

// ═════ TAE DI / DN (section conditionnelle ToType=3) ═════════════════════════
if ($_isTae) {
	_prnOpen('pr-group', 'TAE DI / DN');
	_prnOpen('pr-sub', 'Listes & Résultats');
	echo '<div class="pr-list">';
	foreach ($_taeClsIds as $_taeKey => $_taeClsList) {
		if (empty($_taeClsList)) continue;
		$_taeParts = array();
		foreach ($_taeClsList as $_taeClsId) {
			$_taeParts[] = 'Classes[]=' . rawurlencode($_taeClsId);
		}
		$_taeQStr = implode('&amp;', $_taeParts);
		_prnLink('PrnAlphabeticalTAE.php?' . $_taeQStr, 'Liste Archers ' . htmlspecialchars($_taeKey));
		_prnLink('../../../Qualification/PrnComplete.php?' . $_taeQStr, 'Résultat ' . htmlspecialchars($_taeKey));
	}
	echo '</div>';
	_prnClose();
	_prnClose();
}

// ═════ Qualification ═════════════════════════════════════════════════════════
_prnOpen('pr-group', 'Qualification');

// ── Feuilles de marque ────────────────────────────────────────────────────────
_prnOpen('pr-sub', 'Feuilles de marque');

// Script AJAX : remplissage auto des cibles au changement de départ
echo '<script type="text/javascript">';
echo 'function scSelectSession(sel) {';
echo '  var ses = sel.value;';
echo '  if(ses == -1) return;';
echo '  var xhr = new XMLHttpRequest();';
echo '  xhr.open("GET", "../../../Qualification/SelectSession.php?Ses=" + ses, true);';
echo '  xhr.onload = function() {';
echo '    if(xhr.status === 200) {';
echo '      var d = JSON.parse(xhr.responseText);';
echo '      if(d.error === 0) {';
echo '        document.getElementById("scFrom").value = d.min;';
echo '        document.getElementById("scTo").value   = d.max;';
echo '      }';
echo '    }';
echo '  };';
echo '  xhr.send();';
echo '}';
echo '</script>';
if(isset($_SESSION['TourLocSubRule']) AND $_SESSION['TourLocSubRule']=='SetFrBeursault') {
	echo '<form method="post" action="../../../Modules/Sets/FR/pdf/PDFScore.php" target="PrintOut" id="frmScoreCards">';
	echo '<input type="hidden" name="ScoreHeader" value="1">';
	echo '<input type="hidden" name="ScoreLogos" value="1">';
} else {
	echo '<form method="post" action="../../../Qualification/PDFScore.php" target="PrintOut" id="frmScoreCards">';
}
echo '<input type="hidden" name="chk_BlockAutoSave" value="1">';
echo '<input type="hidden" name="ScorePageHeaderFooter" value="1">';
echo '<input type="hidden" name="ScoreFlags" value="1">';

// Ligne 1 : Départ + Cibles de/à, distances, sans cibles vides
echo '<div class="pr-options">';
echo '<label>Départ <select name="x_Session" onchange="scSelectSession(this)">';
echo '<option value="-1">---</option>';
foreach ($_sessions as $s) {
	echo '<option value="' . $s->SesOrder . '">' . htmlspecialchars($s->Descr) . '</option>';
}
echo '</select></label>';
echo '<label>Cible de <input type="number" name="x_From" id="scFrom" min="1" max="9999" class="pr-num"></label>';
echo '<label>à <input type="number" name="x_To" id="scTo" min="1" max="9999" class="pr-num"></label>';
for ($i = 1; $i <= $_numDist; $i++) {
	echo '<label><input type="checkbox" name="ScoreDist[]" value="' . $i . '" checked>Distance&nbsp;' . $i . '</label>';
}
echo '<label><input type="checkbox" name="noEmpty" value="1" checked>Sans cibles vides</label>';
echo '</div>';

// Ligne 2 : Boutons
echo '<div class="pr-list pr-gap">';

// Bouton 1 : Standard — ScoreDraw=Complete, barcode=1
echo '<button type="submit" class="pr-btn" onclick="';
echo "document.getElementById('hScoreDraw').value='Complete';";
echo "document.getElementById('hScoreBarcode').value='1';";
echo "document.getElementById('hPersonalScore').value='';";
echo "document.getElementById('hScoreFilled').value='';";
echo "var _q=document.getElementById('hQRCode');if(_q)_q.disabled=false;";
echo '">' . $pdf_img . ' Marque</button>';

// Bouton 2 : Vierge — ScoreDraw=Draw, pas de barcode
echo '<button type="submit" class="pr-btn" onclick="';
echo "document.getElementById('hScoreDraw').value='Draw';";
echo "document.getElementById('hScoreBarcode').value='';";
echo "document.getElementById('hPersonalScore').value='';";
echo "document.getElementById('hScoreFilled').value='';";
echo "var _q=document.getElementById('hQRCode');if(_q)_q.disabled=true;";
echo '">' . $pdf_img . ' Feuille Vierge</button>';

// Bouton 3 : Complète — ScoreDraw=CompleteTotals, PersonalScore=1, ScoreFilled=1, pas de barcode
echo '<button type="submit" class="pr-btn" onclick="';
echo "document.getElementById('hScoreDraw').value='CompleteTotals';";
echo "document.getElementById('hScoreBarcode').value='';";
echo "document.getElementById('hPersonalScore').value='1';";
echo "document.getElementById('hScoreFilled').value='1';";
echo "var _q=document.getElementById('hQRCode');if(_q)_q.disabled=true;";
echo '">' . $pdf_img . ' Marque + scores</button>';
echo '</div>';

// Champs cachés dynamiques
echo '<input type="hidden" name="ScoreDraw"    id="hScoreDraw"    value="Complete">';
echo '<input type="hidden" name="ScoreBarcode" id="hScoreBarcode" value="">';
echo '<input type="hidden" name="PersonalScore" id="hPersonalScore" value="">';
echo '<input type="hidden" name="ScoreFilled"  id="hScoreFilled"  value="">';
if ($_iskIsNgLite) {
	echo '<input type="hidden" name="QRCode[]" id="hQRCode" value="ISK-NG" disabled>';
}

echo '</form>';
_prnClose();

// ── Résultats Qualification ───────────────────────────────────────────────────
_prnOpen('pr-sub', 'Résultats Qualification');
echo '<div class="pr-list">';
_prnLink('../../../Qualification/PrnShootoff.php', 'Shoot-Off/PF');
_prnLink('../../../Qualification/PrnIndividualAbs.php', 'Individuel', ' id="qualIndLink"');
_prnLink('PrnQualMultiShootsRegion.php', 'Tirs Multiples', ' id="qualMultiLink"');
_prnLink('../../../Qualification/PrnIndividual.php', 'Tous (avec tirs multiples)', ' id="qualDivClsLink"');
_prnLink('../../../Qualification/PrnTeamAbs.php', 'Équipe', ' id="qualTeamLink"');
echo '</div>';
echo '<div class="pr-options pr-gap">';
echo '<label>Nb places : <input type="number" id="qualCutRank" min="1" class="pr-num" placeholder="tout"></label>';
echo '<label>Région/Dépt : <input type="text" id="qualCoFilter" maxlength="4" pattern="\d{2}(\d{2})?" class="pr-code" placeholder="ex:&nbsp;0893"></label>';
echo '<label><input type="checkbox" id="qualReRank" value="1">Refaire le classement</label>';
echo '</div>';
_prnClose();
echo '<script>
(function(){
    function _updateQualLinks() {
        var cf = (document.getElementById("qualCoFilter")  || {}).value   || "";
        var rr = (document.getElementById("qualReRank")    || {}).checked || false;
        var cr = (document.getElementById("qualCutRank")   || {}).value   || "";
        var lnkI = document.getElementById("qualIndLink");
        var lnkT = document.getElementById("qualTeamLink");
        var lnkC = document.getElementById("qualDivClsLink");
        var lnkM = document.getElementById("qualMultiLink");
        if (!lnkI || !lnkT || !lnkC) return;
        if (cf.trim() || rr || cr.trim()) {
            var qs = [];
            if (cf.trim())  qs.push("CoFilter=" + encodeURIComponent(cf.trim()));
            if (rr)         qs.push("ReRank=1");
            if (cr.trim())  qs.push("CutRank=" + encodeURIComponent(cr.trim()));
            var qstr = qs.join("&");
            lnkI.href = "PrnQualIndRegion.php?"  + qstr;
            lnkT.href = "PrnQualTeamRegion.php?" + qstr;
            lnkC.href = "PrnQualDivClasseRegion.php?" + qstr;
        } else {
            lnkI.href = "../../../Qualification/PrnIndividualAbs.php";
            lnkT.href = "../../../Qualification/PrnTeamAbs.php";
            lnkC.href = "../../../Qualification/PrnIndividual.php";
        }
        // Tirs Multiples : ni classement ni ReRank/CutRank (pas de rang officiel), seul le filtre région a un sens
        if (lnkM) {
            lnkM.href = "PrnQualMultiShootsRegion.php" + (cf.trim() ? ("?CoFilter=" + encodeURIComponent(cf.trim())) : "");
        }
    }
    ["qualCoFilter","qualCutRank"].forEach(function(id){
        var el = document.getElementById(id);
        if (el) el.addEventListener("input", _updateQualLinks);
    });
    var chk = document.getElementById("qualReRank");
    if (chk) chk.addEventListener("change", _updateQualLinks);
})();
</script>';

_prnClose(); // Qualification

// ═════ Finales Individuelles ═════════════════════════════════════════════════
// Section affichée aussi pour les épreuves 100 % Round Robin (sans phase finale)
if (!empty($_SESSION['MenuFinIDo']) || !empty($_resRoots[0])) {
	_prnOpen('pr-group', 'Finales Individuelles');

	// Poules (Round Robin) et finales dans l'ordre du programme
	if ($_rrPoolsFirst[0]) pg_renderSections(0, $_rrGrids[0], $_rrEvents[0], $_rrFilters[0]);

	if (!empty($_fscSessions) || $_fscOnlyToday || $_fscUnfinished) {
		_prnOpen('pr-sub', 'Feuilles de marque Finales Individuelles');
		_prnFinalsSheets(array(
			'section'     => 'ind',
			'prefix'      => 'fsc',
			'formId'      => 'frmFscFilters',
			'sessions'    => $_fscSessions,
			'events'      => $_fscAllEvents,
			'today'       => $_fscOnlyToday,
			'unfinished'  => $_fscUnfinished,
			'filled'      => $_fscFilled,
			'keep'        => array('fst_today' => $_fstOnlyToday, 'fst_unfinished' => $_fstUnfinished, 'fst_filled' => $_fstFilled),
			'baseUrl'     => '../../../Final/Individual/PDFScoreMatch.php',
			'qrParam'     => $_fscQRParam,
			'filledParam' => $_fscFilledParam,
			'bottomLabel' => '',
		));
		_prnClose();
	}

	if (!$_rrPoolsFirst[0]) pg_renderSections(0, $_rrGrids[0], $_rrEvents[0], $_rrFilters[0]);

	// Résultats : une ligne par épreuve principale → PDF complet (Round Robin + tableau)
	_prnOpen('pr-sub', 'Résultats Finales Individuelles');
	_prnResList($_resRoots[0], 0, $pdf_img);
	_prnClose();

	_prnClose();
}

// ═════ Finales par Équipes ═══════════════════════════════════════════════════
if (!empty($_SESSION['MenuFinTDo']) || !empty($_resRoots[1])) {
	_prnOpen('pr-group', 'Finales par Équipes');

	// Poules (Round Robin) et finales dans l'ordre du programme
	if ($_rrPoolsFirst[1]) pg_renderSections(1, $_rrGrids[1], $_rrEvents[1], $_rrFilters[1]);

	if (!empty($_fstSessions) || $_fstOnlyToday || $_fstUnfinished) {
		_prnOpen('pr-sub', 'Feuilles de marque Finales par Équipes');
		_prnFinalsSheets(array(
			'section'     => 'team',
			'prefix'      => 'fst',
			'formId'      => 'frmFstFilters',
			'sessions'    => $_fstSessions,
			'events'      => $_fstAllEvents,
			'today'       => $_fstOnlyToday,
			'unfinished'  => $_fstUnfinished,
			'filled'      => $_fstFilled,
			'keep'        => array('fsc_today' => $_fscOnlyToday, 'fsc_unfinished' => $_fscUnfinished, 'fsc_filled' => $_fscFilled),
			'baseUrl'     => '../../../Final/Team/PDFScoreMatch.php',
			'qrParam'     => $_fstQRParam,
			'filledParam' => $_fstFilledParam,
			'bottomLabel' => 'Catégorie',
		));
		_prnClose();
	}

	if (!$_rrPoolsFirst[1]) pg_renderSections(1, $_rrGrids[1], $_rrEvents[1], $_rrFilters[1]);

	_prnOpen('pr-sub', 'Résultats Finales par Équipes');
	_prnResList($_resRoots[1], 1, $pdf_img);
	_prnClose();

	_prnClose();
}

// ═════ Fin du concours ═══════════════════════════════════════════════════════
_prnOpen('pr-group', 'Fin du concours');
_prnOpen('pr-sub', 'Résultats Finaux');
echo '<form method="get" action="PrintFcn.php" target="PrintOut" class="pr-options">';
echo '<button type="submit" class="pr-btn">' . $pdf_img . ' Livret des résultats</button>';
echo '<label>Nb de places : <input type="number" name="CutRank" id="finCutRank" min="1" class="pr-num" placeholder="tout"></label>';
echo '<label>Région/Dépt : <input type="text" name="CoFilter" id="finCoFilter" maxlength="4" pattern="\d{2}(\d{2})?" class="pr-code" placeholder="ex:&nbsp;0893"></label>';
echo '<label><input type="checkbox" name="ReRank" id="finReRank" value="1">Refaire le classement</label>';
echo '</form>';
echo '<div class="pr-list pr-gap">';
_prnLink('PrintFcn.php?CutRank=3', 'Liste des médailles', ' id="finLinkMedailles"');
echo '</div>';
_prnClose();
_prnClose();
echo '<script>
(function(){
    function _updateMedailles() {
        var lnk = document.getElementById("finLinkMedailles");
        if (!lnk) return;
        var v  = (document.getElementById("finCoFilter") || {}).value   || "";
        var rr = (document.getElementById("finReRank")   || {}).checked || false;
        var qs = "PrintFcn.php?CutRank=3";
        if (v.trim())  qs += "&CoFilter=" + encodeURIComponent(v.trim());
        if (rr)        qs += "&ReRank=1";
        lnk.href = qs;
    }
    var inp = document.getElementById("finCoFilter");
    var chk = document.getElementById("finReRank");
    if (inp) inp.addEventListener("input",  _updateMedailles);
    if (chk) chk.addEventListener("change", _updateMedailles);
})();
</script>';

echo '</div>'; // .prn

echo '<script>
(function(){
    var REFRESH_MS = 15000;
    // Construire la query-string des filtres actifs
    var qs = [];
    if (document.querySelector("input[name=fsc_today]:checked"))      qs.push("fsc_today=1");
    if (document.querySelector("input[name=fsc_unfinished]:checked")) qs.push("fsc_unfinished=1");
    if (document.querySelector("input[name=fst_today]:checked"))      qs.push("fst_today=1");
    if (document.querySelector("input[name=fst_unfinished]:checked")) qs.push("fst_unfinished=1");
    if (document.querySelector("input[name=rri_today]:checked"))      qs.push("rri_today=1");
    if (document.querySelector("input[name=rri_unfinished]:checked")) qs.push("rri_unfinished=1");
    if (document.querySelector("input[name=rrt_today]:checked"))      qs.push("rrt_today=1");
    if (document.querySelector("input[name=rrt_unfinished]:checked")) qs.push("rrt_unfinished=1");
    var ajaxUrl = "AjaxFinStatus.php" + (qs.length ? "?" + qs.join("&") : "");

    function updateCellClass(td, newStatus) {
        var want = "cell-" + newStatus;
        if (td.classList.contains(want)) return;
        td.classList.remove("cell-done", "cell-ongoing", "cell-waiting");
        td.classList.add(want);
    }

    function refreshStatuses() {
        var xhr = new XMLHttpRequest();
        xhr.open("GET", ajaxUrl, true);
        xhr.onload = function() {
            if (xhr.status !== 200) return;
            try { var data = JSON.parse(xhr.responseText); } catch(e) { return; }

            // Individual cells
            if (data.ind) {
                for (var ses in data.ind) {
                    for (var ev in data.ind[ses]) {
                        var td = document.querySelector("td[data-section=ind][data-ses=\"" + ses + "\"][data-ev=\"" + ev + "\"]");
                        if (td) updateCellClass(td, data.ind[ses][ev]);
                    }
                }
            }
            // Individual session totals
            if (data.indSes) {
                for (var ses in data.indSes) {
                    var td = document.querySelector("td[data-section=ind][data-ses=\"" + ses + "\"][data-ses-total]");
                    if (td) updateCellClass(td, data.indSes[ses]);
                }
            }
            // Team cells
            if (data.team) {
                for (var ses in data.team) {
                    for (var ev in data.team[ses]) {
                        var td = document.querySelector("td[data-section=team][data-ses=\"" + ses + "\"][data-ev=\"" + ev + "\"]");
                        if (td) updateCellClass(td, data.team[ses][ev]);
                    }
                }
            }
            // Team session totals
            if (data.teamSes) {
                for (var ses in data.teamSes) {
                    var td = document.querySelector("td[data-section=team][data-ses=\"" + ses + "\"][data-ses-total]");
                    if (td) updateCellClass(td, data.teamSes[ses]);
                }
            }
            // Poules (Round Robin) : individuelles (rri) et équipes (rrt)
            ["rri", "rrt"].forEach(function(sec) {
                var cells = data[sec], cols = data[sec + "Ses"];
                if (cells) {
                    for (var rs in cells) {
                        for (var rk in cells[rs]) {
                            var tdc = document.querySelector("td[data-section=" + sec + "][data-ses=\"" + rs + "\"][data-ev=\"" + rk + "\"]");
                            if (tdc) updateCellClass(tdc, cells[rs][rk]);
                        }
                    }
                }
                if (cols) {
                    for (var cs in cols) {
                        var tdt = document.querySelector("td[data-section=" + sec + "][data-ses=\"" + cs + "\"][data-ses-total]");
                        if (tdt) updateCellClass(tdt, cols[cs]);
                    }
                }
            });
        };
        xhr.send();
    }

    setInterval(refreshStatuses, REFRESH_MS);
})();
</script>';

include(__DIR__ . '/module_footer.php');
include('Common/Templates/tail.php');
