<?php
declare(strict_types=1);
/*
 * DMTS inside PGR-WORKSPACE — a second front door to the same DMTS database (PGR-DMTS).
 *
 * Reads and writes the same tables, with the same rows, as DMTS itself (create_ticket.php, travel_reimbursement.php,
 * office_documents_crud.php, compat/document_reminders.php). The routing engine (receive / send / remark / complete /
 * track / queues) is app/dmts_route.php. Nothing is created in the DMTS database except the rows DMTS also writes.
 *
 * Who may use it: an OG user whose DMTS account (same HRMIS username) is active. Administrators = DMTS's own is_admin.
 * Aging follows DMTS: 3 calendar days since receipt (DMTS_REMINDER_AGING_DAYS in compat/document_reminders.php).
 */
require_once __DIR__.'/dmts_route.php';
require_once __DIR__.'/dmts_transfer.php';

const DMD_AGING_MINUTES = 3 * 1440;            // DMTS rule: 3 days since receipt
const DMD_RED_MINUTES = 15 * 1440;             // v3.30: Red alert = more than 15 days in our office
const DMD_FILE_MAX = 5 * 1024 * 1024;          // DMTS limit per attachment
const DMD_TRAVEL_REASONS = ['Official Business', 'Conference', 'Meeting', 'Training', 'Seminar', 'Other'];
const DMD_SCOPE_STATES = ['all'=>'All', 'for_release'=>'For release', 'released'=>'Released', 'in_process'=>'In process', 'followup'=>'Needs follow-up', 'completed'=>'Completed'];
/** v3.31: Action Requests = Incoming (addressed to us, floating) · Pending (in our office: all, mine, overdue, follow-ups, red alerts) · Released (pending receipt, receipt confirmed). */
const DMD_QUEUE_TABS = ['incoming'=>'Incoming', 'pending'=>'Pending', 'released'=>'Released'];
/** v3.31: My Documents and OG Documents = Created (all, in office, released: pending receipt / receipt confirmed) · Processing · Completed. */
const DMD_MY_TABS = ['created'=>'Created', 'processing'=>'Processing', 'completed'=>'Completed', 'transferred'=>'Transferred'];
/** v3.29: "Handled by me" — documents I received or released (or created) at any point, whoever created them. */
const DMD_HANDLED_TABS = ['all'=>'All', 'waiting'=>'Released by me, not yet received', 'here'=>'Still in our office', 'completed'=>'Completed'];
const DMD_SEARCH_PER_MINUTE = 30;
/* v3.30: false = every DMTS user sees the full details of any document in Track Document (payee, amount, purpose, travel, contact…).
   true = the v3.29 rule: details only where my office is on the document's route (set back to true to restore it). */
const DMD_ROUTE_PRIVACY = false;

/* ======================================================================= scope lists (My documents / All office documents) */

/** DMTS user ids of everyone in this person's office (main office, or the same sub-office). */
function dmd_office_users_sql(array $ctx): array {
    if ($ctx['isSub']) return ["SELECT CAST(s.user_id AS nvarchar(100)) FROM user_sub_office_settings s WHERE s.has_sub_office=1 AND UPPER(LTRIM(RTRIM(s.sub_office_ab)))=?", [$ctx['office']]];
    return ["SELECT CAST(u.id AS nvarchar(100)) FROM users u LEFT JOIN user_sub_office_settings s ON s.user_id=u.id
        WHERE UPPER(LTRIM(RTRIM(u.office_ab)))=? AND NOT (ISNULL(s.has_sub_office,0)=1 AND ISNULL(s.sub_office_ab,'')<>'')", [$ctx['mainAb']]];
}
/** Every document of a scope with what its route says now (last receipt/creation, last release). */
function dmd_scope_sql(array $ctx, string $scope): array {
    $th = dmr_hist_office('h'); $oh = dmr_hist_office('h');
    if ($scope === 'my') { $tWhere = 'CAST(t.created_by AS nvarchar(100))=?'; $tP = [$ctx['id']]; $oWhere = 'CAST(od.created_by AS nvarchar(100))=?'; $oP = [$ctx['id']]; }
    else {
        [$users, $uP] = dmd_office_users_sql($ctx);
        $tWhere = "CAST(t.created_by AS nvarchar(100)) IN ($users)"; $tP = $uP;
        $dept = $ctx['isSub'] ? $ctx['office'].' (Sub Office)' : $ctx['mainAb'];
        $oWhere = "(od.department=? OR CAST(od.created_by AS nvarchar(100)) IN ($users))"; $oP = array_merge([$dept], $uP);
    }
    $route = "action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING')";
    $sql = "SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.id AS id, t.tracking_number AS code, CAST(t.transaction_type AS nvarchar(200)) AS type, CAST(t.ticket_type AS nvarchar(60)) AS ticket_type,
            CAST(t.payee AS nvarchar(300)) AS payee, LEFT(CAST(t.purpose AS nvarchar(max)),300) AS purpose, CAST(t.amount AS decimal(18,2)) AS amount,
            t.current_office AS office, t.current_status AS status, CAST(t.destination_office AS nvarchar(400)) AS dest, CAST(lo.office AS nvarchar(400)) AS from_office,
            CAST(t.created_by AS nvarchar(100)) AS created_by, t.created_at AS created_at, COALESCE(lr.entered_at, t.created_at) AS act_at,
            CAST(CASE WHEN ISNULL(t.completed,0)=1 OR t.current_status IN ('COMPLETED','COMPLETE') THEN 1 ELSE 0 END AS int) AS completed,
            CAST(lr.action AS nvarchar(20)) AS lr_action, lr.entered_at AS lr_at, CAST(lr.office AS nvarchar(400)) AS lr_office, lo.entered_at AS lo_at, CAST(lo.office AS nvarchar(400)) AS lo_office
        FROM tickets t
        OUTER APPLY (SELECT TOP 1 h.action, h.entered_at, $th AS office FROM ticket_history h WHERE h.ticket_id=t.id AND h.$route ORDER BY h.entered_at DESC, h.id DESC) lr
        OUTER APPLY (SELECT TOP 1 h.entered_at, $th AS office FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) lo
        WHERE t.is_active=1 AND $tWhere
        UNION ALL
        SELECT CAST('office_document' AS nvarchar(20)), od.id, od.tracking_number, CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200)), CAST('other_document' AS nvarchar(60)),
            CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(300)),
            LEFT(COALESCE(NULLIF(CAST(od.document_title AS nvarchar(max)),''), NULLIF(CAST(od.description AS nvarchar(max)),''), 'Other Document'),300), CAST(NULL AS decimal(18,2)),
            od.current_office, od.status, CAST(NULL AS nvarchar(400)), CAST(lo.office AS nvarchar(400)), CAST(od.created_by AS nvarchar(100)), od.created_at, COALESCE(lr.entered_at, od.created_at),
            CAST(CASE WHEN od.status IN ('COMPLETE','COMPLETED') OR EXISTS (SELECT 1 FROM office_documents_history dn WHERE dn.doc_id=od.id AND dn.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS int),
            CAST(lr.action AS nvarchar(20)), lr.entered_at, CAST(lr.office AS nvarchar(400)), lo.entered_at, CAST(lo.office AS nvarchar(400))
        FROM office_documents od
        OUTER APPLY (SELECT TOP 1 h.action, h.entered_at, $oh AS office FROM office_documents_history h WHERE h.doc_id=od.id AND h.$route ORDER BY h.entered_at DESC, h.id DESC) lr
        OUTER APPLY (SELECT TOP 1 h.entered_at, $oh AS office FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) lo
        WHERE od.status<>'DELETED' AND $oWhere";
    return [$sql, array_merge($tP, $oP)];
}
/** The three placeholders of the 'held by me' rule (see dmd_queue_sql). */
function dmd_mine_params(array $ctx): array { return [$ctx['id'], $ctx['id'], $ctx['id']]; }
/** WHERE (on the merged scope rows m) for one sub-tab. */
function dmd_state_where(array $ctx, string $tab, string $filter): array {
    [$here, $hereP] = dmr_in('m.office', $ctx['aliases']);
    [$ours, $oursP] = dmr_in('m.lo_office', $ctx['aliases']);
    $open = "m.completed=0 AND ISNULL(m.status,'') NOT IN ('CANCELLED','CANCELED','DELETED')";
    $away = "(m.office IS NULL OR NOT ($here))";
    // Released by our office: our office sent it last, and it is not in a further office yet. f = '' | 'pending' | 'confirmed'.
    $released = static function (string $f) use ($open, $away, $ours, $hereP, $oursP): array {
        $w = $f === 'pending' ? " AND m.status IN ('IN_TRANSIT','FLOATING')" : ($f === 'confirmed' ? " AND m.status NOT IN ('IN_TRANSIT','FLOATING')" : '');
        return ["$open AND $away AND m.lo_at IS NOT NULL AND $ours$w", array_merge($hereP, $oursP)];
    };
    switch ($tab) {
        case 'created':   // v3.31: filter '' (all) · 'in_office' · 'released' · 'released-pending' · 'released-confirmed'
            if ($filter === 'in_office') return ["$open AND $here", $hereP];
            if ($filter === 'released') return $released('');
            if ($filter === 'released-pending') return $released('pending');
            if ($filter === 'released-confirmed') return $released('confirmed');
            return ['1=1', []];
        case 'processing':   // v3.31: filter '' · 'overdue' (held 3+ days since receipt) · 'followup' (held 3+ days by another office: follow-up)
            $proc = "$open AND $away AND m.lo_at IS NOT NULL AND NOT ($ours)";
            $aged = "m.lr_at IS NOT NULL AND DATEDIFF(minute, m.lr_at, GETDATE())>=".DMD_AGING_MINUTES;
            if ($filter === 'overdue') return ["$proc AND $aged", array_merge($hereP, $oursP)];
            if ($filter === 'followup') return ["$proc AND $aged AND m.office IS NOT NULL AND m.lr_action IN ('CREATE','CREATED','IN','RECEIVE')", array_merge($hereP, $oursP)];
            return [$proc, array_merge($hereP, $oursP)];
        case 'completed': return ['m.completed=1', []];
        // kept for the counts and the home card (not shown as tabs)
        case 'for_release': return ["$open AND $here AND m.lr_action IN ('CREATE','CREATED','IN','RECEIVE')", $hereP];
        case 'followup': return ["$open AND $away AND m.office IS NOT NULL AND m.lr_action IN ('CREATE','CREATED','IN','RECEIVE') AND DATEDIFF(minute, m.lr_at, GETDATE())>=".DMD_AGING_MINUTES, $hereP];
    }
    return ['1=1', []];
}

/* ======================================================================= office processing queue */

function dmd_queue_sql(array $ctx, string $tab, string $filter): array {
    switch ($tab) {
        case 'incoming':         // v3.31: filter '' = addressed to us · 'floating' = floating (no destination)
            return dmr_queue_sql($filter === 'floating' ? 'floating' : 'incoming', $ctx) + [2=>''];
        case 'pending':          // v3.31: in our office. filter '' all · 'mine' · 'overdue' (3+ days) · 'red' (more than 15 days) · 'followups' (handled by dmd_list)
            [$sql, $p] = dmr_queue_sql('received', $ctx);
            if ($filter === 'overdue') return [$sql, $p, 'DATEDIFF(minute, m.act_at, GETDATE())>='.DMD_AGING_MINUTES];
            if ($filter === 'red') return [$sql, $p, 'DATEDIFF(minute, m.act_at, GETDATE())>='.DMD_RED_MINUTES];
            if ($filter !== 'mine') return [$sql, $p, ''];
            // v3.36: held by me = my receipt is the latest route line (a transfer adds a new line). Creator only if no route line.
            return [$sql, $p, "((m.kind='ticket' AND (EXISTS (SELECT 1 FROM ticket_history h WHERE h.ticket_id=m.id AND h.action='IN' AND h.out_time IS NULL AND CAST(h.entered_by AS nvarchar(100))=?)
                    OR (NOT EXISTS (SELECT 1 FROM ticket_history h2 WHERE h2.ticket_id=m.id AND h2.action='IN')
                        AND EXISTS (SELECT 1 FROM tickets x WHERE x.id=m.id AND CAST(x.created_by AS nvarchar(100))=?))))
                OR (m.kind='office_document' AND COALESCE((SELECT TOP 1 CAST(l.entered_by AS nvarchar(100)) FROM office_documents_history l
                        WHERE l.doc_id=m.id AND l.action IN ('CREATE','CREATED','IN','RECEIVE') ORDER BY l.entered_at DESC, l.id DESC),
                        (SELECT CAST(x.created_by AS nvarchar(100)) FROM office_documents x WHERE x.id=m.id))=?))", 'mine'];
        case 'released':         // v3.31: released by our office. filter 'confirmed' = receipt confirmed; anything else = pending receipt (the default)
            [$sql, $p] = dmr_queue_sql('outgoing', $ctx);
            return [$sql, $p, $filter === 'confirmed' ? "m.status NOT IN ('IN_TRANSIT','FLOATING')" : "m.status IN ('IN_TRANSIT','FLOATING')"];
    }
    og_fail('Unknown list.', 400);
}

