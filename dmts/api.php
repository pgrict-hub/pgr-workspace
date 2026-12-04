<?php
declare(strict_types=1);
/*
 * DMTS inside PGR-WORKSPACE — desktop module API (the phone app uses the same functions).
 *   GET  init                                   account, office, counts, list names, offices, fund offices
 *   GET  counts                                 the five "Action required" numbers and sub-tab badges
 *   GET  list&area=my|office|queue&tab=…&filter=…&q=…&page=…
 *   GET  track&code=…                           one document: details, route, attachments, what you may do now
 *   GET  followup_target&code=…                 who a follow-up would go to
 *   GET  payees&q=…                             HRMIS employees (travel payee)
 *   POST upload?name=…  (raw file body)         one attachment, up to 5 MB → uploadId
 *   POST create {kind: pr|travel|other, …}      create a document exactly as DMTS does
 *   POST receive / send / remark / complete     same as DMTS (app/dmts_route.php)
 *   POST followup {code, receiptId, message}    DMTS follow-up to the current receiver
 *   GET  conversations / messages&id=&after= / unread / people&q=   Messages (DMTS conversations)
 *   POST message_send {id, text} · conversation_start {to, code, text}
 *   GET  analytics&tab=&from=&to= · report&kind=aging|transit|created · admin_stats|admin_users|admin_offices|admin_audit|admin_indexes
 *   POST admin_user_save {id, office, department, position, admin, active}   (DMTS administrators)
 * v3.29:
 * v3.31:
 *   GET  list&area=queue&tab=incoming&filter=|floating · tab=pending&filter=|mine|overdue|red|followups · tab=released&filter=pending|confirmed   Action Requests
 *   GET  list&area=my|office&tab=created&filter=|in_office|released|released-pending|released-confirmed · tab=processing&filter=|overdue|followup · tab=completed   My / OG Documents
 *   GET  search&q=…&page=…                      any DMTS document by tracking no. (details only when my office is on its route)
 *   GET  lookup&code=…                          what a scanned code lets me do now (receive / send / view)
 *   POST watch {code} · unwatch {code} · remind {code}
 *   POST send {codes, dest, sub}                 v4.4.0: to any office (the v3.29 "usual next office" check is gone)
 * v4.0 (phase 2) — delegated Super User document rights (app/docrights.php, app/dmts_super.php), each checked here:
 *   GET  list&area=all&tab=open|floating|transit|office|aging|completed|removed&office=AB&kind=ticket|travel|other&q=   view_all (+ search_all for q)
 *   GET  track&code=…                           view_all also opens other offices' documents, their files and deleted records (read-only)
 *   POST su_complete {codes, reason}            complete_all — all-or-nothing batch, up to 50
 *   POST su_delete {codes, reason}              delete_all — soft delete, all-or-nothing batch, up to 50
 *   POST su_edit {code, fields, reason, snapshot}   edit_all — one numbered revision
 *   POST create {…, office: AB | sub:AB}        create_any — create for another (authorized) office; the person stays the creator
 * v4.6.3 — Ship Document (app/dmts_ship.php; dmts1's module, the same OGS_ tables):
 *   GET  ship_init · ship_holdable&q= · ship_people&q= · ship_liaison · ship_incoming · ship_waybill&no=|id= · ship_waybills&filter=&q=&page=
 *   POST ship_tag {codes, liaison, dest, note} · ship_untag {id} · ship_scan {code, package} · ship_unpack {id} · ship_package {id, package} · ship_ship {id}
 *   POST ship_receive {id, results: [{id, result, note}], remarks}   the only action read up to 256 KB (every other POST: 32 KB)
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/auth.php';
require_once dirname(__DIR__).'/app/assistance.php';
require_once dirname(__DIR__).'/app/dmts_admin.php';
require_once dirname(__DIR__).'/app/dmts_alerts.php';
require_once dirname(__DIR__).'/app/dmts_route_check.php';
require_once dirname(__DIR__).'/app/dmts_monitor.php';   // v3.42: Monitoring > Staff Performance (Super Admin only)
require_once dirname(__DIR__).'/app/dmts_dept_monitor.php';   // v3.48: Monitoring > Department Performance (OG Super Admin only)
require_once dirname(__DIR__).'/app/dmts_super.php';          // v4.0 phase 2: Super User document rights across all offices
require_once dirname(__DIR__).'/app/dmts_ship.php';           // v4.6.3: Ship Document (waybills between branches)
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');

function dmd_codes(mixed $v): array {
    if (is_string($v)) $v = preg_split('/[\s,]+/', $v);
    if (!is_array($v)) og_fail('Choose at least one document.', 422);
    $out = [];
    foreach ($v as $c) {
        $c = trim((string)$c);
        if ($c === '') continue;
        if (!preg_match('/^[\w\-]{1,100}$/u', $c)) og_fail('"'.mb_substr($c, 0, 40).'" is not a tracking number.', 422);
        $out[strtoupper($c)] = $c;
    }
    if (!$out) og_fail('Choose at least one document.', 422);
    if (count($out) > 50) og_fail('Choose up to 50 documents at a time.', 422);
    return array_values($out);
}

try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $raw = null;
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'upload') {
        $data = $_GET;
        $raw = file_get_contents('php://input', false, null, 0, DMD_FILE_MAX + 1);
        if ($raw === false || $raw === '') og_fail('The file did not arrive. Try again.', 413);
    } else {
        // v4.6.3: Ship Document's receive (up to 50 documents with notes) may need 256 KB; every other action keeps the 32 KB limit
        $data = $method === 'POST' ? og_input(262144) : $_GET;
        if ($method === 'POST' && og_input_bytes() > 32768 && ($data['action'] ?? '') !== 'ship_receive') og_fail('This request is too large.', 413);
    }
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    $action = (string)($data['action'] ?? '');
    if (!dmts_enabled()) og_fail('DMTS is not linked to PGR-WORKSPACE (dmts_database in connection.php).', 409);
    try { $ctx = dmr_context($user); }
    catch (DmtsError $e) { og_fail($e->getMessage(), str_contains($e->getMessage(), 'could not be reached') ? 503 : 403); }
    // v4.0: Tracking System account administration lives under Administration: the gate + the Tracking System accounts
    // right, AND (as before) the person's own DMTS administrator flag. The DMTS flag alone no longer opens it.
    if (str_starts_with($action, 'admin_')) og_admin($user, 'tracking');

    try {
        if ($method === 'GET') {
            switch ($action) {
                case 'init':
                    $offices = dmr_offices($ctx);
                    og_reply(['name'=>$ctx['name'], 'username'=>$ctx['username'], 'office'=>$ctx['office'], 'display'=>$ctx['display'], 'officeName'=>$ctx['officeName'], 'officeLabel'=>dmr_office_label($ctx),
                        'isSub'=>$ctx['isSub'], 'admin'=>$ctx['admin'], 'accountAdmin'=>$ctx['admin'] && pgr_admin_can($user, 'tracking'), 'counts'=>new stdClass(), 'states'=>DMD_SCOPE_STATES, 'queueTabs'=>DMD_QUEUE_TABS,
                        'offices'=>$offices, 'funds'=>dmd_fund_offices(), 'reasons'=>DMD_TRAVEL_REASONS, 'agingDays'=>intdiv(DMD_AGING_MINUTES, 1440),
                        'trackUrl'=>dmts_track_base(), 'fileMax'=>DMD_FILE_MAX, 'userId'=>$ctx['id'], 'analytics'=>DMX_ANALYTICS,
                        'myTabs'=>DMD_MY_TABS, 'handledTabs'=>DMD_HANDLED_TABS, 'watchMax'=>DMA_WATCH_MAX, 'su'=>dms_init($ctx, $offices)]);
                case 'counts': $c = dmd_counts($ctx); try { $c['unread'] = dmd_unread($ctx); } catch (Throwable) { $c['unread'] = null; } og_reply($c);
                case 'list':
                    if (($data['area'] ?? '') === 'all')   // v4.0 phase 2: All Offices (view_all; words need search_all)
                        og_reply(dms_all_list($ctx, (string)($data['tab'] ?? 'open'), (string)($data['office'] ?? ''), (string)($data['kind'] ?? ''), (string)($data['q'] ?? ''),
                            max(1, min(400, (int)($data['page'] ?? 1))), (int)($data['pageSize'] ?? 25), !empty($data['countOnly'])));
                    og_reply(dmd_list_page($ctx, (string)($data['area'] ?? ''), (string)($data['tab'] ?? ''), (string)($data['filter'] ?? ''), (string)($data['q'] ?? ''),
                        max(1, min(400, (int)($data['page'] ?? 1))), (int)($data['pageSize'] ?? 25), !empty($data['counts'])));
                case 'track':
                    og_reply(dmd_track_full($ctx, (string)($data['code'] ?? '')));
                case 'search': og_reply(dmd_search($ctx, $user, (string)($data['q'] ?? ''), (int)($data['page'] ?? 1), (int)($data['pageSize'] ?? 20)));
                case 'lookup': og_reply(dmd_lookup($ctx, (string)($data['code'] ?? '')));
                case 'followup_target': og_reply(dmd_followup_target($ctx, (string)($data['code'] ?? '')));
                case 'payees': og_reply(dmd_payees((string)($data['q'] ?? '')));
                case 'offices': og_reply(dmr_offices($ctx));
                case 'coworkers': og_reply(dmt_coworkers($ctx));          // v3.36: same-department co-workers for Transfer
                case 'monitor_staff': dmm_require_super($user); og_reply(dmm_summary($user));                       // v3.42
                case 'monitor_depts': dmm_require_og($user); og_reply(dmm_departments());                         // v3.48
                case 'monitor_dept': dmm_require_og($user); og_reply(dmm_dept($user, (string)($data['office'] ?? ''), !empty($data['refresh'])));
                case 'monitor_dept_list': dmm_require_og($user); og_reply(dmm_dept_list($user, (string)($data['office'] ?? ''), (string)($data['staff'] ?? ''), (string)($data['bucket'] ?? 'pending'), (int)($data['page'] ?? 1), (int)($data['pageSize'] ?? 25)));
                case 'monitor_compare': dmm_require_og($user); og_fail('This diagnostic is not available in this version.', 404);   // v4.0: dmm_compare() was never shipped (the call ended in a server error)
                case 'monitor_list': dmm_require_super($user); og_reply(dmm_detail($user, (int)($data['user'] ?? 0), (string)($data['bucket'] ?? ''), (int)($data['page'] ?? 1), (int)($data['pageSize'] ?? 25)));
                case 'analytics': og_reply(dmx_analytics($ctx, (string)($data['tab'] ?? ''), $data));
                case 'report': og_reply(dmx_report($ctx, (string)($data['kind'] ?? ''), $data));
                case 'admin_stats': og_reply(dmx_admin_stats($ctx));
                case 'admin_users': og_reply(dmx_users($ctx, $data));
                case 'admin_offices': og_reply(dmx_offices($ctx));
                case 'admin_audit': og_reply(dmx_audit($ctx, $data));
                case 'admin_indexes': og_reply(dmx_indexes($ctx));
                case 'conversations': og_reply(dmd_conversations($ctx, (int)($data['page'] ?? 1), (string)($data['q'] ?? '')));
                case 'messages': og_reply(dmd_messages($ctx, (int)($data['id'] ?? 0), (int)($data['after'] ?? 0)));
                case 'unread': og_reply(['unread'=>dmd_unread($ctx)]);
                case 'people': og_reply(dmd_people($ctx, (string)($data['q'] ?? '')));
                // v4.6.3: Ship Document (app/dmts_ship.php)
                case 'ship_init': og_reply(dsh_init($ctx));
                case 'ship_holdable': og_reply(dsh_holdable($ctx, (string)($data['q'] ?? '')));
                case 'ship_people': og_reply(dsh_people($ctx, (string)($data['q'] ?? '')));
                case 'ship_liaison': og_reply(dsh_liaison($ctx));
                case 'ship_incoming': og_reply(dsh_incoming($ctx));
                case 'ship_waybill': og_reply(dsh_waybill($ctx, (string)($data['no'] ?? ''), (int)($data['id'] ?? 0)));
                case 'ship_waybills': og_reply(dsh_waybills($ctx, (string)($data['filter'] ?? ''), (string)($data['q'] ?? ''), (int)($data['page'] ?? 1)));
            }
            og_fail('Unknown action.', 400);
        }
        switch ($action) {
            case 'upload': og_reply(['uploadId'=>dmd_upload_store($user, (string)($data['name'] ?? 'file'), (string)$raw)]);
            case 'create':
                $kind = (string)($data['kind'] ?? '');
                if (!in_array($kind, ['pr', 'travel', 'other'], true)) og_fail('Choose what to create.', 422);
                // v4.0 phase 2: 'office' = create for another office (create_any; the person stays the creator). Absent/own office = as before.
                $cctx = dms_create_ctx($ctx, is_string($data['office'] ?? null) ? (string)$data['office'] : '');
                $within = !empty($cctx['createdFor']) ? static function (array $made) use ($cctx): void { dms_created_for($cctx, $made); } : null;
                $r = match ($kind) { 'pr' => dmd_create_pr($cctx, $user, $data, $within), 'travel' => dmd_create_travel($cctx, $user, $data, $within), 'other' => dmd_create_other($cctx, $data, $within) };
                og_reply($r + ['office'=>$cctx['display']], ($kind === 'pr' ? 'Purchase Request' : ($kind === 'travel' ? 'Travel reimbursement' : 'Document')).' created: '.$r['code']
                    .(!empty($cctx['createdFor']) ? ' for '.$cctx['display'].' (you are recorded as the creator)' : '').'.');
            case 'su_complete':
                $r = dms_complete($ctx, $data['codes'] ?? [], (string)($data['reason'] ?? ''));
                og_reply($r, count($r['done']).' document'.(count($r['done']) === 1 ? '' : 's').' marked completed.'.($r['already'] ? ' Already completed: '.implode(', ', $r['already']).'.' : ''));
            case 'su_delete':
                $r = dms_delete($ctx, $data['codes'] ?? [], (string)($data['reason'] ?? ''));
                og_reply($r, count($r['done']).' document'.(count($r['done']) === 1 ? '' : 's').' deleted. Their records, route and files are kept.'.($r['already'] ? ' Already deleted: '.implode(', ', $r['already']).'.' : ''));
            case 'su_edit':
                $r = dms_edit($ctx, (string)($data['code'] ?? ''), $data['fields'] ?? null, (string)($data['reason'] ?? ''), (string)($data['snapshot'] ?? ''));
                og_reply($r, $r['code'].' corrected (revision '.$r['revision'].': '.implode(', ', $r['changed']).').');
            case 'receive':
            case 'send':
                $codes = dmd_codes($data['codes'] ?? []);
                $dest = $action === 'send' ? dmr_destination((string)($data['dest'] ?? ''), !empty($data['sub'])) : '';
                // v4.4.0: a document may be sent to any office (the v3.29 "usual next office" check is gone)
                $done = []; $failed = [];
                foreach ($codes as $code) {
                    try { [$ok, $msg] = $action === 'receive' ? dmr_receive_one($ctx, $code) : dmr_send_one($ctx, $code, $dest); }
                    catch (OgError $e) { [$ok, $msg] = [false, $code.': '.$e->getMessage()]; }
                    catch (DmtsError $e) { [$ok, $msg] = [false, $code.': '.$e->getMessage()]; }
                    if ($ok) $done[] = ['code'=>$code, 'message'=>$msg]; else $failed[] = ['code'=>$code, 'message'=>$msg];
                }
                $verb = $action === 'receive' ? 'received' : 'sent';
                if (!$done) og_fail(count($failed) === 1 ? $failed[0]['message'] : 'Nothing was '.$verb.': '.implode(' ', array_column($failed, 'message')), 409);
                og_reply(['done'=>$done, 'failed'=>$failed, 'dest'=>$dest],
                    count($done).' document'.(count($done) === 1 ? '' : 's').' '.$verb.($action === 'send' ? ' to '.($dest !== '' ? $dest : 'any office (floating)') : ' at '.$ctx['display']).'.'
                    .($failed ? ' Not '.$verb.': '.implode(' ', array_column($failed, 'message')) : ''));
            case 'remark':
                dmr_remark($ctx, (string)($data['code'] ?? ''), (string)($data['text'] ?? ''));
                og_reply(['code'=>(string)$data['code']], 'Remark added.');
            case 'complete':
                og_reply(['code'=>(string)($data['code'] ?? '')], dmr_complete($ctx, (string)($data['code'] ?? ''), trim((string)($data['note'] ?? ''))));
            case 'admin_user_save': $r = dmx_user_save($ctx, $data); og_reply($r, $r['saved'] ? 'User updated in DMTS.' : 'Nothing changed.');
            case 'message_send': og_reply(dmd_message_send($ctx, (int)($data['id'] ?? 0), (string)($data['text'] ?? '')));
            case 'conversation_start': og_reply(dmd_conversation_start($ctx, (string)($data['to'] ?? ''), (string)($data['code'] ?? ''), (string)($data['text'] ?? '')), 'Message sent.');
            case 'watch': og_reply(dma_watch($ctx, (string)($data['code'] ?? '')), 'Watching. You will be notified when it moves.');
            case 'unwatch': og_reply(dma_unwatch($ctx, (string)($data['code'] ?? '')), 'No longer watching.');
            case 'remind': $r = dma_remind($ctx, (string)($data['code'] ?? '')); og_reply($r, $r['message']);
            case 'transfer': $r = dmt_create($ctx, (string)($data['code'] ?? ''), (string)($data['toId'] ?? '')); og_reply($r, 'Transferred to '.$r['to'].'. They will see it under My Actions > Incoming.');
            case 'transfer_check': dmt_need(); $f = dmt_check($ctx, (string)($data['code'] ?? '')); og_reply(['code'=>strtoupper(trim((string)($data['code'] ?? ''))), 'kind'=>$f['kind']]);
            case 'transfer_batch':
                $codes = is_array($data['codes'] ?? null) ? $data['codes'] : [];
                $r = dmt_batch($ctx, (string)($data['toId'] ?? ''), $codes);
                if (!$r['done']) og_fail('Nothing was transferred: '.implode(' ', array_map(fn($x) => $x['code'].': '.$x['message'], $r['failed'])), 409);
                og_reply($r, count($r['done']).' document'.(count($r['done']) === 1 ? '' : 's').' transferred to '.$r['to'].'. They will see '.(count($r['done']) === 1 ? 'it' : 'them').' under My Actions > Incoming.');
            case 'transfer_cancel': $r = dmt_cancel($ctx, (int)($data['id'] ?? 0)); og_reply($r, 'Transfer of '.$r['code'].' cancelled.');
            case 'transfer_accept': $r = dmt_accept($ctx, (int)($data['id'] ?? 0)); og_reply($r, $r['code'].' accepted. It is now yours.');
            case 'followup':
                og_reply(['code'=>(string)($data['code'] ?? '')], dmd_followup_send($ctx, (string)($data['code'] ?? ''), (string)($data['receiptId'] ?? ''), (string)($data['message'] ?? '')));
            // v4.6.3: Ship Document (app/dmts_ship.php)
            case 'ship_tag':
                $r = dsh_tag($ctx, is_array($data['codes'] ?? null) ? $data['codes'] : (preg_split('/[\s,]+/', (string)($data['codes'] ?? '')) ?: []), (string)($data['liaison'] ?? ''), (string)($data['dest'] ?? ''), (string)($data['note'] ?? ''));
                if (!$r['done']) og_fail('Nothing was tagged: '.implode(' ', array_column($r['failed'], 'message')), 409);
                og_reply($r, count($r['done']).' document'.(count($r['done']) === 1 ? '' : 's').' tagged For Shipping to '.$r['destName'].' · liaison officer '.$r['liaison'].'.'
                    .($r['failed'] ? ' Not tagged: '.implode(' ', array_column($r['failed'], 'message')) : ''));
            case 'ship_untag': $r = dsh_untag($ctx, (int)($data['id'] ?? 0)); og_reply($r, $r['code'].' removed from shipping. It routes normally again.');
            case 'ship_scan':
                $r = dsh_scan($ctx, (string)($data['code'] ?? ''), (string)($data['package'] ?? ''));
                og_reply($r, $r['already'] ? $r['code'].' is already in Waybill '.$r['waybill']['no'].'.' : $r['code'].' added to Waybill '.$r['waybill']['no'].'.');
            case 'ship_unpack': $r = dsh_unpack($ctx, (int)($data['id'] ?? 0)); og_reply($r, $r['code'].' taken out of the waybill. It is still For Shipping.');
            case 'ship_package': og_reply(dsh_package($ctx, (int)($data['id'] ?? 0), (string)($data['package'] ?? '')), 'Package type saved.');
            case 'ship_ship':
                $r = dsh_ship($ctx, (int)($data['id'] ?? 0));
                og_reply($r, 'Waybill '.$r['waybill']['no'].' shipped to '.$r['waybill']['destName'].' with '.count($r['codes']).' document'.(count($r['codes']) === 1 ? '' : 's').'.');
            case 'ship_receive':
                $r = dsh_receive($ctx, (int)($data['id'] ?? 0), is_array($data['results'] ?? null) ? $data['results'] : [], (string)($data['remarks'] ?? ''));
                $t = $r['tally'];
                og_reply($r, 'Waybill '.$r['no'].': '.$t['RECEIVED'].' received, '.$t['DAMAGED'].' damaged, '.$t['MISSING'].' missing, '.$t['OTHER'].' other.'
                    .($r['moved'] ? ' Moved outside Ship Document (recorded, not changed): '.implode('; ', array_map(fn($m) => $m['code'].' '.$m['now'], $r['moved'])).'.' : ''));
        }
        og_fail('Unknown action.', 400);
    } catch (DmtsError $e) { og_fail($e->getMessage(), str_contains($e->getMessage(), 'could not be reached') ? 503 : 409); }
} catch (Throwable $e) { og_error($e); }
