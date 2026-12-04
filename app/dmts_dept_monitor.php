<?php
declare(strict_types=1);
/*
 * v3.48: Monitoring > Department Performance. Super Admin of the Office of the Governor only, read-only.
 * Every department (DMTS users.office_ab) is checked from DMTS: each active DMTS user's own My Actions lists
 * are run with that user's DMTS context, so the numbers match what the staff member sees.
 * Sub-office staff count under their main department (users.office_ab).
 * One department is computed at a time and kept for 10 minutes (dbo.OGI_Cache).
 */
require_once __DIR__.'/dmts_monitor.php';
require_once __DIR__.'/dmts_insights.php';

const DMM_DEPT_TTL = 600;   // seconds a department's numbers are kept
const DMM_TOP = 10;

/** Super Admin whose OG department is the Office of the Governor. */
function dmm_is_og(array $user): bool {
    return pgr_admin_can($user, 'monitoring')   // v4.0: Administration + Monitoring and insights right
        && preg_match('/GOVERNOR/i', (string)($user['department'] ?? '')) === 1;
}
function dmm_require_og(array $user): void {
    if (!dmm_is_og($user)) og_fail('Only a Super Admin of the Office of the Governor can open Department Performance.', 403);
}

function dmm_dept_key(string $ab): string { return 'dmm_dept2|'.mb_strtoupper($ab).'|0'; }

/** A department's kept numbers, without computing them. */
function dmm_dept_peek(string $ab): ?array {
    try {
        $r = og_one('SELECT Payload FROM dbo.OGI_Cache WHERE CacheKey=? AND ExpiresAt>SYSUTCDATETIME()', [dmm_dept_key($ab)]);
        $c = $r ? json_decode((string)$r['Payload'], true) : null;
        return is_array($c) ? $c : null;
    } catch (Throwable) { return null; }
}

