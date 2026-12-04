<?php
declare(strict_types=1);
/*
 * Projects · lists and screens' data (v3.23). A project groups tasks: one Responsible person (manages it), Monitors (oversee the people doing
 * the work: they see everything and are alerted when tasks are missed) and Members (do the work, add tasks).
 * Sections organise the project's tasks (to do / in progress / for review … — named by the Responsible person).
 * The task stays the single record: List, Board, My Tasks and notifications all read the same row of dbo.PRJ_Tasks.
 * Included by app/projects.php.
 */

const OGT_PROJECT_ROLES = ['responsible'=>'Responsible', 'monitor'=>'Monitor', 'member'=>'Member'];
const OGT_DEFAULT_SECTIONS = ['To do', 'In progress', 'For review', 'Done'];
const OGT_COLORS = ['teal', 'blue', 'purple', 'orange', 'red', 'green', 'gray'];

/** What this person may do in a project. need: see · add · manage. */
function ogt_project_access(array $me, int $pid, string $need = 'see'): array {
    $p = og_one('SELECT * FROM dbo.PRJ_Projects WHERE Id=?', [$pid]);
    if (!$p) og_fail('Project not found.', 404);
    $role = (string)(og_one('SELECT RoleName FROM dbo.PRJ_ProjectMembers WHERE ProjectId=? AND HrmisId=?', [$pid, $me['hid']])['RoleName'] ?? '');
    $ok = $me['super'] || ($need === 'manage' ? $role === 'responsible' : $role !== '');
    if (!$ok) og_fail($need === 'manage' ? 'Only the project\'s Responsible person can change this.' : 'You are not a member of this project.', 403);
    if ($need !== 'see' && (int)$p['IsArchived'] === 1) og_fail('This project is archived. Restore it first.', 409);
    return ['project'=>$p, 'role'=>$role, 'manage'=>$me['super'] || $role === 'responsible'];
}
function ogt_project_members(int $pid): array {
    return array_map(fn($m) => ['id'=>(string)$m['HrmisId'], 'name'=>(string)$m['FullName'], 'role'=>(string)$m['RoleName']],
        og_all("SELECT HrmisId, FullName, RoleName FROM dbo.PRJ_ProjectMembers WHERE ProjectId=? ORDER BY CASE RoleName WHEN N'responsible' THEN 0 WHEN N'monitor' THEN 1 ELSE 2 END, FullName", [$pid]));
}
function ogt_project_row(array $p, array $c = []): array {
    return ['id'=>(int)$p['Id'], 'name'=>(string)$p['Name'], 'description'=>(string)$p['Description'], 'color'=>(string)$p['Color'], 'due'=>$p['DueDate'] ? substr((string)$p['DueDate'], 0, 10) : null,
        'archived'=>(int)$p['IsArchived'] === 1, 'createdBy'=>(string)$p['CreatedByName'], 'createdAt'=>substr((string)$p['CreatedAt'], 0, 19),
        'open'=>(int)($c['open'] ?? 0), 'missed'=>(int)($c['missed'] ?? 0), 'done'=>(int)($c['done'] ?? 0), 'dueSoon'=>(int)($c['dueSoon'] ?? 0),
        'role'=>(string)($c['role'] ?? ''), 'responsible'=>(string)($c['responsible'] ?? ''), 'members'=>(int)($c['members'] ?? 0),
        'tabs'=>array_key_exists('Tabs', $p) && $p['Tabs'] !== null ? ogt_tabs_clean(explode(',', (string)$p['Tabs'])) : null];   // v4.16.0: null = every tab
}
/** Projects I belong to (Super Admins: all), with progress. */
function ogt_projects(array $me, bool $archived = false): array {
    $today = ogt_today();
    $rows = og_all("SELECT p.*, m.RoleName AS MyRole,
            (SELECT TOP 1 FullName FROM dbo.PRJ_ProjectMembers r WHERE r.ProjectId=p.Id AND r.RoleName=N'responsible') AS ResponsibleName,
            (SELECT COUNT(*) FROM dbo.PRJ_ProjectMembers k WHERE k.ProjectId=p.Id) AS MemberCount,
            (SELECT COUNT(*) FROM dbo.PRJ_Tasks t WHERE t.ProjectId=p.Id AND t.Status=N'open') AS OpenCount,
            (SELECT COUNT(*) FROM dbo.PRJ_Tasks t WHERE t.ProjectId=p.Id AND t.Status=N'missed') AS MissedCount,
            (SELECT COUNT(*) FROM dbo.PRJ_Tasks t WHERE t.ProjectId=p.Id AND t.Status=N'done') AS DoneCount,
            (SELECT COUNT(*) FROM dbo.PRJ_Tasks t WHERE t.ProjectId=p.Id AND t.Status=N'open' AND t.DueDate<=DATEADD(day,7,CAST(? AS date))) AS SoonCount
        FROM dbo.PRJ_Projects p LEFT JOIN dbo.PRJ_ProjectMembers m ON m.ProjectId=p.Id AND m.HrmisId=?
        WHERE p.IsArchived=? AND (m.HrmisId IS NOT NULL OR ?=1) ORDER BY p.Name", [$today, $me['hid'], $archived ? 1 : 0, $me['super'] ? 1 : 0]);
    return array_map(fn($p) => ogt_project_row($p, ['open'=>$p['OpenCount'], 'missed'=>$p['MissedCount'], 'done'=>$p['DoneCount'], 'dueSoon'=>$p['SoonCount'],
        'role'=>$p['MyRole'] ?? ($me['super'] ? 'admin' : ''), 'responsible'=>$p['ResponsibleName'], 'members'=>$p['MemberCount']]), $rows);
}
/** Members list from a form: [{id, role}] → validated OG staff; exactly one Responsible. */
function ogt_members_input(array $list, string $responsibleId): array {
    $out = [];
    $resp = ogt_person($responsibleId); if (!$resp) og_fail('Choose the Responsible person (an Office of the Governor employee).', 422);
    $out[$resp['id']] = ['id'=>$resp['id'], 'name'=>$resp['name'], 'role'=>'responsible'];
    foreach (array_slice($list, 0, 200) as $m) {
        $hid = trim((string)($m['id'] ?? '')); if ($hid === '' || isset($out[$hid])) continue;
        $p = ogt_person($hid); if (!$p) og_fail('Project members must be Office of the Governor employees.', 422);
        $out[$hid] = ['id'=>$hid, 'name'=>$p['name'], 'role'=>($m['role'] ?? '') === 'monitor' ? 'monitor' : 'member'];
    }
    return array_values($out);
}
function ogt_project_save(array $me, array $d): array {
    if (!$me['tagged'] && !$me['super']) og_fail('Only Office of the Governor employees create projects.', 403);
    $id = (int)($d['id'] ?? 0);
    $name = mb_substr(trim((string)($d['name'] ?? '')), 0, 160); if ($name === '') og_fail('Name the project.', 422);
    $desc = mb_substr(trim((string)($d['description'] ?? '')), 0, 4000);
    $color = in_array($d['color'] ?? '', OGT_COLORS, true) ? (string)$d['color'] : 'teal';
    $due = trim((string)($d['due'] ?? '')); $due = $due !== '' ? ogt_date($due, 'project end date') : null;
    $members = ogt_members_input(is_array($d['members'] ?? null) ? $d['members'] : [], trim((string)($d['responsible'] ?? '')) ?: $me['hid']);
    if ($id) {
        $a = ogt_project_access($me, $id, 'manage');
        $before = ogt_project_members($id);
        og_tx(function () use ($me, $id, $name, $desc, $color, $due, $members, $a) {
            og_exec('UPDATE dbo.PRJ_Projects SET Name=?, Description=?, Color=?, DueDate=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$name, $desc, $color, $due, $id]);
            og_exec('DELETE dbo.PRJ_ProjectMembers WHERE ProjectId=?', [$id]);
            foreach ($members as $m) og_exec('INSERT dbo.PRJ_ProjectMembers(ProjectId,HrmisId,FullName,RoleName) VALUES(?,?,?,?)', [$id, $m['id'], mb_substr($m['name'], 0, 200), $m['role']]);
            ogt_activity(null, null, $me['name'], 'project_saved', 'Project “'.$name.'” updated (#'.$id.')');
        });
        $added = array_diff(array_column($members, 'id'), array_column($before, 'id'), [$me['hid']]);
    } else {
        $sections = array_values(array_filter(array_map(fn($x) => mb_substr(trim((string)$x), 0, 80), is_array($d['sections'] ?? null) ? $d['sections'] : OGT_DEFAULT_SECTIONS)));
        if (!$sections) $sections = OGT_DEFAULT_SECTIONS;
        $id = og_tx(function () use ($me, $name, $desc, $color, $due, $members, $sections) {
            $id = (int)og_one('INSERT dbo.PRJ_Projects(Name,Description,Color,DueDate,CreatedByHrmisId,CreatedByName) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?)', [$name, $desc, $color, $due, $me['hid'], $me['name']])['id'];
            foreach ($members as $m) og_exec('INSERT dbo.PRJ_ProjectMembers(ProjectId,HrmisId,FullName,RoleName) VALUES(?,?,?,?)', [$id, $m['id'], mb_substr($m['name'], 0, 200), $m['role']]);
            foreach (array_slice($sections, 0, 20) as $i => $sec) og_exec('INSERT dbo.PRJ_Sections(ProjectId,Name,SortOrder) VALUES(?,?,?)', [$id, $sec, ($i + 1) * 10]);
            ogt_activity(null, null, $me['name'], 'project_created', 'Project “'.$name.'” created (#'.$id.')');
            return $id;
        });
        $added = array_diff(array_column($members, 'id'), [$me['hid']]);
    }
    if ($added) ogt_notify('project_assigned', array_values($added), null, 'prj-project:'.$id, $me['userId']);
    return ogt_project_view($me, $id);
}
function ogt_project_archive(array $me, int $pid, bool $archive): array {
    $a = ogt_project_access($me, $pid, 'see');
    if (!$a['manage']) og_fail('Only the project\'s Responsible person can archive it.', 403);
    og_exec('UPDATE dbo.PRJ_Projects SET IsArchived=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$archive ? 1 : 0, $pid]);
    ogt_activity(null, null, $me['name'], $archive ? 'project_archived' : 'project_restored', ($archive ? 'Archived' : 'Restored').' project “'.$a['project']['Name'].'”');
    return ogt_project_view($me, $pid);
}

/* ======================================================================= sections */

function ogt_section_save(array $me, int $pid, int $sid, string $name): array {
    ogt_project_access($me, $pid, 'manage');
    $name = mb_substr(trim($name), 0, 80); if ($name === '') og_fail('Name the section.', 422);
    if ($sid) og_exec('UPDATE dbo.PRJ_Sections SET Name=? WHERE Id=? AND ProjectId=?', [$name, $sid, $pid]);
    else og_exec('INSERT dbo.PRJ_Sections(ProjectId,Name,SortOrder) VALUES(?,?,(SELECT ISNULL(MAX(SortOrder),0)+10 FROM dbo.PRJ_Sections WHERE ProjectId=?))', [$pid, $name, $pid]);
    return ogt_project_view($me, $pid);
}
function ogt_section_delete(array $me, int $pid, int $sid): array {
    ogt_project_access($me, $pid, 'manage');
    og_tx(function () use ($pid, $sid) {
        og_exec('UPDATE dbo.PRJ_Tasks SET SectionId=NULL WHERE ProjectId=? AND SectionId=?', [$pid, $sid]);   // its tasks stay, under "No section"
        og_exec('DELETE dbo.PRJ_Sections WHERE Id=? AND ProjectId=?', [$sid, $pid]);
    });
    return ogt_project_view($me, $pid);
}
function ogt_sections_order(array $me, int $pid, array $ids): array {
    ogt_project_access($me, $pid, 'manage');
    og_tx(function () use ($pid, $ids) { foreach (array_values(array_map('intval', $ids)) as $i => $sid) og_exec('UPDATE dbo.PRJ_Sections SET SortOrder=? WHERE Id=? AND ProjectId=?', [($i + 1) * 10, $sid, $pid]); });
    return ogt_project_view($me, $pid);
}

/* ======================================================================= the project view: Overview · List · Board (one data set) */

function ogt_project_view(array $me, int $pid, bool $withDone = true): array {
    $a = ogt_project_access($me, $pid, 'see');
    $today = ogt_today();
    $rows = og_all('SELECT '.OGT_COLS." FROM dbo.PRJ_Tasks t WHERE t.ProjectId=? AND t.Status<>N'cancelled'".($withDone ? '' : " AND t.Status<>N'done'")." ORDER BY t.SortOrder, t.Id", [$pid]);
    $people = ogt_people_of(array_column($rows, 'Id'));
    $tasks = array_map(function ($r) use ($people) { $x = ogt_row($r, $people[(int)$r['Id']] ?? []); $x['collaborators'] = ogt_collab($x['people']); return $x; }, $rows);
    $members = ogt_project_members($pid);
    $c = ['open'=>0, 'missed'=>0, 'done'=>0, 'dueSoon'=>0];
    foreach ($tasks as $t) { if (isset($c[$t['status']])) $c[$t['status']]++; if ($t['status'] === 'open' && $t['due'] <= date('Y-m-d', strtotime($today.' +7 days'))) $c['dueSoon']++; }
    $byPerson = [];
    foreach ($tasks as $t) if ($t['status'] !== 'done') foreach (ogt_collab($t['people']) as $cp) { $k = $cp['id']; $byPerson[$k] ??= ['id'=>$k, 'name'=>$cp['name'], 'open'=>0, 'missed'=>0]; $byPerson[$k][$t['status'] === 'missed' ? 'missed' : 'open']++; }
    $ids = array_column($tasks, 'id');
    $activity = $ids ? array_map(fn($x) => ['id'=>(int)$x['Id'], 'task'=>(int)$x['TaskId'], 'title'=>(string)$x['Title'], 'kind'=>(string)$x['ActionName'], 'who'=>(string)$x['ActorName'], 'what'=>(string)$x['Summary'], 'at'=>substr((string)$x['CreatedAt'], 0, 19),
        'anchor'=>$x['CommentId'] !== null ? 'c-'.(int)$x['CommentId'] : ($x['SubtaskId'] !== null ? 's-'.(int)$x['SubtaskId'] : 'a-'.(int)$x['Id'])],
        og_all('SELECT TOP (25) a.Id, a.TaskId, a.ActorName, a.ActionName, a.Summary, a.CommentId, a.SubtaskId, a.CreatedAt, t.Title FROM dbo.PRJ_Activity a JOIN dbo.PRJ_Tasks t ON t.Id=a.TaskId WHERE t.ProjectId=? ORDER BY a.Id DESC', [$pid])) : [];
    return ['project'=>ogt_project_row($a['project'], $c + ['role'=>$a['role'], 'responsible'=>(string)(array_values(array_filter($members, fn($m) => $m['role'] === 'responsible'))[0]['name'] ?? ''), 'members'=>count($members)]),
        'members'=>$members, 'sections'=>array_map(fn($s) => ['id'=>(int)$s['Id'], 'name'=>(string)$s['Name']], og_all('SELECT Id, Name FROM dbo.PRJ_Sections WHERE ProjectId=? ORDER BY SortOrder, Id', [$pid])),
        'tasks'=>$tasks, 'people'=>array_values($byPerson), 'activity'=>$activity, 'manage'=>$a['manage'], 'myRole'=>$a['role'], 'today'=>$today,
        'status'=>ogt_status_rows($pid), 'files'=>ogt_project_files($pid), 'canStatus'=>$a['manage'] || $a['role'] === 'monitor', 'canPurge'=>ogt_can_purge($me),
        'views'=>ogt_views_ready(), 'canTabs'=>$a['manage'] && (int)$a['project']['IsArchived'] === 0, 'canMessage'=>(int)$a['project']['IsArchived'] === 0, 'health'=>ogt_health_ready()];   // v4.16.0; health: v4.17.0
}

/* ======================================================================= inline changes (List, Board, detail pane) */

/**
 * Changes one field of a task, with an audit line. Who may:
 *   title, notes, link, due, priority, responsible, project → the person who assigned it, the project's Responsible person, Super Admins
 *   section (moving it along the workflow)                   → the above, and the task's Responsible person
 *   priority, health (Status, v4.17.0)                       → the person who assigned it, the project's Responsible person, Super Admins and the task's collaborators
 */
function ogt_patch(array $me, int $id, string $field, mixed $value, ?int $version = null): array {
    $t = ogt_task($me, $id);
    $people = ogt_people_of([$id])[$id] ?? [];
    $R = ogt_roles($me, $t, $people);
    $boss = $R['boss']; $collab = $R['collab']; $open = $R['open'];
    // v3.29: a done or cancelled task is not edited (reopen it first); moving it between sections stays possible
    if (!$open && $field !== 'section') og_fail('This task is '.($t['Status'] === 'done' ? 'done' : 'cancelled').'. Reopen it first to change it.', 409);
    if ($version !== null && $version !== (int)$t['Version']) og_fail('Someone changed this task a moment ago. Open it again to see the change.', 409);
    $v = is_scalar($value) ? trim((string)$value) : '';
    $set = null; $p = []; $say = ''; $kind = 'field_'.$field;
    switch ($field) {
        case 'title': if (!$boss && !$collab) break; if ($v === '') og_fail('Write what needs to be done.', 422); if ($v === (string)$t['Title']) return ogt_detail($me, $id);
            $set = 'Title=?'; $p = [mb_substr($v, 0, 300)]; $say = 'Renamed to “'.mb_substr($v, 0, 80).'”'; break;
        case 'notes': if (!$boss && !$collab) break; if ($v === (string)$t['Notes']) return ogt_detail($me, $id); $set = 'Notes=?'; $p = [mb_substr($v, 0, 4000)]; $say = 'Description updated'; break;
        case 'link': if (!$boss) break; $set = 'LinkUrl=?'; $p = [ogt_link($v)]; $say = $v === '' ? 'Link removed' : 'Link updated'; break;
        case 'priority': if (!$boss && !$collab) break; $n = max(1, min(3, (int)$v)); $set = 'Priority=?'; $p = [$n]; $say = 'Priority: '.(['', 'High', 'Medium', 'Low'][$n]); break;
        case 'due':
            if (!$boss) break; $due = ogt_date($v, 'due date');
            $old = substr((string)$t['DueDate'], 0, 10); if ($due === $old) return ogt_detail($me, $id);
            if ($due < ogt_today()) og_fail('Choose today or a later date.', 422);
            if ($t['RecurrenceId'] !== null && og_one('SELECT 1 AS x FROM dbo.PRJ_Tasks WHERE RecurrenceId=? AND DueDate=? AND Id<>?', [(int)$t['RecurrenceId'], $due, $id]))
                og_fail('This repeating task already has an occurrence on that date. Choose another date.', 409);
            $status = $t['Status'] === 'missed' ? 'open' : (string)$t['Status'];     // moving a missed task to a new date reopens it (the miss stays in its history)
            $set = 'DueDate=?, Status=?'; $p = [$due, $status]; $say = 'Due date changed from '.$old.' to '.$due; $kind = 'due_changed';
            if (!empty($t['StartDate']) && substr((string)$t['StartDate'], 0, 10) > $due) { $set .= ', StartDate=NULL'; $say .= ' (the start date was after it and was removed)'; }   // v4.16.0
            break;
        case 'health':  // v4.17.0: Status (On track / At risk / Off track, or cleared); the same people as the priority
            if (!$boss && !$collab) break;
            if (!array_key_exists('Health', $t)) og_fail('The Status column is not set up yet. Ask IT to run database script 078.', 503);
            if ($v !== '' && !in_array($v, OGT_HEALTH_KEYS, true)) og_fail('Choose On track, At risk or Off track.', 422);
            $old = (string)($t['Health'] ?? ''); if ($v === $old) return ogt_detail($me, $id);
            $set = $v === '' ? 'Health=NULL' : 'Health=?'; $p = $v === '' ? [] : [$v]; $say = $v === '' ? 'Status cleared' : 'Status: '.OGT_HEALTH[$v]; break;
        case 'start':   // v4.16.0: optional start date (Timeline); the same people as the due date
            if (!$boss) break;
            if (!ogt_views_ready()) og_fail('Start dates are not set up yet. Ask IT to run database script 077.', 503);
            $old = !empty($t['StartDate']) ? substr((string)$t['StartDate'], 0, 10) : '';
            if ($v === '') { if ($old === '') return ogt_detail($me, $id); $set = 'StartDate=NULL'; $p = []; $say = 'Start date removed'; break; }
            $start = ogt_date($v, 'start date'); if ($start === $old) return ogt_detail($me, $id);
            if ($start > substr((string)$t['DueDate'], 0, 10)) og_fail('Choose a start date on or before the due date.', 422);
            $set = 'StartDate=?'; $p = [$start]; $say = ($old === '' ? 'Start date set to ' : 'Start date changed from '.$old.' to ').$start; break;
        case 'responsible':
            // v3.29: changes the lead person only; the other collaborators stay
            if (!$boss) break; $np = ogt_person($v); if (!$np) og_fail('The Responsible person must be an Office of the Governor employee.', 422);
            if ($np['id'] === $t['AssigneeHrmisId']) return ogt_detail($me, $id);
            $already = in_array($np['id'], array_column(ogt_collab($people), 'id'), true);
            og_tx(function () use ($me, $id, $t, $np, $already) {
                if (!og_one("UPDATE dbo.PRJ_Tasks SET AssigneeHrmisId=?, AssigneeName=?, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Version=? AND Status IN (N'open', N'missed')",
                    [$np['id'], mb_substr($np['name'], 0, 200), $id, (int)$t['Version']])) og_fail('Someone changed this task a moment ago. Open it again to see the change.', 409);
                if (!$already) {
                    og_exec("DELETE dbo.PRJ_TaskPeople WHERE TaskId=? AND (HrmisId=? OR (HrmisId=? AND RoleName=N'responsible'))", [$id, $np['id'], (string)$t['AssigneeHrmisId']]);
                    og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'responsible')", [$id, $np['id'], mb_substr($np['name'], 0, 200)]);
                }
                ogt_activity($id, null, $me['name'], 'reassigned', $already ? 'Lead changed from '.$t['AssigneeName'].' to '.$np['name'] : 'Responsible changed from '.$t['AssigneeName'].' to '.$np['name']);
            });
            if (!$already && $np['id'] !== $me['hid']) ogt_notify('project_assigned', [$np['id']], $id, ogt_route($id), $me['userId']);
            return ogt_detail($me, $id);
        case 'section':
            if (!$boss && !$collab) break;
            if (empty($t['ProjectId'])) og_fail('This task is not in a project.', 409);
            $sid = (int)$v ?: null;
            if ($sid && !og_one('SELECT 1 AS x FROM dbo.PRJ_Sections WHERE Id=? AND ProjectId=?', [$sid, (int)$t['ProjectId']])) og_fail('Choose a section of this project.', 422);
            return ogt_move($me, $id, $sid, 0);
        case 'project':
            if (!$boss && !$collab) break; $pid = (int)$v ?: null;
            if ($pid) ogt_project_access($me, $pid, 'add');
            $set = 'ProjectId=?, SectionId=(SELECT TOP 1 Id FROM dbo.PRJ_Sections WHERE ProjectId=? ORDER BY SortOrder, Id)'; $p = [$pid, $pid ?? 0];
            $say = $pid ? 'Moved to project “'.(string)(og_one('SELECT Name FROM dbo.PRJ_Projects WHERE Id=?', [$pid])['Name'] ?? '').'”' : 'Removed from its project'; break;
        default: og_fail('That field cannot be changed here.', 400);
    }
    if ($set === null) og_fail('You cannot change this on this task.', 403);
    og_tx(function () use ($me, $id, $set, $p, $say, $kind, $t) {
        if (!og_one("UPDATE dbo.PRJ_Tasks SET $set, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Version=? AND Status IN (N'open', N'missed')", array_merge($p, [$id, (int)$t['Version']])))
            og_fail('Someone changed this task a moment ago. Open it again to see the change.', 409);
        ogt_activity($id, null, $me['name'], $kind, $say);
    });
    return ogt_detail($me, $id);
}
/** Moves a task to a section (and before another task, or to the end). Used by List drag, Board drag and the section field. */
function ogt_move(array $me, int $id, ?int $sectionId, int $beforeId): array {
    $t = ogt_task($me, $id);
    if (empty($t['ProjectId'])) og_fail('This task is not in a project.', 409);
    $pid = (int)$t['ProjectId'];
    $a = ogt_project_access($me, $pid, 'see');
    if (!$a['manage'] && !in_array($me['hid'], ogt_responsible_of($id), true) && $t['AssignerHrmisId'] !== $me['hid']) og_fail('Only the task\'s Responsible person, the person who assigned it, or the project\'s Responsible person can move it.', 403);
    if ($sectionId && !og_one('SELECT 1 AS x FROM dbo.PRJ_Sections WHERE Id=? AND ProjectId=?', [$sectionId, $pid])) og_fail('Choose a section of this project.', 422);
    $ids = array_map(fn($r) => (int)$r['Id'], og_all('SELECT Id FROM dbo.PRJ_Tasks WHERE ProjectId=? AND ISNULL(SectionId,0)=? AND Id<>? ORDER BY SortOrder, Id', [$pid, $sectionId ?? 0, $id]));
    $pos = $beforeId ? array_search($beforeId, $ids, true) : false;
    array_splice($ids, $pos === false ? count($ids) : (int)$pos, 0, [$id]);
    $fromName = $t['SectionId'] ? (string)(og_one('SELECT Name FROM dbo.PRJ_Sections WHERE Id=?', [(int)$t['SectionId']])['Name'] ?? '') : 'No section';
    $toName = $sectionId ? (string)(og_one('SELECT Name FROM dbo.PRJ_Sections WHERE Id=?', [$sectionId])['Name'] ?? '') : 'No section';
    og_tx(function () use ($ids, $sectionId) { foreach ($ids as $i => $tid) og_exec('UPDATE dbo.PRJ_Tasks SET SectionId=?, SortOrder=? WHERE Id=?', [$sectionId, ($i + 1) * 10, $tid]); });
    if ((int)($t['SectionId'] ?? 0) !== (int)($sectionId ?? 0)) ogt_activity($id, null, $me['name'], 'moved', 'Moved from '.$fromName.' to '.$toName);
    return ogt_detail($me, $id);
}
/** Quick add (List / Board): just a title; Responsible = me, due in 7 days — both editable right away in the detail pane. */
function ogt_quick_add(array $me, int $pid, int $sectionId, string $title, string $due = ''): array {
    ogt_project_access($me, $pid, 'add');
    $due = $due !== '' ? ogt_date($due, 'due date') : date('Y-m-d', strtotime(ogt_today().' +7 days'));
    $r = ogt_create($me, ['title'=>$title, 'assignees'=>[$me['hid']], 'due'=>max($due, ogt_today()), 'priority'=>2, 'projectId'=>$pid, 'sectionId'=>$sectionId]);
    return ['id'=>(int)($r['id'] ?? 0)] + $r;
}

/* ======================================================================= status updates, files (v3.25) */

const OGT_PROJECT_STATUS = ['on_track'=>'On track', 'at_risk'=>'At risk', 'off_track'=>'Off track'];
function ogt_status_rows(int $pid, int $limit = 10): array {
    return array_map(fn($r) => ['id'=>(int)$r['Id'], 'kind'=>(string)$r['StatusKind'], 'label'=>OGT_PROJECT_STATUS[(string)$r['StatusKind']] ?? (string)$r['StatusKind'],
        'note'=>(string)$r['Note'], 'by'=>(string)$r['ByName'], 'at'=>substr((string)$r['CreatedAt'], 0, 19)],
        og_all("SELECT TOP ($limit) Id, StatusKind, Note, ByName, CreatedAt FROM dbo.PRJ_ProjectStatus WHERE ProjectId=? ORDER BY Id DESC", [$pid]));
}
/** A status update: the project's Responsible person, its Monitors, or a Super Admin. */
function ogt_status_add(array $me, int $pid, string $kind, string $note): array {
    $a = ogt_project_access($me, $pid, 'see');
    if (!$a['manage'] && $a['role'] !== 'monitor') og_fail('Only the project\'s Responsible person or Monitors post status updates.', 403);
    if (!isset(OGT_PROJECT_STATUS[$kind])) og_fail('Choose On track, At risk or Off track.', 422);
    og_exec('INSERT dbo.PRJ_ProjectStatus(ProjectId,StatusKind,Note,ByHrmisId,ByName) VALUES(?,?,?,?,?)', [$pid, $kind, mb_substr(trim($note), 0, 1000), $me['hid'], $me['name']]);
    ogt_activity(null, null, $me['name'], 'project_status', 'Project “'.$a['project']['Name'].'” is '.OGT_PROJECT_STATUS[$kind].($note !== '' ? ' — '.mb_substr($note, 0, 120) : ''));
    return ogt_project_view($me, $pid);
}
/** Files: the links of the project — each task's link and the links written in its comments (no uploads). */
function ogt_project_files(int $pid): array {
    $out = []; $seen = [];
    foreach (og_all("SELECT Id, Title, LinkUrl, AssignerName, CreatedAt FROM dbo.PRJ_Tasks WHERE ProjectId=? AND LinkUrl<>N'' AND Status<>N'cancelled' ORDER BY Id DESC", [$pid]) as $r) {
        $u = (string)$r['LinkUrl']; if (isset($seen[$u])) continue; $seen[$u] = true;
        $out[] = ['url'=>$u, 'task'=>(int)$r['Id'], 'title'=>(string)$r['Title'], 'by'=>(string)$r['AssignerName'], 'at'=>substr((string)$r['CreatedAt'], 0, 19), 'from'=>'task'];
    }
    foreach (og_all("SELECT TOP (300) c.TaskId, c.Body, c.AuthorName, c.CreatedAt, t.Title FROM dbo.PRJ_Comments c JOIN dbo.PRJ_Tasks t ON t.Id=c.TaskId WHERE t.ProjectId=? AND c.Body LIKE N'%http%' ORDER BY c.Id DESC", [$pid]) as $r)
        if (preg_match_all('~https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]]~i', (string)$r['Body'], $m))
            foreach ($m[0] as $u) { if (isset($seen[$u])) continue; $seen[$u] = true;
                $out[] = ['url'=>$u, 'task'=>(int)$r['TaskId'], 'title'=>(string)$r['Title'], 'by'=>(string)$r['AuthorName'], 'at'=>substr((string)$r['CreatedAt'], 0, 19), 'from'=>'comment']; }
    foreach (og_all("SELECT TOP (200) f.Id, f.TaskId, f.FileName, f.Mime, f.SizeBytes, f.UploadedByName, f.CreatedAt, t.Title FROM dbo.PRJ_Files f JOIN dbo.PRJ_Tasks t ON t.Id=f.TaskId
            WHERE t.ProjectId=? AND f.CommentId IS NOT NULL AND f.IsComplete=1 ORDER BY f.Id DESC", [$pid]) as $r)
        $out[] = ogt_upload_link($r);
    usort($out, fn($a, $b) => strcmp($b['at'], $a['at']));
    return array_slice($out, 0, 200);
}
/** An attachment in a Files list (v3.29): same shape as a link, plus the file details. */
function ogt_upload_link(array $r): array {
    return ['url'=>'projects/file.php?id='.(int)$r['Id'], 'task'=>(int)$r['TaskId'], 'title'=>(string)$r['Title'], 'by'=>(string)$r['UploadedByName'], 'at'=>substr((string)$r['CreatedAt'], 0, 19), 'from'=>'upload',
        'file'=>['id'=>(int)$r['Id'], 'name'=>(string)$r['FileName'], 'mime'=>(string)$r['Mime'], 'size'=>(int)$r['SizeBytes'], 'image'=>str_starts_with((string)$r['Mime'], 'image/')]];
}

/* ======================================================================= Home (v3.25): my week, priorities, projects */

function ogt_home(array $me): array {
    $tz = ogt_tz(); $today = new DateTimeImmutable(ogt_today(), $tz);
    $monday = $today->modify('-'.((int)$today->format('N') - 1).' days'); $sunday = $monday->modify('+6 days');
    $days = [];
    for ($i = 0; $i < 7; $i++) $days[$monday->modify("+$i days")->format('Y-m-d')] = 0;
    // done per day this week (Manila days), tasks I am Responsible for
    foreach (og_all("SELECT CAST(DATEADD(hour, 8, CompletedAt) AS date) AS d, COUNT(*) AS n
        FROM dbo.PRJ_Tasks t WHERE EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople cp WHERE cp.TaskId=t.Id AND cp.RoleName=N'responsible' AND cp.HrmisId=?) AND Status=N'done' AND CompletedAt>=DATEADD(hour,-8,CAST(? AS datetime2)) AND CompletedAt<DATEADD(hour,16,CAST(? AS datetime2))
        GROUP BY CAST(DATEADD(hour, 8, CompletedAt) AS date)", [$me['hid'], $monday->format('Y-m-d'), $sunday->format('Y-m-d')]) as $r) {
        $k = substr((string)$r['d'], 0, 10); if (isset($days[$k])) $days[$k] = (int)$r['n'];
    }
    $wk = og_one("SELECT SUM(CASE WHEN Status=N'done' AND IsLate=0 THEN 1 ELSE 0 END) AS ontime, SUM(CASE WHEN Status=N'done' AND IsLate=1 THEN 1 ELSE 0 END) AS late,
        SUM(CASE WHEN Status=N'missed' THEN 1 ELSE 0 END) AS missed FROM dbo.PRJ_Tasks t WHERE EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople cp WHERE cp.TaskId=t.Id AND cp.RoleName=N'responsible' AND cp.HrmisId=?) AND DueDate>=? AND DueDate<=?", [$me['hid'], $monday->format('Y-m-d'), $today->format('Y-m-d')]) ?? [];
    $due = (int)($wk['ontime'] ?? 0) + (int)($wk['late'] ?? 0) + (int)($wk['missed'] ?? 0);
    $rows = fn(string $w, array $p, string $order, int $n = 6) => array_map(fn($r) => ogt_row($r),
        og_all('SELECT TOP ('.$n.') '.OGT_COLS." FROM dbo.PRJ_Tasks t WHERE EXISTS (SELECT 1 FROM dbo.PRJ_TaskPeople cp WHERE cp.TaskId=t.Id AND cp.RoleName=N'responsible' AND cp.HrmisId=?) AND $w ORDER BY $order", array_merge([$me['hid']], $p)));
    $projects = ogt_projects($me);
    usort($projects, fn($a, $b) => ($b['missed'] <=> $a['missed']) ?: ($b['dueSoon'] <=> $a['dueSoon']) ?: strcmp($a['name'], $b['name']));
    return ['days'=>array_map(fn($d, $n) => ['day'=>$d, 'n'=>$n], array_keys($days), array_values($days)), 'doneWeek'=>array_sum($days),
        'onTimeRate'=>$due ? (int)round((int)($wk['ontime'] ?? 0) * 100 / $due) : null, 'missedWeek'=>(int)($wk['missed'] ?? 0),
        'upcoming'=>$rows("t.Status=N'open'", [], 't.DueDate, t.Priority, t.Id'), 'overdue'=>$rows("t.Status=N'missed'", [], 't.DueDate DESC', 6),
        'completed'=>$rows("t.Status=N'done'", [], 't.CompletedAt DESC', 6), 'projects'=>array_slice($projects, 0, 4), 'today'=>$today->format('Y-m-d')];
}

/* ======================================================================= collaborators, My Tasks (v3.26) */

/** Replace the collaborators of a task (the person who assigned it, the project's Responsible person, Super Admins, or a collaborator). */
function ogt_collaborators_save(array $me, int $id, array $hids): array {
    $d = ogt_detail($me, $id);
    if (empty($d['can']['collaborators'])) og_fail(in_array($d['status'], ['open', 'missed'], true) ? 'Only the people working on this task or the person who assigned it can change its collaborators.' : 'This task is no longer open. Reopen it first.', in_array($d['status'], ['open', 'missed'], true) ? 403 : 409);
    $hids = array_values(array_unique(array_filter(array_map(fn($x) => trim((string)$x), $hids))));
    if (!$hids) og_fail('A task needs at least one collaborator.', 422);
    if (count($hids) > 30) og_fail('Up to 30 collaborators.', 422);
    $before = array_column($d['collaborators'], 'id');
    // v3.29: a collaborator may add people; only the assigner, the project's Responsible person or a Super Admin removes or replaces them
    if (empty($d['can']['removeCollaborators']) && array_diff($before, $hids)) og_fail('Only the person who assigned it (or the project’s Responsible person) can remove collaborators.', 403);
    $people = []; foreach ($hids as $h) { $p = ogt_person($h); if (!$p) og_fail('Collaborators must be PGR-WORKSPACE users linked to HRMIS.', 422); $people[] = $p; }
    // the lead stays the lead while they are still a collaborator
    usort($people, fn($a, $b) => ($b['id'] === $d['responsible']['id']) <=> ($a['id'] === $d['responsible']['id']));
    og_tx(function () use ($me, $id, $people, $d) {
        if (!og_one("UPDATE dbo.PRJ_Tasks SET AssigneeHrmisId=?, AssigneeName=?, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 OUTPUT INSERTED.Id AS id WHERE Id=? AND Status IN (N'open', N'missed')",
            [$people[0]['id'], mb_substr($people[0]['name'], 0, 200), $id])) og_fail('This task was closed a moment ago. Open it again.', 409);
        // a monitor who becomes a collaborator changes role (one row per person)
        og_exec("DELETE dbo.PRJ_TaskPeople WHERE TaskId=? AND (RoleName=N'responsible' OR HrmisId IN (".implode(',', array_fill(0, count($people), '?'))."))", array_merge([$id], array_column($people, 'id')));
        foreach ($people as $p) og_exec("INSERT dbo.PRJ_TaskPeople(TaskId,HrmisId,FullName,RoleName) VALUES(?,?,?,N'responsible')", [$id, $p['id'], mb_substr($p['name'], 0, 200)]);
        ogt_activity($id, null, $me['name'], 'collaborators', 'Collaborators: '.implode(', ', array_column($people, 'name')));
    });
    $added = array_values(array_diff(array_column($people, 'id'), $before, [$me['hid']]));
    if ($added) ogt_notify('project_assigned', $added, $id, ogt_route($id), $me['userId']);
    return ogt_detail($me, $id);
}
/** My Tasks: the tasks I work on (collaborator or a sub-task's person), recent completed ones, project names, my projects, and their links. */
function ogt_mine_view(array $me): array {
    $rows = og_all('SELECT TOP (500) '.OGT_COLS." FROM dbo.PRJ_Tasks t WHERE ".ogt_involves_sql()." AND (t.Status IN (N'open', N'missed') OR (t.Status=N'done' AND t.CompletedAt>DATEADD(day,-60,SYSUTCDATETIME())))
        ORDER BY CASE WHEN t.Status=N'done' THEN 1 ELSE 0 END, t.DueDate, t.Priority, t.Id", [$me['hid'], $me['hid']]);
    $people = ogt_people_of(array_column($rows, 'Id'));
    $tasks = array_map(function ($r) use ($people) { $x = ogt_row($r, $people[(int)$r['Id']] ?? []); $x['collaborators'] = ogt_collab($x['people']); return $x; }, $rows);
    $pids = array_values(array_unique(array_filter(array_column($tasks, 'projectId'))));
    $names = []; if ($pids) foreach (og_all('SELECT Id, Name, Color FROM dbo.PRJ_Projects WHERE Id IN ('.implode(',', array_fill(0, count($pids), '?')).')', $pids) as $p) $names[(int)$p['Id']] = ['name'=>(string)$p['Name'], 'color'=>(string)$p['Color']];
    $files = []; $seen = [];
    foreach ($tasks as $t) if ($t['link'] !== '' && !isset($seen[$t['link']])) { $seen[$t['link']] = 1; $files[] = ['url'=>$t['link'], 'task'=>$t['id'], 'title'=>$t['title'], 'by'=>$t['assigner'], 'at'=>$t['createdAt'], 'from'=>'task']; }
    $ids = array_column($tasks, 'id');
    if ($ids) foreach (og_all("SELECT TOP (200) c.TaskId, c.Body, c.AuthorName, c.CreatedAt, t.Title FROM dbo.PRJ_Comments c JOIN dbo.PRJ_Tasks t ON t.Id=c.TaskId WHERE c.TaskId IN (".implode(',', array_fill(0, min(count($ids), 500), '?')).") AND c.Body LIKE N'%http%' ORDER BY c.Id DESC", array_slice($ids, 0, 500)) as $r)
        if (preg_match_all('~https?://[^\s<>"\']+[^\s<>"\'.,;:!?)\]]~i', (string)$r['Body'], $m)) foreach ($m[0] as $u) { if (isset($seen[$u])) continue; $seen[$u] = 1;
            $files[] = ['url'=>$u, 'task'=>(int)$r['TaskId'], 'title'=>(string)$r['Title'], 'by'=>(string)$r['AuthorName'], 'at'=>substr((string)$r['CreatedAt'], 0, 19), 'from'=>'comment']; }
    if ($ids) foreach (og_all('SELECT TOP (200) f.Id, f.TaskId, f.FileName, f.Mime, f.SizeBytes, f.UploadedByName, f.CreatedAt, t.Title FROM dbo.PRJ_Files f JOIN dbo.PRJ_Tasks t ON t.Id=f.TaskId
            WHERE f.TaskId IN ('.implode(',', array_fill(0, min(count($ids), 500), '?')).') AND f.CommentId IS NOT NULL AND f.IsComplete=1 ORDER BY f.Id DESC', array_slice($ids, 0, 500)) as $r) $files[] = ogt_upload_link($r);
    $mine = array_map(fn($p) => ['id'=>$p['id'], 'name'=>$p['name'], 'color'=>$p['color']], ogt_projects($me));
    return ['tasks'=>$tasks, 'projects'=>$names, 'myProjects'=>$mine, 'files'=>array_slice($files, 0, 200), 'today'=>ogt_today()];
}

/* ======================================================================= permanent deletion (v3.28) */

/** People (besides Super Admins) allowed to delete tasks and projects permanently — e.g. the Governor's EA. Kept in PRJ_Settings. */
/* ======================================================================= v4.16.0: tab menu, Timeline start dates, project Messages */

/** The tabs a project may hide (Overview and List are always shown). */
const OGT_TABS_OPTIONAL = ['board', 'timeline', 'dashboard', 'calendar', 'messages', 'files'];
const OGT_MESSAGE_MAX = 4000;
function ogt_tabs_clean(array $tabs): array { $t = array_map(fn($x) => trim((string)$x), $tabs); return array_values(array_filter(OGT_TABS_OPTIONAL, fn($k) => in_array($k, $t, true))); }
/** The Messages table, written with its database (it is not in the table-name rewrite of workspace_db.php). */
function ogt_msg_t(): string { return ws_catalog().'dbo.PRJ_ProjectMessages'; }
/** Database script 077 has run (start dates, tab choices, messages). Before it, the new tabs are not offered. */
function ogt_views_ready(): bool {
    static $ok = null;
    return $ok ??= !empty(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'StartDate') IS NOT NULL AND COL_LENGTH(N'dbo.PRJ_Projects', N'Tabs') IS NOT NULL"
        ." AND OBJECT_ID(N'".ogt_msg_t()."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok")['ok']);
}
/** v4.17.0: a task's Status (how it is going), separate from open / done / missed. Needs database script 078 (dbo.PRJ_Tasks.Health). */
const OGT_HEALTH_KEYS = ['on_track', 'at_risk', 'off_track'];
const OGT_HEALTH = ['on_track'=>'On track', 'at_risk'=>'At risk', 'off_track'=>'Off track'];
function ogt_health_ready(): bool {
    static $ok = null;
    return $ok ??= !empty(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NOT NULL THEN 1 ELSE 0 END AS ok")['ok']);
}
function ogt_views_require(): void { if (!ogt_views_ready()) og_fail('These project tabs are not set up yet. Ask IT to run database script 077.', 503); }
/** Which optional tabs the project shows (its Responsible person or a Super Admin). */
function ogt_project_tabs_save(array $me, int $pid, array $tabs): array {
    ogt_views_require();
    $a = ogt_project_access($me, $pid, 'manage');
    $keep = ogt_tabs_clean($tabs);
    og_exec('UPDATE dbo.PRJ_Projects SET Tabs=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [implode(',', $keep), $pid]);
    return ogt_project_view($me, $pid);
}
function ogt_message_row(array $r, array $me, bool $manage): array {
    return ['id'=>(int)$r['Id'], 'anchor'=>'m-'.(int)$r['Id'], 'by'=>(string)$r['AuthorName'], 'byId'=>(string)$r['AuthorHrmisId'], 'text'=>(string)$r['Body'], 'at'=>substr((string)$r['CreatedAt'], 0, 19),
        'canDelete'=>$manage || ($me['hid'] !== '' && (string)$r['AuthorHrmisId'] === $me['hid'])];
}
/** The project's messages, oldest first (the newest 200). Every member sees them. */
function ogt_messages(array $me, int $pid): array {
    ogt_views_require();
    $a = ogt_project_access($me, $pid, 'see');
    $rows = og_all('SELECT TOP (200) Id, AuthorHrmisId, AuthorName, Body, CreatedAt FROM '.ogt_msg_t().' WHERE ProjectId=? AND IsDeleted=0 ORDER BY Id DESC', [$pid]);
    return ['rows'=>array_map(fn($r) => ogt_message_row($r, $me, $a['manage']), array_reverse($rows)), 'canPost'=>(int)$a['project']['IsArchived'] === 0];
}
/** A member posts a message to the project; the other members are notified (project_message). */
function ogt_message_post(array $me, int $pid, string $text): array {
    ogt_views_require();
    $a = ogt_project_access($me, $pid, 'add');
    $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
    if ($text === '') og_fail('Write a message first.', 422);
    if (!mb_check_encoding($text, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $text)) og_fail('The message has characters that cannot be saved.', 422);
    if (mb_strlen($text) > OGT_MESSAGE_MAX) og_fail('Keep the message under '.OGT_MESSAGE_MAX.' characters.', 422);
    if ($me['hid'] === '') og_fail('Your account is not linked to HRMIS, so it cannot post here.', 403);
    $row = og_one('INSERT '.ogt_msg_t().' (ProjectId, AuthorHrmisId, AuthorName, Body) OUTPUT INSERTED.Id AS id VALUES (?,?,?,?)', [$pid, $me['hid'], mb_substr($me['name'], 0, 200), $text]);
    $mid = (int)($row['id'] ?? 0);
    $to = array_values(array_diff(array_column(ogt_project_members($pid), 'id'), [$me['hid']]));
    if ($to && $mid) ogt_notify('project_message', $to, null, function_exists('notify_route') ? notify_route('prj-project:'.$pid, 'm-'.$mid) : 'prj-project:'.$pid, $me['userId']);
    return ogt_messages($me, $pid);
}
/** Hides a message (its author, the Responsible person or a Super Admin). The row is kept. */
function ogt_message_delete(array $me, int $pid, int $mid): array {
    ogt_views_require();
    $a = ogt_project_access($me, $pid, 'see');
    $r = og_one('SELECT Id, AuthorHrmisId FROM '.ogt_msg_t().' WHERE Id=? AND ProjectId=? AND IsDeleted=0', [$mid, $pid]);
    if (!$r) og_fail('This message was already removed.', 404);
    if (!$a['manage'] && ($me['hid'] === '' || (string)$r['AuthorHrmisId'] !== $me['hid'])) og_fail('Only the person who wrote it, or the project\'s Responsible person, can remove a message.', 403);
    og_exec('UPDATE '.ogt_msg_t().' SET IsDeleted=1, DeletedByName=?, DeletedAt=SYSUTCDATETIME() WHERE Id=?', [mb_substr($me['name'], 0, 200), $mid]);
    return ogt_messages($me, $pid);
}

function ogt_delete_people(): array {
    $v = json_decode(ogt_setting('delete_people', '[]'), true);
    return is_array($v) ? array_values(array_filter($v, fn($p) => is_array($p) && !empty($p['id']))) : [];
}
function ogt_can_purge(array $me): bool { return $me['super'] || ($me['hid'] !== '' && in_array($me['hid'], array_column(ogt_delete_people(), 'id'), true)); }
function ogt_delete_people_save(array $me, array $ids): array {
    if (!$me['super']) og_fail('Only Super Admins choose who can delete permanently.', 403);
    $out = [];
    foreach (array_unique(array_filter(array_map(fn($x) => trim((string)$x), $ids))) as $h) {
        $p = ogt_person($h); if (!$p) og_fail('Choose PGR-WORKSPACE users who are linked to HRMIS.', 422);
        $out[] = ['id'=>$p['id'], 'name'=>$p['name']];
    }
    if (count($out) > 20) og_fail('Up to 20 people.', 422);
    ogt_setting_set('delete_people', json_encode($out, JSON_UNESCAPED_UNICODE));
    ogt_activity(null, null, $me['name'], 'delete_people', 'Can delete permanently: '.($out ? implode(', ', array_column($out, 'name')) : 'Super Admins only'));
    return $out;
}
/**
 * Remove one task and everything that belongs to it (inside a transaction). The bell rows that point at it are marked read, the new route (prj/<id>) and the old one (tk/<id>: rows written before v4.6.0, or with workspace_database off): setting ReadAt does not rewrite a stored row.
 * v4.6.0 (final review M5): not the older OG's Tasks rows written after the copy (notify_old_tasks_sql, the rule of the bell): their tk/<id> is a task of the older OG's own copy. With the switch off nothing is added.
 */
function ogt_purge_task_rows(int $id): void {
    foreach (['PRJ_Mentions', 'PRJ_Files', 'PRJ_Seen', 'PRJ_Subtasks', 'PRJ_TaskPeople', 'PRJ_Comments', 'PRJ_Activity'] as $t) og_exec("DELETE dbo.$t WHERE TaskId=?", [$id]);
    og_exec('DELETE dbo.PRJ_Tasks WHERE Id=?', [$id]);
    try { og_exec("UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE (Route IN (?, ?) OR Route LIKE ? OR Route LIKE ?) AND ReadAt IS NULL".notify_old_tasks_sql(), [notify_write_route('prj/'.$id, true), notify_write_route('prj/'.$id, false), 'prj/'.$id.'#%', notify_write_route('prj/'.$id.'#%', false)]); } catch (Throwable) { /* notifications not installed */ }
}
/** Delete a task permanently. A recurring task's series stops too (no new ones are created). */
function ogt_purge_task(array $me, int $id, string $reason): array {
    if (!ogt_can_purge($me)) og_fail('Only Super Admins and the people named in Projects · Settings can delete tasks permanently.', 403);
    $reason = trim($reason); if ($reason === '') $reason = 'no reason given';   // v4.18.0: a plain confirmation is enough; a reason is optional
    $t = og_one('SELECT Id, Title, RecurrenceId, ProjectId FROM dbo.PRJ_Tasks WHERE Id=?', [$id]);
    if (!$t) og_fail('This task no longer exists.', 404);
    og_tx(function () use ($me, $t, $id, $reason) {
        if (!empty($t['RecurrenceId'])) og_exec('UPDATE dbo.PRJ_Recurrences SET IsActive=0, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [(int)$t['RecurrenceId']]);
        ogt_purge_task_rows($id);
        ogt_activity(null, null, $me['name'], 'deleted', mb_substr('Deleted task #'.$id.' “'.$t['Title'].'” permanently'.(!empty($t['RecurrenceId']) ? ' (its repeat stopped)' : '').' — '.$reason, 0, 1000));
    });
    return ['deleted'=>$id, 'projectId'=>isset($t['ProjectId']) ? (int)$t['ProjectId'] : null];
}
/** Delete a project and all its tasks permanently. The exact project name must be typed to confirm. */
function ogt_purge_project(array $me, int $pid, string $confirmName, string $reason): array {
    if (!ogt_can_purge($me)) og_fail('Only Super Admins and the people named in Projects · Settings can delete projects permanently.', 403);
    $p = og_one('SELECT Id, Name FROM dbo.PRJ_Projects WHERE Id=?', [$pid]);
    if (!$p) og_fail('This project no longer exists.', 404);
    // v4.18.0: the screen asks for a plain confirmation; the typed name and the reason are no longer required (still accepted)
    $reason = trim($reason); if ($reason === '') $reason = 'no reason given';
    $ids = array_map('intval', array_column(og_all('SELECT Id FROM dbo.PRJ_Tasks WHERE ProjectId=?', [$pid]), 'Id'));
    og_tx(function () use ($me, $p, $pid, $ids, $reason) {
        foreach ($ids as $id) ogt_purge_task_rows($id);
        $rec = 'SELECT Id FROM dbo.PRJ_Recurrences WHERE ProjectId=?';
        og_exec("DELETE dbo.PRJ_RecurrencePeople WHERE RecurrenceId IN ($rec)", [$pid]);
        og_exec("DELETE dbo.PRJ_RecurrenceSubtasks WHERE RecurrenceId IN ($rec)", [$pid]);
        og_exec('DELETE dbo.PRJ_Recurrences WHERE ProjectId=?', [$pid]);
        foreach (['PRJ_Sections', 'PRJ_ProjectMembers', 'PRJ_ProjectStatus'] as $t) og_exec("DELETE dbo.$t WHERE ProjectId=?", [$pid]);
        og_exec('DELETE dbo.PRJ_Projects WHERE Id=?', [$pid]);
        og_exec("UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE Route IN (?, ?) AND ReadAt IS NULL".notify_old_tasks_sql(), [notify_write_route('prj-project:'.$pid, true), notify_write_route('prj-project:'.$pid, false)]);   // v4.6.0 (final review M5): not the older OG's rows written after the copy, as the bell
        ogt_activity(null, null, $me['name'], 'deleted', mb_substr('Deleted project “'.$p['Name'].'” permanently with its '.count($ids).' task(s) — '.$reason, 0, 1000));
    });
    return ['deleted'=>$pid, 'tasks'=>count($ids)];
}
