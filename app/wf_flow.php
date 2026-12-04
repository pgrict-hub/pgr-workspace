<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — Leave and Travel: the entry points the endpoints call (save, submit, recall, cancel, decide, lists,
 * queues, detail). Every function takes the request KIND of the endpoint it was called from ('leave' or 'travel'): a request of
 * the other kind is "not found" here, so the module switch of one kind can never be used to reach the other.
 *
 * STATES  draft → submitted (first step) → pending_approval (later steps) → approved | declined | returned (to the applicant)
 *         approved → cancel_pending (Governor reviews) → cancelled | approved again       draft/returned/in flight → cancelled
 *         in flight → draft ("withdraw to edit")        Every change of state is one history line: who, when, from, to, remarks.
 * Every submission is a NEW revision and starts the sequence again at its first step: no earlier approval, certification
 * or budget result is ever carried over to edited content.
 */
/*
 * v4.14.0 - (1) one approval covers the next steps the same person also holds (e.g. the Governor deciding at the Department Head step of
 * an Office of the Governor request; the Budget Officer at the Department Head step of a Budget Office trip, with the budget check
 * filled in): each step is still recorded as its own history line. (2) Travel "Someone else": one employee of any office travels; the
 * request goes to that employee's office and Department Head and shows in that employee's own list. (3) The approvers of an office
 * (database/074) see the requests waiting at its Department Head step.
 */
require_once __DIR__.'/wf_leave.php';
require_once __DIR__.'/wf_travel.php';
require_once __DIR__.'/wf_files.php';

const WF_GROUPS = ['all'=>null, 'draft'=>['draft'], 'active'=>['submitted', 'pending_approval', 'cancel_pending'], 'approved'=>['approved'], 'returned'=>['returned'], 'closed'=>['declined', 'cancelled']];
const WF_ACTION_LABELS = ['save'=>'Saved', 'submit'=>'Submitted', 'certify'=>'Certified by HR and forwarded', 'recommend'=>'Recommended for approval', 'not_recommend'=>'Recommended for disapproval',
    'approve'=>'Approved', 'budget'=>'Budget checked and approved', 'insufficient'=>'Insufficient funds', 'decline'=>'Disapproved', 'return'=>'Returned for correction', 'back_to_hr'=>'Sent back to HR to certify again',
    'recall'=>'Withdrawn by the applicant to edit', 'cancel'=>'Cancelled', 'request_cancel'=>'Cancellation requested', 'withdraw_cancel'=>'Cancellation request withdrawn',
    'approve_cancel'=>'Cancellation approved', 'decline_cancel'=>'Cancellation declined', 'approve_together'=>'Approved together', 'request_removal'=>'Removal of a traveller requested', 'approve_removal'=>'Removal of a traveller approved', 'decline_removal'=>'Removal of a traveller declined', 'attach_file'=>'Attachment added', 'remove_file'=>'Attachment removed', 'reassign'=>'Assigned approver refreshed'];

function wf_kind_check(array $r, string $kind): void { if ((string)$r['kind'] !== $kind) og_fail('Request not found.', 404); }
/** The request the applicant owns (locked for change), in the kind of this endpoint. 404 for anyone else. */
function wf_own_request(array $actor, string $kind, int $id, bool $lock = true): array {
    $r = wf_request($id, $lock);
    if ((string)$r['employee_id'] !== (string)$actor['id'] || (string)$r['kind'] !== $kind) og_fail('Request not found.', 404);
    return $r;
}

