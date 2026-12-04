<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.3.0 — group travel, the request side (database/055, dbo.portal_request_travellers):
 *   - an employee files ONE travel request for several employees of their own office (spec D1, G3; v4.3.1: the office code, not the HRMIS Department
 *     text, which covers several offices; v4.5.0: the office and sub-office the people and office directory gives the filer, wf_group_scope);
 *   - the travellers are kept in the request's payload while it is a draft, and as rows from the moment it is submitted
 *     (no rows = a request for the applicant alone, as before v4.3.0);
 *   - a traveller may READ the request and its Travel Order (never edit, withdraw or cancel it), and never decides it (D6);
 *   - overlapping trips of the travellers are noted, never blocking.
 * HRMIS is only read. This file is loaded by wf_core.php, so every endpoint that reads or decides a request has it; for a LEAVE
 * request nothing here touches the new table (Leave works whether or not 055 has been run).
 * The Travel Order side (combined orders, void and re-issue) is wf_group_order.php.
 */

/*
 * v4.14.0 - "Someone else": the filer files for ONE employee of any office who travels alone (the filer does not travel). It is kept as a
 * group request with one traveller and for_other = true, so the Travel Order, the itinerary and the traveller's own view work as for any
 * group; the request's office (route_office) is the traveller's, so it goes to that office's Department Head.
 */
const WF_GROUP_MAX = 60;   // travellers in one request; bigger delegations are combined at the Governor step

