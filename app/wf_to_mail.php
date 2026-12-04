<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.1.1 — the Travel Order email.
 *   The address: read from HRMIS, SELECT only, never stored outside the email log. Where it sits is found the way Birthdays finds the
 *   birth date: a text column named like "email" in dbo.UsersProfile, or in a table linked to it by PersonalInfoId (the personal data
 *   sheet). IT can name it in connection.php instead:  'hrmis_email_table' => 'PDS_PersonalInfo', 'hrmis_email_column' => 'EmailAddress',
 *   'hrmis_email_key' => 'PersonalInfoId'. If the table is outside UsersProfile, PGR-WORKSPACE's HRMIS login needs read access to it
 *   (IT's decision; no GRANT script is supplied and nothing is ever written to HRMIS).
 */
require_once __DIR__.'/wf_core.php';
if (!function_exists('wf_psgc_conn')) require_once __DIR__.'/wf_to_bridge.php';

const WF_EMAIL_EXACT = ['email', 'emailaddress', 'email_address', 'e_mail', 'emailadd'];
const WF_EMAIL_TEXT_TYPES = ['varchar', 'nvarchar', 'char', 'nchar', 'text', 'ntext'];

function wf_hrmis_ident(string $v): bool { return (bool)preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $v); }
/**
 * Where the email address is in HRMIS: ['table'=>, 'column'=>, 'key'=>'' (UsersProfile itself) | the linking column, 'how'=>'connection.php'|'auto']
 * or ['error'=>why]. $cfg: the connection.php settings (default og_config()); the result of the default is kept for the request.
 */
