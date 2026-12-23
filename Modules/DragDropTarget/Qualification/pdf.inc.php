<?php
/**
 * Drawing helpers shared by the PDF prints of this module (IanseoPdf).
 */

// get_text() returns HTML: TCPDF cells need plain text
function qp_pdf_text(string $txt): string
{
    return html_entity_decode(strip_tags($txt), ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

// TCPDF ignores <style> sheets inside SVG files (rings come out solid black):
// copy the tag and .class rules of the face onto each element's style attribute
function qp_pdf_svg(string $svgFile): string
{
    global $CFG;
    static $cache = [];
    if (isset($cache[$svgFile])) return $cache[$svgFile];

    $svg = file_get_contents($CFG->DOCUMENT_PATH . 'Common/Images/Targets/' . $svgFile);
    if (preg_match('~<style>(.*?)</style>~s', $svg, $sheet)) {
        preg_match_all('~([.\w-]+)\s*\{([^}]*)\}~', $sheet[1], $rules, PREG_SET_ORDER);
        $svg = str_replace($sheet[0], '', $svg);
        $svg = preg_replace_callback('~<(circle|ellipse|rect|path|polygon|line)\b([^>]*?)(/?)>~', function ($m) use ($rules) {
            $attrs   = $m[2];
            $classes = preg_match('~\sclass="([^"]*)"~', $attrs, $c) ? preg_split('/\s+/', trim($c[1])) : [];
            $own     = preg_match('~\sstyle="([^"]*)"~', $attrs, $s) ? $s[1] : '';
            // CSS priority: tag rule < class rules < own style attribute
            $tag = $cls = [];
            foreach ($rules as $r) {
                if ($r[1] === $m[1]) $tag[] = trim($r[2], '; ');
                elseif ($r[1][0] === '.' && in_array(substr($r[1], 1), $classes)) $cls[] = trim($r[2], '; ');
            }
            // TCPDF keeps the FIRST value of a repeated property: merge them, last wins
            $props = [];
            foreach (explode(';', implode(';', array_merge($tag, $cls, [$own]))) as $decl) {
                if (strpos($decl, ':') === false) continue;
                [$name, $value] = explode(':', $decl, 2);
                $props[trim($name)] = trim($value);
            }
            $style = '';
            foreach ($props as $name => $value) $style .= $name . ':' . $value . ';';
            $attrs = preg_replace('~\s(class|style)="[^"]*"~', '', $attrs);
            return '<' . $m[1] . rtrim($attrs) . ' style="' . $style . '"' . $m[3] . '>';
        }, $svg);
    }
    return $cache[$svgFile] = $svg;
}

// Height / width of a face, from its viewBox (a trispot is 3 times taller than wide)
function qp_pdf_ratio(string $svgFile): float
{
    return preg_match('~viewBox="\s*\S+\s+\S+\s+([\d.]+)\s+([\d.]+)~', qp_pdf_svg($svgFile), $m) ? $m[2] / $m[1] : 1;
}

// Draws one target face, centred on $cx, top at $y, $size mm wide
function qp_pdf_face(IanseoPdf $pdf, string $svgFile, float $cx, float $y, float $size, bool $faded = false): void
{
    if ($faded) $pdf->SetAlpha(0.3);
    $pdf->ImageSVG('@' . qp_pdf_svg($svgFile), $cx - $size / 2, $y, $size, $size * qp_pdf_ratio($svgFile));
    if ($faded) $pdf->SetAlpha(1);
}

// Underlined title, at the top of every page
function qp_pdf_title(IanseoPdf $pdf, string $title): void
{
    $pdf->SetFont($pdf->FontStd, 'B', 11);
    $pdf->SetX(IanseoPdf::sideMargin);
    $pdf->Cell($pdf->getPageWidth() - 2 * IanseoPdf::sideMargin, 6, qp_pdf_text($title), 'B', 1, 'L');
    $pdf->SetY($pdf->GetY() + 3);
}
