<?php
/**
 * PDF prints of the finals target plan. The grid on screen may hold unsaved
 * changes, so final.js posts the content to print and this file only draws it:
 * POST type = plan|condensed|blason|recap|wait, data = JSON.
 */
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Fun_Sessions.inc.php');
require_once('Common/Lib/CommonLib.php');
require_once('Common/pdf/IanseoPdf.php');

CheckTourSession(true);
checkACL(AclCompetition, AclReadOnly);

require_once(dirname(__DIR__) . '/Qualification/models.php');
require_once(dirname(__DIR__) . '/Qualification/pdf.inc.php');

// Posted strings: decode entities and replace the signs the core font cannot print
function pf_text($txt): string
{
    return strtr(html_entity_decode((string)$txt, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        ['→' => '>', '⚔' => 'v', '⚠' => '!', '⌀' => 'Ø']);
}

// Face picture posted by the page: only the plain file names of Common/Images/Targets
function pf_svg($name): string
{
    global $CFG;
    $name = (string)$name;
    return (preg_match('/^\d+\.svg$/', $name) && is_file($CFG->DOCUMENT_PATH . 'Common/Images/Targets/' . $name)) ? $name : '0.svg';
}

// '#rrggbb', '#rgb' or 'rgba(r,g,b,a)' → [r,g,b]; $fade (0..1) washes it out towards white
function pf_rgb($color, float $fade = 0): array
{
    $rgb = [238, 238, 238];
    $alpha = 1;
    if (preg_match('/rgba?\(\s*(\d+)\s*,\s*(\d+)\s*,\s*(\d+)\s*(?:,\s*([\d.]+))?/i', (string)$color, $m)) {
        $rgb = [(int)$m[1], (int)$m[2], (int)$m[3]];
        if (isset($m[4])) $alpha = (float)$m[4];
    } elseif (preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', (string)$color, $m)) {
        $hex = strlen($m[1]) === 3 ? $m[1][0] . $m[1][0] . $m[1][1] . $m[1][1] . $m[1][2] . $m[1][2] : $m[1];
        $rgb = array_map('hexdec', str_split($hex, 2));
    }
    $keep = $alpha * (1 - $fade);
    return array_map(fn($v) => (int)round($v * $keep + 255 * (1 - $keep)), $rgb);
}

// Fill colour + readable text colour on top of it (same rule as the screen)
function pf_colors(IanseoPdf $pdf, array $rgb): void
{
    $pdf->SetFillColor($rgb[0], $rgb[1], $rgb[2]);
    $lum = (0.299 * $rgb[0] + 0.587 * $rgb[1] + 0.114 * $rgb[2]) / 255;
    $pdf->SetTextColor($lum > 0.55 ? 34 : 255);
}

// One line of text in a box, squeezed horizontally if too long
function pf_line(IanseoPdf $pdf, float $x, float $y, float $w, float $h, $txt, float $size, string $style = '', string $align = 'C'): void
{
    $pdf->SetFont($pdf->FontStd, $style, $size);
    $pdf->SetXY($x, $y);
    $pdf->Cell($w, $h, pf_text($txt), 0, 0, $align);
}

// Dark band introducing a time slot
function pf_slot_header(IanseoPdf $pdf, array $s, float $width): void
{
    $y = $pdf->GetY();
    $pdf->SetFillColor(30, 58, 90);
    $pdf->Rect(IanseoPdf::sideMargin, $y, $width, 6, 'F');
    $pdf->SetTextColor(255);
    $label = ($s['date'] ?? '') . '    ' . ($s['time'] ?? '');
    if (!empty($s['wave'])) $label .= '    ' . $s['wave'];
    pf_line($pdf, IanseoPdf::sideMargin + 2, $y, $width - 60, 6, $label, 9, 'B', 'L');
    if (!empty($s['tag'])) pf_line($pdf, IanseoPdf::sideMargin + $width - 57, $y, 55, 6, mb_strtoupper(pf_text($s['tag'])), 8, 'B', 'R');
    $pdf->SetDefaultColor();
    $pdf->SetY($y + 6);
}

$type = $_POST['type'] ?? '';
$data = json_decode($_POST['data'] ?? '', true);
if (!in_array($type, ['plan', 'condensed', 'blason', 'recap', 'wait'], true) || !is_array($data)) {
    http_response_code(400);
    exit('Bad request');
}

$title    = pf_text($data['title'] ?? '');
// The face summary also exists for qualifications: say which one this is
if ($type === 'recap') $title .= ' — ' . pf_text(get_text('Finals', 'Tournament'));
$portrait = in_array($type, ['plan', 'blason', 'wait'], true);

$pdf = new IanseoPdf($title, $portrait);
$pdf->setDocUpdate(date('Y-m-d H:i:s'));
// The footer is taller when the tournament has a bottom image: take its height
// from ianseo (read before the auto page break is turned off, which resets it)
$footerH = $pdf->getBreakMargin();
$pdf->SetAutoPageBreak(false);
// The ianseo footer numbers pages within a page group
$pdf->startPageGroup();

$width  = $pdf->getPageWidth() - 2 * IanseoPdf::sideMargin;
$bottom = $pdf->getPageHeight() - $footerH - 1;
$left   = IanseoPdf::sideMargin;

$newPage = function () use ($pdf, $title) {
    $pdf->AddPage();
    qp_pdf_title($pdf, htmlspecialchars($title));
};
$newPage();
$pageTop = $pdf->GetY();

// Nothing scheduled
$empty = function ($message) use ($pdf) {
    $pdf->SetFont($pdf->FontStd, 'I', 10);
    $pdf->Cell(0, 10, pf_text($message), 0, 1, 'C');
};

switch ($type) {

    // ---- Schedule plan: one band per slot / wave, cards as wide as the targets they cover ----
    case 'plan':
        $targetCount = max(1, (int)($data['targets'] ?? 1));
        if (empty($data['sections'])) $empty($data['empty'] ?? '');
        foreach ($data['sections'] ?? [] as $s) {
            $need = !empty($s['pause']) ? 8 : 24;
            if ($pdf->GetY() + $need > $bottom) $newPage();
            $y = $pdf->GetY();

            if (!empty($s['pause'])) {
                $pdf->SetFillColor(240, 240, 240);
                $pdf->Rect($left, $y, $width, 6, 'DF', ['all' => ['width' => 0.2, 'dash' => '2,1', 'color' => [150, 150, 150]]]);
                $pdf->SetLineStyle(['width' => 0.1, 'dash' => 0, 'color' => [51, 51, 51]]);
                $pdf->SetTextColor(85);
                pf_line($pdf, $left + 2, $y, 100, 6, ($s['date'] ?? '') . '    ' . ($s['time'] ?? ''), 8.5, 'B', 'L');
                pf_line($pdf, $left + $width - 72, $y, 70, 6, mb_strtoupper(pf_text($s['label'] ?? '')), 8.5, 'B', 'R');
                $pdf->SetDefaultColor();
                $pdf->SetY($y + 8.5);
                continue;
            }

            pf_slot_header($pdf, $s, $width);
            $y = $pdf->GetY() + 1;
            $x = $left;
            foreach ($s['cards'] ?? [] as $c) {
                $w = $width * max(1, (int)($c['span'] ?? 1)) / $targetCount;
                $training = !empty($c['training']);
                if (!empty($c['free'])) {
                    $pdf->SetFillColor(250, 250, 250);
                    $pdf->SetTextColor(120);
                } else {
                    pf_colors($pdf, pf_rgb($c['color'] ?? '', $training ? 0.45 : 0));
                }
                $pdf->Rect($x + 0.3, $y, $w - 0.6, 15, 'DF', (!empty($c['free']) || $training)
                    ? ['all' => ['width' => 0.2, 'dash' => '1,1', 'color' => [120, 120, 120]]] : []);
                $pdf->SetLineStyle(['width' => 0.1, 'dash' => 0, 'color' => [51, 51, 51]]);
                pf_line($pdf, $x + 0.3, $y + 0.5, $w - 0.6, 3, $c['targets'] ?? '', 6, 'B');
                pf_line($pdf, $x + 0.3, $y + 4, $w - 0.6, 4.5, $c['event'] ?? '', 8.5, 'B');
                pf_line($pdf, $x + 0.3, $y + 8.5, $w - 0.6, 3, $c['phase'] ?? '', 6.5, !empty($c['free']) ? 'I' : '');
                if (!empty($c['conflict'])) {
                    $pdf->SetFillColor(204, 0, 0);
                    $pdf->SetTextColor(255);
                    $pdf->SetFont($pdf->FontStd, 'B', 6);
                    $pdf->SetXY($x + 0.8, $y + 11.5);
                    $pdf->Cell($w - 1.6, 3, pf_text($c['conflict']), 0, 0, 'C', 1);
                }
                $pdf->SetDefaultColor();
                $x += $w;
            }
            $pdf->SetY($y + 18);
        }
        break;

    // ---- Condensed plan: one table, rows = slots, columns = targets, fitted on one page if possible ----
    case 'condensed':
        $targets = $data['targets'] ?? [];
        $rows    = $data['rows'] ?? [];
        if (!$rows || !$targets) { $empty($data['empty'] ?? ''); break; }
        $timeW = 27;
        $colW  = ($width - 2 * $timeW) / count($targets);
        $headH = 6;
        $rowH  = max(4, min(8, ($bottom - $pdf->GetY() - $headH) / count($rows)));
        $font  = min(8, $rowH * 1.5);

        $head = function () use ($pdf, $data, $targets, $timeW, $colW, $headH) {
            $pdf->SetFillColor(30, 58, 90);
            $pdf->SetTextColor(255);
            $pdf->SetFont($pdf->FontStd, 'B', 8);
            $pdf->Cell($timeW, $headH, pf_text($data['hour'] ?? ''), 1, 0, 'C', 1);
            foreach ($targets as $t) $pdf->Cell($colW, $headH, pf_text($t), 1, 0, 'C', 1);
            $pdf->Cell($timeW, $headH, pf_text($data['hour'] ?? ''), 1, 1, 'C', 1);
            $pdf->SetDefaultColor();
        };
        $head();

        foreach ($rows as $r) {
            if ($pdf->GetY() + $rowH > $bottom + 0.01) { $newPage(); $head(); }   // tolerance: rows sized to fit add up with rounding errors
            if (isset($r['date'])) {
                $pdf->SetFillColor(221, 229, 238);
                $pdf->SetFont($pdf->FontStd, 'B', $font);
                $pdf->Cell($width, $rowH, pf_text($r['date']), 1, 1, 'L', 1);
                $pdf->SetDefaultColor();
                continue;
            }
            $time = function () use ($pdf, $r, $timeW, $rowH, $font) {
                $pdf->SetFillColor(243, 246, 250);
                $pdf->SetFont($pdf->FontStd, 'B', $font);
                $pdf->Cell($timeW, $rowH, pf_text($r['time'] ?? ''), 1, 0, 'C', 1);
                $pdf->SetDefaultColor();
            };
            $time();
            if (isset($r['pause'])) {
                $pdf->SetFillColor(228, 228, 228);
                $pdf->SetTextColor(85);
                $pdf->SetFont($pdf->FontStd, 'B', $font);
                $pdf->Cell($colW * count($targets), $rowH, mb_strtoupper(pf_text($r['pause'])), 1, 0, 'C', 1);
                $pdf->SetDefaultColor();
            } else {
                foreach ($r['cells'] ?? [] as $c) {
                    $w = $colW * max(1, (int)($c['span'] ?? 1));
                    if (!isset($c['label'])) {
                        $pdf->Cell($w, $rowH, '', 1, 0);
                        continue;
                    }
                    pf_colors($pdf, pf_rgb($c['color'] ?? '', !empty($c['warm']) ? 0.45 : 0));
                    $pdf->SetFont($pdf->FontStd, 'B', $font);
                    $pdf->Cell($w, $rowH, pf_text($c['label']), 1, 0, 'C', 1);
                    $pdf->SetDefaultColor();
                }
            }
            $time();
            $pdf->Ln($rowH);
        }
        break;

    // ---- Faces to set up: per slot / wave, one card per target ----
    case 'blason':
        $perRow = 8;                  // 16 targets on two lines: two slots per page
        $gap    = 1.5;
        $cardW  = ($width - ($perRow - 1) * $gap) / $perRow;
        $faceH  = 24;                  // height kept for the face on each card
        $cardH  = $faceH + 19;
        if (empty($data['sections'])) $empty($data['empty'] ?? '');
        // One scale for the whole document, so that the faces compare as in reality
        // (a 60cm trispot is 1.5 times a 40cm one): the largest that lets every face fit.
        // 'size' is the real width of the face in cm.
        $mmPerCm = null;
        foreach ($data['sections'] ?? [] as $s) {
            foreach ($s['cards'] ?? [] as $c) {
                if (!empty($c['free'])) continue;
                $cm  = max(1, (int)($c['size'] ?? 40));
                $qty = max(1, min(2, (int)($c['qty'] ?? 1)));
                $fit = min(($cardW / $qty - 2) / $cm, $faceH / ($cm * qp_pdf_ratio(pf_svg($c['svg'] ?? ''))));
                $mmPerCm = $mmPerCm === null ? $fit : min($mmPerCm, $fit);
            }
        }
        foreach ($data['sections'] ?? [] as $s) {
            $cards = $s['cards'] ?? [];
            $lines = (int)ceil(count($cards) / $perRow);
            $need  = 13 + $lines * ($cardH + $gap);
            // Keep a slot on one page when it can fit on one
            if ($pdf->GetY() + min($need, 13 + $cardH) > $bottom
                || ($need <= $bottom - $pageTop && $pdf->GetY() + $need > $bottom)) $newPage();

            pf_slot_header($pdf, $s, $width);
            $y = $pdf->GetY() + 1;

            // Faces needed for the whole slot
            $x = $left;
            foreach ($s['recap'] ?? [] as $badge) {
                $text = pf_text(($badge['label'] ?? '') . ' × ' . ($badge['count'] ?? 0));
                $pdf->SetFont($pdf->FontStd, 'B', 8);
                $w = $pdf->GetStringWidth($text) + 5;
                if ($x + $w > $left + $width) { $x = $left; $y += 5; }
                if (!empty($badge['co'])) $pdf->SetTextColor(204, 0, 0);
                $pdf->SetXY($x, $y);
                $pdf->Cell($w, 4.5, $text, 1, 0, 'C');
                $pdf->SetDefaultColor();
                $x += $w + 1.5;
            }
            $y += 6;

            foreach (array_values($cards) as $i => $c) {
                if ($i % $perRow === 0 && $i > 0) {
                    $y += $cardH + $gap;
                    if ($y + $cardH > $bottom) {
                        $newPage();
                        pf_slot_header($pdf, $s, $width);
                        $y = $pdf->GetY() + 1.5;
                    }
                }
                $x = $left + ($i % $perRow) * ($cardW + $gap);
                if (!empty($c['free'])) {
                    $pdf->Rect($x, $y, $cardW, $cardH, 'D', ['all' => ['width' => 0.2, 'dash' => '1,1', 'color' => [150, 150, 150]]]);
                    $pdf->SetLineStyle(['width' => 0.1, 'dash' => 0, 'color' => [51, 51, 51]]);
                    pf_line($pdf, $x, $y + 9, $cardW, 4, $c['target'] ?? '', 8.5, 'B');
                    $pdf->SetTextColor(120);
                    pf_line($pdf, $x, $y + 15, $cardW, 4, $c['free'], 7.5, 'I');
                    $pdf->SetDefaultColor();
                    continue;
                }
                // Coloured frame and heading; the face stays on white to remain readable
                $rgb = pf_rgb($c['color'] ?? '');
                $pdf->Rect($x, $y, $cardW, $cardH, 'D', ['all' => ['width' => 0.5, 'color' => $rgb]]);
                $pdf->SetLineStyle(['width' => 0.1, 'color' => [51, 51, 51]]);
                pf_colors($pdf, $rgb);
                $pdf->SetFont($pdf->FontStd, 'B', 8);
                $pdf->SetXY($x, $y);
                $pdf->Cell($cardW, 4.5, pf_text($c['target'] ?? ''), 0, 0, 'C', 1);
                $pdf->SetDefaultColor();

                $qty   = max(1, min(2, (int)($c['qty'] ?? 1)));
                $svg   = pf_svg($c['svg'] ?? '');
                $ratio = qp_pdf_ratio($svg);
                $size  = max(1, (int)($c['size'] ?? 40)) * $mmPerCm;
                for ($q = 0; $q < $qty; $q++) {
                    qp_pdf_face($pdf, $svg, $x + $cardW * ($q + 0.5) / $qty, $y + 5.5 + ($faceH - $size * $ratio) / 2, $size);
                }
                if (!empty($c['co'])) $pdf->SetTextColor(204, 0, 0);
                pf_line($pdf, $x, $y + $faceH + 6, $cardW, 3.5, $c['face'] ?? '', 6.5, 'B');
                $pdf->SetDefaultColor();
                pf_line($pdf, $x, $y + $faceH + 10, $cardW, 4, $c['event'] ?? '', 8, 'B');
                pf_line($pdf, $x, $y + $faceH + 14, $cardW, 3.5, $c['phase'] ?? '', 6.5);
            }
            $pdf->SetY($y + $cardH + 4);
        }
        break;

    // ---- Target face summary: one line per face, one column per slot / wave ----
    case 'recap':
        $columns = $data['columns'] ?? [];
        $rows    = $data['rows'] ?? [];
        $head    = $data['head'] ?? [];
        if (!$rows) $empty($data['empty'] ?? '');
        $faceW = 26;
        $typeW = 60;
        $totW  = 18;
        $chunks = $rows ? array_chunk($columns, 10, true) : [];
        foreach ($chunks as $n => $cols) {
            $last = ($n === count($chunks) - 1);
            $colW = ($width - $faceW - $typeW - ($last ? $totW : 0)) / count($cols);
            $headRow = function () use ($pdf, $head, $cols, $faceW, $typeW, $totW, $colW, $last) {
                $cells = [[$faceW, $head['face'] ?? ''], [$typeW, $head['type'] ?? '']];
                foreach ($cols as $c) $cells[] = [$colW, $c];
                if ($last) $cells[] = [$totW, $head['total'] ?? ''];
                $pdf->SetFont($pdf->FontStd, 'B', 8.5);
                $x = IanseoPdf::sideMargin;
                $y = $pdf->GetY();
                foreach ($cells as [$w, $text]) {
                    $pdf->MultiCell($w, 10, pf_text($text), 1, 'C', true, 0, $x, $y, true, 0, false, true, 10, 'M', true);
                    $x += $w;
                }
                $pdf->SetXY(IanseoPdf::sideMargin, $y + 10);
            };
            if ($pdf->GetY() + 30 > $bottom) $newPage();
            $headRow();

            $totals = [];
            $grand  = 0;
            foreach ($rows as $row) {
                $svg   = pf_svg($row['svg'] ?? '');
                $ratio = qp_pdf_ratio($svg);
                $size  = min((float)($row['size'] ?? 40) * 0.22, $faceW - 2, 22 / $ratio);
                $rowH  = max($size * $ratio + 3, 8);
                if ($pdf->GetY() + $rowH > $bottom) { $newPage(); $headRow(); }
                $y = $pdf->GetY();
                $pdf->SetX($left);
                $pdf->Cell($faceW, $rowH, '', 1);
                qp_pdf_face($pdf, $svg, $left + $faceW / 2, $y + ($rowH - $size * $ratio) / 2, $size);
                $pdf->SetXY($left + $faceW, $y);
                $pdf->SetFont($pdf->FontStd, '', 9);
                if (!empty($row['co'])) $pdf->SetTextColor(204, 0, 0);
                $pdf->Cell($typeW, $rowH, pf_text($row['name'] ?? ''), 1);
                $pdf->SetDefaultColor();
                foreach ($cols as $i => $c) {
                    $qty = (int)($row['counts'][$i] ?? 0);
                    $totals[$i] = ($totals[$i] ?? 0) + $qty;
                    $pdf->SetFont($pdf->FontStd, $qty ? 'B' : '', 9);
                    if (!$qty) $pdf->SetTextColor(170);
                    $pdf->Cell($colW, $rowH, $qty ?: '—', 1, 0, 'C');
                    $pdf->SetDefaultColor();
                }
                $grand += (int)($row['total'] ?? 0);
                if ($last) {
                    $pdf->SetFont($pdf->FontStd, 'B', 9);
                    $pdf->Cell($totW, $rowH, (int)($row['total'] ?? 0), 1, 0, 'C', 1);
                }
                $pdf->SetXY($left, $y + $rowH);
            }
            if ($pdf->GetY() + 8 > $bottom) { $newPage(); $headRow(); }
            $pdf->SetFont($pdf->FontStd, 'B', 9);
            $pdf->Cell($faceW + $typeW, 8, pf_text($head['total'] ?? ''), 1, 0, 'R', 1);
            foreach ($cols as $i => $c) $pdf->Cell($colW, 8, $totals[$i] ?? 0, 1, 0, 'C', 1);
            if ($last) $pdf->Cell($totW, 8, $grand, 1, 0, 'C', 1);
            $pdf->SetXY($left, $pdf->GetY() + 13);
        }
        // Phases not on the grid are not counted: say which ones
        if (!empty($data['missing'])) {
            if ($pdf->GetY() + 12 > $bottom) $newPage();
            $pdf->SetTextColor(204, 0, 0);
            $pdf->SetFont($pdf->FontStd, 'B', 9);
            $pdf->MultiCell($width, 5, pf_text($data['missing']), 0, 'L');
            $pdf->SetDefaultColor();
        }
        break;

    // ---- Waiting times per category ----
    case 'wait':
        $rows = $data['rows'] ?? [];
        if (!$rows) { $empty($data['empty'] ?? ''); break; }
        $widths = [34, 16, 16, 22, 22, 80];
        $head = function () use ($pdf, $data, $widths) {
            $pdf->SetFillColor(30, 58, 90);
            $pdf->SetTextColor(255);
            $pdf->SetFont($pdf->FontStd, 'B', 8.5);
            foreach ($widths as $i => $w) $pdf->Cell($w, 7, pf_text($data['head'][$i] ?? ''), 1, 0, 'C', 1);
            $pdf->Ln(7);
            $pdf->SetDefaultColor();
        };
        $head();
        foreach ($rows as $r) {
            $pdf->SetFont($pdf->FontStd, '', 8.5);
            $detail = pf_text($r[5] ?? '');
            $rowH = max(6, $pdf->getStringHeight($widths[5], $detail) + 1);
            if ($pdf->GetY() + $rowH > $bottom) { $newPage(); $head(); $pdf->SetFont($pdf->FontStd, '', 8.5); }
            $x = $left;
            $y = $pdf->GetY();
            foreach ($widths as $i => $w) {
                $align = ($i === 0 || $i === 5) ? 'L' : 'R';
                $pdf->MultiCell($w, $rowH, pf_text($r[$i] ?? ''), 1, $align, false, 0, $x, $y, true, 0, false, true, $rowH, 'M');
                $x += $w;
            }
            $pdf->SetXY($left, $y + $rowH);
        }
        break;
}

$pdf->Output('Finals-' . $type . '.pdf', 'I');
