<?php
declare(strict_types=1);
/*
 * MY DTR (v4.7.3) - the functions behind dtr/api.php: the signed-in employee's OWN daily time record for one month. Read only.
 *   - who: the session (og_user) alone; nothing the page sends can choose another person;
 *   - the employee's PersonalInfoId: HRMIS dbo.PDS_PersonalInfo.UseUsersProfileID = the person's UsersProfileId (exactly one row,
 *     otherwise nothing is shown and HR is asked to link the record);
 *   - the punches: [OPAD-DTR] AmIN/AmOUT/PmIN/PmOUT/NightIN/NightOUT/OvertimeIN/OvertimeOUT (TimeTouch, local Manila time;
 *     TimeTouchOverride when HR corrected it), read through the Workspace's HRMIS connection;
 *   - days away: the person's APPROVED Leave requests and the APPROVED Travel requests they travel on (this Workspace's records).
 * Late / undertime are not computed: the office hours and grace rules are not recorded anywhere this page can read yet.
 */
require_once __DIR__.'/auth.php';
require_once __DIR__.'/wf_core.php';
require_once __DIR__.'/ph_holidays.php';   // v4.7.4: national holidays shown on the DTR

const DTR_SLOTS = ['am_in'=>'AmIN', 'am_out'=>'AmOUT', 'pm_in'=>'PmIN', 'pm_out'=>'PmOUT', 'ot_in'=>'OvertimeIN', 'ot_out'=>'OvertimeOUT', 'night_in'=>'NightIN', 'night_out'=>'NightOUT'];
const DTR_FIRST_YEAR = 2021;   // the earliest punches in OPAD-DTR (April 2021)

/** The employee's PersonalInfoId, or null when HRMIS does not link exactly one personal record to this login. */
function dtr_person(string $hrmisId): ?string {
    if ($hrmisId === '') return null;
    $rows = og_all('SELECT TOP (2) PersonalInfoId FROM dbo.PDS_PersonalInfo WHERE UseUsersProfileID = ?', [$hrmisId], 'hrmis');
    if (count($rows) !== 1) return null;
    $id = trim((string)$rows[0]['PersonalInfoId']);
    return $id !== '' ? $id : null;
}

/**
 * v4.10.2: since 30 Nov 2026 the terminals save many punches with the 5th block of the PersonalInfoID replaced
 * (e.g. DC9D885C-E4EF-4902-8CF7-10740ED16684-2021-02-04 16:03:52.9500000 for ...-8CF7-48661DE04701-...), an ID nobody in HRMIS has.
 * Such a punch is still the person's when the intact parts (the first four GUID blocks + the creation timestamp) match exactly ONE
 * HRMIS record - this one - and the punch's ID belongs to no HRMIS record. Returns the LIKE pattern, or null (exact ID only).
 */
function dtr_damaged_pattern(string $pid): ?string {
    if (!preg_match('/^[0-9A-Fa-f]{8}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{4}-[0-9A-Fa-f]{12}-\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}\.\d{7}$/', $pid)) return null;
    $pattern = substr($pid, 0, 24).str_repeat('_', 12).substr($pid, 36);   // only hex, digits, '-', ' ', ':', '.' remain: no LIKE escapes needed
    $n = (int)(og_one('SELECT COUNT(*) n FROM dbo.PDS_PersonalInfo WHERE PersonalInfoId LIKE ?', [$pattern], 'hrmis')['n'] ?? 0);
    return $n === 1 ? $pattern : null;   // another person sharing the intact parts: never guess
}

/** Every punch of one person in [from, to): [date => [slot => ['H:i', ...]]], earliest first. */
function dtr_punches(string $pid, string $from, string $to): array {
    $parts = []; $params = [];
    $pattern = dtr_damaged_pattern($pid);
    $who = $pattern === null ? 'd.PersonalInfoID = ?'
        : '(d.PersonalInfoID = ? OR (d.PersonalInfoID LIKE ? AND NOT EXISTS (SELECT 1 FROM dbo.PDS_PersonalInfo x WHERE x.PersonalInfoId = d.PersonalInfoID)))';
    foreach (DTR_SLOTS as $slot => $table) {   // slot and table names are the constants above, never input
        $parts[] = "SELECT '$slot' AS slot, CONVERT(varchar(10), COALESCE(TimeTouchOverride, TimeTouch), 23) AS d, CONVERT(varchar(5), COALESCE(TimeTouchOverride, TimeTouch), 108) AS t, COALESCE(TimeTouchOverride, TimeTouch) AS at"
                 ." FROM [OPAD-DTR].dbo.[$table] d WHERE $who AND COALESCE(TimeTouchOverride, TimeTouch) >= ? AND COALESCE(TimeTouchOverride, TimeTouch) < ?";
        array_push($params, $pid);
        if ($pattern !== null) $params[] = $pattern;
        array_push($params, $from, $to);
    }
    $out = [];
    foreach (og_all(implode(' UNION ALL ', $parts).' ORDER BY at', $params, 'hrmis') as $r) $out[(string)$r['d']][(string)$r['slot']][] = (string)$r['t'];
    return $out;
}

