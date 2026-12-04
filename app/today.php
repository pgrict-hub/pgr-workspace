<?php
declare(strict_types=1);
/*
 * TODAY — PGR-WORKSPACE v4.0: everyone with the Today module sees THEIR OWN day (today_personal): their tasks, the
 * documents of their own Tracking System office / held by them, and the approval items they are assigned to decide.
 * The office-wide management view (v3.29: urgent Tasks across the office, the oldest documents in the Governor's DMTS
 * office(s), money waiting, documents expected) is added only for the management list (OGI_Settings 'management';
 * default: every administrator), managed by administrators with the Workspace settings right.
 * Tasks are read straight from the PRJ_* tables (the old OGT_* ones with workspace_database off; read-only, defensive about columns that older servers lack).
 * Cached 60 seconds in OGI_Cache. Cache keys carry the account id AND its rights version, so one person's data is never
 * served to another, and a rights change is visible at once.
 */
require_once __DIR__.'/dmts_insights.php';
require_once __DIR__.'/dmts_docs.php';

const TODAY_CACHE_SECONDS = 60;
const TODAY_LIST = 8;

/** Settings right (Workspace settings) and membership of the management list (office-wide view). */
function today_access(array $user): array {
    return ['super'=>pgr_admin_can($user, 'settings'), 'member'=>dmi_is_management($user)];
}
function today_manila(): string { return dmi_now()->format('Y-m-d'); }

