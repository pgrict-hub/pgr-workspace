<?php
declare(strict_types=1);
/*
 * DMTS link — each assistance request gets ONE DMTS tracking code, OG-DNT-YYMMDD-NNN (DNT = donation), created
 * directly in the DMTS database (same SQL Server) the way DMTS itself creates a ticket. It is made automatically when
 * the first voucher is issued, or earlier with "Issue tracking code". The document is then received, transmitted
 * and completed in DMTS as usual; OG reads the route back (where it is, history, PTO cheque status) and marks the
 * vouchers Released when PTO releases the cheque or the DMTS document is completed.
 *
 * Settings live in connection.php (no IIS changes):
 *   'dmts_database' => 'PGR-DMTS',                      // leave out or '' to switch the link off
 *   'dmts_url'      => 'http://10.0.0.4/dmts1/',       // where users open DMTS (QR codes and "open in DMTS" links)
 *   'dmts_username' => '', 'dmts_password' => '',     // optional: a separate SQL login for DMTS (default: OG's)
 *   'dmts_cheque_procedure' => '[PTO-DISBURSEMENT].dbo.sp_SearchCheques',   // PTO cheque lookup used by DMTS
 * Nothing in DMTS is modified except: new rows in tickets / ticket_history / tracking_sequence (as DMTS does),
 * voucher_no on OG-made tickets, remarks, and CANCELLED when the request is cancelled or deleted in OG.
 */

const DMTS_PREFIX = 'OG-DNT';         // code = OG-DNT-YYMMDD-NNN, always "OG"
const DMTS_SEQUENCE_KEY = 'OG-DNT';   // its own daily counter in DMTS's tracking_sequence (separate from office P/T/D codes)
const DMTS_TICKET_TYPE = 'assistance';
const DMTS_SYSTEM_ACTOR = ['id'=>'dmts', 'name'=>'DMTS (automatic)'];

final class DmtsError extends RuntimeException {}
require_once __DIR__.'/dmts_ship_guard.php';   // v4.6.3: Ship Document's routing guard (dmts_ship_guard), asked by every routing path

function dmts_enabled(): bool { return trim((string)(og_config()['dmts_database'] ?? '')) !== ''; }
function dmts_track_base(): string { $u = trim((string)(og_config()['dmts_url'] ?? '')); return $u === '' ? '' : rtrim($u, '/').'/track.php?tracking='; }

function dmts_db(): mixed {
    static $conn = null, $failed = false;
    if ($conn) return $conn;
    if ($failed) throw new DmtsError('DMTS could not be reached.');
    if (!dmts_enabled()) throw new DmtsError('The DMTS link is not set up in connection.php.');
    $c = og_config();
    $conn = @sqlsrv_connect($c['server'], [
        'Database' => $c['dmts_database'],
        'UID' => ($c['dmts_username'] ?? '') !== '' ? $c['dmts_username'] : $c['username'],
        'PWD' => ($c['dmts_username'] ?? '') !== '' ? ($c['dmts_password'] ?? '') : $c['password'],
        'CharacterSet' => 'UTF-8', 'ReturnDatesAsStrings' => true,
        'TrustServerCertificate' => (bool)$c['trust_certificate'], 'Encrypt' => (bool)$c['encrypt'], 'LoginTimeout' => 4,
    ]);
    if ($conn === false) { $conn = null; $failed = true; dmts_log('connect'); throw new DmtsError('DMTS could not be reached (database '.$c['dmts_database'].').'); }
    return $conn;
}
function dmts_log(string $what): string {
    $msg = implode(' | ', array_map(fn($e) => trim(preg_replace('/^(\[[^\]]*\])+/', '', (string)$e['message'])), sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: []));
    error_log('OG DMTS '.$what.': '.$msg);
    return $msg;
}
function dmts_query(string $sql, array $p = []): mixed {
    $st = sqlsrv_query(dmts_db(), $sql, $p, ['QueryTimeout' => 15]);
    if ($st === false) {
        $msg = dmts_log('query');
        $show = !empty(og_config()['show_database_errors']) || ($GLOBALS['og_current_role'] ?? '') === 'super_admin';   // Super Admins see the cause
        throw new DmtsError('DMTS refused the request'.($show && $msg ? ': '.$msg : ' (details in the PHP log).'));
    }
    return $st;
}
function dmts_all(string $sql, array $p = []): array {
    $st = dmts_query($sql, $p); $rows = [];
    do { while (($r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) !== null && $r !== false) $rows[] = $r; if ($rows) break; } while (sqlsrv_next_result($st));
    sqlsrv_free_stmt($st);
    return $rows;
}
function dmts_one(string $sql, array $p = []): ?array { return dmts_all($sql, $p)[0] ?? null; }
function dmts_tx(callable $work): mixed {
    $conn = dmts_db();
    if (!sqlsrv_begin_transaction($conn)) { dmts_log('begin'); throw new DmtsError('DMTS could not start a transaction.'); }
    try { $out = $work(); if (!sqlsrv_commit($conn)) { dmts_log('commit'); throw new DmtsError('DMTS could not save.'); } return $out; }
    catch (Throwable $e) { sqlsrv_rollback($conn); throw $e; }
}

