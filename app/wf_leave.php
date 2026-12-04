<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — Leave Request (phase 5): the application, the HR certification and the decisions at each step.
 * Sequence: Employee → HR Manager → Department Head → Governor. The shared rules (who may act, locking, history) are in
 * wf_core.php; the generic entry points that call these functions are in wf_flow.php.
 */
require_once __DIR__.'/wf_credits.php';

const WF_LEAVE_TYPES = ['Vacation Leave', 'Mandatory/Forced Leave', 'Sick Leave', 'Maternity Leave', 'Paternity Leave', 'Special Privilege Leave', 'Solo Parent Leave', 'Study Leave', '10-Day VAWC Leave', 'Rehabilitation Privilege', 'Special Leave Benefits for Women', 'Special Emergency (Calamity) Leave', 'Adoption Leave', 'Others', 'Wellness Leave'];
const WF_LEAVE_DETAILS = ['within_philippines', 'abroad', 'in_hospital', 'outpatient', 'masters', 'bar_board', 'monetization', 'terminal'];

/** The application form (CSC Form 6 fields), validated. Strict on submit, lenient on a draft. */
function wf_leave_payload(array $applicant, array $d, bool $submit): array {
    $p = [];
    $p['date_from'] = wf_date($d['date_from'] ?? '', 'start date'); $p['date_to'] = wf_date($d['date_to'] ?? '', 'end date');
    if ($p['date_to'] < $p['date_from']) og_fail('The end date must be on or after the start date.');
    $p['filing_date'] = wf_today(); $p['applicant'] = wf_snapshot($applicant);
    $p['contact'] = wf_text($d, 'contact', 80);
    $p['salary'] = wf_text($d, 'salary', 30); if ($p['salary'] !== '') $p['salary'] = wf_decimal(wf_units($p['salary'], 2), 2);
    $types = $d['leave_types'] ?? [];
    if (!is_array($types) || count(array_filter($types, 'is_string')) !== count($types) || array_diff($types, WF_LEAVE_TYPES)) og_fail('Choose a listed leave type.');
    $p['leave_types'] = array_values(array_unique($types)); if ($submit && !$p['leave_types']) og_fail('Choose a leave type.');
    $details = $d['details'] ?? [];
    if (!is_array($details) || count(array_filter($details, 'is_string')) !== count($details) || array_diff($details, WF_LEAVE_DETAILS)) og_fail('Choose valid leave details.');
    $p['details'] = array_values(array_unique($details));
    foreach (['within_location', 'abroad_location', 'hospital_illness', 'outpatient_illness', 'women_illness', 'other_leave'] as $k) $p[$k] = wf_text($d, $k, 150);
    if ($submit && in_array('Others', $types, true) && $p['other_leave'] === '') og_fail('Specify the other leave type.');
    $days = wf_units($d['working_days'] ?? '0');
    $calendar = (new DateTimeImmutable($p['date_from']))->diff(new DateTimeImmutable($p['date_to']))->days + 1;
    if (($submit && $days <= 0) || $days > $calendar * 1000) og_fail('Working days must be greater than zero and within the inclusive date range.');
    $p['day_basis'] = in_array('Maternity Leave', $types, true) ? 'calendar' : 'work_schedule';
    $p['working_days'] = wf_decimal($days); $p['commutation'] = wf_flag($d, 'commutation');
    return $p;
}
/**
 * v4.1.0: the CSC filing rules this application does not meet, as plain sentences. They never block a submission (an emergency is allowed
 * by the rules); they are kept with the request and shown to HR at certification. $c = the applicant's balance (or null), $files = attachments.
 */
