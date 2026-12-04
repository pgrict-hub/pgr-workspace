<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — leave credits (balances) for the Leave module.
 * The credit model is the employee portal's own (vacation and sick in thousandths, plus the extended grants of the portal's
 * 002 script with stable ids), ported unchanged so existing balances, movements and printed certifications keep their meaning.
 * Balances are written ONLY to dbo.portal_credits in the Tracking System database — never to HRMIS. A balance is a figure an
 * authorized HR person entered and a Governor-level approver relied on; this release does not read leave balances from any
 * other source, so none is ever "verified" automatically (the screens say who entered it and when).
 */
require_once __DIR__.'/wf_core.php';

// The grant rows HR keeps besides Vacation and Sick Leave. 'annual' rows are one per leave type and calendar year (v4.1.0: posted
// automatically each year for the four yearly types, see WF_YEARLY_DAYS); 'birth' and 'manual' rows are granted by HR per event.
const WF_ADDITIONAL_LEAVE_CREDITS = [
    ['type'=>'Mandatory/Forced Leave','scope'=>'annual','suggested'=>'5'],   // v4.1.0 Province choice: a separate 5-day pool (CSC Sec. 25, Rule XVI charges it to Vacation Leave)
    ['type'=>'Maternity Leave','scope'=>'birth','suggested'=>'105'],
    ['type'=>'Paternity Leave','scope'=>'birth','suggested'=>'7'],
    ['type'=>'Special Privilege Leave','scope'=>'annual','suggested'=>'3'],
    ['type'=>'Solo Parent Leave','scope'=>'annual','suggested'=>'7'],
    ['type'=>'Wellness Leave','scope'=>'annual','suggested'=>'5'],
    ['type'=>'Study Leave','scope'=>'manual','suggested'=>''],
    ['type'=>'10-Day VAWC Leave','scope'=>'manual','suggested'=>'10'],
    ['type'=>'Rehabilitation Privilege','scope'=>'manual','suggested'=>''],
    ['type'=>'Special Leave Benefits for Women','scope'=>'manual','suggested'=>''],
    ['type'=>'Special Emergency (Calamity) Leave','scope'=>'manual','suggested'=>'5'],
    ['type'=>'Adoption Leave','scope'=>'manual','suggested'=>'60'],
    ['type'=>'Others','scope'=>'manual','suggested'=>''],
];

/*
 * v4.1.0 — every leave type of CSC Form No. 6 with its rule, as the dashboard shows it (Omnibus Rules on Leave, Rule XVI, as amended by
 * CSC MC 41 s.1998, MC 14 s.1999 and MC 05 s.2021; RA 11210, 8187, 8972/11861, 9262, 9710, 8552; CSC MC 01 s.2026 on Wellness Leave).
 * kind: earned = +1.25 a month when HR posts; yearly = posted every January, lapses on 31 December; event = granted by HR per event.
 */
const WF_LEAVE_RULES = [
    ['type'=>'Vacation Leave', 'kind'=>'earned', 'amount'=>'1.25', 'eligible'=>'all', 'rule'=>'1.25 days a month, cumulative. File 5 days ahead when possible. Tardiness and undertime are charged here.'],
    ['type'=>'Mandatory/Forced Leave', 'kind'=>'yearly', 'amount'=>'5', 'eligible'=>'all', 'rule'=>'5 days a year. Unused days lapse on 31 December.'],
    ['type'=>'Sick Leave', 'kind'=>'earned', 'amount'=>'1.25', 'eligible'=>'all', 'rule'=>'1.25 days a month, cumulative. File when you return; more than 5 days needs a medical certificate.'],
    ['type'=>'Maternity Leave', 'kind'=>'event', 'amount'=>'105', 'eligible'=>'all', 'rule'=>'105 days for every pregnancy (60 for a miscarriage; 15 more for a solo parent). HR grants it with proof of pregnancy.'],
    ['type'=>'Paternity Leave', 'kind'=>'event', 'amount'=>'7', 'eligible'=>'all', 'rule'=>'7 days for each of the first 4 deliveries of a legitimate spouse, within her maternity leave. HR grants it with proof of delivery.'],
    ['type'=>'Special Privilege Leave', 'kind'=>'yearly', 'amount'=>'3', 'eligible'=>'all', 'rule'=>'3 days a year for personal milestones and emergencies. File 1 week ahead except in emergencies. Unused days lapse on 31 December.'],
    ['type'=>'Solo Parent Leave', 'kind'=>'yearly', 'amount'=>'7', 'eligible'=>'solo_parent', 'rule'=>'7 days a year with an updated Solo Parent ID and at least 6 months of service. File 5 days ahead when possible.'],
    ['type'=>'Wellness Leave', 'kind'=>'yearly', 'amount'=>'5', 'eligible'=>'all', 'rule'=>'5 days a year, at most 3 days in a row. File 5 days ahead except in emergencies. Unused days lapse on 31 December.'],
    ['type'=>'Study Leave', 'kind'=>'event', 'amount'=>'', 'eligible'=>'all', 'rule'=>'Up to 6 months for a master’s degree or a BAR/board review, under a contract with the Province.'],
    ['type'=>'10-Day VAWC Leave', 'kind'=>'event', 'amount'=>'10', 'eligible'=>'all', 'rule'=>'10 days with a protection order, or proof that the case was filed.'],
    ['type'=>'Rehabilitation Privilege', 'kind'=>'event', 'amount'=>'', 'eligible'=>'all', 'rule'=>'Up to 6 months to recover from injuries in an accident at work.'],
    ['type'=>'Special Leave Benefits for Women', 'kind'=>'event', 'amount'=>'', 'eligible'=>'all', 'rule'=>'Up to 2 months after surgery for a gynecological disorder, with a medical certificate.'],
    ['type'=>'Special Emergency (Calamity) Leave', 'kind'=>'event', 'amount'=>'5', 'eligible'=>'all', 'rule'=>'Up to 5 days within 30 days of a declared calamity, once a year.'],
    ['type'=>'Adoption Leave', 'kind'=>'event', 'amount'=>'60', 'eligible'=>'all', 'rule'=>'60 days for an adoptive parent (7 for the spouse), with the DSWD placement authority.'],
];
/** The yearly credits posted every January (thousandths). Solo Parent only for employees HR marked as solo parents. */
const WF_YEARLY_DAYS = ['Mandatory/Forced Leave'=>5000, 'Special Privilege Leave'=>3000, 'Wellness Leave'=>5000, 'Solo Parent Leave'=>7000];
/**
 * CSC MC 14 s.1999, Table III: leave credits earned in a month with leave without pay, as printed (index = half days without pay, 0 to 30
 * days; value in thousandths). It is days present ÷ 24 rounded to three places, except two rows the table prints as .687 and .187.
 */
const WF_CSC_LWOP = [1250, 1229, 1208, 1188, 1167, 1146, 1125, 1104, 1083, 1063, 1042, 1021, 1000, 979, 958, 938, 917, 896, 875, 854, 833, 813, 792, 771, 750, 729, 708, 687, 667, 646, 625,
    604, 583, 562, 542, 521, 500, 479, 458, 437, 417, 396, 375, 354, 333, 312, 292, 271, 250, 229, 208, 187, 167, 146, 125, 104, 83, 62, 42, 21, 0];
/** CSC MC 14 s.1999, Table IV: minutes as fractions of an 8-hour day, as printed (index = minutes 0 to 60; value in thousandths). */
const WF_CSC_MINUTES = [0, 2, 4, 6, 8, 10, 12, 15, 17, 19, 21, 23, 25, 27, 29, 31, 33, 35, 37, 40, 42, 44, 46, 48, 50, 52, 54, 56, 58, 60, 62,
    65, 67, 69, 71, 73, 75, 77, 79, 81, 83, 85, 87, 90, 92, 94, 96, 98, 100, 102, 104, 106, 108, 110, 112, 115, 117, 119, 121, 123, 125];