/**
 * The DMTS account of a PGR-WORKSPACE user and the office DMTS routes it from — same rules as a DMTS sign-in (v4.0):
 * an account an administrator pinned in Users & Access Rights (PGR_IdentityMap), otherwise the ONE DMTS account with the
 * same HRMIS username. Two accounts with that username, or an account pinned to someone else, are refused — never guessed.
 */
function dmts_account_for(array $user): array {
    $username = (string)($user['username'] ?? '');
    if ((int)($user['id'] ?? 0) > 0 && function_exists('pgr_module_allowed') && !pgr_module_allowed($user, 'tracking'))
        throw new DmtsError('The Tracking System is turned off for your account. Ask an administrator if you need it.');
    $pin = function_exists('pgr_dmts_pinned') ? pgr_dmts_pinned((int)($user['id'] ?? 0)) : null;
    if ($pin !== null) {
        $u = dmts_one('SELECT id, username, full_name, office_ab, is_active FROM users WHERE id=?', [$pin]);
        if (!$u) throw new DmtsError('The Tracking System account an administrator linked to you no longer exists. Ask an administrator to check Users & Access Rights.');
        return dmts_account_row($u);
    }
    $rows = dmts_all('SELECT TOP (2) id, username, full_name, office_ab, is_active FROM users WHERE username=?', [$username]);
    if (count($rows) > 1) throw new DmtsError('More than one Tracking System account uses the username "'.$username.'". An administrator must link the right one in Administration → Users & Access Rights.');
    if ($rows && function_exists('pgr_dmts_pinned_owner')) {
        $owner = pgr_dmts_pinned_owner((int)$rows[0]['id']);
        if ($owner !== null && $owner !== (int)($user['id'] ?? 0)) throw new DmtsError('The Tracking System account "'.$username.'" is linked to another person. Ask an administrator to check Users & Access Rights.');
    }
    return dmts_account($username, $rows[0] ?? null);
}
/** The DMTS account of an OG user (matched by HRMIS username) and the office DMTS routes it from — same rules as a DMTS sign-in. */
function dmts_account(string $username, ?array $row = null): array {
    $u = $row ?? dmts_one('SELECT id, username, full_name, office_ab, is_active FROM users WHERE username=?', [$username]);
    if (!$u) throw new DmtsError('No DMTS account for "'.$username.'". Sign in to DMTS once with the same account, then press "Create DMTS code".');
    return dmts_account_row($u);
}
function dmts_account_row(array $u): array {
    $username = (string)$u['username'];
    if ((int)$u['is_active'] === 0) throw new DmtsError('The DMTS account "'.$username.'" is inactive. Ask the DMTS administrator to activate it.');
    $main = strtoupper(trim((string)$u['office_ab']));
    $ab = $main; $display = $main;
    $s = dmts_one('SELECT s.has_sub_office, s.sub_office_ab FROM user_sub_office_settings s WHERE s.user_id=?', [$u['id']]);
    if ($s && (int)$s['has_sub_office'] === 1 && trim((string)$s['sub_office_ab']) !== ''
        && dmts_one('SELECT 1 AS ok FROM sub_offices WHERE office_ab=? AND is_active=1', [$s['sub_office_ab']])) {
        $ab = strtoupper(trim((string)$s['sub_office_ab'])); $display = $ab.' (Sub Office)';
    }
    if ($ab === '' || $ab === 'DEFAULT') throw new DmtsError('The DMTS account "'.$username.'" has no office yet. Sign in to DMTS once so it picks up the HRMIS office.');
    return ['id'=>(string)$u['id'], 'username'=>(string)$u['username'], 'name'=>(string)$u['full_name'], 'office'=>$ab, 'display'=>$display];
}

