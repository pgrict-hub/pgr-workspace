<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — the one handler behind leave/api.php and travel/api.php (and their file.php / print.php).
 * Each endpoint passes its fixed KIND; every function in wf_flow.php refuses a request of the other kind (404), and og_user() already
 * refuses the whole script when the module (Leave Request / Travel Request) is turned off for the account. Authority to decide is
 * re-checked on every action by wf_decide(), never taken from this file.
 *
 *   GET  init · counts · list&group=&q=&page= · queue · detail&id=
 *        signature · credits&q=&page= (leave, HR only) · credit&person= · credit_people&q=
 *        v4.1.0 (leave): ledger&type=&page=[&person= (HR)] · post_preview&period=&q=&page= (HR)
 *        v4.1.1 (travel): places&level=provinces|cities|barangays&code=
 *   POST save (submit:true files it) · recall · cancel · withdraw_cancel · decide · file_part · file_delete · signature_delete · credit_save
 *        v4.1.1 (travel): order_send (Send again: the applicant or a Leave & Travel administrator)
 *        v4.1.0 (leave): post_exceptions (HR: days without pay / tardiness for the month due, 200 at a time) · post_run (HR: one batch of a month's posting)
 *   POST file_part uses raw bytes of at most WF_PART_BYTES in the body, the details in the address and the CSRF token in a header (no multipart).
 */
require_once __DIR__.'/auth.php';
require_once __DIR__.'/notify.php';
require_once __DIR__.'/wf_admin.php';
require_once __DIR__.'/wf_print.php';

/** What the screen needs to start: the person, the lists' counts, their approver roles, limits and the form's fixed choices. */
function wf_api_init(array $user, array $actor, string $kind): array {
    $me = (string)$actor['id'];
    $stages = [];
    foreach (wf_chain($kind) as $stage) {
        if ($stage === 'head') continue;
        if (wf_has_role($me, WF_STAGE_ROLE[$stage])) $stages[] = $stage;
    }
    $headOf = wf_head_offices_of($me, $kind);   // v4.14.0: also the offices this person approves for
    if ($headOf) array_unshift($stages, 'head');
    $queue = wf_queue($actor, $kind);
    $out = ['kind'=>$kind, 'today'=>wf_today(),
        'me'=>['id'=>$me, 'name'=>(string)$actor['full_name'], 'office'=>(string)$actor['office_ab'], 'department'=>(string)$actor['department'], 'position'=>(string)$actor['position'],
            'first_name'=>(string)$actor['first_name'], 'middle_name'=>(string)$actor['middle_name'], 'last_name'=>(string)$actor['last_name']],
        'counts'=>wf_counts($actor, $kind), 'approver'=>['stages'=>$stages, 'headOf'=>$headOf, 'waiting'=>count($queue)],
        'limits'=>['part_bytes'=>WF_PART_BYTES, 'support_bytes'=>WF_SUPPORT_LIMIT, 'signature_bytes'=>WF_SIGNATURE_LIMIT, 'max_files'=>WF_MAX_FILES],
        'signature'=>wf_signature_status($actor), 'route_problems'=>wf_route_problems($kind, $actor),
        'labels'=>['stages'=>WF_STAGE_LABEL, 'actions'=>WF_ACTION_LABELS, 'groups'=>array_keys(WF_GROUPS)],
        'can_administer'=>pgr_admin_can($user, 'workflow')];
    if ($kind === 'travel') {
        if (!function_exists('wf_itin_config')) require_once __DIR__.'/wf_itinerary.php';
        $out['itinerary'] = wf_itin_config();   // v4.8.0: means of transportation and the daily travel expense rate
        try {   // v4.8.2: whether the person has a P12 certificate on file (the itinerary can then be signed digitally)
            if (!function_exists('pgr_cert_installed')) require_once __DIR__.'/signatures.php';
            $out['certificate'] = pgr_cert_installed() && (bool)og_one('SELECT TOP (1) 1 AS x FROM dbo.PGR_UserCertificates WHERE UserId=?', [(int)$user['id']]);
        } catch (Throwable $e) { $out['certificate'] = false; }
        $out['places_ok'] = wf_places_ok();             // v4.1.1: the form offers the place lists, or typed places when they cannot be read
        $out['delivery'] = wf_to_delivery_note($actor); // v4.1.1: where the Travel Order will be emailed (the applicant's own HRMIS address)
    }
    if ($kind === 'leave') {
        // v5.5.0: the monthly +1.25 VL / SL of every ended month and this year's yearly credits are posted automatically (also by notify/cron.php).
        // Leave's init is also read by every Workspace Home (the approver check), so this runs whenever people use Workspace. A failure never stops the page.
        try { wf_post_auto(); } catch (Throwable $e) { error_log('PGR automatic leave credits: '.get_class($e).' '.$e->getMessage()); }
        $mine = wf_credit_get($me);
        $out['leave_types'] = WF_LEAVE_TYPES; $out['leave_details'] = WF_LEAVE_DETAILS; $out['credits'] = wf_credit_public($mine);
        $out['can_manage_credits'] = wf_can_manage_credits($actor); $out['credit_types'] = WF_ADDITIONAL_LEAVE_CREDITS;
        $out['my_credits'] = wf_credit_summary($mine, wf_today()); $out['leave_rules'] = WF_LEAVE_RULES;
        if ($out['can_manage_credits']) $out['posting'] = wf_post_status(wf_today()) + ['year'=>wf_year_status(wf_today()), 'last_month'=>wf_last_ended_month(wf_today()), 'automatic'=>true];
    }
    return $out;
}

function wf_api_handle(string $kind): never {
    if (!in_array($kind, ['leave', 'travel'], true)) { http_response_code(500); exit; }
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $raw = null;
        if ($method === 'POST' && ($_GET['action'] ?? '') === 'file_part') {
            $data = $_GET;
            $raw = file_get_contents('php://input', false, null, 0, WF_PART_BYTES + 1);
            if ($raw === false || $raw === '') og_fail('The file did not arrive. Try again.', 413);
        } else {
            $data = $method === 'POST' ? og_input() : $_GET;
        }
        if ($method === 'POST') og_csrf($data);
        $user = og_user();          // refuses the whole script when this module is turned off for the account
        og_release_session();       // SQL work never holds the shared PHP session
        $actor = wf_actor($user);
        if ($kind === 'leave') wf_credits_ready();   // v4.1.0 needs database/050
        if ($kind === 'travel') { wf_to_ready(); wf_group_ready(); }   // v4.1.1 needs database/052, v4.3.0 needs 055
        $action = (string)($data['action'] ?? '');
        $id = (int)($data['id'] ?? 0);
        if ($method === 'GET') {
            switch ($action) {
                case 'init': og_reply(wf_api_init($user, $actor, $kind));
                case 'counts': og_reply(['counts'=>wf_counts($actor, $kind), 'waiting'=>count(wf_queue($actor, $kind))]);
                case 'list': og_reply(wf_list_mine($actor, $kind, $data));
                case 'queue': og_reply(['rows'=>wf_queue($actor, $kind)]);
                case 'detail': og_reply(wf_detail($actor, $kind, $id, $user));
                case 'signature': og_reply(wf_signature_status($actor));
                case 'credits': if ($kind !== 'leave') break; og_reply(wf_credit_list($actor, $data));
                case 'credit': if ($kind !== 'leave') break; og_reply(wf_credit_one($actor, (string)($data['person'] ?? '')));
                case 'credit_people': if ($kind !== 'leave') break; og_reply(wf_credit_people($actor, (string)($data['q'] ?? '')));
                case 'no_balance': if ($kind !== 'leave') break; og_reply(wf_no_balance_list($actor, (string)($data['q'] ?? ''), (int)($data['page'] ?? 1)));   // v5.5.0 Leave Credits card (HR)
                case 'ledger': {   // the leave card: your own, or (HR) anyone's
                    if ($kind !== 'leave') break;
                    $who = (string)($data['person'] ?? '');
                    if ($who !== '' && $who !== (string)$actor['id'] && !wf_can_manage_credits($actor)) og_fail('Only HR can read another employee’s leave card.', 403);
                    og_reply(wf_ledger_page($who !== '' ? $who : (string)$actor['id'], (string)($data['type'] ?? ''), (int)($data['page'] ?? 1)));
                }
                case 'places': {   // v4.1.1: Province → City/Municipality → Barangay lists of the travel form (read only)
                    if ($kind !== 'travel') break;
                    $rows = wf_places((string)($data['level'] ?? ''), (string)($data['code'] ?? ''));
                    og_reply(['rows'=>$rows ?? [], 'ok'=>$rows !== null]);
                }
                case 'people_for_travel': {   // v4.3.0: the filer's HRMIS department for a group request, with overlapping trips (read only)
                    if ($kind !== 'travel') break;
                    og_reply(wf_people_for_travel($actor, $data));
                }
                case 'people_any': {   // v4.14.0: Travel "Someone else": active employees of any office matching a search (read only)
                    if ($kind !== 'travel') break;
                    og_reply(wf_people_any($actor, (string)($data['q'] ?? '')));
                }
                case 'fund_offices': {   // v4.2.0: the offices the travel form offers as Source of fund (read only)
                    if ($kind !== 'travel') break;
                    og_reply(wf_fund_offices());
                }
                case 'itineraries': if ($kind !== 'travel') break; og_reply(['rows'=>wf_itin_previous($actor)]);   // v4.8.4: own earlier itineraries to reuse (read only)
                case 'post_preview': if ($kind !== 'leave') break; og_reply(wf_post_preview($actor, (string)($data['period'] ?? ''), (string)($data['q'] ?? ''), (int)($data['page'] ?? 1)));
            }
            og_fail('Unknown action.', 400);
        }
        switch ($action) {
            case 'save': {
                $r = wf_save($actor, $kind, $data);
                og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status'], 'stage'=>wf_stage_of($r), 'ref'=>wf_ref($r)], !empty($data['submit']) ? 'Submitted. It now waits for '.wf_waiting_for($r).'.' : 'Draft saved.');
            }
            case 'recall': { $r = wf_recall($actor, $kind, $data); og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status']], 'Withdrawn. You can edit it and submit it again.'); }
            case 'cancel': { $r = wf_cancel($actor, $kind, $data); og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status']], $r['status'] === 'cancel_pending' ? 'Cancellation requested. The Governor decides.' : 'Cancelled.'); }
            case 'remove_traveller': {   // v4.3.0: the filer asks to take one traveller off an approved group request
                if ($kind !== 'travel') break;
                $r = wf_remove_traveller($actor, $data); og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status']], 'Removal requested. The Governor’s office decides; the Travel Order is re-issued when it is approved.');
            }
            case 'withdraw_cancel': { $r = wf_withdraw_cancel($actor, $kind, $data); og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status']], 'Cancellation request withdrawn.'); }
            case 'decide': {
                unset($GLOBALS['wf_to_delivery']);
                if ($kind === 'travel' && ($data['decision'] ?? '') === 'approve') { ignore_user_abort(true); @set_time_limit(60); }   // v4.1.1: the Travel Order email is sent after the approval commits
                $r = wf_decide($actor, $kind, $data);
                $delivery = $GLOBALS['wf_to_delivery'] ?? null;
                og_reply(['id'=>(int)$r['id'], 'version'=>(int)$r['version'], 'status'=>$r['status'], 'stage'=>wf_stage_of($r), 'email'=>$delivery ? ['result'=>$delivery['result']] : null], wf_decide_message($r, $delivery));
            }
            case 'decide_together': {   // v4.3.0: the Governor step approves several requests for one trip into one Travel Order
                if ($kind !== 'travel') break;
                unset($GLOBALS['wf_to_delivery']); ignore_user_abort(true); @set_time_limit(120);
                $res = wf_decide_together($actor, $data);
                $delivery = $GLOBALS['wf_to_delivery'] ?? null;
                $m = 'Approved together: '.count($res['ids']).' requests, Travel Order '.$res['order']['printed_no'].'.';
                if ($delivery) $m .= $delivery['result'] === 'sent' ? ' Emailed — '.$delivery['detail'].'.' : ' Email not sent: '.wf_to_sentence((string)$delivery['detail']);
                og_reply(['order'=>['printed_no'=>(string)$res['order']['printed_no']], 'ids'=>$res['ids'], 'email'=>$delivery ? ['result'=>$delivery['result']] : null], $m);
            }
            case 'order_send': {   // v4.1.1: "Send again" — the applicant or a Leave & Travel administrator
                if ($kind !== 'travel') break;
                $res = wf_to_send_request($user, $actor, $data);
                og_reply($res, $res['result'] === 'sent' ? 'Travel Order '.$res['printed_no'].' emailed'.((int)($res['count'] ?? 1) > 1 ? ' — '.$res['detail'].'.' : ' to '.$res['to'].'.') : 'Not sent: '.wf_to_sentence($res['detail']));
            }
            case 'file_part': og_reply(wf_file_part($actor, $kind, $data, (string)$raw));
            case 'file_delete': wf_file_delete($actor, $kind, (string)($data['file_id'] ?? '')); og_reply(null, 'Attachment removed.');
            case 'signature_delete': wf_signature_delete($actor); og_reply(wf_signature_status($actor), 'Your eSignature image was removed.');
            case 'credit_save': if ($kind !== 'leave') break; { $c = wf_credit_save_request($actor, $data); og_reply($c, 'Leave balance saved.'.(isset($c['warning']) ? ' '.$c['warning'] : '')); }
            case 'post_exceptions': if ($kind !== 'leave') break; { $r = wf_post_exceptions_save($actor, $data); og_reply($r, $r['saved'] ? 'Exceptions saved.' : 'No exceptions to save.'); }
            case 'post_run': if ($kind !== 'leave') break; { $r = wf_post_run($actor, $data); og_reply($r, $r['done'] ? $r['label'].' credits posted.' : 'Posting '.$r['label'].'…'); }
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
    exit;
}

/** One attachment or signature image the person may see (GET ?id=<file>[&dl=1]). */
function wf_file_handle(string $kind): never {
    og_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
        $user = og_user();
        og_release_session();
        $actor = wf_actor($user);
        $f = wf_file_open($actor, $kind, (string)($_GET['id'] ?? ''), isset($_GET['r']) && is_string($_GET['r']) && ctype_digit($_GET['r']) && strlen($_GET['r']) < 10 ? (int)$_GET['r'] : 0);
        $name = preg_replace('/[^\w.\- ]+/u', '_', $f['name']) ?: 'attachment';
        $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $name) ?: 'attachment';
        $pdf = $f['mime'] === 'application/pdf';
        header('Content-Type: '.$f['mime']);
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: '.($pdf || !empty($_GET['dl']) ? 'attachment' : 'inline').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($name));
        header('Content-Length: '.strlen($f['bytes']));
        header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; sandbox");
        header('Cross-Origin-Resource-Policy: same-origin');
        echo $f['bytes'];
    } catch (Throwable $e) {
        http_response_code($e instanceof OgError ? $e->status : 500);
        header('Content-Type: text/plain; charset=utf-8'); header('Cache-Control: no-store');
        echo $e instanceof OgError ? $e->getMessage() : 'The file could not be opened.';
        if (!($e instanceof OgError)) error_log('PGR '.$kind.' file: '.$e->getMessage());
    }
    exit;
}

/** The printable page of a request the person may read (GET ?id=[&doc=request|order][&instructions=1]). Nothing is printed by itself. */
function wf_print_handle(string $kind): never {
    og_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') { header('Allow: GET'); og_fail('Method not allowed.', 405); }
        $user = og_user();
        og_release_session();
        $actor = wf_actor($user);
        if ($kind === 'travel') { wf_to_ready(); wf_group_ready(); }   // v4.1.1 needs database/052, v4.3.0 needs 055
        $doc = (string)($_GET['doc'] ?? 'request'); if (!in_array($doc, ['request', 'order', 'itinerary'], true)) og_fail('Unknown document.', 400);
        if ($kind === 'travel' && $doc === 'order' && ($pdf = wf_print_order_pdf($actor, (int)($_GET['id'] ?? 0))) !== null) {   // v4.1.1: the saved Travel Order PDF
            $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $pdf['name']) ?: 'Travel Order.pdf';
            header('Content-Type: application/pdf');
            header('X-Content-Type-Options: nosniff');
            header('Content-Disposition: '.(!empty($_GET['dl']) ? 'attachment' : 'inline').'; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($pdf['name']));
            header('Content-Length: '.strlen($pdf['bytes']));
            header('Cache-Control: private, no-store');
            header('Cross-Origin-Resource-Policy: same-origin');   // no CSP sandbox: the browser's PDF viewer does not open in one (as projects/file.php)
            echo $pdf['bytes'];
            exit;
        }
        $html = wf_print_page($actor, $kind, (int)($_GET['id'] ?? 0), $doc, !empty($_GET['instructions']));
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: private, no-store');
        header("Content-Security-Policy: default-src 'none'; img-src 'self' data:; style-src 'self' 'unsafe-inline'; script-src 'self'; frame-ancestors 'self'");
        echo $html;
    } catch (Throwable $e) {
        http_response_code($e instanceof OgError ? $e->status : 500);
        header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
        if (!($e instanceof OgError)) error_log('PGR '.$kind.' print: '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Print</title><body style="font:15px system-ui,sans-serif;padding:32px;color:#37352f"><h2 style="font-weight:600">Nothing to print</h2><p>'
            .htmlspecialchars($e instanceof OgError ? $e->getMessage() : 'The document could not be prepared. Tell IT.', ENT_QUOTES).'</p><p><a href="javascript:window.close()">Close this tab</a></p>';
    }
    exit;
}

/** Administration → Leave & Travel approvers (separate script outside the Leave / Travel folders, so turning Leave off never locks an administrator out). */
function wf_admin_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $data = $method === 'POST' ? og_input() : $_GET;
        if ($method === 'POST') og_csrf($data);
        $user = og_user();
        og_release_session();
        wf_admin_gate($user);   // Administration gate + the “Leave & Travel approvers” right; also checks the 045 script is installed
        $action = (string)($data['action'] ?? '');
        if ($method === 'GET') {
            switch ($action) {
                case 'overview': og_reply(wf_admin_overview($user));
                case 'people': og_reply(wf_admin_people((string)($data['q'] ?? '')));
                case 'options': { $pc = wf_people_choices(); og_reply(['people'=>$pc['people'], 'people_source'=>$pc['source'], 'people_complete'=>$pc['complete'], 'people_hidden'=>$pc['hidden'], 'designations'=>wf_designation_options()]); }   // v4.0.8: what the forms offer (nothing is typed); v4.0.9: people = every active HRMIS employee ('hrmis'), or the signed-in accounts only when HRMIS cannot be read ('accounts')
                case 'offices': { $complete = false; $list = wf_office_options(true, $complete); og_reply(['offices'=>$list, 'complete'=>$complete]); }   // v4.0.8: the full office list incl. MasterList (can be slower when MasterList is unreachable, so the page asks for it separately)
                case 'stuck': og_reply(wf_admin_stuck());
            }
            og_fail('Unknown action.', 400);
        }
        switch ($action) {
            case 'role_save': og_reply(wf_admin_role_save($user, $data), 'Assignment saved.');
            case 'role_remove': wf_admin_role_remove($user, $data); og_reply(null, 'Assignment removed.');
            case 'head_save': og_reply(wf_admin_head_save($user, $data), 'Department Head saved.');
            case 'head_remove': wf_admin_head_remove($user, $data); og_reply(null, 'Department Head removed.');
            case 'office_save': og_reply(wf_admin_office_save($user, $data), 'Department Head saved.');   // v4.14.0
            case 'office_remove': wf_admin_office_remove($user, $data); og_reply(null, 'Department Head removed.');
            case 'refresh': og_reply(wf_admin_refresh($user, (int)($data['id'] ?? 0)), 'The assigned approvers were refreshed.');
        }
        og_fail('Unknown action.', 400);
    } catch (Throwable $e) { og_error($e); }
    exit;
}
