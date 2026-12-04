<?php
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once('Common/pdf/ResultPDF.inc.php');
require_once('Common/Fun_FormatText.inc.php');
require_once('Common/Lib/Fun_PrintOuts.php');
require_once('Common/Lib/ArrTargets.inc.php');
require_once('Common/OrisFunctions.php');
require_once('Common/pdf/PdfChunkLoader.php');

CheckTourSession(true);
checkFullACL(AclQualification, '', AclReadOnly);

// ── Paramètre optionnel : filtre région/département (CoCode LIKE 'XX%' ou 'XXYY%') ──
$coFilter = '';
if (!empty($_REQUEST['CoFilter'])) {
	$_raw = trim($_REQUEST['CoFilter']);
	if (preg_match('/^\d{2}(\d{2})?$/', $_raw)) $coFilter = $_raw;
}

function _applyCoFilter(&$rankData, $cf) {
	if (empty($cf)) return;
	foreach ($rankData['sections'] as &$section) {
		$section['items'] = array_values(array_filter($section['items'], function($item) use ($cf) {
			return isset($item['countryCode']) && strpos($item['countryCode'], $cf) === 0;
		}));
	}
	unset($section);
}

// ── Données ───────────────────────────────────────────────────────────────────
// getDivClasIndividual() liste TOUS les départs (EnIndClEvent=1, "avec tirs multiples").
// Un archer qui tire plusieurs départs (même arme/catégorie) n'a qu'un seul départ
// qui compte pour le classement officiel (EnIndFEvent=1) ; les autres sont ses
// "Tirs Multiples" (EnIndFEvent=0). On ne garde ici que ces derniers.
$PdfData  = getDivClasIndividual();
$rankData = $PdfData->rankData;

$_multiIds = array();
$_rsMulti = safe_r_sql(
	'SELECT EnId FROM Entries'
	. ' WHERE EnTournament=' . StrSafe_DB($_SESSION['TourId'])
	. ' AND EnAthlete=1 AND EnIndFEvent=0'
);
while ($_rowMulti = safe_fetch($_rsMulti)) {
	$_multiIds[intval($_rowMulti->EnId)] = true;
}
safe_free_result($_rsMulti);

if (isset($rankData['sections'])) {
	foreach ($rankData['sections'] as $sectionKey => &$section) {
		if (!isset($section['items'])) continue;

		$section['items'] = array_values(array_filter($section['items'], function($item) use ($_multiIds) {
			return isset($item['id']) && isset($_multiIds[intval($item['id'])]);
		}));

		// Classement non pertinent pour un tir qui ne compte pas → masqué
		foreach ($section['items'] as &$item) {
			$item['rank'] = '';
		}
		unset($item);

		if (!empty($section['items']) && isset($section['meta']['descr']) && strpos($section['meta']['descr'], 'Tirs Multiples') === false) {
			$section['meta']['descr'] .= ' - Tirs Multiples';
		}
	}
	unset($section);

	// Supprimer les catégories sans tir multiple
	foreach ($rankData['sections'] as $sectionKey => $section) {
		if (empty($section['items'])) unset($rankData['sections'][$sectionKey]);
	}
}

_applyCoFilter($rankData, $coFilter);

$PdfData->rankData    = $rankData;
$PdfData->Description = get_text('ResultIndClass', 'Tournament') . ' - Tirs Multiples';

// ── Rendu PDF ─────────────────────────────────────────────────────────────────
if (!isset($isCompleteResultBook))
	$pdf = new ResultPDF($PdfData->Description);
require_once(PdfChunkLoader('DivClasIndividual.inc.php'));
if (!isset($isCompleteResultBook))
	$pdf->Output();
?>