/** A department or place as compared: trimmed, inner spaces collapsed, upper case ("  eng  office " = "ENG OFFICE"). */
function wf_dept_key(string $v): string { return mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', $v))); }

/** v4.3.1 — an office code as compared: trimmed, upper case, at most 100 characters; the Tracking System's "DEFAULT" (no office) is none. */
function wf_office_key(string $v): string { $k = mb_substr(mb_strtoupper(trim($v)), 0, 100); return $k === 'DEFAULT' ? '' : $k; }

/**
 * The filer's office and the people a group request may name (v4.5.0, spec §5.5: the directory, app/people_dir.php, replaces the readers of v4.3.0 and v4.3.1). `office` is the main office the
 * directory gives the filer (the Super User's choice, else HRMIS, else the last sign-in ...), else the office of the filer's own sign-in ($actor['office_ab']); `codes` are that office and the filer's
 * sub-office when the Tracking System assigns them to an active one (none empty, none twice); `people` are the active HRMIS employees, in surname order, whose main office or sub-office is one of the
 * codes (so OPAD and OPAD (SUB) staff appear together), the filer always among them; `me` is the filer's HRMIS id. The directory is read afresh (dir_forget): a transfer or a first sign-in shows at once.
 * Refuses: 503 when HRMIS cannot be read; 422 when no office is known for the filer — none from the directory and the sign-in, or none on the sign-in ($actor['office_ab'] empty, as in v4.3.1: the request
 * would have no Department Head to go to); 422 when the filer is not one of the active HRMIS employees. The Department Head is still picked from $actor['office_ab'] (wf_resolve_head), never from here.
 */
function wf_group_scope(array $actor): array {
    if (!function_exists('dir_people')) require_once __DIR__.'/people_dir.php';
    dir_forget();
    $all = dir_people();
    if ($all === null) og_fail('The employee list cannot be read right now. Try again in a moment.', 503);
    $id = (string)$actor['id']; $hid = str_starts_with($id, 'U:') ? substr($id, 2) : '';
    $mine = null; foreach ($all['people'] as $p) if ($p['hrmis_id'] === $hid) { $mine = $p; break; }
    $own = dir_office_key((string)($actor['office_ab'] ?? ''));   // the office of the filer's own sign-in: the one that picks the Department Head
    $office = $mine !== null && $mine['office_ab'] !== '' ? $mine['office_ab'] : $own;
    if ($office === '' || $own === '') og_fail('Your office is not known yet. Sign out, then sign in again with your HRMIS username and password, or file a request for yourself only.', 422);
    if ($mine === null) og_fail('Your HRMIS record is not among the active employees, so you cannot file for several employees. File a request for yourself only.', 422);
    $codes = array_values(array_unique(array_filter([$office, $mine['sub_office_ab']], fn($c) => $c !== '')));
    return ['office'=>$office, 'codes'=>$codes, 'me'=>$mine['hrmis_id'],
        'people'=>array_values(array_filter($all['people'], fn($p) => $p['hrmis_id'] === $mine['hrmis_id'] || in_array($p['office_ab'], $codes, true) || in_array($p['sub_office_ab'], $codes, true)))];
}
/**
 * The people a group request may name, as the Travellers card shows them: the filer's scope (wf_group_scope) with `office_tag` — "OPAD (SUB)" for a person who is listed through the sub-office, else their main
 * office (the filer's office when the directory has none for the filer). `source` is 'hrmis' when this server reads the offices from HRMIS (dir_capabilities), else 'signins' (the offices of the sign-ins
 * and Tracking accounts); `sub` is true when the list holds people listed through a sub-office. No username, department or e-mail is in a row.
 */
function wf_group_people(array $actor): array {
    $g = wf_group_scope($actor); $sub = false; $people = [];
    foreach ($g['people'] as $p) {
        $viaSub = in_array($p['sub_office_ab'], $g['codes'], true); $sub = $sub || $viaSub;
        $people[] = ['hrmis_id'=>(string)$p['hrmis_id'], 'name'=>(string)$p['full_name'], 'label'=>(string)$p['label'], 'position'=>(string)$p['position'], 'first'=>(string)$p['first'], 'middle'=>(string)$p['middle'],
            'last'=>(string)$p['last'], 'me'=>(string)$p['hrmis_id'] === $g['me'], 'office_tag'=>$viaSub ? $p['sub_office_ab'].' (SUB)' : ($p['office_ab'] !== '' ? $p['office_ab'] : $g['office'])];
    }
    return ['office'=>$g['office'], 'source'=>dir_capabilities()['hrmis_office'] ? 'hrmis' : 'signins', 'sub'=>$sub, 'people'=>$people];
}
/** GET people_for_travel: wf_group_people's answer, each person with the other trips that overlap the dates given (if any; $d['id'] = the request being edited). */
function wf_people_for_travel(array $actor, array $d): array {
    $g = wf_group_people($actor);
    $from = (string)($d['date_from'] ?? ''); $to = (string)($d['date_to'] ?? '');
    $busy = [];
    if (preg_match('/^\d{4}-\d{2}-\d{2}$/D', $from) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $to) && $to >= $from && $g['people']) {
        foreach (wf_travel_overlaps(array_map(fn($p) => 'U:'.$p['hrmis_id'], $g['people']), $from, $to, (int)($d['id'] ?? 0)) as $h)
            $busy[$h['employee_id']][] = ['ref'=>$h['ref'], 'dates'=>wf_short_dates($h['date_from'], $h['date_to'])];
    }
    foreach ($g['people'] as &$p) $p['busy'] = $busy['U:'.$p['hrmis_id']] ?? [];
    unset($p);
    return $g;
}

