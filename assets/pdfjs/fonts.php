<?php
declare(strict_types=1);
/*
 * Serves pdf.js's standard font data (assets/pdfjs/standard_fonts) to the phone PDF viewer.
 * IIS does not know the .pfb file type and the deployment policy forbids web.config changes,
 * so pdf.js asks for fonts.php?f=<file> instead (standardFontDataUrl in mobile.php).
 * Public, static, no OG data: the same fonts ship inside pdf.js itself.
 */
ini_set('display_errors', '0');
$name = (string)($_GET['f'] ?? '');
$path = __DIR__.'/standard_fonts/'.$name;
if (!preg_match('/^[A-Za-z0-9_-]+\.(pfb|ttf)$/D', $name) || !is_file($path)) { http_response_code(404); header('Content-Type: text/plain; charset=utf-8'); echo 'Not found.'; exit; }
$mtime = (int)filemtime($path); $size = (int)filesize($path); $etag = '"'.dechex($mtime).'-'.dechex($size).'"';
header('X-Content-Type-Options: nosniff');
header('Cache-Control: public, max-age=31536000, immutable');
header('ETag: '.$etag);
if (trim((string)($_SERVER['HTTP_IF_NONE_MATCH'] ?? '')) === $etag) { http_response_code(304); exit; }
header('Content-Type: '.(str_ends_with($name, '.ttf') ? 'font/ttf' : 'application/octet-stream'));
header('Content-Length: '.$size);
readfile($path);
