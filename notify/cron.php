<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — sends waiting phone notifications and the time-based reminders (payment deadlines, daily reminders)
 * even when nobody is using OG. Optional: without it they go out the next time someone uses OG.
 * Windows Task Scheduler, every 5 minutes:
 *   powershell -Command "Invoke-WebRequest -UseBasicParsing 'https://<server>/OG/notify/cron.php?key=<key from setup_check.php>'"
 * The key is derived from connection.php (shown to Super Admins in setup_check.php).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/notify.php';
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    $key = (string)($_GET['key'] ?? '');
    if ($key === '' || !hash_equals(notify_cron_key(), $key)) { http_response_code(403); echo 'Forbidden.'; exit; }
    $tk = '';
    try {   // Projects: create upcoming recurring tasks, mark yesterday's unfinished ones missed, alert assigners and division heads
        if (og_one("SELECT OBJECT_ID(N'dbo.PRJ_Tasks', N'U') AS t")['t'] ?? null) { require_once dirname(__DIR__).'/app/projects.php'; $s = ogt_sweep(true); $tk = ' · tasks created '.($s['created'] ?? 0).' · missed '.($s['missed'] ?? 0); }
    } catch (Throwable $e) { error_log('OG cron tasks: '.$e->getMessage()); }
    $mt = '';
    try {   // v5.4.0 Meetings: reminders 15 minutes before each date, and the invitation email queue (app/meet5.php, database/081)
        if (is_file(dirname(__DIR__).'/app/meet5.php')) { require_once dirname(__DIR__).'/app/meet5.php'; $m = m5_cron(); $mt = ' · meetings mail sent '.$m['sent'].' failed '.$m['failed'].' reminders '.$m['reminders']; }
    } catch (Throwable $e) { error_log('OG cron meetings: '.$e->getMessage()); }
    $lc = '';
    try {   // v5.5.0 Leave credits: +1.25 Vacation / +1.25 Sick Leave for every month that has ended, and the yearly credits in January (app/wf_credits.php)
        if (is_file(dirname(__DIR__).'/app/wf_credits.php')) { require_once dirname(__DIR__).'/app/wf_credits.php'; wf_credits_ready(); $l = wf_post_auto(); $lc = ' · leave credits posted '.$l['posted'].($l['months'] ? ' ('.implode(', ', $l['months']).')' : ''); }
    } catch (Throwable $e) { error_log('OG cron leave credits: '.$e->getMessage()); }
    if (!push_ready()) { echo 'Notifications not installed.'.$tk.$mt.$lc; exit; }
    @set_time_limit(60);
    $t = notify_tick(true);
    $r = push_flush(40, 200);
    echo 'OK reminders '.($t['made'] ?? 0).' · sent '.$r['sent'].' · failed '.$r['failed'].' · waiting '.$r['waiting'].$tk.$mt.$lc;
} catch (Throwable $e) { http_response_code(500); echo 'Error: '.($e instanceof OgError ? $e->getMessage() : 'see the PHP log'); }
