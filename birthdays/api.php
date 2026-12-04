<?php
declare(strict_types=1);
/*
 * BIRTHDAYS — JSON for the Home cards (desktop and phone). Any signed-in user.
 *   GET  today                   {available, date, people:[{id,name,first,dept,photo,me}], me:{celebrant,hidden}, setup?}
 *   POST hide {hidden:true|false, csrf}   hide / show MY OWN greeting
 * Birth dates stay in HRMIS: this endpoint returns names and offices only (see app/birthdays.php).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/birthdays.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $d = $method === 'POST' ? og_input() : $_GET;
    if ($method === 'POST') og_csrf($d);
    $user = og_user();
    og_release_session();
    $action = (string)($d['action'] ?? 'today');
    if ($method === 'GET' && $action === 'today') {
        $r = ogb_today($user);
        try { ogb_tick(); } catch (Throwable $e) { error_log('OG birthdays tick: '.$e->getMessage()); }   // the celebrant's notification also goes out when the card loads
        og_reply($r);
    }
    if ($method === 'POST' && $action === 'hide') og_reply(ogb_set_hidden($user, !empty($d['hidden'])), !empty($d['hidden']) ? 'Your birthday greeting is hidden.' : 'Your birthday greeting is shown again.');
    og_fail('Unknown request.', 404);
} catch (Throwable $e) { og_error($e); }
