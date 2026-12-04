<?php
declare(strict_types=1);
/*
 * v3.42: Monitoring > Staff Performance. Super Admin only, read-only.
 * "Under" a Super Admin = active OG users in the same department (og_users.department).
 * Each staff member's own DMTS lists are reused by running them with that person's DMTS context.
 * Rates are per document the staff member holds, and every rate shows its sample size.
 */
require_once __DIR__.'/dmts_docs.php';
require_once __DIR__.'/dmts_transfer.php';

const DMM_LOW_SAMPLE = 5;      // fewer documents than this: the rate is shown but flagged
const DMM_PERIOD_DAYS = 90;    // transfer history window
const DMM_MAX_PAGES = 20;      // read at most 2,000 rows per list per staff member (safety cap)

/** Which lists the Monitoring page shows for each staff member. Same areas, tabs and filters as the staff member's own screens. */
function dmm_buckets(): array {
    return [
        'processing'           => ['label'=>'My Documents · Processing',                     'area'=>'my',  'tab'=>'processing', 'filter'=>''],
        'created_released'     => ['label'=>'My Documents · Created · Released · Pending Receipt', 'area'=>'my', 'tab'=>'created', 'filter'=>'released-pending'],
        'incoming'             => ['label'=>'My Actions · Incoming',                         'area'=>'act', 'tab'=>'incoming',    'filter'=>''],
        'pending'              => ['label'=>'My Actions · Pending',                          'area'=>'act', 'tab'=>'pending',     'filter'=>''],
        'released_pending'     => ['label'=>'My Actions · Released · Pending Receipt',       'area'=>'act', 'tab'=>'released',    'filter'=>'pending'],
        'transferred'          => ['label'=>'My Actions · Transferred (pending acceptance)', 'area'=>'act', 'tab'=>'transferred', 'filter'=>'pending'],
    ];
}

function dmm_require_super(array $user): void {
    if (!pgr_admin_can($user, 'monitoring')) og_fail('Staff Performance needs Administration with the Monitoring and insights right.', 403);
}

