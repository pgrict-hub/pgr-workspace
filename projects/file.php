<?php
declare(strict_types=1);
/* Projects — one attachment of a task comment (photo or PDF), for signed-in people who can see the task. ?id=<file>[&dl=1] */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/projects.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $user = og_user();
    og_release_session();
    ogt_install();
    $me = ogt_me($user);
    $f = ogt_file_get($me, (int)($_GET['id'] ?? 0));
    if (!in_array($f['mime'], ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'], true)) og_fail('File not found.', 404);
    $name = preg_replace('/[^\w.\- ]+/u', '_', $f['name']) ?: 'attachment';
    $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $name) ?: 'attachment';
    header('Content-Type: '.$f['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: '.(empty($_GET['dl']) ? 'inline' : 'attachment').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name));
    header('Content-Length: '.strlen($f['bytes']));
    header('Cache-Control: private, no-store');
    if ($f['mime'] !== 'application/pdf') header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");   // (the browser's PDF viewer does not open in a sandbox)
    header('Cross-Origin-Resource-Policy: same-origin');
    echo $f['bytes'];
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: no-store');
    echo $e instanceof OgError ? $e->getMessage() : 'The file could not be opened.';
    if (!($e instanceof OgError)) error_log('OG tasks file: '.$e->getMessage());
}
