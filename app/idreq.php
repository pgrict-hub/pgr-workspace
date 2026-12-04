<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.9.9 - ID Request inside the Workspace (decision of 2026-11-28).
 *   The admin side of the ID Request system (id.romblon.com.ph/admin.php) brought into PGR-WORKSPACE, plus "My ID requests".
 *   Staff: dashboard counts, the list (status filter, search, pages), one request in full (photo, signature, contract),
 *   status changes and delete. Everyone else: their own requests and where they are.
 *   WHO IS STAFF: the same rule as the ID Request admin - the person's HRMIS access level (dbo.UserLevel.AccesLevel) is
 *   "admin". Read from HRMIS at each request; HRMIS is only read here.
 *   WHAT IT WRITES (approved by the system owner, 2026-11-28): the ID Request database's own table dbo.id_requests (status,
 *   remarks, delete), exactly as the ID Request admin does. Setting a request to On-Process runs the ID system's own procedure
 *   dbo.sp_CreateHRMISUserOnProcess (it makes the INACTIVE / PENDING HRMIS sign-up account, as the old admin does); nothing
 *   else is written to HRMIS. Ready for Pickup emails the employee through PGR-WORKSPACE's outgoing email.
 *   connection.php: 'id_database' (default PGR_ID_System) and 'id_hrmis_create' (default true; the test copy sets false).
 *   Every change is written to og_audit (request number and statuses only; no personal data, never the HRMIS password).
 */
require_once __DIR__.'/mailer.php';

const IDR_STATUSES = ['Pending', 'On-Process', 'Ready for Pickup', 'Printed', 'Rejected'];
const IDR_PAGE = 25;
const IDR_FILES = ['photo', 'signature', 'contract'];

function idr_db(): string {
    $n = (string)(og_config()['id_database'] ?? 'PGR_ID_System');
    if (!preg_match('/^[A-Za-z0-9_\-]{1,64}$/', $n)) og_fail('The ID Request database name in connection.php is not usable.', 503);
    return '['.$n.']';
}
function idr_t(): string { return idr_db().'.dbo.id_requests'; }
function idr_q(string $sql, array $p = []): array { return og_all($sql, $p, 'hrmis'); }
function idr_1(string $sql, array $p = []): ?array { return og_one($sql, $p, 'hrmis'); }

/** True when the person's HRMIS access level is admin (the ID Request admin's own rule). */
function idr_staff(array $user): bool {
    $id = (string)($user['hrmis_id'] ?? '');
    if ($id === '') return false;
    $r = idr_1("SELECT TOP(1) 1 AS ok FROM dbo.UserLevel WHERE UsersProfileId=? AND LOWER(LTRIM(RTRIM(AccesLevel)))='admin'", [$id]);
    return !empty($r['ok']);
}
function idr_need_staff(array $user): void { if (!idr_staff($user)) og_fail('Only ID Request staff (HRMIS access level admin) can open this.', 403); }

function idr_name(array $r): string {
    $n = trim(preg_replace('/\s+/u', ' ', ($r['first_name'] ?? '').' '.($r['middle_name'] ?? '').' '.($r['last_name'] ?? '').' '.($r['name_extension'] ?? '')) ?? '');
    return $n !== '' ? $n : 'No name';
}
function idr_days(?string $created): int {
    if (!$created) return 0;
    try { return (int)(new DateTimeImmutable(substr($created, 0, 19), new DateTimeZone('Asia/Manila')))->diff(new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->days; }
    catch (Throwable $e) { return 0; }
}
function idr_date(string $v): string { $t = $v !== '' ? strtotime(substr($v, 0, 10)) : false; return $t ? date('M j, Y', $t) : ''; }
function idr_id(mixed $v): int { $n = filter_var($v, FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]); if ($n === false) og_fail('Choose a request.', 422); return (int)$n; }
function idr_status(mixed $v): string { if (!is_string($v) || !in_array($v, IDR_STATUSES, true)) og_fail('Choose a status.', 422); return $v; }

