<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — what is notified, to whom, and with which words.
 *
 * Rules
 *  - Only people who are active, allowed to sign in, and hold the role that acts on the item receive it. The role is
 *    checked again just before sending (push_flush) and again when the notification is opened (notify/api.php).
 *  - The person who did the action is never notified about it.
 *  - Words are generic: never an applicant, payee, place, amount, OR number or event name. Details are shown only inside
 *    OG after sign-in.
 *  - Each notification is also kept in OG_Notifications (the Alerts list in the app), so nothing depends on the phone.
 */
require_once __DIR__.'/push.php';
require_once __DIR__.'/devices.php';   // quiet hours

/* type => [module, setting label, one, many (%d), urgency] */
const NOTIFY_EVENTS = [
    'ar_for_approval'      => ['donations', 'Donation requests waiting for my approval', 'A donation request needs your approval', '%d donation requests need your approval', 'high'],
    'ar_returned'          => ['donations', 'Donation requests returned for correction', 'A donation request was returned for correction', '%d donation requests were returned for correction', 'high'],
    'ar_decided'           => ['donations', 'Donation requests approved or declined', 'A donation request was decided', '%d donation requests were decided', 'normal'],
    'ar_release_corrected' => ['donations', 'Corrections to release records', 'A release record was corrected', '%d release records were corrected', 'normal'],
    'ar_unreleased'        => ['donations', 'Daily reminder: vouchers not yet released', 'Vouchers are waiting to be released', 'Vouchers are waiting to be released', 'normal'],
    'ar_event_soon'        => ['donations', 'Daily reminder: approved requests whose event is near', 'An approved donation is due soon', 'Approved donations are due soon', 'normal'],
    'fb_new'               => ['facilities', 'New facility requests', 'New facility request', '%d new facility requests', 'high'],
    'fb_for_approval'      => ['facilities', 'Facility bookings waiting for my approval', 'A facility booking is waiting for approval', '%d facility bookings are waiting for approval', 'high'],
    'fb_change'            => ['facilities', 'Booking changes and cancellations to decide', 'A booking change needs a decision', '%d booking changes need a decision', 'high'],
    'fb_pay_due'           => ['facilities', 'Payment deadlines within 6 hours', 'A facility payment deadline is near', '%d facility payment deadlines are near', 'normal'],
    'jo_for_approval'      => ['joborders', 'Job orders waiting for my approval', 'A job order is waiting for approval', '%d job orders are waiting for approval', 'high'],
    'jo_returned'          => ['joborders', 'Job orders returned to draft', 'A job order was returned to draft', '%d job orders were returned to draft', 'normal'],
    'jo_sign'              => ['joborders', 'Job orders waiting for the digital signature', 'Job orders are waiting for the digital signature', 'Job orders are waiting for the digital signature', 'normal'],
    'jo_ending'            => ['joborders', 'Daily reminder: job orders ending within 7 days', 'A job order ends soon', 'Job orders end soon', 'normal'],
    'jo_dtr_open'          => ['joborders', 'Monthly DTR list opened', "This month's DTR and accomplishment report list is open", "This month's DTR and accomplishment report list is open", 'normal'],
    'lv_for_action'        => ['leave', 'Leave requests waiting for my decision', 'A leave request needs your decision', '%d leave requests need your decision', 'high'],   // v4.0.6 (generic wording: no names, dates or amounts)
    'lv_update'            => ['leave', 'Updates on my leave requests', 'Your leave request has an update', 'Your leave requests have updates', 'high'],
    'tr_for_action'        => ['travel', 'Travel requests waiting for my decision', 'A travel request needs your decision', '%d travel requests need your decision', 'high'],
    'tr_update'            => ['travel', 'Updates on my travel requests', 'Your travel request has an update', 'Your travel requests have updates', 'high'],
    'buzz'                 => ['messenger', 'Buzz in chats (sound and vibration)', 'Someone buzzed you', '%d buzzes', 'high'],
    'message'              => ['messenger', 'Messages (sender’s name; the text only if you choose)', 'New message', '%d new messages', 'high'],
    'call_missed'          => ['messenger', 'Missed calls (voice and video calls in Chats)', 'You missed a call', '%d missed calls', 'high'],   // v4.0 phase 3
    'project_assigned'     => ['projects', 'Tasks assigned to me', 'A task was assigned to you', '%d tasks were assigned to you', 'high'],
    'project_due'          => ['projects', 'Daily reminder: my tasks due today', 'You have a task due today', 'You have %d tasks due today', 'normal'],
    'project_missed'       => ['projects', 'Missed tasks of people I assigned or supervise', 'A task was missed', '%d tasks were missed', 'high'],
    'project_comment'      => ['projects', 'Comments on my tasks', 'New comment on a task', '%d new comments on tasks', 'normal'],
    'project_done'         => ['projects', 'Shared tasks marked done by someone else', 'A task was marked done', '%d tasks were marked done', 'normal'],
    'project_mention'      => ['projects', 'When someone @mentions me in a task', 'You were mentioned in a task', 'You were mentioned in %d tasks', 'high'],
    'project_due_soon'     => ['projects', 'Reminder: my tasks due tomorrow', 'You have a task due tomorrow', 'You have %d tasks due tomorrow', 'normal'],
    'project_message'      => ['projects', 'Messages in my projects', 'New message in a project', '%d new messages in projects', 'normal'],   // v4.16.0
    'project_waiting'      => ['projects', 'Tasks waiting for someone else', 'A task is waiting for someone else', '%d tasks are waiting for someone else', 'normal'],
    'dm_floating'          => ['documents', 'Documents I released or created that no office has received (48 working hours)', 'A document has not been received by the next office', '%d documents have not been received by the next office', 'normal'],
    'dm_remind'            => ['documents', 'Reminders from other offices to receive a document', 'An office asks you to receive a document', '%d documents are waiting to be received', 'normal'],
    'dm_watch'             => ['documents', 'Moves of documents I watch', 'A document you watch has moved', '%d documents you watch have moved', 'normal'],
    'dm_digest'            => ['documents', 'Weekly digest (Monday)', 'Your weekly document digest is ready', 'Your weekly document digest is ready', 'normal'],
    // v4.6.3: Ship Document (route dm-ship)
    'dm_ship_tagged'       => ['documents', 'Documents tagged to me for shipping (liaison officer)', 'A document was tagged to you for shipping', '%d documents were tagged to you for shipping', 'normal'],
    'dm_ship_left'         => ['documents', 'Waybills with a document I tagged leave for their branch', 'A waybill with your document has left', '%d waybills with your documents have left', 'normal'],
    'dm_ship_checked'      => ['documents', 'Shipments checked on arrival with a damaged, missing or other document', 'A shipped document needs attention', '%d shipped documents need attention', 'normal'],
    'memo_new'             => ['account', 'New office issuances for me or my office', 'A new office issuance was posted', '%d new office issuances were posted', 'normal'],   // v4.15.0 (generic wording: no number or subject)
    'new_device'           => ['account', 'A new phone signed in to my account', 'Your account was signed in on a new phone', 'Your account was signed in on new phones', 'high'],
    'access_changed'       => ['account', 'Changes to my PGR-WORKSPACE access', 'Your PGR-WORKSPACE access was updated', 'Your PGR-WORKSPACE access was updated', 'normal'],
    'birthday'             => ['account', 'My birthday greeting', 'Happy birthday! Everyone at the Governor’s Office greets you today', 'Happy birthday! Everyone at the Governor’s Office greets you today', 'normal'],
    'test'                 => ['account', 'Test', 'Test notification from PGR-WORKSPACE', 'Test notification from PGR-WORKSPACE', 'high'],
];
/**
 * v4.6.0 — Tasks became Projects: the 8 task_* types are now project_*, in the module (category and filter) projects. OG_Notifications is shared with the older OG Workspace, which keeps writing the old names and
 * whose stored rows are never rewritten: every list, count, filter and the opening of a row reads the old names as the new keys (notify_type_key, notify_module_key). Muting is per new type only: a mute stored
 * for task_x belongs to the older OG Workspace and is not read (with workspace_database OFF the mute of the type that is written, task_x, is the one that counts: see notify_write_type).
 */