/** All departments that have active DMTS users, with their kept numbers when there are any. */
function dmm_departments(): array {
    $names = [];
    try { foreach (dmts_all('SELECT OfficeAb, OfficeName FROM offices') as $o) $names[strtoupper(trim((string)$o['OfficeAb']))] = trim((string)$o['OfficeName']); }
    catch (Throwable) { $names = []; }
    $out = [];
    foreach (dmts_all("SELECT UPPER(LTRIM(RTRIM(office_ab))) AS ab, COUNT(*) AS n FROM users
            WHERE is_active=1 AND office_ab IS NOT NULL AND LTRIM(RTRIM(office_ab))<>'' GROUP BY UPPER(LTRIM(RTRIM(office_ab)))") as $r) {
        $ab = (string)$r['ab'];
        if ($ab === 'DEFAULT') continue;
        $name = $names[$ab] ?? '';
        if ($name === '') { try { $name = (string)(dmr_main_office_name($ab) ?? ''); } catch (Throwable) { $name = ''; } }
        $c = dmm_dept_peek($ab);
        $out[] = ['ab'=>$ab, 'name'=>$name !== '' ? $name : $ab, 'users'=>(int)$r['n'], 'stats'=>$c ? $c['totals'] : null, 'computedAt'=>$c['computedAt'] ?? null];
    }
    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']));
    return ['departments'=>$out, 'lowSample'=>DMM_LOW_SAMPLE, 'top'=>DMM_TOP, 'ttlMinutes'=>intdiv(DMM_DEPT_TTL, 60)];
}

/** Active DMTS users of one department. */
function dmm_dept_users(string $ab): array {
    return dmts_all("SELECT CAST(id AS nvarchar(100)) AS id, username, full_name, position FROM users
        WHERE is_active=1 AND UPPER(LTRIM(RTRIM(office_ab)))=? ORDER BY full_name", [strtoupper(trim($ab))]);
}

/** The DMTS context of a DMTS user (the same one they would get in OG). */
function dmm_dept_ctx(array $u): array {
    // v4.0: built from this DMTS account itself (by id), not by username — a username can be shared or linked to another person
    $row = dmts_one('SELECT id, username, full_name, office_ab, is_active FROM users WHERE id=?', [(int)$u['id']]);
    if (!$row) throw new DmtsError('No such DMTS account.');
    return dmr_context(['id'=>0, 'username'=>(string)$u['username'], 'full_name'=>(string)$u['full_name']], $row);
}

/** Compute one department: every staff member's held documents and releases. */
function dmm_dept_compute(string $ab): array {
    @set_time_limit(300);
    $staff = []; $skipped = 0;
    $T = ['held'=>0, 'overdue'=>0, 'red'=>0, 'heldMin'=>0.0, 'waiting'=>0, 'waitMin'=>0.0];
    // v3.51: which DMTS accounts belong to an active OG user (same username match as dmts_account), to spot second accounts
    $og = [];
    try { foreach (og_all("SELECT username FROM dbo.og_users WHERE status=N'active'") as $r) $og[mb_strtolower(trim((string)$r['username']))] = true; }
    catch (Throwable) { $og = []; }
    foreach (dmm_dept_users($ab) as $u) {
        try { $ctx = dmm_dept_ctx($u); }
        catch (Throwable) { $skipped++; continue; }
        try {
            $pending = dmm_collect($ctx, 'act', 'pending', '');
            $released = dmm_collect($ctx, 'act', 'released', 'pending');
        } catch (Throwable $e) { error_log('OG dept monitor '.$ab.' '.$u['username'].': '.$e->getMessage()); $skipped++; continue; }
        $held = array_values(array_filter(array_map(fn($r) => isset($r['heldMinutes']) ? (float)$r['heldMinutes'] : null, $pending), fn($m) => $m !== null));
        $wait = array_values(array_filter(array_map(fn($r) => dmm_minutes_since($r['at'] ?? null), $released), fn($m) => $m !== null));
        $n = count($held);
        $od = count(array_filter($held, fn($m) => $m >= DMD_AGING_MINUTES));
        $rd = count(array_filter($held, fn($m) => $m >= DMD_RED_MINUTES));
        $staff[] = ['id'=>(string)$u['id'], 'name'=>(string)$u['full_name'], 'position'=>(string)($u['position'] ?? ''), 'username'=>(string)$u['username'],
            'ogLinked'=>isset($og[mb_strtolower(trim((string)$u['username']))]),
            'held'=>$n, 'overdue'=>$od, 'red'=>$rd, 'overdueRate'=>$n ? round($od * 100 / $n, 1) : null, 'redRate'=>$n ? round($rd * 100 / $n, 1) : null,
            'avgDaysHeld'=>$n ? round(array_sum($held) / $n / 1440, 1) : null, 'waiting'=>count($wait),
            'avgDaysWaiting'=>$wait ? round(array_sum($wait) / count($wait) / 1440, 1) : null, 'lowSample'=>$n < DMM_LOW_SAMPLE];
        $T['held'] += $n; $T['overdue'] += $od; $T['red'] += $rd; $T['heldMin'] += array_sum($held);
        $T['waiting'] += count($wait); $T['waitMin'] += array_sum($wait);
    }
    $ranked = array_values(array_filter($staff, fn($s) => !$s['lowSample']));
    usort($ranked, fn($a, $b) => ($b['overdueRate'] <=> $a['overdueRate']) ?: ($b['overdue'] <=> $a['overdue']) ?: strcasecmp($a['name'], $b['name']));
    $totals = ['staff'=>count($staff), 'skipped'=>$skipped, 'ranked'=>count($ranked), 'held'=>$T['held'], 'overdue'=>$T['overdue'], 'red'=>$T['red'],
        'overdueRate'=>$T['held'] ? round($T['overdue'] * 100 / $T['held'], 1) : null, 'redRate'=>$T['held'] ? round($T['red'] * 100 / $T['held'], 1) : null,
        'avgDaysHeld'=>$T['held'] ? round($T['heldMin'] / $T['held'] / 1440, 1) : null,
        'waiting'=>$T['waiting'], 'avgDaysWaiting'=>$T['waiting'] ? round($T['waitMin'] / $T['waiting'] / 1440, 1) : null];
    return ['ab'=>strtoupper($ab), 'totals'=>$totals, 'top'=>array_slice($ranked, 0, DMM_TOP)];
}

/** One department (kept for 10 minutes; refresh=1 computes it again). */
function dmm_dept(array $me, string $ab, bool $refresh): array {
    $ab = strtoupper(trim($ab));
    if ($ab === '' || !dmts_one('SELECT TOP (1) 1 AS ok FROM users WHERE is_active=1 AND UPPER(LTRIM(RTRIM(office_ab)))=?', [$ab])) og_fail('Unknown department.', 404);
    if ($refresh) { try { og_exec('DELETE FROM dbo.OGI_Cache WHERE CacheKey=?', [dmm_dept_key($ab)]); } catch (Throwable) {} }
    $r = dmi_cached('dmm_dept2', $ab, 0, fn() => dmm_dept_compute($ab), DMM_DEPT_TTL);
    og_audit((int)$me['id'], null, 'monitor_dept_view', null, ['office'=>$ab]);
    return $r;
}

/** One list of one staff member of a department (read-only), paged. */
function dmm_dept_list(array $me, string $ab, string $staffId, string $bucket, int $page, int $size): array {
    $b = dmm_buckets();
    if (!isset($b[$bucket])) og_fail('Unknown list.', 400);
    $u = dmts_one("SELECT CAST(id AS nvarchar(100)) AS id, username, full_name, position FROM users
        WHERE CAST(id AS nvarchar(100))=? AND is_active=1 AND UPPER(LTRIM(RTRIM(office_ab)))=?", [$staffId, strtoupper(trim($ab))]);
    if (!$u) og_fail('That staff member is not in this department.', 404);
    try { $ctx = dmm_dept_ctx($u); }
    catch (Throwable) { og_fail('That staff member has no usable DMTS account.', 404); }
    $r = dmm_page($ctx, $bucket, $page, $size);
    og_audit((int)$me['id'], null, 'monitor_dept_list', null, ['office'=>strtoupper($ab), 'staff'=>$staffId, 'bucket'=>$bucket]);
    return $r + ['staff'=>['id'=>(string)$u['id'], 'name'=>(string)$u['full_name']], 'bucket'=>$bucket, 'label'=>$b[$bucket]['label']];
}