function wf_leave_warnings(array $p, ?array $c, int $files, string $today): array {
    $types = $p['leave_types'] ?? []; $from = (string)($p['date_from'] ?? ''); $w = [];
    if ($from === '') return $w;
    $ahead = (int)round(((new DateTimeImmutable($from))->getTimestamp() - (new DateTimeImmutable($today))->getTimestamp()) / 86400);
    $days = wf_units((string)($p['working_days'] ?? '0'));
    $has = fn(string $t) => in_array($t, $types, true);
    if ($has('Vacation Leave') && $ahead < 5) $w[] = 'Vacation Leave should be filed at least 5 days before it starts (CSC). HR decides whether to allow it.';
    if ($has('Special Privilege Leave') && $ahead < 7) $w[] = 'Special Privilege Leave should be filed at least 1 week ahead, except in emergencies.';
    if ($has('Wellness Leave') && $days > 3000) $w[] = 'Wellness Leave may be taken for at most 3 days in a row.';
    if ($has('Wellness Leave') && $ahead < 5) $w[] = 'Wellness Leave should be filed at least 5 days ahead, except in emergencies.';
    if ($has('Solo Parent Leave') && !wf_solo_parent_on($c, $from)) $w[] = 'Solo Parent Leave needs an updated Solo Parent ID on file with HR for these dates.';
    if ($has('Solo Parent Leave') && $ahead < 5) $w[] = 'Solo Parent Leave should be filed 5 days ahead when possible.';
    if ($has('Sick Leave') && $days > 5000 && $files === 0) $w[] = 'Sick Leave of more than 5 days needs a medical certificate: attach it to this request.';
    if ($has('Maternity Leave') && $ahead < 30) $w[] = 'Maternity Leave should be filed 30 days ahead whenever possible.';
    if (count($types) === 1 && $c) {   // more days than the chosen type has (for a later year: what that year will have)
        $y = substr($from, 0, 4); $day = $y > substr($today, 0, 4) ? $y.'-01-01' : $today;
        $sum = array_column(wf_credit_summary($c, $day), null, 'type'); $t = $types[0]; $x = $sum[$t] ?? null;
        if ($x && $x['available'] !== null) {
            $avail = wf_units($x['available']) + ($t === 'Sick Leave' ? wf_units((string)$c['vacation']) : 0);
            if ($days > $avail) $w[] = 'You asked for '.wf_days_text($days).' days of '.$t.' but '.wf_days_text($avail).' '.($t === 'Sick Leave' ? 'Sick and Vacation Leave days are' : 'are').' available: the extra days may be without pay.';
        }
    }
    return $w;
}
/** Another leave of the same person that already covers any of these dates (so the same days are never filed twice). */
function wf_leave_overlap(string $employeeId, string $from, string $to, int $exceptId): ?array {
    return wf_one("SELECT TOP (1) id, date_from, date_to, status FROM dbo.portal_requests WHERE employee_id=? AND kind='leave' AND id<>? AND status IN ('submitted','pending_approval','approved','cancel_pending') AND date_from<=? AND date_to>=?",
        [$employeeId, $exceptId, $to, $from]);
}

/** HR Manager's certification of the credits (port of the portal's certification, credit_policy 3, bound to the balance version). */
function wf_leave_certify(array $actor, array $r, array $d, ?string $signature): array {
    $c = wf_credit_get((string)$r['employee_id'], true);
    if (!$c) og_fail('Enter the employee’s leave-credit balance first (Leave → Leave balances). A missing balance is not treated as zero.', 409);
    $p = wf_decode((string)$r['payload']);
    $c = wf_year_ensure($c, $p);   // v4.1.0: a yearly credit of the request's year that is not posted yet is posted now, so it can be charged
    $vl = wf_units($d['vacation_deduction'] ?? ''); $sl = wf_units($d['sick_deduction'] ?? '');
    $extra = wf_certify_additional($c, $p, $d); $deducted = $vl + $sl + $extra['units'];
    $types = $p['leave_types'] ?? []; $payout = (bool)array_intersect($p['details'] ?? [], ['monetization', 'terminal']);
    if ($vl > 0 && !$payout && !array_intersect($types, ['Vacation Leave', 'Mandatory/Forced Leave', 'Sick Leave'])) og_fail('Use the matching additional leave credit for this leave type, or include Vacation Leave when applicable.');
    if ($sl > 0 && !$payout && !in_array('Sick Leave', $types, true)) og_fail('Only Sick Leave or an authorized monetization/terminal request may use Sick Leave credits.');
    if ($vl > wf_units($c['vacation']) || $sl > wf_units($c['sick'])) og_fail('The certified deduction exceeds the available balance.');
    if ($deducted > wf_units($p['working_days'])) og_fail('The combined credit deduction exceeds the requested working days.');
    $paid = wf_units($d['days_with_pay'] ?? ''); $unpaid = wf_units($d['days_without_pay'] ?? '');
    if ($paid + $unpaid !== wf_units($p['working_days'])) og_fail('Days with pay plus days without pay must equal the requested working days.');
    if ($deducted !== $paid) og_fail('Allocate every day with pay to Vacation, Sick, or a matching additional leave credit. Enter any unpaid days separately.');
    // v4.1.0: 'version' is the balance's cert_version (the monthly posting and the yearly credits only add days and keep it valid)
    return ['credit_policy'=>3, 'additional_deductions'=>$extra['rows'], 'version'=>(int)$c['cert_version'], 'as_of'=>substr((string)$c['as_of'], 0, 10), 'vacation'=>(string)$c['vacation'], 'sick'=>(string)$c['sick'],
        'vacation_deduction'=>wf_decimal($vl), 'sick_deduction'=>wf_decimal($sl), 'vacation_after'=>wf_decimal(wf_units($c['vacation']) - $vl), 'sick_after'=>wf_decimal(wf_units($c['sick']) - $sl),
        'days_with_pay'=>wf_decimal($paid), 'days_without_pay'=>wf_decimal($unpaid), 'other_action'=>wf_text($d, 'other_action', 150), 'remarks'=>wf_text($d, 'remarks', 500),
        'certifier'=>wf_snapshot($actor), 'certified_at'=>gmdate('Y-m-d H:i:s')];
}
/** Is the certification still the one the balance supports? '' when yes, else why approval is blocked (shown to the Governor with the send-back action). */
function wf_leave_cert_problem(array $r): string {
    $cert = wf_decode((string)($r['certification'] ?? ''));
    if (!$cert) return 'HR has not certified the leave credits.';
    if ((int)($cert['credit_policy'] ?? 0) !== 3) return 'HR must certify this request again using the current leave-credit form.';
    $c = wf_credit_get((string)$r['employee_id']);
    if (!$c) return 'The employee’s leave-credit record is missing. HR must restore it and certify again.';
    if ((int)($cert['version'] ?? -1) !== (int)$c['cert_version']) return 'The leave balance changed after HR certified this request. Send it back to HR to certify again.';
    return '';
}