/** What a month earns (each of VL and SL, thousandths) with this many HALF days without pay (Table III). */
function wf_lwop_earned(int $halfDays): int {
    if ($halfDays < 0 || $halfDays > 60) og_fail('Days without pay must be between 0 and 30, in half days.');
    return WF_CSC_LWOP[$halfDays];
}
/** Tardiness / undertime minutes as days (thousandths): hours × 0.125 plus the minute table (Table IV). */
function wf_minutes_days(int $minutes): int {
    if ($minutes < 0 || $minutes > 9999) og_fail('Tardiness and undertime must be between 0 and 9,999 minutes.');
    return intdiv($minutes, 60) * 125 + WF_CSC_MINUTES[$minutes % 60];
}
function wf_month_end(string $ym): string { return (new DateTimeImmutable($ym.'-01'))->format('Y-m-t'); }
function wf_month_add(string $ym, int $n): string { return (new DateTimeImmutable($ym.'-01'))->modify(sprintf('%+d months', $n))->format('Y-m'); }
/** The last month whose earning may be posted: this month on its last day, otherwise the month before. */
function wf_last_ended_month(string $today): string {
    $m = substr($today, 0, 7);
    return $today === wf_month_end($m) ? $m : wf_month_add($m, -1);
}
/** "October 2026". */
function wf_month_label(string $ym): string { return (new DateTimeImmutable($ym.'-01'))->format('F Y'); }

function wf_credit_row(?array $c): ?array {
    if (!$c) return null;
    $c['additional']=wf_decode($c['additional_credits']??null);
    unset($c['additional_credits']);
    return $c;
}
function wf_additional_input(array $d, ?array $old): array {
    $previous=wf_decode($old['additional_credits']??null);
    // An old client editing VL/SL must never erase newly added balances.
    if (!array_key_exists('additional',$d)) return $previous;
    $rows=$d['additional'];
    if (!is_array($rows) || !array_is_list($rows) || count($rows)>500) og_fail('Invalid additional leave-credit rows.');
    $catalog=array_column(WF_ADDITIONAL_LEAVE_CREDITS,null,'type');
    $prior=array_column($previous,null,'id');$seen=[];$unique=[];$out=[];
    foreach ($rows as $row) {
        if (!is_array($row)) og_fail('Invalid leave-credit row.');
        $id=wf_text($row,'id',36);
        if ($id!=='' && !isset($prior[$id])) og_fail('This leave-credit row is no longer current. Reload the balance.',409);
        if ($id==='') $id=wf_uuid();
        if (isset($seen[$id])) og_fail('A leave-credit row was submitted twice.');$seen[$id]=true;
        $type=wf_text($row,'type',100,true);
        if (!isset($catalog[$type])) og_fail('Choose a listed additional leave type.');
        $scope=$catalog[$type]['scope'];$name=$type==='Others'?wf_text($row,'name',100,true):$type;
        $from=wf_date($row['valid_from']??'');
        $to=empty($row['valid_to'])?'':wf_date($row['valid_to']);
        $reference=wf_text($row,'reference',100,$scope!=='annual');
        if ($scope==='annual') {
            $year=substr($from,0,4);$from=$year.'-01-01';$to=$year.'-12-31';$reference=$year;
        }
        if ($to!=='' && $to<$from) og_fail('The credit expiry must be on or after its start date.');
        $key=strtolower($type.'|'.$name.'|'.$reference);
        if (isset($unique[$key])) og_fail('Use one balance per leave type and year or birth/grant reference.');$unique[$key]=true;
        $entry=['id'=>$id,'type'=>$type,'name'=>$name,'scope'=>$scope,'reference'=>$reference,
            'valid_from'=>$from,'valid_to'=>$to,'balance'=>wf_decimal(wf_units($row['balance']??''))];
        // Stable identity lets approved cancellations restore the original grant,
        // even after another birth or calendar year has been entered.
        if (isset($prior[$id])) {
            foreach (['type','name','scope','reference','valid_from','valid_to'] as $key) {
                if (($prior[$id][$key]??'')!==$entry[$key]) og_fail('Keep an existing credit’s type and period. Add a new row for another year or birth.');
            }
        }
        $out[]=$entry;
    }
    foreach ($prior as $id=>$row) if (!isset($seen[$id])) og_fail('Existing credit rows must be retained for approval and cancellation history. Set an unused balance to zero with a reason.');
    return $out;
}
function wf_credit_eligible(array $entry,array $payload): bool {
    if (!in_array($entry['type'],$payload['leave_types']??[],true)) return false;
    if ($entry['type']==='Others' && strcasecmp(trim($entry['name']),trim($payload['other_leave']??''))!==0) return false;
    return ($payload['date_from']??'')>=$entry['valid_from']
        && ($entry['valid_to']==='' || ($payload['date_to']??'')<=$entry['valid_to']);
}
function wf_certify_additional(array $c,array $p,array $d): array {
    $input=$d['additional_deductions']??[];
    if (!is_array($input) || !array_is_list($input) || count($input)>500) og_fail('Invalid additional leave deductions.');
    $available=array_column(wf_decode($c['additional_credits']??null),null,'id');$seen=[];$out=[];$total=0;
    foreach ($input as $row) {
        if (!is_array($row)) og_fail('Invalid additional leave deduction.');
        $days=wf_units($row['days']??'');if (!$days) continue;
        $id=wf_text($row,'credit_id',60,true);
        if (str_starts_with($id,'yearly:')) {   // v4.1.0: this year's yearly credit, posted by wf_year_ensure() before certification
            $yr=wf_year_row(array_values($available),substr($id,7),substr((string)($p['date_from']??''),0,4));
            if (!$yr) og_fail('That yearly leave credit is not available for the year of this request.');
            $id=(string)$yr['id'];
        }
        if (isset($seen[$id])) og_fail('Do not deduct the same leave grant twice.');$seen[$id]=true;
        $entry=$available[$id]??null;
        if (!$entry || !wf_credit_eligible($entry,$p)) og_fail('Choose a matching leave credit valid for the entire request. Split annual leave across calendar years into separate requests.');
        $before=wf_units($entry['balance']);
        if ($days>$before) og_fail('The '.$entry['name'].' deduction exceeds the available balance.');
        $out[]=['credit_id'=>$id,'type'=>$entry['type'],'name'=>$entry['name'],'reference'=>$entry['reference'],
            'before'=>$entry['balance'],'days'=>wf_decimal($days),'after'=>wf_decimal($before-$days)];
        $total+=$days;
    }
    return ['rows'=>$out,'units'=>$total];
}
function wf_move_additional(array $c,array $deductions,bool $reverse): array {
    $rows=wf_decode($c['additional_credits']??null);$indexes=[];
    foreach ($rows as $i=>$row) $indexes[$row['id']]=$i;
    foreach ($deductions as $deduction) {
        $id=$deduction['credit_id'];
        if (!array_key_exists($id,$indexes)) og_fail('The original leave-credit grant is missing. HR must restore it before this action.',409);
        $i=$indexes[$id];$days=wf_units($deduction['days']);
        $balance=wf_units($rows[$i]['balance'])+($reverse?$days:-$days);
        if ($balance<0) og_fail('The current '.$rows[$i]['name'].' balance is insufficient.',409);
        if ($balance>9999999999) og_fail('The restored credit exceeds the supported balance.',409);
        $rows[$i]['balance']=wf_decimal($balance);
    }
    return $rows;
}

