<?php
/**
 * Résultats de qualification par Ronde (individuels, ou par équipes avec Team=1).
 *
 * Objets ianseo standard : getQualificationIndividual() / getQualificationTeam(), ResultPDF et les
 * rendus QualIndividual / QualTeam. Pour chaque Ronde : seulement les archers (équipes) de ses
 * structures, places renumérotées dans le PDF (rien n'est modifié dans ianseo), un bandeau titre
 * avec le nom de la Ronde (aussi en pied de page), sans la mention « Après N flèches », le nombre
 * de participants de la Ronde à droite du titre de chaque épreuve, et le rappel des structures de
 * la Ronde à la fin de ses résultats.
 *
 * Paramètres :
 *   Ronde   = identifiant d'une Ronde enregistrée, ou « all » (toutes, à la suite)
 *   Def     = Rondes en JSON [{name, codes}] quand elles sont gardées dans le navigateur
 *   Team    = 1 pour les équipes
 *   CutRank = N : seulement les N premières places de chaque épreuve dans la Ronde
 */
require_once(dirname(dirname(dirname(dirname(__FILE__)))) . '/config.php');
require_once('Common/pdf/ResultPDF.inc.php');
require_once('Common/Fun_FormatText.inc.php');
require_once('Common/Lib/Fun_PrintOuts.php');
require_once('Common/Lib/ArrTargets.inc.php');
require_once('Common/OrisFunctions.php');
require_once('Common/pdf/PdfChunkLoader.php');
require_once(__DIR__ . '/PrnRonde.inc.php');

/**
 * ResultPDF d'ianseo inchangé, plus le nombre de participants de la Ronde tout à droite du titre de
 * chaque épreuve (à gauche de « Continue » sur les pages de suite).
 * Le titre d'une épreuve est écrit par le rendu ianseo (standard ou propre au règlement, ex. FR)
 * avec Cell(0, 6, titre, 1, 1, 'C', …) : on le reconnaît ici, quel que soit le rendu utilisé.
 */
class RdResultPDF extends ResultPDF {
	public $rdTeam = false;
	private $rdCounts = array();  // titre de l'épreuve => nombre de participants de la Ronde
	private $rdPending = null;    // titre d'épreuve écrit, nombre pas encore placé

	function rdSetCounts($rankData) {
		$this->rdCounts = array();
		$this->rdPending = null;
		foreach ($rankData['sections'] as $s) {
			if (isset($s['meta']['descr'], $s['meta']['rdCount'])) $this->rdCounts[(string)$s['meta']['descr']] = intval($s['meta']['rdCount']);
		}
	}

	public function Cell($w, $h = 0, $txt = '', $border = 0, $ln = 0, $align = '', $fill = 0, $link = '', $stretch = 1, $ignore_min_height = false, $calign = 'T', $valign = 'M') {
		$pending = $this->rdPending;
		$this->rdPending = null;
		// juste après le titre : soit « Continue » (le nombre se place à sa gauche), soit autre chose
		$isContinue = $pending && $h == 6 && $align === 'R' && (string)$txt === (string)$this->Continue;
		if ($pending && !$isContinue) $this->rdDrawCount($pending, 0);
		$reserve = $isContinue ? $this->GetStringWidth((string)$txt) + 3 : 0;
		$ret = parent::Cell($w, $h, $txt, $border, $ln, $align, $fill, $link, $stretch, $ignore_min_height, $calign, $valign);
		if ($isContinue) $this->rdDrawCount($pending, $reserve);
		if (!$pending && $this->rdCounts && $h == 6 && $border == 1 && $ln == 1 && $align === 'C' && isset($this->rdCounts[(string)$txt])) {
			$this->rdPending = array('n' => $this->rdCounts[(string)$txt], 'y' => $this->GetY() - 6, 'page' => $this->getPage());
		}
		return $ret;
	}

