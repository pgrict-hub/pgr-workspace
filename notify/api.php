<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — phone notifications and the Alerts list (signed-in users only).
 *   GET  status            push key, this person's devices and settings, unread count
 *   GET  alerts            the person's notifications (newest first)
 *   GET  open&id=…         checks the notification is theirs and still allowed, marks it read, returns where to go
 *   POST subscribe         saves this phone's subscription        POST unsubscribe   turns this phone off
 *   POST device_remove     turns another of the person's devices off
 *   POST prefs             which kinds to receive                 POST read_all      marks all read
 *   POST test              sends a test notification to the person's own devices
 *   POST flush             sends what is waiting (the app calls it right after a saved action) and runs reminders
 * POST needs the CSRF token like every other OG action.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/notify.php';
og_headers();
og_json_endpoint();
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    if ($method === 'POST' && !str_contains(strtolower($_SERVER['CONTENT_TYPE'] ?? ''), 'json')) og_fail('Unexpected request. Reload the page and try again.', 400);
    $data = $method === 'POST' ? og_input() : $_GET;
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    $action = (string)($data['action'] ?? '');
    if (!push_ready()) og_fail('Phone notifications are not set up yet: PGR-WORKSPACE could not create its tables. Run database/008_og_mobile_notifications.sql, then reload.', 503);
    $uid = (int)$user['id'];

    if ($action === 'subscribe' && $method === 'POST') {          // keeps the session open to remember this device for sign-out
        $r = push_subscribe($user, is_array($data['subscription'] ?? null) ? $data['subscription'] : []);
        $_SESSION[og_sk('og_push_hash')] = $r['endpointHash'];
        og_release_session();
        og_reply(['devices'=>push_devices($uid), 'thisDevice'=>$r['endpointHash']], 'Notifications are on for this device.');
    }
    if ($action === 'unsubscribe' && $method === 'POST') {
        push_unsubscribe($uid, trim((string)($data['endpoint'] ?? '')));
        unset($_SESSION[og_sk('og_push_hash')]);
        og_release_session();
        og_reply(['devices'=>push_devices($uid)], 'Notifications are off for this device.');
    }
    og_release_session();

    if ($method === 'GET') {
        switch ($action) {
            case 'status':
                $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
                og_reply(['vapidKey'=>push_vapid()['public'], 'devices'=>push_devices($uid), 'prefs'=>notify_prefs($user), 'quiet'=>og_quiet_hours($uid),
                    'unread'=>(int)(og_one("SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(), [$uid])['n'] ?? 0), 'https'=>$https]);
            case 'alerts':
                notify_tick();
                // v3.29: filter by module (Projects, Documents, …) and unread only; chats live in Messages, not in Alerts. v4.4.0: not the OG Workspace's own modules. v4.6.0: rows of the old names (task_x, tasks) are listed and counted as the new ones
                og_reply(notify_alerts($uid, notify_filter((string)($data['module'] ?? '')), !empty($data['unread'])));
            case 'open':
                $n = og_one('SELECT * FROM dbo.OG_Notifications WHERE Id=?', [og_id($data['id'] ?? null)]);
                if (!$n || (int)$n['UserId'] !== $uid) og_fail('This notification was for another account. Sign out and sign in with the account it was sent to.', 403);
                if (pgr_og_only((string)(PGR_NOTIFY_MODULES[(string)$n['Module']] ?? ''))) og_fail('This notification is from the older OG Workspace (Donations, Facility Scheduler or Job Orders). Open it there.', 403);   // v4.4.0
                if (notify_older_og_task((int)$n['Id'])) og_fail('This notification is from the older OG Workspace (Tasks there are no longer the Projects here). Open it there.', 403);   // v4.6.0: written after the copy (switch off: no statement)
                if (!notify_still_allowed($n)) og_fail('You no longer have access to this item.', 403);
                og_exec('UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE Id=? AND ReadAt IS NULL', [(int)$n['Id']]);
                og_reply(['route'=>(string)$n['Route'], 'type'=>notify_type_key((string)$n['EventType'])]);   // the route of a row stored before v4.6.0 has the old prefix: the screens still open it
        }
        og_fail('Unknown action.', 400);
    }
    switch ($action) {
        case 'device_remove':
            $id = og_id($data['id'] ?? null);
            og_exec('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE Id=? AND UserId=?', [$id, $uid]);
            og_audit($uid, $uid, 'push_disabled', null, ['reason'=>'device removed by the user', 'device'=>$id]);
            og_reply(['devices'=>push_devices($uid)], 'Device removed.');
        case 'prefs':     og_reply(['prefs'=>notify_prefs_save($user, $data)], 'Notification settings saved.');
        case 'read_all':   // all, or one module ("Mark all read" on a filtered list); chats are marked read inside Messages
            og_reply(['unread'=>notify_read_all($uid, notify_filter((string)($data['module'] ?? '')))]);
        case 'quiet':      og_reply(og_quiet_save($uid, $data), 'Quiet hours saved.');
        case 'test':
            if (!push_devices($uid)) og_fail('Turn on notifications on this device first.', 409);
            notify_event('test', [['users', [$uid]]], null, 'alerts');
            $r = push_flush(6);
            og_reply($r, $r['sent'] ? 'Test sent. It should appear on your device in a few seconds.' : ($r['failed'] ? 'The test could not be delivered. See the device list, or ask IT to check that the server can reach the push services.' : 'Test queued.'));
        case 'flush':
            notify_tick();
            og_reply(push_flush(4));
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
