<?php
declare(strict_types=1);
/*
 * PGR Facilities Booking System — public side. PGR employees may sign in with HRMIS for employees-only facilities;
 * those facilities (and their schedules) are never listed or shown to anyone not signed in.
 * The availability calendar shows only Available / Not available / On hold — never names, events or requesters.
 * Requests become real only after the requester confirms their email; tracking needs the tracking no. + email (or the emailed link).
 */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/facilities.php';
require_once dirname(__DIR__).'/app/auth.php';     // HRMIS sign-in for facilities open only to PGR employees
og_headers();
og_json_endpoint();
header('X-Robots-Tag: noindex, nofollow, noarchive');
try {
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET', 'POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
    $ip = mb_substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 64);
    $type = strtolower($_SERVER['CONTENT_TYPE'] ?? '');
    $chunkBytes = null;
    if ($method === 'POST' && ($_GET['action'] ?? '') === 'chunk') {
        $data = $_GET;
        $chunkBytes = file_get_contents('php://input');
        if ($chunkBytes === false || $chunkBytes === '') og_fail('Part of the file did not arrive. Reload the page and try again.', 413);
    } elseif ($method === 'POST' && !str_contains($type, 'application/json')) {
        og_fail('Unexpected request. Reload the page and try again.', 400);   // JSON only: browsers cannot send it from other sites without permission
    } else {
        $data = $method === 'POST' ? og_input() : $_GET;
    }
    fb_installed();
    $action = (string)($data['action'] ?? '');
    // PGR employees sign in with HRMIS for the employees-only facilities. Sign-in and sign-out need the page's token.
    if (in_array($action, ['emp_login', 'emp_logout'], true)) {
        og_session_start();
        if (!hash_equals((string)($_SESSION[og_sk('og_csrf')] ?? ''), (string)($_SERVER['HTTP_X_CSRF_TOKEN'] ?? ''))) og_fail('Reload the page and sign in again.', 419);
        if ($action === 'emp_logout') { fb_employee_logout(); og_reply(['employee'=>null], 'Signed out.'); }
        $emp = fb_employee_login($data);
        og_reply(['employee'=>$emp], 'Signed in as '.$emp['name'].'.');
    }
    try { $employee = fb_employee(); } catch (Throwable $e) { $employee = null; }   // never let the sign-in check stop the public page
    og_release_session();
    // The browser makes a random key per visit; uploaded parts belong to it and only it can use them.
    $client = (string)($data['client'] ?? '');
    $owner = preg_match('/^[a-f0-9-]{36}$/D', $client) ? 'pub:'.hash('sha256', $client) : '';

    if ($method === 'GET') {
        switch ($action) {
            case 'init':
                fb_sweep();
                $s = fb_settings();
                // Employees-only facilities are listed only to a PGR employee signed in with HRMIS; the public sees just that some exist.
                $facs = $s['public_open'] === '1' ? fb_public_facilities() : [];
                $empOnly = count(array_filter($facs, fn($f) => ($f['Audience'] ?? 'public') === 'employees'));
                if (!$employee) $facs = array_values(array_filter($facs, fn($f) => ($f['Audience'] ?? 'public') !== 'employees'));
                og_reply(['open'=>$s['public_open'] === '1', 'closedMessage'=>fb_closed_message(), 'employee'=>fb_employee_public($employee), 'csrf'=>(string)($_SESSION[og_sk('og_csrf')] ?? ''), 'audiences'=>FB_AUDIENCE,
                    'facilities'=>$facs, 'employeeOnly'=>$employee ? 0 : ($empOnly > 0 ? 1 : 0), 'locations'=>FB_LOCATIONS, 'activities'=>FB_ACTIVITY, 'govActivities'=>FB_GOV_ACTIVITY,
                    'settings'=>['pay_hours'=>$s['pay_hours'], 'pay_where'=>$s['pay_where'], 'office_contact'=>$s['office_contact'], 'public_notice'=>$s['public_notice']],
                    'today'=>fb_today(), 'firstDate'=>fb_today(), 'now'=>fb_now()->format('Y-m-d\TH:i'), 'maxDays'=>FB_MAX_DAYS, 'chunkBytes'=>fb_chunk_bytes(), 'maxFileBytes'=>FB_MAX_FILE, 'mailOn'=>og_mail_enabled()]);
            // v3.77: no public 'availability' — clients no longer see which dates or times are free or taken.
        }
        og_fail('Unknown action.', 400);
    }

    // While the Office keeps the public page closed, no new request (or its letter) can come in. Confirmation links,
    // tracking and cancellation / reschedule requests for bookings already in the pipeline keep working.
    if (in_array($action, ['chunk', 'submit'], true) && !fb_public_open()) og_fail(fb_closed_message(), 403);
    switch ($action) {
        case 'chunk':
            if ($owner === '') og_fail('Reload the page and attach the file again.', 400);
            og_tx(fn() => fb_rate_limit('up:'.$ip, 400, 60));
            og_reply(fb_receive_chunk($owner, $data, (string)$chunkBytes));
        case 'submit':
            if ($owner === '') og_fail('Reload the page and try again.', 400);
            $out = fb_public_submit($data, $owner, $ip, $employee);
            if ($out['token']) {   // email is not set up: go straight to the tracking number
                $v = fb_public_verify($out['token']);
                og_reply(['email'=>$out['email'], 'mailOn'=>false, 'trackingNo'=>$v['trackingNo'], 'key'=>$v['key']], 'Request sent.');
            }
            og_reply(['email'=>$out['email'], 'mailOn'=>true], 'Check your email to confirm the request.');
        case 'verify':
            og_tx(fn() => fb_rate_limit('verify:'.$ip, 30, 60));
            og_reply(fb_public_verify((string)($data['token'] ?? '')));
        case 'track':
            og_tx(fn() => fb_rate_limit('track:'.$ip, 60, 60));
            fb_sweep();
            og_reply(fb_public_view(fb_public_find($data)));
        case 'change':
            og_reply(fb_public_change($data, $ip), ($data['kind'] ?? '') === 'cancel' ? 'Cancellation request sent.' : 'Reschedule request sent.');
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $error) { og_error($error); }
