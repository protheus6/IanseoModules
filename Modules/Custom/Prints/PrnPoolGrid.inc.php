<?php
/**
 * Poules (Round Robin) pour le module Prints :
 *   - grille « Feuilles de marque des Poules » de la page Impressions (une ligne par
 *     poule, une colonne par tour, couleur selon l'état des matchs) ;
 *   - PDF « Tableaux de poules » (PrnPoolGrid.php) : tableau croisé par poule et
 *     programme tour par tour.
 *
 * Organisation : les fonctions pg_fetch*() lisent la base (SELECT uniquement) et
 * renvoient des lignes brutes ; les fonctions pg_build*() les mettent en forme sans
 * toucher à la base ; pg_render*() et pg_draw*() produisent le HTML et le PDF.
 *
 * Rappels sur les tables Round Robin d'ianseo :
 *   - niveau 0 / poule 0 = liste des qualifiés ; les poules sont aux niveaux >= 1 ;
 *   - RrPartDestItem = position (1..N) d'un participant dans sa poule ;
 *   - RoundRobinGrids donne, pour chaque tour, le numéro de match de chaque position ;
 *     un match = deux lignes RoundRobinMatches, n° pair et n° impair suivant ;
 *   - RrMatchWinLose=1 : vainqueur ; RrMatchTie=1 : gagné au barrage, 2 : exempt.
 */

// ═══════════════════════════════════════════════════════════════════════════════
// Outils
// ═══════════════════════════════════════════════════════════════════════════════

/** Ordre de gravité des statuts : waiting > ongoing > done. */
function pg_worst($a, $b) {
	$w = array('done' => 0, 'ongoing' => 1, 'waiting' => 2);
	return $w[$b] > $w[$a] ? $b : $a;
}

/** « 6 Dec 14:00 » (même format que les finales), ou '' si non programmé. */
function pg_schedLabel($date, $time) {
	if (!$date || substr($date, 0, 4) === '0000') return '';
	$ts = strtotime($date . ' ' . ($time ? $time : '00:00:00'));
	if ($ts === false) return '';
	return date('j M', $ts) . ($time && substr($time, 0, 5) !== '00:00' ? ' ' . substr($time, 0, 5) : '');
}

/** « Cible 3 », « Cibles 1-4 » ou ''. */
function pg_targetsLabel($targets) {
	$t = array();
	foreach ($targets as $x) {
		$x = intval($x);
		if ($x > 0) $t[$x] = $x;
	}
	if (!$t) return '';
	$min = min($t);
	$max = max($t);
	return $min == $max ? 'Cible ' . $min : 'Cibles ' . $min . '-' . $max;
}

/** Nom de poule lisible : nom saisi dans ianseo, sinon « Poule n ». */
function pg_groupName($name, $num) {
	$name = trim((string)$name);
	return $name !== '' ? $name : 'Poule ' . intval($num);
}

/** Échappement HTML court. */
function pg_h($s) {
	return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
}

/** Filtres de la page Impressions (cases à cocher), pour les conserver d'un formulaire à l'autre. */
function pg_filterNames() {
	return array('fsc_today', 'fsc_unfinished', 'fsc_filled',
		'fst_today', 'fst_unfinished', 'fst_filled',
		'rri_today', 'rri_unfinished', 'rri_filled', 'rri_qr',
		'rrt_today', 'rrt_unfinished', 'rrt_filled', 'rrt_qr');
}

/**
 * Champs cachés des filtres posés dont le nom commence par l'un des préfixes donnés.
 * La valeur « 0 » est gardée aussi : elle mémorise une case décochée volontairement
 * (QR code, coché par défaut quand ISK le prévoit).
 */
function pg_hiddenFilters($prefixes) {
	$out = '';
	foreach (pg_filterNames() as $n) {
		if (!isset($_GET[$n])) continue;
		$v = (string)$_GET[$n];
		if ($v !== '0' && $v !== '1') continue;
		foreach ($prefixes as $p) {
			if (strpos($n, $p) === 0) {
				$out .= '<input type="hidden" name="' . $n . '" value="' . $v . '">';
				break;
			}
		}
	}
	return $out;
}

/**
 * API pouvant imprimer un QR code sur les feuilles de marque des poules, comme l'écran
 * d'impression Round Robin d'ianseo : API configurée pour le concours, hors mode « live ».
 * Retourne array('apis' => liste, 'default' => cochée par défaut (au moins une API hors mode « pro »)).
 */
function pg_qrApis() {
	$ret = array('apis' => array(), 'default' => false);
	if (!function_exists('AvailableApis') || !function_exists('getModuleParameter')) return $ret;
	foreach (AvailableApis() as $api) {
		$mode = getModuleParameter($api, 'Mode');
		if (!$mode || strpos($mode, 'live') !== false) continue;
		$ret['apis'][] = $api;
		if (strpos($mode, 'pro') === false) $ret['default'] = true;
	}
	return $ret;
}

/** État de la case QR code d'une section : « 1 »/« 0 » dans l'URL, sinon le défaut d'ianseo. */
function pg_qrChecked($sec, $qr) {
	if (empty($qr['apis'])) return false;
	if (isset($_GET[$sec . '_qr']) && ((string)$_GET[$sec . '_qr'] === '0' || (string)$_GET[$sec . '_qr'] === '1')) {
		return (string)$_GET[$sec . '_qr'] === '1';
	}
	return $qr['default'];
}

/** Filtre SQL sur une liste de codes d'épreuves (vide = toutes). */
function pg_eventFilter($field, $events) {
	if (empty($events)) return '';
	$list = array();
	foreach ((array)$events as $e) $list[] = StrSafe_DB($e);
	return ' AND ' . $field . ' IN (' . implode(',', $list) . ')';
}

// ═══════════════════════════════════════════════════════════════════════════════
// 1. Grille des feuilles de marque (page Impressions + rafraîchissement AJAX)
// ═══════════════════════════════════════════════════════════════════════════════

/** Une ligne par match (côté n° pair + côté n° impair) de toutes les poules du type. */
function pg_fetchMatchRows($tourId, $team) {
	$tourId = intval($tourId);
	$team = $team ? 1 : 0;
	$sql = "SELECT m1.RrMatchEvent AS Ev, m1.RrMatchLevel AS Lev, m1.RrMatchGroup AS Grp, m1.RrMatchRound AS Rnd,
			m1.RrMatchMatchNo AS MatchNo,
			m1.RrMatchScheduledDate AS SchDate, m1.RrMatchScheduledTime AS SchTime,
			m1.RrMatchTarget AS Tg1, m2.RrMatchTarget AS Tg2,
			m1.RrMatchAthlete AS A1, m2.RrMatchAthlete AS A2,
			GREATEST(m1.RrMatchWinLose, m2.RrMatchWinLose, m1.RrMatchTie, m2.RrMatchTie) AS Decided,
			IF(m1.RrMatchConfirmed>0 AND m2.RrMatchConfirmed>0, 1, 0) AS Confirmed,
			EvEventName, EvProgr, RrLevName, RrGrName,
			(SELECT COUNT(*) FROM RoundRobinLevel l2
				WHERE l2.RrLevTournament=m1.RrMatchTournament AND l2.RrLevTeam=m1.RrMatchTeam
				AND l2.RrLevEvent=m1.RrMatchEvent AND l2.RrLevLevel>0) AS NumLevels
		FROM RoundRobinMatches m1
		INNER JOIN RoundRobinMatches m2 ON m2.RrMatchTournament=m1.RrMatchTournament AND m2.RrMatchTeam=m1.RrMatchTeam
			AND m2.RrMatchEvent=m1.RrMatchEvent AND m2.RrMatchLevel=m1.RrMatchLevel AND m2.RrMatchGroup=m1.RrMatchGroup
			AND m2.RrMatchRound=m1.RrMatchRound AND m2.RrMatchMatchNo=m1.RrMatchMatchNo+1
		INNER JOIN Events ON EvTournament=m1.RrMatchTournament AND EvCode=m1.RrMatchEvent AND EvTeamEvent=m1.RrMatchTeam AND EvElimType=5
		INNER JOIN RoundRobinLevel ON RrLevTournament=m1.RrMatchTournament AND RrLevTeam=m1.RrMatchTeam
			AND RrLevEvent=m1.RrMatchEvent AND RrLevLevel=m1.RrMatchLevel
		INNER JOIN RoundRobinGroup ON RrGrTournament=m1.RrMatchTournament AND RrGrTeam=m1.RrMatchTeam
			AND RrGrEvent=m1.RrMatchEvent AND RrGrLevel=m1.RrMatchLevel AND RrGrGroup=m1.RrMatchGroup
		WHERE m1.RrMatchTournament=$tourId AND m1.RrMatchTeam=$team AND m1.RrMatchLevel>0 AND m1.RrMatchMatchNo%2=0
		ORDER BY EvProgr, m1.RrMatchEvent, m1.RrMatchLevel, m1.RrMatchGroup, m1.RrMatchRound, m1.RrMatchMatchNo";
	$rows = array();
	$q = safe_r_sql($sql);
	while ($r = safe_fetch($q)) $rows[] = $r;
	safe_free_result($q);
	return $rows;
}

