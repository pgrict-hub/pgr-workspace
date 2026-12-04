<?php
declare(strict_types=1);
/* OFFICE MEMOS (v4.15.0) - the PDF of a memo: ?id=<file id>[&dl=1]. Checked again on every request: only people who may see the memo get it
 * (or the poster, for an upload not yet posted); anyone else gets "not found". Shown in the browser's PDF viewer, or downloaded with dl=1. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/memos.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $user = og_user();
    og_release_session();
    $f = memo_file_open($user, is_string($_GET['id'] ?? null) ? $_GET['id'] : '');
    $name = preg_replace('/[^\w.\- ]+/u', '_', $f['name']) ?: 'memo.pdf';
    if (!preg_match('/\.pdf$/i', $name)) $name .= '.pdf';
    $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $name) ?: 'memo.pdf';
    header_remove('Content-Security-Policy');
    header('Content-Type: application/pdf');
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: '.(!empty($_GET['dl']) ? 'attachment' : 'inline').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('Content-Length: '.strlen($f['bytes']));
    header('Cache-Control: private, no-store');
    header("Content-Security-Policy: default-src 'none'; frame-ancestors 'self'");   // the browser's own PDF viewer; never framed by another site
    header('X-Frame-Options: SAMEORIGIN');
    header('Cross-Origin-Resource-Policy: same-origin');
    echo $f['bytes'];
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
    echo $e instanceof OgError ? $e->getMessage() : 'The file could not be opened.';
    if (!($e instanceof OgError)) error_log('PGR memo file: '.$e->getMessage());
}
exit;