/**
 * One decision at one step of a leave request. $stage is the request's current step (or 'cancel' for a cancellation review).
 * Returns the transition for wf_apply plus the remarks / signature / designation for the history line. Side effects that must
 * commit with the transition (credit debit or reversal) happen here, inside the caller's transaction.
 */
function wf_leave_decide(array $actor, array $r, string $stage, string $decision, array $d): array {
    $remarks = wf_text($d, 'remarks', 1500, !in_array($decision, ['certify', 'approve'], true));
    $sig = wf_signature_for($actor, $d);
    $payload = wf_decode((string)$r['payload']);
    $des = wf_actor_designation($actor, $stage === 'cancel' ? 'governor' : $stage, $r);
    $out = ['remarks'=>$remarks, 'signature'=>$sig, 'designation'=>$des];
    if ($decision === 'return')  return $out + ['o'=>['status'=>'returned', 'stage'=>null, 'action'=>'return', 'certification'=>null, 'head_id'=>null]];
    // The Department Head's "disapprove" is the recommendation of the CSC form (7.B): it goes to the Governor, who decides. Every other step ends the request.
    if ($decision === 'decline' && $stage !== 'head') return $out + ['o'=>['status'=>'declined', 'stage'=>null, 'action'=>'decline', 'head_id'=>null]];
    switch ($stage) {
        case 'hr':   // certify = the HR Manager checked the balance and forwards
            $cert = wf_leave_certify($actor, $r, $d, $sig);
            $next = (($payload['wf']['resume'] ?? '') === 'governor') ? 'governor' : 'head';
            unset($payload['wf']['resume']); if (empty($payload['wf'])) unset($payload['wf']);
            return $out + ['o'=>['status'=>'pending_approval', 'stage'=>$next, 'action'=>'certify', 'certification'=>$cert, 'payload'=>$payload, 'head_id'=>wf_head_id_for($r, $next)]];
        case 'head': // a recommendation: both a favorable and an unfavorable one go to the Governor, who decides (as on the CSC form, 7.B)
            $payload['recommendation'] = $decision === 'approve' ? 'approve' : 'disapprove';
            return $out + ['o'=>['status'=>'pending_approval', 'stage'=>'governor', 'action'=>$decision === 'approve' ? 'recommend' : 'not_recommend', 'payload'=>$payload, 'head_id'=>null]];
        case 'governor':
            if ($decision === 'back_to_hr') {
                $payload['wf'] = ['resume'=>'governor'];
                return $out + ['o'=>['status'=>'submitted', 'stage'=>'hr', 'action'=>'back_to_hr', 'certification'=>null, 'payload'=>$payload, 'head_id'=>null]];
            }
            $why = wf_leave_cert_problem($r); if ($why !== '') og_fail($why, 409);
            wf_credit_move($r, $actor, false);
            return $out + ['o'=>['status'=>'approved', 'stage'=>null, 'action'=>'approve', 'head_id'=>null]];
        case 'cancel':
            if ($decision === 'approve_cancel') { wf_credit_move($r, $actor, true); return $out + ['o'=>['status'=>'cancelled', 'stage'=>null, 'action'=>'approve_cancel', 'head_id'=>null]]; }
            return $out + ['o'=>['status'=>'approved', 'stage'=>null, 'action'=>'decline_cancel', 'head_id'=>null]];
    }
    og_fail('This decision is not available for the request’s present step.', 409);
}
/** The Department Head's id while the request waits at the head step (a reporting column; authority is re-resolved on every action). */
function wf_head_id_for(array $r, string $stage): ?string {
    if ($stage !== 'head') return null;
    $h = wf_resolve_head((string)$r['office_ab'], (string)$r['kind'], wf_request_people($r));   // v4.3.0: travellers never decide (D6)
    return $h['ok'] ? $h['head']['id'] : null;
}
