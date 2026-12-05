<?php
/**
 * Finales d'une épreuve principale, tout dans un seul PDF :
 *   1. les poules Round Robin de l'épreuve et de ses sous-épreuves (s'il y en a) ;
 *   2. le tableau complet, sous-épreuves de classement incluses, une page par tableau
 *      (mise en page : PrnBracketFull.inc.php).
 *
 * Paramètres :
 *   Team=0|1      individuel (défaut) ou équipes
 *   Event[]=CODE  épreuve à imprimer avec toutes ses sous-épreuves ; absent ou "." = toutes
 *   Format=A4|A3  facultatif, pour les tableaux : sinon A4 jusqu'à 32 places, A3 au-delà
 */
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once('Common/pdf/IanseoPdf.php');
require_once('Common/pdf/PdfChunkLoader.php');
require_once('Common/Fun_FormatText.inc.php');
require_once('Common/Fun_Phases.inc.php');
require_once('Common/Lib/Fun_PrintOuts.php');
require_once('Common/Lib/Obj_RankFactory.php');
require_once('Common/OrisFunctions.php');
require_once('Common/CheckPictures.php');
require_once(__DIR__ . '/PrnBracketFull.inc.php');

if (empty($_SESSION['TourId']) && !empty($_REQUEST['TourId'])) CreateTourSession($_REQUEST['TourId']);
$team = empty($_REQUEST['Team']) ? 0 : 1;
checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadOnly);

$tourId = intval($_SESSION['TourId']);

/** Pages Round Robin (classements des poules et matchs) avec le rendu standard d'ianseo. */
function _bfRobinPages($pdf, $codes, $team) {
	$sub = isset($_SESSION['TourLocSubRule']) ? $_SESSION['TourLocSubRule'] : '';
	$PdfData = getRobin(array(
		'team' => $team,
		'includeTeamRank' => ($sub == 'SetFRD12023' or $sub == 'SetFRD12026'),
		'events' => $codes,
	), false, true, true, true);
	$rankData = $PdfData->rankData;
	if (empty($rankData['sections'])) return 0;
	$pdf->SetDefaultColor();
	$pdf->SetLineWidth(0.1);
	$pdf->AddPage('P', $pdf->PageSize);
	include(PdfChunkLoader('RobinResults.inc.php'));
	return 1;
}