/* ======================================================================= v3.29: handled by me / released by me */

/**
 * Documents with a route row entered by me (actions given), whatever office created them; act_at = my latest such row.
 * Stable helper (also used by app/dmts_insights.php): returns [sql, params] of rows in the dmr_cols_* shape.
 */
function dmd_mine_sql(array $ctx, array $actions): array {
    $acts = implode(',', array_map(fn($a) => "'".preg_replace('/[^A-Z]/', '', strtoupper($a))."'", $actions));
    return ["SELECT ".dmr_cols_ticket('mine.at', 'NULL', 't.destination_office')." FROM tickets t
            JOIN (SELECT h.ticket_id, MAX(h.entered_at) AS at FROM ticket_history h WHERE h.action IN ($acts) AND CAST(h.entered_by AS nvarchar(100))=? GROUP BY h.ticket_id) mine ON mine.ticket_id=t.id
            WHERE t.is_active=1
        UNION ALL
        SELECT ".dmr_cols_other('mine.at', 'NULL', 'NULL')." FROM office_documents od
            JOIN (SELECT h.doc_id, MAX(h.entered_at) AS at FROM office_documents_history h WHERE h.action IN ($acts) AND CAST(h.entered_by AS nvarchar(100))=? GROUP BY h.doc_id) mine ON mine.doc_id=od.id
            WHERE od.status<>'DELETED'", [$ctx['id'], $ctx['id']]];
}
/** Condition on merged row m (one ? = my DMTS id): the latest release is mine and no office has received it yet (floating / in transit). */
function dmd_pending_sql(): string {
    return "(m.completed=0 AND m.status IN ('IN_TRANSIT','FLOATING') AND (CASE WHEN m.kind='ticket'
            THEN (SELECT TOP 1 CAST(h.entered_by AS nvarchar(100)) FROM ticket_history h WHERE h.ticket_id=m.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC)
            ELSE (SELECT TOP 1 CAST(h.entered_by AS nvarchar(100)) FROM office_documents_history h WHERE h.doc_id=m.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) END)=?)";
}
function dmd_handled_sql(array $ctx, string $tab): array {
    if (!isset(DMD_HANDLED_TABS[$tab])) og_fail('Unknown list.', 400);
    [$sql, $p] = dmd_mine_sql($ctx, ['CREATE', 'CREATED', 'IN', 'RECEIVE', 'OUT', 'OUTGOING']);
    if ($tab === 'waiting') return [$sql, $p, dmd_pending_sql(), [$ctx['id']]];
    if ($tab === 'here') { [$here, $hp] = dmr_in('m.office', $ctx['aliases']); return [$sql, $p, "m.completed=0 AND $here", $hp]; }
    if ($tab === 'completed') return [$sql, $p, 'm.completed=1', []];
    return [$sql, $p, '', []];
}

/* ======================================================================= v3.29: last move, privacy, search */

/** Short Manila-style date of a DMTS timestamp ("Oct 7"). DMTS stores server-local time; shown as stored. */
function dmd_day(?string $at): string { $t = $at ? strtotime(substr($at, 0, 19)) : false; return $t ? date('M j', $t) : ''; }

/**
 * Who made the last release of each document and whether an office received it after that — one query per kind for a
 * page of rows (indexed by ticket_id/doc_id + entered_at). Returns ["kind:id" => row]. Stable helper.
 */
function dmd_last_moves(array $rows): array {
    $ids = ['ticket'=>[], 'office_document'=>[]];
    foreach ($rows as $r) if (isset($ids[$r['kind']])) $ids[$r['kind']][(int)$r['id']] = true;
    $out = [];
    foreach ($ids as $kind => $set) {
        if (!$set) continue;
        $list = array_keys($set);
        $marks = implode(',', array_fill(0, count($list), '?'));
        $off = dmr_hist_office('h');
        if ($kind === 'ticket') {
            $sql = "SELECT t.id AS id, o.id AS out_id, o.entered_at AS out_at, CAST(o.destination_office AS nvarchar(400)) AS out_dest, CAST(o.entered_by AS nvarchar(100)) AS out_by_id,
                    CAST(o.entered_by_name AS nvarchar(200)) AS out_by, CAST(o.office AS nvarchar(400)) AS out_office, r.entered_at AS in_at, CAST(r.office AS nvarchar(400)) AS in_office, CAST(r.entered_by_name AS nvarchar(200)) AS in_by
                FROM tickets t
                OUTER APPLY (SELECT TOP 1 h.id, h.entered_at, h.destination_office, h.entered_by, h.entered_by_name, $off AS office FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o
                OUTER APPLY (SELECT TOP 1 h.entered_at, h.entered_by_name, $off AS office FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ('IN','RECEIVE')
                    AND (h.entered_at>o.entered_at OR (h.entered_at=o.entered_at AND h.id>o.id)) ORDER BY h.entered_at, h.id) r
                WHERE t.id IN ($marks)";
        } else {
            $sql = "SELECT od.id AS id, o.id AS out_id, o.entered_at AS out_at, CAST(o.destination_office AS nvarchar(400)) AS out_dest, CAST(o.entered_by AS nvarchar(100)) AS out_by_id,
                    CAST(o.full_name AS nvarchar(200)) AS out_by, CAST(o.office AS nvarchar(400)) AS out_office, r.entered_at AS in_at, CAST(r.office AS nvarchar(400)) AS in_office, CAST(r.full_name AS nvarchar(200)) AS in_by
                FROM office_documents od
                OUTER APPLY (SELECT TOP 1 h.id, h.entered_at, h.destination_office, h.entered_by, u.full_name, $off AS office FROM office_documents_history h
                    LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100)) WHERE h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o
                OUTER APPLY (SELECT TOP 1 h.entered_at, u.full_name, $off AS office FROM office_documents_history h
                    LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(h.entered_by AS nvarchar(100)) WHERE h.doc_id=od.id AND h.action IN ('IN','RECEIVE')
                    AND (h.entered_at>o.entered_at OR (h.entered_at=o.entered_at AND h.id>o.id)) ORDER BY h.entered_at, h.id) r
                WHERE od.id IN ($marks)";
        }
        foreach (dmts_all($sql, $list) as $m) $out[$kind.':'.(int)$m['id']] = $m;
    }
    return $out;
}
/** The honest "last move" of one document: who released it, when, and whether anyone received it since. */
function dmd_move(array $ctx, array $row, ?array $m): ?array {
    if (!$m || !$m['out_id']) return null;
    $status = strtoupper((string)($row['status'] ?? ''));
    $by = trim((string)$m['out_by']); $from = trim((string)$m['out_office']);
    $dest = trim((string)($m['out_dest'] ?? '')) ?: trim((string)($row['dest'] ?? ''));
    $state = $m['in_at'] ? 'received' : ($status === 'FLOATING' ? 'floating' : ($status === 'IN_TRANSIT' ? 'transit' : 'received'));
    $text = 'Released by '.($by !== '' ? $by : ($from !== '' ? $from : 'another office')).' · '.dmd_day((string)$m['out_at']).' · ';
    if ($state === 'floating') $text .= 'floating, not yet received';
    elseif ($state === 'transit') $text .= 'in transit'.($dest !== '' ? ' to '.$dest : '').', not yet received';
    else { $rcv = trim((string)($m['in_office'] ?? '')) ?: trim((string)($row['office'] ?? '')); $text .= 'received'.($rcv !== '' ? ' by '.$rcv : '').($m['in_at'] ? ' '.dmd_day((string)$m['in_at']) : ''); }
    $mine = (string)$m['out_by_id'] === (string)$ctx['id'];
    return ['by'=>$by, 'from'=>$from, 'at'=>substr((string)$m['out_at'], 0, 19), 'dest'=>$dest, 'state'=>$state, 'routeId'=>(int)$m['out_id'], 'mine'=>$mine,
        'receivedBy'=>$state === 'received' ? (trim((string)($m['in_office'] ?? '')) ?: (string)($row['office'] ?? '')) : '', 'receivedAt'=>$m['in_at'] ? substr((string)$m['in_at'], 0, 19) : null,
        'text'=>$text];
}
/**
 * Which of these documents have my office on their route (created there, sent to it, received or released by it, or by
 * me) — the documents whose details I may see. DMTS administrators see everything. Returns ["kind:id" => true]. Stable helper.
 */
function dmd_on_route(array $ctx, array $rows): array {
    $ids = ['ticket'=>[], 'office_document'=>[]];
    foreach ($rows as $r) if (isset($ids[$r['kind']])) $ids[$r['kind']][(int)$r['id']] = true;
    $out = [];
    if ($ctx['admin']) { foreach ($ids as $k => $set) foreach (array_keys($set) as $id) $out[$k.':'.$id] = true; return $out; }
    [$xin, $xp] = dmr_in(dmr_hist_office('x'), $ctx['aliases']);
    $names = $ctx['names'] ?: [''];
    $nm = implode(',', array_fill(0, count($names), '?'));
    foreach ($ids as $kind => $set) {
        if (!$set) continue;
        $list = array_keys($set);
        $marks = implode(',', array_fill(0, count($list), '?'));
        if ($kind === 'ticket') {
            [$cur, $cp] = dmr_in('d.current_office', $ctx['aliases']);
            $sql = "SELECT d.id FROM tickets d WHERE d.id IN ($marks) AND (CAST(d.created_by AS nvarchar(100))=? OR $cur OR d.destination_office IN ($nm)
                OR EXISTS (SELECT 1 FROM ticket_history x WHERE x.ticket_id=d.id AND (CAST(x.entered_by AS nvarchar(100))=? OR $xin OR x.destination_office IN ($nm))))";
        } else {
            [$cur, $cp] = dmr_in('d.current_office', $ctx['aliases']);
            $dept = $ctx['isSub'] ? $ctx['office'].' (Sub Office)' : $ctx['mainAb'];
            $sql = "SELECT d.id FROM office_documents d WHERE d.id IN ($marks) AND (CAST(d.created_by AS nvarchar(100))=? OR $cur OR d.department=?
                OR EXISTS (SELECT 1 FROM office_documents_history x WHERE x.doc_id=d.id AND (CAST(x.entered_by AS nvarchar(100))=? OR $xin OR x.destination_office IN ($nm))))";
        }
        $p = array_merge($list, [$ctx['id']], $cp, $kind === 'ticket' ? $names : [$dept], [$ctx['id']], $xp, $names);
        foreach (dmts_all($sql, $p) as $r) $out[$kind.':'.(int)$r['id']] = true;
    }
    return $out;
}
/** Privacy rule (v3.29): a document whose route never touched my office shows only tracking no., type, status, where it is, route and days held. */
function dmd_redact_row(array $x): array {
    $x['payee'] = ''; $x['purpose'] = ''; $x['amount'] = null; $x['restricted'] = true;
    return $x;
}
function dmd_redact_doc(array $d): array {
    $d = dmd_redact_row($d);
    $d['refs'] = []; $d['cheque'] = ''; $d['attachments'] = []; $d['mine'] = false;
    $d['history'] = array_map(function ($h) { $h['remarks'] = ''; return $h; }, $d['history'] ?? []);
    return $d;
}
/** Adds lastMove / warning (and, when $privacy, the redaction) to list rows. Never fails the list for a decoration problem. */
function dmd_decorate(array $ctx, array $rows, bool $privacy = false): array {
    if (!$rows) return $rows;
    try { $moves = dmd_last_moves($rows); } catch (DmtsError $e) { error_log('OG DMTS moves: '.$e->getMessage()); $moves = []; }
    $seen = ($privacy && DMD_ROUTE_PRIVACY) ? dmd_on_route($ctx, $rows) : null;
    foreach ($rows as &$x) {
        $key = $x['kind'].':'.$x['id'];
        $mv = dmd_move($ctx, $x, $moves[$key] ?? null);
        $x['move'] = $mv ? $mv['text'] : '';
        $x['lastMove'] = $mv;
        $x['warn'] = $mv && $mv['mine'] && in_array($mv['state'], ['floating', 'transit'], true) && !$x['completed']
            ? 'You released this on '.dmd_day($mv['at']).'; no office has received it yet.' : '';
        $x['restricted'] = false;
        if ($seen !== null && !isset($seen[$key])) $x = dmd_redact_row($x);
    }
    return $rows;
}

