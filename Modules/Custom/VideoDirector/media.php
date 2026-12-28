<?php
/**
 * VideoDirector - Sert une image téléversée depuis la régie : media.php?f=<nom du fichier>.
 */
$f = (string)($_GET['f'] ?? '');
if (!preg_match('/^[a-f0-9]{16}\.(png|jpg|gif|webp|svg)$/', $f)) { http_response_code(404); exit; }
$path = __DIR__ . '/data/media/' . $f;
if (!is_file($path)) { http_response_code(404); exit; }
$ext = substr($f, -3) === 'svg' ? 'svg' : pathinfo($f, PATHINFO_EXTENSION);
$mime = array('png' => 'image/png', 'jpg' => 'image/jpeg', 'gif' => 'image/gif', 'webp' => 'image/webp', 'svg' => 'image/svg+xml');
header('Content-Type: ' . $mime[$ext]);
header('Cache-Control: public, max-age=86400');
header('X-Content-Type-Options: nosniff');
if ($ext === 'svg') header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; img-src data:");
readfile($path);