// Toutes les épreuves du type (les parentes sont nécessaires même sans tableau)
$evs = array();
$q = safe_r_sql("SELECT EvCode, EvEventName, EvCodeParent, EvCodeParentWinnerBranch, EvFinalFirstPhase, EvWinnerFinalRank, EvElimType, EvNumQualified
	FROM Events
	WHERE EvTournament=$tourId AND EvTeamEvent=$team
	ORDER BY EvProgr, EvCode");
while ($r = safe_fetch($q)) $evs[$r->EvCode] = $r;
safe_free_result($q);

$hasBracket = function ($c) use ($evs) {
	return isset($evs[$c]) && intval($evs[$c]->EvFinalFirstPhase) != 0;
};
$isRobin = function ($c) use ($evs) {
	return isset($evs[$c]) && intval($evs[$c]->EvElimType) == 5;
};
$parentOf = function ($c) use ($evs) {
	$p = (string)$evs[$c]->EvCodeParent;
	return ($p !== '' && $p !== $c && isset($evs[$p])) ? $p : '';
};
$kids = array();
foreach ($evs as $c => $ev) {
	if (($p = $parentOf($c)) !== '') $kids[$p][] = $c;
}

// Épreuves demandées ; par défaut toutes les épreuves principales
$asked = array();
if (isset($_REQUEST['Event'])) {
	foreach ((array)$_REQUEST['Event'] as $e) {
		if ($e === '.') {
			$asked = array();
			break;
		}
		if (isset($evs[$e])) $asked[] = $e;
	}
}
if (!$asked) {
	foreach ($evs as $c => $ev) {
		if ($parentOf($c) === '') $asked[] = $c;
	}
}
$asked = array_values(array_unique($asked));
// Une épreuve dont une ancêtre est aussi demandée est déjà imprimée avec elle
$asked = array_values(array_filter($asked, function ($c) use ($asked, $parentOf) {
	for ($i = 0, $p = $parentOf($c); $p !== '' && $i < 20; $i++, $p = $parentOf($p)) {
		if (in_array($p, $asked, true)) return false;
	}
	return true;
}));

// Pour chaque épreuve : ses Round Robin, puis ses tableaux (le premier tableau
// rencontré en descendant dessine toutes ses sous-épreuves)
$plan = array();
$seen = array();
foreach ($asked as $a) {
	$robin = array();
	$brackets = array();
	$queue = array($a);
	for ($i = 0; $i < count($queue) && $i < 500; $i++) {
		$c = $queue[$i];
		if (isset($seen[$c])) continue;
		$seen[$c] = true;
		if ($isRobin($c)) $robin[] = $c;
		if (!empty($kids[$c])) foreach ($kids[$c] as $k) $queue[] = $k;
	}
	$queue = array($a);
	for ($i = 0; $i < count($queue) && $i < 500; $i++) {
		$c = $queue[$i];
		if ($hasBracket($c)) {
			$brackets[] = $c;
		} elseif (!empty($kids[$c])) {
			foreach ($kids[$c] as $k) $queue[] = $k;
		}
	}
	if ($robin || $brackets) $plan[] = array('robin' => $robin, 'brackets' => $brackets);
}

// Données des tableaux : épreuves dessinées, leurs sous-épreuves et leurs ancêtres (pour les BYE)
$codes = array();
foreach ($plan as $p) {
	foreach ($p['brackets'] as $c) {
		$stack = array($c);
		while ($stack) {
			$x = array_pop($stack);
			if (isset($codes[$x])) continue;
			$codes[$x] = true;
			if (!empty($kids[$x])) foreach ($kids[$x] as $k) $stack[] = $k;
		}
		for ($i = 0, $p2 = $parentOf($c); $p2 !== '' && $i < 20; $i++, $p2 = $parentOf($p2)) $codes[$p2] = true;
	}
}
$codes = array_values(array_filter(array_keys($codes), $hasBracket));

$sections = array();
$lastUpdate = '';
if ($codes) {
	$PdfData = $team
		? getBracketsTeams($codes, false, true, false, false)
		: getBracketsIndividual($codes, false, true, false, false);
	if (!empty($PdfData->rankData['sections'])) $sections = $PdfData->rankData['sections'];
	$lastUpdate = isset($PdfData->LastUpdate) ? $PdfData->LastUpdate : '';
}

// Titre du document : l'épreuve imprimée, ou un titre général si plusieurs
$docTitle = $team ? 'Finales par équipes' : 'Finales individuelles';
if (count($asked) == 1) {
	$docTitle .= ' - ' . $asked[0] . ' - ' . get_text($evs[$asked[0]]->EvEventName, '', '', true);
}
$pdf = new IanseoPdf($docTitle, false);
$pdf->setDocUpdate($lastUpdate);
$pdf->startPageGroup();

// Drapeaux des clubs : ianseo les extrait de la base vers TV/Photos (CheckPictures),
// comme pour les feuilles de marque et les dossards ; pas de drapeau si le club n'en a pas
$flagFor = null;
if ($sections) {
	CheckPictures();
	$flagBase = $CFG->DOCUMENT_PATH . 'TV/Photos/' . $_SESSION['TourCodeSafe'];
	$flagCache = array();
	$flagFor = function ($coCode) use ($flagBase, &$flagCache) {
		if (!array_key_exists($coCode, $flagCache)) {
			$flagCache[$coCode] = null;
			if (is_file($f = $flagBase . '-Fl-' . $coCode . '.jpg')) {
				$flagCache[$coCode] = array($f, 'JPG');
			} elseif (is_file($f = $flagBase . '-FlSvg-' . $coCode . '.svg')) {
				$flagCache[$coCode] = array($f, 'SVG');
			}
		}
		return $flagCache[$coCode];
	};
}

$format = (isset($_REQUEST['Format']) && in_array($_REQUEST['Format'], array('A4', 'A3'), true)) ? $_REQUEST['Format'] : '';
$pages = 0;
foreach ($plan as $p) {
	if ($p['robin']) $pages += _bfRobinPages($pdf, $p['robin'], $team);
	foreach ($p['brackets'] as $c) {
		$model = bf_buildModel($evs, $sections, $c, $team, $flagFor);
		if (!$model) continue;
		bf_drawPage($pdf, $model, $format ? $format : bf_paperFor($model, $pdf->PageSize));
		$pages++;
	}
}

if (!$pages) {
	$pdf->AddPage('L');
	$pdf->SetFont($pdf->FontStd, '', 11);
	$pdf->Cell(0, 10, 'Aucun tableau ni Round Robin à imprimer.', 0, 1, 'C');
}

if (!empty($_REQUEST['TourId'])) EraseTourSession();

$pdf->Output('Finales.pdf', 'I');