/** v4.1.0: the leave-credit update (database/050) is installed — refuse Leave with the exact next step instead of a raw SQL error. */
function wf_credits_ready(): void {
    static $ok = false;
    if ($ok) return;
    $r = wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_credit_ledger', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_credit_periods', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_credit_post_exceptions', N'U') IS NOT NULL
        AND COL_LENGTH(N'dbo.portal_credits', N'cert_version') IS NOT NULL AND COL_LENGTH(N'dbo.portal_credits', N'earned_through') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    if (empty($r['ok'])) og_fail('Leave credits need the v4.1.0 database update: ask IT to run database/050_pgr_leave_credits_by_type.sql on the Tracking System database in SQL Server Management Studio.', 503);
    $ok = true;
}
/** The stored balance of an employee, or null when HR has never entered one (a missing balance is not zero). */
function wf_credit_get(string $employeeId, bool $lock = false): ?array {
    return wf_one('SELECT * FROM dbo.portal_credits'.($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '').' WHERE employee_id=? AND deleted=0', [$employeeId]);
}
/** Who may maintain balances: the HR Manager and HR staff assigned in Administration. */
function wf_can_manage_credits(array $actor): bool {
    return wf_has_role((string)$actor['id'], 'hr_manager') || wf_has_role((string)$actor['id'], 'hr_staff');
}
/** This year's grant row of a yearly leave type, or null. */
function wf_year_row(array $rows, string $type, string $year): ?array {
    foreach ($rows as $r) if ($r['type'] === $type && ($r['scope'] ?? '') === 'annual' && (string)$r['reference'] === $year) return $r;
    return null;
}
/** The balance as the owner, HR and approvers see it (with who entered it and when; v4.1.0: the earnings month, the Solo Parent ID date and this year's yearly rows by type). */
function wf_credit_public(?array $c): ?array {
    if (!$c) return null;
    $c = wf_credit_row($c); $year = substr(wf_today(), 0, 4); $by = [];
    foreach (array_keys(WF_YEARLY_DAYS) as $t) { $r = wf_year_row($c['additional'], $t, $year); $by[$t] = $r ? ['id'=>(string)$r['id'], 'balance'=>(string)$r['balance']] : null; }
    return ['vacation'=>(string)$c['vacation'], 'sick'=>(string)$c['sick'], 'as_of'=>substr((string)$c['as_of'], 0, 10), 'version'=>(int)$c['version'], 'remarks'=>(string)($c['remarks'] ?? ''),
        'additional'=>$c['additional'], 'updated_by'=>(string)($c['updated_by'] ?? ''), 'updated_at'=>(string)($c['updated_at'] ?? ''),
        'earned_through'=>trim((string)($c['earned_through'] ?? '')), 'solo_parent_until'=>!empty($c['solo_parent_until']) ? substr((string)$c['solo_parent_until'], 0, 10) : '',
        'cert_version'=>(int)($c['cert_version'] ?? 1), 'year_opened'=>$c['year_opened'] !== null ? (int)$c['year_opened'] : null, 'this_year'=>$year, 'year'=>$by];
}
/** The yearly textboxes of the balance dialog: [type => thousandths] for the types HR filled in (an empty box leaves the type as it is). */
function wf_yearly_input(array $d): array {
    $y = $d['yearly'] ?? [];
    if ($y === null || $y === []) return [];
    if (!is_array($y) || array_is_list($y) || count($y) > 10) og_fail('Check the yearly leave credits.');
    $out = [];
    foreach ($y as $t => $v) {
        if (!isset(WF_YEARLY_DAYS[$t])) og_fail('Choose a listed yearly leave type.');
        if ($v === null || (is_string($v) && trim($v) === '')) continue;
        $out[$t] = wf_units(is_string($v) ? trim($v) : $v);
    }
    return $out;
}
/**
 * HR enters or corrects a balance (HR Manager / HR staff only). A reason is required; the audit row keeps before and after.
 * v4.1.0: the earnings month, the Solo Parent ID date and one textbox per yearly type (this year) are part of the balance, and every change
 * is posted to the leave card: 'opening' lines for an employee's first balance, then one 'granted' / 'adjusted' line per changed figure.
 * $plan: the person chosen by HRMIS id (wf_chosen_plan, read before the transaction), or null for an existing portal record ($d['employee_id']).
 */
function wf_save_credit(array $actor, array $d, ?array $plan = null): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can enter leave balances.', 403);
    $self = 'You cannot change your own leave balance. Another HR Manager or HR staff member must enter it.';
    if ($plan === null && (string)($d['employee_id'] ?? '') === (string)$actor['id']) og_fail($self, 403);   // separation of duties
    if ($plan !== null && ($plan['id'] ?? '') === (string)$actor['id']) og_fail($self, 403);
    $today = wf_today(); $year = substr($today, 0, 4);
    $vl = wf_units($d['vacation'] ?? ''); $sl = wf_units($d['sick'] ?? '');
    $asof = wf_date($d['as_of'] ?? '', 'balance date'); $remarks = wf_text($d, 'remarks', 500, true, 'the reason for this entry or change');
    if (($d['earned_through'] ?? '') === '') og_fail('Enter the month the balance is earned through (reload the page if the box is missing).');
    $through = wf_month($d['earned_through'], 'month the balance is earned through');
    if ($through > wf_last_ended_month($today)) og_fail('The balance can only be earned through a month that has ended ('.wf_month_label(wf_last_ended_month($today)).' or earlier).');
    $solo = ($d['solo_parent_until'] ?? '') === '' ? null : wf_date($d['solo_parent_until'], 'Solo Parent ID valid-until date');
    $yearly = wf_yearly_input($d);
    if (isset($yearly['Solo Parent Leave']) && $yearly['Solo Parent Leave'] > 0 && ($solo === null || $solo < $year.'-01-01')) og_fail('Enter the Solo Parent ID valid-until date (a valid ID this year) before giving Solo Parent Leave days.');
    return wf_tx(function () use ($actor, $d, $plan, $vl, $sl, $asof, $remarks, $through, $solo, $yearly, $year, $self) {
        $id = $plan !== null ? (string)wf_chosen_commit($plan) : wf_text($d, 'employee_id', 80, true, 'the employee');
        if ($id === (string)$actor['id']) og_fail($self, 403);
        $emp = wf_one('SELECT id, is_active FROM dbo.portal_employees WHERE id=?', [$id]);
        if (!$emp) og_fail('Choose the employee from the list.', 404);
        $old = wf_one('SELECT * FROM dbo.portal_credits WITH (UPDLOCK, HOLDLOCK) WHERE employee_id=?', [$id]);
        if ($old && !(int)$old['deleted']) wf_check_version($old, $d);
        $posted = trim((string)(wf_one("SELECT MAX(period) AS p FROM dbo.portal_credit_ledger WHERE employee_id=? AND event='earned'", [$id])['p'] ?? ''));
        if ($posted !== '' && $through < $posted) og_fail(wf_month_label($posted).' is already posted for this employee, so the earnings month cannot be earlier. To correct a posted month, change the figures (the change is kept on the leave card with your reason).');
        $additional = wf_additional_input($d, $old);
        foreach ($yearly as $t => $units) {   // this year's yearly rows: the textbox wins over the row sent in 'additional'
            $found = false;
            foreach ($additional as $i => $r) if ($r['type'] === $t && $r['scope'] === 'annual' && (string)$r['reference'] === $year) { $additional[$i]['balance'] = wf_decimal($units); $found = true; }
            if (!$found) $additional[] = ['id'=>wf_uuid(), 'type'=>$t, 'name'=>$t, 'scope'=>'annual', 'reference'=>$year, 'valid_from'=>$year.'-01-01', 'valid_to'=>$year.'-12-31', 'balance'=>wf_decimal($units)];
        }
        $paternity = count(array_filter($additional, fn($r) => $r['type'] === 'Paternity Leave'));
        // this year counts as posted when every yearly type the employee gets has its row (the automatic run then adds nothing)
        $complete = true; foreach (WF_YEARLY_DAYS as $t => $_) { if ($t === 'Solo Parent Leave' && ($solo === null || $solo < $year.'-01-01')) continue; if (!wf_year_row($additional, $t, $year)) $complete = false; }
        $opened = $complete ? max((int)$year, (int)($old['year_opened'] ?? 0)) : ($old['year_opened'] ?? null);
        $hasCard = (bool)wf_one('SELECT TOP (1) id FROM dbo.portal_credit_ledger WHERE employee_id=?', [$id]);
        if ($old && !$hasCard) { wf_ledger_opening($old, (string)$actor['id']); $hasCard = true; }   // the balance on file before this change starts the card
        $aid = (string)$actor['id']; $o = ['actor'=>$aid, 'note'=>$remarks];
        if (!$hasCard) {   // the first balance of this employee: its figures open the card
            wf_ledger_add($id, 'Vacation Leave', null, 'opening', $vl, $vl, $o); wf_ledger_add($id, 'Sick Leave', null, 'opening', $sl, $sl, $o);
            foreach ($additional as $r) { $b = wf_units($r['balance']); wf_ledger_add($id, $r['type'], $r['id'], 'opening', $b, $b, $o + ['reference'=>$r['reference']]); }
        } else {
            $ovl = wf_units((string)$old['vacation']); $osl = wf_units((string)$old['sick']);
            if ($vl !== $ovl) wf_ledger_add($id, 'Vacation Leave', null, 'adjusted', $vl - $ovl, $vl, $o);
            if ($sl !== $osl) wf_ledger_add($id, 'Sick Leave', null, 'adjusted', $sl - $osl, $sl, $o);
            $prior = array_column(wf_decode($old['additional_credits'] ?? null), null, 'id');
            foreach ($additional as $r) {
                $b = wf_units($r['balance']);
                if (!isset($prior[$r['id']])) wf_ledger_add($id, $r['type'], $r['id'], 'granted', $b, $b, $o + ['reference'=>$r['reference']]);
                elseif (($pb = wf_units((string)$prior[$r['id']]['balance'])) !== $b) wf_ledger_add($id, $r['type'], $r['id'], 'adjusted', $b - $pb, $b, $o + ['reference'=>$r['reference']]);
            }
        }
        if ($old) wf_exec('UPDATE dbo.portal_credits SET vacation=?, sick=?, additional_credits=?, as_of=?, remarks=?, earned_through=?, solo_parent_until=?, year_opened=?, deleted=0, version=version+1, cert_version=cert_version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE employee_id=?',
            [wf_decimal($vl), wf_decimal($sl), wf_json($additional), $asof, $remarks, $through, $solo, $opened, $aid, $id]);
        else wf_exec('INSERT dbo.portal_credits(employee_id, vacation, sick, additional_credits, as_of, remarks, updated_by, earned_through, solo_parent_until, year_opened) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$id, wf_decimal($vl), wf_decimal($sl), wf_json($additional), $asof, $remarks, $aid, $through, $solo, $opened]);
        $new = wf_one('SELECT * FROM dbo.portal_credits WHERE employee_id=?', [$id]);
        wf_audit($aid, 'credits', $id, $old ? 'edit' : 'add', wf_credit_row($old), wf_credit_row($new));
        $out = wf_credit_public($new) + ['employee_id'=>$id];
        if ($paternity > 4) $out['warning'] = 'This is more than 4 Paternity Leave grants: the law gives Paternity Leave for the first 4 deliveries only.';
        return $out;
    });
}
/** The day-count lines of one approval or cancellation on the card: Vacation, Sick and every grant row charged. */
function wf_ledger_move(array $r, array $actor, bool $reverse, int $vl, int $sl, array $extra, int $newVL, int $newSL, array $rows): void {
    $emp = (string)$r['employee_id']; $ev = $reverse ? 'restored' : 'used'; $sign = $reverse ? 1 : -1;
    $ref = wf_ref($r); $o = ['request_id'=>(int)$r['id'], 'actor'=>(string)$actor['id'], 'note'=>($reverse ? 'Cancellation of ' : '').$ref];
    if ($vl) wf_ledger_add($emp, 'Vacation Leave', null, $ev, $sign * $vl, $newVL, $o);
    if ($sl) wf_ledger_add($emp, 'Sick Leave', null, $ev, $sign * $sl, $newSL, $o);
    $by = array_column($rows, null, 'id');
    foreach ($extra as $x) {
        $days = wf_units((string)$x['days']); if (!$days) continue;
        $row = $by[$x['credit_id']] ?? null;
        wf_ledger_add($emp, (string)$x['type'], (string)$x['credit_id'], $ev, $sign * $days, $row ? wf_units((string)$row['balance']) : 0, $o + ['reference'=>(string)($x['reference'] ?? '')]);
    }
}
/**
 * Debit (final approval) or reversal (approved cancellation) of one leave request, once. Called inside the transaction that
 * approves or cancels it. The debit uses the HR certification exactly as certified and refuses when the balance changed since
 * (v4.1.0: changes that only ADD days — the monthly posting and the yearly credits — do not count: the certification is bound to cert_version).
 */