/** One traveller as the request keeps them (wf_snapshot's name fields, plus the HRMIS id). */
function wf_group_traveller_of_profile(array $p, string $office): array {
    return ['employee_id'=>'U:'.$p['hrmis_id'], 'hrmis_id'=>(string)$p['hrmis_id'], 'full_name'=>mb_substr((string)$p['full_name'], 0, 310), 'first_name'=>mb_substr((string)$p['first'], 0, 100),
        'middle_name'=>mb_substr((string)$p['middle'], 0, 100), 'last_name'=>mb_substr((string)$p['last'], 0, 100), 'position'=>mb_substr((string)$p['position'], 0, 200),
        'department'=>mb_substr((string)$p['department'], 0, 200), 'office_ab'=>mb_substr($office, 0, 100)];
}
/** The same shape from a portal employee record, a payload's applicant snapshot or a traveller row. */
function wf_group_traveller_of_employee(array $e): array {
    $id = (string)($e['employee_id'] ?? $e['id'] ?? '');
    return ['employee_id'=>$id, 'hrmis_id'=>str_starts_with($id, 'U:') ? substr($id, 2) : '', 'full_name'=>(string)($e['full_name'] ?? ''), 'first_name'=>(string)($e['first_name'] ?? ''),
        'middle_name'=>(string)($e['middle_name'] ?? ''), 'last_name'=>(string)($e['last_name'] ?? ''), 'position'=>(string)($e['position'] ?? ''), 'department'=>(string)($e['department'] ?? ''), 'office_ab'=>(string)($e['office_ab'] ?? '')];
}

/**
 * The travellers part of a travel request's payload: ['travel_mode'=>'self'|'group', 'self_travels'=>bool, 'travellers'=>list].
 * Group: the filer first when "I am also travelling" is ticked, then the others in the order sent (the filer's own id in the list is
 * ignored: the tick decides). On every save: at most 60, nobody twice, everyone in the filer's office scope (wf_group_scope: the filer's office and sub-office). On submit: at least two.
 * Every traveller's row keeps the FILER's office code ($applicant['office_ab'], the one that picks the Department Head), whichever office or sub-office the traveller is listed through.
 */
function wf_group_travellers(array $applicant, array $d, bool $submit): array {
    $mode = (string)($d['travel_mode'] ?? 'self');
    if ($mode === 'self') return ['travel_mode'=>'self', 'self_travels'=>true, 'travellers'=>[]];
    if ($mode === 'other') return wf_other_traveller($applicant, $d, $submit);   // v4.14.0
    if ($mode !== 'group') og_fail('Choose “Just me” or “Several employees of my office”.', 422);
    $self = !array_key_exists('self_travels', $d) || wf_flag($d, 'self_travels');
    $raw = $d['travellers'] ?? [];
    if (!is_array($raw)) og_fail('Choose the travellers from the list.', 422);
    $mine = str_starts_with((string)$applicant['id'], 'U:') ? substr((string)$applicant['id'], 2) : '';
    $ids = [];
    foreach (array_values($raw) as $v) {
        if (!is_string($v) && !is_int($v)) og_fail('Choose the travellers from the list.', 422);
        $v = trim((string)$v);
        if ($v === '' || mb_strlen($v) > 78) og_fail('Choose the travellers from the list.', 422);
        if ($v !== $mine) $ids[] = $v;
    }
    if (count($ids) + ($self ? 1 : 0) > WF_GROUP_MAX) og_fail('No more than 60 travellers in one request. File another request; the Governor\'s office can combine them.', 422);
    $g = wf_group_scope($applicant);
    $inScope = []; foreach ($g['people'] as $p) $inScope[(string)$p['hrmis_id']] = $p;
    $out = $self ? [['employee_id'=>(string)$applicant['id']] + wf_group_traveller_of_profile($inScope[$g['me']], (string)$applicant['office_ab'])] : [];   // final review I4: the filer's line from HRMIS too
    $seen = [];
    foreach ($ids as $hid) {
        $p = $inScope[$hid] ?? null;
        if ($p === null) og_fail((dir_person($hid)['full_name'] ?? 'This employee').' is not in your office ('.$g['office'].').', 422);   // named from the directory (HRMIS), so an employee of another office is named
        if (isset($seen[$hid])) og_fail((string)$p['full_name'].' is chosen twice.', 422);
        $seen[$hid] = true;
        $out[] = wf_group_traveller_of_profile($p, (string)$applicant['office_ab']);
    }
    if ($submit && count($out) < 2) og_fail('Choose at least two travellers, or file a request for yourself only.', 422);
    return ['travel_mode'=>'group', 'self_travels'=>$self, 'travellers'=>$out];
}

