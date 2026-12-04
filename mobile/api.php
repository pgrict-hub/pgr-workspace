<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — phone app lists (read-only). Signed-in users only; every list goes through the module's own role check.
 *   GET me                     who is signed in, which modules they have, unread alerts
 *   GET work                   "My work": what needs this person now, per module and role
 *   GET list&module=…&tab=…    one module list (Donations status / Facilities tab / Job Orders tab), paged
 *   GET search&q=…             reference numbers, names, events across the modules the person has
 * Records, actions and documents use each module's own API (assistance/, facilities/, joborders/), unchanged.
 * Document tracking (DMTS) has its own endpoint: mobile/dmts.php.
 * Nothing here is cached: og_headers() sends no-store.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/facilities.php';
require_once dirname(__DIR__).'/app/joborders.php';
require_once dirname(__DIR__).'/app/notify.php';   // v4.4.0: notify_shown_sql() for the unread count
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

/** Module roles, or null when the person has no access (or the module is not installed). */
function m_roles(string $module, array $user): ?array {
    if (pgr_og_only(['ar'=>'donations', 'fb'=>'facilities', 'jo'=>'joborders'][$module] ?? '')) return null;   // v4.4.0: in the older OG Workspace (no table checks here)
    try {
        return match ($module) {
            'ar' => (function () use ($user) { ar_installed(); return ar_roles($user); })(),
            'fb' => (function () use ($user) { fb_installed(); return fb_roles($user); })(),
            'jo' => (function () use ($user) { jo_install(); return jo_roles($user); })(),
        };
    } catch (Throwable $e) {
        if (!$e instanceof OgError) error_log('OG mobile '.$module.': '.$e->getMessage());
        return null;
    }
}
function m_peso($cents): string { return $cents === null || $cents === '' ? '' : '₱'.number_format(((int)$cents) / 100, 2); }
/** Progress for the list cards: finished steps, the step waiting now, steps after it. */
function m_steps(array $labels, ?int $now): array {
    if ($now === null) return [];
    $out = [];
    foreach ($labels as $i => $l) $out[] = ['label'=>$l, 'state'=>$i < $now ? 'done' : ($i === $now ? 'next' : 'todo')];
    return $out;
}
function m_ar(array $r): array {
    $amt = in_array($r['Status'], ['approved', 'processing', 'completed'], true) && $r['ApprovedCents'] !== null ? $r['ApprovedCents'] : $r['RequestedCents'];
    return ['module'=>'ar', 'id'=>(int)$r['Id'], 'ref'=>(string)$r['ReferenceNo'], 'title'=>(string)$r['Applicant'],
        'sub'=>(string)$r['Municipality'], 'amt'=>m_peso($amt), 'status'=>(string)$r['Status'],
        'statusLabel'=>AR_STATUS_LABELS[$r['Status']] ?? (string)$r['Status'], 'at'=>(string)($r['StageAt'] ?? ''),
        'steps'=>m_steps([$r['Status'] === 'returned' ? 'Fix and resend' : 'Send for approval', 'Approval', 'Voucher', 'Release'],
            ['received'=>0, 'returned'=>0, 'for_approval'=>1, 'approved'=>2, 'processing'=>3, 'completed'=>4][$r['Status']] ?? null),
        'track'=>m_ar_track($r)];
}
/** Where the request's DV is in DMTS (last seen), as the Processing tab shows it: Created · In process (at office) · Cheque · Completed. */
function m_ar_track(array $r): ?array {
    $code = trim((string)($r['DmtsCodes'] ?? ''));
    if ($code === '' || !in_array($r['Status'], ['approved', 'processing', 'completed'], true)) return null;
    $status = strtoupper((string)($r['DmtsStatus'] ?? '')); $cheque = (string)($r['DmtsCheque'] ?? '');
    $stage = ($status === 'COMPLETED' || stripos($cheque, 'released') !== false || ((int)($r['VoucherCount'] ?? 0) > 0 && (int)($r['UnreleasedCount'] ?? 0) === 0)) ? 3 : ($cheque !== '' ? 2 : 1);
    return ['code'=>$code, 'stage'=>$stage, 'label'=>['Created', 'In process', 'Cheque', 'Completed'][$stage], 'office'=>$stage < 3 ? (string)($r['DmtsOffice'] ?? '') : '', 'cheque'=>$cheque];
}
function m_fb(array $r): array {
    return ['module'=>'fb', 'id'=>(int)$r['Id'], 'ref'=>(string)($r['TrackingNo'] ?? ''), 'title'=>(string)$r['EventName'],
        'sub'=>(string)$r['FacilityName'].' · '.(string)$r['When'], 'amt'=>isset($r['AmountCents']) && $r['AmountCents'] !== null ? m_peso($r['AmountCents']) : '', 'status'=>(string)$r['Status'], 'statusLabel'=>(string)$r['StatusLabel'],
        'gov'=>(int)($r['IsGovernment'] ?? 0) === 1,
        'flag'=>!empty($r['Clashes']) ? 'Schedule clash' : '', 'at'=>(string)$r['StartAt'],
        'steps'=>(int)($r['IsGovernment'] ?? 0) === 1 ? m_steps(['Received', 'Approval'], ['new'=>1, 'confirmed'=>2][$r['Status']] ?? null)
            : m_steps(['Received', 'Endorse', 'Payment', 'Approval'], ['new'=>1, 'awaiting_payment'=>2, 'paid'=>3, 'confirmed'=>4][$r['Status']] ?? null)];
}
function m_jo(array $r): array {
    return ['module'=>'jo', 'id'=>(int)$r['Id'], 'ref'=>(string)$r['Number'], 'title'=>(string)$r['FullName'],
        'sub'=>trim((string)$r['Position'].' · '.(string)$r['OfficeCode'], ' ·'), 'status'=>(string)$r['Status'], 'statusLabel'=>(string)$r['StatusLabel'],
        'at'=>(string)$r['EffectiveFrom'],
        'steps'=>m_steps(['Draft', 'Approval', 'Signed'], ['draft'=>0, 'for_approval'=>1, 'signed'=>3, 'ended'=>3][$r['Status']] ?? null)];
}
/** The lists the phone offers, by module → key → [label, who may see it, query]. */
function m_lists(array $mods): array {
    $out = [];
    if ($ar = $mods['ar']) {
        $staff = ar_can($ar, 'staff', 'admin'); $appr = ar_can($ar, 'approver');
        $out['ar'] = array_filter([
            'for_approval'=>$appr || $staff ? ['For approval', ['status'=>'for_approval', 'sort'=>'oldest']] : null,
            'received'=>$staff ? ['To send for approval', ['status'=>'received', 'sort'=>'oldest']] : null,
            'returned'=>$staff ? ['Returned for correction', ['status'=>'returned', 'sort'=>'oldest']] : null,
            'approved'=>['Approved', ['status'=>'approved', 'sort'=>'oldest']],
            'processing'=>['Processing', ['status'=>'processing']],
            'completed'=>['Completed', ['status'=>'completed']],
            'all'=>['All requests', []],
        ]);
    }
    if ($fb = $mods['fb']) {
        $appr = fb_can($fb, 'approver'); $staff = fb_can($fb, 'staff', 'suboffice', 'admin');
        $out['fb'] = array_filter([
            'approval'=>$appr || $staff ? ['For approval', ['tab'=>'approval']] : null,
            'new'=>['New requests', ['tab'=>'new']],
            'payment'=>['Awaiting payment', ['tab'=>'payment', 'sort'=>'due']],
            'changes'=>['Cancel / reschedule asks', ['tab'=>'changes']],
            'confirmed'=>['Upcoming (confirmed)', ['tab'=>'confirmed']],
            'past'=>['Past', ['tab'=>'past']],
        ]);
    }
    if ($jo = $mods['jo']) {
        $out['jo'] = [
            'approval'=>['For approval', ['tab'=>'approval', 'sort'=>'surname']],
            'drafts'=>['Drafts', ['tab'=>'drafts']],
            'approved'=>['Approved', ['tab'=>'approved']],
            'ending'=>['Ending in 30 days', ['tab'=>'ending']],
            'active'=>['Active', ['tab'=>'active', 'sort'=>'surname']],
        ];
    }
    return $out;
}
function m_fetch(string $module, array $roles, array $q, int $size, int $page = 1): array {
    $q += ['pageSize'=>$size, 'page'=>$page];
    return match ($module) {
        'ar' => (function () use ($q) { $d = ar_list($q); return ['rows'=>array_map('m_ar', $d['rows']), 'total'=>$d['total']]; })(),
        'fb' => (function () use ($roles, $q) { $d = fb_list($roles, $q); return ['rows'=>array_map('m_fb', $d['rows']), 'total'=>$d['total']]; })(),
        'jo' => (function () use ($q) { $d = jo_list([], $q); return ['rows'=>array_map('m_jo', $d['rows']), 'total'=>$d['total']]; })(),
    };
}

