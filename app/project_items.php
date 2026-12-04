<?php
declare(strict_types=1);
/*
 * v3.70 — FOLLOW-UP TASKS from other modules.
 * An admin picks items in the Tracking System (tracking numbers) or Donations (requests) and chooses "Assign follow-up".
 * Each person gets ONE task; every item is a sub-task that opens the item. OG remembers where each item stood (StartSig);
 * when it moves (received, released, completed, next stage…) OG ticks the sub-task by itself, and when every sub-task is
 * done the task is done. Checks run when Projects is opened (at most every 3 minutes per item) — no background job needed.
 *
 * Who may assign: Super Admins, Tasks division heads, DMTS management (Tracking System) and Donations approvers.
 * Table: database/027_og_task_items.sql (created automatically).
 */

const OGTI_MAX_GROUP = 50;          // items per task (the sub-task limit)
const OGTI_MAX_PICK = 200;          // items per assignment
const OGTI_CHECK_SECONDS = 180;     // an item is checked again at most every 3 minutes
const OGTI_AUTO = 'PGR-WORKSPACE';   // the system's own name in task activity (no person is credited)
const OGTI_DONATION_LABELS = ['received'=>'Received', 'for_approval'=>'For approval', 'returned'=>'Returned', 'approved'=>'Approved', 'processing'=>'Processing',
    'completed'=>'Completed', 'declined'=>'Declined', 'cancelled'=>'Cancelled'];

/** true when the table can be read; with workspace_database off the script is run once when it is missing (with it on, PRJ_TaskItems is script 061's: it is only checked, and the readiness check refuses the request when it is missing). */
function ogti_ready(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $try = function () { try { og_one('SELECT TOP (1) 1 AS x FROM dbo.PRJ_TaskItems'); return true; } catch (Throwable $e) { return false; } };
    if ($try()) return $ok = true;
    if (ws_enabled()) return $ok = false;   // v4.6.0: never create a table in PGR-OG for the workspace
    if (function_exists('ogt_run_sql')) { try { ogt_run_sql('027_og_task_items.sql'); } catch (Throwable $e) { error_log('OG task items: '.$e->getMessage()); } }
    return $ok = $try();
}
function ogti_dmts_on(): bool {
    static $on = null; if ($on !== null) return $on;
    try { require_once __DIR__.'/dmts_insights.php'; return $on = function_exists('dmts_enabled') && dmts_enabled(); } catch (Throwable $e) { return $on = false; }
}
function ogti_source(array $d): string {
    $s = (string)($d['source'] ?? ''); if (!in_array($s, ['dmts', 'donation'], true)) og_fail('Unknown source.', 400); return $s;
}

/* ----------------------------------------------------------------------- who may assign */

function ogti_can(array $user, array $me, string $source): bool {
    if (ws_enabled() && $source === 'donation') return false;
    if (($me['hid'] ?? '') === '') return false;
    if ($source === 'dmts' && !ogti_dmts_on()) return false;
    if ($source === 'donation' && !pgr_module_allowed($user, 'donations')) return false;   // v4.4.0: Donations is in the older OG Workspace (no follow-ups built from it here)
    if (!empty($me['super']) || !empty($me['headOf'])) return true;
    try {
        if ($source === 'dmts') return function_exists('dmi_is_management') && dmi_is_management($user);
        if ($source === 'donation') { require_once __DIR__.'/assistance.php'; return (bool)array_intersect(ar_roles($user), ['approver', 'admin']); }
    } catch (Throwable $e) { return false; }
    return false;
}
function ogti_require(array $user, array $me, string $source): void {
    if (!ogti_ready()) og_fail(ws_enabled() ? 'Follow-up tasks need the table PRJ_TaskItems in the PGR-WORKSPACE database (database/061_pgr_workspace_projects.sql). Ask IT to run it.' : 'Follow-up tasks need the table in database/027_og_task_items.sql. Ask IT to run it on the OG database.', 503);
    if (!ogti_can($user, $me, $source)) og_fail($source === 'dmts' ? 'Only Super Admins, division heads and DMTS management assign document follow-ups.' : 'Only Super Admins, division heads and Donations approvers assign donation follow-ups.', 403);
}
function ogti_keys(mixed $list, string $source): array {
    $out = [];
    foreach (is_array($list) ? $list : [] as $k) {
        if (!is_scalar($k)) continue;
        $k = $source === 'donation' ? (string)max(0, (int)$k) : mb_substr(trim((string)$k), 0, 100);
        if ($k !== '' && $k !== '0') $out[$k] = true;
    }
    if (count($out) > OGTI_MAX_PICK) og_fail('Up to '.OGTI_MAX_PICK.' items at a time.', 422);
    return array_map('strval', array_keys($out));   // numeric keys come back as integers from PHP arrays
}