/** Approved Leave of the person and approved Travel they are on, overlapping [from, to): [{kind, ref, label, from, to}]. */
function dtr_away(string $hrmisId, string $from, string $to): array {
    $emp = 'U:'.$hrmisId;
    $base = "SELECT r.id, r.kind, r.created_at, CONVERT(varchar(10), r.date_from, 23) AS df, CONVERT(varchar(10), r.date_to, 23) AS dt, r.payload FROM dbo.portal_requests r"
          ." WHERE r.status = 'approved' AND r.date_from < ? AND r.date_to >= ? AND ";
    try {
        // Travel: a traveller listed on the request; a request filed before travellers were listed (no rows at all) counts for its filer
        $rows = wf_all($base."((r.kind = 'leave' AND r.employee_id = ?) OR (r.kind = 'travel' AND (EXISTS (SELECT 1 FROM dbo.portal_request_travellers t WHERE t.request_id = r.id AND t.employee_id = ? AND t.removed_at IS NULL)"
            ." OR (r.employee_id = ? AND NOT EXISTS (SELECT 1 FROM dbo.portal_request_travellers t2 WHERE t2.request_id = r.id)))))", [$to, $from, $emp, $emp, $emp]);
    } catch (Throwable $e) {   // before database/055 (no travellers table): the person's own requests
        try { $rows = wf_all($base.'r.employee_id = ?', [$to, $from, $emp]); } catch (Throwable $e2) { return []; }
    }
    $out = [];
    foreach ($rows as $r) {
        $p = json_decode((string)$r['payload'], true) ?: [];
        if ($r['kind'] === 'leave') { $t = array_values(array_filter((array)($p['leave_types'] ?? []), 'is_string')); $label = $t ? implode(', ', $t) : 'Leave'; }
        else { $where = trim((string)($p['travel_to'] ?? '')); $label = 'Official travel'.($where !== '' ? ' - '.$where : ''); }
        $out[] = ['kind'=>(string)$r['kind'], 'ref'=>wf_ref($r), 'id'=>(int)$r['id'], 'label'=>mb_substr($label, 0, 160), 'from'=>(string)$r['df'], 'to'=>(string)$r['dt']];
    }
    return $out;
}

/** One month of the signed-in person's DTR. $user = og_user(). */
function dtr_month(array $user, int $y, int $m): array {
    $now = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    $maxY = (int)$now->format('Y');
    if ($y < DTR_FIRST_YEAR || $y > $maxY || $m < 1 || $m > 12 || ($y === $maxY && $m > (int)$now->format('n'))) og_fail('Choose a month from '.DTR_FIRST_YEAR.' up to this month.', 422);
    $from = sprintf('%04d-%02d-01', $y, $m);
    $to = (new DateTimeImmutable($from))->modify('+1 month')->format('Y-m-d');
    $hrmis = trim((string)($user['hrmis_id'] ?? ''));
    $pid = dtr_person($hrmis);
    $hol = ph_holidays($y);
    $base = ['year'=>$y, 'month'=>$m, 'today'=>$now->format('Y-m-d'), 'first_year'=>DTR_FIRST_YEAR,
             'holiday_basis'=>ph_holiday_basis($y), 'holiday_source'=>PH_HOLIDAYS_OFFICIAL[$y]['source'] ?? '',
             'person'=>['name'=>(string)($user['full_name'] ?? ''), 'office'=>(string)($user['department'] ?? ''), 'position'=>(string)($user['position'] ?? '')]];
    if ($pid === null) return $base + ['linked'=>false, 'days'=>[], 'away'=>[]];
    $punches = dtr_punches($pid, $from, $to);
    $away = dtr_away($hrmis, $from, $to);
    $days = [];
    for ($d = new DateTimeImmutable($from); $d->format('Y-m-d') < $to; $d = $d->modify('+1 day')) {
        $k = $d->format('Y-m-d'); $p = $punches[$k] ?? []; $row = ['date'=>$k, 'dow'=>(int)$d->format('N'), 'extra'=>[]];
        foreach (array_keys(DTR_SLOTS) as $slot) {
            $list = $p[$slot] ?? [];
            $at = $list ? (str_ends_with($slot, '_in') ? 0 : count($list) - 1) : -1;   // the first IN of the slot, the last OUT; every other touch is listed
            $row[$slot] = $at >= 0 ? $list[$at] : null;
            foreach ($list as $i => $t) if ($i !== $at) $row['extra'][] = ['slot'=>$slot, 't'=>$t];
        }
        $row['holiday'] = $hol[$k] ?? null;
        $row['away'] = array_values(array_map(fn($a) => ['kind'=>$a['kind'], 'label'=>$a['label'], 'ref'=>$a['ref']], array_filter($away, fn($a) => $a['from'] <= $k && $a['to'] >= $k)));
        $days[] = $row;
    }
    return $base + ['linked'=>true, 'days'=>$days, 'away'=>$away];
}