/**
 * The ticket OG already made for a request, if any: found by the first history line OG writes
 * ("Created from OG Workspace (OG-AR-…)"), or — for tickets from the first build — by "[OG-AR-…]" in the description.
 */
function dmts_find(string $reference): ?array {
    $row = dmts_one("SELECT TOP (1) t.id, t.tracking_number FROM tickets t JOIN ticket_history h ON h.ticket_id=t.id
        WHERE t.ticket_type=? AND CAST(h.remarks AS nvarchar(max))=? AND (t.is_active=1 OR t.is_active IS NULL) ORDER BY t.id",
        [DMTS_TICKET_TYPE, 'Created from OG Workspace ('.$reference.')']);
    return $row ?: dmts_one("SELECT TOP (1) id, tracking_number FROM tickets WHERE ticket_type=? AND purpose LIKE ? ESCAPE '\\' AND (is_active=1 OR is_active IS NULL) ORDER BY id",
        [DMTS_TICKET_TYPE, '%'.str_replace(['\\','%','_','['], ['\\\\','\\%','\\_','\\['], '['.$reference.']').'%']);
}

/** The description OG gives the DMTS ticket: the DV particulars as one full sentence (fixed opening words + staff text). */
function ar_dmts_purpose(array $r, string $form = 'DV'): string {
    $o = ar_form_values($r)[$form];
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $o['prefix'].' '.$o['particulars'])), 0, 500);
}

/**
 * Keeps the DMTS description in step with OG: replaces it only when it is still what OG wrote before
 * ($old, or the first build's "… [OG-AR-…]" form) — a description edited in DMTS is left alone.
 */
function dmts_set_purpose(string $code, string $reference, string $old, string $new): void {
    if ($new === '' || $new === $old) return;
    dmts_query("UPDATE tickets SET purpose=? WHERE tracking_number=? AND ticket_type=? AND (CAST(purpose AS nvarchar(max))=? OR CAST(purpose AS nvarchar(max)) LIKE ? ESCAPE '\\')",
        [$new, $code, DMTS_TICKET_TYPE, $old, '%'.str_replace(['\\','%','_','['], ['\\\\','\\%','\\_','\\['], ' ['.$reference.']')]);
}

