<?php
declare(strict_types=1);
/*
 * Documents (DMTS inside OG) — Reports & Analytics and Administration.
 * Reads the same DMTS tables as DMTS's admin pages (admin_aging_report.php, admin_in_transit_report.php,
 * compat/most-created-report.php, get_users.php / update_user.php, get_audit_logs.php, get_login_logs.php).
 * Administration requires DMTS's own is_admin flag. Offices and sub-offices are shown, never edited (DMTS has no editor).
 * Analytics are cached for 10 minutes per question so repeated clicks do not load DMTS.
 */
require_once __DIR__.'/dmts_docs.php';

const DMX_CACHE_SECONDS = 600;
const DMX_INDEXES = ['IX_dmts_ticket_history_ticket_time', 'IX_dmts_ticket_history_ticket_action', 'IX_dmts_tickets_status_office', 'IX_dmts_tickets_office', 'IX_dmts_tickets_tracking',
    'IX_dmts_odh_doc_time', 'IX_dmts_odh_doc_action', 'IX_dmts_od_status_office', 'IX_dmts_od_tracking'];
const DMX_ANALYTICS = ['held'=>'Held per office', 'awaiting'=>'Awaiting acknowledgment', 'visits'=>'Processing time per visit', 'overdue'=>'Overdue by office & type', 'followups'=>'Follow-ups', 'completed'=>'Completed volume'];

