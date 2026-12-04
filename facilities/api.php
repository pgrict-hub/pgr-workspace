<?php
declare(strict_types=1);
/* Facility Scheduler — staff side (inside PGR-WORKSPACE, HRMIS sign-in). The public side is book/api.php. */
ini_set('display_errors', '0');
require_once dirname(__DIR__).'/app/facilities.php';
require_once dirname(__DIR__).'/app/auth.php';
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
        // Part of a file as raw bytes; details in the address (same method as Assistance, no IIS/php.ini settings)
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
    fb_installed();
    $roles = fb_roles($user);
    $actor = ['id'=>(string)$user['id'], 'name'=>(string)$user['full_name']];
    $action = (string)($data['action'] ?? '');
    $canWork = fb_can($roles, 'staff', 'suboffice', 'approver', 'admin');

    if ($method === 'GET') {
        switch ($action) {
            case 'init':
                fb_sweep();
                og_reply(['roles'=>$roles, 'actor'=>$actor, 'settings'=>fb_settings(), 'facilities'=>fb_staff_facilities($roles),
                    'locations'=>array_intersect_key(FB_LOCATIONS, array_flip(fb_locations($roles))), 'activities'=>FB_ACTIVITY, 'govActivities'=>FB_GOV_ACTIVITY,
                    'statuses'=>FB_STATUS, 'audiences'=>FB_AUDIENCE, 'counts'=>fb_counts($roles), 'today'=>fb_today(), 'now'=>fb_now()->format('Y-m-d\TH:i'),
                    'mailOn'=>og_mail_enabled(), 'mail'=>og_mail_public(), 'bookingUrl'=>fb_public_url(), 'chunkBytes'=>fb_chunk_bytes(), 'maxFileBytes'=>FB_MAX_FILE, 'maxDays'=>FB_MAX_DAYS]);
            case 'counts':     og_reply(fb_counts($roles));
            case 'calendar':   og_reply(fb_calendar($roles, $data));
            case 'list':       og_reply(fb_list($roles, $data) + ['counts'=>fb_counts($roles)]);
            case 'detail':     og_reply(fb_detail($roles, og_id($data['id'] ?? null)));
            case 'facilities': og_reply(fb_staff_facilities($roles));
            case 'settings':   og_reply(fb_settings());
            case 'outbox':     og_reply(fb_outbox() + ['mail'=>og_mail_public()]);
            case 'activity':
                $page = max(1, (int)($data['page'] ?? 1));
                $locs = fb_locations($roles); $lm = implode(',', array_fill(0, count($locs), '?'));
                $rows = og_all("SELECT TOP (60) a.RequestId, r.TrackingNo, r.EventName, f.Name AS FacilityName, a.ActorName, a.ActionName, a.Summary, a.CreatedAt
                    FROM dbo.OGFB_Audit a LEFT JOIN dbo.OGFB_Requests r ON r.Id=a.RequestId LEFT JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId
                    WHERE a.RequestId IS NULL OR f.Location IN ($lm) ORDER BY a.Id DESC", $locs);
                og_reply(['rows'=>$rows, 'page'=>$page]);
        }
        og_fail('Unknown action.', 400);
    }

    if (!$canWork) og_fail('Your Facility Scheduler role is view-only.', 403);
    switch ($action) {
        case 'chunk':          og_reply(fb_receive_chunk('staff:'.$actor['id'], $data, (string)$chunkBytes));
        case 'create':         $o = fb_staff_create($actor, $roles, $data); og_reply($o, 'Request '.$o['trackingNo'].' recorded.');
        case 'attach':         og_reply(fb_attach($actor, $roles, $data), 'File added.');
        case 'approve':        og_reply(fb_approve($actor, $roles, $data), 'Approved. The requester was emailed.');
        case 'decline':        og_reply(fb_decline($actor, $roles, $data), 'Request declined. The requester was emailed.');
        case 'set_activity':   og_reply(fb_change_activity($actor, $roles, $data), 'Type of activity changed.');
        case 'endorse':        og_reply(fb_endorse($actor, $roles, $data), 'Endorsed for payment. The requester was emailed the payment details.');
        case 'record_payment': og_reply(fb_record_payment($actor, $roles, $data), 'Payment recorded. It is now with the EA for approval.');
        case 'extend_payment': og_reply(fb_extend_payment($actor, $roles, $data), 'Payment deadline moved.');
        case 'cancel':         og_reply(fb_cancel($actor, $roles, $data), 'Booking cancelled.');
        case 'decide_change':  og_reply(fb_decide_change($actor, $roles, $data), ($data['decision'] ?? '') === 'approve' ? 'Change approved.' : 'Change declined.');
        case 'block':          og_reply(fb_block($actor, $roles, $data), 'Schedule blocked.');
        case 'facility_save':  og_reply(fb_facility_save($actor, $roles, $data, 'staff:'.$actor['id']), 'Facility saved.');
        case 'settings_save':  og_reply(fb_settings_save($actor, $roles, $data), 'Settings saved.');
        case 'mail_save':      if (!fb_can($roles, 'admin')) og_fail('Only a Super Admin changes the email settings.', 403); $m = fb_mail_save($actor, $data); og_reply($m, $m['on'] ? 'Email settings saved. Email is ON.' : 'Email settings saved. Email is off.');
        case 'mail_test':      if (!fb_can($roles, 'admin')) og_fail('Only a Super Admin sends test emails.', 403);
                               if (is_array($data['settings'] ?? null)) fb_mail_save($actor, $data['settings']);
                               $t = fb_mail_test($actor, trim((string)($data['to'] ?? ''))); og_reply($t + ['mail'=>og_mail_public()], $t['status'] === 'sent' ? 'Test email sent to '.$t['to'].'. Check that inbox (and Spam).' : '');
        case 'mail_retry':     if (!fb_can($roles, 'admin')) og_fail('Only a Super Admin retries emails.', 403); $r = fb_mail_retry($actor, $roles); og_reply($r + fb_outbox(), $r['sent'].' sent again'.($r['failed'] ? ', '.$r['failed'].' still failing' : '').'.');
        case 'resend':
            $o = fb_resend($actor, $roles, $data);
            og_reply($o, ['sent'=>'Email sent again.', 'failed'=>'The email could not be sent. See the Emails list in the booking.', 'off'=>'Email is switched off (Facility Scheduler → Settings → Email). The message was only logged.'][$o['status']] ?? 'Done.');
    }
    og_fail('Unknown action.', 400);
} catch (Throwable $error) { og_error($error); }
