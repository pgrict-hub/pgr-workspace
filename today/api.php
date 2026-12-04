<?php
declare(strict_types=1);
/*
 * TODAY page — JSON for the desktop view ('today') and the phone.
 *   GET  me                         {member, super, personal} — member = management list (the phone shows Today only then)
 *   GET  today[&fresh=1]            {personal:{tasks, documents, approvals}} for everyone with Today; the management
 *                                   view (tasks / documents of the office) is added only for the management list
 *   GET  settings                   management list and digest offices (Workspace settings right)
 *   GET  people&q=                  accounts to add to the management list (Workspace settings right)
 *   POST settings_save {management:[ogUserId…], digestOffices:['OG',…], useDefault:bool, csrf}
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/facilities.php';
require_once dirname(__DIR__).'/app/joborders.php';
require_once dirname(__DIR__).'/app/today.php';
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
    $a = today_access($user);
    if ($method === 'GET' && $action === 'me') og_reply(['super'=>$a['super'], 'member'=>$a['member'], 'personal'=>true]);
    if ($method === 'GET') {
        switch ($action) {
            case 'today':
                if (!empty($d['fresh'])) { try { og_exec('DELETE FROM dbo.OGI_Cache WHERE CacheKey LIKE ? OR CacheKey LIKE ?', ['today|P'.(int)$user['id'].'.%', 'today|M'.(int)$user['id'].'.%']); } catch (Throwable) {} }
                $out = ['date'=>today_manila(), 'personal'=>today_personal($user), 'member'=>$a['member'], 'super'=>$a['super']];
                if ($a['member']) $out += today_data($user);   // the office-wide view: management list only
                og_reply($out);
            case 'settings': og_admin($user, 'settings'); og_reply(today_settings());
            case 'people': og_admin($user, 'settings'); og_reply(today_people((string)($d['q'] ?? '')));
        }
        og_fail('Unknown action.', 400);
    }
    if ($action === 'settings_save') og_reply(today_settings_save($user, $d), 'Today settings saved.');
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