/** Creates the DMTS ticket (tracking code, ticket, first "IN" history) in one DMTS transaction. */
function dmts_create_ticket(array $acct, array $t): array {
    return dmts_tx(function () use ($acct, $t) {
        $seq = dmts_one("MERGE tracking_sequence WITH (HOLDLOCK) AS target
            USING (SELECT ? AS office_ab, ? AS date_key) AS src ON target.office_ab=src.office_ab AND target.date_key=src.date_key
            WHEN MATCHED THEN UPDATE SET last_number=target.last_number+1, updated_at=GETDATE()
            WHEN NOT MATCHED THEN INSERT (office_ab,date_key,last_number) VALUES (src.office_ab,src.date_key,1)
            OUTPUT inserted.last_number AS n;", [DMTS_SEQUENCE_KEY, ar_manila_today()->format('ymd')]);
        if (!$seq) throw new DmtsError('DMTS did not return a tracking sequence.');
        $code = DMTS_PREFIX.'-'.ar_manila_today()->format('ymd').'-'.str_pad((string)$seq['n'], 3, '0', STR_PAD_LEFT);
        $row = dmts_one("INSERT INTO tickets (tracking_number, transaction_type, amount, purpose, payee, voucher_no, created_by, created_by_username, current_office, ticket_type, current_status)
            OUTPUT INSERTED.id AS id VALUES (?,?,?,?,?,?,?,?,?,?,'IN_OFFICE')",
            [$code, $t['type'], $t['amount'], $t['purpose'], $t['payee'], $t['voucherNo'] !== '' ? $t['voucherNo'] : null, $acct['id'], $acct['username'], $acct['display'], DMTS_TICKET_TYPE]);
        if (!$row) throw new DmtsError('DMTS did not return the new ticket.');
        dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?,?,'IN',?,?,?,GETDATE())",
            [(int)$row['id'], $acct['display'], $acct['id'], $acct['name'], 'Created from OG Workspace ('.$t['reference'].')']);
        return ['code'=>$code, 'id'=>(int)$row['id'], 'office'=>$acct['display']];
    });
}

/** Where the DV is now, according to DMTS (and PTO's cheque status). */
function dmts_status(string $code, bool $withHistory = false): ?array {
    $t = dmts_one('SELECT TOP (1) id, tracking_number, current_office, current_status, completed, completed_at, cheque_no, voucher_no, obr_no
        FROM tickets WHERE tracking_number=? AND (is_active=1 OR is_active IS NULL) ORDER BY id', [$code]);
    if (!$t) return null;
    $cheque = '';
    if (trim((string)$t['cheque_no']) !== '') {
        try {
            $proc = (string)(og_config()['dmts_cheque_procedure'] ?? '[PTO-DISBURSEMENT].dbo.sp_SearchCheques');
            if (preg_match('/^[\w\[\]\.\- ]+$/', $proc)) $cheque = trim((string)(dmts_one('{call '.$proc.'(?, ?)}', [$t['cheque_no'], null])['ChequeStatusDisplay'] ?? ''));
        } catch (DmtsError) { $cheque = ''; }   // PTO lookup is a bonus; never block on it
    }
    $out = ['code'=>$t['tracking_number'], 'ticketId'=>(int)$t['id'], 'office'=>(string)$t['current_office'], 'status'=>(string)$t['current_status'],
        'completed'=>(int)$t['completed'] === 1 || $t['current_status'] === 'COMPLETED', 'completedAt'=>$t['completed_at'] ? substr((string)$t['completed_at'], 0, 10) : null,
        'chequeNo'=>(string)$t['cheque_no'], 'cheque'=>$cheque, 'voucherNo'=>(string)$t['voucher_no'], 'obrNo'=>(string)$t['obr_no']];
    if ($withHistory) $out['history'] = dmts_all('SELECT TOP (40) office_ab, action, destination_office, entered_by_name, remarks, entered_at, duration_minutes
        FROM ticket_history WHERE ticket_id=? ORDER BY entered_at DESC, id DESC', [(int)$t['id']]);
    return $out;
}
function dmts_cancel(string $code, string $who, string $reason): void {
    dmts_tx(function () use ($code, $who, $reason) {
        $t = dmts_one("SELECT id, current_office, current_status FROM tickets WITH (UPDLOCK) WHERE tracking_number=? AND ticket_type=?", [$code, DMTS_TICKET_TYPE]);
        if (!$t || in_array($t['current_status'], ['COMPLETED','CANCELLED'], true)) return;
        if ($why = dmts_ship_guard(dmts_db(), 'ticket', (int)$t['id'])) throw new DmtsError($why);   // v4.6.3: not while it is in Ship Document (Donations then says DMTS still shows it as active, and why)
        dmts_query("UPDATE tickets SET current_status='CANCELLED' WHERE id=?", [(int)$t['id']]);
        dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?,?,'REMARK',?,?,?,GETDATE())",
            [(int)$t['id'], $t['current_office'], 'OG', $who, mb_substr($reason, 0, 500)]);
    });
}
function dmts_remark(string $code, string $who, string $text): void {
    $t = dmts_one('SELECT id, current_office FROM tickets WHERE tracking_number=? AND ticket_type=?', [$code, DMTS_TICKET_TYPE]);
    if ($t) dmts_query("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, remarks, entered_at) VALUES (?,?,'REMARK',?,?,?,GETDATE())",
        [(int)$t['id'], $t['current_office'], 'OG', $who, mb_substr($text, 0, 500)]);
}
function dmts_set_voucher_no(string $code, string $old, string $new): void {
    // Only fills/updates the DV no. DMTS got from OG — a number typed in DMTS by another office is left alone.
    dmts_query("UPDATE tickets SET voucher_no=? WHERE tracking_number=? AND ticket_type=? AND (voucher_no IS NULL OR voucher_no=N'' OR voucher_no=?)",
        [$new !== '' ? $new : null, $code, DMTS_TICKET_TYPE, $old]);
}