/* ----------------------------------------------------------------------- where each item stands now */

/** Tracking numbers → state. Both DMTS kinds (tickets and office documents). "sig" changes whenever the document moves. */
function ogti_dmts_state(array $codes): array {
    $codes = array_values(array_unique(array_filter(array_map(fn($c) => (string)$c, $codes)))); if (!$codes || !ogti_dmts_on()) return [];
    $start = DMI_START_SQL; $route = DMI_ROUTE_SQL; $out = [];
    foreach (array_chunk($codes, 200) as $ch) {
        $m = implode(',', array_fill(0, count($ch), '?'));
        $rows = array_merge(
            dmts_all("SELECT CAST(t.tracking_number AS nvarchar(100)) AS code, t.current_office AS office, t.current_status AS status, ISNULL(t.completed,0) AS completed,
                    LEFT(CAST(t.purpose AS nvarchar(max)),160) AS label, CAST(t.payee AS nvarchar(200)) AS payee,
                    (SELECT MAX(x.id) FROM ticket_history x WHERE x.ticket_id=t.id AND x.action IN $route) AS last_id,
                    CAST(r.entered_by_name AS nvarchar(200)) AS holder, CAST(u.username AS nvarchar(150)) AS holder_user
                FROM tickets t
                OUTER APPLY (SELECT TOP 1 h.entered_by, h.entered_by_name FROM ticket_history h WHERE h.ticket_id=t.id AND h.action IN $start ORDER BY h.entered_at DESC, h.id DESC) r
                LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(r.entered_by AS nvarchar(100))
                WHERE t.is_active=1 AND t.tracking_number IN ($m)", $ch),
            dmts_all("SELECT CAST(od.tracking_number AS nvarchar(100)) AS code, od.current_office AS office, od.status AS status,
                    CASE WHEN EXISTS (SELECT 1 FROM office_documents_history d WHERE d.doc_id=od.id AND d.action IN ('COMPLETE','COMPLETED')) THEN 1 ELSE 0 END AS completed,
                    LEFT(COALESCE(CAST(od.document_title AS nvarchar(max)),''),160) AS label, CAST(COALESCE(NULLIF(od.contact_person,''), od.created_by_name) AS nvarchar(200)) AS payee,
                    (SELECT MAX(x.id) FROM office_documents_history x WHERE x.doc_id=od.id AND x.action IN $route) AS last_id,
                    CAST(u.full_name AS nvarchar(200)) AS holder, CAST(u.username AS nvarchar(150)) AS holder_user
                FROM office_documents od
                OUTER APPLY (SELECT TOP 1 h.entered_by FROM office_documents_history h WHERE h.doc_id=od.id AND h.action IN $start ORDER BY h.entered_at DESC, h.id DESC) r
                LEFT JOIN users u ON CAST(u.id AS nvarchar(100))=CAST(r.entered_by AS nvarchar(100))
                WHERE od.status<>'DELETED' AND od.tracking_number IN ($m)", $ch));
        foreach ($rows as $r) {
            $status = strtoupper(trim((string)$r['status'])); $office = trim((string)$r['office']);
            $terminal = (int)$r['completed'] === 1 || in_array($status, ['COMPLETED', 'COMPLETE', 'CANCELLED', 'CANCELED', 'DELETED'], true);
            $here = in_array($status, ['IN_OFFICE', 'RECEIVED', 'CREATED'], true);
            $label = trim((string)preg_replace('/\s+/u', ' ', (string)$r['label'])) ?: trim((string)$r['payee']);
            $out[(string)$r['code']] ??= ['key'=>(string)$r['code'], 'code'=>(string)$r['code'], 'label'=>$label, 'terminal'=>$terminal,
                'where'=>$terminal ? (str_starts_with($status, 'CANCEL') ? 'Cancelled' : 'Completed') : ($status === 'IN_TRANSIT' ? 'On the way from '.$office : 'At '.$office),
                'holder'=>$here ? trim((string)($r['holder'] ?? '')) : '', 'holderUser'=>$here ? trim((string)($r['holder_user'] ?? '')) : '',
                'sig'=>$status.'|'.(string)($r['last_id'] ?? ''), 'route'=>'dm/'.(string)$r['code']];
        }
    }
    return $out;
}
/** Donations request ids → state. "sig" changes when the request reaches another stage. */
function ogti_donation_state(array $ids): array {
    // Imported donation follow-ups are historical snapshots; never poll OG.
    if (ws_enabled()) return [];
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0))); if (!$ids) return [];
    $out = [];
    foreach (array_chunk($ids, 200) as $ch)
        foreach (og_all('SELECT Id, ReferenceNo, Applicant, Status, StageAt, CreatedBy, CreatedByName FROM dbo.OGAR_Requests WHERE Id IN ('.implode(',', array_fill(0, count($ch), '?')).')', $ch) as $r) {
            $st = (string)$r['Status'];
            $out[(string)(int)$r['Id']] = ['key'=>(string)(int)$r['Id'], 'code'=>(string)$r['ReferenceNo'], 'label'=>trim((string)$r['Applicant']),
                'terminal'=>in_array($st, ['completed', 'declined', 'cancelled'], true), 'where'=>OGTI_DONATION_LABELS[$st] ?? $st,
                'holder'=>(string)($r['CreatedByName'] ?? ''), 'holderOgId'=>(string)($r['CreatedBy'] ?? ''),
                'sig'=>$st.'|'.substr((string)($r['StageAt'] ?? ''), 0, 19), 'route'=>'ar/'.(int)$r['Id']];
        }
    return $out;
}
function ogti_state(string $source, array $keys): array { return $source === 'dmts' ? ogti_dmts_state($keys) : ogti_donation_state($keys); }