try {
    og_session_start();
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
    $user = og_user();
    og_release_session();
    $action = (string)($_GET['action'] ?? '');
    $mods = ['ar'=>m_roles('ar', $user), 'fb'=>m_roles('fb', $user), 'jo'=>m_roles('jo', $user)];

    if ($action === 'me') {
        $unread = 0;
        try { if (push_ready()) $unread = (int)(og_one('SELECT COUNT(*) AS n FROM dbo.OG_Notifications WHERE UserId=? AND ReadAt IS NULL'.notify_shown_sql(), [(int)$user['id']])['n'] ?? 0); } catch (Throwable $e) {}
        $lists = [];
        foreach (m_lists($mods) as $m => $ls) foreach ($ls as $k => [$label]) $lists[$m][] = ['key'=>$k, 'label'=>$label];
        og_reply(['user'=>['id'=>(int)$user['id'], 'name'=>(string)$user['full_name'], 'position'=>(string)($user['position'] ?? ''),
            'department'=>(string)($user['department'] ?? ''), 'role'=>(string)$user['role']],
            'modules'=>array_map(fn($r) => $r === null ? null : ['roles'=>array_values(array_diff($r, ['admin'])), 'admin'=>in_array('admin', $r, true)], $mods),
            'lists'=>$lists, 'unread'=>$unread, 'dmts'=>dmts_enabled() && pgr_module_allowed($user, 'tracking'), 'rights'=>pgr_rights_public($user)]);
    }

    if ($action === 'work') {
        $sections = [];
        $add = function (string $module, string $key, string $title, array $q, int $size = 8) use (&$sections, $mods) {
            try { $d = m_fetch($module, $mods[$module], $q, $size); }
            catch (Throwable $e) { if (!$e instanceof OgError) error_log('OG mobile work: '.$e->getMessage()); return; }
            if ($d['total'] > 0) $sections[] = ['module'=>$module, 'key'=>$key, 'title'=>$title, 'total'=>$d['total'], 'rows'=>$d['rows']];
        };
        if ($ar = $mods['ar']) {
            if (ar_can($ar, 'approver')) $add('ar', 'for_approval', 'Donations waiting for your approval', ['status'=>'for_approval', 'sort'=>'oldest']);
            if (ar_can($ar, 'staff')) {
                $add('ar', 'returned', 'Donations returned for correction', ['status'=>'returned', 'sort'=>'oldest']);
                $add('ar', 'received', 'Donations to send for approval', ['status'=>'received', 'sort'=>'oldest']);
                $add('ar', 'approved', 'Approved donations needing a voucher', ['status'=>'approved', 'sort'=>'oldest']);
            }
        }
        if ($fb = $mods['fb']) {
            if (fb_can($fb, 'approver')) { $add('fb', 'approval', 'Bookings waiting for your approval', ['tab'=>'approval']); $add('fb', 'changes', 'Cancel / reschedule asks', ['tab'=>'changes']); }
            if (fb_can($fb, 'staff', 'suboffice', 'admin')) { $add('fb', 'new', 'New booking requests', ['tab'=>'new']); $add('fb', 'payment', 'Bookings awaiting payment', ['tab'=>'payment', 'sort'=>'due']); }
        }
        if ($jo = $mods['jo']) {
            if (jo_can($jo, 'approver')) $add('jo', 'approval', 'Job orders waiting for approval', ['tab'=>'approval', 'sort'=>'surname'], 10);
            if (jo_can($jo, 'staff')) $add('jo', 'drafts', 'Job order drafts', ['tab'=>'drafts'], 6);
            if (jo_can($jo, 'staff')) {
                try { $c = jo_counts($jo); if (($c['dtr_missing'] ?? 0) > 0) $sections[] = ['module'=>'jo', 'key'=>'dtr', 'title'=>'DTR & accomplishment reports this month', 'total'=>(int)$c['dtr_missing'], 'rows'=>[], 'note'=>$c['dtr_missing'].' without DTR · '.($c['ar_missing'] ?? 0).' without AR'];
                } catch (Throwable $e) {}
            }
        }
        // Home screen extras: badge counts on the service icons, and recent items for the "Everything" feed.
        $counts = []; $recent = [];
        $count = function (string $module, string $key, array $q) use (&$counts, $mods) {
            try { $counts[$module.'.'.$key] = m_fetch($module, $mods[$module], $q, 1)['total']; } catch (Throwable $e) {}
        };
        $lists = m_lists($mods);
        foreach (['ar'=>['for_approval', 'received', 'returned', 'approved', 'processing'], 'fb'=>['approval', 'new', 'payment', 'changes'], 'jo'=>['approval', 'drafts', 'ending']] as $m => $keys)
            foreach ($keys as $k) if (isset($lists[$m][$k])) $count($m, $k, $lists[$m][$k][1]);
        if ($mods['jo'] && jo_can($mods['jo'], 'staff', 'admin')) { try { $c = jo_counts($mods['jo']); $counts['jo.dtr'] = (int)($c['dtr_missing'] ?? 0); } catch (Throwable $e) {} }
        $take = function (string $module, array $q, int $n) use (&$recent, $mods) {
            try { foreach (m_fetch($module, $mods[$module], $q, 10)['rows'] as $i => $r) if ($i < $n) $recent[] = $r; } catch (Throwable $e) {}
        };
        if ($mods['ar']) $take('ar', ['sort'=>'recent'], 6);
        if ($mods['fb']) { $take('fb', ['tab'=>'confirmed'], 4); $take('fb', ['tab'=>'new', 'sort'=>'received', 'dir'=>'desc'], 3); }
        if ($mods['jo']) $take('jo', ['tab'=>'approved'], 4);
        usort($recent, fn($a, $b) => strcmp((string)$b['at'], (string)$a['at']));
        og_reply(['sections'=>$sections, 'none'=>!array_filter($mods), 'counts'=>$counts, 'recent'=>array_slice($recent, 0, 14)]);
    }

    if ($action === 'list') {
        $module = (string)($_GET['module'] ?? ''); $key = (string)($_GET['tab'] ?? '');
        $lists = m_lists($mods);
        if (!isset($lists[$module][$key])) og_fail('This list is not available for your account.', 403);
        [$label, $q] = $lists[$module][$key];
        $text = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
        if ($text !== '') $q['q'] = $text;
        $page = max(1, (int)($_GET['page'] ?? 1));
        $d = m_fetch($module, $mods[$module], $q, 25, $page);
        og_reply(['label'=>$label, 'rows'=>$d['rows'], 'total'=>$d['total'], 'page'=>$page, 'more'=>$page * 25 < $d['total']]);
    }

    if ($action === 'search') {
        $text = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
        if (mb_strlen($text) < 2) og_reply(['groups'=>[]]);
        $groups = [];
        if ($mods['ar']) { $rows = ar_search($text); if ($rows) $groups[] = ['module'=>'ar', 'title'=>'Donations', 'rows'=>array_map(fn($r) => ['module'=>'ar', 'id'=>(int)$r['Id'], 'ref'=>(string)$r['ReferenceNo'], 'title'=>(string)$r['Applicant'], 'sub'=>(string)$r['Municipality'], 'status'=>(string)$r['Status'], 'statusLabel'=>AR_STATUS_LABELS[$r['Status']] ?? (string)$r['Status']], $rows)]; }
        if ($mods['fb']) {
            $rows = [];
            foreach (['new', 'payment', 'paid', 'confirmed', 'past'] as $tab) { try { $rows = array_merge($rows, fb_list($mods['fb'], ['tab'=>$tab, 'q'=>$text, 'pageSize'=>10])['rows']); } catch (OgError $e) {} if (count($rows) >= 10) break; }
            if ($rows) $groups[] = ['module'=>'fb', 'title'=>'Facility bookings', 'rows'=>array_map('m_fb', array_slice($rows, 0, 10))];
        }
        if ($mods['jo']) { $d = jo_list([], ['tab'=>'all', 'q'=>$text, 'pageSize'=>10, 'sort'=>'surname']); if ($d['rows']) $groups[] = ['module'=>'jo', 'title'=>'Job orders', 'rows'=>array_map('m_jo', $d['rows'])]; }
        og_reply(['groups'=>$groups]);
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