const NOTIFY_LEGACY_TYPES = ['task_assigned'=>'project_assigned', 'task_due'=>'project_due', 'task_missed'=>'project_missed', 'task_comment'=>'project_comment', 'task_done'=>'project_done',
    'task_mention'=>'project_mention', 'task_due_soon'=>'project_due_soon', 'task_waiting'=>'project_waiting'];
/** The type a stored EventType stands for: task_x is project_x, everything else is as it is. */
function notify_type_key(string $stored): string { return NOTIFY_LEGACY_TYPES[$stored] ?? $stored; }
/** The module a stored OG_Notifications.Module stands for: tasks is projects, everything else is as it is (PGR_MODULE_ALIAS, app/access.php). */
function notify_module_key(string $stored): string { return pgr_module_key($stored); }
/** The stored EventType values that stand for a type: the type itself, then the old names (project_done => [project_done, task_done]). */
function notify_types_of(string $type): array { return array_merge([$type], array_keys(array_filter(NOTIFY_LEGACY_TYPES, fn(string $to): bool => $to === $type))); }
/*
 * Ruling R8 — what is WRITTEN depends on the switch, in this one place (notify_event and the notification settings call it; the Projects code always says the new names).
 * workspace_database off: the Projects tables are still the older OG Workspace's own (OGT_), whose bell understands only the old names, so every row, route, dedupe key and mute is written as before v4.6.0
 * (task_x, the module tasks, tk/<id>, tk-project:<id>, tk-mine ..., dedupe task_x:...). On: the new names. Reading folds both into Projects either way. $on: the switch (default: ws_enabled()).
 */
