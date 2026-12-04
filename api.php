<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__.'/app/users.php';
require_once __DIR__.'/app/identity.php';
require_once __DIR__.'/app/photos.php';   // v4.0.4: the signed-in person's picture (own or HRMIS) in the bootstrap
require_once __DIR__.'/app/people_dir.php';   // v4.5.0: People without an office (dir_report, dir_office_set)
require_once __DIR__.'/app/impersonate.php';   // v4.9.12: Sign in as (testing)
og_headers();
og_json_endpoint();
try {
    og_session_start();
    $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
    if (!in_array($method, ['GET','POST'], true)) { header('Allow: GET, POST'); og_fail('Method not allowed.',405); }
    $data = $method === 'POST' ? og_input() : $_GET;
    $action = og_text($data,'action',40,true);
    if ($method === 'POST') og_csrf($data);
    if ($action === 'version') { og_release_session(); og_reply(['v'=>OG_VERSION]); }   // open apps compare it with their own (new-version banner)
    if ($action === 'logout') {
        if ($method !== 'POST') og_fail('Use POST for this action.',405);
        // this device stops receiving the account's phone notifications (shared phones)
        try { if (!empty($_SESSION[og_sk('og_user_id')]) && !empty($_SESSION[og_sk('og_push_hash')]) && push_ready(false))
            og_exec('UPDATE dbo.OG_PushSubscriptions SET IsActive=0 WHERE EndpointHash=? AND UserId=?', [(string)$_SESSION[og_sk('og_push_hash')], (int)$_SESSION[og_sk('og_user_id')]]); } catch (Throwable $e) {}
        unset($_SESSION[og_sk('og_push_hash')]);
        og_logout(); og_reply(['redirect'=>'index.php']);
    }
    $user = og_user();
    $csrf = $_SESSION[og_sk('og_csrf')];
    og_release_session(); // Read endpoints never hold the shared portal/DMTS session during SQL work.
    if ($action === 'csrf' && $method === 'GET') og_reply(['csrf'=>$csrf]);   // the phone app after it was signed back in (new session)
    if ($action === 'bootstrap' && $method === 'GET') {
        $photo = ['version'=>null, 'own'=>false, 'hrmis'=>false, 'hrmisReady'=>false];
        try { $photo = ogp_mine((int)$user['id']); } catch (Throwable $e) {}   // a picture never stops the page from opening
        $services = ['cards'=>[], 'sso'=>['dmts'=>false, 'og'=>false, 'it_support'=>false], 'ogWorkspace'=>['shown'=>false, 'here'=>false]];
        try { require_once __DIR__.'/app/services.php'; $services = pgr_services_for($user); } catch (Throwable $e) { error_log('PGR services: '.$e->getMessage()); }   // v4.0.7: the portal's service cards (Home has no side menu); never stops the page from opening
        og_reply(['user'=>$user,'csrf'=>$csrf,'dashboard'=>og_dashboard($user),'rights'=>pgr_rights_public($user),'photo'=>$photo,'services'=>$services,'imp'=>imp_state($user)]);
    }
    // v4.9.12: Sign in as (testing). State and stop are open to the signed-in person (the one being tested must be able to return); search and start need Administration + Users & Access Rights.
    if ($action === 'imp_state' && $method === 'GET') og_reply(imp_state($user));
    if ($action === 'imp_stop' && $method === 'POST') og_reply(imp_stop());
    if (in_array($action, ['imp_search', 'imp_start'], true)) {
        og_admin($user, 'users');
        if ($action === 'imp_search' && $method === 'GET') og_reply(imp_search(og_text($data, 'q', 100)));
        if ($action === 'imp_start' && $method === 'POST') og_reply(imp_start($user, og_id($data['id'] ?? null)));
        og_fail('Use GET to search and POST to start.', 405);
    }
    if ($action === 'dashboard' && $method === 'GET') og_reply(og_dashboard($user));
    // v4.0.6 — Home "Needs your action": Leave / Travel approvals waiting for this person and their own returned requests (ids and routes only)
    if ($action === 'wf_feed' && $method === 'GET') {
        try { require_once __DIR__.'/app/wf_flow.php'; og_reply(wf_feed($user)); }
        catch (OgError $e) { throw $e; }
        catch (Throwable $e) { error_log('PGR wf_feed: '.$e->getMessage()); og_reply(['items'=>[], 'counts'=>['approvals'=>0, 'corrections'=>0], 'unavailable'=>'Leave and Travel are not available right now.']); }
    }
    // v4.0 — the signed-in person's effective rights (open tabs re-check them; a revocation hides the screens at once)
    if ($action === 'rights' && $method === 'GET') og_reply(pgr_rights_public($user));
    // v4.0.7 — the Home service cards again (an open tab refreshes them when its rights change, so a new module appears and a revoked one disappears without a reload)
    if ($action === 'services' && $method === 'GET') {
        $services = ['cards'=>[], 'sso'=>['dmts'=>false, 'og'=>false, 'it_support'=>false], 'ogWorkspace'=>['shown'=>false, 'here'=>false]];
        try { require_once __DIR__.'/app/services.php'; $services = pgr_services_for($user); } catch (Throwable $e) { error_log('PGR services: '.$e->getMessage()); }
        og_reply($services);
    }
    // v3.29 — signed-in phones (remembered phones) and the person's own sign-in history. Own, or anyone's by an administrator with Users & Access Rights.
    $target = !empty($data['user']) ? og_id($data['user']) : (int)$user['id'];
    if (in_array($action, ['devices', 'device_signout', 'devices_signout_all', 'my_history'], true) && $target !== (int)$user['id']) og_admin($user, 'users');
    if ($action === 'devices' && $method === 'GET') og_reply(['devices'=>ogdev_list($target), 'days'=>OGDEV_DAYS]);
    if ($action === 'my_history' && $method === 'GET') og_reply(ogdev_history($target, isset($data['page']) ? og_id($data['page']) : 1));
    if ($action === 'device_signout' && $method === 'POST') { $r = ogdev_revoke($user, $target, og_id($data['id'] ?? null)); og_reply($r, 'That phone was signed out.'); }
    if ($action === 'devices_signout_all' && $method === 'POST') { $r = ogdev_revoke($user, $target, null); og_reply($r, $r['signedOut'] ? $r['signedOut'].' phone'.($r['signedOut'] === 1 ? ' was' : 's were').' signed out.' : 'No phone was signed in.'); }
    if ($action === 'quiet' && $method === 'GET') og_reply(og_quiet_hours((int)$user['id']));
    if ($action === 'quiet_save' && $method === 'POST') og_reply(og_quiet_save((int)$user['id'], $data), 'Quiet hours saved.');
    // v4.4.0: Administration → Outgoing email (Workspace settings right). It was under Facility Scheduler → Settings, which is now in the older OG Workspace.
    // v4.9.10: Administration - switch the emailed sign-in code off for testing (Workspace settings right)
    if (in_array($action, ['otp_switch_state', 'otp_switch'], true)) {
        og_admin($user, 'settings');
        if ($action === 'otp_switch_state' && $method === 'GET') og_reply(otp_switch_state());
        if ($action === 'otp_switch' && $method === 'POST') { $s = otp_switch($user, $data); og_reply($s, $s['on'] ? 'Emailed sign-in codes are on.' : 'Emailed sign-in codes are off.'); }
        og_fail('Use GET to read and POST to change the sign-in code switch.', 405);
    }
    if (in_array($action, ['mail_settings', 'mail_save', 'mail_test'], true)) {
        og_admin($user, 'settings');
        require_once __DIR__.'/app/mailer.php';
        if ($action === 'mail_settings' && $method === 'GET') og_reply(og_mail_public());
        if ($action === 'mail_save' && $method === 'POST') { $m = og_mail_admin_save($user, $data); og_reply($m, $m['on'] ? 'Email settings saved. Email is ON.' : 'Email settings saved. Email is off.'); }
        if ($action === 'mail_test' && $method === 'POST') {
            if (is_array($data['settings'] ?? null)) og_mail_admin_save($user, $data['settings']);
            $t = og_mail_admin_test($user, (string)($data['to'] ?? ''));
            og_reply($t + ['mail'=>og_mail_public()], $t['status'] === 'sent' ? 'Test email sent to '.$t['to'].'. Check that inbox (and Spam).' : '');
        }
        og_fail('Use GET to read and POST to change the email settings.', 405);
    }
    // Administration (v4.0): the gate (active + sign-in + Super User + Administration) and the management right of each action.
    og_admin($user, in_array($action, ['audit', 'doc_audit'], true) ? 'audit' : 'users');
    if ($method === 'GET') {
        switch ($action) {
            case 'users': og_reply(og_user_list($data));
            case 'directory': og_reply(og_directory($data));
            case 'user': og_reply(og_user_detail($data));
            case 'audit':
                $target = !empty($data['id']) ? og_id($data['id']) : null;
                $page = isset($data['page']) ? og_id($data['page']) : 1;
                og_reply(og_audit_list($target,$page));
            case 'dir_report': og_reply(dir_report());   // v4.5.0: People without an office (the Users & Access Rights gate above)
            case 'tracking_accounts': og_admin($user, 'tracking'); og_reply(pgr_dmts_search(og_text($data, 'q', 100)));
            case 'doc_audit':   // v4.0 phase 2: every Super User document action (complete, delete, edit, create for an office), from the DMTS audit table
                require_once __DIR__.'/app/dmts_super.php';
                if (!dmts_enabled()) og_reply(['rows'=>[], 'total'=>0, 'page'=>1, 'setup'=>'The Tracking System (DMTS) is not linked to PGR-WORKSPACE.']);
                try { og_reply(dms_audit_list(og_text($data, 'q', 100), isset($data['page']) ? og_id($data['page']) : 1)); }
                catch (DmtsError $e) { og_fail($e->getMessage(), 503); }
        }
    } else {
        switch ($action) {
            case 'save_user': og_reply(og_save_user($user,$data),'Access rights saved.');
            case 'archive_user': og_reply(og_archive_user($user,$data,false),'Account archived.');
            case 'restore_user': og_reply(og_archive_user($user,$data,true),'Account restored as inactive. Edit access to allow sign-in and activate it.');
            case 'sync_profile': og_reply(og_refresh_profile($user,$data),'Employee details updated from HRMIS.');
            case 'dir_office_save':   // v4.5.0: a Super User chooses a person's office, or removes the choice with an empty officeAb
                $officeAb = og_text($data, 'officeAb', 100);
                og_reply(dir_office_set($user, og_text($data, 'hrmisId', 100), $officeAb), $officeAb === '' ? 'Office choice removed.' : 'Office saved.');
            case 'identity_check':
                $row = og_one('SELECT * FROM dbo.og_users WHERE id=?', [og_id($data['id'] ?? null)]);
                if (!$row) og_fail('User not found.', 404);
                og_reply(pgr_identity_check(og_public_user($row)), 'Linked accounts checked.');
            case 'identity_pin':
                og_admin($user, 'tracking');   // linking a Tracking System account needs both Users & Access Rights and Tracking System accounts
                $row = og_one('SELECT * FROM dbo.og_users WHERE id=?', [og_id($data['id'] ?? null)]);
                if (!$row) og_fail('User not found.', 404);
                $dmtsId = isset($data['trackingId']) && $data['trackingId'] === null && $data['trackingId'] !== '' ? og_id($data['trackingId']) : null;
                og_reply(pgr_identity_pin($user, og_public_user($row), $dmtsId, og_text($data, 'reason', 500, true)), $dmtsId ? 'Tracking System account linked.' : 'Link removed.');
        }
    }
    og_fail('Unknown action or incorrect request method.',400);
} catch (Throwable $error) { og_error($error); }