/**
 * v4.14.0: the travellers part for "Someone else": exactly one employee (on submit; a draft may have nobody yet), an active HRMIS employee of any
 * office who is not the filer, read from the directory (dir_person). Their office must be known: it decides the Department Head.
 */
function wf_other_traveller(array $applicant, array $d, bool $submit): array {
    $raw = $d['travellers'] ?? [];
    if (!is_array($raw)) og_fail('Choose the employee from the list.', 422);
    $ids = [];
    foreach (array_values($raw) as $v) {
        if (!is_string($v) && !is_int($v)) og_fail('Choose the employee from the list.', 422);
        $v = trim((string)$v);
        if ($v === '' || mb_strlen($v) > 78) og_fail('Choose the employee from the list.', 422);
        $ids[$v] = true;
    }
    $ids = array_keys($ids);
    if (count($ids) > 1) og_fail('Choose one employee. For several employees of your office, choose "Several employees of my office".', 422);
    $base = ['travel_mode'=>'group', 'for_other'=>true, 'self_travels'=>false, 'travellers'=>[], 'route_office'=>''];
    if (!$ids) { if ($submit) og_fail('Choose the employee who travels.', 422); return $base; }
    $mine = str_starts_with((string)$applicant['id'], 'U:') ? substr((string)$applicant['id'], 2) : '';
    if ((string)$ids[0] === $mine) og_fail('You chose yourself. Choose "Just me" instead.', 422);
    if (!function_exists('dir_person')) require_once __DIR__.'/people_dir.php';
    $p = dir_person((string)$ids[0]);
    if ($p === null) og_fail('Choose an active employee from the list.', 422);
    $office = dir_office_key((string)$p['office_ab']);
    if ($office === '') og_fail((string)$p['full_name'].' has no office on record, so the request would have no Department Head. Ask Users & Access Rights to set the office first.', 422);
    return ['travellers'=>[wf_group_traveller_of_profile($p, $office)], 'route_office'=>$office] + $base;
}
/**
 * v4.14.1: who a travel request is FOR and who FILED it: [applicant snapshot, filed_by snapshot or null]. For "Someone else" the applicant is the
 * traveller and the account owner is filed_by (from v4.14.1 the payload keeps both; a request saved by v4.14.0 is read from its traveller line).
 */
function wf_applicant_parts(array $p): array {
    $a = (array)($p['applicant'] ?? []);
    if (empty($p['for_other'])) return [$a, null];
    if (isset($p['filed_by']) && is_array($p['filed_by'])) return [$a, $p['filed_by']];
    $t = (array)($p['travellers'][0] ?? []);
    return $t ? [wf_traveller_snapshot($t), $a] : [$a, null];
}
/** v4.14.1: a traveller line as the applicant snapshot (the shape of wf_snapshot). */
function wf_traveller_snapshot(array $t): array {
    return ['id'=>(string)($t['employee_id'] ?? ''), 'first_name'=>(string)($t['first_name'] ?? ''), 'middle_name'=>(string)($t['middle_name'] ?? ''), 'last_name'=>(string)($t['last_name'] ?? ''),
        'full_name'=>(string)($t['full_name'] ?? ''), 'position'=>(string)($t['position'] ?? ''), 'department'=>(string)($t['department'] ?? ''), 'office_ab'=>(string)($t['office_ab'] ?? ''), 'contact'=>''];
}
/** v4.14.0: GET people_any - up to 20 active employees of any office whose name or position matches (2 to 60 characters); never the filer. No username or e-mail. */
function wf_people_any(array $actor, string $q): array {
    $q = trim($q); $n = mb_strlen($q);
    if ($n < 2 || $n > 60) og_fail('Type at least 2 letters of the name (at most 60).', 422);
    if (!function_exists('dir_people')) require_once __DIR__.'/people_dir.php';
    $found = dir_people(['q'=>$q, 'limit'=>21]);
    if ($found === null) og_fail('The employee list cannot be read right now. Try again in a moment.', 503);
    $mine = str_starts_with((string)$actor['id'], 'U:') ? substr((string)$actor['id'], 2) : ''; $out = [];
    foreach ($found['people'] as $p) {
        if ((string)$p['hrmis_id'] === $mine) continue;
        $out[] = ['hrmis_id'=>(string)$p['hrmis_id'], 'name'=>(string)$p['full_name'], 'position'=>(string)$p['position'], 'office'=>(string)$p['office_ab']];
        if (count($out) >= 20) break;
    }
    return ['people'=>$out, 'more'=>!empty($found['truncated'])];
}