function idr_counts(): array {
    $out = array_fill_keys(IDR_STATUSES, 0); $total = 0;
    foreach (idr_q('SELECT status, COUNT(*) AS n FROM '.idr_t().' GROUP BY status') as $r) { $s = (string)$r['status']; $out[$s] = ($out[$s] ?? 0) + (int)$r['n']; $total += (int)$r['n']; }
    $age = idr_1("SELECT SUM(CASE WHEN DATEDIFF(day, created_at, GETDATE()) BETWEEN 15 AND 21 THEN 1 ELSE 0 END) AS urgent,
        SUM(CASE WHEN DATEDIFF(day, created_at, GETDATE()) > 21 THEN 1 ELSE 0 END) AS critical FROM ".idr_t()." WHERE status='Pending'") ?? [];
    $week = idr_1('SELECT COUNT(*) AS n FROM '.idr_t().' WHERE created_at >= DATEADD(day, -7, GETDATE())') ?? [];
    return ['by'=>$out, 'total'=>$total, 'urgent'=>(int)($age['urgent'] ?? 0), 'critical'=>(int)($age['critical'] ?? 0), 'week'=>(int)($week['n'] ?? 0)];
}

function idr_list(array $g): array {
    $where = []; $p = [];
    $st = (string)($g['status'] ?? '');
    if ($st === 'overdue') { $where[] = "status='Pending' AND DATEDIFF(day, created_at, GETDATE()) > 14"; }
    elseif ($st !== '') { $where[] = 'status=?'; $p[] = idr_status($st); }
    $q = trim((string)($g['q'] ?? ''));
    if (mb_strlen($q) > 100) og_fail('The search is too long.', 422);
    if ($q !== '') {
        if (preg_match('/^#?(\d{1,9})$/', $q, $m)) { $where[] = '(id=? OR employee_no=?)'; $p[] = (int)$m[1]; $p[] = $m[1]; }
        else {
            $like = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $q).'%';
            $where[] = "(first_name+' '+ISNULL(middle_name,'')+' '+last_name LIKE ? OR first_name+' '+last_name LIKE ? OR last_name LIKE ? OR email LIKE ? OR department_name LIKE ? OR position_name LIKE ? OR employee_no LIKE ?)";
            array_push($p, $like, $like, $like, $like, $like, $like, $like);
        }
    }
    $w = $where ? ' WHERE '.implode(' AND ', $where) : '';
    $total = (int)(idr_1('SELECT COUNT(*) AS n FROM '.idr_t().$w, $p)['n'] ?? 0);
    $pages = max(1, (int)ceil($total / IDR_PAGE));
    $page = min($pages, max(1, (int)($g['page'] ?? 1)));
    $sort = ($g['sort'] ?? '') === 'oldest' ? 'created_at ASC, id ASC' : 'created_at DESC, id DESC';
    $rows = idr_q('SELECT id, first_name, middle_name, last_name, name_extension, email, employment_type, department_name, position_name, OfficeAb, status, created_at, updated_at,
        CASE WHEN photo IS NULL THEN 0 ELSE 1 END AS has_photo FROM '.idr_t().$w.' ORDER BY '.$sort.' OFFSET ? ROWS FETCH NEXT ? ROWS ONLY', array_merge($p, [($page - 1) * IDR_PAGE, IDR_PAGE]));
    $out = [];
    foreach ($rows as $r) $out[] = ['id'=>(int)$r['id'], 'name'=>idr_name($r), 'email'=>(string)($r['email'] ?? ''), 'type'=>(string)($r['employment_type'] ?? ''),
        'department'=>(string)($r['department_name'] ?? ''), 'office'=>(string)($r['OfficeAb'] ?? ''), 'position'=>(string)($r['position_name'] ?? ''),
        'status'=>(string)$r['status'], 'created'=>(string)$r['created_at'], 'updated'=>(string)($r['updated_at'] ?? ''), 'days'=>idr_days((string)$r['created_at']), 'photo'=>(bool)$r['has_photo']];
    return ['rows'=>$out, 'total'=>$total, 'page'=>$page, 'pages'=>$pages, 'per'=>IDR_PAGE];
}

/** One request, every field except the files themselves and the HRMIS password. */
function idr_view(int $id): array {
    $r = idr_1('SELECT id, first_name, middle_name, last_name, name_extension, nickname, birthday, sex, weight, height, blood_type, civil_status,
        address_street, address_barangay, address_municipality, address_province, mobile_no, email, employment_type, department_name, position_name, OfficeAb,
        employee_no, bp_no, tin_no, philhealth_no, pagibig_no, emergency_first_name, emergency_middle_name, emergency_last_name, emergency_mobile_no,
        emergency_relationship, emergency_barangay, emergency_municipality, emergency_province, status, remarks, device_type, operating_system, location_info,
        created_at, updated_at, big_id_nickname, big_id_first_name, big_id_middle_initial, big_id_full_name, hrmis_username, hrmis_status, hrmis_created,
        CASE WHEN hrmis_password IS NULL OR hrmis_password=\'\' THEN 0 ELSE 1 END AS has_pw,
        CASE WHEN photo IS NULL THEN 0 ELSE 1 END AS has_photo, CASE WHEN signature IS NULL THEN 0 ELSE 1 END AS has_signature,
        CASE WHEN contract IS NULL THEN 0 ELSE 1 END AS has_contract FROM '.idr_t().' WHERE id=?', [$id]);
    if (!$r) og_fail('This request no longer exists. It may have been deleted.', 404);
    $s = static fn($k) => trim((string)($r[$k] ?? ''));
    $big = [];
    foreach (['big_id_nickname'=>'Nickname', 'big_id_first_name'=>'First name', 'big_id_middle_initial'=>'Middle initial', 'big_id_full_name'=>'Full name'] as $k=>$l) if (!empty($r[$k])) $big[] = $l;
    $bigText = '';
    if (in_array('Nickname', $big, true) && $s('nickname') !== '') $bigText = $s('nickname');
    elseif (in_array('Full name', $big, true)) $bigText = idr_name($r);
    elseif (in_array('Middle initial', $big, true)) $bigText = trim($s('first_name').' '.($s('middle_name') !== '' ? mb_substr($s('middle_name'), 0, 1).'.' : '').' '.$s('last_name'));
    else $bigText = $s('first_name');
    $join = static fn(array $xs) => implode(', ', array_values(array_filter(array_map('trim', $xs), fn($x) => $x !== '')));
    return [
        'id'=>(int)$r['id'], 'name'=>idr_name($r), 'status'=>$s('status'), 'remarks'=>$s('remarks'), 'created'=>$s('created_at'), 'updated'=>$s('updated_at'), 'days'=>idr_days($s('created_at')),
        'personal'=>['First name'=>$s('first_name'), 'Middle name'=>$s('middle_name'), 'Last name'=>$s('last_name'), 'Suffix'=>$s('name_extension'), 'Nickname'=>$s('nickname'),
            'Birthday'=>idr_date($s('birthday')), 'Sex'=>$s('sex'), 'Civil status'=>$s('civil_status'), 'Blood type'=>$s('blood_type'),
            'Height'=>$s('height') !== '' ? rtrim(rtrim($s('height'), '0'), '.').' cm' : '', 'Weight'=>$s('weight') !== '' ? rtrim(rtrim($s('weight'), '0'), '.').' kg' : ''],
        'contact'=>['Mobile'=>$s('mobile_no'), 'Email'=>$s('email'), 'Address'=>$join([$s('address_street'), $s('address_barangay'), $s('address_municipality'), $s('address_province')])],
        'work'=>['Employment'=>$s('employment_type'), 'Office'=>trim($s('department_name').($s('OfficeAb') !== '' ? ' ('.$s('OfficeAb').')' : '')), 'Position'=>$s('position_name'), 'Employee no.'=>$s('employee_no')],
        'gov'=>['GSIS BP no.'=>$s('bp_no'), 'TIN'=>$s('tin_no'), 'PhilHealth'=>$s('philhealth_no'), 'Pag-IBIG'=>$s('pagibig_no')],
        'emergency'=>['Name'=>$join([$s('emergency_first_name').' '.$s('emergency_middle_name').' '.$s('emergency_last_name')]), 'Relationship'=>$s('emergency_relationship'),
            'Mobile'=>$s('emergency_mobile_no'), 'Address'=>$join([$s('emergency_barangay'), $s('emergency_municipality'), $s('emergency_province')])],
        'big'=>['options'=>$big ?: ['First name'], 'text'=>$bigText],
        'files'=>['photo'=>(bool)$r['has_photo'], 'signature'=>(bool)$r['has_signature'], 'contract'=>(bool)$r['has_contract']],
        'hrmis'=>['username'=>$s('hrmis_username'), 'status'=>$s('hrmis_status'), 'created'=>!empty($r['hrmis_created']), 'password'=>(bool)$r['has_pw']],
        'sent_from'=>$join([$s('device_type'), $s('operating_system'), $s('location_info')]),
    ];
}

/** Streams a photo, signature or contract (staff only). Only images and PDF are shown in the browser. */
function idr_file(int $id, string $kind): never {
    if (!in_array($kind, IDR_FILES, true)) og_fail('Unknown file.', 404);
    $r = idr_1('SELECT '.$kind.' AS f FROM '.idr_t().' WHERE id=?', [$id]);
    $b = $r['f'] ?? null;
    if (is_resource($b)) $b = stream_get_contents($b);
    if (!is_string($b) || $b === '') og_fail('There is no '.$kind.' on this request.', 404);
    $sig = substr($b, 0, 12);
    $type = str_starts_with($sig, "\xFF\xD8\xFF") ? 'image/jpeg' : (str_starts_with($sig, "\x89PNG") ? 'image/png' : (str_starts_with($sig, 'GIF8') ? 'image/gif'
        : ((str_starts_with($sig, 'RIFF') && substr($b, 8, 4) === 'WEBP') ? 'image/webp' : (str_starts_with($sig, '%PDF-') ? 'application/pdf' : ''))));
    og_discard_output();
    header('Cache-Control: private, no-store');
    header('X-Content-Type-Options: nosniff');
    header($type === 'application/pdf' ? "Content-Security-Policy: frame-ancestors 'self'" : "Content-Security-Policy: default-src 'none'; img-src 'self'; style-src 'unsafe-inline'; frame-ancestors 'self'; sandbox");
    if ($type === '') { header('Content-Type: application/octet-stream'); header('Content-Disposition: attachment; filename="request-'.$id.'-'.$kind.'.bin"'); }
    else { header('Content-Type: '.$type); header('Content-Disposition: inline; filename="request-'.$id.'-'.$kind.($type === 'application/pdf' ? '.pdf' : '.'.substr($type, 6)).'"'); }
    header('Content-Length: '.strlen($b));
    echo $b; exit;
}

/** The HRMIS sign-up password the ID system stored for this request (staff only; every look is audited). */
function idr_password(array $user, int $id): array {
    $r = idr_1('SELECT hrmis_username, hrmis_password FROM '.idr_t().' WHERE id=?', [$id]);
    if (!$r || trim((string)($r['hrmis_password'] ?? '')) === '') og_fail('No HRMIS password is stored for this request.', 404);
    og_audit((int)$user['id'], null, 'idreq_pw_viewed', null, ['request'=>$id]);
    return ['username'=>(string)$r['hrmis_username'], 'password'=>(string)$r['hrmis_password']];
}

function idr_pickup_mail(string $to, string $name, int $id): array {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) return ['status'=>'none', 'error'=>'The request has no usable email address.'];
    $n = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
    $html = '<p>Dear '.$n.',</p><p>Your Provincial Government ID (request #'.$id.') is now <strong>ready for pickup</strong>.</p>'
        .'<p>You may claim it at the <strong>Information Technology Office</strong>, Romblon Capitol Building, during office hours (8:00 AM to 5:00 PM, Monday to Friday).</p>'
        .'<p>Please bring a valid government-issued ID for verification.</p><p>Thank you for your patience.</p><p><em>Provincial Government of Romblon - IT Office</em></p>';
    $text = "Dear $name,\n\nYour Provincial Government ID (request #$id) is now ready for pickup.\n\nYou may claim it at the Information Technology Office, Romblon Capitol Building, during office hours (8:00 AM to 5:00 PM, Monday to Friday).\nPlease bring a valid government-issued ID for verification.\n\nThank you for your patience.\nProvincial Government of Romblon - IT Office";
    return og_send_mail($to, 'Your Provincial Government ID is ready for pickup', $html, $text);
}

/**
 * Changes the status. $expect = the status the person saw: if someone else changed it meanwhile, nothing is written (409).
 * On-Process makes the HRMIS sign-up account once (as the old admin); Ready for Pickup emails the employee.
 */
function idr_set_status(array $user, array $d): array {
    $id = idr_id($d['id'] ?? null);
    $status = idr_status($d['status'] ?? null);
    $expect = idr_status($d['expect'] ?? null);
    $remarks = $d['remarks'] ?? '';
    if (!is_string($remarks)) og_fail('Check the remarks.', 422);
    $remarks = trim(str_replace("\r\n", "\n", $remarks));
    if (mb_strlen($remarks) > 1000) og_fail('Remarks can be up to 1,000 characters.', 422);
    if ($status === 'Rejected' && $remarks === '') og_fail('Write the reason for rejecting this request. The employee sees it.', 422);
    $before = idr_1('SELECT status, remarks, email, first_name, last_name, hrmis_created FROM '.idr_t().' WHERE id=?', [$id]);
    if (!$before) og_fail('This request no longer exists. It may have been deleted.', 404);
    $st = og_query('UPDATE '.idr_t().' SET status=?, remarks=?, updated_at=GETDATE() WHERE id=? AND status=?', [$status, $remarks, $id, $expect], 'hrmis');
    $n = sqlsrv_rows_affected($st); og_finish($st);
    if ($n !== 1) og_fail('Someone else changed this request a moment ago (it is now '.($before['status'] ?? 'changed').'). Check it and choose again.', 409);
    $out = ['status'=>$status, 'hrmis'=>'', 'mail'=>''];
    if ($status === 'On-Process' && empty($before['hrmis_created'])) {
        if (!(og_config()['id_hrmis_create'] ?? true)) $out['hrmis'] = 'off';
        else {
            try {
                // The ID system's own procedure; its result (username and password) is not read or logged here.
                $p = og_query('{CALL '.idr_db().'.[dbo].[sp_CreateHRMISUserOnProcess](?)}', [$id], 'hrmis'); og_finish($p);
                $out['hrmis'] = 'created';
            } catch (Throwable $e) { error_log('idreq: HRMIS sign-up account for request '.$id.' failed: '.$e->getMessage()); $out['hrmis'] = 'failed'; }
        }
    }
    if ($status === 'Ready for Pickup' && $expect !== 'Ready for Pickup') {
        $m = idr_pickup_mail(trim((string)($before['email'] ?? '')), trim(($before['first_name'] ?? '').' '.($before['last_name'] ?? '')), $id);
        $out['mail'] = (string)$m['status'];
        if ($m['status'] !== 'sent') $out['mail_error'] = (string)($m['error'] ?? '');
    }
    og_audit((int)$user['id'], null, 'idreq_status', ['request'=>$id, 'status'=>$before['status']], ['request'=>$id, 'status'=>$status, 'hrmis'=>$out['hrmis'], 'mail'=>$out['mail']]);
    return $out;
}

/** Deletes a request for good. The person types the request number to confirm (sent as confirm). */
function idr_delete(array $user, array $d): array {
    $id = idr_id($d['id'] ?? null);
    // v4.18.0: a plain confirmation on screen is enough; the typed request number is no longer required
    $r = idr_1('SELECT status, first_name, last_name, created_at FROM '.idr_t().' WHERE id=?', [$id]);
    if (!$r) og_fail('This request no longer exists.', 404);
    $st = og_query('DELETE FROM '.idr_t().' WHERE id=?', [$id], 'hrmis');
    $n = sqlsrv_rows_affected($st); og_finish($st);
    if ($n !== 1) og_fail('The request could not be deleted. Reload and try again.', 409);
    og_audit((int)$user['id'], null, 'idreq_deleted', ['request'=>$id, 'status'=>$r['status'], 'created'=>substr((string)$r['created_at'], 0, 10)], null);
    return ['deleted'=>$id];
}

/** The signed-in person's own requests: the HRMIS username the ID system gave them, or their HRMIS email address. */
function idr_mine(array $user): array {
    $email = '';
    if (!empty($user['hrmis_id'])) $email = trim((string)(idr_1('SELECT EmailAddress FROM dbo.UsersProfile WHERE UsersProfileId=?', [(string)$user['hrmis_id']])['EmailAddress'] ?? ''));
    $email2 = '';   // v4.19.0: also the personal data sheet's Email (a request filed with that address is theirs too)
    if (!empty($user['hrmis_id'])) {
        try { $email2 = trim((string)(idr_1('SELECT TOP (1) Email FROM dbo.PDS_PersonalInfo WHERE UseUsersProfileID=? AND NULLIF(LTRIM(RTRIM(Email)), \'\') IS NOT NULL ORDER BY PersonalInfoId', [(string)$user['hrmis_id']])['Email'] ?? '')); }
        catch (Throwable $e) { $email2 = ''; }
    }
    $rows = idr_q('SELECT TOP(20) id, status, remarks, department_name, position_name, created_at, updated_at FROM '.idr_t().'
        WHERE hrmis_username=? OR (?<>\'\' AND email=?) OR (?<>\'\' AND email=?) ORDER BY created_at DESC', [(string)($user['username'] ?? ''), $email, $email, $email2, $email2]);
    $out = [];
    foreach ($rows as $r) $out[] = ['id'=>(int)$r['id'], 'status'=>(string)$r['status'], 'remarks'=>in_array($r['status'], ['Rejected', 'Ready for Pickup'], true) ? trim((string)($r['remarks'] ?? '')) : '',
        'department'=>(string)($r['department_name'] ?? ''), 'position'=>(string)($r['position_name'] ?? ''), 'created'=>(string)$r['created_at'], 'updated'=>(string)($r['updated_at'] ?? '')];
    return ['rows'=>$out, 'form'=>'https://id.romblon.com.ph/'];
}

/** idreq/api.php  GET ?action=me|counts|list|view|mine|file  POST action=status|delete|password (JSON, csrf) */
function idr_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        og_session_start();
        if ($method === 'POST') {
            $d = og_input(8192);
            og_csrf($d);
            $user = og_user();
            og_release_session();
            idr_need_staff($user);
            $a = (string)($d['action'] ?? '');
            if ($a === 'status') { $o = idr_set_status($user, $d); og_reply($o, 'Status changed to '.$o['status'].'.'); }
            if ($a === 'delete') og_reply(idr_delete($user, $d), 'Request deleted.');
            if ($a === 'password') og_reply(idr_password($user, idr_id($d['id'] ?? null)));
            og_fail('Unknown request.', 404);
        }
        if ($method !== 'GET') { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $user = og_user();
        og_release_session();
        $a = (string)($_GET['action'] ?? '');
        if ($a === 'me') og_reply(['staff'=>idr_staff($user)]);
        if ($a === 'mine') og_reply(idr_mine($user));
        idr_need_staff($user);
        if ($a === 'counts') og_reply(idr_counts());
        if ($a === 'list') og_reply(idr_list($_GET));
        if ($a === 'view') og_reply(idr_view(idr_id($_GET['id'] ?? null)));
        if ($a === 'file') idr_file(idr_id($_GET['id'] ?? null), (string)($_GET['kind'] ?? ''));
        og_fail('Unknown request.', 404);
    } catch (Throwable $e) { og_error($e); }
}