/** Light rate limit on search: DMD_SEARCH_PER_MINUTE per person per minute (OG table OGD_RateLimit, SQL Server clock). */
function dmd_search_throttle(int $userId): void {
    require_once __DIR__.'/dmts_alerts.php';
    if (!dma_ensure()) return;   // no table (no CREATE permission and 021 not run): do not block searching
    $win = "DATEADD(minute, DATEDIFF(minute, 0, SYSUTCDATETIME()), 0)";
    $row = og_one("UPDATE dbo.OGD_RateLimit SET Hits=Hits+1 OUTPUT inserted.Hits AS n WHERE UserId=? AND Kind=N'search' AND WindowStart=$win", [$userId]);
    if (!$row) {
        try { $row = og_one("INSERT dbo.OGD_RateLimit(UserId, Kind, WindowStart, Hits) OUTPUT inserted.Hits AS n SELECT ?, N'search', $win, 1
                WHERE NOT EXISTS (SELECT 1 FROM dbo.OGD_RateLimit WHERE UserId=? AND Kind=N'search' AND WindowStart=$win)", [$userId, $userId]); }
        catch (Throwable) { $row = null; }
        if (!$row) $row = og_one("UPDATE dbo.OGD_RateLimit SET Hits=Hits+1 OUTPUT inserted.Hits AS n WHERE UserId=? AND Kind=N'search' AND WindowStart=$win", [$userId]);
        if (random_int(1, 50) === 1) og_exec("DELETE dbo.OGD_RateLimit WHERE WindowStart < DATEADD(hour, -2, SYSUTCDATETIME())");
    }
    if ((int)($row['n'] ?? 0) > DMD_SEARCH_PER_MINUTE) og_fail('Too many searches in a minute. Wait a moment and try again.', 429);
}

/**
 * Search ALL of DMTS by tracking number — exact, prefix or any part (at least 3 characters). Exact matches first, then
 * prefix, then partial. Every result shows status, where it is and how long since its last move; details only for
 * documents whose route touched my office (dmd_on_route) — enforced here, not in the screen.
 */
function dmd_search(array $ctx, array $user, string $q, int $page, int $size = 20): array {
    $words = dmd_words($q);
    if (mb_strlen(implode('', $words)) < 3) og_fail('Type at least 3 characters — a tracking number, a name, an office or a purpose.', 422);
    if (mb_strlen($q) > 200) og_fail('The search is too long. Use fewer words.', 422);
    $words = array_slice($words, 0, 6);
    dmd_search_throttle((int)$user['id']);
    $size = max(10, min(50, $size)); $page = max(1, min(200, $page));
    [$sql, $p] = dmd_search_sql($ctx, $words);
    $exact = count($words) === 1 ? $words[0] : '';
    $prefix = $exact !== '' ? substr(og_like($exact), 1) : '';
    $rows = dmts_all("WITH merged AS ($sql) SELECT m.*, COUNT(*) OVER() AS total_rows, DATEDIFF(minute, m.act_at, GETDATE()) AS since_minutes,
            CASE WHEN m.code=? THEN 0 WHEN m.code LIKE ? THEN 1 ELSE 2 END AS match_rank
        FROM merged m ORDER BY match_rank, m.act_at DESC, m.code DESC, m.kind, m.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge($p, [$exact, $prefix, ($page - 1) * $size, $size]));
    // v4.6.4: the count comes from the same pass (COUNT(*) OVER()) instead of running the whole search a second time; a page past the end falls back to a count query.
    $total = $rows ? (int)$rows[0]['total_rows'] : ($page > 1 ? (int)(dmts_one("WITH merged AS ($sql) SELECT COUNT(*) AS n FROM merged", $p)['n'] ?? 0) : 0);
    $out = array_map(function ($r) {
        $x = dmd_row($r);
        $x['sinceMinutes'] = $r['since_minutes'] === null ? null : max(0, (int)$r['since_minutes']);
        $x['exact'] = (int)$r['match_rank'] === 0;
        return $x;
    }, $rows);
    return ['rows'=>dmd_decorate($ctx, $out, true), 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total, 'q'=>implode(' ', $words)];
}

/* ======================================================================= v3.29 (search): keyword builder */

/**
 * Words of a search box: lower-cased, punctuation ignored (dashes kept, so tracking numbers work), words shorter than
 * two characters dropped, duplicates removed. "Juan, purpose: travel" → [juan, purpose, travel].
 */
function dmd_words(string $q): array {
    $q = mb_strtolower(mb_substr(trim($q), 0, 200));
    $q = preg_replace('/[^\p{L}\p{N}\-]+/u', ' ', $q) ?? '';
    $out = [];
    foreach (preg_split('/\s+/u', trim($q)) ?: [] as $w) {
        $w = trim($w, '-');
        if (mb_strlen($w) >= 2 && !in_array($w, $out, true)) $out[] = $w;
    }
    return $out;
}
/**
 * What a word may match. OPEN fields are visible for any document (tracking no., type, status, office names).
 * SECRET fields (payee, particulars, purpose, references, person names) count only when my office is on the route —
 * the same rule as the details, so a restricted document cannot be found by who it pays.
 */
function dmd_kw_fields(string $kind): array {
    if ($kind === 'ticket') return [
        ['t.tracking_number', 't.transaction_type', 't.current_status', 't.current_office', 't.destination_office',
            't.id IN (SELECT k.ticket_id FROM ticket_history k WHERE k.office_ab LIKE ? OR k.destination_office LIKE ?)'],
        ['CAST(t.payee AS nvarchar(300))', 'CAST(t.purpose AS nvarchar(max))', 'CAST(t.pr_no AS nvarchar(200))', 'CAST(t.obr_no AS nvarchar(200))',
            'CAST(t.voucher_no AS nvarchar(200))', 'CAST(t.po_no AS nvarchar(200))',
            't.id IN (SELECT k.ticket_id FROM ticket_history k WHERE k.entered_by_name LIKE ?)',
            't.created_by IN (SELECT cu.id FROM users cu WHERE cu.full_name LIKE ?)'],
    ];
    return [
        ['od.tracking_number', 'CAST(od.document_type AS nvarchar(200))', 'od.status', 'od.current_office',
            'od.id IN (SELECT k.doc_id FROM office_documents_history k WHERE k.office_ab LIKE ? OR k.destination_office LIKE ?)'],
        ['CAST(od.contact_person AS nvarchar(300))', 'CAST(od.created_by_name AS nvarchar(300))', 'CAST(od.document_title AS nvarchar(max))',
            'CAST(od.description AS nvarchar(max))', 'CAST(od.document_number AS nvarchar(200))', 'CAST(od.department AS nvarchar(300))',
            'od.id IN (SELECT k.doc_id FROM office_documents_history k JOIN users ku ON ku.id=k.entered_by WHERE ku.full_name LIKE ?)'],
    ];
}
/** [sql, params] — one AND-ed clause per word; the secret part is ANDed with the on-route flag in alias $flag. */
function dmd_kw_clause(string $kind, array $words, string $flag): array {
    [$open, $secret] = dmd_kw_fields($kind);
    $open = array_map(fn($e) => str_contains($e, '?') ? $e : "$e LIKE ?", $open);
    $secret = array_map(fn($e) => str_contains($e, '?') ? $e : "$e LIKE ?", $secret);
    $parts = []; $p = [];
    foreach ($words as $w) {
        $like = og_like($w);
        $o = implode(' OR ', $open); $s = implode(' OR ', $secret);
        $parts[] = "(($o) OR ($flag.v=1 AND ($s)))";
        $p = array_merge($p, array_fill(0, substr_count($o, '?') + substr_count($s, '?'), $like));
    }
    return [$parts ? implode(' AND ', $parts) : '1=1', $p];
}
/** [sql, params] — is my office on this document's route (the same rule as dmd_on_route, as SQL). Admins: always. */
function dmd_onroute_sql(array $ctx, string $kind): array {
    if ($ctx['admin']) return ['1=1', []];
    $names = $ctx['names'] ?: [''];
    $nm = implode(',', array_fill(0, count($names), '?'));
    [$xin, $xp] = dmr_in(dmr_hist_office('x'), $ctx['aliases']);
    if ($kind === 'ticket') {
        [$cur, $cp] = dmr_in('t.current_office', $ctx['aliases']);
        $sql = "(CAST(t.created_by AS nvarchar(100))=? OR $cur OR t.destination_office IN ($nm)
            OR EXISTS (SELECT 1 FROM ticket_history x WHERE x.ticket_id=t.id AND (CAST(x.entered_by AS nvarchar(100))=? OR $xin OR x.destination_office IN ($nm))))";
        return [$sql, array_merge([$ctx['id']], $cp, $names, [$ctx['id']], $xp, $names)];
    }
    [$cur, $cp] = dmr_in('od.current_office', $ctx['aliases']);
    $dept = $ctx['isSub'] ? $ctx['office'].' (Sub Office)' : $ctx['mainAb'];
    $sql = "(CAST(od.created_by AS nvarchar(100))=? OR $cur OR od.department=?
        OR EXISTS (SELECT 1 FROM office_documents_history x WHERE x.doc_id=od.id AND (CAST(x.entered_by AS nvarchar(100))=? OR $xin OR x.destination_office IN ($nm))))";
    return [$sql, array_merge([$ctx['id']], $cp, [$dept], [$ctx['id']], $xp, $names)];
}
/** [sql, params] of the merged (tickets + office documents) search over every DMTS document. */
function dmd_search_sql(array $ctx, array $words): array {
    $lr = "action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING','COMPLETE','COMPLETED')";
    if (DMD_ROUTE_PRIVACY) { [$onT, $onTp] = dmd_onroute_sql($ctx, 'ticket'); [$onO, $onOp] = dmd_onroute_sql($ctx, 'office_document'); }
    else { $onT = '1=1'; $onTp = []; $onO = '1=1'; $onOp = []; }   // v3.30: every document is searchable by every word
    [$kwT, $kwTp] = dmd_kw_clause('ticket', $words, 'orv');
    [$kwO, $kwOp] = dmd_kw_clause('office_document', $words, 'orv');
    $t = "SELECT ".dmr_cols_ticket('COALESCE(lr.entered_at, t.created_at)', 'NULL', 't.destination_office')." FROM tickets t
            OUTER APPLY (SELECT TOP 1 h.entered_at FROM ticket_history h WHERE h.ticket_id=t.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr
            OUTER APPLY (SELECT CASE WHEN $onT THEN 1 ELSE 0 END AS v) orv
            WHERE t.is_active=1 AND $kwT";
    $o = "SELECT ".dmr_cols_other('COALESCE(lr.entered_at, od.created_at)', 'NULL', "CASE WHEN od.status='IN_TRANSIT' THEN lo.destination_office END")." FROM office_documents od
            OUTER APPLY (SELECT TOP 1 h.entered_at FROM office_documents_history h WHERE h.doc_id=od.id AND h.$lr ORDER BY h.entered_at DESC, h.id DESC) lr
            OUTER APPLY (SELECT TOP 1 h.destination_office FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) lo
            OUTER APPLY (SELECT CASE WHEN $onO THEN 1 ELSE 0 END AS v) orv
            WHERE od.status<>'DELETED' AND $kwO";
    return [$t." UNION ALL ".$o, array_merge($onTp, $kwTp, $onOp, $kwOp)];
}

/** One document for the panel / phone: details, route, files, plus watch / reminder state — redacted when my office is not on its route. */
function dmd_track_full(array $ctx, string $code): array {
    require_once __DIR__.'/dmts_alerts.php';
    $viewAll = in_array('view_all', $ctx['su'] ?? [], true);   // v4.0 phase 2: Super User — view across all offices (deleted records too, read-only)
    $doc = dmr_track($ctx, $code, $viewAll);
    $onRoute = $viewAll || (bool)dmd_on_route($ctx, [['kind'=>$doc['kind'], 'id'=>$doc['id']]]);
    $doc['attachments'] = $onRoute ? dmd_attachments($doc['kind'], $doc['id'], $doc['code']) : [];
    $doc['mine'] = (bool)dmts_one($doc['kind'] === 'ticket' ? 'SELECT 1 AS ok FROM tickets WHERE id=? AND CAST(created_by AS nvarchar(100))=?' : 'SELECT 1 AS ok FROM office_documents WHERE id=? AND CAST(created_by AS nvarchar(100))=?', [$doc['id'], $ctx['id']]);
    try { $mv = dmd_last_moves([$doc]); } catch (DmtsError) { $mv = []; }
    $move = dmd_move($ctx, $doc, $mv[$doc['kind'].':'.$doc['id']] ?? null);
    $doc['lastMove'] = $move; $doc['move'] = $move ? $move['text'] : '';
    $doc['warn'] = $move && $move['mine'] && in_array($move['state'], ['floating', 'transit'], true) && !$doc['done'] ? 'You released this on '.dmd_day($move['at']).'; no office has received it yet.' : '';
    $doc['restricted'] = false;
    if (!$onRoute && DMD_ROUTE_PRIVACY) $doc = dmd_redact_doc($doc);
    $doc = dma_doc_extras($ctx, $doc, $move);
    if (!empty($ctx['su'])) { require_once __DIR__.'/dmts_super.php'; $doc = dms_doc_extras($ctx, $doc); }
    // v4.6.3: Ship Document's box (state, waybill, destination, liaison, whether this person may remove it from shipping); null when it never shipped
    require_once __DIR__.'/dmts_ship.php';
    $doc['ship'] = dsh_doc_info($ctx, $doc['kind'], $doc['id']);
    return $doc;
}

/** What a scanned code lets me do right now, in one call (phone camera). */
function dmd_lookup(array $ctx, string $code): array {
    $code = trim($code);
    if ($code === '' || !preg_match('/^[\w\-]{1,100}$/u', $code)) og_fail('That code is not a DMTS tracking number.', 422);
    if (!dmr_find($code)) return ['code'=>$code, 'found'=>false, 'action'=>'none', 'message'=>'No DMTS document has tracking no. '.mb_substr($code, 0, 60).'.'];
    $d = dmd_track_full($ctx, $code);
    $action = $d['can']['receive'] ? 'receive' : ($d['can']['send'] ? 'send' : 'view');
    $msg = match ($action) {
        'receive' => $d['toMe'] ? 'On its way to '.$ctx['display'].' — receive it now.' : (strtoupper($d['status']) === 'FLOATING' ? 'Floating — any office can receive it.' : 'Ready to receive.'),
        'send' => 'In '.$ctx['display'].' — ready to send.',
        default => $d['done'] ? 'Completed — view only.' : 'View only.',
    };
    return ['code'=>$d['code'], 'found'=>true, 'action'=>$action, 'message'=>$msg, 'can'=>$d['can'] + ['view'=>true], 'toMe'=>$d['toMe'], 'here'=>$d['here'],
        'kind'=>$d['kind'], 'type'=>$d['type'], 'status'=>$d['status'], 'office'=>$d['office'], 'dest'=>$d['dest'], 'move'=>$d['move'], 'restricted'=>$d['restricted'],
        'purpose'=>$d['purpose'], 'payee'=>$d['payee'], 'amount'=>$d['amount'], 'watched'=>$d['watched'] ?? false];
}

/* ======================================================================= one list call */

function dmd_list(array $ctx, string $area, string $tab, string $filter, string $q, int $page, int $size = 25, bool $countOnly = false): array {
    $size = max(10, min(100, $size)); $page = max(1, $page);
    if (dmt_handles($area, $tab)) return dmt_list($ctx, $area, $tab, $filter, $page, $size, $countOnly);   // v3.36: transfers
    if ($area === 'queue' && $tab === 'pending' && $filter === 'followups') return dmd_followups($ctx, $q, $page, $size, true);
    $extra = ''; $xp = []; $order = 'DESC';
    if ($area === 'handled') {
        $r = dmd_handled_sql($ctx, $tab);
        [$sql, $p, $extra, $xp] = $r;
    } elseif ($area === 'my' || $area === 'office') {
        if (!isset(DMD_MY_TABS[$tab]) && !in_array($tab, ['followup', 'for_release'], true)) og_fail('Unknown list.', 400);
        [$sql, $p] = dmd_scope_sql($ctx, $area);
        [$extra, $xp] = dmd_state_where($ctx, $tab, $filter);
    } elseif ($area === 'queue') {
        if (!isset(DMD_QUEUE_TABS[$tab])) og_fail('Unknown list.', 400);
        $r = dmd_queue_sql($ctx, $tab, $filter);
        [$sql, $p] = [$r[0], $r[1]];
        $extra = (string)($r[2] ?? '');
        if ($tab === 'pending' && $filter === 'mine') $xp = dmd_mine_params($ctx);
        elseif (isset($r[3])) $xp = $r[3];
    } elseif ($area === 'act') {
        [$sql, $p, $extra, $xp] = dmd_act_sql($ctx, $tab, $filter);
    } else og_fail('Unknown list.', 400);
    $where = []; $wp = [];
    if ($extra !== '') { $where[] = "($extra)"; $wp = $xp; }
    $q = mb_substr(trim($q), 0, 100);
    if ($q !== '') { $where[] = '(m.code LIKE ? OR m.type LIKE ? OR m.payee LIKE ? OR m.purpose LIKE ?)'; array_push($wp, ...array_fill(0, 4, og_like($q))); }
    $w = $where ? ' WHERE '.implode(' AND ', $where) : '';
    $total = (int)(dmts_one("WITH merged AS ($sql) SELECT COUNT(*) AS n FROM merged m$w", array_merge($p, $wp))['n'] ?? 0);
    if ($countOnly) return ['rows'=>[], 'total'=>$total, 'page'=>1, 'pageSize'=>$size, 'more'=>false];
    $rows = dmts_all("WITH merged AS ($sql) SELECT m.* FROM merged m$w ORDER BY m.act_at $order, m.code $order, m.kind, m.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge($p, $wp, [($page - 1) * $size, $size]));
    return ['rows'=>dmd_decorate($ctx, array_map('dmd_row', $rows)), 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total];
}
function dmd_row(array $r): array {
    $x = dmr_row($r);
    $x['ticketType'] = (string)($r['ticket_type'] ?? '');
    if (array_key_exists('lr_at', $r) && $r['lr_at']) $x['heldMinutes'] = in_array(strtoupper((string)$r['lr_action']), ['CREATE','CREATED','IN','RECEIVE'], true) ? max(0, (int)((time() - strtotime((string)$r['lr_at'])) / 60)) : null;
    elseif (in_array($x['status'], ['IN_OFFICE','RECEIVED','CREATED'], true) && $x['at']) $x['heldMinutes'] = max(0, (int)((time() - strtotime($x['at'])) / 60));
    return $x;
}
/** The five "Action required" numbers (and the sub-tab badges). A count the server cannot compute is null, never 0. */
function dmd_counts(array $ctx): array {
    $one = static function (callable $f) { try { return $f(); } catch (Throwable $e) { error_log('OG DMTS count: '.$e->getMessage()); return null; } };
    $n = static fn(string $area, string $tab, string $filter = '') => dmd_list($ctx, $area, $tab, $filter, '', 1, 10, true)['total'];
    return [
        'incoming'=>$one(fn() => $n('queue', 'incoming')), 'floating'=>$one(fn() => $n('queue', 'incoming', 'floating')),
        'overdue'=>$one(fn() => $n('queue', 'pending', 'overdue')), 'awaiting'=>$one(fn() => $n('queue', 'released', 'pending')),
        'followups'=>$one(fn() => dmd_followups($ctx, '', 1, 10, true, true)['total']),
        'myFollowup'=>$one(fn() => $n('my', 'followup')), 'officeFollowup'=>$one(fn() => $n('office', 'followup')),
        'myForRelease'=>$one(fn() => $n('my', 'for_release')),
        // v3.31: sidebar numbers (blue = total, red = overdue)
        'myProcessing'=>$one(fn() => $n('my', 'processing')), 'myProcessingFollowup'=>$one(fn() => $n('my', 'processing', 'followup')),
        'officeProcessing'=>$one(fn() => $n('office', 'processing')), 'officeOverdue'=>$one(fn() => $n('office', 'processing', 'overdue')),
        'pending'=>$one(fn() => $n('queue', 'pending')),
        'transferIncoming'=>$one(fn() => dmt_incoming_count($ctx)),
        'myTransferPending'=>$one(fn() => dmt_sent_pending_count($ctx)),
        'myPending'=>$one(fn() => $n('act', 'pending')),
        'actReceived'=>$one(fn() => $n('act', 'pending')), 'actReceivedOverdue'=>$one(fn() => $n('act', 'pending', 'overdue')),
        'watching'=>$one(function () use ($ctx) { require_once __DIR__.'/dmts_alerts.php'; return dma_watch_count($ctx); }),
    ];
}

/** v3.32: the number beside each page tab and each filter chip of the list on screen (same rules as the list itself). A count the server cannot compute is null. */
function dmd_tab_counts(array $ctx, string $area, string $tab): array {
    $keys = [];
    if (($area === 'my' || $area === 'office') && $tab === 'created') $keys = ['', 'in_office', 'released', 'released-pending', 'released-confirmed'];
    elseif (($area === 'my' || $area === 'office') && $tab === 'processing') $keys = ['', 'followup'];
    elseif ($area === 'queue' && $tab === 'incoming') $keys = ['', 'floating'];
    elseif ($area === 'queue' && $tab === 'pending') $keys = ['', 'overdue', 'followups', 'red'];
    elseif ($area === 'queue' && $tab === 'released') $keys = ['pending', 'confirmed'];
    elseif ($area === 'act' && ($tab === 'pending' || $tab === 'received')) $keys = ['', 'overdue', 'followup'];
    elseif ($area === 'act' && $tab === 'released') $keys = ['pending', 'confirmed', 'history'];
    elseif (($area === 'my' || $area === 'act') && $tab === 'transferred') $keys = ['', 'accepted', 'pending'];
    $out = [];
    foreach ($keys as $k) {
        try { $out[$k] = (int)dmd_list($ctx, $area, $tab, $k, '', 1, 10, true)['total']; }
        catch (Throwable $e) { error_log('OG DMTS tab count: '.$e->getMessage()); $out[$k] = null; }
    }
    return $out;
}
/** A list page for the screen: the rows plus, when asked (counts=1), the numbers for its tabs and chips. */
function dmd_list_page(array $ctx, string $area, string $tab, string $filter, string $q, int $page, int $size, bool $withCounts): array {
    $r = dmd_list($ctx, $area, $tab, $filter, $q, $page, $size);
    if ($withCounts) $r['tabCounts'] = dmd_tab_counts($ctx, $area, $tab);
    return $r;
}

/* ======================================================================= v3.35: My Actions (documents of other departments that I received) */

/** Rows of the merged list that came into our office from another department (an OUT row from an office that is not ours). */
function dmd_from_other_sql(array $ctx): array {
    [$inT, $pT] = dmr_in(dmr_hist_office('o'), $ctx['aliases']);
    [$inO, $pO] = dmr_in(dmr_hist_office('o'), $ctx['aliases']);
    $t = "EXISTS (SELECT 1 FROM ticket_history o WHERE o.ticket_id=m.id AND o.action IN ('OUT','OUTGOING') AND NOT ($inT))";
    $d = "EXISTS (SELECT 1 FROM office_documents_history o WHERE o.doc_id=m.id AND o.action IN ('OUT','OUTGOING') AND NOT ($inO))";
    return ["((m.kind='ticket' AND $t) OR (m.kind='office_document' AND $d))", array_merge($pT, $pO)];
}
/** My Actions · Received: held by me, from another department. · Released: released by us after I received it from another department. */
/** v3.38: Transaction History · every document I released (entered by me), kept for good; the current holder and status are shown as they are. */
function dmd_history_sql(array $ctx): array {
    $th = dmr_hist_office('th'); $oh = dmr_hist_office('oh');
    return ["SELECT ".dmr_cols_ticket('out_event.entered_at', 'out_event.office', 'out_event.destination_office')." FROM tickets t
            CROSS APPLY (SELECT TOP 1 th.entered_at, th.destination_office, $th AS office FROM ticket_history th WHERE th.ticket_id=t.id AND th.action='OUTGOING' AND CAST(th.entered_by AS nvarchar(100))=? ORDER BY th.entered_at DESC, th.id DESC) out_event
            WHERE t.is_active=1
            UNION ALL
            SELECT ".dmr_cols_other('office_out.entered_at', 'office_out.office', 'office_out.destination_office')." FROM office_documents od
            CROSS APPLY (SELECT TOP 1 oh.entered_at, oh.destination_office, $oh AS office FROM office_documents_history oh WHERE oh.doc_id=od.id AND oh.action IN ('OUTGOING','OUT') AND CAST(oh.entered_by AS nvarchar(100))=? ORDER BY oh.entered_at DESC, oh.id DESC) office_out",
        [(string)$ctx['id'], (string)$ctx['id']], '', []];
}
function dmd_act_sql(array $ctx, string $tab, string $filter): array {
    [$from, $fromP] = dmd_from_other_sql($ctx);
    if ($tab === 'received') $tab = 'pending';   // v3.39: My Actions > Received was merged into Pending (old links still work)
    if ($tab === 'pending') {       // v3.39: one list · every document I hold in our office (from another department, created here, or transferred to me)
        [$sql, $p] = dmr_queue_sql('received', $ctx);
        $mine = dmd_queue_sql($ctx, 'pending', 'mine');     // held by me (3 placeholders)
        $extra = '('.$mine[2].')';
        $xp = dmd_mine_params($ctx);
        if ($filter === 'overdue') $extra .= ' AND DATEDIFF(minute, m.act_at, GETDATE())>='.DMD_AGING_MINUTES;
        if ($filter === 'followup') {   // another department tagged a follow-up on it
            [$fromIn, $fromInP] = dmr_in("COALESCE(CAST(dn.from_office AS nvarchar(400)),'')", $ctx['aliases']);
            $extra .= " AND EXISTS (SELECT 1 FROM document_notifications dn WHERE dn.tracking_number=m.code AND dn.subject LIKE 'DMTS follow-up%' AND NOT ($fromIn))";
            $xp = array_merge($xp, $fromInP);
        }
        return [$sql, $p, $extra, $xp];
    }
    if ($tab === 'released') {
        // v3.38: Transaction History = every document I released, whatever happened after (no status or receipt filter).
        if ($filter === 'history') return dmd_history_sql($ctx);
        // v3.39: the release must be one I entered (not a co-worker's release in our office).
        [$sql, $p] = dmd_history_sql($ctx);
        $recv = "((m.kind='ticket' AND EXISTS (SELECT 1 FROM ticket_history r WHERE r.ticket_id=m.id AND r.action IN ('IN','RECEIVE') AND CAST(r.entered_by AS nvarchar(100))=?))
            OR (m.kind='office_document' AND EXISTS (SELECT 1 FROM office_documents_history r WHERE r.doc_id=m.id AND r.action IN ('IN','RECEIVE') AND CAST(r.entered_by AS nvarchar(100))=?)))";
        // v3.38: Pending Receipt = my release is still the latest movement and the next office has not received it.
        // Receipt Confirmed = the next office received it after my release (even if they released it further).
        $moved = "(EXISTS (SELECT 1 FROM ticket_history x WHERE m.kind='ticket' AND x.ticket_id=m.id AND x.action IN ('IN','RECEIVE','OUTGOING') AND x.entered_at>m.act_at)
            OR EXISTS (SELECT 1 FROM office_documents_history x WHERE m.kind='office_document' AND x.doc_id=m.id AND x.action IN ('IN','RECEIVE','OUTGOING') AND x.entered_at>m.act_at))";
        $received = "(EXISTS (SELECT 1 FROM ticket_history x WHERE m.kind='ticket' AND x.ticket_id=m.id AND x.action IN ('IN','RECEIVE') AND x.entered_at>m.act_at)
            OR EXISTS (SELECT 1 FROM office_documents_history x WHERE m.kind='office_document' AND x.doc_id=m.id AND x.action IN ('IN','RECEIVE') AND x.entered_at>m.act_at))";
        $ext = $filter === 'confirmed' ? "$received" : "(NOT $moved AND m.status IN ('IN_TRANSIT','FLOATING'))";
        return [$sql, $p, "($ext) AND ($from) AND $recv", array_merge($fromP, [$ctx['id'], $ctx['id']])];
    }
    og_fail('Unknown list.', 400);
}