function wf_credit_move(array $r, array $actor, bool $reverse): void {
    $type = $reverse ? 'reverse' : 'debit';
    if (wf_one('SELECT TOP (1) id FROM dbo.portal_credit_movements WHERE request_id=? AND action=?', [(int)$r['id'], $type])) return;
    $cert = wf_decode((string)($r['certification'] ?? ''));
    if (!$reverse && !$cert) og_fail('HR must certify this employee’s leave credits before final approval.', 409);
    $c = wf_credit_get((string)$r['employee_id'], true);
    if (!$c) og_fail('HR must restore or enter the employee’s leave-credit record before this action.', 409);
    if ($reverse) {
        $debit = wf_one("SELECT * FROM dbo.portal_credit_movements WHERE request_id=? AND action='debit'", [(int)$r['id']]);
        if (!$debit) return;   // nothing was ever deducted (for example approved before credits were tracked): nothing to give back
        $vl = wf_units($debit['vacation']); $sl = wf_units($debit['sick']); $extra = wf_decode((string)($debit['additional_deductions'] ?? ''));
    } else {
        if ((int)($cert['version'] ?? -1) !== (int)$c['cert_version'] || (int)($cert['credit_policy'] ?? 0) !== 3)
            og_fail('The leave balance changed after HR certified this request. Send it back to HR to certify again.', 409);
        $vl = wf_units($cert['vacation_deduction']); $sl = wf_units($cert['sick_deduction']); $extra = $cert['additional_deductions'] ?? [];
    }
    wf_ledger_opening($c, (string)$actor['id']);
    $additional = wf_move_additional($c, $extra, $reverse);
    $newVL = wf_units($c['vacation']) + ($reverse ? $vl : -$vl); $newSL = wf_units($c['sick']) + ($reverse ? $sl : -$sl);
    if ($newVL < 0 || $newSL < 0) og_fail('The current leave balance is not enough for this deduction.', 409);
    $n = wf_exec_n('UPDATE dbo.portal_credits SET vacation=?, sick=?, additional_credits=?, as_of=?, version=version+1, cert_version=cert_version+1, updated_by=?, updated_at=SYSUTCDATETIME() WHERE employee_id=? AND version=?',
        [wf_decimal($newVL), wf_decimal($newSL), wf_json($additional), wf_today(), $actor['id'], (string)$r['employee_id'], (int)$c['version']]);
    if ($n !== 1) og_fail('The leave balance changed while this was being approved. Try again.', 409);
    wf_exec('INSERT dbo.portal_credit_movements(request_id, employee_id, action, vacation, sick, additional_deductions, actor_id) VALUES (?,?,?,?,?,?,?)',
        [(int)$r['id'], (string)$r['employee_id'], $type, wf_decimal($vl), wf_decimal($sl), wf_json($extra), $actor['id']]);
    wf_ledger_move($r, $actor, $reverse, $vl, $sl, $extra, $newVL, $newSL, $additional);
    wf_audit((string)$actor['id'], 'credits', (string)$r['employee_id'], $type, wf_credit_row($c), ['request_id'=>(int)$r['id'], 'vacation'=>wf_decimal($newVL), 'sick'=>wf_decimal($newSL), 'additional'=>$additional]);
}

/* ------------------------------------------------------------------------------------------------ v4.1.0 the leave card (dbo.portal_credit_ledger) */
const WF_LEDGER_EVENTS = ['opening', 'earned', 'tardiness', 'yearly', 'lapsed', 'granted', 'adjusted', 'used', 'restored'];
/** One line on an employee's leave card. Called inside the transaction that changes the balance, so the line and the change commit together. */
function wf_ledger_add(string $emp, string $type, ?string $creditId, string $event, int $days, int $after, array $o = []): void {
    if (!in_array($event, WF_LEDGER_EVENTS, true)) og_fail('Unknown leave-card event.', 500);
    wf_exec('INSERT dbo.portal_credit_ledger(employee_id, leave_type, credit_id, event, days, balance_after, period, reference, request_id, note, actor_id) VALUES (?,?,?,?,?,?,?,?,?,?,?)',
        [$emp, wf_clip($type, 100), $creditId, $event, wf_sdecimal($days), wf_sdecimal($after), $o['period'] ?? null,
         isset($o['reference']) && $o['reference'] !== '' ? wf_clip((string)$o['reference'], 100) : null, isset($o['request_id']) ? (int)$o['request_id'] : null,
         wf_clip((string)($o['note'] ?? ''), 500), $o['actor'] ?? null]);
}
/** The leave-card name of a grant row ("Others" rows carry HR's own name in the note, the type stays "Others"). */
function wf_ledger_type(array $row): string { return (string)$row['type']; }
/**
 * Starts an employee's leave card with the balances on file: one 'opening' line for Vacation Leave, Sick Leave and every grant row.
 * Only when the card is still empty. Called inside the transaction that holds the credit row lock (UPDLOCK), before the first change.
 */
