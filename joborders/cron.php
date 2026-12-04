<?php
declare(strict_types=1);
/*
 * Job Orders — monthly opener for the DTR / accomplishment-report list.
 * The list also opens itself the first time anyone opens Job Orders in a new month; this URL is for a guaranteed run.
 * Point Windows Task Scheduler at it on the 1st of every month, e.g.:
 *   powershell -Command "Invoke-WebRequest -UseBasicParsing 'http://<server>/OG/joborders/cron.php?key=<key from Settings>'"
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/joborders.php';
header('Content-Type: text/plain; charset=utf-8');
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    jo_install();
    $key = (string)($_GET['key'] ?? '');
    $stored = jo_settings()['cron_key'];
    if ($stored === '' || $key === '' || !hash_equals($stored, $key)) { http_response_code(403); echo 'Forbidden.'; exit; }
    $r = jo_sweep(null, true);
    echo 'OK '.$r['period'].' — '.$r['created'].' rows added';
} catch (Throwable $e) { http_response_code(500); echo 'Error: '.($e instanceof OgError ? $e->getMessage() : 'see the PHP log'); }
