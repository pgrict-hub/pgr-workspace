<?php
declare(strict_types=1);
/*
 * MY DTR (v4.7.3) - JSON for the view 'dtr' (assets/dtr.js). Read only; the signed-in person's own record (see app/dtr.php).
 *   GET  ?action=month&year=YYYY&month=M   -> {year, month, today, first_year, linked, person, days:[...], away:[...]}
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/dtr.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $user = og_user();
    og_release_session();
    if ((string)($_GET['action'] ?? 'month') !== 'month') og_fail('Unknown request.', 404);
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    og_reply(dtr_month($user, (int)($_GET['year'] ?? $now->format('Y')), (int)($_GET['month'] ?? $now->format('n'))));
} catch (Throwable $e) { og_error($e); }
