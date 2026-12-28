<?php
/**
 * VideoDirector - Sert une image de la compétition Ianseo : tourlogo.php?t=L (haut gauche), R (haut droite) ou B (bandeau du bas).
 */
$SKIP_AUTH = true;
require_once(dirname(__FILE__, 4) . '/config.php');
require_once('Common/Lib/CommonLib.php');
require_once(__DIR__ . '/lib/vd_lib.php');
session_write_close();

$state = vd_load();
$T = (int)($state['tour_id'] ?? 0);
$t = strtoupper((string)($_GET['t'] ?? ''));
if ($T <= 0 || !in_array($t, array('L', 'R', 'B'), true)) { http_response_code(404); exit; }

$q = safe_r_sql("SELECT ToImg$t AS img FROM Tournament WHERE ToId=$T");
$r = safe_fetch($q);
$bin = $r ? $r->img : '';
if ($bin === null || $bin === '') { http_response_code(404); exit; }

if (strncmp($bin, "\x89PNG", 4) === 0) $mime = 'image/png';
elseif (strncmp($bin, 'GIF8', 4) === 0) $mime = 'image/gif';
elseif (stripos(substr($bin, 0, 300), '<svg') !== false) $mime = 'image/svg+xml';
else $mime = 'image/jpeg';

$etag = '"' . md5($bin) . '"';
header('Content-Type: ' . $mime);
header_remove('Pragma');
header('Cache-Control: no-cache');
header('ETag: ' . $etag);
if (($_SERVER['HTTP_IF_NONE_MATCH'] ?? '') === $etag) { http_response_code(304); exit; }
echo $bin;
