<?php
declare(strict_types=1);
/*
 * Chats — one attachment of a message, for CURRENT members of its conversation only (nobody else, administrators
 * included; an unsent message's files are not served).  ?id=<file>[&t=1 (the small preview)][&dl=1 (download)]
 * Photos and PDF open in the browser; everything else is downloaded (never shown as a page).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/messenger.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $user = og_user();
    og_release_session();
    ogm_install();
    $me = ogm_me($user);
    $f = ogm_file_get($me, ogm_int($_GET['id'] ?? 0), !empty($_GET['t']));
    if (!isset(OGM_FILE_TYPES[$f['mime']])) og_fail('File not found.', 404);
    $inline = empty($_GET['dl']) && (str_starts_with($f['mime'], 'image/') || $f['mime'] === 'application/pdf');
    $name = preg_replace('/[^\w.\- ]+/u', '_', $f['name']) ?: 'attachment';
    $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $name) ?: 'attachment';
    header('Content-Type: '.$f['mime'].(str_starts_with($f['mime'], 'text/') ? '; charset=utf-8' : ''));
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('Content-Length: '.strlen($f['bytes']));
    header('Cache-Control: private, max-age=3600');   // the same file never changes; the browser may keep it for an hour
    if ($f['mime'] !== 'application/pdf') header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");   // (the browser's PDF viewer does not open in a sandbox)
    header('Cross-Origin-Resource-Policy: same-origin');
    echo $f['bytes'];
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $e instanceof OgError ? $e->getMessage() : 'The file could not be opened.';
    if (!($e instanceof OgError)) error_log('OG chats file: '.$e->getMessage());
}