/* ======================================================================= OG side */

/** Creates (or finds) the request's DMTS code. Never throws for DMTS problems: returns ['state'=>'ok'|'off'|'failed', ...]. */
function ar_dmts_link(int $requestId, array $user): array {
    if (!dmts_enabled()) return ['state'=>'off'];
    try {
        return og_tx(function () use ($requestId, $user) {
            og_one("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=?,@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=15000; SELECT @r AS code;", ['OGAR_DMTS_'.$requestId]);
            $r = ar_request($requestId);
            if ($r['DmtsTrackingNo'] !== '') return ['state'=>'ok', 'code'=>$r['DmtsTrackingNo'], 'existing'=>true];
            ar_stage($r, ['approved','processing','completed']);
            try {
                $found = dmts_find($r['ReferenceNo']);
                if ($found) $made = ['code'=>$found['tracking_number'], 'id'=>(int)$found['id'], 'office'=>''];
                else {
                    $acct = dmts_account_for($user);
                    $what = $r['AssistanceType'] === 'in_kind' ? 'Donation — in-kind assistance' : 'Donation — financial assistance';
                    $payee = $r['AssistanceType'] === 'in_kind' ? '' : (trim((string)($r['Payee'] ?? '')) !== '' ? $r['Payee'] : $r['Applicant']);   // in-kind: no payee
                    $dv = og_one("SELECT TOP (1) VoucherNo FROM dbo.OGAR_Vouchers WHERE RequestId=? AND Status='issued' AND VoucherNo<>'' ORDER BY Id", [$requestId]);
                    $made = dmts_create_ticket($acct, ['type'=>$what, 'amount'=>round(((int)$r['ApprovedCents']) / 100, 2), 'payee'=>$payee, 'voucherNo'=>(string)($dv['VoucherNo'] ?? ''),
                        'purpose'=>ar_dmts_purpose($r), 'reference'=>$r['ReferenceNo']]);
                    $made['by'] = $acct['name'];
                }
            } catch (DmtsError $e) {
                og_exec("UPDATE dbo.OGAR_Requests SET DmtsError=? WHERE Id=?", [mb_substr($e->getMessage(), 0, 300), $requestId]);
                return ['state'=>'failed', 'message'=>$e->getMessage()];
            }
            og_exec("UPDATE dbo.OGAR_Requests SET DmtsTrackingNo=?, DmtsTicketId=?, DmtsOffice=?, DmtsStatus=N'IN_OFFICE', DmtsError=N'', DmtsIssuedAt=SYSUTCDATETIME(), DmtsIssuedBy=?, DmtsCheckedAt=SYSUTCDATETIME() WHERE Id=?",
                [$made['code'], $made['id'], $made['office'], mb_substr($made['by'] ?? (string)$user['full_name'], 0, 160), $requestId]);
            ar_touch($requestId);
            ar_audit(ar_actor($user), $requestId, 'dmts_linked', 'DMTS tracking code '.$made['code'].' for '.$r['ReferenceNo'], ['code'=>$made['code']]);
            return ['state'=>'ok', 'code'=>$made['code']];
        });
    } catch (DmtsError $e) { return ['state'=>'failed', 'message'=>$e->getMessage()]; }
}

