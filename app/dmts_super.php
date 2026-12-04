<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0 (phase 2) — Super User document actions across ALL offices, locations and stages, on the same
 * DMTS tables DMTS itself uses (tickets, office_documents, travel_reimbursements and their history).
 *
 *   All Offices list      dms_all_list()     view_all (+ search_all for words)
 *   Mark completed        dms_complete()     complete_all — any open document wherever it is; no receive/send is faked
 *   Delete                dms_delete()       delete_all — soft delete (rows, route and files are kept)
 *   Edit                  dms_edit()         edit_all — a numbered revision with the values before and after
 *   Create for an office  dms_create_ctx()   create_any — the person stays the creator; the office chosen is the origin
 *   Print                 dmts/slip.php      print_all (dmd_may_see(..., 'print_all'))
 *
 * Every change runs in ONE DMTS transaction together with its history row, its audit row (dbo.pgr_doc_audit) and, for
 * edits, its revision (dbo.pgr_doc_revisions). Batches are all-or-nothing: every document is locked and checked first;
 * if one cannot be changed, nothing is changed and the reasons are returned. An already completed (or already deleted)
 * document is a safe no-op, a deleted or cancelled one is never brought back.
 * Linked records: a travel reimbursement's mirror row (travel_reimbursements) changes with its ticket. Donations tickets
 * (ticket_type 'assistance', kept in step with a Donations request) are refused — they are completed, cancelled and
 * corrected through Donations. A travel claim filed from the employee portal (portal_dmts_links) is not deleted here.
 */
require_once __DIR__.'/dmts_docs.php';

const DMS_BATCH_MAX = 50;
/* The office written on a Super User route row (office_ab). It is the document's own location — never the actor's office,
   because route rows decide which offices count as "on the route" (files, slips) — or this neutral label when the document
   is floating or in transit. The actor is recorded in entered_by / entered_by_name, the remark and the audit row. */
const DMS_ROUTE_LABEL = 'SUPER USER';
const DMS_ALL_TABS = ['open'=>'Open', 'floating'=>'Floating', 'transit'=>'In transit', 'office'=>'In an office', 'aging'=>'Aging (3+ days)', 'completed'=>'Completed', 'removed'=>'Deleted / cancelled'];
const DMS_KINDS = ['ticket'=>'PR and other tickets', 'travel'=>'Travel reimbursements', 'other'=>'Other documents'];
/** Editable fields: column => [label, max length | 'amount' | 'date']. Ids, tracking numbers, creator, office, status and route never change. */
const DMS_TICKET_EDIT = ['payee'=>['Payee', 300], 'purpose'=>['Purpose', 4000], 'amount'=>['Amount', 'amount'], 'pr_no'=>['PR no.', 100], 'obr_no'=>['ObR no.', 100],
    'voucher_no'=>['DV no.', 100], 'bac_no'=>['BAC no.', 100], 'po_no'=>['PO no.', 100], 'jev_no'=>['JEV no.', 100]];
const DMS_OTHER_EDIT = ['document_type'=>['Document type', 200], 'document_number'=>['Document no.', 200], 'document_title'=>['Title', 1000], 'requested_action'=>['Requested action', 1000],
    'deadline_date'=>['Deadline', 'date'], 'contact_person'=>['Contact person', 200], 'contact_number'=>['Contact number', 100], 'description'=>['Description', 4000]];