/* ------------------------------------------------------------------------------------------------ save / submit */
function wf_save(array $actor, string $kind, array $d): array {
    if (!in_array($kind, ['leave', 'travel'], true)) og_fail('Choose Leave or Travel.');
    return wf_tx(function () use ($actor, $kind, $d) {
        $id = (int)($d['id'] ?? 0);
        $old = $id > 0 ? wf_own_request($actor, $kind, $id) : null;
        if ($old) {
            if (!in_array((string)$old['status'], ['draft', 'returned'], true) || wf_stage_of($old) === 'legacy_review') og_fail('Only a draft or a returned request can be edited. Withdraw it first to edit it.', 409);
            wf_check_version($old, $d);
        }
        $submit = wf_flag($d, 'submit');
        $p = $kind === 'leave' ? wf_leave_payload($actor, $d, $submit) : wf_travel_payload($actor, $d, $submit, $old);
        $office = $kind === 'travel' && !empty($p['for_other']) && (string)($p['route_office'] ?? '') !== '' ? (string)$p['route_office'] : (string)$actor['office_ab'];   // v4.14.0: Someone else = the traveller's office
        if ($old) {
            $n = wf_exec_n('UPDATE dbo.portal_requests SET date_from=?, date_to=?, office_ab=?, payload=?, certification=NULL, revision=revision+?, version=version+1, updated_at=SYSUTCDATETIME() WHERE id=? AND version=?',
                [$p['date_from'], $p['date_to'], $office, wf_json($p), $submit ? 0 : 1, $id, (int)$old['version']]);   // a submission is itself the next revision: never count it twice
            if ($n !== 1) og_fail('This request changed. Reload it and try again.', 409);
        } else {
            $key = wf_text($d, 'client_key', 36, true, 'the submission key');
            if (!preg_match('/^[a-f0-9-]{36}$/i', $key)) og_fail('Invalid submission key. Reload this form.');
            $dup = wf_one('SELECT id FROM dbo.portal_requests WITH (UPDLOCK, HOLDLOCK) WHERE employee_id=? AND client_key=?', [(string)$actor['id'], $key]);
            if ($dup) return wf_request((int)$dup['id']);   // the same form sent twice (double click, retry): one request
            $row = wf_one('INSERT dbo.portal_requests(employee_id, client_key, kind, office_ab, status, flow_version, date_from, date_to, payload) OUTPUT INSERTED.id VALUES (?,?,?,?,?,?,?,?,?)',
                [(string)$actor['id'], $key, $kind, $office, 'draft', 2, $p['date_from'], $p['date_to'], wf_json($p)]);
            $id = (int)$row['id'];
        }
        $r = wf_request($id);
        wf_log($actor, $r, 'save');
        return $submit ? wf_submit_locked($actor, $r, $d) : $r;
    });
}
/** Starts the sequence for a saved draft / returned request: every step must be fillable, the dates free, the signature available. */
function wf_submit_locked(array $actor, array $r, array $d): array {
    $kind = (string)$r['kind'];
    $travellers = $kind === 'travel' ? array_column((array)(wf_decode((string)$r['payload'])['travellers'] ?? []), 'employee_id') : [];   // v4.3.0: travellers never decide (D6)
    $problems = wf_route_problems($kind, ['office_ab'=>(string)$r['office_ab']] + $actor, $travellers);   // v4.14.0: the request's own office (Someone else: the traveller's)
    if ($problems) og_fail(implode(' ', array_unique($problems)), 409);
    if ($kind === 'leave') {
        wf_one('SELECT id FROM dbo.portal_employees WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [(string)$actor['id']]);   // two drafts of one person submitted at once take turns, so the second sees the first
        $o = wf_leave_overlap((string)$actor['id'], substr((string)$r['date_from'], 0, 10), substr((string)$r['date_to'], 0, 10), (int)$r['id']);
        if ($o) og_fail('You already have leave request #'.(int)$o['id'].' ('.str_replace('_', ' ', (string)$o['status']).') that covers some of these dates. Cancel or change it first.', 409);
    }
    $sig = wf_signature_for($actor, $d);
    $payload = wf_decode((string)$r['payload']);
    unset($payload['budget'], $payload['wf'], $payload['recommendation'], $payload['head']);
    if ($kind === 'travel') {   // v4.3.0: the travellers become rows (a submit replaces the list); overlapping trips are noted, never blocking
        wf_group_rows_write($r, $payload);
        $payload['warnings'] = array_merge(wf_overlap_lines(wf_travel_overlaps(array_column(wf_travellers_of($r), 'employee_id'), substr((string)$r['date_from'], 0, 10), substr((string)$r['date_to'], 0, 10), (int)$r['id'])),
            array_values((array)($payload['itinerary']['warnings'] ?? [])));   // v4.8.0: daily travel expenses above the rate (never blocking)
    }
    if ($kind === 'leave') {   // v4.1.0: the CSC filing rules this application does not meet — kept for HR, never blocking
        $files = (int)(wf_one("SELECT COUNT(*) AS n FROM dbo.portal_files WHERE request_id=? AND deleted=0 AND kind='support' AND is_complete=1", [(int)$r['id']])['n'] ?? 0);
        $payload['warnings'] = wf_leave_warnings($payload, wf_credit_get((string)$actor['id']), $files, wf_today());
    }
    $first = wf_chain($kind)[0];
    $r2 = wf_apply($actor, $r, ['status'=>'submitted', 'stage'=>$first, 'action'=>'submit', 'certification'=>null, 'payload'=>$payload, 'head_id'=>wf_head_id_for($r, $first), 'revision_bump'=>true, 'submitted_at'=>true],
        '', $sig, (string)$actor['position']);
    wf_notify_stage($actor, $r2, $first);
    return $r2;
}
function wf_event(string $kind, bool $forAction): string { return ($kind === 'leave' ? 'lv_' : 'tr_').($forAction ? 'for_action' : 'update'); }
function wf_notify_stage(array $actor, array $r, string $stage): void {
    $people = wf_stage_people($r, $stage);
    wf_notify((string)$r['kind'], wf_event((string)$r['kind'], true), $people, (int)$r['id'], (int)$r['revision'], 'wfa:'.$r['kind'].':'.$r['id'].':'.$r['version'], (int)($actor['og_user_id'] ?? 0) ?: null);
}
function wf_notify_owner(array $actor, array $r): void {
    wf_notify((string)$r['kind'], wf_event((string)$r['kind'], false), [(string)$r['employee_id']], (int)$r['id'], (int)$r['revision'], 'wfu:'.$r['kind'].':'.$r['id'].':'.$r['version'], (int)($actor['og_user_id'] ?? 0) ?: null);
}

/* ------------------------------------------------------------------------------------------------ the applicant's own changes of state */
/** Takes an in-flight request back to a draft so it can be edited; every approval, certification and budget result of it is void. */
function wf_recall(array $actor, string $kind, array $d): array {
    return wf_tx(function () use ($actor, $kind, $d) {
        $r = wf_own_request($actor, $kind, (int)($d['id'] ?? 0)); wf_check_version($r, $d);
        if (!in_array((string)$r['status'], ['submitted', 'pending_approval'], true)) og_fail('Only a request that is waiting for a decision can be withdrawn to edit.', 409);
        $remarks = wf_text($d, 'remarks', 1500, true, 'the reason for withdrawing');
        $payload = wf_decode((string)$r['payload']); unset($payload['budget'], $payload['wf'], $payload['recommendation'], $payload['head']);
        $r2 = wf_apply($actor, $r, ['status'=>'draft', 'stage'=>null, 'action'=>'recall', 'certification'=>null, 'payload'=>$payload, 'head_id'=>null, 'revision_bump'=>true], $remarks);
        wf_leave_settled($r2, (string)$actor['id']);   // v4.1.0: a lapse this request was holding back
        return $r2;
    });
}
/** Cancels a draft / returned / waiting request (terminal), or asks for the cancellation of an approved one (the Governor decides). */
function wf_cancel(array $actor, string $kind, array $d): array {
    return wf_tx(function () use ($actor, $kind, $d) {
        $r = wf_own_request($actor, $kind, (int)($d['id'] ?? 0)); wf_check_version($r, $d);
        $remarks = wf_text($d, 'remarks', 1500, true, 'the reason for cancelling');
        $st = (string)$r['status'];
        if (in_array($st, ['draft', 'returned', 'submitted', 'pending_approval'], true)) {
            $r2 = wf_apply($actor, $r, ['status'=>'cancelled', 'stage'=>null, 'action'=>'cancel', 'certification'=>false, 'head_id'=>null], $remarks);
            wf_leave_settled($r2, (string)$actor['id']);
            return $r2;
        }
        if ($st !== 'approved') og_fail('This request cannot be cancelled now.', 409);
        if (wf_one('SELECT TOP (1) request_id FROM dbo.portal_dmts_links WHERE request_id=?', [(int)$r['id']])) og_fail('This trip has a reimbursement filed in the Tracking System. Resolve the claim first, then ask for the cancellation.', 409);
        if (!wf_role_holders('governor', wf_request_people($r))) og_fail('No Governor other than you is assigned to decide this cancellation. Ask an administrator to assign one.', 409);
        $r2 = wf_apply($actor, $r, ['status'=>'cancel_pending', 'stage'=>'governor', 'action'=>'request_cancel', 'certification'=>false, 'head_id'=>null], $remarks);
        wf_notify_stage($actor, $r2, 'governor');
        return $r2;
    });
}
function wf_withdraw_cancel(array $actor, string $kind, array $d): array {
    return wf_tx(function () use ($actor, $kind, $d) {
        $r = wf_own_request($actor, $kind, (int)($d['id'] ?? 0)); wf_check_version($r, $d);
        if ((string)$r['status'] !== 'cancel_pending') og_fail('There is no cancellation request to withdraw.', 409);
        $p = wf_decode((string)$r['payload']); unset($p['removal']);   // v4.3.0: also a removal of a traveller
        $r2 = wf_apply($actor, $r, ['status'=>'approved', 'stage'=>null, 'action'=>'withdraw_cancel', 'certification'=>false, 'payload'=>$p, 'head_id'=>null], wf_text($d, 'remarks', 1500, false));
        wf_leave_settled($r2, (string)$actor['id']);
        return $r2;
    });
}

/* ------------------------------------------------------------------------------------------------ decisions */
function wf_decide(array $actor, string $kind, array $d): array {
    return wf_tx(function () use ($actor, $kind, $d) {
        if ($kind === 'travel') wf_lock_order_first((int)($d['id'] ?? 0));   // v4.3.0 (final review I5): the order before the request
        $r = wf_request((int)($d['id'] ?? 0), true);
        wf_kind_check($r, $kind);
        if (!wf_can_view($actor, $r)) og_fail('Request not found.', 404);
        wf_check_version($r, $d);
        $decision = wf_text($d, 'decision', 30, true, 'the decision');
        $stage = wf_decision_gate($actor, $r, $decision);
        $res = $kind === 'leave' ? wf_leave_decide($actor, $r, $stage, $decision, $d) : wf_travel_decide($actor, $r, $stage, $decision, $d);
        $r2 = wf_apply($actor, $r, $res['o'], $res['remarks'], $res['signature'], $res['designation']);
        // v4.14.0: the same person also holds the next step: one approval covers it too, each step still its own history line
        if (in_array($decision, ['approve', 'certify'], true)) {
            for ($guard = 0; $guard < 3; $guard++) {
                $next = (string)($r2['stage'] ?? '');
                if (!in_array((string)$r2['status'], ['submitted', 'pending_approval'], true) || $next === '' || $next === $stage) break;
                if (!wf_merge_allowed($actor, $r2, $next, $d)) break;
                $d2 = ['decision'=>'approve', 'version'=>(int)$r2['version']] + $d;
                $stage = wf_decision_gate($actor, $r2, 'approve');
                $res = $kind === 'leave' ? wf_leave_decide($actor, $r2, $stage, 'approve', $d2) : wf_travel_decide($actor, $r2, $stage, 'approve', $d2);
                $r2 = wf_apply($actor, $r2, $res['o'], $res['remarks'], $res['signature'], $res['designation']);
            }
        }
        $to = (string)($r2['stage'] ?? '');
        if (in_array((string)$r2['status'], ['submitted', 'pending_approval', 'cancel_pending'], true) && $to !== '' && $to !== $stage) wf_notify_stage($actor, $r2, $to);
        elseif (!in_array((string)$r2['status'], ['submitted', 'pending_approval', 'cancel_pending'], true)) wf_notify_owner($actor, $r2);
        wf_leave_settled($r2, (string)$actor['id']);   // v4.1.0: a decided leave releases the lapse of its year's unused yearly days
        return $r2;
    });
}

/* ------------------------------------------------------------------------------------------------ what the page may offer (the server still checks every action) */
function wf_can_flags(array $actor, array $r): array {
    $mine = (string)$r['employee_id'] === (string)$actor['id']; $st = (string)$r['status']; $kind = (string)$r['kind']; $legacy = wf_stage_of($r) === 'legacy_review';
    $can = ['edit'=>false, 'submit'=>false, 'recall'=>false, 'cancel'=>false, 'withdraw_cancel'=>false, 'remove_traveller'=>false, 'attach'=>false, 'decisions'=>[], 'blocked'=>[], 'print'=>true, 'print_final'=>false, 'route_problems'=>[], 'merge_next'=>[]];
    if ($mine) {
        $can['edit'] = $can['submit'] = $can['attach'] = in_array($st, ['draft', 'returned'], true) && !$legacy;
        $can['recall'] = in_array($st, ['submitted', 'pending_approval'], true);
        $can['cancel'] = in_array($st, ['draft', 'returned', 'submitted', 'pending_approval', 'approved'], true) && !($st === 'approved' && wf_one('SELECT TOP (1) request_id FROM dbo.portal_dmts_links WHERE request_id=?', [(int)$r['id']]));
        $can['withdraw_cancel'] = $st === 'cancel_pending';
        // v4.3.0: an approved request for several employees can lose a traveller (the Governor step decides)
        $can['remove_traveller'] = $kind === 'travel' && $st === 'approved' && (wf_decode((string)$r['payload'])['travel_mode'] ?? 'self') === 'group' && empty(wf_decode((string)$r['payload'])['for_other']) && !wf_one('SELECT TOP (1) request_id FROM dbo.portal_dmts_links WHERE request_id=?', [(int)$r['id']]);
        if ($can['submit']) $can['route_problems'] = wf_route_problems($kind, ['office_ab'=>(string)$r['office_ab']] + $actor);
    } elseif ((int)$r['flow_version'] === 2 && !$legacy && in_array($st, ['submitted', 'pending_approval', 'cancel_pending'], true)) {
        $stage = $st === 'cancel_pending' ? 'governor' : wf_stage_of($r);
        if (wf_stage_actor_problem($actor, $r, $stage) === '') {
            $can['decisions'] = $st === 'cancel_pending' ? ['approve_cancel', 'decline_cancel'] : (WF_DECISIONS[$kind][$stage] ?? []);
            if ($kind === 'leave' && $stage === 'governor' && $st !== 'cancel_pending') {
                $why = wf_leave_cert_problem($r);
                if ($why !== '') { $can['blocked']['approve'] = $why; $can['decisions'] = array_values(array_diff($can['decisions'], ['approve'])); }
            }
            if ($st !== 'cancel_pending') $can['merge_next'] = wf_merge_steps($actor, $r, $stage);   // v4.14.0: the next steps this person also holds
        }
    }
    $can['print_final'] = $st === 'approved' && ($kind === 'leave' || (($o = wf_travel_order_of((int)$r['id'])) && $o['status'] === 'issued'));
    return $can;
}

/* ------------------------------------------------------------------------------------------------ detail */
function wf_detail(array $actor, string $kind, int $id, ?array $user = null): array {
    $r = wf_view_request($actor, $id);
    wf_kind_check($r, $kind);
    $mine = (string)$r['employee_id'] === (string)$actor['id'];
    $owner = wf_one('SELECT id, full_name, office_ab, position, department FROM dbo.portal_employees WHERE id=?', [(string)$r['employee_id']]);
    [$app, $filedBy] = wf_applicant_parts(wf_decode((string)$r['payload']));   // v4.14.1: Someone else - the traveller is the applicant, the owner filed it
    if ($filedBy !== null) $owner = ['full_name'=>(string)($app['full_name'] ?? ''), 'office_ab'=>(string)($app['office_ab'] ?? ''), 'position'=>(string)($app['position'] ?? ''), 'department'=>(string)($app['department'] ?? '')];
    $filer = $filedBy !== null ? wf_one('SELECT full_name, position, office_ab FROM dbo.portal_employees WHERE id=?', [(string)$r['employee_id']]) : null;
    $actions = array_map(fn($a) => ['id'=>(int)$a['id'], 'revision'=>(int)$a['revision'], 'action'=>$a['action'], 'label'=>WF_ACTION_LABELS[$a['action']] ?? ucfirst(str_replace('_', ' ', (string)$a['action'])),
        'actor'=>$a['actor_name'], 'designation'=>$a['designation'], 'remarks'=>$a['remarks'], 'at'=>$a['created_at'], 'from_status'=>$a['from_status'], 'to_status'=>$a['to_status'], 'to_stage'=>$a['to_stage'],
        'signature'=>$a['signature_id'] ? 'image' : null], wf_history((int)$r['id']));
    $files = wf_all('SELECT id, kind, file_name, mime, byte_size, created_at FROM dbo.portal_files WHERE request_id=? AND deleted=0 AND is_complete=1 ORDER BY created_at, id', [(int)$r['id']]);
    $can = wf_can_flags($actor, $r);
    $out = ['id'=>(int)$r['id'], 'kind'=>$kind, 'ref'=>wf_ref($r), 'status'=>$r['status'], 'stage'=>wf_stage_of($r), 'status_label'=>wf_status_label($r), 'waiting_for'=>wf_waiting_for($r),
        'revision'=>(int)$r['revision'], 'version'=>(int)$r['version'], 'flow_version'=>(int)$r['flow_version'], 'legacy'=>wf_stage_of($r) === 'legacy_review', 'mine'=>$mine,
        'owner'=>$owner ? ['name'=>$owner['full_name'], 'office'=>$owner['office_ab'], 'position'=>$owner['position'], 'department'=>$owner['department']] : null,
        'filed_by'=>$filer ? ['name'=>$filer['full_name'], 'position'=>$filer['position'], 'office'=>$filer['office_ab']] : null,
        'date_from'=>substr((string)$r['date_from'], 0, 10), 'date_to'=>substr((string)$r['date_to'], 0, 10), 'payload'=>wf_decode((string)$r['payload']), 'certification'=>wf_decode((string)($r['certification'] ?? '')),
        'created_at'=>$r['created_at'], 'updated_at'=>$r['updated_at'], 'submitted_at'=>$r['submitted_at'] ?? null, 'actions'=>$actions, 'files'=>array_map(fn($f) => $f + ['can_remove'=>$can['attach'] && $mine], $files), 'can'=>$can,
        'link'=>wf_one('SELECT tracking_number, created_at FROM dbo.portal_dmts_links WHERE request_id=?', [(int)$r['id']])];
    if ($kind === 'leave') {
        // the balance is the applicant's and HR's; approvers see the certification printed on the request
        if ($mine || wf_can_manage_credits($actor)) $out['credits'] = wf_credit_public(wf_credit_get((string)$r['employee_id']));
        $out['can_manage_credits'] = wf_can_manage_credits($actor);
        $at = wf_stage_of($r);
        if ($at === 'hr' && in_array('certify', $can['decisions'], true)) { $out['credits'] = wf_credit_public(wf_credit_get((string)$r['employee_id'])); $out['credit_types'] = WF_ADDITIONAL_LEAVE_CREDITS; }
    } else {
        // v4.3.0: who travels (removed travellers shown as removed)
        $out['travel_mode'] = (string)($out['payload']['travel_mode'] ?? 'self');
        $out['request_office'] = (string)$r['office_ab'];   // v4.14.0: the office whose Department Head decides (Someone else: the traveller's)
        $out['travellers'] = array_map(fn($t) => ['employee_id'=>$t['employee_id'], 'name'=>$t['full_name'], 'position'=>$t['position'], 'department'=>$t['department'], 'removed_at'=>$t['removed_at']], wf_travellers_of($r, true));
        $out['is_traveller'] = !$mine && wf_is_traveller((string)$actor['id'], (int)$r['id']);
        $byId = array_column($out['travellers'], 'name', 'employee_id');   // final review I1: who a pending removal takes off
        $out['removal'] = array_values(array_map(fn($e) => ['employee_id'=>(string)$e, 'name'=>(string)($byId[(string)$e] ?? $e)], (array)($out['payload']['removal'] ?? [])));
        $all = wf_orders_of_request((int)$r['id']); $out['orders'] = [];   // every order of this request, oldest first; a voided one names its replacement
        foreach ($all as $i => $x) $out['orders'][] = ['printed_no'=>(string)(($x['printed_no'] ?? '') ?: $x['order_no']), 'status'=>(string)$x['status'], 'issued_on'=>wf_decode((string)$x['snapshot'])['issued_on'] ?? substr((string)$x['issued_at'], 0, 10),
            'void_reason'=>$x['void_reason'], 'replaced_by'=>(string)$x['status'] === 'voided' && isset($all[$i + 1]) ? (string)(($all[$i + 1]['printed_no'] ?? '') ?: $all[$i + 1]['order_no']) : null];
        $out['budget_reviews'] = array_map(fn($b) => ['revision'=>(int)$b['revision'], 'result'=>$b['result'], 'fund_source'=>$b['fund_source'], 'reference'=>$b['budget_reference'], 'requested'=>(string)$b['requested_amount'],
            'available'=>$b['available_balance'] === null ? null : (string)$b['available_balance'], 'remarks'=>$b['remarks'], 'by'=>$b['reviewer_name'], 'designation'=>$b['designation'], 'at'=>$b['reviewed_at']],
            wf_all('SELECT * FROM dbo.portal_budget_reviews WHERE request_id=? ORDER BY id', [(int)$r['id']]));
        $o = wf_travel_order_of((int)$r['id']);
        $out['order'] = $o ? ['order_no'=>$o['order_no'], 'status'=>$o['status'], 'issued_at'=>$o['issued_at'], 'signature_state'=>$o['signature_state'], 'voided_at'=>$o['voided_at'], 'void_reason'=>$o['void_reason'],
            // v4.1.1: the printed number MM-NNN (empty for orders issued before), the issue date, whether the saved PDF is digitally signed
            'printed_no'=>$o['printed_no'] ?? null, 'number_label'=>wf_to_show_no($o, (string)(($o['printed_no'] ?? '') ?: $o['order_no'])), 'custom_no'=>trim((string)($o['printed_no_custom'] ?? '')), 'auto_no'=>(string)(($o['printed_no'] ?? '') ?: $o['order_no']), 'issued_on'=>wf_decode((string)$o['snapshot'])['issued_on'] ?? substr((string)$o['issued_at'], 0, 10),
            'pdf_signed'=>($f = wf_one('SELECT signed FROM dbo.portal_travel_order_files WHERE order_id=?', [(int)$o['id']])) ? (int)$f['signed'] === 1 : null,
            'email'=>null, 'can_send'=>false,
            'people'=>count(wf_to_order_travellers(wf_decode((string)$o['snapshot'])))] : null;   // final review I3: the travellers   // v4.3.0: how many people the order is emailed to (more than one: one message, BCC)
        if ($o) {   // v4.1.1: the email status; the address only for the applicant and administrators
            $em = wf_to_mail_status((int)$o['id']);
            if ($em && !$mine && !wf_to_is_admin($user)) { $em['to'] = ''; $em['detail'] = ''; }   // the mailer's message can hold the address too
            $out['order']['email'] = $em; $out['order']['can_send'] = wf_to_can_send($user, $actor, $r, $o);
        }
    }
    return $out;
}

/* ------------------------------------------------------------------------------------------------ the applicant's dashboard */
function wf_summary_line(array $r, array $p): string {
    if ((string)$r['kind'] === 'leave') {
        $types = implode(', ', array_map('strval', (array)($p['leave_types'] ?? [])));
        $days = rtrim(rtrim((string)($p['working_days'] ?? '0'), '0'), '.');
        return ($types !== '' ? $types : 'Leave').' · '.$days.' day'.($days === '1' ? '' : 's');
    }
    $to = trim((string)($p['travel_to'] ?? '')); $t = trim((string)($p['title_activity'] ?? ''));
    return ($t !== '' ? $t : 'Official travel').($to !== '' ? ' · '.$to : '');
}
/** v4.3.0: "my" requests — the ones I filed and, for Travel, the ones I travel in (never someone else's draft). [where, params] on alias r. */
function wf_mine_where(array $actor, string $kind): array {
    $me = (string)$actor['id'];
    if ($kind !== 'travel') return ['r.employee_id=? AND r.kind=?', [$me, $kind]];
    return ["(r.employee_id=? OR (r.status<>'draft' AND EXISTS (SELECT 1 FROM dbo.portal_request_travellers t WHERE t.request_id=r.id AND t.employee_id=? AND t.removed_at IS NULL))) AND r.kind=?", [$me, $me, $kind]];
}
function wf_counts(array $actor, string $kind): array {
    $c = ['draft'=>0, 'active'=>0, 'approved'=>0, 'returned'=>0, 'closed'=>0, 'all'=>0];
    [$w, $wp] = wf_mine_where($actor, $kind);
    foreach (wf_all("SELECT r.status, COUNT(*) AS n FROM dbo.portal_requests r WHERE $w GROUP BY r.status", $wp) as $row) {
        foreach (WF_GROUPS as $g => $list) if ($list !== null && in_array($row['status'], $list, true)) $c[$g] += (int)$row['n'];
        $c['all'] += (int)$row['n'];
    }
    return $c;
}
function wf_list_mine(array $actor, string $kind, array $d): array {
    $group = (string)($d['group'] ?? 'all'); if (!array_key_exists($group, WF_GROUPS)) og_fail('Choose a valid list.');
    [$where, $params] = wf_mine_where($actor, $kind);   // v4.3.0: includes the trips I travel in
    if (WF_GROUPS[$group] !== null) { $where .= ' AND r.status IN ('.implode(',', array_fill(0, count(WF_GROUPS[$group]), '?')).')'; array_push($params, ...WF_GROUPS[$group]); }
    $q = trim((string)($d['q'] ?? ''));
    if ($q !== '') {
        if (mb_strlen($q) > 60) og_fail('Search with fewer characters.');
        if (ctype_digit($q)) { $where .= ' AND r.id=?'; $params[] = (int)$q; } else { $where .= ' AND r.payload LIKE ?'; $params[] = og_like($q); }
    }
    $page = max(1, min(10000, (int)($d['page'] ?? 1))); $size = 15;
    $total = (int)(wf_one("SELECT COUNT(*) AS n FROM dbo.portal_requests r WHERE $where", $params)['n'] ?? 0);
    $rows = wf_all("SELECT r.* FROM dbo.portal_requests r WHERE $where ORDER BY r.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($params, [($page - 1) * $size, $size]));
    $notes = []; $tc = [];
    if ($rows) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        if ($kind === 'travel') foreach (wf_all('SELECT request_id, COUNT(*) AS n FROM dbo.portal_request_travellers WHERE removed_at IS NULL AND request_id IN ('.implode(',', array_fill(0, count($ids), '?')).') GROUP BY request_id', $ids) as $x) $tc[(int)$x['request_id']] = (int)$x['n'];
        foreach (wf_all("SELECT request_id, action, actor_name, designation, remarks, id FROM dbo.portal_actions WHERE request_id IN (".implode(',', array_fill(0, count($ids), '?')).") AND action IN ('return','decline','insufficient','approve_cancel','decline_cancel') ORDER BY id", $ids) as $a)
            $notes[(int)$a['request_id']] = ['by'=>$a['actor_name'], 'designation'=>$a['designation'], 'remarks'=>$a['remarks'], 'action'=>$a['action']];
    }
    $out = [];
    foreach ($rows as $r) {
        $p = wf_decode((string)$r['payload']);
        $out[] = ['id'=>(int)$r['id'], 'ref'=>wf_ref($r), 'status'=>$r['status'], 'stage'=>wf_stage_of($r), 'status_label'=>wf_status_label($r), 'waiting_for'=>wf_waiting_for($r), 'legacy'=>wf_stage_of($r) === 'legacy_review',
            'date_from'=>substr((string)$r['date_from'], 0, 10), 'date_to'=>substr((string)$r['date_to'], 0, 10), 'summary'=>wf_summary_line($r, $p), 'updated_at'=>$r['updated_at'], 'version'=>(int)$r['version'],
            'note'=>in_array((string)$r['status'], ['returned', 'declined'], true) ? ($notes[(int)$r['id']] ?? null) : null,
            'travellers'=>$tc[(int)$r['id']] ?? 1, 'mine'=>(string)$r['employee_id'] === (string)$actor['id']];   // v4.3.0
    }
    return ['rows'=>$out, 'total'=>$total, 'page'=>$page, 'page_size'=>$size, 'counts'=>wf_counts($actor, $kind)];
}

/* ------------------------------------------------------------------------------------------------ the approver's queue */
/** Requests waiting for THIS person right now, of one kind (oldest first). The same rule that wf_decision_gate enforces on every action. */
function wf_queue(array $actor, string $kind): array {
    $me = (string)$actor['id']; $rows = [];
    $roleStages = [];
    foreach (wf_chain($kind) as $stage) if ($stage !== 'head' && wf_has_role($me, WF_STAGE_ROLE[$stage])) $roleStages[] = $stage;
    $base = "SELECT r.id, r.kind, r.employee_id, r.office_ab, r.status, r.stage, r.flow_version, r.date_from, r.date_to, r.payload, r.revision, r.version, r.created_at, r.updated_at, r.submitted_at, e.full_name AS applicant
        FROM dbo.portal_requests r JOIN dbo.portal_employees e ON e.id=r.employee_id WHERE r.kind=? AND r.flow_version=2 AND r.employee_id<>?";
    if ($roleStages) {
        $marks = implode(',', array_fill(0, count($roleStages), '?'));
        $notMine = $kind === 'travel' ? ' AND NOT EXISTS (SELECT 1 FROM dbo.portal_request_travellers t WHERE t.request_id=r.id AND t.employee_id=? AND t.removed_at IS NULL)' : '';   // v4.3.0 (D6)
        $np = $kind === 'travel' ? [$me] : [];
        $rows = array_merge($rows, wf_all($base." AND r.status IN ('submitted','pending_approval') AND r.stage IN ($marks)$notMine ORDER BY r.id", array_merge([$kind, $me], $roleStages, $np)));
        if (in_array('governor', $roleStages, true)) $rows = array_merge($rows, wf_all($base." AND r.status='cancel_pending' AND r.stage='governor'$notMine ORDER BY r.id", array_merge([$kind, $me], $np)));
    }
    $offices = wf_head_offices_of($me, $kind);   // v4.14.0: as the head, the old alternate or an approver of the office
    if ($offices) {
        $marks = implode(',', array_fill(0, count($offices), '?'));
        $cand = wf_all($base." AND r.status IN ('submitted','pending_approval') AND r.stage='head' AND UPPER(r.office_ab) IN ($marks) ORDER BY r.id", array_merge([$kind, $me], $offices));
        $heads = []; $apv = []; foreach ($offices as $o) { $heads[$o] = wf_head_row($o, $kind); $apv[$o] = wf_head_approvers($o, $kind); }
        foreach ($cand as $r) {
            $o = strtoupper(trim((string)$r['office_ab'])); $pick = wf_pick_head($heads[$o] ?? null, $o, $kind, wf_request_people($r), $apv[$o] ?? []);
            if ($pick['ok'] && wf_head_person($pick, $me)) $rows[] = $r;
        }
    }
    $seen = []; $out = []; $tc = [];
    if ($kind === 'travel' && $rows) {   // v4.3.0: the travellers of each request
        $qids = array_values(array_unique(array_map(fn($r) => (int)$r['id'], $rows)));
        foreach (wf_all('SELECT request_id, COUNT(*) AS n FROM dbo.portal_request_travellers WHERE removed_at IS NULL AND request_id IN ('.implode(',', array_fill(0, count($qids), '?')).') GROUP BY request_id', $qids) as $x) $tc[(int)$x['request_id']] = (int)$x['n'];
    }
    foreach ($rows as $r) {
        if (isset($seen[$r['id']])) continue; $seen[$r['id']] = true;
        $p = wf_decode((string)$r['payload']);
        $atGov = $kind === 'travel' && $r['status'] === 'pending_approval' && wf_stage_of($r) === 'governor';   // v4.3.0: the Governor step can approve the same trip together
        [$qa, $qf] = wf_applicant_parts($p);   // v4.14.1: Someone else - the traveller is the applicant
        $out[] = ['id'=>(int)$r['id'], 'kind'=>$kind, 'ref'=>wf_ref($r), 'applicant'=>$qf !== null ? (string)($qa['full_name'] ?? $r['applicant']) : $r['applicant'], 'filed_by'=>$qf !== null ? (string)$r['applicant'] : null, 'office'=>$r['office_ab'], 'status'=>$r['status'], 'stage'=>wf_stage_of($r),
            'step'=>$r['status'] === 'cancel_pending' ? (!empty($p['removal']) ? 'Removal of a traveller: '.implode(', ', array_map(fn($e) => (string)(wf_one('SELECT full_name FROM dbo.portal_request_travellers WHERE request_id=? AND employee_id=?', [(int)$r['id'], (string)$e])['full_name'] ?? $e), (array)$p['removal'])) : 'Cancellation review') : (WF_STAGE_LABEL[wf_stage_of($r)] ?? ''), 'summary'=>wf_summary_line($r, $p),
            'date_from'=>substr((string)$r['date_from'], 0, 10), 'date_to'=>substr((string)$r['date_to'], 0, 10), 'since'=>$r['updated_at'], 'version'=>(int)$r['version'],
            'travellers'=>$kind === 'travel' ? ($tc[(int)$r['id']] ?? 1) : 1, 'group_key'=>$atGov ? wf_group_key($r) : '', 'group_label'=>$atGov ? wf_group_label($r) : '', 'sentence'=>$atGov ? wf_to_first_sentence($p) : ''];
    }
    usort($out, fn($a, $b) => strcmp((string)$a['since'], (string)$b['since']) ?: $a['id'] <=> $b['id']);
    return array_slice($out, 0, 300);
}
/**
 * v4.14.0: may the person who just decided also decide the request's next step in the same click? Only when they are allowed to act there
 * (wf_stage_actor_problem), and: a leave at the Governor step needs HR's certification in order (as always); a travel request at the Budget
 * step needs the budget check, so only when the page sent it ($d merge_budget, with the fund and the balance the PBO step asks for).
 */
function wf_merge_allowed(array $actor, array $r, string $stage, array $d): bool {
    if (!in_array($stage, wf_chain((string)$r['kind']), true) || wf_stage_actor_problem($actor, $r, $stage) !== '') return false;
    if ((string)$r['kind'] === 'leave' && $stage === 'governor' && wf_leave_cert_problem($r) !== '') return false;
    if ((string)$r['kind'] === 'travel' && $stage === 'pbo' && !wf_flag($d, 'merge_budget')) return false;
    return true;
}
/** v4.14.0: the steps after $stage that this person also holds, in order, up to the first one they do not (what the page explains and asks for). */
function wf_merge_steps(array $actor, array $r, string $stage): array {
    $chain = wf_chain((string)$r['kind']); $i = array_search($stage, $chain, true); $out = [];
    if ($i === false) return [];
    foreach (array_slice($chain, $i + 1) as $next) {
        if (wf_stage_actor_problem($actor, ['stage'=>$next, 'status'=>'pending_approval'] + $r, $next) !== '') break;
        $out[] = $next;
    }
    return $out;
}
/** Home "Needs your action": approvals waiting for this person and their own returned requests, for the kinds their access allows. */
function wf_feed(array $user): array {
    $items = []; $counts = ['approvals'=>0, 'corrections'=>0];
    $kinds = array_values(array_filter(['leave', 'travel'], fn($k) => pgr_module_allowed($user, $k)));
    if (!$kinds) return ['items'=>[], 'counts'=>$counts];   // both modules off: nothing to look up, and no employee record is created or touched
    try {
        $actor = wf_actor($user);
        foreach ($kinds as $kind) {
            foreach (wf_queue($actor, $kind) as $q) { $counts['approvals']++; $items[] = ['type'=>'approval', 'kind'=>$kind, 'id'=>$q['id'], 'title'=>($kind === 'leave' ? 'Leave' : 'Travel').' request to decide', 'sub'=>$q['applicant'].' · '.$q['step'], 'route'=>($kind === 'leave' ? 'lv/' : 'tr/').$q['id'], 'since'=>$q['since']]; }
            foreach (wf_all("SELECT id, kind, payload, updated_at, created_at FROM dbo.portal_requests WHERE employee_id=? AND kind=? AND status='returned' ORDER BY id DESC", [(string)$actor['id'], $kind]) as $r) {
                $counts['corrections']++; $items[] = ['type'=>'correction', 'kind'=>$kind, 'id'=>(int)$r['id'], 'title'=>'Your '.($kind === 'leave' ? 'leave' : 'travel').' request was returned', 'sub'=>wf_summary_line($r, wf_decode((string)$r['payload'])), 'route'=>($kind === 'leave' ? 'lv/' : 'tr/').$r['id'], 'since'=>$r['updated_at']];
            }
        }
    } catch (OgError $e) { return ['items'=>[], 'counts'=>$counts, 'unavailable'=>$e->getMessage()]; }
    usort($items, fn($a, $b) => strcmp((string)$a['since'], (string)$b['since']));
    return ['items'=>array_slice($items, 0, 30), 'counts'=>$counts];
}