function wf_hrmis_email_source(?array $cfg = null, bool $fresh = false): array {
    static $cache = null;
    $own = $cfg === null;
    if ($own && !$fresh && $cache !== null) return $cache;
    if ($own) { try { $cfg = og_config(); } catch (Throwable) { $cfg = []; } }
    $t = trim((string)($cfg['hrmis_email_table'] ?? '')); $col = trim((string)($cfg['hrmis_email_column'] ?? '')); $key = trim((string)($cfg['hrmis_email_key'] ?? '')) ?: 'PersonalInfoId';
    if ($t !== '' && $col !== '') {
        $src = wf_hrmis_ident($t) && wf_hrmis_ident($col) && wf_hrmis_ident($key)
            ? ['table'=>$t, 'column'=>$col, 'key'=>strcasecmp($t, 'UsersProfile') === 0 ? '' : $key, 'how'=>'connection.php']
            : ['error'=>'The email names in connection.php (hrmis_email_table / hrmis_email_column / hrmis_email_key) may only contain letters, digits and underscore.'];
        return $own ? $cache = $src : $src;
    }
    try {
        $rows = og_all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='dbo' AND (COLUMN_NAME LIKE '%mail%' OR COLUMN_NAME='PersonalInfoId')", [], 'hrmis');
    } catch (Throwable $e) {
        error_log('PGR Travel Order email discovery: '.get_class($e));
        $src = ['error'=>'PGR-WORKSPACE could not read the HRMIS column list to find the email address.'];
        return $own ? $cache = $src : $src;
    }
    $keyed = []; $cands = [];
    foreach ($rows as $r) {
        $tn = (string)$r['t']; $cn = (string)$r['c']; $dt = strtolower((string)$r['d']);
        if (strcasecmp($cn, 'PersonalInfoId') === 0) { $keyed[strtolower($tn)] = true; continue; }
        if (!wf_hrmis_ident($tn) || !wf_hrmis_ident($cn) || !in_array($dt, WF_EMAIL_TEXT_TYPES, true)) continue;
        if (!preg_match('/e_?mail/i', $cn)) continue;   // "MailingAddress" is a postal address, not an email address
        $score = (in_array(strtolower($cn), WF_EMAIL_EXACT, true) ? 10 : 0) + (strcasecmp($tn, 'UsersProfile') === 0 ? 5 : 0);
        $cands[] = ['table'=>$tn, 'column'=>$cn, 'score'=>$score];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
    $src = null;
    foreach ($cands as $c) {
        $inProfile = strcasecmp($c['table'], 'UsersProfile') === 0;
        if ($inProfile || isset($keyed[strtolower($c['table'])])) { $src = ['table'=>$c['table'], 'column'=>$c['column'], 'key'=>$inProfile ? '' : 'PersonalInfoId', 'how'=>'auto']; break; }
    }
    $src ??= ['error'=>$cands
        ? 'PGR-WORKSPACE found an email column in HRMIS ('.$cands[0]['table'].'.'.$cands[0]['column'].') but could not link it to dbo.UsersProfile. IT can name it in connection.php (hrmis_email_table, hrmis_email_column, hrmis_email_key).'
        : 'PGR-WORKSPACE could not find an email column in HRMIS. IT can name it in connection.php (hrmis_email_table, hrmis_email_column).'];
    return $own ? $cache = $src : $src;
}
/**
 * The first valid address in an HRMIS value ("a@x.com; b@y.com" → "a@x.com"); placeholders such as "N/A" or "-" are no address.
 * Spaces separate addresses only when every word holds an "@": "maria santos@yahoo.com" is one mistyped address, never "santos@yahoo.com".
 */
function wf_email_pick(string $raw): string {
    foreach (preg_split('/[;,\/]+/u', $raw) ?: [] as $piece) {
        $words = preg_split('/\s+/u', trim($piece), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($words) > 1 && array_filter($words, fn($w) => !str_contains($w, '@'))) continue;
        foreach ($words as $v) if (filter_var($v, FILTER_VALIDATE_EMAIL)) return $v;
    }
    return '';
}
/** The HRMIS email address of a Leave & Travel employee ('U:<UsersProfileId>'): ['email'=>, 'error'=>why it is empty]. */
function wf_hrmis_email_primary(string $employeeId, ?array $cfg = null): array {
    if (!str_starts_with($employeeId, 'U:') || trim(substr($employeeId, 2)) === '') return ['email'=>'', 'error'=>'This employee is not linked to HRMIS.'];
    $src = wf_hrmis_email_source($cfg, $cfg !== null);
    if (isset($src['error'])) return ['email'=>'', 'error'=>$src['error']];
    $alias = $src['key'] === '' ? 'u' : 'b';
    $join = $src['key'] === '' ? '' : 'JOIN dbo.['.$src['table'].'] b ON b.['.$src['key'].']=u.PersonalInfoId';
    try {
        $r = og_one('SELECT TOP (1) '.$alias.'.['.$src['column'].'] AS v FROM dbo.UsersProfile u '.$join.' WHERE u.UsersProfileId=?', [substr($employeeId, 2)], 'hrmis');
    } catch (Throwable $e) {
        error_log('PGR Travel Order email lookup: '.get_class($e));
        return ['email'=>'', 'error'=>'PGR-WORKSPACE could not read the email address in HRMIS (dbo.'.$src['table'].'). IT can give its HRMIS login read access to that table.'];
    }
    $email = wf_email_pick((string)($r['v'] ?? ''));
    return $email === '' ? ['email'=>'', 'error'=>'HRMIS has no email address for this employee.'] : ['email'=>$email, 'error'=>''];
}
/**
 * v4.19.0: the address above (UsersProfile, or what connection.php names); when HRMIS has none there, the personal data sheet's Email
 * (dbo.PDS_PersonalInfo, linked by UseUsersProfileID: the same link the sign-in code uses). Read only.
 */
function wf_hrmis_email(string $employeeId, ?array $cfg = null): array {
    $r = wf_hrmis_email_primary($employeeId, $cfg);
    if ($r['email'] !== '' || !str_starts_with($employeeId, 'U:') || trim(substr($employeeId, 2)) === '') return $r;
    try {
        $rows = og_all('SELECT LTRIM(RTRIM(Email)) AS v FROM dbo.PDS_PersonalInfo WHERE UseUsersProfileID=? AND NULLIF(LTRIM(RTRIM(Email)), \'\') IS NOT NULL ORDER BY PersonalInfoId', [substr($employeeId, 2)], 'hrmis');
    } catch (Throwable $e) { error_log('PGR Travel Order email (personal data sheet): '.get_class($e)); return $r; }
    foreach ($rows as $row) { $m = wf_email_pick((string)($row['v'] ?? '')); if ($m !== '') return ['email'=>$m, 'error'=>'']; }
    return $r;
}

/* ------------------------------------------------------------------------------------------------ sending (spec §7) */
const WF_TO_SEND_GAP = 60;    // seconds between two sends of the same Travel Order ("Send again")
const WF_TO_STALE = 120;      // a send that has not finished after this long was interrupted

/** The link back to the request in PGR-WORKSPACE: connection.php 'workplace_url', else this site's own address; '' when neither is safe. */
function wf_to_link(int $requestId): string {
    try { $c = og_config(); } catch (Throwable) { $c = []; }
    $u = trim((string)($c['workplace_url'] ?? ''));
    $route = 'dashboard.php#travel'.($requestId > 0 ? '/'.$requestId : '');   // v4.3.0: 0 = Travel → My requests (an order of several requests)
    if ($u !== '') return preg_match('#^https?://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9_./~-]*)?$#', $u) ? rtrim($u, '/').'/'.$route : '';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    if (!preg_match('/^[A-Za-z0-9.-]+(:\d+)?$/D', $host)) return '';
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $root = rtrim((string)preg_replace('#/(travel|leave)$#', '', str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')))), '/');
    if (!preg_match('#^[A-Za-z0-9_./~-]*$#D', $root)) return '';
    return ($https ? 'https' : 'http').'://'.$host.$root.'/'.$route;
}
/** The email: subject (one line, at most 150 characters), HTML (every value escaped) and plain text. */
function wf_to_message(array $model, string $firstName, string $destination, string $dates, string $ref, string $link, bool $signed, int $count = 1): array {
    $one = fn(string $v) => trim((string)preg_replace('/[\r\n\t]+/', ' ', $v));
    $no = $one((string)$model['printed_no']); $first = $one($firstName); $dest = $one($destination); $dates = $one($dates); $ref = $one($ref);
    $subject = mb_substr($one('Travel Order No. '.$no.' — '.$dest.', '.$dates), 0, 150);
    $signedNote = $signed ? ' — digitally signed with the Governor’s PNPKI certificate' : '';
    if ($count > 1) {   // v4.3.0: one message for everyone the order covers (in BCC)
        $text = "Good day.\n\nYour travel to ".$dest.' on '.$dates.' was approved by the Governor. Travel Order No. '.$no.' for '.$count.' employees is attached'.$signedNote.'.'
            .' You can also open it in PGR-WORKSPACE → Travel → My requests'.($link !== '' ? ': '.$link : '').".\n\nOffice of the Governor, Province of Romblon";
        $html = '<p>Good day.</p><p>Your travel to <b>'.og_html($dest).'</b> on '.og_html($dates).' was approved by the Governor. Travel Order No. <b>'.og_html($no).'</b> for '.$count.' employees is attached'.og_html($signedNote).'.</p>'
            .'<p>You can also open it in PGR-WORKSPACE → Travel → '.($link !== '' ? '<a href="'.og_html($link).'">My requests</a>' : 'My requests').'.</p><p style="color:#666">Office of the Governor, Province of Romblon</p>';
        return ['subject'=>$subject, 'html'=>$html, 'text'=>$text];
    }
    $text = 'Good day, '.$first.".\n\nYour travel to ".$dest.' on '.$dates.' was approved by the Governor. Travel Order No. '.$no.' is attached'.$signedNote.'.'
        .' You can also open it in PGR-WORKSPACE → Travel → '.$ref.($link !== '' ? ': '.$link : '').".\n\nOffice of the Governor, Province of Romblon";
    $html = '<p>Good day, '.og_html($first).'.</p><p>Your travel to <b>'.og_html($dest).'</b> on '.og_html($dates).' was approved by the Governor. Travel Order No. <b>'.og_html($no).'</b> is attached'.og_html($signedNote).'.</p>'
        .'<p>You can also open it in PGR-WORKSPACE → Travel → '.($link !== '' ? '<a href="'.og_html($link).'">'.og_html($ref).'</a>' : og_html($ref)).'.</p><p style="color:#666">Office of the Governor, Province of Romblon</p>';
    return ['subject'=>$subject, 'html'=>$html, 'text'=>$text];
}
/** The latest email attempt of a Travel Order: ['result'=>sent|failed|off|no_email|sending|interrupted, 'at'=>, 'detail'=>, 'to'=>, 'auto'=>bool], or null. */
function wf_to_mail_status(int $orderId): ?array {
    // ages are counted by the database's own clock (the web server's clock may differ)
    $r = wf_one('SELECT TOP (1) result, to_address, detail, auto, attempted_at, finished_at, DATEDIFF(SECOND, attempted_at, SYSUTCDATETIME()) AS age_s FROM dbo.portal_travel_order_mail WHERE order_id=? ORDER BY id DESC', [$orderId]);
    if (!$r) return null;
    $result = (string)$r['result'];
    if ($result === 'sending' && (int)$r['age_s'] >= WF_TO_STALE) $result = 'interrupted';
    return ['result'=>$result, 'at'=>(string)($r['finished_at'] ?? $r['attempted_at']), 'detail'=>(string)$r['detail'], 'to'=>(string)($r['to_address'] ?? ''), 'auto'=>(int)$r['auto'] === 1];
}
/**
 * Sends the Travel Order PDF to the applicant's HRMIS address and records the attempt. Never undoes anything; never throws except the
 * refusals of a manual send (429 within a minute of the last attempt, 409 while one is still sending or for a voided order).
 */
function wf_to_send(array $actor, array $order, bool $auto): array {
    $oid = (int)$order['id'];
    $logId = wf_tx(function () use ($actor, $oid, $auto) {
        $o = wf_one('SELECT id, status FROM dbo.portal_travel_orders WITH (UPDLOCK, HOLDLOCK) WHERE id=?', [$oid]);
        if (!$o) og_fail('Travel Order not found.', 404);
        if ((string)$o['status'] === 'voided') og_fail('A voided Travel Order is not sent.', 409);
        if (!$auto) {
            $last = wf_one('SELECT TOP (1) result, DATEDIFF(SECOND, attempted_at, SYSUTCDATETIME()) AS age_s FROM dbo.portal_travel_order_mail WHERE order_id=? ORDER BY id DESC', [$oid]);
            $age = $last ? (int)$last['age_s'] : PHP_INT_MAX;   // by the database's clock
            if ($last && $age < WF_TO_SEND_GAP) og_fail('Wait a minute before sending again.', 429);
            if ($last && (string)$last['result'] === 'sending' && $age < WF_TO_STALE) og_fail('The Travel Order is being sent right now.', 409);
        }
        wf_exec("INSERT dbo.portal_travel_order_mail(order_id, result, auto, by_id, by_name, attempted_at) VALUES (?, 'sending', ?, ?, ?, SYSUTCDATETIME())", [$oid, $auto ? 1 : 0, (string)$actor['id'], mb_substr((string)$actor['full_name'], 0, 310)]);
        return (int)(wf_one('SELECT MAX(id) AS id FROM dbo.portal_travel_order_mail WHERE order_id=?', [$oid])['id'] ?? 0);
    });
    $result = 'failed'; $to = ''; $detail = '';
    try {
        $pdf = wf_to_pdf($order, (string)$actor['id']);
        $mail = wf_to_mail_config();
        $s = wf_decode((string)$order['snapshot']); $a = $s['applicant'] ?? [];
        $rc = $mail['on'] ? wf_to_recipients($order) : ['count'=>1];
        if (!$mail['on']) { $result = 'off'; $detail = (string)$mail['why']; }
        elseif ($rc['count'] > 1) {   // v4.3.0: several people — one message To the Office's own address, everyone in BCC, at most 100 a message
            $from = trim((string)($mail['config']['from'] ?? '')) ?: trim((string)($mail['config']['username'] ?? ''));
            if (!$rc['people']) { $result = 'no_email'; $detail = wf_to_reach_line($rc['count'], $rc['missing']); }
            else {
                $to = $from;
                $msg = wf_to_message(wf_to_model($order), '', trim((string)($s['travel_to'] ?? '')), wf_to_dates((string)($s['date_from'] ?? ''), (string)($s['date_to'] ?? '')), (string)($s['reference'] ?? ''), wf_to_link(0), $pdf['signed'], $rc['count']);
                $batches = array_chunk(array_column($rc['people'], 'email'), 99); $result = 'sent'; $detail = wf_to_reach_line($rc['count'], $rc['missing']);   // at most 100 recipients a message: the To address and 99 in BCC (spec §6)
                foreach ($batches as $k => $batch) {
                    $cfg = (array)$mail['config']; $cfg['bcc'] = implode(',', $batch);
                    $res = wf_to_mail_send($to, $msg['subject'], $msg['html'], $msg['text'], [['bytes'=>$pdf['bytes'], 'name'=>'Travel Order '.$order['printed_no'].'.pdf', 'mime'=>'application/pdf']], $cfg);
                    if (($res['status'] ?? '') !== 'sent') {
                        $result = ($res['status'] ?? '') === 'off' ? 'off' : 'failed';
                        $detail = 'batch '.($k + 1).' of '.count($batches).' failed: '.trim((string)($res['error'] ?? '').' '.(string)($res['hint'] ?? ''));
                        break;
                    }
                }
            }
        } else {   // one traveller (spec §6): To the traveller as in v4.1.1; a filer who does not travel in BCC (final review I3)
            $t1 = (array)((array)($s['travellers'] ?? [])[0] ?? $a);
            $who = wf_hrmis_email((string)($t1['employee_id'] ?? $t1['id'] ?? ($a['id'] ?? '')));
            if (!$rc['people']) { $result = 'no_email'; $detail = $who['error'] !== '' ? $who['error'] : 'HRMIS has no email address for this employee.'; }
            else {
                $to = (string)$rc['people'][0]['email'];   // the traveller's own address when they have one (travellers come first)
                $cfg = (array)$mail['config']; $cfg['bcc'] = implode(',', array_slice(array_column($rc['people'], 'email'), 1));
                $msg = wf_to_message(wf_to_model($order), trim((string)($t1['first_name'] ?? '')) ?: trim((string)($t1['full_name'] ?? '')), trim((string)($s['travel_to'] ?? '')),
                    wf_to_dates((string)($s['date_from'] ?? ''), (string)($s['date_to'] ?? '')), (string)($s['reference'] ?? ''), wf_to_link((int)$order['request_id']), $pdf['signed']);
                $res = wf_to_mail_send($to, $msg['subject'], $msg['html'], $msg['text'], [['bytes'=>$pdf['bytes'], 'name'=>'Travel Order '.$order['printed_no'].'.pdf', 'mime'=>'application/pdf']], $cfg);
                $result = ($res['status'] ?? '') === 'sent' ? 'sent' : (($res['status'] ?? '') === 'off' ? 'off' : 'failed');
                $detail = trim((string)($res['error'] ?? '').' '.(string)($res['hint'] ?? ''));
            }
        }
    } catch (Throwable $e) {
        error_log('PGR Travel Order email: '.get_class($e).' '.$e->getMessage());
        $result = 'failed'; $detail = 'The Travel Order could not be sent. Tell IT.';
    }
    try {
        wf_exec('UPDATE dbo.portal_travel_order_mail SET result=?, to_address=?, detail=?, finished_at=SYSUTCDATETIME() WHERE id=?', [$result, $to !== '' ? mb_substr($to, 0, 320) : null, wf_clip($detail, 300), $logId]);
    } catch (Throwable $e) { error_log('PGR Travel Order email log: '.get_class($e)); }
    return ['result'=>$result, 'to'=>$to, 'detail'=>$detail, 'count'=>(int)($rc['count'] ?? 1)];
}
/** After the Governor's approval is committed: make the PDF and send it. Never throws (the approval is already final). */
function wf_to_deliver(array $actor, int $orderId): array {
    try {
        $o = wf_one('SELECT * FROM dbo.portal_travel_orders WHERE id=?', [$orderId]);
        if (!$o) return ['result'=>'failed', 'to'=>'', 'detail'=>'Travel Order not found.', 'printed_no'=>''];
        return wf_to_send($actor, $o, true) + ['printed_no'=>(string)$o['printed_no']];
    } catch (Throwable $e) {
        error_log('PGR Travel Order delivery: '.get_class($e).' '.$e->getMessage());
        return ['result'=>'failed', 'to'=>'', 'detail'=>'The Travel Order could not be sent. Tell IT.', 'printed_no'=>''];
    }
}
/** Whether this person may press "Send again": the applicant or a Leave & Travel administrator, for an issued v4.1.1 order, with email on. */
function wf_to_can_send(?array $user, array $actor, array $r, ?array $order): bool {
    if (!$order || (string)$order['status'] !== 'issued' || trim((string)($order['printed_no'] ?? '')) === '') return false;
    if ((string)$r['employee_id'] !== (string)$actor['id'] && !wf_to_is_admin($user)) return false;
    return (bool)wf_to_mail_config()['on'];
}
function wf_to_is_admin(?array $user): bool {
    if (!$user) return false;
    try { if (!function_exists('pgr_admin_can')) require_once __DIR__.'/access.php'; return pgr_admin_can($user, 'workflow'); }
    catch (Throwable) { return false; }
}
/** POST order_send: the applicant or a Leave & Travel administrator sends the Travel Order again. */
function wf_to_send_request(array $user, array $actor, array $d): array {
    $id = (int)($d['id'] ?? 0);
    if ($id <= 0) og_fail('Request not found.', 404);
    $r = wf_request($id);
    if ((string)$r['kind'] !== 'travel' || ((string)$r['employee_id'] !== (string)$actor['id'] && !wf_to_is_admin($user))) og_fail('Request not found.', 404);
    $o = wf_travel_order_of($id);
    if (!$o || trim((string)($o['printed_no'] ?? '')) === '') og_fail('This request has no Travel Order to send.', 409);
    return wf_to_send($actor, $o, false) + ['printed_no'=>(string)$o['printed_no']];
}
/** What the travel form says about the email: the applicant's own HRMIS address, whether email is on, why there is none. */
function wf_to_delivery_note(array $actor): array {
    $mail = wf_to_mail_config(); $who = wf_hrmis_email((string)$actor['id']);
    return ['email'=>$who['email'], 'mail_on'=>(bool)$mail['on'], 'error'=>$who['email'] === '' ? $who['error'] : ''];
}

/** The reply to a decision; after the Governor's approval of a travel request it says what happened to the Travel Order email. */
function wf_decide_message(array $r, ?array $delivery): string {
    $m = 'Recorded: '.wf_status_label($r).'.';
    if (!$delivery || (string)($delivery['printed_no'] ?? '') === '') return $m;
    if ($delivery['result'] === 'sent') return $m.' Travel Order '.$delivery['printed_no'].' emailed'.((int)($delivery['count'] ?? 1) > 1 ? ' — '.$delivery['detail'].'.' : ' to '.$delivery['to'].'.');   // v4.3.0: several people
    return $m.' Travel Order '.$delivery['printed_no'].' issued. Email not sent: '.wf_to_sentence((string)$delivery['detail']);
}
function wf_to_sentence(string $s): string { $s = trim($s); return $s === '' ? 'no reason given.' : (preg_match('/[.!?]$/u', $s) ? $s : $s.'.'); }