function dms_route_office(array $r): string { $o = trim((string)($r['office'] ?? '')); return $o !== '' ? mb_substr($o, 0, 100) : DMS_ROUTE_LABEL; }
/** More than one active DMTS record carries this tracking number: an action could hit the wrong one, so it is refused. */
function dms_duplicate(string $code): bool {
    $n = dmts_one("SELECT (SELECT COUNT(*) FROM office_documents WHERE tracking_number=? AND status<>'DELETED') + (SELECT COUNT(*) FROM tickets WHERE tracking_number=? AND is_active=1) AS n", [$code, $code]);
    return (int)($n['n'] ?? 0) > 1;
}
const DMS_DUPLICATE = ' is used by more than one active DMTS record. Resolve the duplicate in DMTS first, so the right record is changed.';
function dms_has(array $ctx, string $right): bool { return in_array($right, $ctx['su'] ?? [], true); }
/** The DMTS audit tables of 041_pgr_document_rights_dmts.sql exist. */
function dms_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try { return $ok = !empty(dmts_one("SELECT CASE WHEN OBJECT_ID(N'dbo.pgr_doc_audit', N'U') IS NULL OR OBJECT_ID(N'dbo.pgr_doc_revisions', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok']); }
    catch (DmtsError) { return $ok = false; }
}
function dms_require(array $ctx, string $right, bool $writes = true): void {
    if (!dms_has($ctx, $right)) og_fail('This needs the Super User right “'.(PGR_DOC_RIGHTS[$right]['label'] ?? $right).'”.', 403);
    if ($writes && !dms_ready()) og_fail(PGR_DOC_SETUP_DMTS, 503);
}
function dms_reason(string $reason): string {
    $reason = trim(preg_replace('/\s+/u', ' ', $reason) ?? '');
    if (mb_strlen($reason) < 3) og_fail('Write the reason (it is kept with the document’s record).', 422);
    if (mb_strlen($reason) > 1000) og_fail('The reason can be up to 1,000 characters.', 422);
    return $reason;
}
function dms_codes(mixed $codes): array {
    if (is_string($codes)) $codes = preg_split('/[\s,]+/', $codes) ?: [];
    if (!is_array($codes)) og_fail('Choose the documents.', 422);
    $out = [];
    foreach ($codes as $c) { $c = is_scalar($c) ? trim((string)$c) : ''; if ($c !== '' && preg_match('/^[\w\-]{1,100}$/u', $c) && !in_array($c, $out, true)) $out[] = $c; }   // strings, never array keys (a numeric code would become an int)
    if (!$out) og_fail('Choose at least one document.', 422);
    if (count($out) > DMS_BATCH_MAX) og_fail('Choose up to '.DMS_BATCH_MAX.' documents at a time.', 422);
    return $out;
}
function dms_uuid(): string { $h = bin2hex(random_bytes(16)); return substr($h, 0, 8).'-'.substr($h, 8, 4).'-4'.substr($h, 13, 3).'-a'.substr($h, 17, 3).'-'.substr($h, 20, 12); }
/** A document by tracking number; with $withRemoved also a deleted one (active documents first — dmr_find). */
function dms_find(string $code, bool $withRemoved = false): ?array { return dmr_find($code, $withRemoved); }
/** One document row, optionally locked (UPDLOCK, HOLDLOCK) for the rest of the transaction. */
function dms_load(string $kind, int $id, bool $lock = false): array {
    $h = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $r = $kind === 'ticket'
        ? dmts_one("SELECT id, tracking_number, ticket_type, transaction_type, current_status AS status, current_office AS office, destination_office AS dest,
                ISNULL(completed, 0) AS completed, ISNULL(is_active, 1) AS is_active, payee, CAST(purpose AS nvarchar(max)) AS purpose, amount,
                pr_no, obr_no, voucher_no, bac_no, po_no, jev_no FROM tickets$h WHERE id=?", [$id])
        : dmts_one("SELECT id, tracking_number, CAST('other_document' AS nvarchar(40)) AS ticket_type, status, current_office AS office, CAST(NULL AS nvarchar(400)) AS dest,
                CASE WHEN status IN ('COMPLETE','COMPLETED') OR EXISTS (SELECT 1 FROM office_documents_history dn WHERE dn.doc_id=office_documents.id AND dn.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS completed,
                1 AS is_active, document_type, document_number, CAST(document_title AS nvarchar(max)) AS document_title, CAST(requested_action AS nvarchar(max)) AS requested_action,
                deadline_date, contact_person, contact_number, CAST(description AS nvarchar(max)) AS description FROM office_documents$h WHERE id=?", [$id]);
    if (!$r) og_fail('Document not found in DMTS.', 404);
    return $r;
}
/** floating · transit · office · completed · cancelled · deleted */
function dms_state(string $kind, array $r): string {
    $s = strtoupper(trim((string)($r['status'] ?? '')));
    if ($s === 'DELETED' || ($kind === 'ticket' && (int)($r['is_active'] ?? 1) === 0)) return 'deleted';
    if (in_array($s, ['CANCELLED', 'CANCELED'], true)) return 'cancelled';
    if (in_array($s, ['COMPLETED', 'COMPLETE'], true) || (int)($r['completed'] ?? 0) === 1) return 'completed';
    if ($s === 'FLOATING') return 'floating';
    if ($s === 'IN_TRANSIT') return 'transit';
    return 'office';
}
function dms_state_text(string $state, array $r): string {
    return match ($state) {
        'floating' => 'floating (sent with no destination)',
        'transit' => 'in transit'.(trim((string)($r['dest'] ?? '')) !== '' ? ' to '.trim((string)$r['dest']) : ''),
        'office' => 'held at '.(trim((string)($r['office'] ?? '')) !== '' ? trim((string)$r['office']) : 'an office'),
        default => $state,
    };
}
function dms_is_travel(array $r): bool { return in_array(strtolower(trim((string)($r['ticket_type'] ?? ''))), ['travel', 'travel_reimbursement', 'travel reimbursement'], true); }
/** Is this Tracking System code a travel claim filed from a Leave and Travel request? v4.6.1: asked where the engine keeps its links (PGR-WORKSPACE with the switch on); an answer that cannot be had counts as linked. */
function dms_portal_linked(string $code): bool {
    require_once __DIR__.'/wf_core.php';
    try {
        if (empty(wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_dmts_links', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'])) return false;
        return (bool)wf_one('SELECT TOP (1) 1 AS ok FROM dbo.portal_dmts_links WHERE tracking_number=?', [$code]);
    } catch (OgError | DmtsError) { return true; }   // unknown: be safe
}
/** Why a linked record stops this action ('' = it does not). */
function dms_linked_block(string $kind, array $r, string $action): string {
    $code = (string)$r['tracking_number'];
    if ($kind === 'ticket' && strtolower(trim((string)($r['ticket_type'] ?? ''))) === 'assistance')
        return $code.' belongs to a Donations request (it is kept in step with Donations). Complete, cancel or correct it through Donations and its normal route.';
    if ($kind === 'ticket' && $action === 'delete' && dms_is_travel($r) && dms_portal_linked($code))
        return $code.' is a travel reimbursement filed from the employee portal and stays linked to that request. It is not deleted here.';
    if ($action !== 'edit' && ($why = dmts_ship_guard(dmts_db(), $kind, (int)$r['id']))) return $code.': '.$why;   // v4.6.3: complete and delete wait while it is in Ship Document (an edit does not move it)
    return '';
}
/** One audit row (and DMTS's own admin_logs line, when that table exists) — inside the caller's DMTS transaction. */
function dms_audit(array $ctx, string $perm, string $action, string $kind, array $r, string $before, string $after, string $reason, array $details, ?string $batch): int {
    $row = dmts_one("INSERT INTO dbo.pgr_doc_audit (BatchId, ActorOgId, ActorDmtsId, ActorName, ActorOffice, Permission, Action, SourceKind, SourceId, TrackingNumber, OfficeBefore, StateBefore, StateAfter, Reason, Details)
        OUTPUT INSERTED.Id AS id VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)",
        [$batch, (int)($ctx['ogUserId'] ?? 0), (string)$ctx['id'], mb_substr((string)(($ctx['ogName'] ?? '') ?: $ctx['name']), 0, 300), mb_substr((string)($ctx['actorDisplay'] ?? $ctx['display']), 0, 200),
         $perm, $action, $kind, (int)$r['id'], (string)$r['tracking_number'], mb_substr((string)($r['office'] ?? ''), 0, 400), $before, $after, $reason,
         json_encode($details, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)]);
    if (!$row) throw new DmtsError('DMTS did not record the audit row.');
    if (dms_admin_logs()) dmd_exec('INSERT INTO admin_logs (admin_id, admin_name, action, target_type, target_id, details, ip_address, created_at) VALUES (?,?,?,?,?,?,?,GETDATE())',
        [$ctx['id'], $ctx['name'], 'SUPER_USER_'.$action, $kind, (string)$r['id'],
         mb_substr('PGR-WORKSPACE Super User ('.$perm.') '.(string)$r['tracking_number'].': '.$before.' → '.$after.'. Reason: '.$reason, 0, 1000), (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
    return (int)$row['id'];
}
function dms_admin_logs(): bool {
    static $ok = null;
    try { return $ok ??= !empty(dmts_one("SELECT CASE WHEN OBJECT_ID(N'dbo.admin_logs', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok']); }
    catch (DmtsError) { return $ok = false; }
}
/** Locks every document of a batch in a stable order (kind, id) and returns [code => [kind, row]] — or the list of problems. */
function dms_lock_batch(array $codes, bool $withRemoved): array {
    $found = []; $missing = []; $dups = [];
    foreach ($codes as $code) { $f = dms_find($code, $withRemoved); if ($f) $found[$code] = $f; else $missing[] = $code; }
    if ($missing) og_fail('Not found in DMTS: '.implode(', ', $missing).'. Nothing was changed.', 404);
    foreach (array_keys($found) as $code) if (dms_duplicate((string)$code)) $dups[] = (string)$code;
    if ($dups) og_fail(implode(', ', $dups).DMS_DUPLICATE.' Nothing was changed.', 409);
    uasort($found, fn($a, $b) => [$a['kind'], $a['id']] <=> [$b['kind'], $b['id']]);
    $out = [];
    foreach ($found as $code => $f) $out[(string)$code] = [$f['kind'], dms_load($f['kind'], (int)$f['id'], true)];
    return $out;
}

/* ======================================================================= Mark completed (complete_all) */

function dms_complete(array $ctx, mixed $codes, string $reason): array {
    dms_require($ctx, 'complete_all');
    $reason = dms_reason($reason);
    $codes = dms_codes($codes);
    return dmts_tx(function () use ($ctx, $codes, $reason) {
        $docs = dms_lock_batch($codes, false);
        $errors = []; $already = []; $todo = [];
        foreach ($docs as $code => [$kind, $r]) { $code = (string)$code;
            $state = dms_state($kind, $r);
            if ($state === 'completed') { $already[] = $code; continue; }
            if ($state === 'deleted' || $state === 'cancelled') { $errors[] = $code.' is '.$state.' and cannot be completed.'; continue; }
            if ($why = dms_linked_block($kind, $r, 'complete')) { $errors[] = $why; continue; }
            $mirrors = [];
            if ($kind === 'ticket' && dms_is_travel($r)) {
                if (count(dmts_all("SELECT id FROM tickets WHERE tracking_number=? AND LOWER(ticket_type) IN ('travel','travel_reimbursement','travel reimbursement')", [$code])) !== 1) { $errors[] = $code.': the travel tracking number is duplicated in DMTS.'; continue; }
                foreach (dmts_all('SELECT id, current_status, is_active FROM travel_reimbursements WITH (UPDLOCK, HOLDLOCK) WHERE tracking_number=? ORDER BY id', [$code]) as $m) {
                    if ((int)$m['is_active'] !== 1 || in_array(strtoupper((string)$m['current_status']), ['DELETED', 'CANCELLED', 'CANCELED'], true)) { $errors[] = $code.': its travel reimbursement record is inactive or cancelled.'; continue 2; }
                    $mirrors[] = (int)$m['id'];
                }
            }
            $todo[$code] = [$kind, $r, $state, $mirrors];
        }
        if ($errors) og_fail('Nothing was completed. '.implode(' ', $errors), 409);
        $batch = count($todo) > 1 ? dms_uuid() : null;
        foreach ($todo as $code => [$kind, $r, $state, $mirrors]) { $code = (string)$code;
            $text = mb_substr('Marked COMPLETED by '.(($ctx['ogName'] ?? '') ?: $ctx['name']).' (Super User — complete across all offices) while it was '.dms_state_text($state, $r).'. Reason: '.$reason, 0, 1000);
            if ($kind === 'ticket') {
                dmd_exec("UPDATE tickets SET current_status='COMPLETED', completed=1, completed_at=GETDATE(), completed_by=? WHERE id=?", [$ctx['id'], (int)$r['id']]);
                dmd_exec("UPDATE ticket_history SET out_time=GETDATE(), duration_minutes=CASE WHEN entered_at>GETDATE() THEN 0 ELSE DATEDIFF(minute,entered_at,GETDATE()) END WHERE ticket_id=? AND action='IN' AND out_time IS NULL", [(int)$r['id']]);
                dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'COMPLETE', ?, ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $ctx['name'], $text]);
                foreach ($mirrors as $mid) dmd_exec("UPDATE travel_reimbursements SET current_status='COMPLETED', updated_at=GETDATE() WHERE id=?", [$mid]);
            } else {
                dmd_exec("UPDATE office_documents SET status='COMPLETED', updated_at=GETDATE() WHERE id=?", [(int)$r['id']]);
                dmd_exec("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'COMPLETE', ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $text]);
            }
            dms_audit($ctx, 'complete_all', 'COMPLETE', $kind, $r, $state, 'completed', $reason, ['travelMirrors'=>$mirrors], $batch);
        }
        return ['done'=>array_values(array_intersect($codes, array_keys($todo))), 'already'=>array_values(array_intersect($codes, $already)), 'batch'=>$batch];   // in the order chosen
    });
}

/* ======================================================================= Delete (delete_all) — soft delete */

function dms_delete(array $ctx, mixed $codes, string $reason): array {
    dms_require($ctx, 'delete_all');
    $reason = trim($reason) === '' ? 'Deleted by a Super User' : dms_reason($reason);   // v4.18.0: a plain confirmation is enough; a reason is optional for a delete
    $codes = dms_codes($codes);
    return dmts_tx(function () use ($ctx, $codes, $reason) {
        $docs = dms_lock_batch($codes, true);
        $errors = []; $already = []; $todo = [];
        foreach ($docs as $code => [$kind, $r]) { $code = (string)$code;
            $state = dms_state($kind, $r);
            if ($state === 'deleted') { $already[] = $code; continue; }
            if ($why = dms_linked_block($kind, $r, 'delete')) { $errors[] = $why; continue; }
            $todo[$code] = [$kind, $r, $state];
        }
        if ($errors) og_fail('Nothing was deleted. '.implode(' ', $errors), 409);
        $batch = count($todo) > 1 ? dms_uuid() : null;
        foreach ($todo as $code => [$kind, $r, $state]) { $code = (string)$code;
            $text = mb_substr('Deleted by '.(($ctx['ogName'] ?? '') ?: $ctx['name']).' (Super User — delete across all offices) while it was '.dms_state_text($state, $r).'. Reason: '.$reason, 0, 1000);
            $mirrors = [];
            if ($kind === 'ticket') {
                dmd_exec("UPDATE tickets SET current_status='DELETED', is_active=0, updated_at=GETDATE() WHERE id=?", [(int)$r['id']]);
                dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'DELETE', ?, ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $ctx['name'], $text]);
                if (dms_is_travel($r)) foreach (dmts_all('SELECT id FROM travel_reimbursements WITH (UPDLOCK, HOLDLOCK) WHERE tracking_number=? AND ISNULL(is_active,1)=1', [$code]) as $m) {
                    dmd_exec("UPDATE travel_reimbursements SET current_status='DELETED', is_active=0, updated_at=GETDATE() WHERE id=?", [(int)$m['id']]); $mirrors[] = (int)$m['id']; }
            } else {
                dmd_exec("UPDATE office_documents SET status='DELETED', updated_at=GETDATE() WHERE id=?", [(int)$r['id']]);
                dmd_exec("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'DELETE', ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $text]);
            }
            dms_audit($ctx, 'delete_all', 'DELETE', $kind, $r, $state, 'deleted', $reason, ['travelMirrors'=>$mirrors, 'kept'=>'row, route and files are kept'], $batch);
        }
        return ['done'=>array_values(array_intersect($codes, array_keys($todo))), 'already'=>array_values(array_intersect($codes, $already)), 'batch'=>$batch];   // in the order chosen
    });
}

/* ======================================================================= Edit (edit_all) — numbered revisions */

function dms_fields(string $kind): array { return $kind === 'ticket' ? DMS_TICKET_EDIT : DMS_OTHER_EDIT; }
/** The editable values in a stable shape (amount as 2-decimal text, dates as YYYY-MM-DD) — what the snapshot hash is made of. */
function dms_editable(string $kind, array $r): array {
    $out = [];
    foreach (dms_fields($kind) as $k => [, $t]) {
        $v = $r[$k] ?? null;
        if ($t === 'amount') $out[$k] = $v === null || $v === '' ? '' : number_format((float)$v, 2, '.', '');
        elseif ($t === 'date') $out[$k] = $v ? substr((string)$v, 0, 10) : '';
        else $out[$k] = trim((string)($v ?? ''));
    }
    return $out;
}
function dms_snapshot(array $values): string { return hash('sha256', json_encode($values, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE)); }
function dms_edit(array $ctx, string $code, mixed $fields, string $reason, string $snapshot): array {
    dms_require($ctx, 'edit_all');
    $reason = dms_reason($reason);
    if (!is_array($fields)) og_fail('Nothing to change.', 422);
    return dmts_tx(function () use ($ctx, $code, $fields, $reason, $snapshot) {
        $f = dmr_find($code);
        if (!$f) og_fail('Document not found in DMTS (a deleted document cannot be edited).', 404);
        if (dms_duplicate((string)$code)) og_fail(trim((string)$code).DMS_DUPLICATE, 409);
        [$kind, $r] = [$f['kind'], dms_load($f['kind'], $f['id'], true)];
        if ($why = dms_linked_block($kind, $r, 'edit')) og_fail($why, 409);
        $state = dms_state($kind, $r);
        if ($state === 'deleted') og_fail('A deleted document cannot be edited.', 409);
        $before = dms_editable($kind, $r);
        if (!hash_equals(dms_snapshot($before), $snapshot)) og_fail('Someone changed this document while you were editing. Reopen it and edit again.', 409);
        $after = $before; $spec = dms_fields($kind);
        foreach ($fields as $k => $v) {
            if (!is_string($k) || !isset($spec[$k])) og_fail('“'.(is_string($k) ? mb_substr($k, 0, 40) : '?').'” cannot be edited.', 422);
            if (!is_scalar($v) && $v !== null) og_fail('Check '.$spec[$k][0].'.', 422);
            $v = trim((string)($v ?? ''));
            [$label, $t] = $spec[$k];
            if ($t === 'amount') { if ($v !== '') { $a = dmd_amount($v, false); $v = $a === null ? '' : number_format($a, 2, '.', ''); } }
            elseif ($t === 'date') { if ($v !== '' && (!preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) || !checkdate((int)substr($v, 5, 2), (int)substr($v, 8, 2), (int)substr($v, 0, 4)))) og_fail($label.' is not a valid date.', 422); }
            elseif (mb_strlen($v) > $t) og_fail($label.' can be up to '.number_format($t).' characters.', 422);
            $after[$k] = $v;
        }
        if ($kind === 'office_document' && $after['document_type'] === '') og_fail('The document type cannot be empty.', 422);
        if ($kind === 'ticket' && dms_is_travel($r) && $after['amount'] === '') og_fail('A travel reimbursement needs an amount.', 422);
        $changed = array_keys(array_filter($after, fn($v, $k) => $v !== $before[$k], ARRAY_FILTER_USE_BOTH));
        if (!$changed) og_fail('Nothing was changed.', 422);
        $sets = []; $p = [];
        foreach ($changed as $k) { $sets[] = "$k=?"; $t = $spec[$k][1]; $p[] = $after[$k] === '' ? null : ($t === 'amount' ? (float)$after[$k] : $after[$k]); }
        $table = $kind === 'ticket' ? 'tickets' : 'office_documents';
        dmd_exec("UPDATE $table SET ".implode(', ', $sets).", updated_at=GETDATE() WHERE id=?", array_merge($p, [(int)$r['id']]));
        $mirror = [];
        if ($kind === 'ticket' && dms_is_travel($r)) {   // keep the travel reimbursement record in step (payee, amount, purpose)
            $mm = []; $mp = [];
            foreach (['payee', 'amount', 'purpose'] as $k) if (in_array($k, $changed, true)) { $mm[] = "$k=?"; $mp[] = $after[$k] === '' ? null : ($k === 'amount' ? (float)$after[$k] : $after[$k]); }
            if ($mm) foreach (dmts_all('SELECT id FROM travel_reimbursements WITH (UPDLOCK, HOLDLOCK) WHERE tracking_number=?', [(string)$r['tracking_number']]) as $m) {
                dmd_exec('UPDATE travel_reimbursements SET '.implode(', ', $mm).', updated_at=GETDATE() WHERE id=?', array_merge($mp, [(int)$m['id']])); $mirror[] = (int)$m['id']; }
        }
        $rev = (int)(dmts_one('SELECT ISNULL(MAX(Revision), 0) + 1 AS n FROM dbo.pgr_doc_revisions WITH (UPDLOCK, HOLDLOCK) WHERE SourceKind=? AND SourceId=?', [$kind, (int)$r['id']])['n'] ?? 1);
        $diff = []; foreach ($changed as $k) $diff[$k] = ['label'=>$spec[$k][0], 'before'=>mb_substr($before[$k], 0, 300), 'after'=>mb_substr($after[$k], 0, 300)];
        $auditId = dms_audit($ctx, 'edit_all', 'EDIT', $kind, $r, $state, $state, $reason, ['revision'=>$rev, 'changed'=>$diff, 'travelMirrors'=>$mirror, 'finalized'=>$state === 'completed'], null);
        dmd_exec('INSERT INTO dbo.pgr_doc_revisions (SourceKind, SourceId, TrackingNumber, Revision, BeforeJson, AfterJson, ActorOgId, ActorName, Reason, AuditId) VALUES (?,?,?,?,?,?,?,?,?,?)',
            [$kind, (int)$r['id'], (string)$r['tracking_number'], $rev, json_encode($before, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), json_encode($after, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE),
             (int)($ctx['ogUserId'] ?? 0), mb_substr((string)(($ctx['ogName'] ?? '') ?: $ctx['name']), 0, 300), $reason, $auditId]);
        $text = mb_substr('Corrected by '.(($ctx['ogName'] ?? '') ?: $ctx['name']).' (Super User — edit across all offices), revision '.$rev.': '.implode(', ', array_map(fn($k) => $spec[$k][0], $changed)).'. Reason: '.$reason, 0, 1000);
        if ($kind === 'ticket') dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'REMARK', ?, ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $ctx['name'], $text]);
        else dmd_exec("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'REMARK', ?, ?, GETDATE())", [(int)$r['id'], dms_route_office($r), $ctx['id'], $text]);
        return ['code'=>(string)$r['tracking_number'], 'revision'=>$rev, 'changed'=>array_map(fn($k) => $spec[$k][0], $changed)];
    });
}
/** The numbered revisions of a document (newest first) — for people with view_all. */
function dms_revisions(string $kind, int $id): array {
    if (!dms_ready()) return [];
    return array_map(fn($r) => ['revision'=>(int)$r['Revision'], 'by'=>(string)$r['ActorName'], 'reason'=>(string)$r['Reason'], 'at'=>substr((string)$r['CreatedAt'], 0, 19),
        'before'=>json_decode((string)$r['BeforeJson'], true) ?: [], 'after'=>json_decode((string)$r['AfterJson'], true) ?: []],
        dmts_all('SELECT TOP (50) Revision, ActorName, Reason, CreatedAt, BeforeJson, AfterJson FROM dbo.pgr_doc_revisions WHERE SourceKind=? AND SourceId=? ORDER BY Revision DESC', [$kind, $id]));
}

/* ======================================================================= Create for another office (create_any) */

/**
 * The context to create a document for $target ('AB' main office or 'sub:AB'). The person stays the creator
 * (created_by, entered_by, names); only the originating office changes. '' or the person's own office = their own context.
 */
function dms_create_ctx(array $ctx, string $target): array {
    $target = trim($target);
    if ($target === '') return $ctx;
    $sub = str_starts_with($target, 'sub:');
    $ab = strtoupper(trim($sub ? substr($target, 4) : $target));
    if ($ab === '' || !preg_match('/^[A-Z0-9_&().\-]{1,60}$/', $ab)) og_fail('Choose a valid office.', 422);
    if ($sub === (bool)$ctx['isSub'] && strcasecmp($ab, (string)$ctx['office']) === 0) return $ctx;   // own office: the normal rules
    dms_require($ctx, 'create_any');
    if (($ctx['suOffices'] ?? null) !== null && !in_array($ab, $ctx['suOffices'], true)) og_fail('You may create documents for '.implode(', ', $ctx['suOffices']).' only.', 403);
    $offices = dmr_offices($ctx);
    $known = array_map(fn($o) => strtoupper((string)$o['ab']), $sub ? $offices['sub'] : $offices['main']);
    if (!in_array($ab, $known, true)) og_fail('That office is not in the office list.', 422);
    return array_merge($ctx, ['office'=>$ab, 'display'=>$sub ? $ab.' (Sub Office)' : $ab, 'mainAb'=>$ab, 'isSub'=>$sub, 'createdFor'=>true, 'actorDisplay'=>$ctx['display']]);
}
/** Runs inside the create transaction: a route note naming the real creator, and the audit row. */
function dms_created_for(array $ctx, array $made): void {
    $note = mb_substr('Created by '.(($ctx['ogName'] ?? '') ?: $ctx['name']).' of '.($ctx['actorDisplay'] ?? '').' for '.$ctx['display'].' (Super User — create for an authorized office).', 0, 1000);
    if ($made['kind'] === 'ticket') dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?, ?, 'REMARK', ?, ?, ?, GETDATE())", [$made['id'], $ctx['display'], $ctx['id'], $ctx['name'], $note]);
    else dmd_exec("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'REMARK', ?, ?, GETDATE())", [$made['id'], $ctx['display'], $ctx['id'], $note]);
    dms_audit($ctx, 'create_any', 'CREATE', $made['kind'], ['id'=>$made['id'], 'tracking_number'=>$made['code'], 'office'=>$ctx['display']], 'new', 'office', 'Created for '.$ctx['display'], ['createdBy'=>$ctx['id'], 'actorOffice'=>$ctx['actorDisplay'] ?? ''], null);
}

/* ======================================================================= All Offices list (view_all, search_all) */

function dms_office_aliases(string $ab): array {
    $ab = strtoupper(trim($ab));
    $out = [$ab, $ab.' (SUB OFFICE)', $ab.' (SUB)'];
    try { $n = dmr_main_office_name($ab); if ($n) $out[] = mb_strtoupper(trim($n)); } catch (Throwable) {}
    try { $s = dmts_one('SELECT office_name FROM sub_offices WHERE office_ab=?', [$ab]); if ($s && trim((string)$s['office_name']) !== '') $out[] = mb_strtoupper(trim((string)$s['office_name'])); } catch (Throwable) {}
    return array_values(array_unique($out));
}
/**
 * Every document of every office, one row each. Cheap by design (it runs over the whole DMTS database): the last-action
 * time is the record's own updated_at; the route lookup (lr) is joined only for the Aging tab, and the creator's name is
 * looked up only for the rows of the page shown (dms_all_list).
 */
function dms_all_sql(bool $removed, bool $route): string {
    $lr = "action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING')";
    $tw = $removed ? "(ISNULL(t.is_active,1)=0 OR t.current_status IN ('DELETED','CANCELLED','CANCELED'))" : "ISNULL(t.is_active,1)=1 AND ISNULL(t.current_status,'') NOT IN ('DELETED','CANCELLED','CANCELED')";
    $ow = $removed ? "od.status IN ('DELETED','CANCELLED','CANCELED')" : "ISNULL(od.status,'') NOT IN ('DELETED','CANCELLED','CANCELED')";
    $tApply = $route ? "OUTER APPLY (SELECT TOP 1 h.action, h.entered_at FROM ticket_history h WHERE h.ticket_id=t.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr" : '';
    $oApply = $route ? "OUTER APPLY (SELECT TOP 1 h.action, h.entered_at FROM office_documents_history h WHERE h.doc_id=od.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr" : '';
    $lrT = $route ? 'CAST(lr.action AS nvarchar(20)) AS lr_action, lr.entered_at AS lr_at' : 'CAST(NULL AS nvarchar(20)) AS lr_action, CAST(NULL AS datetime) AS lr_at';
    $lrO = $route ? 'CAST(lr.action AS nvarchar(20)), lr.entered_at' : 'CAST(NULL AS nvarchar(20)), CAST(NULL AS datetime)';
    return "SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.id AS id, t.tracking_number AS code, CAST(t.transaction_type AS nvarchar(200)) AS type, CAST(t.ticket_type AS nvarchar(60)) AS ticket_type,
            CAST(t.payee AS nvarchar(300)) AS payee, LEFT(CAST(t.purpose AS nvarchar(max)),300) AS purpose, CAST(t.amount AS decimal(18,2)) AS amount,
            CAST(t.current_office AS nvarchar(400)) AS office, CAST(t.current_status AS nvarchar(60)) AS status, CAST(t.destination_office AS nvarchar(400)) AS dest, CAST(NULL AS nvarchar(400)) AS from_office,
            t.created_at AS created_at, COALESCE(t.updated_at, t.created_at) AS act_at,
            CAST(CASE WHEN ISNULL(t.completed,0)=1 OR t.current_status IN ('COMPLETED','COMPLETE') THEN 1 ELSE 0 END AS int) AS completed,
            $lrT, CAST(t.created_by AS nvarchar(100)) AS created_by, CAST(NULL AS nvarchar(300)) AS creator_name, CAST(NULL AS nvarchar(200)) AS creator_dept,
            CAST(CASE WHEN ISNULL(t.is_active,1)=0 OR t.current_status='DELETED' THEN 1 ELSE 0 END AS int) AS removed
        FROM tickets t $tApply
        WHERE $tw
        UNION ALL
        SELECT CAST('office_document' AS nvarchar(20)), od.id, od.tracking_number, CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200)), CAST('other_document' AS nvarchar(60)),
            CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)),
            LEFT(COALESCE(NULLIF(CAST(od.document_title AS nvarchar(max)),''), NULLIF(CAST(od.description AS nvarchar(max)),''), 'Other Document'),300), CAST(NULL AS decimal(18,2)),
            CAST(od.current_office AS nvarchar(400)), CAST(od.status AS nvarchar(60)), CAST(lo.destination_office AS nvarchar(400)), CAST(NULL AS nvarchar(400)), od.created_at, COALESCE(od.updated_at, od.created_at),
            CAST(CASE WHEN od.status IN ('COMPLETE','COMPLETED') OR EXISTS (SELECT 1 FROM office_documents_history dn WHERE dn.doc_id=od.id AND dn.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS int),
            $lrO, CAST(od.created_by AS nvarchar(100)), CAST(od.created_by_name AS nvarchar(300)), CAST(od.department AS nvarchar(200)),
            CAST(CASE WHEN od.status='DELETED' THEN 1 ELSE 0 END AS int)
        FROM office_documents od $oApply
        OUTER APPLY (SELECT TOP 1 h.destination_office FROM office_documents_history h WHERE od.status='IN_TRANSIT' AND h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) lo
        WHERE $ow";
}
/** Every office's documents, by stage; filters: office (where it is or is going), kind; words need search_all. */
function dms_all_list(array $ctx, string $tab, string $office, string $kind, string $q, int $page, int $size, bool $countOnly = false): array {
    dms_require($ctx, 'view_all', false);
    if (!isset(DMS_ALL_TABS[$tab])) $tab = 'open';
    if (!isset(DMS_KINDS[$kind])) $kind = '';
    $size = max(10, min(100, $size)); $page = max(1, min(2000, $page));
    $where = []; $p = [];
    $where[] = match ($tab) {
        'open' => 'm.completed=0', 'floating' => "m.completed=0 AND m.status='FLOATING'", 'transit' => "m.completed=0 AND m.status='IN_TRANSIT'",
        'office' => "m.completed=0 AND ISNULL(m.status,'') NOT IN ('FLOATING','IN_TRANSIT')",
        'aging' => "m.completed=0 AND ISNULL(m.status,'') NOT IN ('FLOATING','IN_TRANSIT') AND m.lr_action IN ('CREATE','CREATED','IN','RECEIVE') AND DATEDIFF(minute, m.lr_at, GETDATE())>=".DMD_AGING_MINUTES,
        'completed' => 'm.completed=1', default => '1=1',
    };
    $office = strtoupper(trim($office));
    if ($office !== '') {
        if (!preg_match('/^[A-Z0-9_&().\-]{1,60}$/', $office)) og_fail('Choose a valid office.', 422);
        $al = dms_office_aliases($office); $marks = implode(',', array_fill(0, count($al), '?'));
        $where[] = "(UPPER(LTRIM(RTRIM(m.office))) IN ($marks) OR UPPER(LTRIM(RTRIM(m.dest))) IN ($marks))"; array_push($p, ...$al, ...$al);
    }
    if ($kind === 'travel') $where[] = "m.kind='ticket' AND LOWER(m.ticket_type) IN ('travel','travel_reimbursement','travel reimbursement')";
    elseif ($kind === 'ticket') $where[] = "m.kind='ticket' AND LOWER(ISNULL(m.ticket_type,'')) NOT IN ('travel','travel_reimbursement','travel reimbursement')";
    elseif ($kind === 'other') $where[] = "m.kind='office_document'";
    $words = dmd_words($q);
    if ($words) {
        if (!dms_has($ctx, 'search_all')) og_fail('Searching all offices needs the Super User right “'.PGR_DOC_RIGHTS['search_all']['label'].'”. Use the office and stage filters instead.', 403);
        if (!$countOnly) dmd_search_throttle((int)($ctx['ogUserId'] ?? 0));
        foreach (array_slice($words, 0, 6) as $w) {
            $where[] = "(m.code LIKE ? OR m.type LIKE ? OR m.payee LIKE ? OR m.purpose LIKE ? OR m.office LIKE ? OR m.dest LIKE ? OR m.creator_name LIKE ? OR m.creator_dept LIKE ?
                OR (m.kind='ticket' AND EXISTS (SELECT 1 FROM users cu WHERE CAST(cu.id AS nvarchar(100))=m.created_by AND (cu.full_name LIKE ? OR cu.office_ab LIKE ?))))";
            array_push($p, ...array_fill(0, 10, og_like($w)));
        }
    }
    $sql = dms_all_sql($tab === 'removed', $tab === 'aging');
    $w = ' WHERE '.implode(' AND ', $where);
    $total = (int)(dmts_one("WITH merged AS ($sql) SELECT COUNT(*) AS n FROM merged m$w", $p)['n'] ?? 0);
    if ($countOnly) return ['rows'=>[], 'total'=>$total, 'page'=>1, 'pageSize'=>$size, 'more'=>false];
    // the page first, then the creator of just those rows
    $rows = dmts_all("WITH merged AS ($sql), pg AS (SELECT m.* FROM merged m$w ORDER BY m.act_at DESC, m.code DESC, m.kind, m.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY)
        SELECT pg.*, COALESCE(cu.full_name, pg.creator_name) AS creator, COALESCE(cu.office_ab, pg.creator_dept) AS creator_office FROM pg
        OUTER APPLY (SELECT TOP 1 CAST(u.full_name AS nvarchar(300)) AS full_name, CAST(u.office_ab AS nvarchar(200)) AS office_ab FROM users u WHERE pg.kind='ticket' AND CAST(u.id AS nvarchar(100))=pg.created_by) cu
        ORDER BY pg.act_at DESC, pg.code DESC, pg.kind, pg.id DESC", array_merge($p, [($page - 1) * $size, $size]));
    $out = array_map(function ($r) {
        $x = dmd_row($r);
        $x['creator'] = (string)($r['creator'] ?? ''); $x['creatorOffice'] = strtoupper(trim((string)($r['creator_office'] ?? '')));
        $x['removed'] = (int)$r['removed'] === 1;
        return $x;
    }, $rows);
    return ['rows'=>$tab === 'removed' ? $out : dmd_decorate($ctx, $out), 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total, 'tab'=>$tab];
}