/** The OG person (linked to HRMIS, can sign in) behind a DMTS username or an OG user id. */
function ogti_person_by(string $col, string $value): ?array {
    static $cache = [];
    if ($value === '' || !in_array($col, ['username', 'id'], true)) return null;
    return $cache[$col."\t".$value] ??= (function () use ($col, $value) {
        $r = og_one("SELECT TOP 1 CAST(hrmis_id AS nvarchar(128)) AS hid, full_name FROM dbo.og_users WHERE $col=? AND status=N'active' AND login_allowed=1
            AND hrmis_id IS NOT NULL AND CAST(hrmis_id AS nvarchar(128))<>N''", [$col === 'id' ? (int)$value : $value]);
        return $r ? ['id'=>(string)$r['hid'], 'name'=>(string)$r['full_name']] : null;
    })();
}
/** Open follow-ups already covering these items: key → [{task, person, due, by}]. */
function ogti_open_for(string $source, array $keys): array {
    if (!$keys || !ogti_ready()) return [];
    $out = [];
    foreach (array_chunk(array_values($keys), 300) as $ch)
        foreach (og_all("SELECT i.ItemKey, i.TaskId, t.AssigneeName, t.DueDate, t.AssignerName FROM dbo.PRJ_TaskItems i JOIN dbo.PRJ_Tasks t ON t.Id=i.TaskId
                WHERE i.Source=? AND i.DoneAt IS NULL AND t.Status IN (N'open', N'missed') AND i.ItemKey IN (".implode(',', array_fill(0, count($ch), '?')).')', array_merge([$source], $ch)) as $r)
            $out[(string)$r['ItemKey']][] = ['task'=>(int)$r['TaskId'], 'person'=>(string)$r['AssigneeName'], 'due'=>substr((string)$r['DueDate'], 0, 10), 'by'=>(string)$r['AssignerName']];
    return $out;
}
/** For the Track panel: who is following this document up right now. */
function ogti_doc_followups(string $code): array {
    try { return ogti_open_for('dmts', [$code])[$code] ?? []; } catch (Throwable $e) { return []; }
}
function ogti_workdays(int $n): string {
    $d = new DateTimeImmutable('now', new DateTimeZone('Asia/Manila'));
    while ($n > 0) { $d = $d->modify('+1 day'); if ((int)$d->format('N') < 6) $n--; }
    return $d->format('Y-m-d');
}

/* ----------------------------------------------------------------------- preview and assign */

/** What the dialog shows: every item with where it is, who holds it, the suggested person, and any open follow-up. */
function ogti_preview(array $user, array $me, array $d): array {
    $src = ogti_source($d); ogti_require($user, $me, $src);
    $keys = ogti_keys($d['keys'] ?? [], $src); if (!$keys) og_fail('Choose at least one item.', 422);
    $state = ogti_state($src, $keys); $open = ogti_open_for($src, $keys);
    $items = [];
    foreach ($keys as $k) {
        $s = $state[$k] ?? null;
        if (!$s) { $items[] = ['key'=>$k, 'code'=>$k, 'found'=>false, 'label'=>'', 'where'=>'', 'holder'=>'', 'terminal'=>true, 'person'=>null, 'why'=>'Not found.', 'open'=>[]]; continue; }
        $p = null; $why = '';
        if ($s['terminal']) $why = 'Already '.mb_strtolower($s['where']).' — nothing to follow up.';
        else {
            $p = $src === 'dmts' ? ogti_person_by('username', $s['holderUser']) : ogti_person_by('id', $s['holderOgId']);
            if (!$p) $why = $s['holder'] !== '' ? $s['holder'].' has no PGR-WORKSPACE account linked to HRMIS — choose who follows it up.' : 'Nobody holds it right now — choose who follows it up.';
        }
        $items[] = ['key'=>$k, 'code'=>$s['code'], 'found'=>true, 'label'=>$s['label'], 'where'=>$s['where'], 'holder'=>$s['holder'], 'terminal'=>$s['terminal'], 'person'=>$p, 'why'=>$why, 'open'=>$open[$k] ?? []];
    }
    return ['source'=>$src, 'items'=>$items, 'today'=>ogt_today(), 'due'=>ogti_workdays(2)];
}
/** groups = [{assignee:hrmisId, keys:[…]}] → one task per person (items of the same person in two groups are put together). */
function ogti_create(array $user, array $me, array $d): array {
    $src = ogti_source($d); ogti_require($user, $me, $src);
    $due = ogt_date(ogt_text($d, 'due', 10), 'due date');
    $note = ogt_text($d, 'note', 1000); $prio = max(1, min(3, (int)($d['priority'] ?? 2)));
    $byPerson = [];
    foreach (array_slice(is_array($d['groups'] ?? null) ? $d['groups'] : [], 0, 60) as $g) {
        if (!is_array($g)) continue;
        $hid = trim((string)($g['assignee'] ?? '')); if ($hid === '') og_fail('Choose who follows up every group.', 422);
        foreach (ogti_keys($g['keys'] ?? [], $src) as $k) $byPerson[$hid][$k] = true;
    }
    if (!$byPerson) og_fail('Choose at least one item.', 422);
    $all = []; foreach ($byPerson as $ks) $all = array_merge($all, array_keys($ks));
    if (count($all) > OGTI_MAX_PICK) og_fail('Up to '.OGTI_MAX_PICK.' items at a time.', 422);
    $state = ogti_state($src, $all);
    $made = []; $skipped = 0;
    foreach ($byPerson as $hid => $ks) {
        $person = ogt_person((string)$hid); if (!$person) og_fail('Follow-ups go to Office of the Governor employees who can sign in to PGR-WORKSPACE.', 422);
        $rows = []; foreach (array_keys($ks) as $k) { $s = $state[(string)$k] ?? null; if ($s && !$s['terminal']) $rows[] = $s; else $skipped++; }
        foreach (array_chunk($rows, OGTI_MAX_GROUP) as $part) {
            $n = count($part);
            $what = $src === 'dmts' ? ($n === 1 ? 'Follow up '.$part[0]['code'] : 'Follow up '.$n.' documents') : ($n === 1 ? 'Follow up donation '.$part[0]['code'] : 'Follow up '.$n.' donation requests');
            $subs = array_map(fn($s) => ['title'=>mb_substr($s['code'].($s['label'] !== '' ? ' · '.$s['label'] : '').' — '.$s['where'], 0, 300)], $part);
            $notes = trim(($note !== '' ? $note."\n\n" : '').'From '.($src === 'dmts' ? 'the Tracking System' : 'Donations').'. Open each item from its sub-task. '
                .'Each sub-task ticks itself when the '.($src === 'dmts' ? 'document moves (received, released or completed)' : 'request moves to its next step').'; the task is done when all have moved.');
            $r = ogt_create($me, ['title'=>$what, 'notes'=>$notes, 'due'=>$due, 'priority'=>$prio, 'assignees'=>[$person['id']], 'subtasks'=>$subs]);
            $tid = (int)($r['id'] ?? 0); if (!$tid) continue;
            $sids = array_map('intval', array_column(og_all('SELECT Id FROM dbo.PRJ_Subtasks WHERE TaskId=? ORDER BY SortOrder, Id', [$tid]), 'Id'));
            foreach ($part as $i => $s)
                og_exec('INSERT dbo.PRJ_TaskItems(TaskId,SubtaskId,Source,ItemKey,Label,Route,StartSig,AssigneeHrmisId,CheckedAt) VALUES(?,?,?,?,?,?,?,?,SYSUTCDATETIME())',
                    [$tid, $sids[$i] ?? null, $src, $s['key'], mb_substr($s['code'].' · '.$s['label'], 0, 300), $s['route'], mb_substr($s['sig'], 0, 200), $person['id']]);
            $made[] = ['task'=>$tid, 'items'=>$n, 'person'=>$person['name']];
        }
    }
    if (!$made) og_fail('Nothing to assign: every item is already completed or was not found.', 422);
    return ['tasks'=>$made, 'skipped'=>$skipped];
}

/* ----------------------------------------------------------------------- automatic ticks */

/** Checks the open items of the tasks this person is involved in (assigned to, assigned by, collaborator or monitor). Never throws. */
function ogti_refresh(array $me): void {
    static $ran = false; if ($ran) return; $ran = true;
    if (($me['hid'] ?? '') === '') return;
    try {
        if (!ogti_ready()) return;
        $rows = og_all("SELECT TOP (300) i.Id, i.TaskId, i.SubtaskId, i.Source, i.ItemKey, i.Label, i.StartSig FROM dbo.PRJ_TaskItems i JOIN dbo.PRJ_Tasks t ON t.Id=i.TaskId
            WHERE i.DoneAt IS NULL AND t.Status IN (N'open', N'missed') AND (i.CheckedAt IS NULL OR i.CheckedAt < DATEADD(second, -".OGTI_CHECK_SECONDS.", SYSUTCDATETIME()))
              AND (t.AssigneeHrmisId=? OR t.AssignerHrmisId=? OR EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople p WHERE p.TaskId=t.Id AND p.HrmisId=?))
            ORDER BY i.CheckedAt", [$me['hid'], $me['hid'], $me['hid']]);
        if (!$rows) return;
        $bySrc = []; foreach ($rows as $r) $bySrc[(string)$r['Source']][] = (string)$r['ItemKey'];
        $state = [];
        foreach ($bySrc as $src => $keys) { try { $state[$src] = ogti_state($src, $keys); } catch (Throwable $e) { $state[$src] = null; error_log('OG task items '.$src.': '.$e->getMessage()); } }
        $checked = []; $touched = [];
        foreach ($rows as $r) {
            $all = $state[(string)$r['Source']] ?? null; if ($all === null) continue;   // that system could not be reached: try again next time
            $s = $all[(string)$r['ItemKey']] ?? null;
            if (!$s || (!$s['terminal'] && $s['sig'] === (string)$r['StartSig'])) { $checked[] = (int)$r['Id']; continue; }
            $note = $r['Source'] === 'dmts' ? ($s['terminal'] ? $s['where'] : 'Moved — now '.mb_strtolower(mb_substr($s['where'], 0, 1)).mb_substr($s['where'], 1)) : ($s['terminal'] ? $s['where'] : 'Moved to '.$s['where']);
            og_tx(function () use ($r, $note) {
                if (!og_one('UPDATE dbo.PRJ_TaskItems SET DoneAt=SYSUTCDATETIME(), DoneNote=?, CheckedAt=SYSUTCDATETIME() OUTPUT INSERTED.Id AS id WHERE Id=? AND DoneAt IS NULL', [mb_substr($note, 0, 300), (int)$r['Id']])) return;
                if ($r['SubtaskId'] !== null) og_exec('UPDATE dbo.PRJ_Subtasks SET IsDone=1, DoneAt=SYSUTCDATETIME(), DoneByName=? WHERE Id=? AND IsDone=0', [OGTI_AUTO, (int)$r['SubtaskId']]);
                ogt_activity((int)$r['TaskId'], null, OGTI_AUTO, 'subtask_done', 'Sub-task done automatically: '.mb_substr((string)$r['Label'], 0, 120).' — '.$note, $r['SubtaskId'] !== null ? ['subtask'=>(int)$r['SubtaskId']] : []);
            });
            $touched[(int)$r['TaskId']] = true;
        }
        foreach (array_chunk($checked, 500) as $ch) og_exec('UPDATE dbo.PRJ_TaskItems SET CheckedAt=SYSUTCDATETIME() WHERE Id IN ('.implode(',', array_fill(0, count($ch), '?')).')', $ch);
        foreach (array_keys($touched) as $tid) ogti_close_if_done($tid);
    } catch (Throwable $e) { error_log('OG task items refresh: '.$e->getMessage()); }
}
/** Every sub-task done → the task is done ("Done automatically"); the person who assigned it is told. */
function ogti_close_if_done(int $tid): void {
    if (og_one('SELECT TOP 1 1 AS x FROM dbo.PRJ_Subtasks WHERE TaskId=? AND IsDone=0', [$tid])) return;
    $t = og_one("SELECT Id, DueDate, Status, AssignerHrmisId FROM dbo.PRJ_Tasks WHERE Id=? AND Status IN (N'open', N'missed')", [$tid]); if (!$t) return;
    $late = $t['Status'] === 'missed' || substr((string)$t['DueDate'], 0, 10) < ogt_today();
    $aid = og_tx(function () use ($tid, $late) {
        if (!og_one("UPDATE dbo.PRJ_Tasks SET Status=N'done', IsLate=?, CompletedAt=SYSUTCDATETIME(), CompletedByName=?, WaitingNote=NULL, WaitingSince=NULL, WaitingByName=NULL, UpdatedAt=SYSUTCDATETIME(), Version=Version+1
            OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed')", [$late ? 1 : 0, OGTI_AUTO, $tid])) return 0;
        return ogt_activity($tid, null, OGTI_AUTO, 'done', 'Done automatically — every item has moved'.($late ? ' (after the due date)' : ''));
    });
    if ($aid && (string)$t['AssignerHrmisId'] !== '') ogt_notify('project_done', [(string)$t['AssignerHrmisId']], $tid, ogt_route($tid, 'a-'.$aid));
}
/** Adds to a task's detail: each sub-task's link (route) and the automatic note. */
function ogti_attach(array $x): array {
    try {
        if (!ogti_ready()) return $x;
        $by = []; foreach (og_all('SELECT SubtaskId, Source, Route, DoneAt, DoneNote FROM dbo.PRJ_TaskItems WHERE TaskId=?', [(int)$x['id']]) as $i) if ($i['SubtaskId'] !== null) $by[(int)$i['SubtaskId']] = $i;
        if (!$by) return $x;
        $x['followup'] = true;
        foreach ($x['subtasks'] as &$s) if (isset($by[$s['id']])) {
            $i = $by[$s['id']];
            $s['route'] = (string)$i['Route']; $s['source'] = (string)$i['Source'];
            $s['autoNote'] = $i['DoneAt'] !== null ? (string)$i['DoneNote'] : '';
            $s['watching'] = $i['DoneAt'] === null;
        }
    } catch (Throwable $e) { error_log('OG task items attach: '.$e->getMessage()); }
    return $x;
}
