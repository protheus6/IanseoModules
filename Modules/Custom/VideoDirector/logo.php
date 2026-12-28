<?php
/**
 * VideoDirector - Sert le logo d'un club (drapeau Ianseo) : logo.php?c=<code du club>.
 */
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');
require_once(__DIR__ . '/lib/vd_lib.php');
session_write_close();

$state = vd_load();
$T = (int)($state['tour_id'] ?? 0);
$code = (string)($_GET['c'] ?? '');
if ($T <= 0 || $code === '') { http_response_code(404); exit; }

$q = safe_r_sql("SELECT FlJPG, FlSVG FROM Flags WHERE FlTournament=$T AND FlCode=" . StrSafe_DB($code) . " AND (FlJPG<>'' OR FlSVG<>'') ORDER BY (FlSVG<>'') DESC LIMIT 1");
$r = safe_fetch($q);
if (!$r) { http_response_code(404); exit; }

$bin = null; $mime = '';
if ($r->FlSVG !== '' && $r->FlSVG !== null) {
    $svg = @gzinflate($r->FlSVG);
    if ($svg !== false && stripos($svg, '<svg') !== false) { $bin = $svg; $mime = 'image/svg+xml'; }
}
if ($bin === null && $r->FlJPG !== '' && $r->FlJPG !== null) {
    $bin = base64_decode($r->FlJPG);
    if ($bin === false || $bin === '') { http_response_code(404); exit; }
    if (strncmp($bin, "\x89PNG", 4) === 0) $mime = 'image/png';
    elseif (strncmp($bin, 'GIF8', 4) === 0) $mime = 'image/gif';
    else $mime = 'image/jpeg';
}
if ($bin === null) { http_response_code(404); exit; }

$etag = '"' . md5($bin) . '"';
header('Content-Type: ' . $mime);
header_remove('Pragma');
header('Expires: ' . gmdate('D, d M Y H:i:s', time() + 600) . ' GMT');
header('Cache-Control: public, max-age=600');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
echo $bin;