/* ======================================================================= what the screen needs (init) */

/** The Super User part of the DMTS 'init' answer: rights that apply, setup state, tabs, kinds, and offices. */
function dms_init(array $ctx, array $offices): array {
    $rights = $ctx['su'] ?? [];
    if (!$rights) return ['rights'=>[]];
    $ready = dms_ready();
    $labels = []; foreach ($rights as $k) $labels[$k] = PGR_DOC_RIGHTS[$k]['label'];
    $out = ['rights'=>$rights, 'labels'=>$labels, 'ready'=>$ready, 'setup'=>$ready ? '' : PGR_DOC_SETUP_DMTS, 'tabs'=>DMS_ALL_TABS, 'kinds'=>DMS_KINDS, 'batchMax'=>DMS_BATCH_MAX];
    $main = []; foreach (dmr_main_offices() as $o) { $ab = strtoupper(trim((string)$o['ab'])); if ($ab !== '' && !isset($main[$ab])) $main[$ab] = ['ab'=>$ab, 'name'=>trim((string)$o['name']) ?: $ab]; }
    $sub = []; foreach ($offices['sub'] ?? [] as $o) $sub[strtoupper($o['ab'])] = ['ab'=>strtoupper($o['ab']), 'name'=>$o['name']];
    if ($ctx['isSub']) $sub[strtoupper($ctx['office'])] = ['ab'=>strtoupper($ctx['office']), 'name'=>$ctx['officeName']];
    $out['allOffices'] = ['main'=>array_values($main), 'sub'=>array_values($sub)];
    if (in_array('create_any', $rights, true)) {
        $scope = $ctx['suOffices'] ?? null;
        $f = static fn(array $list) => array_values(array_filter($list, fn($x) => $scope === null || in_array(strtoupper((string)$x['ab']), $scope, true)));
        $out['createFor'] = ['main'=>$f($offices['main'] ?? []), 'sub'=>$f($offices['sub'] ?? []), 'scope'=>$scope];
    }
    return $out;
}

