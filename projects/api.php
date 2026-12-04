<?php
declare(strict_types=1);
/*
 * Projects API (desktop and phone). The folder it had before v4.6.0 forwards to this file.
 *   GET  init · counts · list&scope=mine|assigned|team|all&when=today|upcoming|overdue|done|open|any&q=&page=
 *        task&id= · people&q= · compliance&from=&to=&division= · divisions
 *   GET  projects · project&id=   POST project_save · project_archive · section_save · section_delete · sections_order · patch · move · quick_add
 *   POST create (monitors[], projectId, sectionId, subtasks[]) · update · done · reopen · cancel · stop_repeat · comment · people_save · subtask_add · subtask_toggle · subtask_delete
 *        division_save · division_delete · settings_save
 * v3.29
 *   GET  updates&scope=any|mine|assigned|monitoring|team&unseen=&page= · files&id= · mentionable&id=
 *   GET  fu_can   POST fu_preview {source: dmts|donation, keys[]} · fu_create {source, due, note, priority, groups:[{assignee, keys[]}]}   (v3.70 follow-ups)
 *   POST waiting {id, note} · resume {id, note?} · seen {id} | {scope} · comment {id, text, files:[fileId…]} · file_discard {fileId}
 *   v4.16.0  GET messages&id=   POST project_tabs {id, tabs[]} . message_post {id, text} . message_delete {id, messageId}
 *   POST file_part (?action=file_part&id=<task>&uploadId=&index=&total=&name=, body = raw bytes of the part, header X-CSRF-Token)
 *   Attachments are opened with projects/file.php?id=<fileId>.
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/projects.php';
require_once dirname(__DIR__).'/app/project_items.php';   // v3.70: follow-up tasks from the Tracking System and Donations
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $raw = null;
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'file_part') {
        // one part of an attachment as raw bytes; the details are in the address (no multipart, no php.ini / IIS change)
        $data = $_GET;
        $raw = file_get_contents('php://input', false, null, 0, OGT_FILE_PART + 1);
        if ($raw === false || $raw === '') og_fail('The file did not arrive. Try again.', 413);
    } else {
        $data = $method === 'POST' ? og_input() : $_GET;
    }
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    ogt_install();
    $me = ogt_me($user);
    try { ogt_sweep(); } catch (Throwable $e) { error_log('OG tasks sweep: '.$e->getMessage()); }
    $GLOBALS['ogt_mark_seen'] = $method === 'POST' || ($data['action'] ?? '') === 'task';   // the task on screen counts as seen
    $action = (string)($data['action'] ?? '');
    $id = (int)($data['id'] ?? 0);   // the task / project id, for GET and POST alike
    $ver = isset($data['version']) && is_numeric($data['version']) ? (int)$data['version'] : null;   // optional: the version the screen showed (409 if it changed)
    if (in_array($action, ['list', 'mine_view', 'home', 'task', 'project'], true)) ogti_refresh($me);   // v3.70: items that moved tick their sub-tasks
    if ($method === 'GET') {
        switch ($action) {
            case 'fu_can': og_reply(['dmts'=>ogti_can($user, $me, 'dmts'), 'donation'=>ogti_can($user, $me, 'donation')]);
            case 'init':
                og_reply(['me'=>['name'=>$me['name'], 'hid'=>$me['hid'], 'tagged'=>$me['tagged'], 'super'=>$me['super'], 'head'=>(bool)$me['headOf'], 'headOf'=>$me['headOf']],
                    'canPurge'=>ogt_can_purge($me), 'deletePeople'=>ogt_delete_people(), 'counts'=>ogt_counts($me), 'statuses'=>OGT_STATUS, 'rules'=>OGT_RULES, 'today'=>ogt_today(), 'departments'=>implode(', ', ogt_departments()),
                    'divisions'=>$me['super'] || $me['headOf'] ? array_map(fn($d) => ['id'=>$d['id'], 'name'=>$d['name']], array_values(array_filter(ogt_divisions(), fn($d) => $me['super'] || in_array($d['id'], $me['headOf'], true)))) : []]);
            case 'counts': og_reply(ogt_counts($me));
            case 'list': og_reply(ogt_list($me, $data));
            case 'task': og_reply(ogt_detail($me, (int)($data['id'] ?? 0)));
            case 'updates': og_reply(ogt_updates($me, $data));
            case 'files': og_reply(ogt_files($me, $id));
            case 'mentionable': $t = ogt_task($me, $id); og_reply(ogt_mentionable($t, ogt_people_of([$id])[$id] ?? []));
            case 'people': og_reply(ogt_people((string)($data['q'] ?? '')));
            case 'compliance': og_reply(ogt_compliance($me, $data));
            case 'divisions': if (!$me['super']) og_fail('Only a Super Admin manages divisions.', 403); og_reply(ogt_divisions());
            case 'projects': og_reply(['rows'=>ogt_projects($me, !empty($data['archived'])), 'colors'=>OGT_COLORS, 'defaultSections'=>OGT_DEFAULT_SECTIONS]);
            case 'project': og_reply(ogt_project_view($me, $id));
            case 'home': og_reply(ogt_home($me));
            case 'mine_view': og_reply(ogt_mine_view($me));
            case 'messages': og_reply(ogt_messages($me, $id));   // v4.16.0
        }
        og_fail('Unknown action.', 400);
    }
    switch ($action) {
        case 'fu_preview': og_reply(ogti_preview($user, $me, $data));
        case 'fu_create': $r = ogti_create($user, $me, $data); $n = count($r['tasks']); og_reply($r, $n === 1 ? 'Follow-up assigned to '.$r['tasks'][0]['person'].'.' : $n.' follow-up tasks assigned.');
        case 'create': $r = ogt_create($me, $data); og_reply($r, $r['shared'] ? 'Shared task assigned.' : ($r['created'] === 1 ? 'Task assigned.' : $r['created'].' tasks assigned.'));
        case 'update': og_reply(ogt_update($me, $data), 'Task updated.');
        case 'done': og_reply(ogt_set_status($me, $id, 'done', '', $ver), 'Marked done.');
        case 'reopen': og_reply(ogt_set_status($me, $id, 'reopen', ogt_text($data, 'note', 300), $ver), 'Reopened.');
        case 'cancel': og_reply(ogt_set_status($me, $id, 'cancelled', ogt_text($data, 'note', 300), $ver), 'Task cancelled.');
        case 'stop_repeat': og_reply(ogt_stop_repeat($me, $id), 'It will not repeat any more.');
        case 'comment': og_reply(ogt_comment($me, $id, is_scalar($data['text'] ?? '') ? (string)($data['text'] ?? '') : '', is_array($data['files'] ?? null) ? $data['files'] : []));
        case 'waiting': og_reply(ogt_waiting($me, $id, true, is_scalar($data['note'] ?? '') ? (string)($data['note'] ?? '') : ''), 'Marked as waiting.');
        case 'resume': og_reply(ogt_waiting($me, $id, false, is_scalar($data['note'] ?? '') ? (string)($data['note'] ?? '') : ''), 'No longer waiting.');
        case 'seen': og_reply(ogt_seen_mark($me, $id, (string)($data['scope'] ?? '')));
        case 'file_part': og_reply(ogt_file_part($me, $id, $data, (string)$raw));
        case 'file_discard': og_reply(ogt_file_discard($me, (int)($data['fileId'] ?? 0)));
        case 'project_save': og_reply(ogt_project_save($me, $data), 'Project saved.');
        case 'project_archive': og_reply(ogt_project_archive($me, $id, !empty($data['archive'])), !empty($data['archive']) ? 'Project archived.' : 'Project restored.');
        case 'collaborators_save': og_reply(ogt_collaborators_save($me, $id, (array)($data['people'] ?? [])), 'Collaborators updated.');
        case 'purge_task': og_reply(ogt_purge_task($me, $id, (string)($data['reason'] ?? '')), 'Task deleted permanently.');
        case 'purge_project': og_reply(ogt_purge_project($me, $id, (string)($data['confirm'] ?? ''), (string)($data['reason'] ?? '')), 'Project deleted permanently.');
        case 'delete_people_save': og_reply(ogt_delete_people_save($me, (array)($data['people'] ?? [])), 'Saved.');
        case 'project_status': og_reply(ogt_status_add($me, $id, (string)($data['kind'] ?? ''), (string)($data['note'] ?? '')), 'Status posted.');
        case 'section_save': og_reply(ogt_section_save($me, $id, (int)($data['sectionId'] ?? 0), (string)($data['name'] ?? '')));
        case 'section_delete': og_reply(ogt_section_delete($me, $id, (int)($data['sectionId'] ?? 0)), 'Section removed. Its tasks are under “No section”.');
        case 'sections_order': og_reply(ogt_sections_order($me, $id, (array)($data['ids'] ?? [])));
        case 'patch': og_reply(ogt_patch($me, $id, (string)($data['field'] ?? ''), $data['value'] ?? '', $ver));
        case 'move': og_reply(ogt_move($me, $id, (int)($data['sectionId'] ?? 0) ?: null, (int)($data['beforeId'] ?? 0)));
        case 'project_tabs': og_reply(ogt_project_tabs_save($me, $id, (array)($data['tabs'] ?? [])), 'Tabs saved.');   // v4.16.0
        case 'message_post': og_reply(ogt_message_post($me, $id, is_scalar($data['text'] ?? '') ? (string)($data['text'] ?? '') : ''), 'Message posted.');
        case 'message_delete': og_reply(ogt_message_delete($me, $id, (int)($data['messageId'] ?? 0)), 'Message removed.');
        case 'quick_add': og_reply(ogt_quick_add($me, $id, (int)($data['sectionId'] ?? 0), (string)($data['title'] ?? ''), (string)($data['due'] ?? '')));
        case 'people_save': og_reply(ogt_people_save($me, $id, (array)($data['people'] ?? [])), 'Monitors updated.');
        case 'subtask_add': og_reply(ogt_subtask_add($me, $id, $data));
        case 'subtask_toggle': og_reply(ogt_subtask_set($me, (int)($data['subtaskId'] ?? 0), !empty($data['done'])));
        case 'subtask_delete': og_reply(ogt_subtask_set($me, (int)($data['subtaskId'] ?? 0), null, true), 'Sub-task removed.');
        case 'division_save': og_reply(ogt_division_save($me, $data), 'Division saved.');
        case 'division_delete': og_reply(ogt_division_delete($me, $id), 'Division removed.');
        case 'settings_save':
            if (!$me['super']) og_fail('Only a Super Admin changes Projects settings.', 403);
            $deps = implode(', ', array_values(array_filter(array_map(fn($x) => mb_substr(trim($x), 0, 150), explode(',', (string)($data['departments'] ?? ''))))));
            if ($deps === '') og_fail('Enter at least one HRMIS department.', 422);
            ogt_setting_set('departments', $deps);
            ogt_activity(null, null, $me['name'], 'settings', 'Departments counted as Office of the Governor: '.$deps);
            og_reply(['departments'=>$deps], 'Settings saved.');
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
