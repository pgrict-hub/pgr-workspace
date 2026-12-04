<?php
declare(strict_types=1);
/*
 * Serves the bundled typeface files (assets/fonts/) with the correct Content-Type and long caching.
 * IIS does not register .woff2 everywhere and the deployment policy forbids web.config changes,
 * so the browser asks for font.php?f=<file> instead of the .woff2 file directly.
 */
ini_set('display_errors', '0');
$files = [
    'AtkinsonHyperlegibleNext-wght.woff2'        => 'font/woff2',
    'AtkinsonHyperlegibleNext-Italic-wght.woff2' => 'font/woff2',
    'Geist-Variable.woff2'                       => 'font/woff2',   // v3.29: the Marmol theme's fonts go through here too
    'GeistMono-Variable.woff2'                   => 'font/woff2',
];
$name = (string)($_GET['f'] ?? '');
if (!isset($files[$name])) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Not found.'; exit; }
$path = __DIR__.'/fonts/'.$name;
if (!is_file($path)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Font file missing.'; exit; }

$mtime = (int)filemtime($path); $size = (int)filesize($path);
$etag = '"'.dechex($mtime).'-'.dechex($size).'"';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: '.$etag);
header('Last-Modified: '.gmdate('D, d M Y H:i:s', $mtime).' GMT');
header('Access-Control-Allow-Origin: *');
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
header('Content-Type: '.$files[$name]);
header('Content-Length: '.$size);
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'HEAD') exit;
readfile($path);