/** Active OG users in the Super Admin's department, excluding the Super Admin. */
function dmm_staff(array $me): array {
    $dept = trim((string)($me['department'] ?? ''));
    if ($dept === '') return [];
    return og_all("SELECT id, username, full_name, department, position FROM dbo.og_users
        WHERE department=? AND status=N'active' AND login_allowed=1 AND id<>? ORDER BY full_name", [$dept, (int)$me['id']]);
}

/** One staff member, but only if they are in the same department and active. */
function dmm_member(array $me, int $staffId): array {
    $dept = trim((string)($me['department'] ?? ''));
    $row = $dept === '' ? null : og_one("SELECT id, username, full_name, department, position FROM dbo.og_users
        WHERE id=? AND department=? AND status=N'active' AND login_allowed=1 AND id<>?", [$staffId, $dept, (int)$me['id']]);
    if (!$row) og_fail('That staff member is not under your department.', 404);
    return $row;
}

/** Every row of one list for one staff member (paged, capped). */
function dmm_collect(array $ctx, string $area, string $tab, string $filter): array {
    $rows = []; $page = 1;
    do {
        $r = dmd_list($ctx, $area, $tab, $filter, '', $page, 100);
        foreach ($r['rows'] as $x) $rows[] = $x;
        $more = !empty($r['more']);
        $page++;
    } while ($more && $page <= DMM_MAX_PAGES);
    return $rows;
}

/** Minutes between a timestamp and now, or null. */
function dmm_minutes_since(?string $at): ?float {
    if (!$at) return null;
    $t = strtotime($at);
    return $t === false ? null : max(0.0, (time() - $t) / 60);
}

function dmm_one(array $s): array {
    $out = ['id'=>(int)$s['id'], 'name'=>(string)$s['full_name'], 'username'=>(string)$s['username'], 'position'=>(string)($s['position'] ?? ''),
        'linked'=>false, 'note'=>'', 'counts'=>new stdClass(), 'measures'=>null];
    try { $ctx = dmr_context($s); }
    catch (Throwable $e) { $out['note'] = 'No DMTS account yet, so there is nothing to monitor.'; return $out; }
    $out['linked'] = true;
    $out['dmtsUser'] = (string)$ctx['username']; $out['dmtsId'] = (string)$ctx['id'];   // v3.51: which DMTS account is counted

    $rows = [];
    $counts = [];
    foreach (dmm_buckets() as $k => $b) {
        $rows[$k] = dmm_collect($ctx, $b['area'], $b['tab'], $b['filter']);
        $counts[$k] = count($rows[$k]);
    }
    $out['counts'] = $counts;

    // Held documents: how long they have been in our office (overdue = 3 days, red = 15 days).
    $held = array_values(array_filter(array_map(fn($r) => isset($r['heldMinutes']) ? (float)$r['heldMinutes'] : null, $rows['pending']), fn($m) => $m !== null));
    $n = count($held);
    $overdue = count(array_filter($held, fn($m) => $m >= DMD_AGING_MINUTES));
    $red = count(array_filter($held, fn($m) => $m >= DMD_RED_MINUTES));
    // Released, waiting for the next office: how long since the release.
    $waiting = array_values(array_filter(array_map(fn($r) => dmm_minutes_since($r['at'] ?? null), $rows['released_pending']), fn($m) => $m !== null));

    // Transfers the staff member sent in the last 90 days (OG database).
    $tr = ['sent'=>0, 'accepted'=>0, 'cancelled'=>0, 'avgMinutes'=>null];
    try {
        dmt_ensure();
        $t = og_one("SELECT COUNT(*) AS sent, SUM(CASE WHEN Status='ACCEPTED' THEN 1 ELSE 0 END) AS accepted,
                SUM(CASE WHEN Status='CANCELLED' THEN 1 ELSE 0 END) AS cancelled,
                AVG(CASE WHEN Status='ACCEPTED' THEN CAST(DATEDIFF(minute, CreatedAt, DecidedAt) AS float) END) AS avg_min
            FROM dbo.OGD_Transfers WHERE FromId=? AND CreatedAt>=DATEADD(day, -".DMM_PERIOD_DAYS.", SYSDATETIME())", [(string)$ctx['id']]) ?: [];
        $tr['sent'] = (int)($t['sent'] ?? 0); $tr['accepted'] = (int)($t['accepted'] ?? 0); $tr['cancelled'] = (int)($t['cancelled'] ?? 0);
        $tr['avgMinutes'] = isset($t['avg_min']) && $t['avg_min'] !== null ? (float)$t['avg_min'] : null;
    } catch (Throwable $e) { error_log('OG monitor transfers: '.$e->getMessage()); }

    $pct = static fn(int $part, int $whole): ?float => $whole > 0 ? round($part * 100 / $whole, 1) : null;
    $out['measures'] = [
        'heldDocs'        => $n,
        'avgDaysHeld'     => $n ? round(array_sum($held) / $n / 1440, 1) : null,
        'overdueCount'    => $overdue,
        'overdueRate'     => $pct($overdue, $n),
        'redCount'        => $red,
        'redRate'         => $pct($red, $n),
        'waitingDocs'     => count($waiting),
        'avgDaysWaiting'  => $waiting ? round(array_sum($waiting) / count($waiting) / 1440, 1) : null,
        'transfersSent'   => $tr['sent'],
        'transfersAccepted' => $tr['accepted'],
        'transfersCancelled' => $tr['cancelled'],
        'acceptRate'      => $pct($tr['accepted'], $tr['sent']),
        'avgHoursToAccept'=> $tr['avgMinutes'] !== null ? round($tr['avgMinutes'] / 60, 1) : null,
        'lowSample'       => $n < DMM_LOW_SAMPLE,
    ];
    return $out;
}

/** Monitoring summary: one row per staff member under the Super Admin's department. */
function dmm_summary(array $me): array {
    $staff = [];
    foreach (dmm_staff($me) as $s) $staff[] = dmm_one($s);
    return ['department'=>(string)($me['department'] ?? ''), 'periodDays'=>DMM_PERIOD_DAYS, 'lowSample'=>DMM_LOW_SAMPLE,
        'buckets'=>array_map(fn($b) => $b['label'], dmm_buckets()), 'staff'=>$staff];
}

/** One list for one staff member (read-only), paged. */
function dmm_detail(array $me, int $staffId, string $bucket, int $page, int $size): array {
    $b = dmm_buckets();
    if (!isset($b[$bucket])) og_fail('Unknown list.', 400);
    $s = dmm_member($me, $staffId);
    try { $ctx = dmr_context($s); }
    catch (Throwable $e) { og_fail('That staff member has no DMTS account yet.', 404); }
    $def = $b[$bucket];
    $r = dmm_page($ctx, $bucket, $page, $size);
    og_audit((int)$me['id'], (int)$s['id'], 'monitor_view', null, ['bucket'=>$bucket]);
    return $r + ['staff'=>['id'=>(int)$s['id'], 'name'=>(string)$s['full_name']], 'bucket'=>$bucket, 'label'=>$def['label']];
}

/** One page of one list; My Actions · Pending is oldest first (longest held at the top). v3.46/v3.48 */
function dmm_page(array $ctx, string $bucket, int $page, int $size): array {
    $def = dmm_buckets()[$bucket];
    $size = max(10, min(100, $size)); $page = max(1, $page);
    if ($bucket === 'pending') {
        $all = dmm_collect($ctx, $def['area'], $def['tab'], $def['filter']);
        usort($all, fn($a, $b) => ((float)($b['heldMinutes'] ?? -1)) <=> ((float)($a['heldMinutes'] ?? -1)) ?: strcmp((string)($a['at'] ?? ''), (string)($b['at'] ?? '')));
        return ['rows'=>array_slice($all, ($page - 1) * $size, $size), 'page'=>$page, 'pageSize'=>$size, 'total'=>count($all), 'more'=>count($all) > $page * $size];
    }
    return dmd_list($ctx, $def['area'], $def['tab'], $def['filter'], '', $page, $size);
}
