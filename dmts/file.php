<?php
declare(strict_types=1);
/* DMTS inside OG — one attachment of a document the person may see (opened in the browser, or downloaded with &dl=1). */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/dmts_docs.php';
og_headers();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $user = og_user();
    og_release_session();
    $ctx = dmr_context($user);
    $f = dmd_attachment_bytes($ctx, (string)($_GET['src'] ?? ''), (int)($_GET['id'] ?? 0));
    $name = preg_replace('/[^\w.\- ]+/u', '_', $f['name'] ?: 'attachment') ?: 'attachment';
    $inline = empty($_GET['dl']) && in_array($f['mime'], ['application/pdf', 'image/jpeg', 'image/png'], true);
    header('Content-Type: '.$f['mime']);
    header('X-Content-Type-Options: nosniff');
    header('Content-Disposition: '.($inline ? 'inline' : 'attachment').'; filename="'.$name.'"');
    header('Content-Length: '.strlen($f['bytes']));
    header('Cache-Control: private, no-store');
    echo $f['bytes'];
} catch (Throwable $e) {
    http_response_code($e instanceof OgError ? $e->status : ($e instanceof DmtsError ? 409 : 500));
    header('Content-Type: text/plain; charset=utf-8');
    echo $e instanceof OgError || $e instanceof DmtsError ? $e->getMessage() : 'The file could not be opened.';
}
