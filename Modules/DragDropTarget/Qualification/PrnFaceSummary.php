<?php
/**
 * PDF of the target face summary of the whole tournament: one line per face,
 * one column per qualification session.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');
require_once('Common/pdf/IanseoPdf.php');

CheckTourSession(true);
checkACL(AclQualification, AclReadOnly);

require_once(__DIR__ . '/models.php');
require_once(__DIR__ . '/pdf.inc.php');

list($matrix, $sessLabels) = qp_blason_matrix($_SESSION['TourId']);

$title = qp_pdf_text(get_text('PrintTargetFacesSummary', 'Tournament') . ' — ' . get_text('QualRound'));

// Landscape as soon as the session columns get too narrow in portrait
$pdf = new IanseoPdf($title, count($sessLabels) <= 5);
$pdf->setDocUpdate(date('Y-m-d H:i:s'));
$pdf->SetAutoPageBreak(false);
// The ianseo footer numbers pages within a page group
$pdf->startPageGroup();

$faceW  = 26;
$typeW  = 52;
$totalW = 18;
$sessW  = (count($sessLabels)
    ? ($pdf->getPageWidth() - 2 * IanseoPdf::sideMargin - $faceW - $typeW - $totalW) / count($sessLabels)
    : 0);
$headH  = 10;

// New page with the title and the table header
$newPage = function () use ($pdf, $title, $sessLabels, $faceW, $typeW, $sessW, $totalW, $headH) {
    $pdf->AddPage();
    qp_pdf_title($pdf, $title);
    $pdf->SetFont($pdf->FontStd, 'B', 8.5);
    $cells = [[$faceW, qp_pdf_text(get_text('TargetFace'))], [$typeW, qp_pdf_text(get_text('Type', 'Tournament'))]];
    foreach ($sessLabels as $label) $cells[] = [$sessW, qp_pdf_text(htmlspecialchars($label))];
    $cells[] = [$totalW, qp_pdf_text(get_text('Total'))];
    $y = $pdf->GetY();
    $x = IanseoPdf::sideMargin;
    foreach ($cells as [$w, $text]) {
        // MultiCell: long session names wrap on two lines
        $pdf->MultiCell($w, $headH, $text, 1, 'C', true, 0, $x, $y, true, 0, false, true, $headH, 'M', true);
        $x += $w;
    }
    $pdf->SetXY(IanseoPdf::sideMargin, $y + $headH);
};

$newPage();

if (empty($matrix)) {
    $pdf->SetFont($pdf->FontStd, 'I', 9);
    $pdf->Cell(0, 8, qp_pdf_text(get_text('NoFaceInvolved', 'DragDropTarget')), 0, 1);
} else {
    $colTotals = array_fill_keys(array_keys($sessLabels), 0);

    foreach ($matrix as $alias => $row) {
        $blason = $row['blason'];
        $ratio  = qp_pdf_ratio($blason->svgFile);
        $size   = min($blason->imgTaille * 0.22, $faceW - 2, 26 / $ratio);
        $rowH   = max($size * $ratio + 3, 9);
        if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 20) $newPage();

        $y = $pdf->GetY();
        $pdf->SetX(IanseoPdf::sideMargin);
        $pdf->Cell($faceW, $rowH, '', 1);
        qp_pdf_face($pdf, $blason->svgFile, IanseoPdf::sideMargin + $faceW / 2, $y + ($rowH - $size * $ratio) / 2, $size);
        $pdf->SetXY(IanseoPdf::sideMargin + $faceW, $y);

        $pdf->SetFont($pdf->FontStd, '', 9);
        if ($blason->isCO()) $pdf->SetTextColor(204, 0, 0);
        $pdf->Cell($typeW, $rowH, qp_pdf_text(htmlspecialchars((string)$alias)), 1);
        $pdf->SetDefaultColor();

        $total = 0;
        foreach ($sessLabels as $sOrder => $label) {
            $qty = $row['sessions'][$sOrder] ?? 0;
            $total += $qty;
            $colTotals[$sOrder] += $qty;
            $pdf->SetFont($pdf->FontStd, $qty > 0 ? 'B' : '', 9);
            if ($qty <= 0) $pdf->SetTextColor(170);
            $pdf->Cell($sessW, $rowH, $qty > 0 ? $qty : '—', 1, 0, 'C');
            $pdf->SetDefaultColor();
        }
        $pdf->SetFont($pdf->FontStd, 'B', 9);
        $pdf->Cell($totalW, $rowH, $total, 1, 1, 'C', 1);
    }

    // Total row
    if ($pdf->GetY() + 8 > $pdf->getPageHeight() - 20) $newPage();
    $pdf->SetX(IanseoPdf::sideMargin);
    $pdf->SetFont($pdf->FontStd, 'B', 9);
    $pdf->Cell($faceW + $typeW, 8, qp_pdf_text(get_text('Total')), 1, 0, 'R', 1);
    foreach ($colTotals as $colTotal) {
        $pdf->Cell($sessW, 8, $colTotal, 1, 0, 'C', 1);
    }
    $pdf->Cell($totalW, 8, array_sum($colTotals), 1, 1, 'C', 1);
}

$pdf->Output('TargetFaces.pdf', 'I');