/**
 * Met en forme la grille.
 * $opts : 'today' => 'Y-m-d' pour ne garder que les matchs programmés ce jour-là,
 *         'unfinished' => true pour masquer les cases terminées.
 * Retour : array(
 *   'rows'   => rowKey => array(event, level, group, label, title),
 *   'rounds' => n => array(label, sched (horaire commun ou ''), status, printable),
 *   'cells'  => rowKey => n => array(status, printable, targets, sched, matches),
 *   'events' => codes présents )
 * rowKey = "EV|niveau|poule".
 */
function pg_buildScoreGrid($matchRows, $opts = array()) {
	$today = isset($opts['today']) ? $opts['today'] : '';
	$unfinished = !empty($opts['unfinished']);

	$rows = array();
	$cells = array();
	foreach ($matchRows as $r) {
		if ($today !== '' && substr((string)$r->SchDate, 0, 10) !== $today) continue;
		$key = $r->Ev . '|' . intval($r->Lev) . '|' . intval($r->Grp);
		$n = intval($r->Rnd);
		if (!isset($rows[$key])) {
			$grName = pg_groupName($r->RrGrName, $r->Grp);
			$label = $r->Ev . (intval($r->NumLevels) > 1 ? ' · ' . trim($r->RrLevName) : '') . ' · ' . $grName;
			$rows[$key] = array(
				'event' => $r->Ev,
				'level' => intval($r->Lev),
				'group' => intval($r->Grp),
				'label' => $label,
				'title' => $r->Ev . ' - ' . get_text($r->EvEventName, '', '', true),
			);
		}
		if (!isset($cells[$key][$n])) {
			$cells[$key][$n] = array('matches' => 0, 'printable' => false, 'allDecided' => true,
				'targets' => array(), 'scheds' => array());
		}
		$c =& $cells[$key][$n];
		$a1 = intval($r->A1) > 0;
		$a2 = intval($r->A2) > 0;
		$c['matches']++;
		if ($a1 || $a2) $c['printable'] = true;
		// Décidé : vainqueur, barrage, exempt, feuille confirmée, ou un seul archer (exempt)
		$decided = intval($r->Decided) > 0 || intval($r->Confirmed) > 0 || ($a1 xor $a2);
		if (!$decided) $c['allDecided'] = false;
		$c['targets'][] = $r->Tg1;
		$c['targets'][] = $r->Tg2;
		$s = pg_schedLabel($r->SchDate, $r->SchTime);
		$c['scheds'][$s] = true;
		unset($c);
	}

	// Statut et libellés des cases
	$out = array();
	foreach ($cells as $key => $byRound) {
		foreach ($byRound as $n => $c) {
			$status = !$c['printable'] ? 'waiting' : ($c['allDecided'] ? 'done' : 'ongoing');
			if ($unfinished && $status === 'done') continue;
			$scheds = array_keys($c['scheds']);
			$out[$key][$n] = array(
				'status' => $status,
				'printable' => $c['printable'],
				'targets' => pg_targetsLabel($c['targets']),
				'sched' => count($scheds) == 1 ? $scheds[0] : '',
				'matches' => $c['matches'],
			);
		}
	}

	// Colonnes : tours présents, horaire commun s'il y en a un
	$rounds = array();
	foreach ($out as $key => $byRound) {
		foreach ($byRound as $n => $c) {
			if (!isset($rounds[$n])) {
				$rounds[$n] = array('label' => 'Tour ' . $n, 'scheds' => array(), 'status' => 'done', 'printable' => false);
			}
			$rounds[$n]['scheds'][$c['sched']] = true;
			$rounds[$n]['status'] = pg_worst($rounds[$n]['status'], $c['status']);
			if ($c['printable']) $rounds[$n]['printable'] = true;
		}
	}
	ksort($rounds);
	foreach ($rounds as $n => $rd) {
		$s = array_keys($rd['scheds']);
		$rounds[$n]['sched'] = (count($s) == 1) ? $s[0] : '';
		unset($rounds[$n]['scheds']);
	}

	// Lignes sans aucune case visible : retirées
	$events = array();
	foreach ($rows as $key => $row) {
		if (empty($out[$key])) {
			unset($rows[$key]);
			continue;
		}
		$events[$row['event']] = true;
	}

	return array('rows' => $rows, 'rounds' => $rounds, 'cells' => $out, 'events' => array_keys($events));
}

/** Statuts pour le rafraîchissement AJAX : array(cases [Rn][rowKey], colonnes [Rn]). */
function pg_statusMap($grid) {
	$cells = array();
	$cols = array();
	foreach ($grid['cells'] as $key => $byRound) {
		foreach ($byRound as $n => $c) $cells['R' . $n][$key] = $c['status'];
	}
	foreach ($grid['rounds'] as $n => $rd) $cols['R' . $n] = $rd['status'];
	return array($cells, $cols);
}

