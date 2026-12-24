<?php
/**
 * PDF of the target face order, as typed in the order modal shared by the
 * Qualification and Final pages. POST rows = JSON [{face, qty, coeff, sessions}],
 * sessions = JSON [label, ...] (Qualification only: quantity per session).
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');
require_once('Common/pdf/IanseoPdf.php');

CheckTourSession(true);
// Same page rights as the two screens showing the modal
if (!hasACL(AclQualification, AclReadOnly)) {
    checkACL(AclCompetition, AclReadOnly);
}

require_once(dirname(__DIR__) . '/Qualification/models.php');
require_once(dirname(__DIR__) . '/Qualification/pdf.inc.php');

$rows = json_decode($_POST['rows'] ?? '', true);
if (!is_array($rows)) $rows = [];
$sessions = json_decode($_POST['sessions'] ?? '', true);
$sessions = is_array($sessions) ? array_values($sessions) : [];
$nbSess   = count($sessions);

// Picture of each face, by the label shown in the modal. Qualification labels come
// from the tournament's target faces, Final labels from the finals events
// (their own target type and size): both are indexed, named as each screen does.
$faces = [];
$addFace = function (string $targetName, int $diameter, string $fallbackName) use (&$faces) {
    $key           = $targetName . '-' . $diameter;
    $b             = new QP_Blason();
    $b->name       = $fallbackName;
    $b->alias      = QP_Blason::aliasForKey($key);
    $b->targetName = $targetName;
    $b->svgFile    = QP_Blason::svgForKey($key);
    $b->imgTaille  = QP_Blason::tailleForKey($key);
    // Keep the largest face sharing a label, as the summary does
    $alias = $b->displayName();
    if (!isset($faces[$alias]) || $b->imgTaille > $faces[$alias]->imgTaille) $faces[$alias] = $b;
};

$tourId = intval($_SESSION['TourId']);
$rs = safe_r_sql("SELECT TF.TfName, TF.TfW1, T.TarDescr
                  FROM TargetFaces TF
                  INNER JOIN Targets T ON T.TarId = TF.TfT1
                  WHERE TF.TfTournament = $tourId
                  ORDER BY TF.TfId");
while ($r = safe_fetch($rs)) {
    $addFace($r->TarDescr, intval($r->TfW1), $r->TfName);
}
$rs = safe_r_sql("SELECT E.EvTargetSize, T.TarDescr
                  FROM Events E
                  INNER JOIN Targets T ON T.TarId = E.EvFinalTargetType
                  WHERE E.EvTournament = $tourId AND E.EvFinalFirstPhase != 0");
while ($r = safe_fetch($rs)) {
    // Same fallback label as Final/ajax.php (getTargetFaces)
    $addFace($r->TarDescr, intval($r->EvTargetSize), get_text($r->TarDescr) . ' ' . intval($r->EvTargetSize) . 'cm');
}

// The order modal is shared: say which screen the quantities come from
$scope = ($_GET['scope'] ?? '') === 'final' ? get_text('Finals', 'Tournament') : get_text('QualRound');
$title = qp_pdf_text(get_text('OrderFaces', 'DragDropTarget') . ' — ' . $scope);

$pdf = new IanseoPdf($title, $nbSess <= 4);   // landscape beyond 4 sessions
$pdf->setDocUpdate(date('Y-m-d H:i:s'));
$pdf->SetAutoPageBreak(false);
// The ianseo footer numbers pages within a page group
$pdf->startPageGroup();

// Columns: picture, face, [sessions, their total], quantity, coeff, total.
// The face name takes what the other columns leave.
$numbers = $nbSess ? [18, 14, 18] : [25, 25, 25];
if ($nbSess) {
    $sessW = min(20, (($nbSess <= 4 ? 190 : 277) - 20 - 40 - 20 - array_sum($numbers)) / $nbSess);
    $numbers = array_merge(array_fill(0, $nbSess, $sessW), [20], $numbers);
}
$picW   = $nbSess ? 20 : 26;
$nameW  = $pdf->getPageWidth() - 2 * IanseoPdf::sideMargin - $picW - array_sum($numbers);
$widths = array_merge([$picW, $nameW], $numbers);

// New page with the title and the table header
$newPage = function () use ($pdf, $title, $widths) {
    $pdf->AddPage();
    qp_pdf_title($pdf, $title);
    $pdf->SetFont($pdf->FontStd, 'B', 9);
    global $sessions;
    $heads = array_merge([get_text('TargetFace'), get_text('FaceType', 'DragDropTarget')],
        $sessions ? array_merge($sessions, [get_text('Total') . ' ' . get_text('Session')]) : [],
        [get_text('Quantity', 'DragDropTarget'), get_text('Coeff', 'DragDropTarget'), get_text('Total')]);
    foreach ($heads as $i => $head) {
        $pdf->Cell($widths[$i], 8, qp_pdf_text($head), 1, 0, 'C', 1);
    }
    $pdf->Ln();
};

$newPage();
$grandTotal = 0;

foreach ($rows as $row) {
    $name  = trim((string)($row['face'] ?? ''));
    $qty   = (float)($row['qty'] ?? 0);
    $coeff = (float)($row['coeff'] ?? 0);
    $total = round($qty * $coeff);
    if ($total == 0) continue; // nothing to order: not printed
    $grandTotal += $total;

    // A row added or renamed by hand has no picture
    $blason = $faces[$name] ?? null;
    $ratio  = $blason ? qp_pdf_ratio($blason->svgFile) : 1;
    $size   = $blason ? min($blason->imgTaille * 0.22, $widths[0] - 2, 26 / $ratio) : 0;
    $rowH   = max($size * $ratio + 3, 9);
    if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 20) $newPage();

    $y = $pdf->GetY();
    $pdf->SetX(IanseoPdf::sideMargin);
    $pdf->Cell($widths[0], $rowH, '', 1);
    if ($blason) {
        qp_pdf_face($pdf, $blason->svgFile, IanseoPdf::sideMargin + $widths[0] / 2, $y + ($rowH - $size * $ratio) / 2, $size);
    }
    $pdf->SetXY(IanseoPdf::sideMargin + $widths[0], $y);

    $pdf->SetFont($pdf->FontStd, '', 9);
    if ($blason && $blason->isCO()) $pdf->SetTextColor(204, 0, 0);
    $pdf->Cell($widths[1], $rowH, $name, 1);
    $pdf->SetDefaultColor();
    $col = 2;
    if ($nbSess) {
        // "—" for a row added by hand in the modal
        $values = array_values((array)($row['sessions'] ?? []));
        for ($i = 0; $i < $nbSess; $i++) {
            $pdf->Cell($widths[$col++], $rowH, qp_pdf_text((string)($values[$i] ?? '—')), 1, 0, 'C');
        }
        $pdf->SetFont($pdf->FontStd, 'B', 9);
        $pdf->Cell($widths[$col++], $rowH, is_numeric($values[0] ?? null) ? array_sum(array_map('intval', $values)) : '—', 1, 0, 'C');
        $pdf->SetFont($pdf->FontStd, '', 9);
    }
    $pdf->Cell($widths[$col++], $rowH, $qty, 1, 0, 'C');
    $pdf->Cell($widths[$col++], $rowH, $coeff, 1, 0, 'C');
    $pdf->SetFont($pdf->FontStd, 'B', 9);
    $pdf->Cell($widths[$col], $rowH, $total, 1, 1, 'C', 1);
}

// Grand total row
if ($pdf->GetY() + 8 > $pdf->getPageHeight() - 20) $newPage();
$pdf->SetX(IanseoPdf::sideMargin);
$pdf->SetFont($pdf->FontStd, 'B', 9);
$lastW = $widths[count($widths) - 1];
$pdf->Cell(array_sum($widths) - $lastW, 8, qp_pdf_text(get_text('GrandTotal', 'DragDropTarget')), 1, 0, 'R', 1);
$pdf->Cell($lastW, 8, $grandTotal, 1, 1, 'C', 1);

$pdf->Output('TargetFacesOrder.pdf', 'I');