/* ======================================================================= follow-ups (DMTS compat/document_reminders.php) */

function dmd_followups(array $ctx, string $q, int $page, int $size, bool $pendingOnly = false, bool $countOnly = false): array {
    [$tHere, $tP] = dmr_in('t.current_office', $ctx['aliases']);
    [$oHere, $oP] = dmr_in('od.current_office', $ctx['aliases']);
    $still = "CASE WHEN EXISTS (SELECT 1 FROM tickets t WHERE t.tracking_number=dn.tracking_number AND t.is_active=1 AND ISNULL(t.completed,0)=0 AND $tHere)
                     OR EXISTS (SELECT 1 FROM office_documents od WHERE od.tracking_number=dn.tracking_number AND od.status IN ('CREATED','RECEIVED','IN_OFFICE') AND $oHere) THEN 1 ELSE 0 END";
    // v3.34: office-wide. Follow-ups tagged by OTHER departments (not our office) on documents that are in our office now.
    [$fromIn, $fromP] = dmr_in("COALESCE(CAST(dn.from_office AS nvarchar(400)),'')", $ctx['aliases']);
    $base = "SELECT dn.id, dn.tracking_number, dn.from_user_name, dn.from_office, CAST(dn.message AS nvarchar(max)) AS message, dn.created_at, $still AS pending
        FROM document_notifications dn WHERE dn.subject LIKE 'DMTS follow-up%' AND NOT ($fromIn)";
    $p = array_merge($tP, $oP, $fromP);
    $w = []; $wp = [];
    if ($pendingOnly) $w[] = 'f.pending=1';
    $q = mb_substr(trim($q), 0, 100);
    if ($q !== '') { $w[] = '(f.tracking_number LIKE ? OR f.from_user_name LIKE ? OR f.message LIKE ?)'; array_push($wp, og_like($q), og_like($q), og_like($q)); }
    $ws = $w ? ' WHERE '.implode(' AND ', $w) : '';
    $total = (int)(dmts_one("WITH f AS ($base) SELECT COUNT(*) AS n FROM f$ws", array_merge($p, $wp))['n'] ?? 0);
    if ($countOnly) return ['rows'=>[], 'total'=>$total, 'page'=>1, 'pageSize'=>$size, 'more'=>false];
    $rows = dmts_all("WITH f AS ($base) SELECT f.* FROM f$ws ORDER BY f.pending DESC, f.created_at DESC, f.id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, $wp, [($page - 1) * $size, $size]));
    return ['rows'=>array_map(fn($r) => ['followup'=>true, 'id'=>(int)$r['id'], 'code'=>(string)$r['tracking_number'], 'from'=>(string)$r['from_user_name'], 'fromOffice'=>(string)$r['from_office'],
        'message'=>(string)$r['message'], 'at'=>$r['created_at'] ? substr((string)$r['created_at'], 0, 19) : null, 'pending'=>(int)$r['pending'] === 1], $rows),
        'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'more'=>$page * $size < $total];
}
/** Who holds a document now (DMTS dmts_reminder_receipts_sql): the person whose receipt or creation is the latest route step in the current office. */
function dmd_holder(string $kind, string $code): ?array {
    $ticket = $kind === 'ticket';
    [$table, $history, $fk, $status] = $ticket ? ['tickets', 'ticket_history', 'ticket_id', 'current_status'] : ['office_documents', 'office_documents_history', 'doc_id', 'status'];
    $active = $ticket ? "d.is_active=1 AND ISNULL(d.completed,0)=0 AND d.current_status='IN_OFFICE'" : "d.status IN ('CREATED','RECEIVED','IN_OFFICE')";
    return dmts_one("SELECT d.id, d.tracking_number, CAST(d.created_by AS nvarchar(100)) AS created_by, d.current_office,
            CAST(COALESCE(h.entered_by,d.created_by) AS nvarchar(100)) AS holder_id, COALESCE(u.full_name,'Receiving employee') AS holder_name,
            COALESCE(h.office_ab,d.current_office) AS holder_office, COALESCE(h.id,0) AS receipt_id, COALESCE(h.entered_at,d.created_at) AS received_at,
            DATEDIFF(minute,COALESCE(h.entered_at,d.created_at),GETDATE()) AS aging_minutes
        FROM $table d
        OUTER APPLY (SELECT TOP 1 r.id,r.entered_by,r.office_ab,r.entered_at,r.action FROM $history r WHERE r.$fk=d.id AND r.action IN ('CREATE','CREATED','IN','RECEIVE','OUT','OUTGOING') ORDER BY r.entered_at DESC,r.id DESC) h
        LEFT JOIN users u ON u.id=COALESCE(h.entered_by,d.created_by)
        WHERE d.tracking_number=? AND $active AND d.current_office IS NOT NULL AND h.action IN ('CREATE','CREATED','IN','RECEIVE')
          AND (h.office_ab=d.current_office OR h.office_ab+' (Sub Office)'=d.current_office)", [$code]);
}
function dmd_followup_target(array $ctx, string $code): array {
    $f = dmr_find($code);
    if (!$f) og_fail('No DMTS document has that tracking number.', 404);
    $h = dmd_holder($f['kind'], trim($code));
    if (!$h) og_fail('This document has no active receiver. It may be outgoing, floating, completed, cancelled or deleted.', 409);
    if ((string)$h['holder_id'] === (string)$ctx['id']) og_fail('You are the current receiver. This document will appear in your aging notice when due.', 409);
    if ((string)$h['created_by'] !== (string)$ctx['id'] && !$ctx['admin']) {
        $table = $f['kind'] === 'ticket' ? 'ticket_history' : 'office_documents_history'; $fk = $f['kind'] === 'ticket' ? 'ticket_id' : 'doc_id';
        if (!dmts_one("SELECT TOP 1 id FROM $table WHERE $fk=? AND CAST(entered_by AS nvarchar(100))=?", [$h['id'], $ctx['id']])) og_fail('Only the creator, a routing participant or an administrator can follow up this document.', 403);
    }
    return ['kind'=>$f['kind'], 'holder'=>(string)$h['holder_name'], 'holderOffice'=>(string)$h['holder_office'], 'receiptId'=>(string)$h['receipt_id'],
        'agingDays'=>max(0, intdiv((int)$h['aging_minutes'], 1440)), 'receivedAt'=>substr((string)$h['received_at'], 0, 19)];
}
/** dmts_send_followup: one follow-up per sender, receiver and document per day; becomes a DMTS conversation. */
function dmd_followup_send(array $ctx, string $code, string $receiptId, string $message): string {
    $code = trim($code); $message = trim($message);
    if ($code === '' || mb_strlen($code) > 255 || mb_strlen($message) > 2000) og_fail('Invalid tracking number or a message over 2,000 characters.', 422);
    return dmts_tx(function () use ($ctx, $code, $receiptId, $message) {
        $f = dmr_find($code);
        if (!$f) og_fail('No DMTS document has that tracking number.', 404);
        dmd_exec($f['kind'] === 'ticket' ? 'SELECT id FROM tickets WITH (UPDLOCK, HOLDLOCK) WHERE id=?' : 'SELECT id FROM office_documents WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$f['id']]);
        $h = dmd_holder($f['kind'], $code);
        if (!$h) og_fail('This document has no active receiver any more.', 409);
        if ((string)$h['holder_id'] === (string)$ctx['id']) og_fail('You are the current receiver.', 409);
        if ($receiptId !== (string)$h['receipt_id']) og_fail('The receiver changed. Open Follow up again to confirm the new recipient.', 409);
        $subject = 'DMTS follow-up ['.$f['kind'].'] '.$code;
        $dup = dmts_one("SELECT TOP 1 id FROM document_notifications WHERE tracking_number=? AND CAST(from_user_id AS nvarchar(100))=? AND CAST(to_user_id AS nvarchar(100))=? AND subject=?
            AND created_at>=DATEADD(minute,DATEDIFF(minute,GETDATE(),GETUTCDATE()),CONVERT(datetime,CONVERT(date,GETDATE())))
            AND created_at>=DATEADD(minute,DATEDIFF(minute,GETDATE(),GETUTCDATE()),?) ORDER BY id DESC", [$code, $ctx['id'], $h['holder_id'], $subject, str_replace(' ', 'T', substr((string)$h['received_at'], 0, 19))]);   // ISO 8601: language-neutral for datetime
        if ($dup) return 'A follow-up was already sent to this receiver today.';
        $days = max(0, intdiv((int)$h['aging_minutes'], 1440));
        $body = 'Reminder: '.$code.' has been at your office for '.$days.' day(s) since receipt. Please review and transmit it when ready.'.($message !== '' ? "\n\n".$message : '');
        $row = dmts_one('INSERT INTO document_notifications (tracking_number,from_user_id,from_user_name,from_office,to_user_id,to_user_name,to_office,subject,message,conversation_id,is_conversation_starter,created_at)
            OUTPUT INSERTED.id AS id VALUES(?,?,?,?,?,?,?,?,?,NULL,1,GETUTCDATE())',
            [$code, $ctx['id'], $ctx['name'], $ctx['display'], $h['holder_id'], $h['holder_name'], $h['holder_office'], $subject, $body]);
        if (!$row) throw new DmtsError('DMTS did not return the follow-up.');
        dmd_exec('UPDATE document_notifications SET conversation_id=id WHERE id=?', [(int)$row['id']]);
        return 'Follow-up sent to '.$h['holder_name'].'. It stays in their reminders while the document remains in their office.';
    });
}

/* ======================================================================= create (DMTS create_ticket / travel_reimbursement / office_documents_crud) */

/** generateTrackingNumberWithIdentifier: OFFICE-X-YYMMDD-NNN, one daily counter per office shared by all letters. Call inside dmts_tx. */
function dmd_tracking(string $officeAb, string $letter): string {
    $officeAb = strtoupper(trim($officeAb));
    if ($officeAb === '') og_fail('Your DMTS account has no office.', 409);
    $key = (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('ymd');
    $row = dmts_one("MERGE tracking_sequence WITH (HOLDLOCK) AS target USING (SELECT ? AS office_ab, ? AS date_key) AS src
        ON target.office_ab=src.office_ab AND target.date_key=src.date_key
        WHEN MATCHED THEN UPDATE SET last_number=target.last_number+1, updated_at=GETDATE()
        WHEN NOT MATCHED THEN INSERT (office_ab,date_key,last_number) VALUES (src.office_ab,src.date_key,1)
        OUTPUT inserted.last_number AS n;", [$officeAb, $key]);
    if (!$row) throw new DmtsError('DMTS did not return a tracking sequence.');
    return $officeAb.'-'.$letter.'-'.$key.'-'.str_pad((string)$row['n'], 3, '0', STR_PAD_LEFT);
}
function dmd_bin(?string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
function dmd_text(array $d, string $k, int $max): string { $v = $d[$k] ?? ''; return is_scalar($v) ? mb_substr(trim((string)$v), 0, $max) : ''; }
function dmd_amount(mixed $v, bool $required): ?float {
    $s = is_scalar($v) ? str_replace([',', ' ', '₱'], '', trim((string)$v)) : '';
    if ($s === '') { if ($required) og_fail('Enter the amount.', 422); return null; }
    if (!is_numeric($s) || (float)$s < 0 || (float)$s > 999999999999) og_fail('The amount is not a valid number.', 422);
    return round((float)$s, 2);
}
/** A file uploaded earlier in this sign-in (raw body, one per request), read once. */
function dmd_upload_take(array $user, string $id, string $label, bool $required, array $types = []): ?array {
    if ($id === '') { if ($required) og_fail("Attach the $label.", 422); return null; }
    if (!preg_match('/^[a-f0-9-]{36}$/', $id)) og_fail("Attach the $label again.", 422);
    $row = og_one("SELECT Name FROM dbo.OGJO_Uploads WHERE Id=? AND Kind='dmts' AND ActorId=?", [$id, (string)$user['id']]);
    if (!$row) og_fail("The $label upload expired. Attach it again.", 422);
    $st = og_query('SELECT Content FROM dbo.OGJO_Uploads WHERE Id=?', [$id]);
    sqlsrv_fetch($st); $bytes = (string)sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY)); sqlsrv_free_stmt($st);
    $mime = dmd_sniff($bytes);
    if ($types && !in_array($mime, $types, true)) og_fail("The $label must be JPG, PNG or PDF.", 422);
    return ['id'=>$id, 'name'=>mb_substr((string)$row['Name'], 0, 250), 'bytes'=>$bytes, 'mime'=>$mime, 'size'=>strlen($bytes)];
}
function dmd_upload_store(array $user, string $name, string $bytes): string {
    if ($bytes === '' || strlen($bytes) > DMD_FILE_MAX) og_fail('Each file can be up to 5 MB (DMTS limit).', 413);
    $id = bin2hex(random_bytes(16)); $id = substr($id, 0, 8).'-'.substr($id, 8, 4).'-'.substr($id, 12, 4).'-'.substr($id, 16, 4).'-'.substr($id, 20, 12);
    og_exec("DELETE dbo.OGJO_Uploads WHERE Kind='dmts' AND CreatedAt < DATEADD(hour, -6, SYSUTCDATETIME())");
    og_exec("INSERT dbo.OGJO_Uploads(Id,Kind,Name,Content,ActorId) VALUES(?,'dmts',?,?,?)", [$id, mb_substr(basename($name), 0, 200), dmd_bin($bytes), (string)$user['id']]);
    return $id;
}
function dmd_upload_drop(array $ids): void { foreach ($ids as $id) if ($id) og_exec("DELETE dbo.OGJO_Uploads WHERE Id=? AND Kind='dmts'", [$id]); }
function dmd_sniff(string $b): string {
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG")) return 'image/png';
    if (str_starts_with($b, '%PDF')) return 'application/pdf';
    return 'application/octet-stream';
}
/** Purchase Request (create_ticket.php, ticket_type procurement): PPMP, market scoping and PR files are required. */
/* v4.0 phase 2: $within (optional) runs inside the same DMTS transaction with the new document — used to record a
   Super User "create for another office" (route note + audit) so the document never exists without its audit row. */
function dmd_create_pr(array $ctx, array $user, array $d, ?callable $within = null): array {
    $amount = dmd_amount($d['amount'] ?? '', false);
    $purpose = dmd_text($d, 'purpose', 4000);
    $files = [];
    foreach (['ppmp'=>'PPMP', 'market_scoping'=>'market scoping', 'pr'=>'Purchase Request file'] as $k => $label) $files[$k] = dmd_upload_take($user, dmd_text($d['files'] ?? [], $k, 40), $label, true);
    $res = dmts_tx(function () use ($ctx, $amount, $purpose, $files, $within) {
        $code = dmd_tracking($ctx['office'], 'P');
        $row = dmts_one("INSERT INTO tickets (tracking_number, transaction_type, amount, purpose, created_by, current_office, ticket_type, procurement_step, attachment_name, attachment_data, current_status)
            OUTPUT INSERTED.id AS id VALUES (?, 'PR', ?, ?, ?, ?, 'procurement', 1, NULL, ?, 'IN_OFFICE')",
            [$code, $amount, $purpose !== '' ? $purpose : null, $ctx['id'], $ctx['display'], dmd_bin(null)]);
        if (!$row) throw new DmtsError('DMTS did not return the new ticket.');
        foreach ($files as $type => $f) dmd_exec('INSERT INTO ticket_attachments (ticket_id, file_name, file_data, attachment_type, uploaded_by) VALUES (?, ?, ?, ?, ?)',
            [(int)$row['id'], $f['name'], dmd_bin($f['bytes']), $type, $ctx['id']]);
        dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, entered_at) VALUES (?, ?, 'IN', ?, ?, GETDATE())", [(int)$row['id'], $ctx['display'], $ctx['id'], $ctx['name']]);
        dmd_exec('UPDATE tickets SET created_by_username=? WHERE tracking_number=?', [$ctx['username'], $code]);
        $made = ['code'=>$code, 'kind'=>'ticket', 'id'=>(int)$row['id']];
        if ($within) $within($made);
        return $made;
    });
    dmd_upload_drop(array_column($files, 'id'));
    return $res;
}
/** Travel Reimbursement (travel_reimbursement.php?action=create): a travel_reimbursements row and a routed ticket, OFFICE-T-…. */
function dmd_create_travel(array $ctx, array $user, array $d, ?callable $within = null): array {
    $U = static fn(string $k, int $max) => mb_strtoupper(dmd_text($d, $k, $max));
    $from = dmd_text($d, 'travel_from_date', 10); $to = dmd_text($d, 'travel_to_date', 10);
    $reason = dmd_text($d, 'reason_for_travel', 200); if ($reason === 'Other') $reason = dmd_text($d, 'reason_other', 200);
    $reason = mb_strtoupper($reason); $title = $U('title_activity', 500);
    $errors = [];
    if ($from === '') $errors[] = 'Travel From Date is required'; if ($to === '') $errors[] = 'Travel To Date is required';
    if ($reason === '') $errors[] = 'Reason for Travel is required'; if ($title === '') $errors[] = 'Title of Activity is required';
    foreach ([$from, $to] as $dt) if ($dt !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $dt)) { $errors[] = 'Invalid date format'; break; }
    if ($from !== '' && $to !== '' && $from > $to) $errors[] = 'Travel From Date must be before Travel To Date';
    $payee = ''; $payeeId = (int)($d['payee_id'] ?? 0);
    if ($payeeId > 0) {
        try { $h = og_one('SELECT LastName, FirstName, MiddleName, ExtensionName FROM UsersProfile WHERE PersonalInfoId=? AND is_active=1', [$payeeId], 'hrmis'); } catch (Throwable) { $h = null; }
        if ($h) $payee = mb_strtoupper(trim(trim(($h['FirstName'] ?? '').' '.($h['MiddleName'] ?? '').' '.($h['LastName'] ?? '')).(($h['ExtensionName'] ?? '') ? ' '.$h['ExtensionName'] : '')));
    }
    if ($payee === '') $payee = $U('payee', 300);
    if ($payee === '') $errors[] = 'Payee is required';
    if ($errors) og_fail(implode(', ', $errors).'.', 422);
    $amount = dmd_amount($d['amount'] ?? '', true);
    $purpose = $U('purpose', 4000);
    $loc = []; foreach (['from', 'to'] as $s) foreach (['region', 'province', 'citymun'] as $lvl) { $loc[$s.'_'.$lvl.'_code'] = $U($s.'_'.$lvl.'_code', 20) ?: null; $loc[$s.'_'.$lvl.'_desc'] = $U($s.'_'.$lvl.'_desc', 200) ?: null; }
    $fund = ['id'=>(int)($d['source_of_fund_office_id'] ?? 0) ?: null, 'name'=>$U('source_of_fund_office_name', 300) ?: null, 'ab'=>$U('source_of_fund_office_ab', 50) ?: null, 'code'=>$U('source_of_fund_office_code', 50) ?: null];
    $types = ['image/jpeg', 'image/png', 'application/pdf'];
    $itin = dmd_upload_take($user, dmd_text($d['files'] ?? [], 'itinerary', 40), 'itinerary', false, $types);
    $order = dmd_upload_take($user, dmd_text($d['files'] ?? [], 'travel_order', 40), 'travel order', false, $types);
    $res = dmts_tx(function () use ($ctx, $from, $to, $reason, $title, $loc, $fund, $amount, $payee, $purpose, $itin, $order, $within) {
        $code = dmd_tracking($ctx['office'], 'T');
        $cols = ['tracking_number'=>$code, 'travel_from_date'=>$from, 'travel_to_date'=>$to, 'reason_for_travel'=>$reason, 'title_activity'=>$title] + $loc + [
            'source_of_fund_office_id'=>$fund['id'], 'source_of_fund_office_name'=>$fund['name'], 'source_of_fund_office_ab'=>$fund['ab'], 'source_of_fund_office_code'=>$fund['code'],
            'amount'=>$amount, 'payee'=>$payee, 'purpose'=>$purpose, 'created_by'=>$ctx['id'], 'created_by_name'=>$ctx['name'], 'created_by_username'=>$ctx['username'],
            'current_office'=>$ctx['display'], 'current_status'=>'IN_OFFICE'];
        if (dmts_one("SELECT COL_LENGTH('travel_reimbursements','transaction_type') AS n")['n'] ?? null) $cols['transaction_type'] = 'TRAVEL';
        if (dmts_one("SELECT COL_LENGTH('travel_reimbursements','ticket_type') AS n")['n'] ?? null) $cols['ticket_type'] = 'travel reimbursement';
        foreach (['itinerary'=>$itin, 'travel_order'=>$order] as $p => $f) {
            $cols[$p.'_file_name'] = $f['name'] ?? null; $cols[$p.'_file_data'] = $f ? base64_encode($f['bytes']) : null;
            $cols[$p.'_file_mime'] = $f['mime'] ?? null; $cols[$p.'_file_size'] = $f['size'] ?? null;
        }
        dmd_exec('INSERT INTO travel_reimbursements ('.implode(', ', array_keys($cols)).') VALUES ('.implode(', ', array_fill(0, count($cols), '?')).')', array_values($cols));
        $row = dmts_one("INSERT INTO tickets (tracking_number, amount, purpose, created_by, current_office, ticket_type, current_status, created_by_username, payee, transaction_type)
            OUTPUT INSERTED.id AS id VALUES (?, ?, ?, ?, ?, 'travel reimbursement', 'IN_OFFICE', ?, ?, 'TRAVEL')",
            [$code, $amount, $purpose !== '' ? $purpose : $reason, $ctx['id'], $ctx['display'], $ctx['username'], $payee]);
        if (!$row) throw new DmtsError('DMTS did not return the new ticket.');
        dmd_exec("INSERT INTO ticket_history (ticket_id, office_ab, action, entered_by, entered_by_name, entered_at) VALUES (?, ?, 'IN', ?, ?, GETDATE())", [(int)$row['id'], $ctx['display'], $ctx['id'], $ctx['name']]);
        $made = ['code'=>$code, 'kind'=>'ticket', 'id'=>(int)$row['id']];
        if ($within) $within($made);
        return $made;
    });
    dmd_upload_drop(array_filter([$itin['id'] ?? null, $order['id'] ?? null]));
    return $res;
}
/** Other Document (office_documents_crud.php create). DMTS numbers it with the same generator as a PR (OFFICE-P-…). */
function dmd_create_other(array $ctx, array $d, ?callable $within = null): array {
    $v = []; foreach (['document_type'=>200, 'document_number'=>200, 'document_title'=>1000, 'requested_action'=>1000, 'contact_person'=>200, 'contact_number'=>100, 'description'=>4000, 'remarks'=>2000] as $k => $max) $v[$k] = dmd_text($d, $k, $max);
    if ($v['document_type'] === '') og_fail('Choose or type the document type.', 422);
    if ($v['document_title'] === '') og_fail('Enter the document title.', 422);
    $deadline = dmd_text($d, 'deadline_date', 10);
    if ($deadline !== '' && !preg_match('/^\d{4}-\d{2}-\d{2}$/', $deadline)) og_fail('The deadline is not a valid date.', 422);
    $department = $ctx['isSub'] ? $ctx['office'].' (Sub Office)' : $ctx['mainAb'];
    return dmts_tx(function () use ($ctx, $v, $deadline, $department, $within) {
        $code = dmd_tracking($ctx['office'], 'P');
        $row = dmts_one("INSERT INTO office_documents (tracking_number, document_type, document_number, document_title, requested_action, deadline_date, contact_person, contact_number, description,
                created_by, created_by_name, department, current_office, status, created_at)
            OUTPUT INSERTED.id AS id VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,'CREATED',GETDATE())",
            [$code, $v['document_type'], $v['document_number'], $v['document_title'], $v['requested_action'], $deadline !== '' ? $deadline : null, $v['contact_person'], $v['contact_number'], $v['description'],
             $ctx['id'], $ctx['name'], $department, $department]);
        if (!$row) throw new DmtsError('DMTS did not return the new document.');
        dmd_exec("INSERT INTO office_documents_history (doc_id, office_ab, action, entered_by, remarks, entered_at) VALUES (?, ?, 'CREATE', ?, ?, GETDATE())", [(int)$row['id'], $department, $ctx['id'], $v['remarks']]);
        $made = ['code'=>$code, 'kind'=>'office_document', 'id'=>(int)$row['id']];
        if ($within) $within($made);
        return $made;
    });
}

/* ======================================================================= attachments and lookups */

function dmd_attachments(string $kind, int $id, string $code): array {
    if ($kind !== 'ticket') return [];
    $out = array_map(fn($r) => ['src'=>'ta', 'id'=>(int)$r['id'], 'name'=>(string)$r['file_name'], 'type'=>(string)$r['attachment_type']],
        dmts_all('SELECT id, file_name, attachment_type FROM ticket_attachments WHERE ticket_id=? ORDER BY id', [$id]));
    $t = dmts_one("SELECT CASE WHEN attachment_data IS NULL THEN 0 ELSE 1 END AS has, attachment_name FROM tickets WHERE id=?", [$id]);
    if ($t && (int)$t['has'] === 1) $out[] = ['src'=>'tk', 'id'=>$id, 'name'=>(string)($t['attachment_name'] ?: 'Attachment'), 'type'=>'attachment'];
    $tr = dmts_one("SELECT TOP 1 id, itinerary_file_name, travel_order_file_name FROM travel_reimbursements WHERE tracking_number=? ORDER BY id DESC", [$code]);
    if ($tr) {
        if ((string)$tr['itinerary_file_name'] !== '') $out[] = ['src'=>'tri', 'id'=>(int)$tr['id'], 'name'=>(string)$tr['itinerary_file_name'], 'type'=>'itinerary'];
        if ((string)$tr['travel_order_file_name'] !== '') $out[] = ['src'=>'tro', 'id'=>(int)$tr['id'], 'name'=>(string)$tr['travel_order_file_name'], 'type'=>'travel order'];
    }
    return $out;
}
/** Bytes of one attachment — only when the person may see the document (it is in one of their lists, or they routed it). */
function dmd_attachment_bytes(array $ctx, string $src, int $id): array {
    switch ($src) {
        case 'ta': $r = dmts_one('SELECT a.ticket_id, a.file_name, t.tracking_number FROM ticket_attachments a JOIN tickets t ON t.id=a.ticket_id WHERE a.id=?', [$id]); $sql = 'SELECT file_data FROM ticket_attachments WHERE id=?'; $b64 = false; break;
        case 'tk': $r = dmts_one('SELECT id AS ticket_id, attachment_name AS file_name, tracking_number FROM tickets WHERE id=?', [$id]); $sql = 'SELECT attachment_data FROM tickets WHERE id=?'; $b64 = false; break;
        case 'tri': case 'tro':
            $col = $src === 'tri' ? 'itinerary' : 'travel_order';
            $r = dmts_one("SELECT tr.{$col}_file_name AS file_name, tr.tracking_number, t.id AS ticket_id FROM travel_reimbursements tr LEFT JOIN tickets t ON t.tracking_number=tr.tracking_number WHERE tr.id=?", [$id]);
            $sql = "SELECT {$col}_file_data FROM travel_reimbursements WHERE id=?"; $b64 = true; break;
        default: og_fail('Unknown file.', 400);
    }
    if (!$r) og_fail('File not found.', 404);
    if (!dmd_may_see($ctx, 'ticket', (int)$r['ticket_id'])) og_fail('This document is not in your office\'s lists.', 403);
    $st = dmts_query($sql, [$id]);
    sqlsrv_fetch($st);
    $data = (string)sqlsrv_get_field($st, 0, $b64 ? SQLSRV_PHPTYPE_STRING('UTF-8') : SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
    sqlsrv_free_stmt($st);
    if ($b64) $data = (string)base64_decode($data, true);
    return ['name'=>(string)$r['file_name'], 'bytes'=>$data, 'mime'=>dmd_sniff($data)];
}
/** v4.0 phase 2: $right = the delegated Super User right that opens any document for this use (view_all; print_all for slips). */
function dmd_may_see(array $ctx, string $kind, int $id, string $right = 'view_all'): bool {
    if ($ctx['admin']) return true;
    if (in_array($right, $ctx['su'] ?? [], true)) return true;
    $t = $kind === 'ticket' ? dmts_one('SELECT CAST(created_by AS nvarchar(100)) AS c, current_office AS o FROM tickets WHERE id=?', [$id]) : dmts_one('SELECT CAST(created_by AS nvarchar(100)) AS c, current_office AS o FROM office_documents WHERE id=?', [$id]);
    if (!$t) return false;
    if ($t['c'] === $ctx['id'] || dmr_matches((string)$t['o'], $ctx)) return true;
    [$h, $fk] = $kind === 'ticket' ? ['ticket_history', 'ticket_id'] : ['office_documents_history', 'doc_id'];
    [$in, $p] = dmr_in(dmr_hist_office('x'), $ctx['aliases']);
    return (bool)dmts_one("SELECT TOP 1 1 AS ok FROM $h x WHERE x.$fk=? AND (CAST(x.entered_by AS nvarchar(100))=? OR $in OR x.destination_office IN (".implode(',', array_fill(0, count($ctx['names']), '?'))."))", array_merge([$id, $ctx['id']], $p, $ctx['names']));
}
/** Source-of-fund offices (MasterList.OfficeMainCat) for the travel form. */
function dmd_fund_offices(): array {
    $ml = (string)(og_config()['masterlist_database'] ?? 'MasterList');
    if (!preg_match('/^[\w-]+$/', $ml)) return [];
    try { return array_map(fn($r) => ['id'=>(int)$r['OfficeSysID'], 'name'=>(string)$r['OfficeName'], 'ab'=>(string)$r['OfficeAb'], 'code'=>(string)$r['OfficeCode']],
        dmts_all("SELECT OfficeSysID, OfficeName, OfficeAb, OfficeCode FROM [$ml].dbo.OfficeMainCat ORDER BY OfficeName")); } catch (Throwable) { return []; }
}
/** HRMIS employees for the payee box (same source as DMTS: UsersProfile). */
function dmd_payees(string $q): array {
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    try {
        return array_map(fn($r) => ['id'=>(int)$r['PersonalInfoId'], 'name'=>mb_strtoupper(trim(trim(($r['FirstName'] ?? '').' '.($r['MiddleName'] ?? '').' '.($r['LastName'] ?? '')).(($r['ExtensionName'] ?? '') ? ' '.$r['ExtensionName'] : '')))],
            og_all("SELECT TOP (15) PersonalInfoId, FirstName, MiddleName, LastName, ExtensionName FROM UsersProfile WHERE is_active=1 AND (LastName LIKE ? OR FirstName LIKE ? OR CONCAT(FirstName,' ',LastName) LIKE ?) ORDER BY LastName, FirstName",
                [og_like($q), og_like($q), og_like($q)], 'hrmis'));
    } catch (Throwable) { return []; }
}
/** A DMTS write (or a locking read) whose statement is not needed afterwards. */
function dmd_exec(string $sql, array $p = []): void { sqlsrv_free_stmt(dmts_query($sql, $p)); }

/* ======================================================================= Messages (DMTS conversations: document_notifications) */

/** Conversations this person is in, newest first (get_conversations.php). */
function dmd_conversations(array $ctx, int $page, string $q = ''): array {
    $size = 30; $page = max(1, $page);
    $w = ''; $wp = [];
    $q = mb_substr(trim($q), 0, 100);
    if ($q !== '') { $w = " AND EXISTS (SELECT 1 FROM document_notifications s WHERE s.conversation_id=c.conversation_id AND (s.tracking_number LIKE ? OR s.from_user_name LIKE ? OR s.to_user_name LIKE ? OR CAST(s.message AS nvarchar(max)) LIKE ?))"; $wp = array_fill(0, 4, og_like($q)); }
    $base = "WITH conversations AS (
            SELECT n.conversation_id, MAX(n.tracking_number) AS tracking_number, MAX(n.created_at) AS last_at, MAX(n.id) AS last_id,
                SUM(CASE WHEN n.is_read=0 AND CAST(n.to_user_id AS nvarchar(100))=? THEN 1 ELSE 0 END) AS unread
            FROM document_notifications n
            WHERE (CAST(n.to_user_id AS nvarchar(100))=? OR CAST(n.from_user_id AS nvarchar(100))=?) AND n.conversation_id IS NOT NULL
            GROUP BY n.conversation_id)";
    $p = [$ctx['id'], $ctx['id'], $ctx['id']];
    $total = (int)(dmts_one("$base SELECT COUNT(*) AS n FROM conversations c WHERE 1=1$w", array_merge($p, $wp))['n'] ?? 0);
    $rows = dmts_all("$base SELECT c.conversation_id, c.tracking_number, c.last_at, c.unread,
            CAST(latest.message AS nvarchar(1000)) AS last_message, CAST(latest.from_user_id AS nvarchar(100)) AS last_from,
            other.name AS other_name, other.office AS other_office, CAST(other.uid AS nvarchar(100)) AS other_id
        FROM conversations c
        OUTER APPLY (SELECT TOP 1 n.message, n.from_user_id FROM document_notifications n WHERE n.id=c.last_id) latest
        OUTER APPLY (SELECT TOP 1 CASE WHEN CAST(n.from_user_id AS nvarchar(100))=? THEN n.to_user_name ELSE n.from_user_name END AS name,
                CASE WHEN CAST(n.from_user_id AS nvarchar(100))=? THEN n.to_office ELSE n.from_office END AS office,
                CASE WHEN CAST(n.from_user_id AS nvarchar(100))=? THEN n.to_user_id ELSE n.from_user_id END AS uid
            FROM document_notifications n WHERE n.conversation_id=c.conversation_id ORDER BY n.id) other
        WHERE 1=1$w ORDER BY c.last_at DESC, c.conversation_id DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY",
        array_merge($p, [$ctx['id'], $ctx['id'], $ctx['id']], $wp, [($page - 1) * $size, $size]));
    return ['rows'=>array_map(fn($r) => ['id'=>(int)$r['conversation_id'], 'code'=>(string)$r['tracking_number'], 'at'=>$r['last_at'] ? substr((string)$r['last_at'], 0, 19) : null,
        'unread'=>(int)$r['unread'], 'last'=>trim(preg_replace('/\s+/u', ' ', (string)$r['last_message']) ?? ''), 'lastMine'=>(string)$r['last_from'] === $ctx['id'],
        'name'=>(string)$r['other_name'], 'office'=>(string)$r['other_office'], 'otherId'=>(string)$r['other_id']], $rows),
        'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total, 'unread'=>dmd_unread($ctx)];
}
function dmd_unread(array $ctx): int {
    return (int)(dmts_one('SELECT COUNT_BIG(*) AS n FROM document_notifications WHERE CAST(to_user_id AS nvarchar(100))=? AND is_read=0 AND conversation_id IS NOT NULL', [$ctx['id']])['n'] ?? 0);
}
/** Messages of one conversation (get_conversation_messages.php); marks the ones sent to me as read. afterId = only newer ones (polling). */
function dmd_messages(array $ctx, int $cid, int $afterId = 0): array {
    if ($cid < 1) og_fail('Choose a conversation.', 422);
    $mine = 'CAST(from_user_id AS nvarchar(100))=? OR CAST(to_user_id AS nvarchar(100))=?';
    $rows = dmts_all("SELECT TOP (200) id, tracking_number, CAST(from_user_id AS nvarchar(100)) AS from_id, from_user_name, from_office, to_user_name, to_office,
            CAST(message AS nvarchar(max)) AS message, created_at, is_read FROM document_notifications
        WHERE conversation_id=? AND ($mine)".($afterId > 0 ? ' AND id>?' : '').' ORDER BY id'.($afterId > 0 ? '' : ' DESC'),
        array_merge([$cid, $ctx['id'], $ctx['id']], $afterId > 0 ? [$afterId] : []));
    if (!$afterId && !$rows) og_fail('Conversation unavailable.', 404);
    if (!$afterId) $rows = array_reverse($rows);
    $toMark = array_map(fn($r) => (int)$r['id'], array_filter($rows, fn($r) => $r['from_id'] !== $ctx['id'] && (int)$r['is_read'] === 0));
    if ($toMark) dmd_exec('UPDATE document_notifications SET is_read=1, read_at=GETUTCDATE() WHERE CAST(to_user_id AS nvarchar(100))=? AND conversation_id=? AND is_read=0 AND id IN ('.implode(',', array_fill(0, count($toMark), '?')).')', array_merge([$ctx['id'], $cid], $toMark));
    return ['rows'=>array_map(fn($r) => ['id'=>(int)$r['id'], 'mine'=>$r['from_id'] === $ctx['id'], 'from'=>(string)$r['from_user_name'], 'office'=>(string)$r['from_office'],
        'text'=>(string)$r['message'], 'at'=>$r['created_at'] ? substr((string)$r['created_at'], 0, 19) : null], $rows), 'utc'=>true];
}
/** Reply in a conversation (send_conversation_message.php): to the other participant, subject "Re: Document <tracking>". */
function dmd_message_send(array $ctx, int $cid, string $text): array {
    $text = trim($text);
    if ($cid < 1 || $text === '') og_fail('Write a message.', 422);
    if (mb_strlen($text) > 2000) og_fail('A message can be up to 2,000 characters.', 422);
    $mine = 'CAST(from_user_id AS nvarchar(100))=? OR CAST(to_user_id AS nvarchar(100))=?';
    $t = dmts_one("SELECT TOP 1 tracking_number FROM document_notifications WHERE conversation_id=? AND ($mine)", [$cid, $ctx['id'], $ctx['id']]);
    if (!$t) og_fail('Conversation unavailable.', 404);
    $o = dmts_one('SELECT DISTINCT TOP 1 from_user_id AS uid, from_user_name AS name, from_office AS office FROM document_notifications WHERE conversation_id=? AND CAST(from_user_id AS nvarchar(100))<>? AND CAST(to_user_id AS nvarchar(100))=?', [$cid, $ctx['id'], $ctx['id']])
        ?? dmts_one('SELECT DISTINCT TOP 1 to_user_id AS uid, to_user_name AS name, to_office AS office FROM document_notifications WHERE conversation_id=? AND CAST(to_user_id AS nvarchar(100))<>? AND CAST(from_user_id AS nvarchar(100))=?', [$cid, $ctx['id'], $ctx['id']]);
    if (!$o) og_fail('Could not find who to send this to.', 409);
    $code = (string)$t['tracking_number'];
    $row = dmts_one('INSERT INTO document_notifications (tracking_number, from_user_id, from_user_name, from_office, to_user_id, to_user_name, to_office, subject, message, conversation_id, is_read, is_conversation_starter, created_at)
        OUTPUT INSERTED.id AS id VALUES (?,?,?,?,?,?,?,?,?,?,0,0,GETUTCDATE())',
        [$code, $ctx['id'], $ctx['name'], $ctx['display'], $o['uid'], $o['name'], (string)$o['office'], 'Re: Document '.$code, $text, $cid]);
    return ['id'=>(int)($row['id'] ?? 0)];
}
/** A new conversation with any active DMTS user (everyone who signs in to DMTS with HRMIS), optionally about one document. */
function dmd_conversation_start(array $ctx, string $toId, string $code, string $text): array {
    $text = trim($text); $code = trim($code);
    if ($text === '') og_fail('Write a message.', 422);
    if (mb_strlen($text) > 2000) og_fail('A message can be up to 2,000 characters.', 422);
    $to = dmts_one('SELECT CAST(id AS nvarchar(100)) AS id, full_name, office_ab FROM users WHERE CAST(id AS nvarchar(100))=? AND is_active=1', [$toId]);
    if (!$to) og_fail('Choose who to message.', 422);
    if ($to['id'] === $ctx['id']) og_fail('Choose someone else.', 422);
    if ($code !== '' && !dmr_find($code)) og_fail('No DMTS document has tracking no. '.mb_substr($code, 0, 60).'.', 404);
    return dmts_tx(function () use ($ctx, $to, $code, $text) {
        $row = dmts_one('INSERT INTO document_notifications (tracking_number, from_user_id, from_user_name, from_office, to_user_id, to_user_name, to_office, subject, message, conversation_id, is_read, is_conversation_starter, created_at)
            OUTPUT INSERTED.id AS id VALUES (?,?,?,?,?,?,?,?,?,NULL,0,1,GETUTCDATE())',
            [$code, $ctx['id'], $ctx['name'], $ctx['display'], $to['id'], (string)$to['full_name'], strtoupper((string)$to['office_ab']), $code !== '' ? 'DMTS message '.$code : 'DMTS message', $text]);
        if (!$row) throw new DmtsError('DMTS did not return the message.');
        dmd_exec('UPDATE document_notifications SET conversation_id=id WHERE id=?', [(int)$row['id']]);
        return ['id'=>(int)$row['id']];
    });
}
/**
 * People for the "New message" box (v4.5.0: the directory's, app/people_dir.php): up to 15 rows, each by a Tracking System account id with the name and the office to show. First the directory's people who have a
 * usable Tracking account — one account, active (dmts_user_id and tracking_office are set; what her Workspace account is does not matter: a Tracking message needs only the Tracking account) — not me, with the office
 * the account routes from (her sub-office, else her main office). Search text of two or more letters that is an office code of dir_offices() (any case: "opad", "ENG") lists the people whose Tracking office is that
 * code (the box says "a name or office"); any other text is a name search (the first 500 matches, in name order: the people without an account do not count). Then, while there is room, the active Tracking
 * accounts the old list would find (dmd_accounts_like) that no directory person holds — neither by account id nor by username, so an ambiguous person's accounts stay out — which are the accounts
 * with no HRMIS profile; each with the account's own main office. For an office code those are the accounts whose own office is that code; for a name search, those with the text in their name, username or office. Only id, name and office leave: no username, no e-mail. When HRMIS cannot be read the answer is dmd_people_dmts, the list this box always had.
 */
function dmd_people(array $ctx, string $q): array {
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    $code = dir_office_key($q); $office = false;
    foreach (dir_offices() as $o) if ($code !== '' && dir_office_key((string)$o['ab']) === $code) { $office = true; break; }
    $found = $office ? dir_people() : dir_people(['q'=>$q, 'limit'=>500]);   // an office: everyone, then those whose Tracking office it is
    if ($found === null) return dmd_people_dmts($ctx, $q);
    $out = []; $heldId = []; $heldName = [];   // the Tracking accounts and usernames of every directory person found, offered or not
    foreach ($found['people'] as $p) {
        $heldName[mb_strtolower(trim((string)$p['username']))] = true;
        if ($p['dmts_user_id'] !== null) $heldId[(string)$p['dmts_user_id']] = true;
        if ($p['dmts_user_id'] === null || $p['tracking_office'] === '' || (string)$p['dmts_user_id'] === (string)$ctx['id'] || ($office && $p['tracking_office'] !== $code)) continue;
        if (count($out) < 15) $out[] = ['id'=>(string)$p['dmts_user_id'], 'name'=>$p['full_name'], 'office'=>$p['tracking_office']];
    }
    if (count($out) >= 15) return $out;
    foreach (dmd_accounts_like($ctx, $q, 100, $office ? $code : null) as $r) {   // 100, not 15: the accounts of directory people are skipped below
        if (isset($heldId[(string)$r['id']]) || isset($heldName[mb_strtolower(trim((string)$r['username']))])) continue;
        $out[] = ['id'=>(string)$r['id'], 'name'=>(string)$r['full_name'], 'office'=>strtoupper((string)$r['office_ab'])];
        if (count($out) >= 15) break;
    }
    return $out;
}
/**
 * The active Tracking System accounts whose name, username or office code contains $q (trimmed, two or more letters), not mine, in name order, at most $top: rows id (string), full_name, office_ab, username (internal: for dmd_people
 * to compare, never sent). The list this box had before v4.5.0. $officeCode (an office key, as dir_office_key gives it) limits it to the accounts whose own office is exactly that code (trimmed, any case): $q is then an office code, not a name.
 */
function dmd_accounts_like(array $ctx, string $q, int $top, ?string $officeCode = null): array {
    $match = $officeCode !== null ? 'UPPER(LTRIM(RTRIM(office_ab)))=?' : '(full_name LIKE ? OR username LIKE ? OR office_ab LIKE ?)';
    return dmts_all('SELECT TOP ('.max(1, $top).') CAST(id AS nvarchar(100)) AS id, full_name, office_ab, username FROM users WHERE is_active=1 AND CAST(id AS nvarchar(100))<>? AND '.$match.' ORDER BY full_name',
        array_merge([$ctx['id']], $officeCode !== null ? [$officeCode] : [og_like($q), og_like($q), og_like($q)]));
}
/** The "New message" list when the directory cannot read HRMIS: the one it had before v4.5.0 — up to 15 active Tracking System accounts (dmd_accounts_like), each with the account's own main office. */
function dmd_people_dmts(array $ctx, string $q): array {
    return array_map(fn($r) => ['id'=>(string)$r['id'], 'name'=>(string)$r['full_name'], 'office'=>strtoupper((string)$r['office_ab'])], dmd_accounts_like($ctx, $q, 15));
}