const NOTIFY_LEGACY_ROUTES = ['prj-project:'=>'tk-project:', 'prj-mine'=>'tk-mine', 'prj-assigned'=>'tk-assigned', 'prj-team'=>'tk-team', 'prj-monitoring'=>'tk-monitoring', 'prj/'=>'tk/'];
/** The EventType to store (and to check a mute against) for a type of NOTIFY_EVENTS. */
function notify_write_type(string $type, ?bool $on = null): string {
    if ($on ?? ws_enabled()) return $type;
    $old = array_search($type, NOTIFY_LEGACY_TYPES, true);
    return $old === false ? $type : (string)$old;
}
/** The Module to store for the module of an event (projects is stored as tasks with the switch off). */
function notify_write_module(string $module, ?bool $on = null): string {
    return ($on ?? ws_enabled()) ? $module : (pgr_module_names($module)[1] ?? $module);
}
/** The Route to store: with the switch off the prj- routes of the Projects code get their old prefix, any other route is as it is. */
function notify_write_route(string $route, ?bool $on = null): string {
    if ($on ?? ws_enabled()) return $route;
    foreach (NOTIFY_LEGACY_ROUTES as $new => $old) if (str_starts_with($route, $new)) return $old.substr($route, strlen($new));
    return $route;
}
/** The DedupeKey to store: with the switch off a key that starts with a project_ type (project_missed:2026-10-28:<id>) starts with the old type. */
function notify_write_dedupe(string $key, ?bool $on = null): string {
    if ($on ?? ws_enabled()) return $key;
    foreach (NOTIFY_LEGACY_TYPES as $old => $new) if (str_starts_with($key, $new.':')) return $old.substr($key, strlen($new));
    return $key;
}
const NOTIFY_TABLES = ['donations'=>'OGAR', 'facilities'=>'OGFB', 'joborders'=>'OGJO'];
/*
 * Routes say where the app opens a notification ("prj/15", "msg/7", "dm/PGO-D-2026-00012", "fb/3"; before v4.6.0 the Projects routes had another prefix: the rows stored then still carry it and the screens still open them). An optional
 * "#anchor" after the route names the exact item inside that screen ("prj/15#c-88" = comment 88), which is scrolled into
 * view and highlighted for a moment. Anchors in use: c-<comment> s-<sub-task> a-<task activity> m-<chat message>
 * r-<DMTS route step> (also used as data-anchor="…" on the elements on screen).
 */
function notify_route(string $route, string $anchor = ''): string {
    $anchor = preg_match('/^[a-z]{1,3}-[A-Za-z0-9_-]{1,40}$/D', $anchor) ? $anchor : '';
    return mb_substr($route.($anchor !== '' ? '#'.$anchor : ''), 0, 200);
}