/**
 * Reads DMTS for one request: stores where the document is, copies a DV no. typed in DMTS into OG (when the request
 * has one voucher without a DV no.), and marks its vouchers Released when PTO's cheque is released or the DMTS
 * document is completed. Returns the live details (with history when asked). DMTS problems never break OG.
 */
function ar_dmts_refresh(int $requestId, bool $withHistory = false): ?array {
    $r = og_one('SELECT Id, ReferenceNo, DmtsTrackingNo, DmtsNoAuto FROM dbo.OGAR_Requests WHERE Id=?', [$requestId]);
    if (!$r || $r['DmtsTrackingNo'] === '' || !dmts_enabled()) return null;
    try { $s = dmts_status($r['DmtsTrackingNo'], $withHistory); }
    catch (DmtsError $e) { return ['error'=>$e->getMessage()]; }
    if (!$s) { og_exec("UPDATE dbo.OGAR_Requests SET DmtsStatus=N'NOT FOUND', DmtsCheckedAt=SYSUTCDATETIME() WHERE Id=?", [$requestId]); return ['error'=>'Not found in DMTS (it may have been deleted there).']; }
    // Earlier builds wrote "… [OG-AR-…]" or the ObR sentence as the description: replace it with the DV sentence (once; DMTS edits are kept).
    try { $full = ar_request($requestId); dmts_set_purpose($r['DmtsTrackingNo'], $r['ReferenceNo'], ar_dmts_purpose($full, 'OBR'), ar_dmts_purpose($full)); }
    catch (DmtsError $e) { error_log('OG DMTS purpose: '.$e->getMessage()); }
    og_exec('UPDATE dbo.OGAR_Requests SET DmtsOffice=?, DmtsStatus=?, DmtsCheque=?, DmtsCheckedAt=SYSUTCDATETIME() WHERE Id=?',
        [mb_substr($s['office'], 0, 120), mb_substr($s['status'], 0, 60), mb_substr(trim($s['chequeNo'].($s['cheque'] ? ' · '.$s['cheque'] : '')), 0, 80), $requestId]);
    $open = og_all("SELECT Id, IssuedOn, VoucherNo FROM dbo.OGAR_Vouchers WHERE RequestId=? AND Status='issued' AND ReleasedOn IS NULL ORDER BY Id", [$requestId]);
    $issued = og_all("SELECT Id, VoucherNo FROM dbo.OGAR_Vouchers WHERE RequestId=? AND Status='issued'", [$requestId]);
    if ($s['voucherNo'] !== '' && count($issued) === 1 && $issued[0]['VoucherNo'] === '')
        og_exec("UPDATE dbo.OGAR_Vouchers SET VoucherNo=? WHERE Id=? AND VoucherNo=N''", [mb_substr($s['voucherNo'], 0, 60), (int)$issued[0]['Id']]);
    $chequeReleased = strcasecmp($s['cheque'], 'Check Released') === 0;
    if (($chequeReleased || $s['completed']) && $open && !(int)$r['DmtsNoAuto']) {
        $today = ar_manila_today()->format('Y-m-d');
        $date = !$chequeReleased && $s['completedAt'] ? min($s['completedAt'], $today) : $today;   // the day OG sees a released cheque
        ar_dmts_release($requestId, $date, $chequeReleased ? 'PTO released cheque '.$s['chequeNo'] : 'completed in DMTS');
        $s['autoReleased'] = true;
    }
    return $s;
}
function ar_dmts_release(int $requestId, string $date, string $why): void {
    og_tx(function () use ($requestId, $date, $why) {
        og_one("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=N'OGAR_WRITE',@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=10000; SELECT @r AS code;");
        $r = ar_request($requestId, true);
        $vs = og_all("SELECT Id, IssuedOn, AmountCents FROM dbo.OGAR_Vouchers WITH(UPDLOCK) WHERE RequestId=? AND Status='issued' AND ReleasedOn IS NULL", [$requestId]);
        if (!$vs || (int)$r['DmtsNoAuto']) return;
        $sum = 0;
        foreach ($vs as $v) {
            og_exec("UPDATE dbo.OGAR_Vouchers SET ReleasedOn=?, ReleasedBy=N'dmts' WHERE Id=?", [max(substr((string)$v['IssuedOn'], 0, 10), $date), (int)$v['Id']]);
            $sum += (int)$v['AmountCents'];
        }
        ar_touch($requestId); ar_sync_status($requestId);
        ar_audit(DMTS_SYSTEM_ACTOR, $requestId, 'released', 'Marked '.ar_peso($sum).' as released for '.$r['ReferenceNo'].' — '.$why.' (DMTS '.$r['DmtsTrackingNo'].', '.$date.')',
            ['vouchers'=>array_column($vs, 'Id'), 'released_on'=>$date, 'source'=>'dmts']);
    });
}