	private function rdDrawCount($p, $reserve) {
		$x = $this->GetX();
		$y = $this->GetY();
		$page = $this->getPage();
		$font = array($this->FontFamily, $this->FontStyle, $this->FontSizePt);
		if ($page != $p['page']) $this->setPage($p['page']);
		$this->SetFont($this->FontStd, '', 8);
		$this->SetXY($this->lMargin, $p['y']);
		$right = $this->getPageWidth() - $this->rMargin - $reserve;
		$txt = $p['n'] . ($this->rdTeam ? ' équipe' : ' archer') . ($p['n'] > 1 ? 's' : '');
		parent::Cell($right - $this->lMargin, 6, $txt, 0, 0, 'R', 0, '', 0);
		if ($page != $p['page']) $this->setPage($page);
		$this->SetFont($font[0], $font[1], $font[2]);
		$this->SetXY($x, $y);
	}
}

CheckTourSession(true);
$team = !empty($_REQUEST['Team']);
checkFullACL($team ? AclTeams : AclQualification, '', AclReadOnly);

$cutRank = (isset($_REQUEST['CutRank']) && is_numeric($_REQUEST['CutRank']) && intval($_REQUEST['CutRank']) > 0)
	? intval($_REQUEST['CutRank']) : 0;

// ── Rondes à imprimer ─────────────────────────────────────────────────────────
$rondes = array();
if (isset($_REQUEST['Def'])) {
	$rondes = rd_parseDef((string)$_REQUEST['Def']);
} else {
	$want = isset($_REQUEST['Ronde']) ? (string)$_REQUEST['Ronde'] : 'all';
	$data = rd_load(rd_fileKey($_SESSION['TourCode'], $_SESSION['TourId']));
	foreach ($data['rondes'] as $r) {
		if ($want === 'all' || $r['id'] === $want) $rondes[] = $r;
	}
}

// ── Classement ianseo du concours complet (lu une fois) ───────────────────────
$PdfData = $team ? getQualificationTeam() : getQualificationIndividual();
$fullRank = $PdfData->rankData;
$desc = $PdfData->Description;
$clubNames = rd_clubNames($_SESSION['TourId']);

$names = array();
foreach ($rondes as $r) $names[] = $r['name'];
$pdf = new RdResultPDF(($names ? implode(', ', $names) . ' – ' : '') . $desc);
$pdf->rdTeam = $team;

if (!$rondes) {
	$pdf->SetFont($pdf->FontStd, '', 11);
	$pdf->Cell(0, 10, 'Aucune Ronde à imprimer.', 0, 1, 'C');
}

foreach ($rondes as $i => $ronde) {
	if ($i > 0) $pdf->AddPage(); // la page précédente garde le pied de page de sa Ronde
	$pdf->Titolo = $ronde['name'] . ' – ' . $desc;

	$present = array();
	foreach ($ronde['codes'] as $c) if (isset($clubNames[$c])) $present[] = $clubNames[$c];
	natcasesort($present);
	rd_drawTitle($pdf, $ronde['name'], $desc . ($cutRank ? ' – ' . $cutRank . ' premières places' : ''));

	$rankData = $fullRank;
	rd_filterRank($rankData, $ronde['codes'], $cutRank);
	if (empty($rankData['sections'])) {
		$pdf->SetFont($pdf->FontStd, 'I', 10);
		$pdf->Cell(0, 8, $team ? 'Aucune équipe de cette Ronde dans les classements par équipes.'
			: 'Aucun archer de cette Ronde dans les classements individuels.', 0, 1, 'C');
	} else {
		$PdfData->rankData = $rankData;
		$pdf->rdSetCounts($rankData);
		include(PdfChunkLoader($team ? 'QualTeam.inc.php' : 'QualIndividual.inc.php'));
	}
	rd_drawClubs($pdf, array_values($present)); // rappel des structures de la Ronde, à la fin
}

$pdf->Output('Rondes.pdf');
