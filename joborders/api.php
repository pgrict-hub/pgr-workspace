<?php
declare(strict_types=1);
/* Job Orders — staff side (inside PGR-WORKSPACE, HRMIS sign-in). */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/joborders.php';
require_once dirname(__DIR__).'/app/auth.php';
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $rawBytes = null;
    $rawActions = ['upload', 'cert_upload', 'sign_image', 'person_file'];
    if ($method === 'POST' && in_array($_GET['action'] ?? '', $rawActions, true)) {
        // whole file as raw bytes; details in the address (same approach as the other modules: no IIS / php.ini changes)
        $data = $_GET;
        $rawBytes = file_get_contents('php://input', false, null, 0, JO_MAX_UPLOAD + 1);
        if ($rawBytes === false || $rawBytes === '') og_fail('The file did not arrive. Try again.', 413);
        if (strlen($rawBytes) > JO_MAX_UPLOAD) og_fail('The file is larger than 6 MB.', 413);
    } elseif ($method === 'POST' && !str_contains($type, 'json')) {
        og_fail('Unexpected request. Reload the page and try again.', 400);
    } else {
        $data = $method === 'POST' ? og_input() : $_GET;
    }
    if ($method === 'POST') og_csrf($data);
    $user = og_user();
    og_release_session();
    jo_install();
    $roles = jo_roles($user);
    $actor = ['id'=>(string)$user['id'], 'name'=>(string)$user['full_name']];
    $action = (string)($data['action'] ?? '');
    $isStaff = jo_can($roles, 'staff', 'admin');
    $isApprover = jo_can($roles, 'approver', 'admin');
    $isAdmin = jo_can($roles, 'admin');
    $canWork = $isStaff || $isApprover;
    $canSeeBank = $isStaff || $isApprover;              // OG staff, the EA and the Governor (approvers), Super Admins
    $ids = static function (array $d): array { $v = $d['ids'] ?? ($d['id'] ?? null); if (!is_array($v)) $v = [$v]; $out = []; foreach ($v as $x) $out[] = og_id($x); if (!$out) og_fail('Choose at least one order.', 422); return array_values(array_unique($out)); };

    if ($method === 'GET') {
        switch ($action) {
            case 'init':
                jo_sweep();
                og_reply(['roles'=>$roles, 'actor'=>$actor, 'settings'=>jo_public_settings(), 'offices'=>jo_offices(true), 'positions'=>jo_positions(), 'statuses'=>JO_STATUS, 'signModes'=>JO_SIGN,
                    'counts'=>jo_counts($roles), 'today'=>jo_today(), 'year'=>(int)substr(jo_today(), 0, 4), 'psgc'=>jo_psgc_db() !== null, 'masterlist'=>jo_masterlist_db() !== null, 'lookups'=>jo_lookup_status(),
                    'years'=>array_map('intval', array_column(og_all('SELECT DISTINCT Yr FROM dbo.OGJO_Orders ORDER BY Yr DESC'), 'Yr'))]);
            case 'counts':     og_reply(jo_counts($roles));
            case 'list':       og_reply(jo_list($roles, $data) + ['counts'=>jo_counts($roles)]);
            case 'detail':     $o = jo_detail(og_id($data['id'] ?? null));   // 'allowed' = what the phone may offer (the server re-checks each action)
                $o['allowed'] = array_values(array_filter([$isStaff && $o['Status'] === 'draft' ? 'submit' : '', $isApprover && $o['Status'] === 'for_approval' ? 'approve' : '', $isApprover && $o['Status'] === 'for_approval' ? 'return' : '']));
                og_reply($o);
            case 'sign_image_preview': if (!$isAdmin) og_fail('Only a Super Admin sees the signature image.', 403); og_reply(['src'=>jo_sign_image_preview()]);
            case 'persons':    og_reply(jo_persons_list($data));
            case 'person':     og_reply(jo_person_detail(og_id($data['id'] ?? null)));
            case 'positions':  og_reply(jo_positions(trim((string)($data['q'] ?? ''))));
            case 'offices':    og_reply(jo_offices(($data['all'] ?? '') !== '1'));
            case 'psgc':       og_reply(jo_psgc((string)($data['what'] ?? ''), (string)($data['code'] ?? '')));
            case 'compliance': og_reply(jo_compliance((string)($data['period'] ?? jo_now()->format('Y-m')), $data));
            case 'settings':   og_reply(jo_public_settings());
            case 'activity':   og_reply(jo_activity(max(1, (int)($data['page'] ?? 1))));
            case 'feed':
                // what the Home feed shows: orders awaiting approval (oldest first) and this month's DTR / AR progress
                $awaiting = jo_list($roles, ['tab'=>'approval', 'pageSize'=>10]);
                $drafts = $isStaff ? jo_list($roles, ['tab'=>'drafts', 'pageSize'=>10]) : ['rows'=>[], 'total'=>0];
                og_reply(['awaiting'=>$awaiting['rows'], 'awaitingTotal'=>$awaiting['total'], 'drafts'=>$drafts['rows'], 'draftsTotal'=>$drafts['total'], 'counts'=>jo_counts($roles)]);
        }
        og_fail('Unknown action.', 400);
    }

    if (!$canWork) og_fail('Your Job Orders role is view-only.', 403);
    switch ($action) {
        // --- orders
        case 'order_save':
            if (!$isStaff) og_fail('Only JO staff draft orders.', 403);
            $saved = jo_order_save($actor, $data);
            og_reply($saved, ($saved['created'] ?? 0) > 1 ? $saved['created'].' drafts created — one job order per person.' : 'Saved.');
        case 'order_submit':  if (!$isStaff) og_fail('Only JO staff send drafts for approval.', 403); $r = jo_order_submit($actor, $ids($data)); og_reply($r, $r['submitted'].' sent for approval.');
        case 'order_delete':  if (!$isStaff) og_fail('Only JO staff delete drafts.', 403); og_reply(jo_order_delete($actor, og_id($data['id'] ?? null)), 'Draft deleted.');
        case 'order_renew':   if (!$isStaff) og_fail('Only JO staff draft renewals.', 403); og_reply(jo_order_renew($actor, og_id($data['id'] ?? null)), 'Renewal drafted.');
        case 'order_approve':
            if (!$isApprover) og_fail('Only the Governor or the Executive Assistant approves job orders.', 403);
            $overrides = is_array($data['orderDates'] ?? null) ? $data['orderDates'] : [];
            $r = jo_order_approve($actor, $ids($data), $overrides);
            $n = count($r['approved']);
            og_reply($r, $n.' approved'.($n ? ', numbered '.($r['approved'][0]['controlNo']).($n > 1 ? ' to '.end($r['approved'])['controlNo'] : '') : '').($r['signed'] ? ' and signed' : ($n ? ' — digital signature pending (no certificate on file)' : '')).'.');
        case 'order_return':  if (!$isApprover) og_fail('Only approvers return orders.', 403); og_reply(jo_order_return($actor, og_id($data['id'] ?? null), jo_text($data, 'note', 300)), 'Returned to draft.');
        case 'order_cancel':  og_reply(jo_order_end($actor, og_id($data['id'] ?? null), 'cancelled', jo_text($data, 'note', 500), null), 'Order cancelled.');
        case 'order_end':     og_reply(jo_order_end($actor, og_id($data['id'] ?? null), 'ended', jo_text($data, 'note', 500), jo_date($data['endDate'] ?? '', 'end date', false)), 'Order ended.');
        case 'order_remarks': og_reply(jo_order_remarks($actor, og_id($data['id'] ?? null), jo_text($data, 'remarks', 1000)), 'Remarks saved.');
        case 'order_pdf':     og_reply(['signed'=>jo_order_render($actor, og_id($data['id'] ?? null))], 'Document regenerated.');
        case 'sign_pending':  if (!$isApprover && !$isAdmin) og_fail('Only approvers sign pending orders.', 403); $r = jo_sign_pending($actor);
            og_reply($r, $r['signed'].' order'.($r['signed'] === 1 ? '' : 's').' signed'.($r['repaired'] ? ', '.$r['repaired'].' earlier order'.($r['repaired'] === 1 ? '' : 's').' re-signed with the visible signature' : '').'.');
        case 'sign_test':     if (!$isApprover && !$isAdmin) og_fail('Only approvers test the signature.', 403); og_reply(jo_sign_selftest(!empty($data['id']) ? og_id($data['id']) : null));
        case 'sign_repair':   if (!$isApprover && !$isAdmin) og_fail('Only approvers re-sign orders.', 403); $r = jo_sign_repair($actor);
            og_reply($r, $r['repaired'] ? $r['repaired'].' of '.$r['checked'].' signed orders re-signed — they now show the visible PNPKI signature.' : 'All '.$r['checked'].' signed orders already have a valid, visible signature.');
        // --- persons
        case 'person_save':   if (!$isStaff) og_fail('Only JO staff edit profiles.', 403); og_reply(jo_person_save($actor, $data), 'Profile saved.');
        case 'bank_reveal':   if (!$canSeeBank) og_fail('You may not view bank account numbers.', 403); og_reply(jo_bank_reveal($actor, og_id($data['id'] ?? null)));
        case 'person_file':   if (!$isStaff) og_fail('Only JO staff upload files.', 403); og_reply(jo_person_file_save($actor, og_id($data['id'] ?? null), ($data['kind'] ?? '') === 'photo' ? 'photo' : 'idscan', (string)($data['name'] ?? 'file'), '', (string)$rawBytes), 'File saved.');
        // --- DTR / AR
        case 'compliance_mark': if (!$isStaff) og_fail('Only JO staff record DTR and accomplishment reports.', 403); og_reply(jo_compliance_mark($actor, og_id($data['id'] ?? null), (string)($data['doc'] ?? ''), !empty($data['on']), jo_text($data, 'note', 300), jo_date($data['day'] ?? '', 'the date received', false)));
        case 'compliance_bulk':
            if (!$isStaff) og_fail('Only JO staff record DTR and accomplishment reports.', 403);
            $on = !empty($data['on']); $docs = is_array($data['docs'] ?? null) ? $data['docs'] : [(string)($data['docs'] ?? '')];
            $r = jo_compliance_bulk($actor, is_array($data['ids'] ?? null) ? $data['ids'] : [], $docs, $on, jo_date($data['day'] ?? '', 'the date received', false));
            $what = count(array_intersect(['dtr', 'ar'], $docs)) === 2 ? 'DTR and accomplishment report' : (in_array('dtr', $docs, true) ? 'DTR' : 'Accomplishment report');
            og_reply($r, $r['changed'] ? $what.($on ? ' marked received' : ' marks removed').' — '.$r['changed'].' change'.($r['changed'] === 1 ? '' : 's').'.' : 'Nothing to change — already as asked.');
        case 'compliance_add':  if (!$isStaff) og_fail('Only JO staff edit the list.', 403); og_reply(jo_compliance_add($actor, (string)($data['period'] ?? ''), og_id($data['personId'] ?? null)), 'Added to the list.');
        case 'sweep':           if (!$isStaff) og_fail('Only JO staff open the month.', 403); $r = jo_sweep(preg_match('/^\d{4}-\d{2}$/', (string)($data['period'] ?? '')) ? (string)$data['period'] : null, true); og_reply($r, $r['created'] ? $r['created'].' added for '.$r['period'].' — everyone with a job order that month is now on the list.' : 'Everyone with a job order in '.$r['period'].' is already on the list.');
        // --- settings (Super Admin and JO staff keep the lists; the certificate is Super Admin only)
        case 'offices_sync':  if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); $r = jo_offices_sync($actor); og_reply($r + ['offices'=>jo_offices(false)], $r['added'].' offices added, '.$r['updated'].' renamed.');
        case 'office_save':   if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); jo_office_save($actor, $data); og_reply(jo_offices(false), 'Office saved.');
        case 'station_save':  if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); jo_sub_save($actor, 'station', $data); og_reply(jo_offices(false), 'Station saved.');
        case 'station_delete':if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); jo_sub_delete($actor, 'station', $data); og_reply(jo_offices(false), 'Station removed.');
        case 'fund_save':     if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); jo_sub_save($actor, 'fund', $data); og_reply(jo_offices(false), 'Fund saved.');
        case 'fund_delete':   if (!$isStaff) og_fail('Only JO staff manage the lists.', 403); jo_sub_delete($actor, 'fund', $data); og_reply(jo_offices(false), 'Fund removed.');
        case 'settings_save':
            if (!$isStaff) og_fail('Only JO staff change settings.', 403);
            $st = is_array($data['settings'] ?? null) ? $data['settings'] : [];
            foreach (['governor_name', 'governor_title', 'office_line1', 'office_line2', 'footer_line1', 'footer_line2', 'og_office_code'] as $k) jo_setting_set($k, jo_text($st, $k, 300, true, str_replace('_', ' ', $k)), $actor);
            if (!empty($data['newCronKey'])) jo_setting_set('cron_key', bin2hex(random_bytes(16)), $actor);
            jo_audit(null, null, $actor, 'settings_saved', 'Job Orders settings updated');
            og_reply(jo_public_settings(), 'Settings saved.');
        case 'cert_upload':   if (!$isAdmin) og_fail('Only a Super Admin uploads the Governor\'s certificate.', 403); og_reply(['cert_info'=>jo_cert_upload($actor, (string)$rawBytes, (string)($data['password'] ?? ''))] + jo_public_settings(), 'Certificate stored. Pending orders can now be signed.');
        case 'cert_remove':   if (!$isAdmin) og_fail('Only a Super Admin removes the certificate.', 403); jo_cert_remove($actor); og_reply(jo_public_settings(), 'Certificate removed.');
        case 'sign_image':    // in parts (?uploadId=…&index=…&total=…); a single-part call with no uploadId still works
            if (!$isAdmin) og_fail('Only a Super Admin uploads the signature image.', 403);
            if (empty($data['uploadId'])) { jo_sign_image_upload($actor, (string)$rawBytes); og_reply(jo_public_settings(), 'Signature image stored.'); }
            $r = jo_sign_image_part($actor, $data, (string)$rawBytes);
            og_reply($r, !empty($r['complete']) ? 'Signature image stored. New and re-signed orders show it.' : '');
        case 'sign_image_remove': if (!$isAdmin) og_fail('Only a Super Admin removes the signature image.', 403); jo_sign_image_remove($actor); og_reply(jo_public_settings(), 'Signature image removed.');
        // --- import
        case 'upload':        if (!$isStaff) og_fail('Only JO staff import.', 403); og_reply(['uploadId'=>jo_upload_store($actor, 'xlsx', (string)($data['name'] ?? 'JO_Database.xlsx'), (string)$rawBytes)]);
        case 'import':        if (!$isStaff) og_fail('Only JO staff import.', 403); $yr = (int)($data['year'] ?? 0); if ($yr < 2020 || $yr > 2100) og_fail('Choose the year of the spreadsheet.', 422);
                              $r = jo_import($actor, (string)($data['uploadId'] ?? ''), $yr, !empty($data['commit'])); og_reply($r, !empty($data['commit']) ? $r['created'].' job orders imported.' : '');
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $e) { og_error($e); }