function wf_ledger_opening(array $c, ?string $actor): void {
    $emp = (string)$c['employee_id'];
    if (wf_one('SELECT TOP (1) id FROM dbo.portal_credit_ledger WHERE employee_id=?', [$emp])) return;
    $o = ['note'=>'Balance on file when leave cards started', 'actor'=>$actor];
    wf_ledger_add($emp, 'Vacation Leave', null, 'opening', wf_units((string)$c['vacation']), wf_units((string)$c['vacation']), $o);
    wf_ledger_add($emp, 'Sick Leave', null, 'opening', wf_units((string)$c['sick']), wf_units((string)$c['sick']), $o);
    foreach (wf_decode($c['additional_credits'] ?? null) as $row) {
        $b = wf_units((string)$row['balance']);
        wf_ledger_add($emp, wf_ledger_type($row), (string)$row['id'], 'opening', $b, $b, $o + ['reference'=>(string)($row['reference'] ?? ''), 'note'=>($row['type'] === 'Others' ? (string)$row['name'].' — ' : '').$o['note']]);
    }
}
/** Is a grant row still usable on this day (not expired)? */
function wf_grant_current(array $row, string $today): bool { return ($row['valid_to'] ?? '') === '' || (string)$row['valid_to'] >= $today; }
/** Is the employee marked as a solo parent with a Solo Parent ID valid on this day? */
function wf_solo_parent_on(?array $c, string $day): bool { return $c && !empty($c['solo_parent_until']) && substr((string)$c['solo_parent_until'], 0, 10) >= $day; }
/**
 * What the dashboard shows: one row per leave type (WF_LEAVE_RULES) with what is available now. $c is the stored credit row or null
 * (no balance on file: nothing is available, the rules are still shown). A yearly type whose credit for this year is not posted yet shows
 * the days it will get (virtual=true) for an employee with a balance on file.
 */