/* ======================================================================= what the document panel offers */

/** Adds $doc['su']: the Super User actions this person may take on this document now, and why not. */
function dms_doc_extras(array $ctx, array $doc): array {
    if (!array_intersect(['view_all', 'edit_all', 'delete_all', 'complete_all', 'print_all'], $ctx['su'] ?? [])) return $doc;
    try { $r = dms_load($doc['kind'], (int)$doc['id']); } catch (Throwable) { return $doc; }
    $state = dms_state($doc['kind'], $r);
    $editBlock = dms_linked_block($doc['kind'], $r, 'edit'); $delBlock = dms_linked_block($doc['kind'], $r, 'delete'); $doneBlock = dms_linked_block($doc['kind'], $r, 'complete');
    if (empty($doc['removed']) && $state !== 'deleted') { try { $dup = dms_duplicate((string)$r['tracking_number']); } catch (Throwable) { $dup = false; }
        if ($dup) { $why = (string)$r['tracking_number'].DMS_DUPLICATE; $editBlock = $editBlock ?: $why; $delBlock = $delBlock ?: $why; $doneBlock = $doneBlock ?: $why; } }
    $ready = dms_ready();
    $su = ['state'=>$state, 'ready'=>$ready, 'setup'=>$ready ? '' : PGR_DOC_SETUP_DMTS,
        'edit'=>dms_has($ctx, 'edit_all') && $state !== 'deleted' && $editBlock === '' && $ready, 'editWhy'=>dms_has($ctx, 'edit_all') ? ($state === 'deleted' ? 'Deleted documents cannot be edited.' : $editBlock) : '',
        'delete'=>dms_has($ctx, 'delete_all') && $state !== 'deleted' && $delBlock === '' && $ready, 'deleteWhy'=>dms_has($ctx, 'delete_all') ? $delBlock : '',
        'complete'=>dms_has($ctx, 'complete_all') && !in_array($state, ['completed', 'deleted', 'cancelled'], true) && $doneBlock === '' && $ready, 'completeWhy'=>dms_has($ctx, 'complete_all') && !in_array($state, ['completed', 'deleted', 'cancelled'], true) ? $doneBlock : '',
        'print'=>dms_has($ctx, 'print_all'), 'view'=>dms_has($ctx, 'view_all')];
    if (dms_has($ctx, 'edit_all')) {
        $vals = dms_editable($doc['kind'], $r);
        $su['fields'] = array_map(fn($k, $x) => ['key'=>$k, 'label'=>$x[0], 'type'=>is_int($x[1]) ? ($x[1] > 300 ? 'textarea' : 'text') : $x[1], 'max'=>is_int($x[1]) ? $x[1] : null, 'value'=>$vals[$k]], array_keys(dms_fields($doc['kind'])), dms_fields($doc['kind']));
        $su['snapshot'] = dms_snapshot($vals);
    }
    if (dms_has($ctx, 'view_all')) {
        try { $su['revisions'] = dms_revisions($doc['kind'], (int)$doc['id']); } catch (Throwable) { $su['revisions'] = []; }
        try { $su['audit'] = $ready ? array_map(fn($a) => ['action'=>(string)$a['Action'], 'by'=>(string)$a['ActorName'], 'office'=>(string)$a['ActorOffice'], 'right'=>(string)$a['Permission'], 'reason'=>(string)$a['Reason'],
            'before'=>(string)$a['StateBefore'], 'after'=>(string)$a['StateAfter'], 'at'=>substr((string)$a['CreatedAt'], 0, 19)],
            dmts_all('SELECT TOP (30) Action, ActorName, ActorOffice, Permission, Reason, StateBefore, StateAfter, CreatedAt FROM dbo.pgr_doc_audit WHERE SourceKind=? AND SourceId=? ORDER BY Id DESC', [$doc['kind'], (int)$doc['id']])) : []; }
        catch (Throwable) { $su['audit'] = []; }
    }
    $doc['su'] = $su;
    return $doc;
}
/** Document-actions audit for Administration (audit right): newest first, paged; q matches tracking no., actor or reason. */
function dms_audit_list(string $q, int $page): array {
    if (!dms_ready()) return ['rows'=>[], 'total'=>0, 'page'=>1, 'setup'=>PGR_DOC_SETUP_DMTS];
    $page = max(1, min(1000, $page)); $w = ''; $p = [];
    $q = mb_substr(trim($q), 0, 100);
    if ($q !== '') { $w = ' WHERE TrackingNumber LIKE ? OR ActorName LIKE ? OR Reason LIKE ?'; $p = array_fill(0, 3, og_like($q)); }
    $total = (int)(dmts_one('SELECT COUNT(*) AS n FROM dbo.pgr_doc_audit'.$w, $p)['n'] ?? 0);
    $rows = dmts_all('SELECT Id, BatchId, ActorName, ActorOffice, Permission, Action, SourceKind, TrackingNumber, OfficeBefore, StateBefore, StateAfter, Reason, Details, CreatedAt FROM dbo.pgr_doc_audit'.$w.' ORDER BY Id DESC OFFSET ? ROWS FETCH NEXT 25 ROWS ONLY', array_merge($p, [($page - 1) * 25]));
    return ['rows'=>array_map(fn($r) => ['id'=>(int)$r['Id'], 'batch'=>(string)($r['BatchId'] ?? ''), 'by'=>(string)$r['ActorName'], 'office'=>(string)$r['ActorOffice'], 'right'=>(string)$r['Permission'],
        'action'=>(string)$r['Action'], 'code'=>(string)$r['TrackingNumber'], 'where'=>(string)($r['OfficeBefore'] ?? ''), 'before'=>(string)($r['StateBefore'] ?? ''), 'after'=>(string)($r['StateAfter'] ?? ''),
        'reason'=>(string)$r['Reason'], 'details'=>json_decode((string)($r['Details'] ?? ''), true), 'at'=>substr((string)$r['CreatedAt'], 0, 19)], $rows), 'total'=>$total, 'page'=>$page, 'setup'=>''];
}