/** Urgent Tasks across the office: overdue, due today, missed (last 30 days), waiting for someone. */
function today_tasks(): array {
    if (!(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Tasks', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0)) return ['available'=>false];
    $hasWaiting = (bool)(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'WaitingNote') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0);
    $hasProject = (bool)(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'ProjectId') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0)
        && (bool)(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Projects', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0);
    $today = today_manila();
    $since = dmi_now()->modify('-30 days')->format('Y-m-d');
    $wcols = $hasWaiting ? 't.WaitingNote, t.WaitingSince, t.WaitingByName' : 'CAST(NULL AS nvarchar(300)) AS WaitingNote, CAST(NULL AS datetime2(0)) AS WaitingSince, CAST(NULL AS nvarchar(200)) AS WaitingByName';
    $pcols = $hasProject ? ', p.Name AS ProjectName' : ', CAST(NULL AS nvarchar(200)) AS ProjectName';
    $pjoin = $hasProject ? ' LEFT JOIN dbo.PRJ_Projects p ON p.Id=t.ProjectId' : '';
    $cols = "t.Id, t.Title, t.AssigneeName, t.AssignerName, t.DueDate, t.DueTime, t.Priority, t.Status, $wcols$pcols";
    $lists = [
        'overdue'=>["t.Status=N'open' AND t.DueDate<? AND t.DueDate>=?", [$today, $since], 't.DueDate, t.Priority DESC'],
        'today'=>["t.Status=N'open' AND t.DueDate=?", [$today], 't.Priority DESC, t.DueTime'],
        'missed'=>["t.Status=N'missed' AND t.DueDate>=?", [$since], 't.DueDate DESC'],
    ];
    if ($hasWaiting) $lists['waiting'] = ["t.Status IN (N'open', N'missed') AND t.WaitingNote IS NOT NULL AND t.WaitingNote<>N''", [], 't.WaitingSince'];
    $out = ['available'=>true, 'waitingSupported'=>$hasWaiting];
    foreach ($lists as $k => [$w, $p, $order]) {
        $n = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Tasks t WHERE $w", $p)['n'] ?? 0);
        $rows = og_all("SELECT TOP (".TODAY_LIST.") $cols FROM dbo.PRJ_Tasks t$pjoin WHERE $w ORDER BY $order", $p);
        $out[$k] = ['count'=>$n, 'rows'=>array_map(fn($r) => ['id'=>(int)$r['Id'], 'title'=>(string)$r['Title'], 'assignee'=>(string)$r['AssigneeName'], 'assigner'=>(string)$r['AssignerName'],
            'due'=>substr((string)$r['DueDate'], 0, 10), 'dueTime'=>(string)($r['DueTime'] ?? ''), 'priority'=>(int)$r['Priority'], 'status'=>(string)$r['Status'],
            'project'=>(string)($r['ProjectName'] ?? ''), 'waiting'=>!empty($r['WaitingNote']) ? ['note'=>(string)$r['WaitingNote'], 'by'=>(string)($r['WaitingByName'] ?? ''), 'since'=>dmi_ts($r['WaitingSince'])] : null], $rows)];
    }
    return $out;
}

/** Documents for the Governor's DMTS office(s): oldest held, money waiting (top 5, where they are), expected today. */
function today_documents(): array {
    if (!dmts_enabled()) return ['available'=>false];
    $offices = dmi_digest_offices();
    $al = []; foreach ($offices as $ab) $al = array_merge($al, dmi_office_aliases($ab));
    $al = array_values(array_unique($al));
    $scope = ['all'=>false, 'key'=>implode(',', $offices), 'label'=>implode(', ', $offices), 'aliases'=>$al, 'names'=>$al];
    [$o, $op] = dmi_open_sql(['all'=>true, 'key'=>'*', 'aliases'=>[], 'names'=>[]], $al);
    $held = (int)(dmts_one("WITH o AS ($o) SELECT COUNT(*) AS n FROM o", $op)['n'] ?? 0);
    $oldest = array_map('dmi_open_row', dmts_all("WITH o AS ($o) SELECT TOP (5) * FROM o ORDER BY since", $op));
    [$m, $mp] = dmi_money_sql($scope, dmi_from(365));
    $money = dmts_all("WITH m AS ($m) SELECT TOP (5) * FROM m ORDER BY amount DESC", $mp);
    $total = dmts_one("WITH m AS ($m) SELECT COUNT(*) AS n, SUM(amount) AS s FROM m", $mp);
    return ['available'=>true, 'offices'=>$offices, 'held'=>$held, 'oldest'=>$oldest, 'expected'=>dmi_expected($scope),
        'money'=>array_map(fn($r) => ['code'=>(string)$r['code'], 'type'=>(string)$r['dtype'], 'amount'=>(float)$r['amount'], 'payee'=>(string)$r['payee'], 'state'=>(string)$r['state'],
            'where'=>(string)$r['loc'], 'since'=>dmi_ts($r['moved_at'])], $money),
        'moneyTotal'=>round((float)($total['s'] ?? 0), 2), 'moneyDocs'=>(int)($total['n'] ?? 0)];
}

/** The office-wide management view (management list only — never call it for anyone else). */
function today_data(array $user): array {
    $tk = pgr_module_allowed($user, 'projects'); $dm = pgr_module_allowed($user, 'tracking');
    return dmi_cached('today', 'M'.(int)$user['id'].'.'.(int)($user['rights_version'] ?? 0), 0, function () use ($tk, $dm) {
        $out = ['date'=>today_manila()];
        if (!$tk) $out['tasks'] = ['available'=>false, 'off'=>true];
        else try { $out['tasks'] = today_tasks(); } catch (Throwable $e) { error_log('OG today tasks: '.$e->getMessage()); $out['tasks'] = ['available'=>false, 'error'=>'Tasks could not be read just now.']; }
        if (!$dm) $out['documents'] = ['available'=>false, 'off'=>true];
        else try { $out['documents'] = today_documents(); }
        catch (DmtsError $e) { $out['documents'] = ['available'=>false, 'error'=>$e->getMessage()]; }
        catch (Throwable $e) { error_log('OG today documents: '.$e->getMessage()); $out['documents'] = ['available'=>false, 'error'=>'Documents could not be read just now.']; }
        return $out;
    }, TODAY_CACHE_SECONDS);
}

/* ======================================================================= personal view (everyone with Today) */

/** My tasks: where I am the person responsible (assignee, or a responsible collaborator). */
function today_my_tasks(string $hid): array {
    if (!(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Tasks', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0)) return ['available'=>false];
    if ($hid === '') return ['available'=>false, 'error'=>'Your account is not linked to HRMIS, so no tasks can be given to you.'];
    $hasPeople = (bool)(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_TaskPeople', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0);
    $hasProject = (bool)(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'ProjectId') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0)
        && (bool)(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PRJ_Projects', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'] ?? 0);
    $mine = $hasPeople ? "(t.AssigneeHrmisId=? OR EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople ip WHERE ip.TaskId=t.Id AND ip.RoleName=N'responsible' AND ip.HrmisId=?))" : 't.AssigneeHrmisId=?';
    $mp = $hasPeople ? [$hid, $hid] : [$hid];
    $today = today_manila();
    $since = dmi_now()->modify('-30 days')->format('Y-m-d');
    $pcols = $hasProject ? ', p.Name AS ProjectName' : ', CAST(NULL AS nvarchar(200)) AS ProjectName';
    $pjoin = $hasProject ? ' LEFT JOIN dbo.PRJ_Projects p ON p.Id=t.ProjectId' : '';
    $lists = [
        'overdue'=>["t.Status=N'open' AND t.DueDate<? AND t.DueDate>=?", [$today, $since], 't.DueDate, t.Priority DESC'],
        'today'=>["t.Status=N'open' AND t.DueDate=?", [$today], 't.Priority DESC, t.DueTime'],
        'missed'=>["t.Status=N'missed' AND t.DueDate>=?", [$since], 't.DueDate DESC'],
    ];
    $out = ['available'=>true];
    foreach ($lists as $k => [$w, $p, $order]) {
        $params = array_merge($mp, $p);
        $n = (int)(og_one("SELECT COUNT(*) AS n FROM dbo.PRJ_Tasks t WHERE $mine AND $w", $params)['n'] ?? 0);
        $rows = og_all("SELECT TOP (".TODAY_LIST.") t.Id, t.Title, t.AssignerName, t.DueDate, t.DueTime, t.Priority, t.Status$pcols FROM dbo.PRJ_Tasks t$pjoin WHERE $mine AND $w ORDER BY $order", $params);
        $out[$k] = ['count'=>$n, 'rows'=>array_map(fn($r) => ['id'=>(int)$r['Id'], 'title'=>(string)$r['Title'], 'assigner'=>(string)$r['AssignerName'],
            'due'=>substr((string)$r['DueDate'], 0, 10), 'dueTime'=>(string)($r['DueTime'] ?? ''), 'priority'=>(int)$r['Priority'], 'status'=>(string)$r['Status'], 'project'=>(string)($r['ProjectName'] ?? '')], $rows)];
    }
    return $out;
}
/** My documents: my own Tracking System office and what I hold (the same lists the Tracking System shows me). */
function today_my_documents(array $user): array {
    if (!dmts_enabled()) return ['available'=>false];
    $ctx = dmr_context($user);
    $one = static function (callable $f) { try { return $f(); } catch (Throwable $e) { error_log('PGR today documents: '.$e->getMessage()); return null; } };
    $n = static fn(string $area, string $tab, string $filter = '') => dmd_list($ctx, $area, $tab, $filter, '', 1, 10, true)['total'];
    return ['available'=>true, 'office'=>(string)$ctx['display'], 'counts'=>[
        'incoming'=>$one(fn() => $n('queue', 'incoming')), 'pending'=>$one(fn() => $n('queue', 'pending')), 'overdue'=>$one(fn() => $n('queue', 'pending', 'overdue')),
        'mine'=>$one(fn() => $n('act', 'pending')), 'processing'=>$one(fn() => $n('my', 'processing')), 'transfers'=>$one(fn() => dmt_incoming_count($ctx))]];
}
/** Approval items assigned to me in the modules I use (counts only; the lists stay in each module). */
function today_my_approvals(array $user): array {
    $items = [];
    $table = static fn(string $t) => (bool)(og_one('SELECT CASE WHEN OBJECT_ID(?, N\'U\') IS NULL THEN 0 ELSE 1 END AS ok', ['dbo.'.$t])['ok'] ?? 0);
    $roles = static function (callable $f) { try { return $f(); } catch (OgError) { return []; } };
    if (pgr_module_allowed($user, 'donations') && function_exists('ar_roles') && $table('OGAR_Access') && $table('OGAR_Requests')) {
        $r = $roles(fn() => ar_roles($user));
        if (array_intersect($r, ['approver', 'admin'])) $items[] = ['module'=>'donations', 'label'=>'Donation requests for approval', 'view'=>'approvals',
            'count'=>(int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGAR_Requests WHERE Status='for_approval'")['n'] ?? 0)];
    }
    if (pgr_module_allowed($user, 'joborders') && function_exists('jo_roles') && $table('OGJO_Access') && $table('OGJO_Orders')) {
        $r = $roles(fn() => jo_roles($user));
        if (array_intersect($r, ['approver', 'admin'])) $items[] = ['module'=>'joborders', 'label'=>'Job orders for approval', 'view'=>'jo-approval',
            'count'=>(int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGJO_Orders WHERE Status='for_approval'")['n'] ?? 0)];
    }
    if (pgr_module_allowed($user, 'facilities') && function_exists('fb_roles') && $table('OGFB_Access') && $table('OGFB_Requests')) {
        $r = $roles(fn() => fb_roles($user));
        if (in_array('approver', $r, true)) { try { $items[] = ['module'=>'facilities', 'label'=>'Facility bookings for approval', 'view'=>'fb-approval', 'count'=>(int)(fb_counts($r)['approval'] ?? 0)]; } catch (Throwable $e) { error_log('PGR today facilities: '.$e->getMessage()); } }
    }
    return $items;
}
/** Everything on the personal Today (cached 60 s per account and rights version). */
function today_personal(array $user): array {
    return dmi_cached('today', 'P'.(int)$user['id'].'.'.(int)($user['rights_version'] ?? 0).'.'.substr(md5((string)($user['username'] ?? '')), 0, 6), 0, function () use ($user) {
        $out = [];
        if (!pgr_module_allowed($user, 'projects')) $out['tasks'] = ['available'=>false, 'off'=>true];
        else { try { $out['tasks'] = today_my_tasks((string)($user['hrmis_id'] ?? '')); } catch (Throwable $e) { error_log('PGR today my tasks: '.$e->getMessage()); $out['tasks'] = ['available'=>false, 'error'=>'Your tasks could not be read just now.']; } }
        if (!pgr_module_allowed($user, 'tracking')) $out['documents'] = ['available'=>false, 'off'=>true];
        else {
            try { $out['documents'] = today_my_documents($user); }
            catch (DmtsError $e) { $out['documents'] = ['available'=>false, 'error'=>$e->getMessage()]; }
            catch (Throwable $e) { error_log('PGR today my documents: '.$e->getMessage()); $out['documents'] = ['available'=>false, 'error'=>'Your documents could not be read just now.']; }
        }
        try { $out['approvals'] = today_my_approvals($user); } catch (Throwable $e) { error_log('PGR today approvals: '.$e->getMessage()); $out['approvals'] = []; }
        return $out;
    }, TODAY_CACHE_SECONDS);
}

/* ======================================================================= settings (Workspace settings right) */

function today_settings(): array {
    $raw = dmi_setting('management');
    $ids = dmi_management_ids();
    $people = $ids ? og_all('SELECT id, full_name, role, status FROM dbo.og_users WHERE id IN ('.dmi_marks($ids).') ORDER BY full_name', $ids) : [];
    return ['default'=>$raw === null || trim($raw) === '', 'management'=>array_map(fn($r) => ['id'=>(int)$r['id'], 'name'=>(string)$r['full_name'], 'role'=>(string)$r['role'], 'active'=>$r['status'] === 'active'], $people),
        'digestOffices'=>dmi_digest_offices(), 'defaultDigestOffices'=>DMI_DEFAULT_DIGEST_OFFICES];
}
function today_settings_save(array $user, array $d): array {
    og_admin($user, 'settings');
    $before = today_settings();
    $ids = array_values(array_unique(array_filter(array_map('intval', (array)($d['management'] ?? [])), fn($i) => $i > 0)));
    if (count($ids) > 50) og_fail('Up to 50 people on the management list.', 422);
    if ($ids) $ids = array_map('intval', array_column(og_all('SELECT id FROM dbo.og_users WHERE id IN ('.dmi_marks($ids).')', $ids), 'id'));
    $offices = [];
    foreach ((array)($d['digestOffices'] ?? []) as $o) {
        $o = strtoupper(trim((string)$o));
        if ($o === '') continue;
        if (!preg_match('/^[A-Z0-9 _&().\-]{1,60}$/', $o)) og_fail('"'.mb_substr($o, 0, 40).'" is not a DMTS office abbreviation.', 422);
        $offices[$o] = true;
    }
    if (count($offices) > 10) og_fail('Up to 10 digest offices.', 422);
    $reset = !empty($d['useDefault']);
    dmi_setting_save('management', $reset ? '' : json_encode($ids), (int)$user['id']);
    dmi_setting_save('digest_offices', implode(',', array_keys($offices)), (int)$user['id']);
    try { og_exec("DELETE FROM dbo.OGI_Cache WHERE CacheKey LIKE N'today|%' OR CacheKey LIKE N'digest|%'"); } catch (Throwable) {}
    $after = today_settings();
    og_audit((int)$user['id'], null, 'today_settings', ['management'=>array_column($before['management'], 'id'), 'digest'=>$before['digestOffices']],
        ['management'=>array_column($after['management'], 'id'), 'digest'=>$after['digestOffices'], 'default'=>$after['default']]);
    return $after;
}
function today_people(string $q): array {
    $q = mb_substr(trim($q), 0, 60);
    if (mb_strlen($q) < 2) return [];
    return array_map(fn($r) => ['id'=>(int)$r['id'], 'name'=>(string)$r['full_name'], 'role'=>(string)$r['role']],
        og_all("SELECT TOP (20) id, full_name, role FROM dbo.og_users WHERE status=N'active' AND (full_name LIKE ? OR username LIKE ?) ORDER BY full_name", [og_like($q), og_like($q)]));
}