function notify_urgency(string $type): string { return NOTIFY_EVENTS[notify_type_key($type)][4] ?? 'normal'; }
function notify_table_ok(string $table): bool {
    static $ok = [];
    return $ok[$table] ??= (bool)(og_one("SELECT CASE WHEN OBJECT_ID('dbo.$table', 'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0);
}

/**
 * Who receives: $who is a list of rules
 *   ['OGAR', ['approver']]           people with one of these roles in that module's access table
 *   ['users', [12, 15]]              these people (still filtered to active, sign-in allowed)
 *   ['super_admin']                  Super Admins
 * Returns og_users ids.
 */
function notify_recipients(array $who): array {
    $ids = [];
    foreach ($who as $rule) {
        if ($rule[0] === 'users') { foreach ((array)$rule[1] as $u) if ((int)$u > 0) $ids[(int)$u] = true; continue; }
        // v4.0: "Super Admins" = administrators with the Business-module administrator right (the module 'admin' role)
        if ($rule[0] === 'super_admin') { foreach (og_all(pgr_installed() ? "SELECT u.id FROM dbo.og_users u WHERE u.role=N'super_admin' AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId=u.id AND r.RightKey='modules')" : "SELECT id FROM dbo.og_users WHERE 1=0") as $r) $ids[(int)$r['id']] = true; continue; }
        $table = $rule[0].'_Access';
        if (!notify_table_ok($table) || !$rule[1]) continue;
        $marks = implode(',', array_fill(0, count($rule[1]), '?'));
        foreach (og_all("SELECT DISTINCT ActorId FROM dbo.$table WHERE IsActive=1 AND RoleName IN ($marks)", array_values($rule[1])) as $r) if (ctype_digit((string)$r['ActorId'])) $ids[(int)$r['ActorId']] = true;
    }
    if (!$ids) return [];
    $list = array_keys($ids);
    $marks = implode(',', array_fill(0, count($list), '?'));
    return array_map('intval', array_column(og_all("SELECT id FROM dbo.og_users WHERE id IN ($marks) AND status=N'active' AND login_allowed=1", $list), 'id'));
}
/** NeedRoles text kept with each notification: "OGAR:approver|OGFB:staff,suboffice|SA". Empty = any active user. */
function notify_need(array $who): string {
    $parts = [];
    foreach ($who as $rule) {
        if ($rule[0] === 'super_admin') $parts[] = 'SA';
        elseif ($rule[0] !== 'users') $parts[] = $rule[0].':'.implode(',', $rule[1]);
    }
    return implode('|', array_unique($parts));
}
/** Still allowed to receive / open this notification? Active, sign-in allowed, and (if roles were required) still holds one. */
function notify_still_allowed(array $n): bool {
    $u = og_one('SELECT id, role, status, login_allowed FROM dbo.og_users WHERE id=?', [(int)$n['UserId']]);
    if (!$u || $u['status'] !== 'active' || !(int)$u['login_allowed']) return false;
    if (!pgr_notify_module_allowed((int)$u['id'], (string)($n['Module'] ?? ''))) return false;   // v4.0: module turned off
    $need = trim((string)$n['NeedRoles']);
    if ($need === '') return true;
    foreach (explode('|', $need) as $part) {
        if ($part === 'SA') { if ($u['role'] === 'super_admin' && pgr_installed() && og_one("SELECT 1 AS ok FROM dbo.PGR_AdminRights WHERE UserId=? AND RightKey='modules'", [(int)$u['id']])) return true; continue; }
        [$prefix, $roles] = array_pad(explode(':', $part, 2), 2, '');
        if (!preg_match('/^OG(AR|FB|JO)$/', $prefix) || !notify_table_ok($prefix.'_Access')) continue;
        $list = array_filter(explode(',', $roles));
        if (!$list) continue;
        $marks = implode(',', array_fill(0, count($list), '?'));
        if (og_one("SELECT TOP (1) 1 AS ok FROM dbo.{$prefix}_Access WHERE ActorId=? AND IsActive=1 AND RoleName IN ($marks)", array_merge([(string)$u['id']], $list))) return true;
    }
    return false;
}

/**
 * Records a notification for each recipient and queues it for each of their phones. Never throws: a notification
 * problem must not undo the action that caused it (the call sits inside the action's transaction).
 * $route: where the app opens it, e.g. "ar/15", "jo-approval". $dedupe: one per person (e.g. daily reminders).
 */
function notify_event(string $type, array $who, ?int $objectId, string $route, ?int $actorUserId = null, ?string $dedupe = null, int $count = 1): int {
    try {
        if (!isset(NOTIFY_EVENTS[$type]) || !push_ready()) return 0;
        [$module, , $one, $many] = NOTIFY_EVENTS[$type];
        $on = ws_enabled();   // ruling R8: the names written depend on the switch (notify_write_*)
        $wType = notify_write_type($type, $on); $wModule = notify_write_module($module, $on); $route = notify_write_route($route, $on);
        if ($dedupe !== null) { $dedupe = notify_write_dedupe($dedupe, $on); if (mb_strlen($dedupe) > 120) $dedupe = mb_substr($dedupe, 0, 70).'#'.substr(hash('sha256', $dedupe), 0, 40); }   // fits DedupeKey nvarchar(120), still unique
        if ($count > 1) $one = sprintf($many, $count);
        $need = notify_need($who);
        $made = 0;
        $mod = PGR_NOTIFY_MODULES[$module] ?? null;   // v4.0: nobody is notified about a module turned off for them
        // v4.4.0: the modules kept in the older OG Workspace are off for everyone HERE, but code that still runs here for them (the public booking
        // page book/, joborders/cron.php) must not swallow the OG staff's alerts: their role holders get the row, which only the OG Workspace lists and sends
        $people = notify_recipients($who);
        if ($mod !== null && !pgr_og_only($mod)) $people = pgr_filter_module_users($people, $mod);
        foreach ($people as $uid) {
            if ($actorUserId !== null && $uid === $actorUserId) continue;
            if (og_one('SELECT TOP (1) 1 AS muted FROM dbo.OG_NotifyPrefs WHERE UserId=? AND EventType=? AND Enabled=0', [$uid, $wType])) continue;
            if ($dedupe !== null && og_one('SELECT TOP (1) Id FROM dbo.OG_Notifications WHERE UserId=? AND DedupeKey=?', [$uid, $dedupe])) continue;
            $nid = (int)og_one('INSERT dbo.OG_Notifications(UserId,EventType,Module,ObjectId,Route,NeedRoles,DedupeKey,Title,Body) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,?,?)',
                [$uid, $wType, $wModule, $objectId, mb_substr($route, 0, 200), $need, $dedupe, 'PGR-WORKSPACE', $one])['id'];
            foreach (og_all('SELECT Id FROM dbo.OG_PushSubscriptions WHERE UserId=? AND IsActive=1', [$uid]) as $s)
                og_exec('INSERT dbo.OG_PushDeliveries(NotificationId,SubscriptionId) VALUES(?,?)', [$nid, (int)$s['Id']]);
            $made++;
        }
        return $made;
    } catch (Throwable $e) { error_log('OG notify '.$type.': '.$e->getMessage()); return 0; }
}
/** What the phone receives (encrypted). Generic words only; the count groups unread ones of the same kind. */
function notify_push_payload(array $n): array {
    $p = notify_push_payload_base($n);
    if (og_is_quiet((int)$n['UserId'])) { $p['silent'] = true; unset($p['vibrate']); }   // quiet hours: arrives without sound or vibration
    return $p;
}
function notify_push_payload_base(array $n): array {
    $type = notify_type_key((string)$n['EventType']);   // v4.6.0: a delivery queued before the rename carries task_x
    if ($type === 'buzz') {
        return ['id'=>(int)$n['Id'], 't'=>'buzz', 'title'=>(string)$n['Title'], 'body'=>(string)$n['Body'], 'tag'=>'buzz-'.(int)$n['ObjectId'], 'url'=>'mobile.php#n/'.(int)$n['Id'],
            'vibrate'=>[400, 120, 400, 120, 400, 120, 600], 'stay'=>true];
    }
    if ($type === 'message') {   // Messenger: the sender's name and the text (as decided), one notification per chat replacing the older one
        $all = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(), [(int)$n['UserId']])['n'] ?? 0);
        return ['id'=>(int)$n['Id'], 't'=>$type, 'title'=>(string)($n['Title'] ?: 'PGR-WORKSPACE'), 'body'=>(string)$n['Body'], 'tag'=>'msg-'.(int)$n['ObjectId'], 'url'=>'mobile.php#n/'.(int)$n['Id'], 'badge'=>$all];
    }
    $kinds = notify_types_of($type);
    $unread = (int)(og_one('SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND EventType IN ('.implode(',', array_fill(0, count($kinds), '?')).') AND ReadAt IS NULL AND CreatedAt>DATEADD(day,-3,SYSUTCDATETIME())'.notify_old_tasks_sql(), array_merge([(int)$n['UserId']], $kinds))['n'] ?? 1);   // v4.6.0: counts what the bell counts (the older OG's post-copy rows are not ours)
    $all = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(), [(int)$n['UserId']])['n'] ?? 0);
    $ev = NOTIFY_EVENTS[$type] ?? null;
    $body = $ev && $unread > 1 ? sprintf($ev[3], $unread) : (string)$n['Body'];
    return ['id'=>(int)$n['Id'], 't'=>$type, 'title'=>'PGR-WORKSPACE', 'body'=>$body, 'tag'=>$type, 'url'=>'mobile.php#n/'.(int)$n['Id'], 'badge'=>$all];
}
/** The kinds of notification this person can get (for the settings list), with their on/off state. */
function notify_prefs(array $user): array {
    $off = array_column(og_all('SELECT EventType FROM dbo.OG_NotifyPrefs WHERE UserId=? AND Enabled=0', [(int)$user['id']]), 'EventType');
    $roles = notify_user_roles($user);
    $out = [];
    foreach (NOTIFY_EVENTS as $type => $ev) {
        if ($type === 'test' || pgr_og_only((string)$ev[0])) continue;   // v4.4.0: Donations, Facility Scheduler and Job Orders notify from the older OG Workspace
        $can = match ($type) {
            'ar_for_approval' => in_array('OGAR:approver', $roles, true),
            'ar_returned', 'ar_decided', 'ar_release_corrected', 'ar_unreleased', 'ar_event_soon' => in_array('OGAR:staff', $roles, true),
            'fb_new', 'fb_pay_due' => in_array('OGFB:staff', $roles, true) || in_array('OGFB:suboffice', $roles, true),
            'fb_for_approval', 'fb_change' => in_array('OGFB:approver', $roles, true),
            'jo_for_approval' => in_array('OGJO:approver', $roles, true),
            'jo_returned', 'jo_dtr_open', 'jo_ending' => in_array('OGJO:staff', $roles, true),
            'jo_sign' => pgr_admin_can($user, 'modules'),
            default => true,
        };
        if ($can) $out[] = ['type'=>$type, 'module'=>$ev[0], 'label'=>$ev[1], 'on'=>!in_array(notify_write_type($type), $off, true)];   // ruling R8: the mute of the type that is written
    }
    return $out;
}
function notify_user_roles(array $user): array {
    $out = [];
    foreach (NOTIFY_TABLES as $prefix) {
        if (!notify_table_ok($prefix.'_Access')) continue;
        foreach (og_all("SELECT RoleName FROM dbo.{$prefix}_Access WHERE ActorId=? AND IsActive=1", [(string)$user['id']]) as $r) $out[] = $prefix.':'.$r['RoleName'];
    }
    return $out;
}
function notify_prefs_save(array $user, array $d): array {
    $allowed = array_column(notify_prefs($user), 'type');
    foreach ((array)($d['prefs'] ?? []) as $type => $on) {
        if (!in_array($type, $allowed, true)) continue;
        $written = notify_write_type((string)$type);   // ruling R8
        og_exec('DELETE dbo.OG_NotifyPrefs WHERE UserId=? AND EventType=?', [(int)$user['id'], $written]);
        if (!$on) og_exec('INSERT dbo.OG_NotifyPrefs(UserId,EventType,Enabled) VALUES(?,?,0)', [(int)$user['id'], $written]);
    }
    return notify_prefs($user);
}

