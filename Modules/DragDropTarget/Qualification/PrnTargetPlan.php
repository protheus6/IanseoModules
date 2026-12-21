<?php
/**
 * PDF of the qualification target plan for one session (?sessId=N):
 * a target face summary page, then 16 targets per page.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');
require_once('Common/pdf/IanseoPdf.php');

CheckTourSession(true);
checkACL(AclQualification, AclReadOnly);

require_once(__DIR__ . '/models.php');
require_once(__DIR__ . '/pdf.inc.php');

$sessId  = isset($_GET['sessId']) ? intval($_GET['sessId']) : 1;
$session = new QP_Session($_SESSION['TourId'], $sessId);

// Face label (CL, CO, Vegas…) under or above a face; compound faces in red
function qp_pdf_face_label(IanseoPdf $pdf, QP_Blason $blason, float $cx, float $y, bool $faded = false): void
{
    if ($faded) $pdf->SetAlpha(0.3);
    $pdf->SetTextColor($blason->isCO() ? 204 : 85, $blason->isCO() ? 0 : 85, $blason->isCO() ? 0 : 85);
    $pdf->SetFont($pdf->FontStd, 'B', 7);
    $pdf->SetXY($cx - 10, $y);
    // The PDF core font has no "⌀" sign (it prints "?"): use "Ø"
    $pdf->Cell(20, 3, str_replace('⌀', 'Ø', qp_pdf_text($blason->label)), 0, 0, 'C');
    $pdf->SetDefaultColor();
    if ($faded) $pdf->SetAlpha(1);
}

// Largest scale (mm per cm of real face) at which every face of this card fits in it.
// $iw / $zh: width and height of the face zone, same geometry as qp_pdf_cible().
function qp_pdf_cible_scale(QP_Cible $cible, float $iw, float $zh, float $labelH): float
{
    $screen = $iw / 148; // screen px → mm (the card is 148px wide on screen)
    $max    = $screen;
    $fit    = function (QP_Blason $b, float $maxW, float $maxH) use (&$max) {
        $max = min($max, min($maxW, $maxH / qp_pdf_ratio($b->svgFile)) / max(1, $b->imgTaille));
    };
    $layout = $cible->faceLayout();
    switch ($layout['type']) {
        case 'three':
            foreach ($layout['slots'] as $slot) $fit($slot['blason'], $iw / 2, $zh / 2 - $labelH - 1);
            break;
        case 'full':
            $fit($layout['blason'], $iw, min(106 * $screen, $zh - $labelH - 1));
            break;
        case 'columns':
            $colW = $iw / count($layout['columns']);
            foreach ($layout['columns'] as $column) {
                $n = count($column['entries']);
                if (!$n) continue;
                $row = ($column['direction'] === 'row');
                foreach ($column['entries'] as $e) {
                    $fit($e['blason'], $row ? $colW / $n - 0.5 : $colW - 0.5,
                                       $row ? $zh - $labelH - 1 : $zh / $n - $labelH - 0.5);
                }
            }
    }
    return $max;
}

// One target card in the box ($x, $y, $w, $h), faces drawn at $k mm per cm
function qp_pdf_cible(IanseoPdf $pdf, QP_Cible $cible, float $x, float $y, float $w, float $h, float $k): void
{
    // Same status texts and colours as the on-screen card
    static $levels = [
        0 => ['TargetFree',            [0, 68, 136]],
        1 => ['TargetFull',            [40, 130, 60]],
        2 => ['TargetMajority',        [245, 166, 35]],
        3 => ['TargetUnique',          [160, 30, 30]],
        4 => ['TargetMixDistance',     [160, 30, 30]],
        5 => ['TargetWrongTargetFace', [160, 30, 30]],
        6 => ['TargetSameLetter',      [160, 30, 30]],
        7 => ['TargetWChairBackRow',   [160, 30, 30]],
    ];
    [$key, $color] = $levels[$cible->warnLevel] ?? $levels[0];
    $pad = 1;
    $ix  = $x + $pad;
    $iw  = $w - 2 * $pad;

    // Frame and status badge
    $pdf->Rect($x, $y, $w, $h, 'D', ['all' => ['width' => 0.5, 'color' => $color]]);
    $pdf->SetLineStyle(['width' => 0.1, 'color' => [51, 51, 51]]);
    $pdf->SetFillColor($color[0], $color[1], $color[2]);
    $pdf->SetTextColor($cible->warnLevel == 2 ? 0 : 255);
    $pdf->SetFont($pdf->FontStd, 'B', 6.5);
    $pdf->SetXY($ix, $y + $pad);
    $pdf->Cell($iw, 3.5, qp_pdf_text(get_text($key, 'DragDropTarget')), 0, 0, 'C', 1);
    $pdf->SetDefaultColor();

    // Target number (and distance)
    $title = get_text('IskTargetTitle', 'Api', $cible->num);
    if ($cible->distance->name !== '') $title .= ' (' . $cible->distance->name . ')';
    $pdf->SetFont($pdf->FontStd, 'B', 9);
    $pdf->SetXY($ix, $y + 5);
    $pdf->Cell($iw, 4, qp_pdf_text($title), 0, 0, 'C');

    // Column labels
    $v = $cible->vagues;
    if ($cible->is3ArcherH1V2Layout()) {
        $labels = ['B', 'A/C'];
    } elseif (count($v) == 4) {
        $labels = [$v[1]->label . '/' . $v[3]->label, $v[2]->label . '/' . $v[4]->label];
    } else {
        $labels = [implode('/', array_map(fn($vg) => $vg->label, $v))];
    }
    $pdf->SetFont($pdf->FontStd, '', 7.5);
    $pdf->SetXY($ix, $y + 9.5);
    foreach ($labels as $label) {
        $pdf->Cell($iw / count($labels), 3.5, $label, 1, 0, 'C');
    }

    // Face zone
    $zx = $ix;
    $zy = $y + 14;
    $zh = $h - 14 - $pad;
    $pdf->SetFillColor(255, 248, 220); // cornsilk, as on screen
    $pdf->Rect($zx, $zy, $iw, $zh, 'F');
    $pdf->SetDefaultColor();

    $labelH = 3;
    $layout = $cible->faceLayout();

    switch ($layout['type']) {
        case 'three':
            foreach ($layout['slots'] as $slot) {
                $b    = $slot['blason'];
                $ratio = qp_pdf_ratio($b->svgFile);
                $size = $b->imgTaille * $k;
                $cx   = $zx + $iw * ['2/4' => 0.5, '1/3' => 0.25, '3/5' => 0.75][$slot['col']];
                $sy   = $zy + ($slot['row'] == '2' ? $zh / 2 : 0) + ($zh / 2 - $size * $ratio - $labelH) / 2;
                qp_pdf_face($pdf, $b->svgFile, $cx, $sy, $size, $slot['overlay']);
                qp_pdf_face_label($pdf, $b, $cx, $sy + $size * $ratio, $slot['overlay']);
            }
            break;

        case 'full':
            $b    = $layout['blason'];
            $ratio = qp_pdf_ratio($b->svgFile);
            $size = $b->imgTaille * $k;
            $high = $size * $ratio;
            $cx   = $zx + $iw / 2;
            // U11: aligned to the bottom, label above the face
            $sy   = $layout['isU11'] ? $zy + $zh - $high - 0.5 : $zy + ($zh - $high - $labelH) / 2;
            qp_pdf_face($pdf, $b->svgFile, $cx, $sy, $size, $layout['overlay']);
            qp_pdf_face_label($pdf, $b, $cx, $layout['isU11'] ? $sy - $labelH : $sy + $high, $layout['overlay']);
            break;

        case 'columns':
            $colW = $iw / count($layout['columns']);
            foreach ($layout['columns'] as $c => $column) {
                $n = count($column['entries']);
                if (!$n) continue;
                $row = ($column['direction'] === 'row');
                $ratios = array_map(fn($e) => qp_pdf_ratio($e['blason']->svgFile), $column['entries']);
                $sizes  = array_map(fn($e) => $e['blason']->imgTaille * $k, $column['entries']);
                $highs  = array_map(fn($s, $r) => $s * $r, $sizes, $ratios);
                $total  = $row ? max($highs) + $labelH : array_sum($highs) + $n * $labelH;
                $sy = $layout['isU11'] ? $zy + $zh - $total - 0.5 : $zy + ($zh - $total) / 2;
                foreach ($column['entries'] as $i => $entry) {
                    $size = $sizes[$i];
                    $cx   = $zx + $c * $colW + ($row ? $colW * ($i + 0.5) / $n : $colW / 2);
                    qp_pdf_face($pdf, $entry['blason']->svgFile, $cx, $sy, $size, $entry['overlay']);
                    qp_pdf_face_label($pdf, $entry['blason'], $cx, $sy + $highs[$i], $entry['overlay']);
                    if (!$row) $sy += $highs[$i] + $labelH;
                }
            }
            break;

        default:
            $size = 40 * $k;
            qp_pdf_face($pdf, '0.svg', $zx + $iw / 2, $zy + ($zh - $size * qp_pdf_ratio('0.svg')) / 2, $size, true);
    }
}

$title = !empty($session->name) ? $session->name : sprintf('%s %d', get_text('Session'), $sessId);
if (!empty($session->start) && ($ts = strtotime($session->start))) {
    $title .= ' — ' . date('H:i', $ts);
}

$pdf = new IanseoPdf(qp_pdf_text(get_text('PrintTargets', 'Tournament')));
$pdf->setDocUpdate(date('Y-m-d H:i:s'));
$pdf->SetAutoPageBreak(false);

// The ianseo footer numbers pages within a page group: without one it prints "/{:ptg:}"
$pdf->startPageGroup();

// ---- Page 1: target face summary ----
$pdf->AddPage();
qp_pdf_title($pdf, $title);
$pdf->SetFont($pdf->FontStd, 'B', 10);
$pdf->Cell(0, 7, qp_pdf_text(get_text('PrintTargetFacesSummaryHeader', 'Tournament')), 0, 1, 'L');

$widths = [30, 80, 45, 35];
$heads  = [get_text('TargetFace'), get_text('Type', 'Tournament'),
           get_text('ParticipantsTargetFace', 'DragDropTarget'), get_text('Quantity', 'DragDropTarget')];
$pdf->SetFont($pdf->FontStd, 'B', 9);
foreach ($heads as $i => $head) {
    $pdf->Cell($widths[$i], 7, qp_pdf_text($head), 1, 0, 'C', 1);
}
$pdf->Ln();

// Same scale for every picture: the largest that keeps each one within 28 x 30 mm
$scale = 0.25;
foreach ($session->blasonCountGrouped() as $blason) {
    $scale = min($scale, min(28, 30 / qp_pdf_ratio($blason->svgFile)) / max(1, $blason->imgTaille));
}

foreach ($session->blasonCountGrouped() as $blason) {
    $ratio = qp_pdf_ratio($blason->svgFile);
    $size  = $blason->imgTaille * $scale;
    $rowH  = max($size * $ratio + 3, 9);
    if ($pdf->GetY() + $rowH > $pdf->getPageHeight() - 20) {
        $pdf->AddPage();
        qp_pdf_title($pdf, $title);
    }
    $y = $pdf->GetY();
    $pdf->SetX(IanseoPdf::sideMargin);
    $pdf->Cell($widths[0], $rowH, '', 1);
    qp_pdf_face($pdf, $blason->svgFile, IanseoPdf::sideMargin + $widths[0] / 2, $y + ($rowH - $size * $ratio) / 2, $size);
    $pdf->SetXY(IanseoPdf::sideMargin + $widths[0], $y);
    $pdf->SetFont($pdf->FontStd, '', 9);
    if ($blason->isCO()) $pdf->SetTextColor(204, 0, 0);
    $pdf->Cell($widths[1], $rowH, qp_pdf_text($blason->displayName()), 1);
    $pdf->SetDefaultColor();
    $pdf->Cell($widths[2], $rowH, $blason->imgNbArcher, 1, 0, 'C');
    $pdf->SetFont($pdf->FontStd, 'B', 9);
    $pdf->Cell($widths[3], $rowH, $blason->physicalCount, 1, 1, 'C');
}

// ---- Following pages: the targets, 4 x 4 per page ----
$cols = 4;
$rows = 4;
$gap  = 2;
$cardW = ($pdf->getPageWidth() - 2 * IanseoPdf::sideMargin - ($cols - 1) * $gap) / $cols;
$cardH = 58;
$top   = 0;

// All the targets first: the scale is the same for the whole plan, so that the faces
// compare as in reality (a 60cm trispot is 1.5 times a 40cm one)
$cibles = [];
$k      = null;
for ($i = 0; $i < $session->targets; $i++) {
    $cibles[$i] = new QP_Cible($_SESSION['TourId'], $sessId, $session->firstTarget + $i, $session);
    // Face zone of a card: 1 mm padding, 14 mm of headings; 3 mm per face label
    $max = qp_pdf_cible_scale($cibles[$i], $cardW - 2, $cardH - 15, 3);
    $k   = $k === null ? $max : min($k, $max);
}

for ($i = 0; $i < $session->targets; $i++) {
    if ($i % ($cols * $rows) === 0) {
        $pdf->AddPage();
        qp_pdf_title($pdf, $title);
        $top = $pdf->GetY();
    }
    $pos = $i % ($cols * $rows);
    qp_pdf_cible($pdf,
        $cibles[$i],
        IanseoPdf::sideMargin + ($pos % $cols) * ($cardW + $gap),
        $top + intdiv($pos, $cols) * ($cardH + $gap),
        $cardW, $cardH, $k);
}

$pdf->Output('TargetPlan-' . $sessId . '.pdf', 'I');
