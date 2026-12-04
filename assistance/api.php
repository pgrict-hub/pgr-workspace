<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/assistance.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $chunkBytes = null;
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'chunk') {
        // A part of a file arrives as raw bytes (no PHP temporary upload file, no php.ini/IIS settings involved).
        // Its details come in the address: ?action=chunk&uploadId=…&index=…&total=…&size=…&name=…
        $data = $_GET;
        $chunkBytes = file_get_contents('php://input');
        if ($chunkBytes === false || $chunkBytes === '') og_fail('Part of the file did not arrive. Reload the page and try again.', 413);
    } elseif ($method === 'POST' && !str_contains($type, 'json')) {
        og_fail('Unexpected request. Reload the page and try again.', 400);
    } else {
        $data = $method === 'POST' ? og_input() : $_GET;
    }
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    ar_installed();
    $roles = ar_roles($user);
    $actor = ar_actor($user);
    $action = (string)($data['action'] ?? '');

    if ($method === 'GET') {
        switch ($action) {
            case 'init': og_reply(['roles'=>$roles, 'actor'=>$actor, 'settings'=>ar_settings(), 'municipalities'=>AR_MUNICIPALITIES,
                'beneficiaryTypes'=>AR_BENEFICIARY_TYPES, 'documents'=>AR_DOCUMENTS, 'defaultDocuments'=>AR_DEFAULT_DOCUMENTS,
                'decisionBasis'=>AR_DECISION_BASIS, 'dmts'=>['enabled'=>dmts_enabled(), 'trackUrl'=>dmts_track_base()], 'marketChecklist'=>['activities'=>array_column(AR_MARKET_ACTIVITIES, 0), 'params'=>AR_MARKET_PARAMS, 'considered'=>array_values(array_filter(AR_MARKET_CONSIDERED))], 'year'=>ar_current_year(), 'chunkBytes'=>ar_chunk_bytes(), 'maxFileBytes'=>AR_MAX_FILE]);
            case 'overview': ar_dmts_auto_sync(); og_reply(ar_overview($roles));
            case 'list': if (in_array($data['status'] ?? '', ['processing','approved','open'], true)) ar_dmts_auto_sync(); og_reply(ar_list($data));
            case 'detail': $det = ar_detail(og_id($data['id'] ?? null)); og_reply($det + ['allowed'=>ar_allowed_actions($roles, $det)]);
            case 'search': og_reply(ar_search((string)($data['q'] ?? '')));
            case 'repeats':
                $year = (int)($data['year'] ?? ar_current_year());
                og_reply(ar_repeats($year, ar_applicant_key((string)($data['name'] ?? '')), (int)($data['exclude'] ?? 0)));
            case 'budget': og_reply(ar_budget_page((int)($data['year'] ?? ar_current_year()), $data));
            case 'activity': og_reply(ar_activity((int)($data['page'] ?? 1)));
            case 'settings': og_reply(ar_settings());
            case 'dmts_track':   // Processing tab: the DMTS route of one request, read live
                $id = og_id($data['id'] ?? null);
                $live = dmts_enabled() ? ar_dmts_refresh($id, true) : null;
                $r = og_one('SELECT Id, DmtsTrackingNo, DmtsOffice, DmtsStatus, DmtsCheque, DmtsIssuedAt, DmtsIssuedBy FROM dbo.OGAR_Requests WHERE Id=?', [$id]);
                og_reply(['request'=>$r, 'live'=>$live, 'trackUrl'=>dmts_track_base()]);
        }
        og_fail('Unknown action.', 400);
    }

    switch ($action) {
        case 'chunk':
            ar_require($roles, 'staff', 'approver');
            og_reply(ar_receive_chunk($actor, $data, (string)$chunkBytes));
        case 'create':         og_reply(ar_create($actor, $roles, $data), 'Request recorded.');
        case 'update':         og_reply(ar_update($actor, $roles, $data), 'Changes saved.');
        case 'import':         og_reply(ar_import_batch($actor, $roles, $data));
        case 'delete':
            $code = (string)(og_one('SELECT DmtsTrackingNo FROM dbo.OGAR_Requests WHERE Id=?', [og_id($data['id'] ?? null)])['DmtsTrackingNo'] ?? '');
            $out = ar_delete($actor, $roles, $data);
            if ($code !== '' && dmts_enabled()) { try { dmts_cancel($code, $actor['name'], 'Request deleted in PGR-WORKSPACE: '.trim((string)($data['reason'] ?? ''))); } catch (DmtsError $e) { og_reply($out, 'Request deleted. DMTS still shows '.$code.' as active: '.$e->getMessage()); } }
            og_reply($out, 'Request deleted.');
        case 'save_form':
            // The DV particulars also describe the DMTS ticket: keep them in step (only if DMTS still shows what OG wrote).
            $before = ($data['form'] ?? '') === 'DV' ? ar_request(og_id($data['id'] ?? null)) : null;
            $out = ar_save_form($actor, $roles, $data);
            if ($before && $before['DmtsTrackingNo'] !== '' && dmts_enabled()) {
                try { dmts_set_purpose($before['DmtsTrackingNo'], $before['ReferenceNo'], ar_dmts_purpose($before), ar_dmts_purpose(ar_request((int)$before['Id']))); }
                catch (DmtsError $e) { og_reply($out, 'Form saved. The DMTS description was not updated: '.$e->getMessage()); }
            }
            og_reply($out, 'Form saved.');
        case 'tracking':       og_reply(ar_set_tracking($actor, $roles, $data), 'Tracking no. saved.');
        case 'upload':         og_reply(ar_upload($actor, $roles, $data), 'File added.');
        case 'submit':         og_reply(ar_transition($actor, $roles, 'submit', $data), 'Sent for approval.');
        case 'approve':        og_reply(ar_transition($actor, $roles, 'approve', $data), 'Approved.');
        case 'return':         og_reply(ar_transition($actor, $roles, 'return', $data), 'Returned to staff for correction.');
        case 'decline':        og_reply(ar_transition($actor, $roles, 'decline', $data), 'Declined.');
        case 'cancel':
            $out = ar_transition($actor, $roles, 'cancel', $data);
            $code = (string)(og_one('SELECT DmtsTrackingNo FROM dbo.OGAR_Requests WHERE Id=?', [og_id($data['id'] ?? null)])['DmtsTrackingNo'] ?? '');
            if ($code !== '' && dmts_enabled()) { try { dmts_cancel($code, $actor['name'], 'Request cancelled in PGR-WORKSPACE: '.trim((string)($data['reason'] ?? ''))); } catch (DmtsError $e) { og_reply($out, 'Request cancelled. DMTS still shows '.$code.' as active: '.$e->getMessage()); } }
            og_reply($out, 'Request cancelled.');
        case 'complete':       og_reply(ar_transition($actor, $roles, 'complete', $data), 'Request closed.');
        case 'issue_voucher':
            // The voucher is saved first. The request's DMTS tracking code is then made automatically if it has none yet
            // (a DMTS problem never undoes the voucher); if it already has one, the voucher is noted in DMTS.
            $out = ar_issue_voucher($actor, $roles, $data);
            $req = og_one('SELECT DmtsTrackingNo FROM dbo.OGAR_Requests WHERE Id=?', [(int)$out['id']]);
            if ($req && $req['DmtsTrackingNo'] === '') $out['dmts'] = ar_dmts_link((int)$out['id'], $user);
            else {
                $v = og_one('SELECT AmountCents, VoucherNo FROM dbo.OGAR_Vouchers WHERE Id=?', [(int)$out['voucher']]);
                ar_dmts_note((int)$out['id'], $actor['name'], 'Voucher of '.ar_peso((int)$v['AmountCents']).' issued in PGR-WORKSPACE'.($v['VoucherNo'] !== '' ? ' (DV '.$v['VoucherNo'].')' : '').'.');
                $out['dmts'] = ['state'=>'ok', 'code'=>$req['DmtsTrackingNo'] ?? '', 'existing'=>true];
            }
            og_reply($out, 'Voucher recorded and deducted from the budget.');
        case 'dmts_link':
            ar_require($roles, 'staff');
            $link = ar_dmts_link(og_id($data['id'] ?? null), $user);
            if ($link['state'] === 'failed') og_fail($link['message'], 409);
            if ($link['state'] === 'off') og_fail('The DMTS link is not set up in connection.php.', 409);
            og_reply($link, 'Tracking code '.$link['code'].' issued.');
        case 'update_voucher':
            $before = og_one('SELECT v.VoucherNo, r.DmtsTrackingNo FROM dbo.OGAR_Vouchers v JOIN dbo.OGAR_Requests r ON r.Id=v.RequestId WHERE v.Id=?', [og_id($data['voucherId'] ?? null)]);
            $out = ar_update_voucher($actor, $roles, $data);
            if ($before && $before['DmtsTrackingNo'] !== '' && dmts_enabled()) {
                try { dmts_set_voucher_no($before['DmtsTrackingNo'], (string)$before['VoucherNo'], trim((string)($data['voucherNo'] ?? ''))); }
                catch (DmtsError $e) { og_reply($out, 'Voucher updated. DMTS was not updated: '.$e->getMessage()); }
            }
            og_reply($out, 'Voucher updated.');
        case 'cancel_voucher':
            $out = ar_cancel_voucher($actor, $roles, $data);
            $v = og_one('SELECT AmountCents FROM dbo.OGAR_Vouchers WHERE Id=?', [og_id($data['voucherId'] ?? null)]);
            ar_dmts_note((int)$out['id'], $actor['name'], 'Voucher of '.ar_peso((int)($v['AmountCents'] ?? 0)).' cancelled in PGR-WORKSPACE: '.trim((string)($data['reason'] ?? '')));
            og_reply($out, 'Voucher cancelled. The amount is back in the budget.');
        case 'mark_released':  og_reply(ar_mark_released($actor, $roles, $data), 'Marked as released.');
        case 'unrelease':      $out = ar_unrelease($actor, $roles, $data); og_reply($out, $out['count'] > 1 ? 'Release marks removed from '.$out['count'].' vouchers.' : 'Release mark removed.');
        case 'release_date':   og_reply(ar_release_date($actor, $roles, $data), 'Release date corrected.');
        case 'budget':         og_reply(ar_budget_save($actor, $roles, $data), 'Budget saved.');
        case 'settings':       og_reply(ar_settings_save($actor, $roles, $data), 'Signatories saved.');
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $error) { og_error($error); }