/* ======================================================================= time-based reminders (no background worker) */

/**
 * Checks deadlines and daily reminders at most every 10 minutes, then sends what is waiting. Runs from notify/api.php
 * when anyone uses OG, and from notify/cron.php when Task Scheduler is set up (then reminders also go out when nobody
 * is using OG).
 */
function notify_tick(bool $force = false): array {
    try {   // the Projects (tasks) sweep rides on the same regular check (it limits itself to once every 5 minutes)
        if (og_one("SELECT OBJECT_ID(N'dbo.PRJ_Settings', N'U') AS t")['t'] ?? null) { require_once __DIR__.'/projects.php'; ogt_sweep(); }
    } catch (Throwable $e) { error_log('OG tasks sweep (tick): '.$e->getMessage()); }
    if (!push_ready()) return ['ran'=>false];
    // Module checks that ride on the same tick (each limits itself; a failure never stops the others):
    //   app/dmts_alerts.php  dmx_tick()  — floating / in-transit documents 48 working hours, watched documents
    //   app/dmts_insights.php dmi_tick() — the Monday digest
    //   app/projects.php     ogt_tick()  — due-tomorrow reminders and other time-based task alerts
    //   app/birthdays.php    ogb_tick()  — the birthday greeting notification (v3.76), once a day per celebrant
    foreach (['dmts_alerts.php'=>'dmx_tick', 'dmts_insights.php'=>'dmi_tick', 'projects.php'=>'ogt_tick', 'birthdays.php'=>'ogb_tick'] as $file => $fn) {
        try { if (is_file(__DIR__.'/'.$file)) { require_once __DIR__.'/'.$file; if (function_exists($fn)) $fn(); } }
        catch (Throwable $e) { error_log('OG tick '.$fn.': '.$e->getMessage()); }
    }
    $cfg = og_one('SELECT LastTickAt, CASE WHEN LastTickAt IS NULL OR LastTickAt<DATEADD(minute,-10,SYSUTCDATETIME()) THEN 1 ELSE 0 END AS due FROM dbo.OG_PushConfig WHERE Id=1');
    if (!$force && $cfg && !(int)$cfg['due']) return ['ran'=>false];
    if ($cfg) og_exec('UPDATE dbo.OG_PushConfig SET LastTickAt=SYSUTCDATETIME() WHERE Id=1');
    $tz = new DateTimeZone('Asia/Manila'); $now = new DateTimeImmutable('now', $tz); $day = $now->format('Y-m-d');
    $made = 0;
    // v4.4.0: the reminders of Donations, Facility Scheduler and Job Orders are checked by the older OG Workspace, not here (pgr_og_only)
    try {   // facility payment deadlines within 6 hours (PayDueAt is Manila time)
        if (!pgr_og_only('facilities') && notify_table_ok('OGFB_Requests')) foreach (og_all("SELECT r.Id, f.Location FROM dbo.OGFB_Requests r JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId
            WHERE r.Status=N'awaiting_payment' AND r.PayDueAt>? AND r.PayDueAt<=?", [$now->format('Y-m-d H:i:s'), $now->modify('+6 hours')->format('Y-m-d H:i:s')]) as $r)
            $made += notify_event('fb_pay_due', notify_fb_staff((string)$r['Location']), (int)$r['Id'], 'fb/'.(int)$r['Id'], null, 'fb_pay_due:'.(int)$r['Id']);
    } catch (Throwable $e) { error_log('OG notify tick fb: '.$e->getMessage()); }
    if ((int)$now->format('G') >= 8) {
        try {   // vouchers issued more than 7 days ago and still not released — once a day
            if (!pgr_og_only('donations') && notify_table_ok('OGAR_Vouchers') && og_one("SELECT TOP (1) 1 AS x FROM dbo.OGAR_Vouchers WHERE Status=N'issued' AND ReleasedOn IS NULL AND IssuedOn<=?", [$now->modify('-7 days')->format('Y-m-d')]))
                $made += notify_event('ar_unreleased', [['OGAR', ['staff']]], null, 'ar-list/processing', null, 'ar_unreleased:'.$day);
        } catch (Throwable $e) { error_log('OG notify tick ar: '.$e->getMessage()); }
        try {   // approved donations whose event is within 3 days and nothing released yet — once a day, Donations staff
            if (!pgr_og_only('donations') && notify_table_ok('OGAR_Requests') && og_one("SELECT TOP (1) 1 AS x FROM dbo.OGAR_Requests r WHERE r.Status IN (N'approved', N'processing') AND r.EventDate IS NOT NULL
                AND r.EventDate>=? AND r.EventDate<=? AND NOT EXISTS (SELECT 1 FROM dbo.OGAR_Vouchers v WHERE v.RequestId=r.Id AND v.Status=N'issued' AND v.ReleasedOn IS NOT NULL)", [$day, $now->modify('+3 days')->format('Y-m-d')]))
                $made += notify_event('ar_event_soon', [['OGAR', ['staff']]], null, 'ar-list/approved', null, 'ar_event_soon:'.$day);
        } catch (Throwable $e) { error_log('OG notify tick ar event: '.$e->getMessage()); }
        try {   // job orders ending within 7 days — once a day, JO staff (renewals are drafted from the order)
            if (!pgr_og_only('joborders') && notify_table_ok('OGJO_Orders') && og_one("SELECT TOP (1) 1 AS x FROM dbo.OGJO_Orders WHERE Status=N'signed' AND EffectiveTo>=? AND EffectiveTo<=?", [$day, $now->modify('+7 days')->format('Y-m-d')]))
                $made += notify_event('jo_ending', [['OGJO', ['staff']]], null, 'jo-ending', null, 'jo_ending:'.$day);
        } catch (Throwable $e) { error_log('OG notify tick jo ending: '.$e->getMessage()); }
        try {   // job orders approved but waiting for the PNPKI signature — once a day, Super Admins
            if (!pgr_og_only('joborders') && notify_table_ok('OGJO_Orders') && og_one("SELECT TOP (1) 1 AS x FROM dbo.OGJO_Orders WHERE Status=N'signed' AND SignatureMode=N'pending'"))
                $made += notify_event('jo_sign', [['super_admin']], null, 'jo-approved', null, 'jo_sign:'.$day);
        } catch (Throwable $e) { error_log('OG notify tick jo: '.$e->getMessage()); }
    }
    return ['ran'=>true, 'made'=>$made];
}
/**
 * v4.4.0 — " AND Module NOT IN (…)": the notifications PGR-WORKSPACE shows, counts, marks read and sends. Those of the modules kept in the older
 * OG Workspace (PGR_OG_ONLY_MODULES, the same names as OG_Notifications.Module) are left in the shared table for that system. $col = the column
 * (e.g. "n.Module"). Built from the constant only: no input reaches it. '' for a column that is not a plain name.
 * v4.6.0: notify_shown_sql() is this half and the one below it, the two ways a notification of the shared table is left to the older OG Workspace; a caller that has one of them already in its statement uses the other alone.
 */
function notify_hidden_modules_sql(string $col = 'Module'): string {
    $hide = array_keys(array_filter(PGR_NOTIFY_MODULES, fn($m) => pgr_og_only($m)));
    if (!$hide || !preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $col)) return '';
    return ' AND '.$col.' NOT IN ('.implode(', ', array_map(fn($m) => "N'".$m."'", $hide)).')';
}
/**
 * v4.6.0 — " AND NOT (<p>EventType LIKE N'task[_]%' AND <p>Title = N'OG Workspace' AND <p>CreatedAt > '<copy time>')", or '' when there is no copy time (the switch is off, or ws_projects_copied_at has none): with the switch on the older OG
 * Workspace keeps writing its Tasks notifications into the shared table after the copy; those are its own, not the copy's, and are left to it like the modules above. Those written before the copy belong to the tasks that were copied: they
 * stay shown. <p> is the alias in front of $col, if it has one ("n." for "n.Module"). Built from the copy time, which only lets a time through (ws_projects_copied_at): no request input reaches it.
 */
function notify_old_tasks_sql(string $col = 'Module'): string {
    if (!preg_match('/^[A-Za-z_][A-Za-z0-9_.]*$/', $col)) return '';
    $copied = ws_projects_copied_at();
    if ($copied === null) return '';
    $dot = strrpos($col, '.'); $p = $dot === false ? '' : substr($col, 0, $dot + 1);
    return " AND NOT ({$p}EventType LIKE N'task[_]%' AND {$p}Title = N'OG Workspace' AND {$p}CreatedAt > '$copied')";
}
/**
 * v4.6.0 (final review I2) — is the stored notification $id one the rule above leaves to the older OG Workspace (its Tasks row written after the copy)? Its tk/N names a task of the older OG's own copy, which here is
 * another task (or none): the open refuses it, before anything is marked read. False with the switch off or with no copy time: no statement is sent then.
 */
function notify_older_og_task(int $id): bool {
    $rule = notify_old_tasks_sql();
    return $rule !== '' && !og_one('SELECT Id FROM dbo.OG_Notifications WHERE Id=?'.$rule, [$id]);
}
/** What PGR-WORKSPACE shows, counts, marks read and sends: both halves. With the switch off it is the v4.4.0 text. */
function notify_shown_sql(string $col = 'Module'): string { return notify_hidden_modules_sql($col).notify_old_tasks_sql($col); }
/** v4.4.0: the bell's module filters (Donations, Facility Scheduler and Job Orders are left to the older OG Workspace); v4.6.0: projects (it was tasks). */
const NOTIFY_FILTERS = ['projects', 'documents', 'account'];
/** A bell filter from a request: '' (all) or one of NOTIFY_FILTERS; the old name tasks (a page opened before the update) is read as projects. 422 for anything else. */
function notify_filter(string $module): string {
    $module = notify_module_key($module);
    if ($module !== '' && !in_array($module, NOTIFY_FILTERS, true)) og_fail('Unknown filter.', 422);
    return $module;
}
/**
 * The Alerts list of a person (notify/api.php action alerts): the newest 80 rows (of one filter, and unread only if asked) and the unread counts per module. Rows stored under the old names (task_x, tasks) are listed and counted
 * under the new ones (project_x, projects); the stored rows themselves are not changed. Chats live in Messages, and the modules of the older OG Workspace are left out (notify_shown_sql).
 */
function notify_alerts(int $uid, string $module = '', bool $unreadOnly = false): array {
    $where = "UserId=? AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(); $params = [$uid];
    if ($module !== '') { $names = pgr_module_names($module); $where .= ' AND Module IN ('.implode(',', array_fill(0, count($names), '?')).')'; array_push($params, ...$names); }
    if ($unreadOnly) $where .= ' AND ReadAt IS NULL';
    $rows = og_all("SELECT TOP (80) Id, EventType, Module, Route, Body, CreatedAt, ReadAt FROM dbo.OG_Notifications WHERE $where ORDER BY Id DESC", $params);
    foreach ($rows as &$r) { $r['EventType'] = notify_type_key((string)$r['EventType']); $r['Module'] = notify_module_key((string)$r['Module']); }
    unset($r);
    $byModule = [];
    foreach (og_all("SELECT Module, COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql()." GROUP BY Module", [$uid]) as $r) {
        $key = notify_module_key((string)$r['Module']); $byModule[$key] = ($byModule[$key] ?? 0) + (int)$r['n'];
    }
    return ['rows'=>$rows, 'unread'=>array_sum($byModule), 'byModule'=>$byModule];
}
/** "Mark all read" (notify/api.php action read_all): every notification of the person, or those of one filter (the old rows of the module included). Returns what is still unread. */
function notify_read_all(int $uid, string $module = ''): int {
    if ($module !== '') { $names = pgr_module_names($module); og_exec("UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE UserId=? AND ReadAt IS NULL AND Module IN (".implode(',', array_fill(0, count($names), '?')).") AND EventType NOT IN (N'message', N'buzz')".notify_old_tasks_sql(), array_merge([$uid], $names)); }   // v4.6.0: the older OG's Tasks rows written after the copy stay unread for the older OG (the module list is in the statement already; with the switch off nothing is added)
    else og_exec("UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(), [$uid]);   // v4.4.0: the OG Workspace's own stay unread there
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL AND EventType NOT IN (N'message', N'buzz')".notify_shown_sql(), [$uid])['n'] ?? 0);
}
/** Facility staff for a location: Capitol staff see everything; Sub-Office managers only the Sub-Office. */
function notify_fb_staff(string $location): array {
    return [['OGFB', $location === 'suboffice' ? ['staff', 'suboffice'] : ['staff']]];
}
/** Key for notify/cron.php (derived from connection.php, so nothing is stored). */
function notify_cron_key(): string { return substr(hash_hmac('sha256', 'OG notify cron', push_seal_key()), 0, 32); }