function wf_credit_summary(?array $c, string $today): array {
    $year = substr($today, 0, 4); $rows = $c ? wf_decode($c['additional_credits'] ?? null) : []; $out = [];
    foreach (WF_LEAVE_RULES as $rule) {
        $t = $rule['type'];
        $x = ['type'=>$t, 'kind'=>$rule['kind'], 'amount'=>$rule['amount'], 'rule'=>$rule['rule'], 'available'=>null, 'total'=>null, 'year'=>null, 'earned_through'=>null, 'eligible'=>true, 'virtual'=>false, 'grants'=>[]];
        if ($rule['kind'] === 'earned') {
            if ($c) { $x['available'] = (string)($t === 'Vacation Leave' ? $c['vacation'] : $c['sick']); $x['earned_through'] = $c['earned_through'] ?? null; }
        } elseif ($rule['kind'] === 'yearly') {
            $x['year'] = $year;
            $x['eligible'] = $rule['eligible'] !== 'solo_parent' || wf_solo_parent_on($c, $today);
            $row = null; foreach ($rows as $r) if ($r['type'] === $t && ($r['scope'] ?? '') === 'annual' && (string)$r['reference'] === $year) { $row = $r; break; }
            $default = WF_YEARLY_DAYS[$t];
            if ($row) { $b = wf_units((string)$row['balance']); $x['available'] = wf_decimal($b); $x['total'] = wf_decimal(max($b, $default)); $x['eligible'] = true; $x['grants'] = [['id'=>(string)$row['id'], 'reference'=>$year, 'balance'=>wf_decimal($b)]]; }
            elseif ($c && $x['eligible']) { $x['available'] = wf_decimal($default); $x['total'] = wf_decimal($default); $x['virtual'] = true; }
        } else {
            $sum = 0; $any = false;
            foreach ($rows as $r) if ($r['type'] === $t && ($r['scope'] ?? '') !== 'annual' && wf_grant_current($r, $today) && wf_units((string)$r['balance']) > 0) {
                $any = true; $sum += wf_units((string)$r['balance']);
                $x['grants'][] = ['id'=>(string)$r['id'], 'reference'=>(string)($r['reference'] ?? ''), 'balance'=>wf_decimal(wf_units((string)$r['balance']))];
            }
            if ($any) $x['available'] = wf_decimal($sum);
        }
        $out[] = $x;
    }
    return $out;
}
/** One page of an employee's leave card for one leave type, newest first (50 lines a page). */
function wf_ledger_page(string $emp, string $type, int $page): array {
    if (!in_array($type, array_merge(array_column(WF_LEAVE_RULES, 'type'), ['Others']), true)) og_fail('Choose a listed leave type.');
    $page = max(1, min(10000, $page)); $size = 50;
    $total = (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_credit_ledger WHERE employee_id=? AND leave_type=?', [$emp, $type])['n'] ?? 0);
    $rows = wf_all('SELECT l.id, l.event, l.days, l.balance_after, l.period, l.reference, l.request_id, l.note, l.created_at, a.full_name AS actor_name, r.kind AS r_kind, r.created_at AS r_created
        FROM dbo.portal_credit_ledger l LEFT JOIN dbo.portal_employees a ON a.id=l.actor_id LEFT JOIN dbo.portal_requests r ON r.id=l.request_id
        WHERE l.employee_id=? AND l.leave_type=? ORDER BY l.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', [$emp, $type, ($page - 1) * $size, $size]);
    return ['type'=>$type, 'total'=>$total, 'page'=>$page, 'page_size'=>$size, 'rows'=>array_map(fn($l) => [
        'id'=>(int)$l['id'], 'at'=>(string)$l['created_at'], 'event'=>(string)$l['event'], 'days'=>(string)$l['days'], 'balance'=>(string)$l['balance_after'],
        'period'=>$l['period'] !== null ? (string)$l['period'] : null, 'reference'=>(string)($l['reference'] ?? ''), 'note'=>(string)$l['note'],
        'by'=>$l['actor_name'] !== null ? (string)$l['actor_name'] : 'Automatic',
        'request_ref'=>$l['request_id'] !== null && $l['r_kind'] !== null ? wf_ref(['kind'=>$l['r_kind'], 'created_at'=>$l['r_created'], 'id'=>$l['request_id']]) : null], $rows)];
}

/* ------------------------------------------------------------------------------------------------ v4.1.0 yearly credits and their lapse */
const WF_IN_FLIGHT = ['submitted', 'pending_approval', 'cancel_pending'];
/**
 * Last years' yearly rows that still hold days lapse (set to 0, one 'lapsed' line each) — except a year for which the employee still has a
 * leave request in flight (it may still be charged to that year's days; it lapses once the request is decided). Inside a transaction.
 */
function wf_lapse_expired(string $emp, ?string $actor, string $today): void {
    $c = wf_credit_get($emp, true); if (!$c) return;
    $year = substr($today, 0, 4); $rows = wf_decode($c['additional_credits'] ?? null); $due = [];
    foreach ($rows as $i => $r) if (($r['scope'] ?? '') === 'annual' && (string)$r['reference'] < $year && wf_units((string)$r['balance']) > 0) $due[] = $i;
    if (!$due) return;
    $busy = [];
    foreach (wf_all("SELECT date_from FROM dbo.portal_requests WHERE employee_id=? AND kind='leave' AND status IN ('submitted','pending_approval','cancel_pending')", [$emp]) as $q) $busy[substr((string)$q['date_from'], 0, 4)] = true;
    wf_ledger_opening($c, $actor);
    $changed = false;
    foreach ($due as $i) {
        $r = $rows[$i]; if (isset($busy[(string)$r['reference']])) continue;
        $b = wf_units((string)$r['balance']); $rows[$i]['balance'] = wf_decimal(0); $changed = true;
        wf_ledger_add($emp, wf_ledger_type($r), (string)$r['id'], 'lapsed', -$b, 0, ['reference'=>(string)$r['reference'], 'actor'=>$actor,
            'note'=>'Unused '.($r['type'] === 'Others' ? (string)$r['name'] : (string)$r['type']).' of '.$r['reference'].' lapsed on 31 December']);
    }
    // version only: a waiting certification can charge rows of its own request's year, and that year is held back above (not cert_version)
    if ($changed) wf_exec('UPDATE dbo.portal_credits SET additional_credits=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE employee_id=?', [wf_json($rows), $emp]);
}
/** After a leave request stops being in flight (decided, withdrawn, cancelled): the lapse it was holding back happens now. */
function wf_leave_settled(array $r, ?string $actor): void {
    if ((string)$r['kind'] !== 'leave' || in_array((string)$r['status'], WF_IN_FLIGHT, true)) return;
    wf_lapse_expired((string)$r['employee_id'], $actor, wf_today());
}
/** Adds the missing yearly rows of year $y (all four types, or only $types) for this employee, each as a 'yearly' line; returns the rows. */
function wf_year_add(string $emp, array $c, array $rows, string $y, ?array $types = null): array {
    foreach (WF_YEARLY_DAYS as $t => $days) {
        if ($types !== null && !in_array($t, $types, true)) continue;
        if ($t === 'Solo Parent Leave' && !wf_solo_parent_on($c, $y.'-01-01')) continue;
        if (wf_year_row($rows, $t, $y)) continue;   // HR already entered this year's row
        $id = wf_uuid();
        $rows[] = ['id'=>$id, 'type'=>$t, 'name'=>$t, 'scope'=>'annual', 'reference'=>$y, 'valid_from'=>$y.'-01-01', 'valid_to'=>$y.'-12-31', 'balance'=>wf_decimal($days)];
        wf_ledger_add($emp, $t, $id, 'yearly', $days, $days, ['period'=>$y, 'reference'=>$y, 'note'=>'Yearly credit for '.$y]);
    }
    return $rows;
}
/** One employee's yearly credits for $year (only the missing ones), after the lapse of earlier years. Inside a transaction. */
function wf_year_open_one(string $emp, int $year, string $today): void {
    $c = wf_credit_get($emp, true);
    if (!$c || (int)$c['deleted'] || (int)($c['year_opened'] ?? 0) >= $year) return;
    wf_ledger_opening($c, null);
    wf_lapse_expired($emp, null, $today);
    $c = wf_credit_get($emp, true);
    $rows = wf_year_add($emp, $c, wf_decode($c['additional_credits'] ?? null), (string)$year);
    wf_exec('UPDATE dbo.portal_credits SET additional_credits=?, year_opened=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE employee_id=?', [wf_json($rows), $year, $emp]);
}
/**
 * Before HR certifies a request that uses a yearly leave type whose credit for the request's year is not posted yet (this year or later):
 * post that credit now, so it can be charged. Inside the certification transaction; returns the (re-read, locked) credit row.
 */
function wf_year_ensure(array $c, array $p): array {
    $y = substr((string)($p['date_from'] ?? ''), 0, 4); $types = array_values(array_intersect($p['leave_types'] ?? [], array_keys(WF_YEARLY_DAYS)));
    if (!$types || $y < substr(wf_today(), 0, 4)) return $c;
    $emp = (string)$c['employee_id']; $rows = wf_decode($c['additional_credits'] ?? null); $before = count($rows);
    $missing = array_filter($types, fn($t) => !wf_year_row($rows, $t, $y) && ($t !== 'Solo Parent Leave' || wf_solo_parent_on($c, $y.'-01-01')));
    if (!$missing) return $c;
    wf_ledger_opening($c, null);
    $rows = wf_year_add($emp, $c, $rows, $y, array_values($missing));
    if (count($rows) !== $before) wf_exec('UPDATE dbo.portal_credits SET additional_credits=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE employee_id=?', [wf_json($rows), $emp]);
    return wf_credit_get($emp, true);
}
function wf_year_remaining(int $year): int {
    return (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.deleted=0 AND e.is_active=1 AND (c.year_opened IS NULL OR c.year_opened<?)', [$year])['n'] ?? 0);
}
/** Where this year's yearly credits are (read only): ['year', 'done', 'remaining']. */
function wf_year_status(string $today): array {
    $year = (int)substr($today, 0, 4);
    // first = the first year of v4.1.0: its yearly credits were posted at full value for everyone (HR corrects anyone who used some already)
    $first = !wf_one("SELECT TOP (1) period FROM dbo.portal_credit_periods WHERE kind='yearly' AND period<?", [(string)$year]);
    $p = wf_one("SELECT done_at FROM dbo.portal_credit_periods WHERE kind='yearly' AND period=?", [(string)$year]);
    if ($p && $p['done_at'] !== null) return ['year'=>$year, 'done'=>true, 'remaining'=>0, 'first'=>$first];
    return ['year'=>$year, 'done'=>false, 'remaining'=>wf_year_remaining($year), 'first'=>$first];
}
/**
 * Posts this year's yearly credits for up to $limit more employees (automatic: called when Leave is opened; no scheduled task).
 * Once per employee per year (year_opened, and the unique ledger index for each yearly line); the year is marked done when nobody is left.
 */
function wf_year_open_batch(int $limit = 100, ?string $today = null): array {
    $today ??= wf_today(); $year = (int)substr($today, 0, 4); $period = (string)$year; $limit = max(1, min(500, $limit));
    $p = wf_one("SELECT done_at FROM dbo.portal_credit_periods WHERE kind='yearly' AND period=?", [$period]);
    if ($p && $p['done_at'] !== null) return ['year'=>$year, 'done'=>true, 'processed'=>0, 'remaining'=>0];
    if (!$p) { try { wf_exec("INSERT dbo.portal_credit_periods(kind, period) VALUES ('yearly', ?)", [$period]); } catch (OgError $e) { if (!wf_is_duplicate()) throw $e; } }
    $processed = wf_tx(function () use ($limit, $year, $today) {
        $ids = wf_all('SELECT TOP ('.$limit.') c.employee_id FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id
            WHERE c.deleted=0 AND e.is_active=1 AND (c.year_opened IS NULL OR c.year_opened<?) ORDER BY c.employee_id', [$year]);
        foreach ($ids as $r) wf_year_open_one((string)$r['employee_id'], $year, $today);
        if ($ids) wf_audit('system', 'credits', 'year:'.$year, 'yearly', null, ['employees'=>count($ids)]);
        return count($ids);
    });
    $remaining = wf_year_remaining($year);
    if ($remaining === 0) wf_exec("UPDATE dbo.portal_credit_periods SET done_at=SYSUTCDATETIME(), employees=(SELECT COUNT(*) FROM dbo.portal_credits WHERE deleted=0 AND year_opened>=?) WHERE kind='yearly' AND period=? AND done_at IS NULL", [$year, $period]);
    return ['year'=>$year, 'done'=>$remaining === 0, 'processed'=>$processed, 'remaining'=>$remaining];
}

/* ------------------------------------------------------------------------------------------------ v4.1.0 monthly posting (+1.25 VL / +1.25 SL, by HR) */
const WF_POST_BATCH = 200;
/** "2.5" from 2500 thousandths (no trailing zeros), for notes. */
function wf_days_text(int $units): string { $t = rtrim(rtrim(wf_decimal($units), '0'), '.'); return $t === '' ? '0' : $t; }
/** The month HR posts next: the month after the oldest "earned through" of the active balances, once that month has ended; null when nothing is due. */
function wf_due_period(string $today): ?string {
    $r = wf_one('SELECT MIN(c.earned_through) AS m FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.deleted=0 AND e.is_active=1 AND c.earned_through IS NOT NULL');
    $m = trim((string)($r['m'] ?? '')); if ($m === '') return null;
    $next = wf_month_add($m, 1);
    return $next <= wf_last_ended_month($today) ? $next : null;
}
function wf_post_check(array $actor, mixed $period, string $today): string {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can post leave credits.', 403);
    $period = wf_month($period, 'month to post'); $due = wf_due_period($today);
    if ($period !== $due) og_fail(wf_month_label($period).' is not the month to post. '.($due !== null ? 'Post '.wf_month_label($due).' first.' : 'Nothing is due until the current month ends.'), 409);
    return $period;
}
function wf_post_due_count(string $period): int {
    return (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.deleted=0 AND e.is_active=1 AND c.earned_through IS NOT NULL AND c.earned_through<?', [$period])['n'] ?? 0);
}
function wf_post_posted_count(string $period): int {
    return (int)(wf_one("SELECT COUNT(*) AS n FROM dbo.portal_credit_ledger WHERE period=? AND event='earned' AND leave_type='Vacation Leave'", [$period])['n'] ?? 0);
}
/** The preview of a month's posting: who is due (20 a page, searchable by name or office), with the balances before. HR only. */
function wf_post_preview(array $actor, string $period, string $q, int $page, ?string $today = null): array {
    $today ??= wf_today(); $period = wf_post_check($actor, $period, $today);
    $q = trim($q); if (mb_strlen($q) > 60) og_fail('Search with fewer characters.');
    $page = max(1, min(10000, $page)); $size = 20;
    $where = 'c.deleted=0 AND e.is_active=1 AND c.earned_through IS NOT NULL AND c.earned_through<?'; $p = [$period];
    if ($q !== '') { $where .= ' AND (e.full_name LIKE ? OR e.office_ab LIKE ?)'; $p[] = og_like($q); $p[] = og_like($q); }
    $total = (int)(wf_one("SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE $where", $p)['n'] ?? 0);
    $rows = wf_all("SELECT c.employee_id, e.full_name, e.office_ab, c.vacation, c.sick, c.earned_through, x.lwop_half, x.minutes, xb.full_name AS exception_by
        FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id
        LEFT JOIN dbo.portal_credit_post_exceptions x ON x.period=? AND x.employee_id=c.employee_id LEFT JOIN dbo.portal_employees xb ON xb.id=x.entered_by
        WHERE $where ORDER BY e.full_name, c.employee_id OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge([$period], $p, [($page - 1) * $size, $size]));
    $missing = (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.deleted=0 AND e.is_active=1 AND c.earned_through IS NULL')['n'] ?? 0);
    return ['period'=>$period, 'label'=>wf_month_label($period), 'due_total'=>wf_post_due_count($period), 'posted_total'=>wf_post_posted_count($period), 'missing_month'=>$missing,
        'matches'=>$total, 'page'=>$page, 'page_size'=>$size, 'rows'=>array_map(fn($r) => ['employee_id'=>(string)$r['employee_id'], 'name'=>(string)$r['full_name'], 'office'=>(string)$r['office_ab'],
            'vacation'=>(string)$r['vacation'], 'sick'=>(string)$r['sick'], 'earned_through'=>(string)$r['earned_through'], 'self'=>(string)$r['employee_id'] === (string)$actor['id'],
            'lwop_days'=>$r['lwop_half'] !== null ? wf_days_text((int)$r['lwop_half'] * 500) : '', 'minutes'=>$r['minutes'] !== null ? (int)$r['minutes'] : null,
            'exception_by'=>$r['exception_by'] !== null ? (string)$r['exception_by'] : null], $rows)];
}
/** The exceptions HR typed for this month, validated: [employee_id => ['half'=>half days without pay, 'minutes'=>…]] (at most 200 at a time; a wrong figure names the employee). */
function wf_post_adjustments(array $actor, mixed $list): array {
    if ($list === null) $list = [];
    if (!is_array($list) || !array_is_list($list)) og_fail('Check the exceptions.');
    if (count($list) > 200) og_fail('Save at most 200 exceptions at a time.');
    $out = []; $who = function (string $id): string { $e = wf_one('SELECT full_name FROM dbo.portal_employees WHERE id=?', [$id]); return $e ? (string)$e['full_name'] : $id; };
    foreach ($list as $a) {
        if (!is_array($a)) og_fail('Check the exceptions.');
        $id = wf_text($a, 'employee_id', 80, true, 'the employee');
        if ($id === (string)$actor['id']) og_fail('You cannot enter exceptions for your own leave credits. Another HR Manager or HR staff member must enter them.', 403);
        if (isset($out[$id])) og_fail('An employee was listed twice in the exceptions.');
        $lw = $a['lwop_days'] ?? '0'; if (is_int($lw) || is_float($lw)) $lw = (string)$lw; $lw = is_string($lw) ? trim($lw) : '';
        if ($lw === '') $lw = '0';
        if (!preg_match('/^\d{1,2}(?:\.\d{1,3})?$/', $lw)) og_fail('Check the days without pay of '.$who($id).': 0 to 30, in half days.');
        $u = wf_units($lw); if ($u % 500 !== 0 || $u > 30000) og_fail('Check the days without pay of '.$who($id).': 0 to 30, in half days.');
        $m = $a['minutes'] ?? 0; if (is_string($m)) $m = trim($m) === '' ? 0 : (preg_match('/^\d{1,4}$/', trim($m)) ? (int)trim($m) : -1);
        if (!is_int($m) || $m < 0 || $m > 9999) og_fail('Check the tardiness or undertime minutes of '.$who($id).': 0 to 9,999.');
        $out[$id] = ['half'=>intdiv($u, 500), 'minutes'=>$m];
    }
    return $out;
}
/**
 * HR enters (or changes) exceptions for the month due — days without pay and tardiness minutes — before it is posted. Kept on the server
 * (dbo.portal_credit_post_exceptions), so another HR officer can post them and an interrupted posting keeps them. Only for employees still
 * due this month: one already posted is refused by name (their figures are corrected in the balance dialog instead). A 0 / 0 entry clears one.
 */
function wf_post_exceptions_save(array $actor, array $d, ?string $today = null): array {
    $today ??= wf_today(); $period = wf_post_check($actor, $d['period'] ?? '', $today);
    $adj = wf_post_adjustments($actor, $d['exceptions'] ?? []);
    if (!$adj) return ['period'=>$period, 'saved'=>0];
    $aid = (string)$actor['id'];
    return wf_tx(function () use ($adj, $period, $aid) {
        $late = []; $unknown = false;
        foreach (array_keys($adj) as $id) {
            $c = wf_one('SELECT c.earned_through, e.full_name FROM dbo.portal_credits c WITH (UPDLOCK, HOLDLOCK) JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.employee_id=? AND c.deleted=0 AND e.is_active=1', [(string)$id]);
            if (!$c || $c['earned_through'] === null) { $unknown = true; continue; }
            if (trim((string)$c['earned_through']) >= $period) $late[] = (string)$c['full_name'];
        }
        if ($unknown) og_fail('An exception names someone who is not due for '.wf_month_label($period).'. Reload the list.', 409);
        if ($late) og_fail(wf_month_label($period).' is already posted for '.implode(', ', array_slice($late, 0, 10)).(count($late) > 10 ? ' and '.(count($late) - 10).' more' : '').'. Correct their figures in the balance dialog instead.', 409);
        foreach ($adj as $id => $a) {
            $n = wf_exec_n('UPDATE dbo.portal_credit_post_exceptions SET lwop_half=?, minutes=?, entered_by=?, entered_at=SYSUTCDATETIME() WHERE period=? AND employee_id=?', [$a['half'], $a['minutes'], $aid, $period, (string)$id]);
            if ($n === 0) wf_exec('INSERT dbo.portal_credit_post_exceptions(period, employee_id, lwop_half, minutes, entered_by) VALUES (?,?,?,?,?)', [$period, (string)$id, $a['half'], $a['minutes'], $aid]);
        }
        wf_audit($aid, 'credits', 'post:'.$period, 'exceptions', null, ['employees'=>count($adj)]);
        return ['period'=>$period, 'saved'=>count($adj)];
    });
}
/** One employee's month: +earned VL and SL (Table III), then tardiness from VL (Table IV, never below zero). Inside the batch transaction. */
function wf_post_one(string $emp, string $period, ?array $adj, ?string $actorId): bool {   // v5.5.0: $actorId null = the automatic monthly run
    $c = wf_credit_get($emp, true);
    if (!$c || (int)$c['deleted'] || ($c['earned_through'] ?? null) === null || trim((string)$c['earned_through']) >= $period) return false;
    if (wf_one("SELECT TOP (1) id FROM dbo.portal_credit_ledger WHERE employee_id=? AND event='earned' AND period=?", [$emp, $period])) {   // already on the card (the month was moved back outside PGR-WORKSPACE): never twice
        wf_exec('UPDATE dbo.portal_credits SET earned_through=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE employee_id=?', [$period, $emp]);
        return false;
    }
    wf_ledger_opening($c, $actorId);
    $half = $adj['half'] ?? 0; $minutes = $adj['minutes'] ?? 0; $earned = wf_lwop_earned($half); $label = wf_month_label($period);
    $vl = wf_units((string)$c['vacation']) + $earned; $sl = wf_units((string)$c['sick']) + $earned;
    $note = $label.($half ? ', '.wf_days_text($half * 500).' days without pay' : '');
    wf_ledger_add($emp, 'Vacation Leave', null, 'earned', $earned, $vl, ['period'=>$period, 'note'=>$note, 'actor'=>$actorId]);
    wf_ledger_add($emp, 'Sick Leave', null, 'earned', $earned, $sl, ['period'=>$period, 'note'=>$note, 'actor'=>$actorId]);
    if ($minutes > 0) {
        $t = wf_minutes_days($minutes); $take = min($t, $vl); $vl -= $take;
        $n = $minutes.' minutes of tardiness/undertime in '.$label.($take < $t ? '; not covered: '.wf_decimal($t - $take).' day (salary deduction)' : '');
        wf_ledger_add($emp, 'Vacation Leave', null, 'tardiness', -$take, $vl, ['period'=>$period, 'note'=>$n, 'actor'=>$actorId]);
    }
    if ($vl > 9999999999 || $sl > 9999999999) og_fail('A balance would exceed the supported figure.', 409);
    wf_exec('UPDATE dbo.portal_credits SET vacation=?, sick=?, earned_through=?, version=version+1, updated_at=SYSUTCDATETIME() WHERE employee_id=?', [wf_decimal($vl), wf_decimal($sl), $period, $emp]);
    return true;
}
/**
 * Posts the due month for the next 200 employees (HR presses "Post"; the page repeats the call until nothing remains). The month must be the
 * one due; each employee's stored exception (wf_post_exceptions_save) is applied as they are reached. Each employee is posted once
 * (earned_through, unique ledger index).
 */
function wf_post_run(array $actor, array $d, ?string $today = null): array {
    $today ??= wf_today(); $period = wf_post_check($actor, $d['period'] ?? '', $today);
    return wf_post_batch($period, (string)$actor['id']);
}
/** v5.5.0: posts one batch (200 employees) of the month $period; $actorId null = the automatic monthly run (leave card: "Automatic"). */
function wf_post_batch(string $period, ?string $actorId): array {
    if (!wf_one("SELECT period FROM dbo.portal_credit_periods WHERE kind='monthly' AND period=?", [$period])) {
        try { wf_exec("INSERT dbo.portal_credit_periods(kind, period, started_by) VALUES ('monthly', ?, ?)", [$period, $actorId]); } catch (OgError $e) { if (!wf_is_duplicate()) throw $e; }
    }
    $posted = wf_tx(function () use ($period, $actorId) {
        $n = 0; $x = 0;
        foreach (wf_all('SELECT TOP ('.WF_POST_BATCH.') c.employee_id, x.lwop_half, x.minutes FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id
            LEFT JOIN dbo.portal_credit_post_exceptions x ON x.period=? AND x.employee_id=c.employee_id
            WHERE c.deleted=0 AND e.is_active=1 AND c.earned_through IS NOT NULL AND c.earned_through<? ORDER BY c.employee_id', [$period, $period]) as $r) {
            $adj = $r['lwop_half'] !== null ? ['half'=>(int)$r['lwop_half'], 'minutes'=>(int)$r['minutes']] : null;
            if (wf_post_one((string)$r['employee_id'], $period, $adj, $actorId)) { $n++; if ($adj && ($adj['half'] || $adj['minutes'])) $x++; }
        }
        if ($n) wf_audit($actorId ?? 'system', 'credits', 'post:'.$period, 'monthly', null, ['employees'=>$n, 'exceptions'=>$x, 'automatic'=>$actorId === null]);
        return $n;
    });
    $remaining = wf_post_due_count($period);
    if ($remaining === 0) wf_exec("UPDATE dbo.portal_credit_periods SET done_at=SYSUTCDATETIME(), employees=? WHERE kind='monthly' AND period=? AND done_at IS NULL", [wf_post_posted_count($period), $period]);
    return ['period'=>$period, 'label'=>wf_month_label($period), 'posted'=>$posted, 'remaining'=>$remaining, 'done'=>$remaining === 0];
}
/**
 * v5.5.0: the monthly +1.25 Vacation / +1.25 Sick Leave is posted AUTOMATICALLY - for every month that has ended, oldest first, for every
 * active balance whose "earned through" month is behind (catching up several months when needed). HR's exceptions entered before a month is
 * posted (days without pay, tardiness) are applied; later corrections are made in the balance dialog. Then this year's yearly credits
 * (and the lapse of last year's). Called by notify/cron.php every 5 minutes and when Leave or Leave Credits is opened. Each month is posted
 * once per employee (earned_through, the locked credit row and the unique ledger index), so overlapping runs are safe.
 */
function wf_post_auto(?string $today = null, int $maxBatches = 30): array {
    $today ??= wf_today(); $months = []; $posted = 0;
    for ($i = 0; $i < $maxBatches; $i++) {
        $period = wf_due_period($today);
        if ($period === null) break;
        $r = wf_post_batch($period, null);
        $posted += $r['posted'];
        if (!in_array($period, $months, true)) $months[] = $period;
        if ($r['posted'] === 0 && !$r['done'] && wf_due_period($today) === $period) break;   // nothing moved: never loop on the same month
    }
    $year = wf_year_open_batch(500, $today);
    return ['posted'=>$posted, 'months'=>$months, 'year'=>$year];
}
/** v5.5.0: active employees with no leave balance yet (HR only), 20 a page; usp_Leave_NoBalanceList (database/082). */
function wf_no_balance_list(array $actor, string $q, int $page): array {
    if (!wf_can_manage_credits($actor)) og_fail('Only the HR Manager or HR staff assigned in Administration can see this list.', 403);
    $q = trim($q); if (mb_strlen($q) > 60) og_fail('Search with fewer characters.');
    $page = max(1, min(10000, $page));
    $rows = wf_all('EXEC dbo.usp_Leave_NoBalanceList @Q=?, @Page=?, @PageSize=?', [$q, $page, 20]);
    return ['total'=>(int)($rows[0]['total'] ?? 0), 'page'=>$page, 'page_size'=>20,
        'rows'=>array_map(fn($r) => ['employee_id'=>(string)$r['employee_id'], 'name'=>(string)$r['full_name'], 'office'=>(string)$r['office_ab'], 'position'=>(string)($r['position'] ?? '')], $rows)];
}
/** For HR's banner: the month due and an interrupted posting (a started month that still has employees due). */
function wf_post_status(string $today): array {
    $due = wf_due_period($today); $partial = null;
    if ($due !== null && wf_one("SELECT period FROM dbo.portal_credit_periods WHERE kind='monthly' AND period=? AND done_at IS NULL", [$due])) {
        $posted = wf_post_posted_count($due); $partial = ['period'=>$due, 'posted'=>$posted, 'total'=>$posted + wf_post_due_count($due)];
    }
    $missing = (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id=c.employee_id WHERE c.deleted=0 AND e.is_active=1 AND c.earned_through IS NULL')['n'] ?? 0);
    return ['due'=>$due, 'due_label'=>$due !== null ? wf_month_label($due) : null, 'partial'=>$partial, 'missing'=>$missing];
}