/** Épreuves en poules qui ont au moins une poule définie : code => objet (EvCode, EvEventName). */
function pg_poolEvents($tourId, $team) {
	$tourId = intval($tourId);
	$team = $team ? 1 : 0;
	$ret = array();
	$q = safe_r_sql("SELECT DISTINCT EvCode, EvEventName, EvProgr
		FROM RoundRobinGroup
		INNER JOIN Events ON EvTournament=RrGrTournament AND EvCode=RrGrEvent AND EvTeamEvent=RrGrTeam AND EvElimType=5
		WHERE RrGrTournament=$tourId AND RrGrTeam=$team AND RrGrLevel>0
		ORDER BY EvProgr, EvCode");
	while ($r = safe_fetch($q)) $ret[$r->EvCode] = $r;
	safe_free_result($q);
	return $ret;
}

/**
 * HTML des deux sous-sections de la page Impressions pour un type (0 individuel,
 * 1 équipes) : « Feuilles de marque des Poules » et « Tableaux de Poules ».
 * $f : array(today, unfinished, filled, qr, qrApis) — filtres de cette section ;
 *      qr = case « Avec QR code » cochée, qrApis = API ISK disponibles (pg_qrApis()['apis']).
 */
function pg_renderSections($team, $grid, $poolEvents, $f) {
	if (empty($poolEvents)) return '';
	$sec = $team ? 'rrt' : 'rri';
	$teamTxt = $team ? 'par Équipes' : 'Individuelles';
	$pdfSmall = '<img src="../../../Common/Images/pdf_small.gif" border="0">';
	$pdfLarge = '<img src="../../../Common/Images/pdf.gif" border="0">';
	$base = '../../../Modules/RoundRobin/PdfScorecards.php?team=' . ($team ? 1 : 0);
	$qrApis = !empty($f['qrApis']) ? (array)$f['qrApis'] : array();
	$tail = '&amp;Barcode=1'
		. (!empty($f['filled']) ? '&amp;ScoreFilled=1' : '');
	if (!empty($f['qr'])) {
		foreach ($qrApis as $api) $tail .= '&amp;QRCode[]=' . urlencode($api);
	}
	$formId = $team ? 'frmRrtFilters' : 'frmRriFilters';
	$other = $team ? array('fsc_', 'fst_', 'rri_') : array('fsc_', 'fst_', 'rrt_');

	$h = '<tr class="acc-header"><th class="SubTitle">Feuilles de marque des Poules ' . $teamTxt . '</th></tr>';
	$h .= '<tr class="acc-body"><td style="padding:10px;overflow-x:auto">';

	// Filtres
	$h .= '<form method="get" action="" id="' . $formId . '" style="margin-bottom:10px;display:inline-flex;gap:16px;align-items:center;flex-wrap:wrap">';
	foreach (array('today' => 'Programme du jour', 'unfinished' => 'Masquer les tours terminés', 'filled' => 'Avec scores') as $k => $lbl) {
		$h .= '<label style="cursor:pointer"><input type="checkbox" name="' . $sec . '_' . $k . '" value="1"'
			. (!empty($f[$k]) ? ' checked' : '') . ' onchange="accSaveAndSubmit(\'' . $formId . '\')">&nbsp;' . $lbl . '</label>';
	}
	// QR code ISK sur chaque feuille : le champ caché « 0 » est envoyé si la case est décochée
	// (la case, placée après, l'emporte avec « 1 » quand elle est cochée).
	if ($qrApis) {
		$h .= '<input type="hidden" name="' . $sec . '_qr" value="0">'
			. '<label style="cursor:pointer" title="QR code ' . pg_h(implode(', ', $qrApis)) . ' imprimé sur chaque feuille de marque">'
			. '<input type="checkbox" name="' . $sec . '_qr" value="1"' . (!empty($f['qr']) ? ' checked' : '')
			. ' onchange="accSaveAndSubmit(\'' . $formId . '\')">&nbsp;Avec QR code</label>';
	} else {
		$h .= '<label style="color:#999" title="Aucun module ISK (ScoreKeeper) n\'est configuré pour ce concours">'
			. '<input type="checkbox" disabled>&nbsp;Avec QR code</label>';
	}
	$h .= pg_hiddenFilters($other);
	$h .= '<button type="submit" class="button" style="padding:2px 10px">Actualiser</button>';
	$h .= '</form>';

	if (empty($grid['rows'])) {
		$h .= '<p style="color:#888;font-style:italic">Aucun match de poule à afficher.</p>';
	} else {
		$h .= '<div style="margin-left:10px;display:inline-flex;gap:10px;align-items:center;font-size:0.82em">'
			. '<span style="background:#d4edda;outline:2px solid #28a745;border-radius:3px;padding:2px 8px">&#10003;&nbsp;Terminé</span>'
			. '<span style="background:#cce5ff;outline:2px solid #0066cc;border-radius:3px;padding:2px 8px">&#9654;&nbsp;En cours</span>'
			. '<span style="background:#fff3cd;outline:2px solid #d4a017;border-radius:3px;padding:2px 8px">&#9679;&nbsp;En attente</span>'
			. '</div>';

		$head = '<tr><th class="SubTitle">%s</th>';
		foreach ($grid['rounds'] as $n => $rd) {
			$head .= '<th class="SubTitle" style="white-space:nowrap">' . pg_h($rd['label'])
				. ($rd['sched'] !== '' ? '<br>' . pg_h($rd['sched']) : '') . '</th>';
		}
		$head .= '</tr>';

		$h .= '<table class="Tabella" style="width:100%;border-collapse:collapse">';
		$h .= sprintf($head, 'Épreuve · Poule');
		foreach ($grid['rows'] as $key => $row) {
			$rowUrl = $base . '&amp;events[]=' . urlencode($row['event']) . '&amp;levels[]=' . $row['level']
				. '&amp;groups[]=' . $row['group'] . $tail;
			$h .= '<tr><td class="Center" style="padding:4px 8px;font-weight:bold;white-space:nowrap">'
				. '<a href="' . $rowUrl . '" class="Link" target="PrintOut" title="' . pg_h($row['title']) . ' : tous les tours">'
				. pg_h($row['label']) . ' ' . $pdfSmall . '</a></td>';
			foreach ($grid['rounds'] as $n => $rd) {
				if (!isset($grid['cells'][$key][$n])) {
					$h .= '<td class="Center" style="padding:4px 4px">&mdash;</td>';
					continue;
				}
				$c = $grid['cells'][$key][$n];
				$url = $base . '&amp;events[]=' . urlencode($row['event']) . '&amp;levels[]=' . $row['level']
					. '&amp;groups[]=' . $row['group'] . '&amp;rounds[]=' . $n . $tail;
				$info = array();
				if ($rd['sched'] === '' && $c['sched'] !== '') $info[] = $c['sched'];
				if ($c['targets'] !== '') $info[] = $c['targets'];
				$info[] = $c['matches'] . ' match' . ($c['matches'] > 1 ? 's' : '');
				$h .= '<td class="Center cell-' . $c['status'] . '" style="padding:4px 4px" data-section="' . $sec . '"'
					. ' data-ses="R' . $n . '" data-ev="' . pg_h($key) . '">'
					. '<a href="' . $url . '" class="Link" target="PrintOut" title="' . pg_h($row['label'] . ' - ' . $rd['label']) . '">'
					. ($c['printable'] ? $pdfLarge : $pdfSmall)
					. '<br><small>' . pg_h(implode(' · ', $info)) . '</small></a></td>';
			}
			$h .= '</tr>';
		}
		// Rappel des en-têtes + ligne « Toutes les poules » (tour n de toutes les poules affichées)
		$h .= sprintf($head, '');
		$evParam = '';
		foreach ($grid['events'] as $ev) $evParam .= '&amp;events[]=' . urlencode($ev);
		$h .= '<tr><td class="Center" style="padding:4px 8px;font-weight:bold;font-style:italic">'
			. '<a href="' . $base . $evParam . $tail . '" class="Link" target="PrintOut" title="Toutes les poules, tous les tours">'
			. 'Toutes les poules ' . $pdfSmall . '</a></td>';
		foreach ($grid['rounds'] as $n => $rd) {
			$h .= '<td class="Center cell-' . $rd['status'] . '" style="padding:4px 4px" data-section="' . $sec . '"'
				. ' data-ses="R' . $n . '" data-ses-total="1">'
				. '<a href="' . $base . $evParam . '&amp;rounds[]=' . $n . $tail . '" class="Link" target="PrintOut" title="' . pg_h($rd['label']) . ' de toutes les poules">'
				. ($rd['printable'] ? $pdfLarge : $pdfSmall) . '</a></td>';
		}
		$h .= '</tr></table>';
	}
	$h .= '</td></tr>';

	// Tableaux de poules (PDF croisé)
	$pdfUrl = 'PrnPoolGrid.php?Team=' . ($team ? 1 : 0);
	$h .= '<tr class="acc-header"><th class="SubTitle">Tableaux de Poules ' . $teamTxt . '</th></tr>';
	$h .= '<tr class="acc-body"><td class="Center" style="padding:8px">';
	$h .= '<a href="' . $pdfUrl . '" class="Link" target="PrintOut" style="white-space:nowrap">' . $pdfLarge . '&nbsp;Toutes les poules</a>';
	foreach ($poolEvents as $code => $ev) {
		$h .= '&nbsp;&nbsp;<a href="' . $pdfUrl . '&amp;Event[]=' . rawurlencode($code) . '" class="Link" target="PrintOut" style="white-space:nowrap"'
			. ' title="' . pg_h($code . ' - ' . get_text($ev->EvEventName, '', '', true)) . '">'
			. $pdfLarge . '&nbsp;' . pg_h($code) . '</a>';
	}
	$h .= '</td></tr>';
	return $h;
}

// ═══════════════════════════════════════════════════════════════════════════════
// 2. Tableaux croisés (PDF)
// ═══════════════════════════════════════════════════════════════════════════════

/** Lit poules, participants et matchs (lignes brutes) pour un type et des épreuves. */
function pg_fetchPools($tourId, $team, $events = array()) {
	$tourId = intval($tourId);
	$team = $team ? 1 : 0;
	$raw = array('groups' => array(), 'parts' => array(), 'grid' => array());

	$q = safe_r_sql("SELECT RrGrEvent AS Ev, RrGrLevel AS Lev, RrGrGroup AS Grp, RrGrName AS GrName,
			RrLevName AS LevName, RrLevMatchMode AS MatchMode, RrLevGroupArchers AS GroupArchers,
			RrLevTieBreakSystem AS Tb1Sys, RrLevTieBreakSystem2 AS Tb2Sys,
			EvEventName, EvProgr,
			(SELECT COUNT(*) FROM RoundRobinLevel l2 WHERE l2.RrLevTournament=RrGrTournament AND l2.RrLevTeam=RrGrTeam
				AND l2.RrLevEvent=RrGrEvent AND l2.RrLevLevel>0) AS NumLevels
		FROM RoundRobinGroup
		INNER JOIN RoundRobinLevel ON RrLevTournament=RrGrTournament AND RrLevTeam=RrGrTeam AND RrLevEvent=RrGrEvent AND RrLevLevel=RrGrLevel
		INNER JOIN Events ON EvTournament=RrGrTournament AND EvCode=RrGrEvent AND EvTeamEvent=RrGrTeam AND EvElimType=5
		WHERE RrGrTournament=$tourId AND RrGrTeam=$team AND RrGrLevel>0" . pg_eventFilter('RrGrEvent', $events) . "
		ORDER BY EvProgr, RrGrEvent, RrGrLevel, RrGrGroup");
	while ($r = safe_fetch($q)) $raw['groups'][] = $r;
	safe_free_result($q);
	if (!$raw['groups']) return $raw;

	// Participants (nom et club comme dans les impressions Round Robin d'ianseo),
	// avec le classement de poule, les départages et la qualification au niveau suivant
	$q = safe_r_sql("SELECT RrPartEvent AS Ev, RrPartLevel AS Lev, RrPartGroup AS Grp, RrPartDestItem AS Item,
			RrPartParticipant AS Pid, RrPartSubTeam AS Sub, RrPartSourceLevel AS SrcLev, RrPartSourceGroup AS SrcGrp,
			RrPartSourceRank AS SrcRank, RrPartPoints AS Points, RrPartGroupRank AS GrRank, RrPartIrmType AS Irm,
			RrPartTieBreaker AS Tb1, RrPartTieBreaker2 AS Tb2,
			RrPartGroupTiesForSO AS TiesSO, RrPartGroupTiesForCT AS TiesCT, RrPartGroupTbDecoded AS TbDec,
			RrPartLevelRank AS LevRank,
			(SELECT CASE WHEN COUNT(*)=0 THEN '' WHEN MIN(sel.RrPartSourceGroup)=0 THEN 'q' ELSE 'Q' END
				FROM RoundRobinParticipants sel
				WHERE sel.RrPartTournament=p.RrPartTournament AND sel.RrPartTeam=p.RrPartTeam
				AND sel.RrPartEvent=p.RrPartEvent AND sel.RrPartSourceLevel=p.RrPartLevel
				AND (sel.RrPartSourceGroup=p.RrPartGroup OR sel.RrPartSourceGroup=0)
				AND sel.RrPartParticipant=p.RrPartParticipant AND sel.RrPartSubTeam=p.RrPartSubTeam
				AND sel.RrPartParticipant>0) AS Qualified,
			COALESCE(IrmType, '') AS IrmText,
			IF(RrPartTeam=0, TRIM(CONCAT_WS(' ', UPPER(EnFirstName), EnName)),
				CONCAT(COALESCE(tc.CoName, ''), IF(RrPartSubTeam>0, CONCAT(' ', RrPartSubTeam+1), ''))) AS Name,
			IF(RrPartTeam=0, COALESCE(ec.CoName, ''), COALESCE(tc.CoCode, '')) AS Club
		FROM RoundRobinParticipants p
		INNER JOIN Events ON EvTournament=RrPartTournament AND EvCode=RrPartEvent AND EvTeamEvent=RrPartTeam AND EvElimType=5
		LEFT JOIN IrmTypes ON IrmId=RrPartIrmType
		LEFT JOIN Entries ON RrPartTeam=0 AND EnId=RrPartParticipant AND EnTournament=RrPartTournament
		LEFT JOIN Countries ec ON ec.CoTournament=RrPartTournament AND ec.CoId=
			CASE EvTeamCreationMode
				WHEN 0 THEN IF(EnCountry2=0, EnCountry, EnCountry2)
				WHEN 1 THEN EnCountry
				WHEN 2 THEN EnCountry2
				WHEN 3 THEN EnCountry3
				ELSE EnCountry
			END
		LEFT JOIN Countries tc ON RrPartTeam=1 AND tc.CoId=RrPartParticipant AND tc.CoTournament=RrPartTournament
		WHERE RrPartTournament=$tourId AND RrPartTeam=$team AND RrPartLevel>0" . pg_eventFilter('RrPartEvent', $events) . "
		ORDER BY RrPartEvent, RrPartLevel, RrPartGroup, RrPartDestItem");
	while ($r = safe_fetch($q)) $raw['parts'][] = $r;
	safe_free_result($q);

	// Grille des rencontres et résultats
	$q = safe_r_sql("SELECT g.RrGridEvent AS Ev, g.RrGridLevel AS Lev, g.RrGridGroup AS Grp, g.RrGridRound AS Rnd,
			g.RrGridItem AS Item, g.RrGridMatchno AS MatchNo,
			COALESCE(m.RrMatchAthlete, 0) AS Ath, COALESCE(m.RrMatchTarget, '') AS Tgt,
			COALESCE(m.RrMatchScheduledDate, '') AS SchDate, COALESCE(m.RrMatchScheduledTime, '') AS SchTime,
			COALESCE(m.RrMatchScore, 0) AS Score, COALESCE(m.RrMatchSetScore, 0) AS SetScore,
			COALESCE(m.RrMatchWinLose, 0) AS Win, COALESCE(m.RrMatchTie, 0) AS Tie,
			COALESCE(m.RrMatchTbDecoded, '') AS TbDec, COALESCE(m.RrMatchArrowstring, '') AS Arrows,
			COALESCE(m.RrMatchConfirmed, 0) AS Conf
		FROM RoundRobinGrids g
		LEFT JOIN RoundRobinMatches m ON m.RrMatchTournament=g.RrGridTournament AND m.RrMatchTeam=g.RrGridTeam
			AND m.RrMatchEvent=g.RrGridEvent AND m.RrMatchLevel=g.RrGridLevel AND m.RrMatchGroup=g.RrGridGroup
			AND m.RrMatchRound=g.RrGridRound AND m.RrMatchMatchNo=g.RrGridMatchno
		WHERE g.RrGridTournament=$tourId AND g.RrGridTeam=$team AND g.RrGridLevel>0" . pg_eventFilter('g.RrGridEvent', $events) . "
		ORDER BY g.RrGridEvent, g.RrGridLevel, g.RrGridGroup, g.RrGridRound, g.RrGridMatchno");
	while ($r = safe_fetch($q)) $raw['grid'][] = $r;
	safe_free_result($q);

	return $raw;
}

/** Départages Round Robin d'ianseo (RrLevTieBreakSystem) : en-tête court et nom complet. */
function pg_tbShort($sys) {
	$t = array(1 => 'Sets G.', 2 => 'Pts sets', 3 => 'Cumul', 4 => 'S-O', 5 => 'Diff.', 6 => 'Moy.');
	return isset($t[$sys]) ? $t[$sys] : 'Dép.';
}
function pg_tbName($sys) {
	$t = array(1 => 'nombre de sets gagnés', 2 => 'total des points-sets', 3 => 'cumul des points',
		4 => 'shoot-off', 5 => 'différentiel points gagnés/perdus', 6 => 'moyenne des flèches');
	return isset($t[$sys]) ? $t[$sys] : 'départage';
}
/** Valeur de départage telle qu'ianseo l'affiche (système 6 : moyenne stockée x1000). */
function pg_tbFormat($val, $sys) {
	if (!$sys) return '';
	return $sys == 6 ? number_format(intval($val) / 1000, 3, ',', '') : (string)intval($val);
}

/** Libellé d'origine d'un participant : « Q3 » (qualifications) ou « 1er Poule A ». */
function pg_seedLabel($p, $groupNames) {
	$rank = intval($p->SrcRank);
	if ($rank <= 0) return '';
	if (intval($p->SrcLev) == 0) return 'Q' . $rank;
	$k = $p->Ev . '|' . intval($p->SrcLev) . '|' . intval($p->SrcGrp);
	$g = isset($groupNames[$k]) ? $groupNames[$k] : 'Poule ' . intval($p->SrcGrp);
	return ($rank == 1 ? '1er' : $rank . 'e') . ' ' . $g;
}

/**
 * Met en forme les poules : liste d'épreuves, chacune avec ses poules.
 * Chaque poule : items (position => participant + statistiques), rounds (n => matchs),
 * cross (i => j => case du tableau croisé), finished, targets.
 */
function pg_buildPools($raw) {
	$events = array();
	$groupNames = array();
	foreach ($raw['groups'] as $g) {
		$groupNames[$g->Ev . '|' . intval($g->Lev) . '|' . intval($g->Grp)] = pg_groupName($g->GrName, $g->Grp);
	}

	$parts = array();
	foreach ($raw['parts'] as $p) $parts[$p->Ev . '|' . intval($p->Lev) . '|' . intval($p->Grp)][intval($p->Item)] = $p;
	$grid = array();
	foreach ($raw['grid'] as $m) {
		$grid[$m->Ev . '|' . intval($m->Lev) . '|' . intval($m->Grp)][intval($m->Rnd)][intval($m->MatchNo)] = $m;
	}

	foreach ($raw['groups'] as $g) {
		$key = $g->Ev . '|' . intval($g->Lev) . '|' . intval($g->Grp);
		if (!isset($events[$g->Ev])) {
			$events[$g->Ev] = array(
				'code' => $g->Ev,
				'name' => get_text($g->EvEventName, '', '', true),
				'pools' => array(),
			);
		}
		$setMode = intval($g->MatchMode) == 1;
		$tbSys = array(intval(isset($g->Tb1Sys) ? $g->Tb1Sys : 0), intval(isset($g->Tb2Sys) ? $g->Tb2Sys : 0));

		// Positions : celles des participants, complétées par celles de la grille
		$items = array();
		if (isset($parts[$key])) {
			foreach ($parts[$key] as $it => $p) {
				$items[$it] = array(
					'num' => $it,
					'name' => intval($p->Pid) > 0 ? trim($p->Name) : '',
					'club' => intval($p->Pid) > 0 ? trim($p->Club) : '',
					'seed' => pg_seedLabel($p, $groupNames),
					'empty' => intval($p->Pid) <= 0,
					'rank' => intval($p->GrRank),
					'points' => $p->Points,
					'irm' => intval($p->Irm) > 0 ? trim($p->IrmText) : '',
					'tb1' => pg_tbFormat(isset($p->Tb1) ? $p->Tb1 : 0, $tbSys[0]),
					'tb2' => pg_tbFormat(isset($p->Tb2) ? $p->Tb2 : 0, $tbSys[1]),
					'so' => !empty($p->TiesSO),
					'ct' => !empty($p->TiesCT),
					'tbDec' => isset($p->TbDec) ? trim((string)$p->TbDec, " ,+") : '',
					'levRank' => isset($p->LevRank) ? intval($p->LevRank) : 0,
					'qualified' => isset($p->Qualified) ? (string)$p->Qualified : '',
					'wins' => 0,
					'sum' => 0,
				);
			}
		}
		if (isset($grid[$key])) {
			foreach ($grid[$key] as $byNo) foreach ($byNo as $m) {
				$it = intval($m->Item);
				if ($it > 0 && !isset($items[$it])) {
					$items[$it] = array('num' => $it, 'name' => '', 'club' => '', 'seed' => '', 'empty' => true,
						'rank' => 0, 'points' => '', 'irm' => '', 'tb1' => '', 'tb2' => '', 'so' => false, 'ct' => false,
						'tbDec' => '', 'levRank' => 0, 'qualified' => '', 'wins' => 0, 'sum' => 0);
				}
			}
		}
		ksort($items);

		// Matchs, tour par tour
		$rounds = array();
		$cross = array();
		$targets = array();
		$finished = true;
		if (isset($grid[$key])) {
			ksort($grid[$key]);
			foreach ($grid[$key] as $rnd => $byNo) {
				$pairs = array();
				foreach ($byNo as $no => $m) $pairs[intdiv($no, 2)][$no % 2] = $m;
				ksort($pairs);
				$list = array();
				foreach ($pairs as $pair) {
					$a = isset($pair[0]) ? $pair[0] : null;
					$b = isset($pair[1]) ? $pair[1] : null;
					$ia = $a ? intval($a->Item) : 0;
					$ib = $b ? intval($b->Item) : 0;
					$ref = $a ? $a : $b;
					$sched = pg_schedLabel($ref->SchDate, $ref->SchTime);
					$tg = array();
					foreach (array($a, $b) as $s) if ($s && intval($s->Tgt) > 0) $tg[intval($s->Tgt)] = intval($s->Tgt);
					foreach ($tg as $t) $targets[] = $t;
					sort($tg);
					$match = array('round' => $rnd, 'a' => $ia, 'b' => $ib, 'sched' => $sched,
						'target' => implode('-', $tg), 'state' => 'pending', 'scoreA' => '', 'scoreB' => '',
						'winner' => 0, 'so' => false, 'soText' => '');

					$emptyA = !$ia || !isset($items[$ia]) || $items[$ia]['empty'];
					$emptyB = !$ib || !isset($items[$ib]) || $items[$ib]['empty'];
					$hasA = $a && intval($a->Ath) > 0;
					$hasB = $b && intval($b->Ath) > 0;
					if (!$ia || !$ib || intval($a ? $a->Tie : 0) == 2 || intval($b ? $b->Tie : 0) == 2
						|| (($hasA xor $hasB) && ($emptyA || $emptyB))) {
						// Exempt : une seule position dans la rencontre (ou adversaire absent)
						$match['state'] = 'bye';
						if ($ia && $ib && $a && $b) {
							$match['winner'] = intval($a->Win) ? $ia : (intval($b->Win) ? $ib : ($emptyA ? $ib : $ia));
						} else {
							$match['winner'] = $ia ? $ia : $ib;
						}
						$list[] = $match;
						continue;
					}
					$sa = $setMode ? intval($a->SetScore) : intval($a->Score);
					$sb = $setMode ? intval($b->SetScore) : intval($b->Score);
					$decided = max(intval($a->Win), intval($b->Win), intval($a->Tie), intval($b->Tie)) > 0
						|| (intval($a->Conf) > 0 && intval($b->Conf) > 0);
					$started = $hasA && $hasB && ($a->Arrows !== '' || $b->Arrows !== '' || $sa > 0 || $sb > 0);
					if ($hasA && $hasB && $decided) {
						$match['state'] = 'done';
						$match['winner'] = intval($a->Win) ? $ia : (intval($b->Win) ? $ib : 0);
						$match['so'] = intval($a->Tie) == 1 || intval($b->Tie) == 1;
						if ($match['so'] && (trim($a->TbDec) !== '' || trim($b->TbDec) !== '')) {
							$match['soText'] = trim($a->TbDec) . '–' . trim($b->TbDec);
						}
					} elseif ($started) {
						$match['state'] = 'live';
					}
					if ($match['state'] !== 'pending') {
						$match['scoreA'] = $sa;
						$match['scoreB'] = $sb;
					}
					if ($match['state'] !== 'done') $finished = false;
					if ($match['state'] === 'done') {
						if ($match['winner'] == $ia) $items[$ia]['wins']++;
						if ($match['winner'] == $ib) $items[$ib]['wins']++;
						$items[$ia]['sum'] += $sa;
						$items[$ib]['sum'] += $sb;
					}
					// Cases du tableau croisé, vues depuis chaque ligne
					$cross[$ia][$ib] = array('state' => $match['state'], 'round' => $rnd, 'sched' => $sched,
						'my' => $match['scoreA'], 'opp' => $match['scoreB'],
						'res' => $match['state'] !== 'done' ? '' : ($match['winner'] == $ia ? 'win' : ($match['winner'] ? 'loss' : 'draw')),
						'so' => $match['so'] && $match['winner'] == $ia);
					$cross[$ib][$ia] = array('state' => $match['state'], 'round' => $rnd, 'sched' => $sched,
						'my' => $match['scoreB'], 'opp' => $match['scoreA'],
						'res' => $match['state'] !== 'done' ? '' : ($match['winner'] == $ib ? 'win' : ($match['winner'] ? 'loss' : 'draw')),
						'so' => $match['so'] && $match['winner'] == $ib);
					$list[] = $match;
				}
				// Horaire commun du tour (affiché dans l'en-tête du tour)
				$s = array();
				foreach ($list as $mm) if ($mm['sched'] !== '') $s[$mm['sched']] = true;
				$rounds[$rnd] = array('num' => $rnd, 'sched' => count($s) == 1 ? key($s) : '', 'matches' => $list);
			}
		}
		if (!$rounds) $finished = false;

		// Classement de la poule : rang ianseo, puis sans rang (position), forfaits/IRM à la fin
		$ranking = array();
		foreach ($items as $i => $it) if (!$it['empty']) $ranking[] = $i;
		usort($ranking, function ($a, $b) use ($items) {
			$ka = array($items[$a]['irm'] !== '' ? 1 : 0, $items[$a]['rank'] > 0 ? $items[$a]['rank'] : 9999, $a);
			$kb = array($items[$b]['irm'] !== '' ? 1 : 0, $items[$b]['rank'] > 0 ? $items[$b]['rank'] : 9999, $b);
			return $ka <=> $kb;
		});

		$title = pg_groupName($g->GrName, $g->Grp);
		$events[$g->Ev]['pools'][] = array(
			'key' => $key,
			'level' => intval($g->Lev),
			'levelName' => trim($g->LevName),
			'groupName' => $title,
			'title' => (intval($g->NumLevels) > 1 ? trim($g->LevName) . ' · ' : '') . $title,
			'setMode' => $setMode,
			'tbSys' => $tbSys,
			'items' => $items,
			'ranking' => $ranking,
			'rounds' => $rounds,
			'cross' => $cross,
			'finished' => $finished,
			'targets' => pg_targetsLabel($targets),
		);
	}

	// Classement général d'un niveau (toutes poules confondues), quand ianseo l'a calculé
	foreach ($events as $code => $ev) {
		$byLevel = array();
		foreach ($ev['pools'] as $pi => $p) $byLevel[$p['level']][] = $pi;
		$events[$code]['general'] = array();
		foreach ($byLevel as $lev => $pis) {
			if (count($pis) < 2) continue;
			$rows = array();
			$finished = true;
			foreach ($pis as $pi) {
				$p = $ev['pools'][$pi];
				if (!$p['finished']) $finished = false;
				foreach ($p['ranking'] as $i) {
					$it = $p['items'][$i];
					if ($it['levRank'] > 0) $rows[] = array('pool' => $p['groupName'], 'item' => $it);
				}
			}
			if (!$rows) continue;
			usort($rows, function ($a, $b) {
				return array($a['item']['levRank'], $a['pool']) <=> array($b['item']['levRank'], $b['pool']);
			});
			$p0 = $ev['pools'][$pis[0]];
			$events[$code]['general'][] = array(
				'title' => 'Classement général à l\'issue des poules' . (count($byLevel) > 1 ? ' · ' . $p0['levelName'] : ''),
				'tbSys' => $p0['tbSys'],
				'finished' => $finished,
				'rows' => $rows,
			);
		}
	}
	return array_values($events);
}

// ── Dessin PDF ────────────────────────────────────────────────────────────────

/** Coupe un texte pour qu'il tienne dans $w mm (police courante), avec « … ». */
function pg_fit($pdf, $txt, $w) {
	$txt = (string)$txt;
	if ($w <= 0) return '';
	if ($pdf->GetStringWidth($txt) <= $w) return $txt;
	while ($txt !== '' && $pdf->GetStringWidth($txt . '…') > $w) $txt = mb_substr($txt, 0, -1, 'UTF-8');
	return $txt . '…';
}

/** Largeurs et hauteurs d'un bloc « poule » pour une largeur disponible et une échelle. */
function pg_blockGeometry($pool, $width, $s) {
	$n = max(1, count($pool['items']));
	$g = array('s' => $s);
	$g['wNum'] = 7 * $s;
	// Scores en sets (« 6–2 ») ou en points cumulés (« 290–288 », plus large)
	$g['wSc'] = (!empty($pool['setMode']) ? ($n > 6 ? 10 : 11.5) : ($n > 6 ? 13 : 15)) * $s;
	$g['wStat'] = array(8 * $s, 10 * $s, 9 * $s, 10 * $s); // V, Sets/Total, Pts, Rang
	$fixed = $g['wNum'] + $n * $g['wSc'] + array_sum($g['wStat']);
	$g['wName'] = min(62 * $s, max(34 * $s, $width - $fixed));
	$g['tableW'] = $fixed + $g['wName'];
	$g['hTitle'] = 7 * $s;
	$g['hHead'] = 5.5 * $s;
	$g['hRow'] = 8.5 * $s;
	$g['hLine'] = 4.6 * $s;
	$g['gap'] = 3 * $s;
	// Programme : sur deux colonnes si la place le permet
	$g['listCols'] = $width >= 240 ? 2 : 1;
	$g['listW'] = ($width - ($g['listCols'] - 1) * 6) / $g['listCols'];
	$cols = pg_splitRounds($pool['rounds'], $g['listCols']);
	$hList = 0;
	foreach ($cols as $c) {
		$lines = 1; // en-tête du tableau
		foreach ($c as $rd) $lines += 1 + count($rd['matches']);
		$hList = max($hList, $lines * $g['hLine']);
	}
	$g['cols'] = $cols;
	$g['hList'] = $hList;
	// Classement de la poule sous le programme
	$g['rankW'] = min($width, 190 * $s);
	$g['hRank'] = $pool['ranking'] ? pg_rankingHeight(count($pool['ranking']), $s) : 0;
	$g['height'] = $g['hTitle'] + $g['hHead'] + $n * $g['hRow'] + ($hList ? $g['gap'] + $hList : 0)
		+ ($g['hRank'] ? $g['gap'] + $g['hRank'] : 0);
	return $g;
}

/** Hauteur d'un tableau de classement de $rows lignes (titre + en-tête + lignes). */
function pg_rankingHeight($rows, $s) {
	return 4.8 * $s + 4.6 * $s + $rows * 4.9 * $s;
}

/**
 * Tableau de classement. $rows : liste de array('item' => participant, 'pool' => nom de poule ou null).
 * $general : classement d'un niveau toutes poules confondues (colonnes Poule et Rg poule en plus).
 */
function pg_drawRanking($pdf, $title, $rows, $tbSys, $finished, $x, $y, $w, $s, $general = false) {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$hT = 4.8 * $s;
	$hH = 4.6 * $s;
	$hR = 4.9 * $s;
	$fs = 7.5 * $s;

	// Colonnes présentes selon les données
	$anySo = false;
	$anyQ = false;
	foreach ($rows as $r) {
		if ($r['item']['so'] || $r['item']['ct'] || $r['item']['tbDec'] !== '') $anySo = true;
		if ($r['item']['qualified'] !== '') $anyQ = true;
	}
	$cols = array();
	$cols[] = array('k' => 'rank', 't' => 'Rg', 'w' => 9, 'a' => 'C');
	if ($general) {
		$cols[] = array('k' => 'pool', 't' => 'Poule', 'w' => 22, 'a' => 'L');
		$cols[] = array('k' => 'grRank', 't' => 'Rg P.', 'w' => 10, 'a' => 'C');
	} else {
		$cols[] = array('k' => 'num', 't' => '#', 'w' => 7, 'a' => 'C');
	}
	$cols[] = array('k' => 'name', 't' => 'Nom', 'w' => 0, 'a' => 'L');
	$cols[] = array('k' => 'club', 't' => 'Club', 'w' => 0, 'a' => 'L');
	$cols[] = array('k' => 'wins', 't' => 'V', 'w' => 8, 'a' => 'C');
	$cols[] = array('k' => 'points', 't' => 'Pts', 'w' => 9, 'a' => 'C');
	if ($tbSys[0]) $cols[] = array('k' => 'tb1', 't' => pg_tbShort($tbSys[0]), 'w' => 13, 'a' => 'C');
	if ($tbSys[1]) $cols[] = array('k' => 'tb2', 't' => pg_tbShort($tbSys[1]), 'w' => 13, 'a' => 'C');
	if ($anySo) $cols[] = array('k' => 'so', 't' => 'Barrage', 'w' => 16, 'a' => 'C');
	if ($anyQ) $cols[] = array('k' => 'q', 't' => 'Q', 'w' => 7, 'a' => 'C');
	$fixed = 0;
	foreach ($cols as $c) $fixed += $c['w'] * $s;
	$rest = max(40 * $s, $w - $fixed);
	foreach ($cols as $k => $c) {
		$cols[$k]['w'] = $c['w'] ? $c['w'] * $s : ($c['k'] === 'name' ? $rest * 0.58 : $rest * 0.42);
	}

	// Titre (+ rappel des départages à droite)
	$tb = array();
	$tbShort = array();
	foreach ($tbSys as $k => $sys) if ($sys) {
		$tb[] = pg_tbShort($sys) . ' = ' . pg_tbName($sys);
		$tbShort[] = pg_tbShort($sys);
	}
	$pdf->SetLineStyle(array('width' => 0.2, 'color' => array(80, 80, 80), 'dash' => 0));
	$pdf->SetFillColor(225);
	$pdf->SetFont($font, 'B', 8.5 * $s);
	$pdf->SetXY($x, $y);
	$tTxt = $title . ($finished ? '' : ' (provisoire)');
	$pdf->Cell($w, $hT, ' ' . $tTxt, 'LTR', 0, 'L', true);
	if ($tb) {
		$tw = $pdf->GetStringWidth(' ' . $tTxt) + 3;
		$pdf->SetFont($font, '', 6.3 * $s);
		$pdf->SetXY($x + $tw, $y);
		// Texte complet si la place le permet, sinon seulement l'ordre des départages (mêmes abréviations que les colonnes)
		$avail = $w - $tw - 1.5;
		$tbTxt = 'Départages : ' . implode(', puis ', $tb);
		if ($pdf->GetStringWidth($tbTxt) > $avail) $tbTxt = 'Départages : ' . implode(' puis ', $tbShort);
		$pdf->Cell($w - $tw - 0.5, $hT, pg_fit($pdf, $tbTxt, $avail), 0, 0, 'R');
	}
	$y += $hT;

	// En-tête
	$pdf->SetFillColor(242);
	$pdf->SetFont($font, 'B', $fs * 0.95);
	$pdf->SetXY($x, $y);
	foreach ($cols as $c) $pdf->Cell($c['w'], $hH, $c['t'], 1, 0, $c['a'] === 'L' ? 'L' : 'C', true);
	$y += $hH;

	// Lignes
	foreach ($rows as $r) {
		$it = $r['item'];
		$pdf->SetXY($x, $y);
		foreach ($cols as $c) {
			$bold = false;
			switch ($c['k']) {
				case 'rank':
					$v = $general ? ($it['levRank'] ?: '') : ($it['irm'] !== '' ? $it['irm'] : ($it['rank'] ?: ''));
					$bold = true;
					break;
				case 'pool': $v = $r['pool']; break;
				case 'grRank': $v = $it['irm'] !== '' ? $it['irm'] : ($it['rank'] ?: ''); break;
				case 'num': $v = $it['num']; break;
				case 'name': $v = $it['name']; $bold = true; break;
				case 'club': $v = $it['club']; break;
				case 'wins': $v = $it['irm'] !== '' ? '' : $it['wins']; break;
				case 'points': $v = $it['irm'] !== '' ? '' : $it['points']; $bold = true; break;
				case 'tb1': $v = $it['irm'] !== '' ? '' : $it['tb1']; break;
				case 'tb2': $v = $it['irm'] !== '' ? '' : $it['tb2']; break;
				case 'so':
					$v = $it['tbDec'] !== '' ? $it['tbDec'] : ($it['so'] ? 'S-O' : ($it['ct'] ? 'pile/face' : ''));
					break;
				case 'q': $v = $it['qualified']; $bold = true; break;
				default: $v = '';
			}
			$pdf->SetFont($font, $bold ? 'B' : '', $fs);
			$pdf->Cell($c['w'], $hR, pg_fit($pdf, (string)$v, $c['w'] - 1), 1, 0, $c['a'] === 'L' ? 'L' : 'C');
		}
		$y += $hR;
	}
	return $y;
}

/** Répartit les tours en $k colonnes de hauteurs proches (ordre conservé). */
function pg_splitRounds($rounds, $k) {
	$rounds = array_values($rounds);
	if ($k <= 1 || count($rounds) <= 1) return array($rounds);
	$total = 0;
	foreach ($rounds as $rd) $total += 1 + count($rd['matches']);
	$cols = array(array());
	$acc = 0;
	foreach ($rounds as $rd) {
		$sz = 1 + count($rd['matches']);
		if (count($cols) < $k && $acc > 0 && $acc + $sz / 2 > $total / $k * count($cols)) $cols[] = array();
		$cols[count($cols) - 1][] = $rd;
		$acc += $sz;
	}
	return $cols;
}

/** Hachures d'une case de la diagonale. */
function pg_hatch($pdf, $x, $y, $w, $h) {
	$pdf->SetFillColor(215);
	$pdf->Rect($x, $y, $w, $h, 'F');
	$pdf->SetLineStyle(array('width' => 0.15, 'color' => array(150, 150, 150), 'dash' => 0));
	$step = 1.6;
	for ($d = $step; $d < $w + $h; $d += $step) {
		// segment de la droite x + (y' - y) = x + d, limité au rectangle
		$x1 = $x + min($d, $w);
		$y1 = $y + max(0, $d - $w);
		$x2 = $x + max(0, $d - $h);
		$y2 = $y + min($d, $h);
		$pdf->Line($x1, $y1, $x2, $y2);
	}
}

/** Dessine un bloc « poule » en ($x, $y), largeur $width, géométrie $g. */
function pg_drawPool($pdf, $pool, $x, $y, $width, $g) {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$s = $g['s'];
	$items = $pool['items'];
	$nums = array_keys($items);
	$black = array('width' => 0.2, 'color' => array(80, 80, 80), 'dash' => 0);

	// Titre
	$pdf->SetFillColor(60);
	$pdf->SetTextColor(255);
	$pdf->SetFont($font, 'B', 10.5 * $s);
	$pdf->SetXY($x, $y);
	$pdf->Cell($width * 0.6, $g['hTitle'], ' ' . $pool['title'], 0, 0, 'L', true);
	$pdf->SetFont($font, '', 8.5 * $s);
	$pdf->Cell($width * 0.4, $g['hTitle'], $pool['targets'] . ' ', 0, 0, 'R', true);
	$pdf->SetTextColor(0);
	$y += $g['hTitle'];

	// En-tête du tableau croisé
	$pdf->SetLineStyle($black);
	$pdf->SetFillColor(238);
	$pdf->SetFont($font, 'B', 7.5 * $s);
	$cx = $x;
	$pdf->SetXY($cx, $y);
	$pdf->Cell($g['wNum'], $g['hHead'], '#', 1, 0, 'C', true);
	$hasClub = false;
	foreach ($items as $it) if ($it['club'] !== '') $hasClub = true;
	$pdf->Cell($g['wName'], $g['hHead'], $hasClub ? 'Nom · Club' : 'Nom', 1, 0, 'L', true);
	foreach ($nums as $n) $pdf->Cell($g['wSc'], $g['hHead'], $n, 1, 0, 'C', true);
	$heads = array('V', $pool['setMode'] ? 'Sets' : 'Total', 'Pts', 'Rang');
	foreach ($heads as $k => $t) $pdf->Cell($g['wStat'][$k], $g['hHead'], $t, 1, 0, 'C', true);
	$y += $g['hHead'];

	// Lignes
	foreach ($items as $i => $it) {
		$cx = $x;
		$pdf->SetXY($cx, $y);
		$pdf->SetFont($font, 'B', 10 * $s);
		$pdf->Cell($g['wNum'], $g['hRow'], $i, 1, 0, 'C');
		$cx += $g['wNum'];
		// Nom (gras) + club et origine (petit) sur deux lignes
		$pdf->Rect($cx, $y, $g['wName'], $g['hRow']);
		$name = $it['empty'] ? '—' : $it['name'];
		$sub = trim($it['club'] . ($it['club'] !== '' && $it['seed'] !== '' ? ' · ' : '') . $it['seed']);
		$pdf->SetFont($font, 'B', 8.5 * $s);
		$pdf->SetXY($cx + 0.8, $y + 0.6 * $s);
		$pdf->Cell($g['wName'] - 1.6, 4 * $s, pg_fit($pdf, $name, $g['wName'] - 2), 0, 0, 'L');
		if ($sub !== '') {
			$pdf->SetFont($font, '', 6.5 * $s);
			$pdf->SetTextColor(70);
			$pdf->SetXY($cx + 0.8, $y + 4.4 * $s);
			$pdf->Cell($g['wName'] - 1.6, 3.4 * $s, pg_fit($pdf, $sub, $g['wName'] - 2), 0, 0, 'L');
			$pdf->SetTextColor(0);
		}
		$cx += $g['wName'];

		// Cases contre chaque adversaire
		foreach ($nums as $j) {
			$pdf->SetLineStyle($black);
			if ($i == $j) {
				pg_hatch($pdf, $cx, $y, $g['wSc'], $g['hRow']);
				$pdf->SetLineStyle($black);
				$pdf->Rect($cx, $y, $g['wSc'], $g['hRow']);
				$cx += $g['wSc'];
				continue;
			}
			$c = isset($pool['cross'][$i][$j]) ? $pool['cross'][$i][$j] : null;
			$fill = null;
			$txt = '';
			$small = '';
			if ($c) {
				if ($c['state'] === 'done') {
					$fill = $c['res'] === 'win' ? array(214, 239, 217) : ($c['res'] === 'loss' ? array(246, 213, 216) : array(255, 243, 205));
					$txt = $c['my'] . '–' . $c['opp'];
					if ($c['res'] === 'draw') $small = 'nul';
				} elseif ($c['state'] === 'live') {
					$fill = array(217, 232, 251);
					$txt = $c['my'] . '–' . $c['opp'];
					$small = 'en cours';
				} else {
					$small = 'T' . $c['round'] . ($c['sched'] !== '' ? ' ' . substr($c['sched'], -5) : '');
				}
			}
			if ($fill) {
				$pdf->SetFillColor($fill[0], $fill[1], $fill[2]);
				$pdf->Rect($cx, $y, $g['wSc'], $g['hRow'], 'DF');
			} else {
				$pdf->Rect($cx, $y, $g['wSc'], $g['hRow']);
			}
			if ($txt !== '') {
				// Taille réduite si le score ne tient pas dans la case
				$fsSc = 9.5 * $s;
				$pdf->SetFont($font, 'B', $fsSc);
				$tw = $pdf->GetStringWidth($txt);
				if ($tw > $g['wSc'] - 1.2) {
					$fsSc *= ($g['wSc'] - 1.2) / $tw;
					$pdf->SetFont($font, 'B', $fsSc);
				}
				$pdf->SetXY($cx, $y + ($small !== '' ? 0.6 * $s : 0));
				$pdf->Cell($g['wSc'], $small !== '' ? 5 * $s : $g['hRow'], $txt, 0, 0, 'C');
				if (!empty($c['so'])) {
					// petit « B » en exposant, juste après le score centré
					$tw = $pdf->GetStringWidth($txt);
					$pdf->SetFont($font, 'B', 5.5 * $s);
					$pdf->SetXY($cx + ($g['wSc'] + $tw) / 2 - 0.3, $y + ($small !== '' ? 0.6 : 1.4) * $s);
					$pdf->Cell(3, 2.5 * $s, 'B', 0, 0, 'L');
				}
			}
			if ($small !== '') {
				$pdf->SetFont($font, '', 5.8 * $s);
				$pdf->SetTextColor($c && $c['state'] === 'live' ? 20 : 120, $c && $c['state'] === 'live' ? 70 : 120, $c && $c['state'] === 'live' ? 150 : 120);
				$pdf->SetXY($cx, $txt !== '' ? $y + 5.2 * $s : $y);
				$pdf->Cell($g['wSc'], $txt !== '' ? 2.6 * $s : $g['hRow'], $small, 0, 0, 'C');
				$pdf->SetTextColor(0);
			}
			$cx += $g['wSc'];
		}

		// Statistiques
		$pdf->SetLineStyle($black);
		$rank = $it['irm'] !== '' ? $it['irm'] : ($it['rank'] > 0 ? $it['rank'] : '');
		$vals = $it['empty'] ? array('', '', '', '') : array($it['wins'], $it['sum'], $it['points'], $rank);
		foreach ($vals as $k => $v) {
			$pdf->SetXY($cx, $y);
			$pdf->SetFont($font, $k == 3 ? 'B' : '', ($k == 3 ? 11 : 9) * $s);
			$prov = ($k == 3 && $v !== '' && $it['irm'] === '' && !$pool['finished']);
			$pdf->Cell($g['wStat'][$k], $prov ? 6 * $s : $g['hRow'], $v, $prov ? 'LTR' : 1, 0, 'C');
			if ($prov) {
				$pdf->SetFont($font, '', 5.5 * $s);
				$pdf->SetTextColor(110);
				$pdf->SetXY($cx, $y + 5.6 * $s);
				$pdf->Cell($g['wStat'][$k], $g['hRow'] - 5.6 * $s, 'prov.', 'LBR', 0, 'C');
				$pdf->SetTextColor(0);
			}
			$cx += $g['wStat'][$k];
		}
		$y += $g['hRow'];
	}

	// Programme tour par tour
	if ($pool['rounds']) {
		$y += $g['gap'];
		$lx = $x;
		foreach ($g['cols'] as $col) {
			pg_drawRoundList($pdf, $pool, $col, $lx, $y, $g['listW'], $g);
			$lx += $g['listW'] + 6;
		}
		$y += $g['hList'];
	}

	// Classement à l'issue des matchs de la poule
	if ($g['hRank']) {
		$rows = array();
		foreach ($pool['ranking'] as $i) $rows[] = array('item' => $items[$i], 'pool' => null);
		pg_drawRanking($pdf, 'Classement à l\'issue des matchs de poules', $rows, $pool['tbSys'], $pool['finished'],
			$x, $y + $g['gap'], $g['rankW'], $s);
	}
}

/** Programme d'une liste de tours : en-tête, puis « Cible · Match · Score ». */
function pg_drawRoundList($pdf, $pool, $rounds, $x, $y, $w, $g) {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$s = $g['s'];
	$h = $g['hLine'];
	$wT = 13 * $s;
	$wS = 30 * $s;
	$wM = $w - $wT - $wS;
	$fs = 7.5 * $s;
	$line = array('width' => 0.15, 'color' => array(170, 170, 170), 'dash' => 0);

	$pdf->SetFillColor(238);
	$pdf->SetFont($font, 'B', $fs);
	$pdf->SetXY($x, $y);
	$pdf->Cell($wT, $h, 'Cible', 'TB', 0, 'C', true);
	$pdf->Cell($wM, $h, 'Match', 'TB', 0, 'L', true);
	$pdf->Cell($wS, $h, 'Score', 'TB', 0, 'C', true);
	$y += $h;

	$items = $pool['items'];
	$nameOf = function ($n) use ($items) {
		if (!$n || !isset($items[$n])) return '';
		return '(' . $n . ') ' . ($items[$n]['empty'] ? '—' : $items[$n]['name']);
	};

	foreach ($rounds as $rd) {
		$pdf->SetFillColor(247);
		$pdf->SetFont($font, 'B', $fs);
		$pdf->SetXY($x, $y);
		$pdf->Cell($w, $h, ' Tour ' . $rd['num'] . ($rd['sched'] !== '' ? ' · ' . $rd['sched'] : ''), 'T', 0, 'L', true);
		$y += $h;
		foreach ($rd['matches'] as $m) {
			$pdf->SetLineStyle($line);
			$pdf->Line($x, $y + $h, $x + $w, $y + $h);
			$pdf->SetXY($x, $y);
			$pdf->SetFont($font, '', $fs);
			$pdf->Cell($wT, $h, $m['target'], 0, 0, 'C');

			// Match : « (1) A  contre  (4) B », vainqueur en gras
			$mx = $x + $wT;
			$avail = $wM - 1;
			if ($m['state'] === 'bye') {
				$pdf->SetFont($font, 'B', $fs);
				$t = pg_fit($pdf, $nameOf($m['winner']), $avail * 0.7);
				$pdf->SetXY($mx, $y);
				$pdf->Cell($pdf->GetStringWidth($t) + 1, $h, $t, 0, 0, 'L');
				$pdf->SetFont($font, 'I', $fs * 0.9);
				$pdf->SetTextColor(110);
				$pdf->Cell($avail * 0.3, $h, 'exempt', 0, 0, 'L');
				$pdf->SetTextColor(0);
			} else {
				$na = $nameOf($m['a']);
				$nb = $nameOf($m['b']);
				$pdf->SetFont($font, 'I', $fs * 0.9);
				$wSep = $pdf->GetStringWidth(' contre ') + 1;
				$half = ($avail - $wSep) / 2;
				$pdf->SetFont($font, $m['winner'] == $m['a'] && $m['state'] === 'done' ? 'B' : '', $fs);
				$ta = pg_fit($pdf, $na, $half);
				$pdf->SetXY($mx, $y);
				$pdf->Cell($pdf->GetStringWidth($ta) + 0.5, $h, $ta, 0, 0, 'L');
				$pdf->SetFont($font, 'I', $fs * 0.9);
				$pdf->Cell($wSep, $h, 'contre', 0, 0, 'C');
				$pdf->SetFont($font, $m['winner'] == $m['b'] && $m['state'] === 'done' ? 'B' : '', $fs);
				$pdf->Cell($half, $h, pg_fit($pdf, $nb, $half), 0, 0, 'L');
			}

			// Score + état
			$pdf->SetXY($x + $wT + $wM, $y);
			if ($m['state'] === 'done' || $m['state'] === 'live') {
				$sc = $m['scoreA'] . ' – ' . $m['scoreB'];
				$note = $m['state'] === 'live' ? 'en cours' : ($m['so'] ? 'barrage' . ($m['soText'] !== '' ? ' ' . $m['soText'] : '') : '');
				$pdf->SetFont($font, 'B', $fs);
				$wsc = $pdf->GetStringWidth($sc);
				$pdf->SetFont($font, '', $fs * 0.8);
				$wn = $note !== '' ? $pdf->GetStringWidth(' ' . $note) : 0;
				$pdf->SetXY($x + $wT + $wM + max(0, ($wS - $wsc - $wn) / 2), $y);
				$pdf->SetFont($font, 'B', $fs);
				$pdf->Cell($wsc, $h, $sc, 0, 0, 'L');
				if ($note !== '') {
					$pdf->SetFont($font, '', $fs * 0.8);
					$pdf->SetTextColor($m['state'] === 'live' ? 20 : 90, $m['state'] === 'live' ? 70 : 90, $m['state'] === 'live' ? 150 : 90);
					$pdf->Cell($wn, $h, ' ' . $note, 0, 0, 'L');
					$pdf->SetTextColor(0);
				}
			} elseif ($m['state'] === 'pending') {
				$pdf->SetFont($font, '', $fs * 0.85);
				$pdf->SetTextColor(120);
				$pdf->Cell($wS, $h, $rd['sched'] === '' && $m['sched'] !== '' ? $m['sched'] : 'à venir', 0, 0, 'C');
				$pdf->SetTextColor(0);
			}
			$y += $h;
		}
	}
}

/**
 * Dessine toutes les poules d'une épreuve, à partir d'une nouvelle page :
 * deux poules côte à côte si elles tiennent en largeur, sinon une par ligne.
 */
function pg_drawEvent($pdf, $event, $format = 'A4') {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$title = 'Tableaux de poules · ' . $event['code'] . ' – ' . $event['name'];

	$newPage = function ($cont) use ($pdf, $font, $title, $format) {
		$pdf->AddPage('L', $format);
		$pdf->SetAutoPageBreak(false, $pdf->getBreakMargin());
		$pdf->setCellPaddings(0.5, 0, 0.5, 0);
		$y = max($pdf->GetY(), 10);
		$pdf->SetTextColor(0);
		$pdf->SetFillColor(225);
		$pdf->SetLineStyle(array('width' => 0.2, 'color' => array(120, 120, 120), 'dash' => 0));
		$pdf->SetFont($font, 'B', 12);
		$pdf->SetXY(10, $y);
		$pdf->Cell($pdf->getPageWidth() - 20, 7.5, $title . ($cont ? ' (suite)' : ''), 1, 0, 'C', true);
		pg_drawLegend($pdf);
		return $y + 7.5 + 4;
	};

	$W = $pdf->getPageWidth();
	$usable = $W - 20;
	$gapX = 8;
	$y = $newPage(false);
	$top = $y;
	$bottom = $pdf->getPageHeight() - $pdf->getBreakMargin() - 13; // place pour la légende

	// Deux colonnes si toutes les poules de l'épreuve y tiennent en largeur
	$half = ($usable - $gapX) / 2;
	$twoCols = true;
	foreach ($event['pools'] as $p) {
		$g = pg_blockGeometry($p, $half, 1);
		if ($g['wName'] < 36 || $g['tableW'] > $half + 0.01) { $twoCols = false; break; }
	}
	$cols = $twoCols ? 2 : 1;
	$bw = $twoCols ? $half : $usable;

	$col = 0;
	$rowH = 0;
	foreach ($event['pools'] as $p) {
		$g = pg_blockGeometry($p, $bw, 1);
		$avail = $bottom - $top;
		if ($g['height'] > $avail) {
			// Trop haut pour une page : on réduit l'échelle (au minimum 60 %)
			$g = pg_blockGeometry($p, $bw, max(0.6, $avail / $g['height']));
		}
		if ($col == 0 && $y + $g['height'] > $bottom && $y > $top) {
			$y = $newPage(true);
		} elseif ($col > 0 && $y + $g['height'] > $bottom) {
			$y = $newPage(true);
			$col = 0;
			$rowH = 0;
		}
		$x = 10 + $col * ($bw + $gapX);
		pg_drawPool($pdf, $p, $x, $y, $bw, $g);
		$rowH = max($rowH, $g['height']);
		$col++;
		if ($col >= $cols) {
			$col = 0;
			$y += $rowH + 7;
			$rowH = 0;
		}
	}
	if ($col > 0) $y += $rowH + 7;

	// Classement général du niveau (plusieurs poules), sous les tableaux
	if (!empty($event['general'])) {
		foreach ($event['general'] as $gen) {
			$s = 1;
			$h = pg_rankingHeight(count($gen['rows']), $s);
			if ($h > $bottom - $top) $s = max(0.6, ($bottom - $top) / $h);
			$h = pg_rankingHeight(count($gen['rows']), $s);
			if ($y + $h > $bottom) $y = $newPage(true);
			pg_drawRanking($pdf, $gen['title'], $gen['rows'], $gen['tbSys'], $gen['finished'], 10, $y, min($usable, 200), $s, true);
			$y += $h + 7;
		}
	}
}

/** Légende en bas de page (deux lignes), au-dessus du pied de page ianseo. */
function pg_drawLegend($pdf) {
	$font = isset($pdf->FontStd) ? $pdf->FontStd : 'helvetica';
	$y = $pdf->getPageHeight() - $pdf->getBreakMargin() - 9;
	$x = 10;
	$pdf->SetFont($font, '', 7);
	$pdf->SetLineStyle(array('width' => 0.15, 'color' => array(90, 90, 90), 'dash' => 0));
	$items = array(
		array(array(214, 239, 217), 'Victoire (score lu depuis la ligne)'),
		array(array(246, 213, 216), 'Défaite'),
		array(array(255, 243, 205), 'Match nul'),
		array(array(217, 232, 251), 'Match en cours'),
	);
	foreach ($items as $it) {
		$pdf->SetFillColor($it[0][0], $it[0][1], $it[0][2]);
		$pdf->Rect($x, $y + 0.6, 5, 2.8, 'DF');
		$pdf->SetXY($x + 6, $y);
		$w = $pdf->GetStringWidth($it[1]) + 2;
		$pdf->Cell($w, 4, $it[1], 0, 0, 'L');
		$x += 6 + $w + 4;
	}
	$pdf->SetXY(10, $y + 4);
	$pdf->Cell(0, 4, 'B : gagné au barrage · T2 14:30 : match à venir (tour, horaire) · V : victoires · Sets / Total : points marqués · Pts : points de classement · Q / q : qualifié(e) pour le tour suivant · Rang provisoire tant que la poule n\'est pas finie', 0, 0, 'L');
}