/** On submit (inside its transaction): the request's traveller rows become the payload's list. A traveller who never signed in gets a portal record (D5). */
function wf_group_rows_write(array $r, array $payload): void {
    wf_exec('DELETE FROM dbo.portal_request_travellers WHERE request_id=?', [(int)$r['id']]);   // before approval only: a submit replaces the list
    if (($payload['travel_mode'] ?? 'self') !== 'group') return;
    if (!function_exists('wf_person_key')) require_once __DIR__.'/wf_admin.php';
    $seq = 0;
    foreach ((array)($payload['travellers'] ?? []) as $t) {
        $eid = (string)$t['employee_id'];
        if ($eid !== (string)$r['employee_id']) {
            try { $eid = (string)wf_person_key((string)$t['hrmis_id'])['id']; }
            catch (OgError $e) { og_fail((string)$t['full_name'].': '.$e->getMessage(), (int)$e->status); }   // final review I2: say who
        }
        wf_exec('INSERT dbo.portal_request_travellers(request_id, seq, employee_id, full_name, first_name, middle_name, last_name, position, department, office_ab) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [(int)$r['id'], ++$seq, $eid, mb_substr((string)$t['full_name'], 0, 310), mb_substr((string)$t['first_name'], 0, 100), mb_substr((string)$t['middle_name'], 0, 100), mb_substr((string)$t['last_name'], 0, 100),
             mb_substr((string)$t['position'], 0, 200), mb_substr((string)$t['department'], 0, 200), mb_substr((string)$t['office_ab'], 0, 100)]);
    }
}

/**
 * The travellers of a request: its rows in their order (removed ones only when $withRemoved), or — for a request without rows (a
 * request for the applicant alone, or a group draft) — the applicant as the payload keeps them.
 */
function wf_travellers_of(array $r, bool $withRemoved = false): array {
    $rows = (string)$r['kind'] === 'travel'
        ? wf_all('SELECT employee_id, full_name, first_name, middle_name, last_name, position, department, office_ab, seq, removed_at FROM dbo.portal_request_travellers WHERE request_id=? ORDER BY seq', [(int)$r['id']]) : [];
    if (!$rows) {
        $a = wf_decode((string)$r['payload'])['applicant'] ?? [];
        return [wf_group_traveller_of_employee(['employee_id'=>(string)$r['employee_id']] + $a) + ['seq'=>1, 'removed_at'=>null]];
    }
    $out = [];
    foreach ($rows as $x) {
        if (!$withRemoved && $x['removed_at'] !== null) continue;
        $out[] = wf_group_traveller_of_employee($x) + ['seq'=>(int)$x['seq'], 'removed_at'=>$x['removed_at'] === null ? null : (string)$x['removed_at']];
    }
    return $out;
}
/** Is this person a (not removed) traveller of this travel request? */
function wf_is_traveller(string $employeeId, int $requestId): bool {
    return (bool)wf_one('SELECT TOP (1) request_id FROM dbo.portal_request_travellers WHERE request_id=? AND employee_id=? AND removed_at IS NULL', [$requestId, $employeeId]);
}
/** Everyone a request is about: the applicant and every (not removed) traveller. Nobody in this list decides it (D6). Leave: the applicant, no query. */
function wf_request_people(array $r): array {
    $ids = [(string)$r['employee_id']];
    if ((string)$r['kind'] === 'travel')
        foreach (wf_all('SELECT employee_id FROM dbo.portal_request_travellers WHERE request_id=? AND removed_at IS NULL ORDER BY seq', [(int)$r['id']]) as $x) $ids[] = (string)$x['employee_id'];
    return array_values(array_unique($ids));
}

