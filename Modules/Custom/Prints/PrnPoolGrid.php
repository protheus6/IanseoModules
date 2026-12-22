<?php
/**
 * Tableaux de poules (Round Robin) : pour chaque poule, un tableau croisé
 * « qui contre qui » (scores, victoires, points, rang) et le programme tour par tour.
 * Mise en page et lecture des données : PrnPoolGrid.inc.php.
 *
 * Paramètres :
 *   Team=0|1      individuel (défaut) ou équipes
 *   Event[]=CODE  épreuve(s) à imprimer ; absent ou "." = toutes les épreuves en poules
 */
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once('Common/pdf/IanseoPdf.php');
require_once('Common/Fun_FormatText.inc.php');
require_once(__DIR__ . '/PrnPoolGrid.inc.php');

if (empty($_SESSION['TourId']) && !empty($_REQUEST['TourId'])) CreateTourSession($_REQUEST['TourId']);
$team = empty($_REQUEST['Team']) ? 0 : 1;
checkFullACL($team ? AclTeams : AclIndividuals, '', AclReadOnly);

$events = array();
if (!empty($_REQUEST['Event'])) {
	foreach ((array)$_REQUEST['Event'] as $e) {
		if ($e === '.') {
			$events = array();
			break;
		}
		$e = trim((string)$e);
		if ($e !== '') $events[] = $e;
	}
}

$model = pg_buildPools(pg_fetchPools($_SESSION['TourId'], $team, $events));

$docTitle = 'Tableaux de poules - ' . ($team ? 'Équipes' : 'Individuels');
if (count($model) == 1) $docTitle .= ' - ' . $model[0]['code'] . ' - ' . $model[0]['name'];
$pdf = new IanseoPdf($docTitle, false);
$pdf->startPageGroup();

if (!$model) {
	$pdf->AddPage('L');
	$pdf->SetFont($pdf->FontStd, '', 11);
	$pdf->Cell(0, 10, 'Aucune poule à imprimer.', 0, 1, 'C');
} else {
	foreach ($model as $ev) pg_drawEvent($pdf, $ev, $pdf->PageSize);
}

if (!empty($_REQUEST['TourId'])) EraseTourSession();

$pdf->Output('Poules.pdf', 'I');