function dmx_admin(array $ctx): void { if (!$ctx['admin']) og_fail('Only DMTS administrators can open this. Ask a DMTS administrator.', 403); }
/** [from, to] as YYYY-MM-DD; default the last 30 days; at most one year. */
function dmx_range(array $d): array {
    $tz = new DateTimeZone('Asia/Manila'); $today = new DateTimeImmutable('today', $tz);
    $to = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['to'] ?? '')) ? (string)$d['to'] : $today->format('Y-m-d');
    $from = preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)($d['from'] ?? '')) ? (string)$d['from'] : $today->modify('-29 days')->format('Y-m-d');
    if ($from > $to) [$from, $to] = [$to, $from];
    if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 366) og_fail('Choose a period of one year or less.', 422);
    return [$from, $to];
}
function dmx_cached(string $key, callable $make): array {
    $file = sys_get_temp_dir().'/og_dmx_'.md5($key).'.json';
    if (is_file($file) && filemtime($file) > time() - DMX_CACHE_SECONDS) { $c = json_decode((string)@file_get_contents($file), true); if (is_array($c)) return $c; }
    $data = $make() + ['computedAt'=>(new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d H:i:s')];
    @file_put_contents($file, json_encode($data), LOCK_EX);
    return $data;
}
function dmx_n(mixed $v): float { return $v === null ? 0.0 : round((float)$v, 1); }

/* ======================================================================= shared pieces */

/** Every open document held in an office now, with minutes since its receipt (DMTS dmts_reminder_receipts_sql). */
function dmx_held_sql(): string {
    return "SELECT CAST(t.current_office AS nvarchar(400)) AS office, CAST(CASE WHEN t.ticket_type LIKE '%travel%' THEN 'Travel Reimbursement' WHEN t.ticket_type='procurement' THEN 'Purchase Request'
                ELSE COALESCE(NULLIF(t.transaction_type,''),'Ticket') END AS nvarchar(200)) AS dtype, DATEDIFF(minute, COALESCE(r.entered_at, t.created_at), GETDATE()) AS mins
        FROM tickets t OUTER APPLY (SELECT TOP 1 h.entered_at FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ('IN','RECEIVE','CREATE','CREATED') ORDER BY h.entered_at DESC, h.id DESC) r
        WHERE t.is_active=1 AND t.current_status='IN_OFFICE' AND ISNULL(t.completed,0)=0 AND t.current_office IS NOT NULL
        UNION ALL
        SELECT CAST(od.current_office AS nvarchar(400)), CAST(COALESCE(NULLIF(od.document_type,''),'Other Document') AS nvarchar(200)), DATEDIFF(minute, COALESCE(r.entered_at, od.created_at), GETDATE())
        FROM office_documents od OUTER APPLY (SELECT TOP 1 h.entered_at FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('RECEIVE','IN','CREATE','CREATED') ORDER BY h.entered_at DESC, h.id DESC) r
        WHERE od.status IN ('CREATED','RECEIVED','IN_OFFICE') AND od.current_office IS NOT NULL
          AND NOT EXISTS (SELECT 1 FROM office_documents_history d WHERE d.doc_id=od.id AND d.action IN ('COMPLETE','COMPLETED'))";
}
/** Every document sent and not yet received, with where from, where to, who and when (admin_in_transit_report.php). */
function dmx_transit_sql(): string {
    $th = dmr_hist_office('h');
    return "SELECT CAST('ticket' AS nvarchar(20)) AS kind, t.tracking_number AS code, CAST(COALESCE(NULLIF(t.destination_office,''), o.destination_office, 'Floating') AS nvarchar(400)) AS dest,
            CAST(o.office AS nvarchar(400)) AS from_office, o.entered_by_name AS sent_by, o.entered_at AS sent_at, t.current_status AS status, LEFT(CAST(t.purpose AS nvarchar(max)),200) AS title
        FROM tickets t OUTER APPLY (SELECT TOP 1 h.entered_at, h.destination_office, h.entered_by_name, $th AS office FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o
        WHERE t.is_active=1 AND t.current_status IN ('IN_TRANSIT','FLOATING') AND ISNULL(t.completed,0)=0
        UNION ALL
        SELECT CAST('office_document' AS nvarchar(20)), od.tracking_number, CAST(COALESCE(NULLIF(o.destination_office,''),'Floating') AS nvarchar(400)), CAST(o.office AS nvarchar(400)),
            u.full_name, o.entered_at, od.status, LEFT(COALESCE(CAST(od.document_title AS nvarchar(max)),''),200)
        FROM office_documents od OUTER APPLY (SELECT TOP 1 h.entered_at, h.destination_office, h.entered_by, $th AS office FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN ('OUT','OUTGOING') ORDER BY h.entered_at DESC, h.id DESC) o
        LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(o.entered_by AS nvarchar(100))
        WHERE od.status IN ('IN_TRANSIT','FLOATING')";
}
function dmx_bucket_sql(string $daysExpr): string {
    return "CASE WHEN $daysExpr<=3 THEN '0-3' WHEN $daysExpr<=7 THEN '4-7' WHEN $daysExpr<=15 THEN '8-15' ELSE '>15' END";
}

/* ======================================================================= analytics */

function dmx_analytics(array $ctx, string $tab, array $d): array {
    if (!isset(DMX_ANALYTICS[$tab])) og_fail('Unknown analysis.', 400);
    [$from, $to] = dmx_range($d);
    return dmx_cached("an|$tab|$from|$to", function () use ($tab, $from, $to) {
        $held = dmx_held_sql();
        switch ($tab) {
            case 'held':
                $rows = dmts_all("WITH held AS ($held) SELECT TOP (200) office, COUNT(*) AS n, AVG(CAST(mins AS float))/1440.0 AS avg_days, MAX(mins)/1440.0 AS max_days,
                    SUM(CASE WHEN mins>=".DMD_AGING_MINUTES." THEN 1 ELSE 0 END) AS overdue FROM held GROUP BY office ORDER BY COUNT(*) DESC, office");
                return ['note'=>'Documents in an office right now, and how long since that office received them. Not limited by the dates.',
                    'columns'=>[['office','Office'],['n','Held now','num'],['overdue','3+ days','num'],['avg','Average days','num'],['max','Longest (days)','num']],
                    'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'n'=>(int)$r['n'], 'overdue'=>(int)$r['overdue'], 'avg'=>dmx_n($r['avg_days']), 'max'=>dmx_n($r['max_days'])], $rows)];
            case 'overdue':
                $rows = dmts_all("WITH held AS ($held) SELECT TOP (300) office, dtype, COUNT(*) AS n, MAX(mins)/1440.0 AS max_days FROM held WHERE mins>=".DMD_AGING_MINUTES."
                    GROUP BY office, dtype ORDER BY COUNT(*) DESC, office, dtype");
                return ['note'=>'Held 3 days or more since receipt (DMTS rule), by office and kind of document. Not limited by the dates.',
                    'columns'=>[['office','Office'],['dtype','Kind of document'],['n','Overdue','num'],['max','Longest (days)','num']],
                    'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'dtype'=>(string)$r['dtype'], 'n'=>(int)$r['n'], 'max'=>dmx_n($r['max_days'])], $rows)];
            case 'awaiting':
                $tr = dmx_transit_sql(); $b = dmx_bucket_sql('DATEDIFF(day, sent_at, GETDATE())');
                $rows = dmts_all("WITH tr AS ($tr), b AS (SELECT dest, $b AS bucket FROM tr)
                    SELECT TOP (200) dest, COUNT(*) AS n, SUM(CASE WHEN bucket='0-3' THEN 1 ELSE 0 END) AS b0, SUM(CASE WHEN bucket='4-7' THEN 1 ELSE 0 END) AS b4,
                        SUM(CASE WHEN bucket='8-15' THEN 1 ELSE 0 END) AS b8, SUM(CASE WHEN bucket='>15' THEN 1 ELSE 0 END) AS b16 FROM b GROUP BY dest ORDER BY COUNT(*) DESC, dest");
                return ['note'=>'Sent and not yet received, by the office it was sent to, and how many days it has been waiting. Not limited by the dates.',
                    'columns'=>[['dest','Waiting at'],['n','Not yet received','num'],['b0','0–3 days','num'],['b4','4–7','num'],['b8','8–15','num'],['b16','Over 15','num']],
                    'rows'=>array_map(fn($r) => ['dest'=>(string)$r['dest'], 'n'=>(int)$r['n'], 'b0'=>(int)$r['b0'], 'b4'=>(int)$r['b4'], 'b8'=>(int)$r['b8'], 'b16'=>(int)$r['b16']], $rows)];
            case 'visits':
                $office = dmr_hist_office('h');
                $rows = dmts_all("WITH v AS (SELECT $office AS office, CAST(h.duration_minutes AS float) AS mins FROM ticket_history h
                        WHERE h.action='IN' AND h.out_time IS NOT NULL AND h.duration_minutes IS NOT NULL AND h.duration_minutes>=0
                          AND h.out_time>=CAST(? AS date) AND h.out_time<DATEADD(day,1,CAST(? AS date)))
                    SELECT TOP (200) office, COUNT(*) AS n, AVG(mins)/60.0 AS avg_h, MAX(mins)/1440.0 AS max_d, SUM(CASE WHEN mins>=".DMD_AGING_MINUTES." THEN 1 ELSE 0 END) AS slow
                    FROM v GROUP BY office ORDER BY COUNT(*) DESC, office", [$from, $to]);
                return ['note'=>'Each time an office received a ticket and later sent it on, in the chosen period (DMTS records this time for tickets; other documents have no recorded duration).',
                    'columns'=>[['office','Office'],['n','Visits','num'],['avg','Average hours','num'],['slow','3+ days','num'],['max','Longest (days)','num']],
                    'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'n'=>(int)$r['n'], 'avg'=>dmx_n($r['avg_h']), 'slow'=>(int)$r['slow'], 'max'=>dmx_n($r['max_d'])], $rows)];
            case 'followups':
                $base = "FROM document_notifications WHERE subject LIKE 'DMTS follow-up%' AND created_at>=CAST(? AS date) AND created_at<DATEADD(day,1,CAST(? AS date))";
                $to_ = dmts_all("SELECT TOP (100) CAST(to_office AS nvarchar(400)) AS office, COUNT(*) AS n, SUM(CASE WHEN is_read=1 THEN 1 ELSE 0 END) AS seen $base GROUP BY to_office ORDER BY COUNT(*) DESC", [$from, $to]);
                $fr = dmts_all("SELECT TOP (100) CAST(from_office AS nvarchar(400)) AS office, COUNT(*) AS n $base GROUP BY from_office ORDER BY COUNT(*) DESC", [$from, $to]);
                $sent = []; foreach ($fr as $r) $sent[(string)$r['office']] = (int)$r['n'];
                $rows = []; foreach ($to_ as $r) { $o = (string)$r['office']; $rows[$o] = ['office'=>$o, 'got'=>(int)$r['n'], 'seen'=>(int)$r['seen'], 'sent'=>$sent[$o] ?? 0]; }
                foreach ($sent as $o => $n) if (!isset($rows[$o])) $rows[$o] = ['office'=>$o, 'got'=>0, 'seen'=>0, 'sent'=>$n];
                usort($rows, fn($a, $b) => ($b['got'] + $b['sent']) <=> ($a['got'] + $a['sent']));
                return ['note'=>'Follow-ups sent between offices in the chosen period (DMTS sends one per document, receiver and day).',
                    'columns'=>[['office','Office'],['got','Received','num'],['seen','Opened','num'],['sent','Sent','num']], 'rows'=>array_values($rows)];
            case 'completed':
                $days = dmts_all("WITH c AS (SELECT CAST(t.completed_at AS date) AS d, CAST(t.current_office AS nvarchar(400)) AS office FROM tickets t
                        WHERE t.completed_at>=CAST(? AS date) AND t.completed_at<DATEADD(day,1,CAST(? AS date))
                    UNION ALL SELECT CAST(h.entered_at AS date), CAST(h.office_ab AS nvarchar(400)) FROM office_documents_history h
                        WHERE h.action IN ('COMPLETE','COMPLETED') AND h.entered_at>=CAST(? AS date) AND h.entered_at<DATEADD(day,1,CAST(? AS date)))
                    SELECT d, office, COUNT(*) AS n FROM c GROUP BY d, office", [$from, $to, $from, $to]);
                $byDay = []; $byOffice = [];
                foreach ($days as $r) { $k = substr((string)$r['d'], 0, 10); $byDay[$k] = ($byDay[$k] ?? 0) + (int)$r['n']; $o = (string)$r['office']; $byOffice[$o] = ($byOffice[$o] ?? 0) + (int)$r['n']; }
                $series = []; for ($x = new DateTimeImmutable($from); $x->format('Y-m-d') <= $to; $x = $x->modify('+1 day')) $series[] = ['d'=>$x->format('Y-m-d'), 'n'=>$byDay[$x->format('Y-m-d')] ?? 0];
                arsort($byOffice);
                return ['note'=>'Documents marked completed in the chosen period, per day and per office.', 'series'=>$series,
                    'columns'=>[['office','Office'],['n','Completed','num']], 'rows'=>array_map(fn($o, $n) => ['office'=>$o, 'n'=>$n], array_keys($byOffice), array_values($byOffice))];
        }
        return [];
    }) + ['from'=>$from, 'to'=>$to, 'tab'=>$tab];
}

/* ======================================================================= classic reports */

function dmx_report(array $ctx, string $kind, array $d): array {
    switch ($kind) {
        case 'aging':
            dmx_admin($ctx);
            $b = dmx_bucket_sql('days_aging');
            $src = "SELECT CAST(t.current_office AS nvarchar(400)) AS office, t.current_status AS status, t.tracking_number AS code, LEFT(CAST(t.purpose AS nvarchar(max)),200) AS title, t.created_at, DATEDIFF(day, t.created_at, GETDATE()) AS days_aging
                    FROM tickets t WHERE t.is_active=1 AND ISNULL(t.completed,0)=0 AND t.current_status NOT IN ('COMPLETED','CANCELLED','CANCELED','DELETED')
                UNION ALL SELECT CAST(od.current_office AS nvarchar(400)), od.status, od.tracking_number, LEFT(COALESCE(CAST(od.document_title AS nvarchar(max)),''),200), od.created_at, DATEDIFF(day, od.created_at, GETDATE())
                    FROM office_documents od WHERE od.status NOT IN ('COMPLETE','COMPLETED','CANCELLED','CANCELED','DELETED')
                      AND NOT EXISTS (SELECT 1 FROM office_documents_history x WHERE x.doc_id=od.id AND x.action IN ('COMPLETE','COMPLETED'))";
            $sum = dmts_all("WITH a AS ($src), b AS (SELECT office, $b AS bucket FROM a) SELECT TOP (300) COALESCE(office,'Floating / in transit') AS office, COUNT(*) AS n,
                SUM(CASE WHEN bucket='0-3' THEN 1 ELSE 0 END) AS b0, SUM(CASE WHEN bucket='4-7' THEN 1 ELSE 0 END) AS b4, SUM(CASE WHEN bucket='8-15' THEN 1 ELSE 0 END) AS b8,
                SUM(CASE WHEN bucket='>15' THEN 1 ELSE 0 END) AS b16 FROM b GROUP BY office ORDER BY COUNT(*) DESC");
            $detail = dmts_all("WITH a AS ($src) SELECT TOP (200) * FROM a ORDER BY days_aging DESC, code");
            return ['title'=>'Aging report', 'note'=>'Open documents by days since they were created (DMTS admin aging report).',
                'columns'=>[['office','Office'],['n','Open','num'],['b0','0–3 days','num'],['b4','4–7','num'],['b8','8–15','num'],['b16','Over 15','num']],
                'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'n'=>(int)$r['n'], 'b0'=>(int)$r['b0'], 'b4'=>(int)$r['b4'], 'b8'=>(int)$r['b8'], 'b16'=>(int)$r['b16']], $sum),
                'detailColumns'=>[['code','Tracking no.'],['title','Purpose / title'],['office','Now at'],['status','Status'],['days','Days','num']],
                'detail'=>array_map(fn($r) => ['code'=>(string)$r['code'], 'title'=>(string)$r['title'], 'office'=>(string)$r['office'], 'status'=>(string)$r['status'], 'days'=>(int)$r['days_aging']], $detail)];
        case 'transit':
            dmx_admin($ctx);
            $tr = dmx_transit_sql();
            $detail = dmts_all("WITH tr AS ($tr) SELECT TOP (300) *, DATEDIFF(day, sent_at, GETDATE()) AS days FROM tr ORDER BY sent_at");
            $b = dmx_bucket_sql('DATEDIFF(day, sent_at, GETDATE())');
            $sum = dmts_all("WITH tr AS ($tr), b AS (SELECT from_office, $b AS bucket FROM tr) SELECT TOP (200) COALESCE(from_office,'—') AS office, COUNT(*) AS n,
                SUM(CASE WHEN bucket IN ('8-15','>15') THEN 1 ELSE 0 END) AS late FROM b GROUP BY from_office ORDER BY COUNT(*) DESC");
            return ['title'=>'In-transit report', 'note'=>'Sent and not yet received (DMTS admin in-transit report), by the office that sent them.',
                'columns'=>[['office','Sent by office'],['n','In transit','num'],['late','Over 7 days','num']],
                'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'n'=>(int)$r['n'], 'late'=>(int)$r['late']], $sum),
                'detailColumns'=>[['code','Tracking no.'],['title','Purpose / title'],['from','From'],['dest','To'],['by','Sent by'],['days','Days','num']],
                'detail'=>array_map(fn($r) => ['code'=>(string)$r['code'], 'title'=>(string)$r['title'], 'from'=>(string)$r['from_office'], 'dest'=>(string)$r['dest'], 'by'=>(string)$r['sent_by'], 'days'=>(int)$r['days']], $detail)];
        case 'created':
            [$from, $to] = dmx_range($d);
            $ownOnly = !$ctx['admin'];
            [$users, $up] = dmd_office_users_sql($ctx);
            $tScope = $ownOnly ? " AND CAST(t.created_by AS nvarchar(100)) IN ($users)" : '';
            $oScope = $ownOnly ? ' AND (od.department=? OR CAST(od.created_by AS nvarchar(100)) IN ('.$users.'))' : '';
            $dept = $ctx['isSub'] ? $ctx['office'].' (Sub Office)' : $ctx['mainAb'];
            $p = array_merge([$from, $to], $ownOnly ? $up : [], [$from, $to], $ownOnly ? array_merge([$dept], $up) : []);
            $rows = dmts_all("WITH c AS (
                    SELECT COALESCE(u.full_name, CAST(t.created_by_username AS nvarchar(200)), '—') AS who, UPPER(COALESCE(u.office_ab,'—')) AS office,
                        CASE WHEN t.ticket_type LIKE '%travel%' THEN 'travel' WHEN t.ticket_type='procurement' THEN 'pr' ELSE 'other' END AS k
                    FROM tickets t LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(t.created_by AS nvarchar(100))
                    WHERE t.is_active=1 AND t.created_at>=CAST(? AS date) AND t.created_at<DATEADD(day,1,CAST(? AS date))$tScope
                    UNION ALL
                    SELECT COALESCE(od.created_by_name,'—'), UPPER(COALESCE(od.department,'—')), 'doc' FROM office_documents od
                    WHERE od.status<>'DELETED' AND od.created_at>=CAST(? AS date) AND od.created_at<DATEADD(day,1,CAST(? AS date))$oScope)
                SELECT TOP (300) office, who, COUNT(*) AS n, SUM(CASE WHEN k='pr' THEN 1 ELSE 0 END) AS pr, SUM(CASE WHEN k='travel' THEN 1 ELSE 0 END) AS tr,
                    SUM(CASE WHEN k='doc' THEN 1 ELSE 0 END) AS doc, SUM(CASE WHEN k='other' THEN 1 ELSE 0 END) AS other
                FROM c GROUP BY office, who ORDER BY COUNT(*) DESC, office, who", $p);
            return ['title'=>'Most created documents', 'from'=>$from, 'to'=>$to, 'note'=>$ownOnly ? 'Your office only (administrators see every office), as in DMTS.' : 'Every office.',
                'columns'=>[['office','Office'],['who','Created by'],['n','Total','num'],['pr','PR','num'],['tr','Travel','num'],['doc','Other doc.','num'],['other','Other tickets','num']],
                'rows'=>array_map(fn($r) => ['office'=>(string)$r['office'], 'who'=>(string)$r['who'], 'n'=>(int)$r['n'], 'pr'=>(int)$r['pr'], 'tr'=>(int)$r['tr'], 'doc'=>(int)$r['doc'], 'other'=>(int)$r['other']], $rows)];
    }
    og_fail('Unknown report.', 400);
}

/* ======================================================================= administration (DMTS admins) */

function dmx_admin_stats(array $ctx): array {
    dmx_admin($ctx);
    $r = dmts_one("SELECT (SELECT COUNT(*) FROM users WHERE is_active=1) AS users_active, (SELECT COUNT(*) FROM users WHERE is_active=1 AND is_admin=1) AS admins,
        (SELECT COUNT(*) FROM tickets WHERE is_active=1 AND created_at>=CAST(GETDATE() AS date)) + (SELECT COUNT(*) FROM office_documents WHERE status<>'DELETED' AND created_at>=CAST(GETDATE() AS date)) AS created_today,
        (SELECT COUNT(*) FROM tickets WHERE is_active=1 AND created_at>=DATEFROMPARTS(YEAR(GETDATE()),MONTH(GETDATE()),1)) + (SELECT COUNT(*) FROM office_documents WHERE status<>'DELETED' AND created_at>=DATEFROMPARTS(YEAR(GETDATE()),MONTH(GETDATE()),1)) AS created_month,
        (SELECT COUNT(*) FROM tickets WHERE is_active=1 AND current_status='IN_TRANSIT') + (SELECT COUNT(*) FROM office_documents WHERE status='IN_TRANSIT') AS in_transit,
        (SELECT COUNT(*) FROM tickets WHERE is_active=1 AND current_status='FLOATING') + (SELECT COUNT(*) FROM office_documents WHERE status='FLOATING') AS floating,
        (SELECT COUNT(*) FROM tickets WHERE completed_at>=DATEFROMPARTS(YEAR(GETDATE()),MONTH(GETDATE()),1)) AS completed_month");
    return array_map('intval', $r ?? []);
}
function dmx_users(array $ctx, array $d): array {
    dmx_admin($ctx);
    $w = []; $p = [];
    $q = mb_substr(trim((string)($d['q'] ?? '')), 0, 100);
    if ($q !== '') { $w[] = '(full_name LIKE ? OR username LIKE ? OR office_ab LIKE ? OR department LIKE ?)'; array_push($p, ...array_fill(0, 4, og_like($q))); }
    $f = (string)($d['filter'] ?? '');
    if ($f === 'active') $w[] = 'is_active=1'; elseif ($f === 'inactive') $w[] = 'is_active=0'; elseif ($f === 'admins') $w[] = 'is_admin=1';
    $ws = $w ? 'WHERE '.implode(' AND ', $w) : '';
    $page = max(1, (int)($d['page'] ?? 1)); $size = 50;
    $total = (int)(dmts_one("SELECT COUNT(*) AS n FROM users $ws", $p)['n'] ?? 0);
    $rows = dmts_all("SELECT CAST(u.id AS nvarchar(100)) AS id, u.username, u.full_name, u.office_ab, u.department, u.position, u.is_admin, u.is_active, s.has_sub_office, s.sub_office_ab
        FROM users u LEFT JOIN user_sub_office_settings s ON s.user_id=u.id $ws ORDER BY u.full_name OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    return ['rows'=>array_map(fn($r) => ['id'=>(string)$r['id'], 'username'=>(string)$r['username'], 'name'=>(string)$r['full_name'], 'office'=>strtoupper((string)$r['office_ab']),
        'department'=>(string)$r['department'], 'position'=>(string)$r['position'], 'admin'=>(int)$r['is_admin'] === 1, 'active'=>(int)$r['is_active'] === 1,
        'sub'=>(int)($r['has_sub_office'] ?? 0) === 1 ? (string)$r['sub_office_ab'] : ''], $rows), 'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total];
}
/** update_user.php without the password (DMTS accounts sign in with HRMIS). Logged in DMTS's admin_logs. */
function dmx_user_save(array $ctx, array $d): array {
    dmx_admin($ctx);
    $id = (string)($d['id'] ?? '');
    $u = dmts_one('SELECT CAST(id AS nvarchar(100)) AS id, full_name, office_ab, department, position, is_admin, is_active FROM users WHERE CAST(id AS nvarchar(100))=?', [$id]);
    if (!$u) og_fail('User not found.', 404);
    $office = strtoupper(trim((string)($d['office'] ?? '')));
    if ($office === '' || !preg_match('/^[A-Z0-9&.\-]{1,30}$/', $office)) og_fail('Choose the office.', 422);
    $department = mb_substr(trim((string)($d['department'] ?? '')), 0, 200); $position = mb_substr(trim((string)($d['position'] ?? '')), 0, 200);
    $admin = !empty($d['admin']) ? 1 : 0; $active = !empty($d['active']) ? 1 : 0;
    if ($id === $ctx['id'] && (!$admin || !$active)) og_fail('You cannot remove your own administrator rights or deactivate yourself. Ask another DMTS administrator.', 409);
    $changes = [];
    foreach (['office_ab'=>$office, 'department'=>$department, 'position'=>$position, 'is_admin'=>$admin, 'is_active'=>$active] as $k => $v) if ((string)$u[$k] !== (string)$v) $changes[] = "$k: ".$u[$k].' → '.$v;
    if (!$changes) return ['saved'=>false];
    dmts_tx(function () use ($ctx, $id, $u, $office, $department, $position, $admin, $active, $changes) {
        dmd_exec('UPDATE users SET office_ab=?, department=?, position=?, is_admin=?, is_active=? WHERE CAST(id AS nvarchar(100))=?', [$office, $department, $position, $admin, $active, $id]);
        dmd_exec('INSERT INTO admin_logs (admin_id, admin_name, action, target_type, target_id, details, ip_address, created_at) VALUES (?,?,?,?,?,?,?,GETDATE())',
            [$ctx['id'], $ctx['name'], 'update_user', 'user', $id, mb_substr('PGR-WORKSPACE — '.$u['full_name'].': '.implode('; ', $changes), 0, 1000), (string)($_SERVER['REMOTE_ADDR'] ?? '')]);
    });
    return ['saved'=>true];
}
function dmx_offices(array $ctx): array {
    dmx_admin($ctx);
    try {
        $main = dmts_all("SELECT o.OfficeAb AS ab, o.OfficeName AS name, o.is_active, (SELECT COUNT(*) FROM users u WHERE UPPER(u.office_ab)=UPPER(o.OfficeAb) AND u.is_active=1) AS users
            FROM offices o ORDER BY o.OfficeName");
    } catch (DmtsError) {   // no `offices` table on this DMTS: list the offices from MasterList / HRMIS, and count users per office
        $count = []; foreach (dmts_all('SELECT UPPER(office_ab) AS ab, COUNT(*) AS n FROM users WHERE is_active=1 GROUP BY UPPER(office_ab)') as $r) $count[(string)$r['ab']] = (int)$r['n'];
        $main = array_map(fn($o) => ['ab'=>$o['ab'], 'name'=>$o['name'], 'is_active'=>1, 'users'=>$count[strtoupper(trim((string)$o['ab']))] ?? 0], dmr_main_offices());
    }
    $sub = dmts_all("SELECT s.office_ab AS ab, s.office_name AS name, s.office_type AS type, s.is_active,
        (SELECT COUNT(*) FROM user_sub_office_settings x WHERE x.has_sub_office=1 AND UPPER(x.sub_office_ab)=UPPER(s.office_ab)) AS users FROM sub_offices s ORDER BY s.office_name");
    $f = fn($r) => ['ab'=>(string)$r['ab'], 'name'=>(string)$r['name'], 'type'=>(string)($r['type'] ?? ''), 'active'=>(int)$r['is_active'] === 1, 'users'=>(int)$r['users']];
    return ['main'=>array_map($f, $main), 'sub'=>array_map($f, $sub)];
}
function dmx_audit(array $ctx, array $d): array {
    dmx_admin($ctx);
    $kind = ($d['kind'] ?? '') === 'logins' ? 'logins' : 'admin';
    $q = mb_substr(trim((string)($d['q'] ?? '')), 0, 100); $page = max(1, (int)($d['page'] ?? 1)); $size = 50;
    if ($kind === 'admin') {
        $w = $q !== '' ? 'WHERE (admin_name LIKE ? OR action LIKE ? OR CAST(details AS nvarchar(max)) LIKE ?)' : ''; $p = $q !== '' ? array_fill(0, 3, og_like($q)) : [];
        $total = (int)(dmts_one("SELECT COUNT(*) AS n FROM admin_logs $w", $p)['n'] ?? 0);
        $rows = dmts_all("SELECT admin_name, action, target_type, target_id, CAST(details AS nvarchar(1000)) AS details, ip_address, created_at FROM admin_logs $w ORDER BY created_at DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
        $rows = array_map(fn($r) => ['at'=>substr((string)$r['created_at'], 0, 19), 'who'=>(string)$r['admin_name'], 'what'=>(string)$r['action'], 'target'=>trim((string)$r['target_type'].' '.(string)$r['target_id']), 'details'=>(string)$r['details'], 'ip'=>(string)$r['ip_address']], $rows);
    } else {
        $w = $q !== '' ? 'WHERE (username LIKE ? OR ip_address LIKE ? OR failure_reason LIKE ?)' : ''; $p = $q !== '' ? array_fill(0, 3, og_like($q)) : [];
        $total = (int)(dmts_one("SELECT COUNT(*) AS n FROM login_logs $w", $p)['n'] ?? 0);
        $rows = dmts_all("SELECT username, success, ip_address, failure_reason, LEFT(CAST(user_agent AS nvarchar(400)),120) AS agent, created_at FROM login_logs $w ORDER BY created_at DESC OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
        $rows = array_map(fn($r) => ['at'=>substr((string)$r['created_at'], 0, 19), 'who'=>(string)$r['username'], 'ok'=>(int)$r['success'] === 1, 'details'=>(string)$r['failure_reason'], 'ip'=>(string)$r['ip_address'], 'agent'=>(string)$r['agent']], $rows);
    }
    return ['kind'=>$kind, 'rows'=>$rows, 'total'=>$total, 'page'=>$page, 'more'=>$page * $size < $total];
}
function dmx_indexes(array $ctx): array {
    dmx_admin($ctx);
    $have = array_column(dmts_all("SELECT name FROM sys.indexes WHERE name LIKE 'IX[_]dmts[_]%'"), 'name');
    $sizes = dmts_all("SELECT t.name AS tbl, SUM(p.rows) AS n FROM sys.tables t JOIN sys.partitions p ON p.object_id=t.object_id AND p.index_id IN (0,1)
        WHERE t.name IN ('tickets','ticket_history','office_documents','office_documents_history','document_notifications','users') GROUP BY t.name ORDER BY t.name");
    return ['indexes'=>array_map(fn($n) => ['name'=>$n, 'present'=>in_array($n, $have, true)], DMX_INDEXES), 'present'=>count(array_intersect(DMX_INDEXES, $have)),
        'tables'=>array_map(fn($r) => ['table'=>(string)$r['tbl'], 'rows'=>(int)$r['n']], $sizes)];
}