/** Background-style check on page loads: up to 15 requests with unreleased vouchers not checked in the last 10 minutes. */
function ar_dmts_auto_sync(): void {
    if (!dmts_enabled()) return;
    try {
        $down = og_one("SELECT Value FROM dbo.OGAR_Settings WHERE KeyName=N'dmts_down_until'");
        if ($down && $down['Value'] > gmdate('Y-m-d H:i:s')) return;          // DMTS was unreachable a moment ago
        $ids = array_column(og_all("SELECT TOP (15) r.Id FROM dbo.OGAR_Requests r WHERE r.DmtsTrackingNo<>N'' AND r.DmtsNoAuto=0
            AND EXISTS (SELECT 1 FROM dbo.OGAR_Vouchers v WHERE v.RequestId=r.Id AND v.Status='issued' AND v.ReleasedOn IS NULL)
            AND (r.DmtsCheckedAt IS NULL OR r.DmtsCheckedAt < DATEADD(minute,-10,SYSUTCDATETIME())) ORDER BY r.DmtsCheckedAt, r.Id"), 'Id');
        foreach ($ids as $id) {
            $res = ar_dmts_refresh((int)$id);
            if (isset($res['error']) && str_contains($res['error'], 'could not be reached')) {
                og_exec("MERGE dbo.OGAR_Settings AS t USING (SELECT N'dmts_down_until' AS KeyName) AS s ON t.KeyName=s.KeyName
                    WHEN MATCHED THEN UPDATE SET Value=? WHEN NOT MATCHED THEN INSERT (KeyName,Value) VALUES (N'dmts_down_until',?);", array_fill(0, 2, gmdate('Y-m-d H:i:s', time() + 300)));
                break;
            }
        }
    } catch (Throwable $e) { error_log('OG DMTS auto-sync: '.$e->getMessage()); }
}

/** For the request panel: live DMTS details of this request. */
function ar_dmts_for_request(int $requestId): array {
    if (!dmts_enabled()) return ['enabled'=>false];
    try { $live = ar_dmts_refresh($requestId, true); } catch (Throwable $e) { error_log('OG DMTS detail: '.$e->getMessage()); $live = null; }
    return ['enabled'=>true, 'trackUrl'=>dmts_track_base(), 'live'=>$live];
}

/** Adds a note to the request's DMTS history (voucher issued/cancelled…). Silent on failure. */
function ar_dmts_note(int $requestId, string $who, string $text): void {
    if (!dmts_enabled()) return;
    $r = og_one('SELECT DmtsTrackingNo FROM dbo.OGAR_Requests WHERE Id=?', [$requestId]);
    if (!$r || $r['DmtsTrackingNo'] === '') return;
    try { dmts_remark($r['DmtsTrackingNo'], $who, $text); } catch (Throwable $e) { error_log('OG DMTS remark: '.$e->getMessage()); }
}
require_once __DIR__.'/identity.php';   // v4.0: administrator-pinned Tracking System accounts (dmts_account_for)