/** Short dates for lists: "Nov 12" · "Nov 12–14" · "Nov 30–Dec 2" · "Dec 30, 2026–Jan 2, 2027". */
function wf_short_dates(string $from, string $to): string {
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr($from, 0, 10)); $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr($to, 0, 10));
    if (!$a || !$b) return trim(substr($from, 0, 10).'–'.substr($to, 0, 10), '–');
    if ($a == $b) return $a->format('M j');
    if ($a->format('Y') !== $b->format('Y')) return $a->format('M j, Y').'–'.$b->format('M j, Y');
    if ($a->format('m') === $b->format('m')) return $a->format('M j').'–'.$b->format('j');
    return $a->format('M j').'–'.$b->format('M j');
}
/**
 * The other travel requests these people are on whose dates overlap [$from, $to] (not drafts, cancelled or declined ones): as a
 * traveller of a group request, or as the applicant of a request without travellers. [{employee_id, name, request_id, ref, date_from, date_to}].
 */
function wf_travel_overlaps(array $employeeIds, string $from, string $to, int $exceptRequest): array {
    $ids = array_values(array_unique(array_map('strval', $employeeIds)));
    if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $live = "r.kind='travel' AND r.status NOT IN ('draft','cancelled','declined') AND r.id<>? AND r.date_from<=? AND r.date_to>=?";
    $hits = array_merge(
        wf_all("SELECT t.employee_id, t.full_name AS name, r.id, r.kind, r.created_at, r.date_from, r.date_to FROM dbo.portal_request_travellers t JOIN dbo.portal_requests r ON r.id=t.request_id
            WHERE t.removed_at IS NULL AND $live AND t.employee_id IN ($marks)", array_merge([$exceptRequest, $to, $from], $ids)),
        wf_all("SELECT r.employee_id, e.full_name AS name, r.id, r.kind, r.created_at, r.date_from, r.date_to FROM dbo.portal_requests r JOIN dbo.portal_employees e ON e.id=r.employee_id
            WHERE $live AND r.employee_id IN ($marks) AND NOT EXISTS (SELECT 1 FROM dbo.portal_request_travellers x WHERE x.request_id=r.id)", array_merge([$exceptRequest, $to, $from], $ids)));
    $out = []; $seen = [];
    foreach ($hits as $h) {
        $k = $h['employee_id'].'#'.$h['id']; if (isset($seen[$k])) continue; $seen[$k] = true;
        $out[] = ['employee_id'=>(string)$h['employee_id'], 'name'=>(string)$h['name'], 'request_id'=>(int)$h['id'], 'ref'=>wf_ref($h), 'date_from'=>substr((string)$h['date_from'], 0, 10), 'date_to'=>substr((string)$h['date_to'], 0, 10)];
    }
    usort($out, fn($a, $b) => strcasecmp($a['name'], $b['name']) ?: $a['request_id'] <=> $b['request_id']);
    return $out;
}
/** The overlap notes kept with a submitted travel request (never blocking): "Ana Reyes is also on TR-2026-000123 (Nov 12–14)". */
function wf_overlap_lines(array $hits): array {
    return array_map(fn($h) => $h['name'].' is also on '.$h['ref'].' ('.wf_short_dates($h['date_from'], $h['date_to']).')', $hits);
}
