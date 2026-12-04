<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v5.4.0 - Meetings for up to 100 people, with guest links, scheduling, repeating meetings and invitations
 * (decisions of 2026-12-03 and 2026-12-04).
 *
 * Audio and video go through the self-hosted LiveKit server (an SFU). This file decides WHO may enter and hands out short-lived
 * LiveKit access tokens. EVERY database read and write goes through the dbo.usp_Meet_* stored procedures (database/081) via og_proc():
 * no SQL text is written here. Tables: WS_Room, WS_RoomCohost, WS_RoomEntry (079), WS_Room.AutoAdmit (080), WS_RoomOccurrence,
 * WS_RoomInvitee, WS_MeetMail (081).
 * Rules
 *  - Employees sign in as usual (og_user + og_csrf). Guests need no account: name (+ passcode when set), then the lobby unless the
 *    meeting lets people join without waiting. A guest holds a random secret; only its SHA-256 is stored.
 *  - A scheduled meeting opens 15 minutes before each date (hosts and co-hosts 30) until 60 minutes after it ends. An instant meeting
 *    works for 24 hours, as before. Lobby states belong to one date (being removed last Monday does not block next Monday).
 *  - Passcodes: password_hash for checking; sealed with og_mail_seal so invitations can show it. Never logged or audited.
 *  - Invitations, updates, cancellations and reminders go through the mail queue (WS_MeetMail): saving sends the first 3, the
 *    5-minute job (notify/cron.php) sends the rest and the reminders. Employee addresses come from HRMIS (read only, otp_emails).
 *  - Limits: 100 people and 100 invitees per meeting, 50 dates per meeting, total_max across all meetings (app/meet5_config.php),
 *    50 waiting guests per meeting, 10 guest knocks per IP address per 10 minutes, 10 open or scheduled meetings per host.
 *  - Chat, raised hands and reactions are LiveKit data messages, never stored. Nothing is recorded.
 */
require_once __DIR__.'/auth.php';
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/meet5_sched.php';

const M5_MAX_PEOPLE = 100;
const M5_TOKEN_TTL = 600;          // seconds a join ticket can be used to connect
const M5_INPUT_MAX = 16384;
const M5_INLINE_MAILS = 3;         // emails sent during the request that saved a meeting; the rest go with the 5-minute job
const M5_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
const M5_ROLE = [0=>'guest', 1=>'employee', 2=>'cohost', 3=>'host'];
const M5_STATE = [0=>'waiting', 1=>'admitted', 2=>'denied', 3=>'removed', 4=>'left'];
const M5_MAIL = ['invite'=>1, 'update'=>2, 'cancel'=>3, 'removed'=>4, 'reminder'=>5];

/* ------------------------------------------------------------------------------------------------------------ setup */

function m5_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ws_enabled()) return $ok = false;
    try { return $ok = !empty(og_proc('usp_Meet_Ready')[0]['Ok']); } catch (Throwable) { return $ok = false; }
}
function m5_require(): void {
    if (!m5_ready()) og_fail('Meetings are not installed yet. Ask IT to run database/081_pgr_meet5_schedule.sql on the PGR-WORKSPACE database.', 503);
}
/** app/meet5_config.php returns [livekit_url, api_url, api_key, api_secret, total_max, workspace_url (optional)]. */
function m5_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $file = __DIR__.'/meet5_config.php';
    $raw = is_readable($file) ? (require $file) : null;
    if (!is_array($raw) || empty($raw['livekit_url']) || empty($raw['api_url']) || empty($raw['api_key']) || empty($raw['api_secret'])
        || strlen((string)$raw['api_secret']) < 32) {
        og_fail('Meetings are not set up on this server yet (app/meet5_config.php).', 503);
    }
    return $c = ['livekit_url'=>(string)$raw['livekit_url'], 'api_url'=>rtrim((string)$raw['api_url'], '/'), 'api_key'=>(string)$raw['api_key'],
        'api_secret'=>(string)$raw['api_secret'], 'total_max'=>max(2, (int)($raw['total_max'] ?? 150)), 'workspace_url'=>(string)($raw['workspace_url'] ?? '')];
}
/** The Workspace address the emails link to ("https://host/folder/"); also right when called from notify/cron.php. */
function m5_base(): string {
    try { $u = m5_config()['workspace_url']; } catch (Throwable) { $u = ''; }
    if ($u !== '') return rtrim($u, '/').'/';
    $host = (string)($_SERVER['HTTP_HOST'] ?? 'workspace.romblon.com.ph');
    if (!preg_match('/^[a-z0-9.-]+(:\d+)?$/i', $host)) $host = 'workspace.romblon.com.ph';
    $dir = str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/index.php')));
    $dir = preg_replace('~/(notify|app)$~', '', rtrim($dir, '/')) ?? '';
    return 'https://'.$host.$dir.'/';
}
function m5_input(): array {
    $raw = file_get_contents('php://input', false, null, 0, M5_INPUT_MAX + 1);
    if ($raw === false || strlen($raw) > M5_INPUT_MAX) og_fail('This request is too large.', 413);
    if ($raw === '') return [];
    try { $data = json_decode($raw, true, 16, JSON_THROW_ON_ERROR); }
    catch (JsonException) { og_fail('The request is not valid JSON.'); }
    if (!is_array($data) || ($data !== [] && array_is_list($data))) og_fail('The request must be an object.');
    return $data;
}
/** The visitor's address. Behind Cloudflare the real one is in CF-Connecting-IP; it is only used for the knock limit. */
function m5_ip(): string {
    $cf = (string)($_SERVER['HTTP_CF_CONNECTING_IP'] ?? '');
    if ($cf !== '' && filter_var($cf, FILTER_VALIDATE_IP)) return $cf;
    return substr((string)($_SERVER['REMOTE_ADDR'] ?? ''), 0, 45);
}
function m5_impersonating(): bool { return function_exists('imp_active') ? imp_active() : !empty($_SESSION[og_sk('og_imp_by')] ?? null); }
function m5_name(array $u): string { $n = trim((string)($u['full_name'] ?? '')); return $n !== '' ? $n : (string)($u['username'] ?? 'Employee'); }
function m5_code_in(mixed $v): string {
    $s = strtoupper(preg_replace('/[\s-]+/', '', is_string($v) ? $v : '') ?? '');
    if (!preg_match('/^['.M5_ALPHABET.']{12}$/D', $s)) og_fail('That meeting code is not valid. It looks like ABCD-EFGH-JKMN.', 422);
    return substr($s, 0, 4).'-'.substr($s, 4, 4).'-'.substr($s, 8, 4);
}
function m5_ident_in(mixed $v): string {
    $s = is_string($v) ? $v : '';
    if (!preg_match('/^(u\d{1,10}-[0-9a-f]{6}|g-[0-9a-f]{12})$/D', $s)) og_fail('That person is not in this meeting.', 404);
    return $s;
}
function m5_now(): string { return gmdate('Y-m-d\TH:i:s'); }
function m5_local_text(?string $utc): string { return $utc ? m5s_local($utc)->format('D, M j, Y, g:i A') : ''; }

/* ------------------------------------------------------------------------------------------------------------ LiveKit */

function m5_b64(string $s): string { return rtrim(strtr(base64_encode($s), '+/', '-_'), '='); }
function m5_jwt(array $claims): string {
    $c = m5_config();
    $h = m5_b64(json_encode(['alg'=>'HS256', 'typ'=>'JWT'], JSON_THROW_ON_ERROR));
    $p = m5_b64(json_encode($claims + ['iss'=>$c['api_key']], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE));
    return $h.'.'.$p.'.'.m5_b64(hash_hmac('sha256', $h.'.'.$p, $c['api_secret'], true));
}
/** A join ticket for one person in one LiveKit room. No admin rights: host actions go through m5_host(). */
function m5_token(array $room, array $entry, string $name, int $role): array {
    $now = time();
    $jwt = m5_jwt(['sub'=>(string)$entry['Ident'], 'name'=>$name, 'nbf'=>$now - 10, 'exp'=>$now + M5_TOKEN_TTL,
        'metadata'=>json_encode(['role'=>M5_ROLE[$role] ?? 'guest'], JSON_THROW_ON_ERROR),
        'video'=>['room'=>(string)$room['LkRoom'], 'roomJoin'=>true, 'canPublish'=>true, 'canSubscribe'=>true, 'canPublishData'=>true]]);
    return ['token'=>$jwt, 'url'=>m5_config()['livekit_url']];
}
/** Calls the LiveKit server API (Twirp, JSON) as an administrator of one room. Returns the decoded answer; [] when it fails. */
function m5_lk(string $method, string $lkRoom, array $body, bool $mustWork = true): array {
    if (!in_array($method, ['RemoveParticipant', 'MutePublishedTrack', 'DeleteRoom', 'GetParticipant', 'ListParticipants'], true)) og_fail('Not allowed.', 500);
    $now = time();
    $jwt = m5_jwt(['sub'=>'pgr-workspace', 'nbf'=>$now - 10, 'exp'=>$now + 60, 'video'=>['room'=>$lkRoom, 'roomAdmin'=>true, 'roomCreate'=>true, 'roomList'=>true]]);
    $ch = curl_init(m5_config()['api_url'].'/twirp/livekit.RoomService/'.$method);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER=>true, CURLOPT_POST=>true, CURLOPT_TIMEOUT=>5, CURLOPT_CONNECTTIMEOUT=>3,
        CURLOPT_SSL_VERIFYPEER=>true, CURLOPT_SSL_VERIFYHOST=>2, CURLOPT_PROTOCOLS=>CURLPROTO_HTTP | CURLPROTO_HTTPS,
        CURLOPT_HTTPHEADER=>['Authorization: Bearer '.$jwt, 'Content-Type: application/json'],
        CURLOPT_POSTFIELDS=>json_encode($body + ['room'=>$lkRoom], JSON_THROW_ON_ERROR)]);
    $out = curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    curl_close($ch);
    if ($out === false || $status < 200 || $status >= 300) {
        error_log('meet5: LiveKit '.$method.' failed (HTTP '.$status.')');
        if ($mustWork) og_fail('The meeting server did not answer. Try again in a moment.', 502);
        return [];
    }
    $d = json_decode((string)$out, true);
    return is_array($d) ? $d : [];
}

/* ------------------------------------------------------------------------------------------------------------ rooms and entries */

/** A meeting with its join window for now. $openOnly: an ended or cancelled meeting is a 410. */
function m5_room(string $code, bool $openOnly = true): array {
    $r = og_proc('usp_Meet_RoomGet', ['Code'=>$code, 'NowUtc'=>m5_now()])[0];
    foreach (['Id', 'HostId', 'MaxPeople', 'RepeatKind', 'DurationMin', 'IcsSeq'] as $k) $r[$k] = (int)$r[$k];
    foreach (['Locked', 'GuestsAllowed', 'AutoAdmit', 'OpenForAll', 'OpenForHosts', 'Ended', 'Scheduled'] as $k) $r[$k] = !empty($r[$k]);
    $r['CurrentOccurrenceId'] = $r['CurrentOccurrenceId'] !== null ? (int)$r['CurrentOccurrenceId'] : null;
    $r['MaxPeople'] = max(2, min(M5_MAX_PEOPLE, $r['MaxPeople']));
    if ($openOnly && $r['Ended']) og_fail($r['CancelledAt'] !== null ? 'This meeting was cancelled.' : 'This meeting has ended.', 410);
    return $r;
}
/** Entering needs the meeting's window to be open for this role (host/co-host 30 minutes before, everyone 15). */
function m5_room_open(array $room, int $role): void {
    if ($room['OpenForAll'] || ($role >= 2 && $room['OpenForHosts'])) return;
    $next = $room['NextStart'] ? m5_local_text((string)$room['NextStart']) : '';
    og_fail($next !== '' ? 'This meeting opens 15 minutes before it starts. Next: '.$next.'.' : 'This meeting is not open now.', 409);
}
function m5_role_of(array $room, int $userId): int { return (int)og_proc('usp_Meet_RoleOf', ['RoomId'=>$room['Id'], 'UserId'=>$userId])[0]['Role']; }
function m5_entry(int $roomId, string $ident): array {
    $e = og_proc('usp_Meet_EntryGet', ['RoomId'=>$roomId, 'Ident'=>$ident])[0];
    $e['Id'] = (int)$e['Id']; $e['Role'] = (int)$e['Role']; $e['State'] = (int)$e['State']; $e['UserId'] = $e['UserId'] === null ? null : (int)$e['UserId'];
    return $e;
}
function m5_set_state(int $entryId, int $state, ?int $by): void { og_proc('usp_Meet_EntrySetState', ['EntryId'=>$entryId, 'State'=>$state, 'ActorId'=>$by]); }
/** What the screen needs about the person and the meeting; a ticket only when admitted and there is room. */
function m5_answer(array $room, array $entry, string $name, int $role): array {
    $out = ['code'=>$room['Code'], 'title'=>$room['Title'], 'ident'=>$entry['Ident'], 'role'=>M5_ROLE[$role] ?? 'guest',
        'state'=>M5_STATE[$entry['State']] ?? 'left', 'locked'=>$room['Locked']];
    if ($entry['State'] === 1) {
        $cap = og_proc('usp_Meet_CapacityCheck', ['RoomId'=>$room['Id'], 'MaxPeople'=>$room['MaxPeople'], 'TotalMax'=>m5_config()['total_max'], 'EntryId'=>$entry['Id']])[0];
        if (!empty($cap['Full']) && empty($cap['Counted'])) { $out['state'] = 'full'; return $out; }
        $out += m5_token($room, $entry, $name, $role);
    }
    return $out;
}
function m5_new_code(): string {
    for ($try = 0; $try < 6; $try++) {
        $raw = ''; for ($i = 0; $i < 12; $i++) $raw .= M5_ALPHABET[random_int(0, strlen(M5_ALPHABET) - 1)];
        $c = substr($raw, 0, 4).'-'.substr($raw, 4, 4).'-'.substr($raw, 8, 4);
        if (!empty(og_proc('usp_Meet_CodeFree', ['Code'=>$c])[0]['Free'])) return $c;
    }
    og_fail('A meeting code could not be made. Try again.', 503);
}
function m5_lobby_rows(array $room): array {
    return array_map(fn($r) => ['ident'=>$r['Ident'], 'name'=>(string)$r['Name'], 'guest'=>!empty($r['Guest']), 'since'=>$r['Since']],
        og_proc('usp_Meet_LobbyList', ['RoomId'=>$room['Id'], 'OccurrenceId'=>$room['CurrentOccurrenceId']]));
}

/* ------------------------------------------------------------------------------------------------------------ scheduling */

/** Title, agenda, passcode, flags and repeat rule of the schedule form, checked. */
function m5_form(array $d): array {
    $title = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($d['title'] ?? '')) ?? '');
    if (mb_strlen($title) > 120) og_fail('The title can have at most 120 characters.', 422);
    $agenda = trim(str_replace("\r", '', (string)($d['agenda'] ?? '')));
    if (mb_strlen($agenda) > 2000 || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', $agenda)) og_fail('The agenda can have at most 2000 characters.', 422);
    $pass = (string)($d['passcode'] ?? '');
    if ($pass !== '' && (strlen($pass) < 4 || strlen($pass) > 32 || preg_match('/\s/', $pass))) og_fail('A passcode has 4 to 32 characters, without spaces.', 422);
    $duration = (int)($d['duration'] ?? 60);
    if ($duration < 15 || $duration > 720) og_fail('A meeting lasts from 15 minutes to 12 hours.', 422);
    $rep = is_array($d['repeat'] ?? null) ? $d['repeat'] : [];
    $kind = (int)($rep['kind'] ?? 0);
    if ($kind < 0 || $kind > 3) og_fail('Choose how the meeting repeats.', 422);
    $days = $kind === 2 ? ((int)($rep['days'] ?? 0) & 127) : null;
    if ($kind === 2 && $days === 0) og_fail('Choose at least one day of the week.', 422);
    $monthDay = $kind === 3 ? (int)($rep['monthDay'] ?? 0) : null;
    if ($kind === 3 && ($monthDay < 1 || $monthDay > 31)) og_fail('Choose the day of the month (1 to 31).', 422);
    $until = $kind > 0 && preg_match('/^\d{4}-\d{2}-\d{2}$/D', (string)($rep['until'] ?? '')) ? (string)$rep['until'] : null;
    $count = $kind > 0 && $until === null ? max(1, min(50, (int)($rep['count'] ?? 10))) : null;
    $date = (string)($d['date'] ?? ''); $time = (string)($d['time'] ?? '');
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date) || !preg_match('/^\d{2}:\d{2}$/D', $time)) og_fail('Choose the date and the start time.', 422);
    $first = DateTimeImmutable::createFromFormat('!Y-m-d H:i', $date.' '.$time, m5s_tz());
    if ($first === false) og_fail('Choose the date and the start time.', 422);
    return ['title'=>$title, 'agenda'=>$agenda === '' ? null : $agenda, 'pass'=>$pass, 'duration'=>$duration, 'kind'=>$kind, 'days'=>$days, 'monthDay'=>$monthDay,
        'until'=>$until, 'count'=>$count, 'firstLocal'=>$first->format('Y-m-d H:i'), 'first'=>$first,
        'guests'=>!array_key_exists('guests', $d) || !empty($d['guests']), 'auto'=>!array_key_exists('autoAdmit', $d) || !empty($d['autoAdmit'])];
}
function m5_dates(array $f): array { return m5s_expand($f['firstLocal'], $f['duration'], $f['kind'], $f['days'], $f['monthDay'], $f['until'], $f['count']); }

/** The invitee list of the form: employees by Workspace account (their HRMIS addresses), outside people by address. */
function m5_invitee_list(array $d, int $hostId): array {
    $in = is_array($d['invitees'] ?? null) ? $d['invitees'] : [];
    if (count($in) > 100) og_fail('A meeting can have at most 100 invited people.', 422);
    $out = [];
    foreach ($in as $x) {
        if (!is_array($x)) continue;
        if (!empty($x['userId'])) {
            $uid = (int)$x['userId'];
            if ($uid === $hostId) continue;
            $u = og_proc('usp_Meet_UserGet', ['UserId'=>$uid])[0] ?? null;
            if (!$u || $u['status'] !== 'active') og_fail('One of the employees cannot be invited (no active account).', 422);
            foreach (otp_emails(['hrmis_id'=>(string)$u['hrmis_id']]) as $e) $out[strtolower($e)] = ['u'=>$uid, 'e'=>$e, 'n'=>(string)$u['full_name'], 'k'=>0];
            if (!otp_emails(['hrmis_id'=>(string)$u['hrmis_id']])) $out['@noemail-'.$uid] = null;   // invited, but no address on file: shown in their list only
        } else {
            $e = trim((string)($x['email'] ?? ''));
            if ($e === '') continue;
            if (!filter_var($e, FILTER_VALIDATE_EMAIL) || strlen($e) > 254) og_fail('Check this email address: '.mb_substr($e, 0, 80), 422);
            $n = trim(preg_replace('/[\x00-\x1F\x7F<>]+/u', ' ', (string)($x['name'] ?? '')) ?? '');
            $out[strtolower($e)] ??= ['u'=>null, 'e'=>$e, 'n'=>mb_substr($n, 0, 120), 'k'=>1];
        }
    }
    return array_values(array_filter($out));
}

/** Schedules a meeting (once or repeating), invites people and sends the first invitations. */
function m5_schedule(array $u, array $d, ?callable $send = null): array {
    m5_require();
    $f = m5_form($d);
    if ($f['first'] < new DateTimeImmutable('-1 hour', m5s_tz())) og_fail('Choose a start time from now on.', 422);
    if ($f['first'] > new DateTimeImmutable('+60 days', m5s_tz())) og_fail('A meeting can be scheduled at most 60 days ahead.', 422);
    $dates = m5_dates($f);
    $title = $f['title'] !== '' ? $f['title'] : 'Meeting of '.m5_name($u);
    $invitees = m5_invitee_list($d, (int)$u['id']);
    $code = m5_new_code();
    $room = og_proc('usp_Meet_RoomCreate', ['HostId'=>(int)$u['id'], 'Code'=>$code, 'LkRoom'=>'pgr-'.bin2hex(random_bytes(12)), 'Title'=>$title, 'Agenda'=>$f['agenda'],
        'DurationMin'=>$f['duration'], 'GuestsAllowed'=>$f['guests'], 'AutoAdmit'=>$f['auto'], 'Locked'=>!$f['auto'],
        'PasscodeHash'=>$f['pass'] === '' ? null : password_hash($f['pass'], PASSWORD_DEFAULT), 'PasscodeSealed'=>$f['pass'] === '' ? null : og_mail_seal($f['pass']),
        'MaxPeople'=>M5_MAX_PEOPLE, 'RepeatKind'=>$f['kind'], 'RepeatDays'=>$f['days'], 'RepeatMonthDay'=>$f['monthDay'], 'RepeatUntil'=>$f['until'], 'RepeatCount'=>$f['count'],
        'IcsUid'=>bin2hex(random_bytes(16)), 'StartsAt'=>$dates[0]['s'], 'OccurrencesJson'=>json_encode(array_map(fn($x) => ['s'=>$x['s'], 'e'=>$x['e']], $dates)), 'NowUtc'=>m5_now()])[0];
    $roomId = (int)$room['Id'];
    if ($invitees) og_proc('usp_Meet_InviteeSet', ['RoomId'=>$roomId, 'ActorId'=>(int)$u['id'], 'InviteesJson'=>json_encode($invitees)]);
    if ($invitees) og_proc('usp_Meet_MailEnqueue', ['RoomId'=>$roomId, 'Kind'=>M5_MAIL['invite']]);
    og_audit((int)$u['id'], null, 'meeting5_scheduled', null, ['code'=>$code, 'dates'=>count($dates), 'repeat'=>$f['kind'], 'invitees'=>count($invitees), 'waiting_room'=>!$f['auto']]);
    $mail = $invitees ? m5_mail_flush(M5_INLINE_MAILS, $send) : ['sent'=>0, 'failed'=>0];
    return ['code'=>$code, 'title'=>$title, 'dates'=>count($dates), 'invited'=>count($invitees), 'mail'=>$mail];
}

/** Changes a meeting: the settings (whole meeting) and either all dates (scope S) or one date (scope O); invitees; emails. */
function m5_update(array $u, array $d, ?callable $send = null): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    if ($room['HostId'] !== (int)$u['id']) og_fail('Only the host can change this meeting.', 403);
    $f = m5_form($d);
    $scope = ($d['scope'] ?? 'S') === 'O' ? 'O' : 'S';
    $params = ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id'], 'Title'=>$f['title'] !== '' ? $f['title'] : (string)$room['Title'], 'Agenda'=>$f['agenda'],
        'DurationMin'=>$f['duration'], 'GuestsAllowed'=>$f['guests'], 'AutoAdmit'=>$f['auto'], 'Locked'=>!$f['auto'], 'Scope'=>$scope, 'NowUtc'=>m5_now()];
    if (array_key_exists('passcode', $d) && !empty($d['passcodeChanged'])) {
        $params += ['PasscodeChange'=>1, 'PasscodeHash'=>$f['pass'] === '' ? null : password_hash($f['pass'], PASSWORD_DEFAULT), 'PasscodeSealed'=>$f['pass'] === '' ? null : og_mail_seal($f['pass'])];
    }
    if ($scope === 'O') {
        $occ = (int)($d['occurrenceId'] ?? 0);
        $dates = m5s_expand($f['firstLocal'], $f['duration'], 0, null, null, null, null);
        $params += ['OccurrenceId'=>$occ, 'OccurrencesJson'=>json_encode([['s'=>$dates[0]['s'], 'e'=>$dates[0]['e']]])];
    } else {
        $params += ['RepeatKind'=>$f['kind'], 'RepeatDays'=>$f['days'], 'RepeatMonthDay'=>$f['monthDay'], 'RepeatUntil'=>$f['until'], 'RepeatCount'=>$f['count']];
        // the dates are only re-made when the schedule itself changed (otherwise moved or cancelled dates would come back).
        // WS_Room.StartsAt holds the series' first date as set in the form (its anchor), also after earlier dates have passed.
        $all = m5_dates($f);
        $params['StartsAt'] = $all[0]['s'];
        $firstOld = $room['StartsAt'] ? m5s_local((string)$room['StartsAt'])->format('Y-m-d H:i') : '';
        $same = $firstOld === $f['firstLocal'] && $room['DurationMin'] === $f['duration'] && $room['RepeatKind'] === $f['kind']
            && (int)($room['RepeatDays'] ?? 0) === (int)($f['days'] ?? 0) && (int)($room['RepeatMonthDay'] ?? 0) === (int)($f['monthDay'] ?? 0)
            && substr((string)($room['RepeatUntil'] ?? ''), 0, 10) === (string)($f['until'] ?? '') && (int)($room['RepeatCount'] ?? 0) === (int)($f['count'] ?? 0);
        if (!$same) {
            $started = $room['CurrentStart'] && strtotime(substr((string)$room['CurrentStart'], 0, 19).' UTC') <= time();
            $after = $started ? strtotime(substr((string)$room['CurrentEnd'], 0, 19).' UTC') : time();   // not the date in progress (Task 3 ruling)
            $future = array_values(array_filter($all, fn($x) => strtotime($x['s'].' UTC') > $after));
            if (!$future) og_fail('No date of this meeting would be left in the future. Choose a later date.', 422);
            $params['OccurrencesJson'] = json_encode(array_map(fn($x) => ['s'=>$x['s'], 'e'=>$x['e']], $future));
        }
    }
    $res = og_proc('usp_Meet_RoomUpdate', $params)[0];
    $changed = array_values(array_filter(explode(',', (string)$res['Changed'])));
    $added = $removed = [];
    if (array_key_exists('invitees', $d)) {
        $rows = og_proc('usp_Meet_InviteeSet', ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id'], 'InviteesJson'=>json_encode(m5_invitee_list($d, (int)$u['id']))]);
        foreach ($rows as $r) { if ($r['Change'] === 'added') $added[] = (int)$r['InviteeId']; elseif ($r['Change'] === 'removed') $removed[] = (int)$r['InviteeId']; }
    }
    $kept = null;
    if ($changed) {   // everyone still invited (except the ones just added, who get an invitation) gets the update
        $all = array_map(fn($r) => (int)$r['InviteeId'], og_proc('usp_Meet_InviteeList', ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id']]));
        $kept = array_values(array_diff($all, $added));
        if ($kept) og_proc('usp_Meet_MailEnqueue', ['RoomId'=>$room['Id'], 'Kind'=>M5_MAIL['update'], 'InviteeIdsJson'=>json_encode($kept)]);
    }
    if ($added) og_proc('usp_Meet_MailEnqueue', ['RoomId'=>$room['Id'], 'Kind'=>M5_MAIL['invite'], 'InviteeIdsJson'=>json_encode($added)]);
    if ($removed) og_proc('usp_Meet_MailEnqueue', ['RoomId'=>$room['Id'], 'Kind'=>M5_MAIL['removed'], 'InviteeIdsJson'=>json_encode($removed)]);
    if ($changed) og_audit((int)$u['id'], null, 'meeting5_changed', null, ['code'=>$room['Code'], 'changed'=>$changed, 'scope'=>$scope]);
    if ($added || $removed) og_audit((int)$u['id'], null, 'meeting5_invitees', null, ['code'=>$room['Code'], 'added'=>count($added), 'removed'=>count($removed)]);
    $mail = ($changed || $added || $removed) ? m5_mail_flush(M5_INLINE_MAILS, $send) : ['sent'=>0, 'failed'=>0];
    return ['code'=>$room['Code'], 'changed'=>$changed, 'added'=>count($added), 'removed'=>count($removed), 'mail'=>$mail];
}

/** Cancels one date (occurrenceId) or the whole meeting; everyone invited gets a cancellation. */
function m5_cancel(array $u, array $d, ?callable $send = null): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    $occ = !empty($d['occurrenceId']) ? (int)$d['occurrenceId'] : null;
    og_proc('usp_Meet_RoomCancel', ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id'], 'OccurrenceId'=>$occ, 'NowUtc'=>m5_now()]);
    og_proc('usp_Meet_MailEnqueue', ['RoomId'=>$room['Id'], 'OccurrenceId'=>$occ, 'Kind'=>M5_MAIL['cancel']]);
    og_audit((int)$u['id'], null, 'meeting5_cancelled', null, ['code'=>$room['Code'], 'date'=>$occ !== null]);
    return ['cancelled'=>true, 'mail'=>m5_mail_flush(M5_INLINE_MAILS, $send)];
}

/** Host or co-host: who is invited, with the state of their last email. */
function m5_invitees(array $u, array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''), false);
    $st = [0=>'waiting', 1=>'sending', 2=>'sent', 3=>'failed'];
    return ['invitees'=>array_map(fn($r) => ['id'=>(int)$r['InviteeId'], 'userId'=>$r['UserId'] !== null ? (int)$r['UserId'] : null, 'email'=>$r['Email'], 'name'=>$r['Name'],
        'outside'=>(int)$r['Kind'] === 1, 'status'=>$r['LastMailState'] === null ? 'none' : ($st[(int)$r['LastMailState']] ?? 'none'), 'error'=>(string)($r['LastMailError'] ?? ''),
        'at'=>$r['LastMailAt']], og_proc('usp_Meet_InviteeList', ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id']]))];
}
function m5_resend(array $u, array $d, ?callable $send = null): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    og_proc('usp_Meet_MailResend', ['RoomId'=>$room['Id'], 'ActorId'=>(int)$u['id'], 'InviteeId'=>(int)($d['inviteeId'] ?? 0)]);
    return ['mail'=>m5_mail_flush(1, $send)];
}
/** Employees to invite: name, office, position and how many addresses HRMIS has (the addresses themselves are not shown). */
function m5_people(array $u, array $d): array {
    m5_require();
    $q = trim((string)($d['q'] ?? ''));
    if (mb_strlen($q) < 2) return ['people'=>[]];
    return ['people'=>array_map(fn($r) => ['id'=>(int)$r['id'], 'name'=>(string)$r['full_name'], 'office'=>(string)($r['department'] ?? ''), 'position'=>(string)($r['position'] ?? ''),
        'hasEmail'=>otp_emails(['hrmis_id'=>(string)$r['hrmis_id']]) !== []], og_proc('usp_Meet_PeopleSearch', ['Q'=>mb_substr($q, 0, 80), 'ExcludeId'=>(int)$u['id']]))];
}
/** Host: everything the edit form needs (the passcode itself is not sent; only whether one is set). */
function m5_detail(array $u, array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    if ($room['HostId'] !== (int)$u['id']) og_fail('Only the host can change this meeting.', 403);
    $occ = og_proc('usp_Meet_OccurrenceList', ['RoomId'=>$room['Id']]);
    $first = $room['StartsAt'] ? m5s_local((string)$room['StartsAt']) : ($occ ? m5s_local((string)$occ[0]['OriginalStart']) : null);   // the series' anchor
    return ['code'=>$room['Code'], 'title'=>$room['Title'], 'agenda'=>(string)($room['Agenda'] ?? ''), 'duration'=>$room['DurationMin'], 'guests'=>$room['GuestsAllowed'],
        'autoAdmit'=>$room['AutoAdmit'], 'passcode'=>$room['PasscodeHash'] !== null, 'passcodeText'=>$room['PasscodeSealed'] ? og_mail_open((string)$room['PasscodeSealed']) : '',   // the host's own passcode
        'date'=>$first?->format('Y-m-d'), 'time'=>$first?->format('H:i'),
        'repeat'=>['kind'=>$room['RepeatKind'], 'days'=>(int)($room['RepeatDays'] ?? 0), 'monthDay'=>(int)($room['RepeatMonthDay'] ?? 0),
            'until'=>$room['RepeatUntil'] ? substr((string)$room['RepeatUntil'], 0, 10) : '', 'count'=>(int)($room['RepeatCount'] ?? 0)],
        'dates'=>array_map(fn($o) => ['id'=>(int)$o['Id'], 'start'=>$o['StartsAt'], 'end'=>$o['EndsAt'], 'state'=>(int)$o['State'], 'text'=>m5s_when($o)], $occ)] + m5_invitees($u, $d);
}

/* ------------------------------------------------------------------------------------------------------------ mail queue */

/**
 * Sends up to $max queued emails (invitations, updates, cancellations, removals, reminders). $send replaces og_send_mail in tests.
 * Each email is claimed first (usp_Meet_MailClaim), so two runs never send the same one. Returns ['sent'=>n, 'failed'=>n].
 */
function m5_mail_flush(int $max, ?callable $send = null): array {
    $send ??= 'og_send_mail';
    $out = ['sent'=>0, 'failed'=>0];
    $rooms = []; $organizer = null;
    foreach (og_proc('usp_Meet_MailClaim', ['Batch'=>max(1, min(200, $max))]) as $m) {
        $id = (int)$m['Id'];
        try {
            $c = og_proc('usp_Meet_MailContext', ['MailId'=>$id])[0];
            $rid = (int)$c['RoomId'];
            $rooms[$rid] ??= og_proc('usp_Meet_OccurrenceList', ['RoomId'=>$rid]);
            $occ = null; foreach ($rooms[$rid] as $o) if ($c['OccurrenceId'] !== null && (int)$o['Id'] === (int)$c['OccurrenceId']) $occ = $o;
            if ($organizer === null) { try { $mc = og_mail_config(); $organizer = (string)($mc['from'] ?: $mc['username']); } catch (Throwable) { $organizer = ''; } }
            $pass = (int)$c['InviteeKind'] === 1 && $c['PasscodeSealed'] ? og_mail_open((string)$c['PasscodeSealed']) : '';
            $mail = m5s_mail($c, ['Kind'=>(int)$c['InviteeKind'], 'Name'=>(string)$c['Name'], 'Email'=>(string)$c['ToAddress']], (int)$c['Kind'], $occ,
                ['base'=>m5_base(), 'host'=>(string)($c['HostName'] ?? ''), 'passcode'=>$pass, 'changed'=>[], 'occurrences'=>$rooms[$rid], 'organizer'=>$organizer]);
            $att = $mail['ics'] !== null ? [['bytes'=>$mail['ics'], 'name'=>'invite.ics', 'mime'=>'text/calendar; charset=utf-8; method='.((int)$c['Kind'] >= 3 ? 'CANCEL' : 'REQUEST')]] : [];
            $res = $send((string)$c['ToAddress'], $mail['subject'], $mail['html'], $mail['text'], $att);
            $ok = ($res['status'] ?? '') === 'sent';
            og_proc('usp_Meet_MailResult', ['MailId'=>$id, 'Sent'=>$ok, 'Error'=>$ok ? null : mb_substr((string)(($res['hint'] ?? '') !== '' ? $res['hint'] : ($res['error'] ?? 'not sent')), 0, 500), 'NowUtc'=>m5_now()]);
            $ok ? $out['sent']++ : $out['failed']++;
        } catch (Throwable $e) {
            error_log('meet5 mail '.$id.': '.$e->getMessage());
            try { og_proc('usp_Meet_MailResult', ['MailId'=>$id, 'Sent'=>false, 'Error'=>'The email could not be prepared.', 'NowUtc'=>m5_now()]); } catch (Throwable) {}
            $out['failed']++;
        }
    }
    return $out;
}
/** The 5-minute job (notify/cron.php): reminders, then the queue, then (once a day) the old rows. */
function m5_cron(?callable $send = null): array {
    if (!m5_ready()) return ['reminders'=>0, 'sent'=>0, 'failed'=>0];
    $rem = (int)og_proc('usp_Meet_ReminderQueue', ['NowUtc'=>m5_now()])[0]['Queued'];
    $r = m5_mail_flush(60, $send);
    if ((int)gmdate('G') === 18 && (int)gmdate('i') < 5) og_proc('usp_Meet_MailPurge', ['NowUtc'=>m5_now()]);   // about 02:00 Manila
    return ['reminders'=>$rem] + $r;
}

/* ------------------------------------------------------------------------------------------------------------ employees */

/** My meetings: the ones I host, co-host or am invited to; one row per date of a scheduled meeting. */
function m5_upcoming(array $u): array {
    m5_require();
    $now = time();
    return ['rooms'=>array_map(function ($r) use ($now) {
        $host = !empty($r['IsHost']);
        $start = $r['StartsAt'] !== null ? strtotime(substr((string)$r['StartsAt'], 0, 19).' UTC') : null;
        $end = $r['EndsAt'] !== null ? strtotime(substr((string)$r['EndsAt'], 0, 19).' UTC') : null;
        $scheduled = !empty($r['Scheduled']);
        $canJoin = !$scheduled || ($start !== null && $now >= $start - ($host ? 1800 : 900) && $now <= ($end ?? $start) + 3600);
        return ['code'=>$r['Code'], 'title'=>$r['Title'], 'host'=>$host, 'hostName'=>(string)($r['HostName'] ?? ''), 'invited'=>!empty($r['IsInvited']),
            'scheduled'=>$scheduled, 'occurrenceId'=>$r['OccurrenceId'] !== null ? (int)$r['OccurrenceId'] : null, 'startsAt'=>$r['StartsAt'], 'endsAt'=>$r['EndsAt'],
            'createdAt'=>$r['CreatedAt'], 'when'=>$scheduled && $r['EndsAt'] !== null ? m5s_when($r) : '', 'repeat'=>m5s_rule_text((int)$r['RepeatKind'], $r['RepeatDays'] !== null ? (int)$r['RepeatDays'] : null,
            $r['RepeatMonthDay'] !== null ? (int)$r['RepeatMonthDay'] : null, $r['RepeatUntil'] ? substr((string)$r['RepeatUntil'], 0, 10) : null, $r['RepeatCount'] !== null ? (int)$r['RepeatCount'] : null),
            'locked'=>!empty($r['Locked']), 'guests'=>!empty($r['GuestsAllowed']), 'autoAdmit'=>!empty($r['AutoAdmit']), 'passcode'=>!empty($r['HasPass']),
            'here'=>(int)$r['Here'], 'canJoin'=>$canJoin];
    }, og_proc('usp_Meet_RoomListUpcoming', ['UserId'=>(int)$u['id'], 'NowUtc'=>m5_now()]))];
}
/** Kept for links and code still calling it (v5.0-v5.3 screens). */
function m5_mine(array $u): array { return m5_upcoming($u); }

/** "New meeting" (start now), as in v5.0-v5.3. With a start time it becomes a one-time scheduled meeting of 60 minutes. */
function m5_create(array $u, array $d): array {
    m5_require();
    if (!empty($d['startsAt'])) {
        $t = strtotime((string)$d['startsAt']);
        if ($t === false) og_fail('Choose a start time from now on.', 422);
        $l = (new DateTimeImmutable('@'.$t))->setTimezone(m5s_tz());
        $r = m5_schedule($u, ['title'=>$d['title'] ?? '', 'date'=>$l->format('Y-m-d'), 'time'=>$l->format('H:i'), 'duration'=>60, 'repeat'=>['kind'=>0],
            'passcode'=>$d['passcode'] ?? '', 'guests'=>empty($d['noGuests']), 'autoAdmit'=>!array_key_exists('autoAdmit', $d) || !empty($d['autoAdmit']), 'invitees'=>[]]);
        return ['code'=>$r['code'], 'title'=>$r['title']];
    }
    $title = trim(preg_replace('/[\x00-\x1F\x7F]+/u', ' ', (string)($d['title'] ?? '')) ?? '');
    if (mb_strlen($title) > 120) og_fail('The title can have at most 120 characters.', 422);
    if ($title === '') $title = 'Meeting of '.m5_name($u);
    $pass = (string)($d['passcode'] ?? '');
    if ($pass !== '' && (strlen($pass) < 4 || strlen($pass) > 32)) og_fail('A passcode has 4 to 32 characters.', 422);
    $auto = !array_key_exists('autoAdmit', $d) || !empty($d['autoAdmit']);
    $code = m5_new_code();
    og_proc('usp_Meet_RoomCreate', ['HostId'=>(int)$u['id'], 'Code'=>$code, 'LkRoom'=>'pgr-'.bin2hex(random_bytes(12)), 'Title'=>$title, 'GuestsAllowed'=>empty($d['noGuests']),
        'AutoAdmit'=>$auto, 'Locked'=>!$auto, 'PasscodeHash'=>$pass === '' ? null : password_hash($pass, PASSWORD_DEFAULT), 'PasscodeSealed'=>$pass === '' ? null : og_mail_seal($pass),
        'MaxPeople'=>M5_MAX_PEOPLE, 'NowUtc'=>m5_now()]);
    og_audit((int)$u['id'], null, 'meeting5_created', null, ['code'=>$code, 'scheduled'=>false, 'waiting_room'=>!$auto]);
    return ['code'=>$code, 'title'=>$title];
}

/** An employee enters: admitted at once unless the meeting has a waiting room (then the lobby, like a guest). */
function m5_join(array $u, array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    $uid = (int)$u['id']; $role = m5_role_of($room, $uid);
    m5_room_open($room, $role);
    $e = og_proc('usp_Meet_EntryJoin', ['RoomId'=>$room['Id'], 'UserId'=>$uid, 'OccurrenceId'=>$room['CurrentOccurrenceId'], 'Ip'=>m5_ip()])[0];
    return m5_answer($room, m5_entry($room['Id'], (string)$e['Ident']), m5_name($u), $role);
}
/** Heartbeat of an employee in the meeting (or in the lobby): keeps the place, returns the current state and role. */
function m5_beat(array $u, array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    $entry = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
    if ($entry['UserId'] !== (int)$u['id']) og_fail('That person is not in this meeting.', 404);
    $role = m5_role_of($room, (int)$u['id']);
    og_proc('usp_Meet_EntryBeat', ['EntryId'=>$entry['Id'], 'Role'=>$role]);
    $out = m5_answer($room, $entry, m5_name($u), $role);
    if ($role >= 2) $out['lobby'] = m5_lobby_rows($room);
    return $out;
}
function m5_leave(array $u, array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''), false);
    $entry = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
    if ($entry['UserId'] !== (int)$u['id']) og_fail('That person is not in this meeting.', 404);
    og_proc('usp_Meet_EntryLeave', ['EntryId'=>$entry['Id']]);
    return ['state'=>'left'];
}

/** Host and co-host actions. end and cohost: host only (the procedures check it again). */
function m5_host(array $u, array $d, string $action): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    $uid = (int)$u['id']; $role = m5_role_of($room, $uid);
    if ($role < 2) og_fail('Only the host or a co-host can do that.', 403);
    if (in_array($action, ['end', 'cohost'], true) && $role !== 3) og_fail('Only the host can do that.', 403);
    switch ($action) {
        case 'lobby':
            return ['lobby'=>m5_lobby_rows($room)];
        case 'admit': case 'deny':
            $e = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
            if ($e['State'] !== 0) og_fail('That person is no longer waiting.', 409);
            if ($action === 'admit') {
                $cap = og_proc('usp_Meet_CapacityCheck', ['RoomId'=>$room['Id'], 'MaxPeople'=>$room['MaxPeople'], 'TotalMax'=>m5_config()['total_max']])[0];
                if (!empty($cap['Full'])) og_fail('The meeting is full ('.$room['MaxPeople'].' people).', 409);
            }
            m5_set_state($e['Id'], $action === 'admit' ? 1 : 2, $uid);
            og_audit($uid, $e['UserId'], 'meeting5_'.$action, null, ['code'=>$room['Code'], 'ident'=>$e['Ident']]);
            return ['lobby'=>m5_lobby_rows($room)];
        case 'remove':
            $e = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
            if ($e['UserId'] === $room['HostId']) og_fail('The host cannot be removed.', 409);
            m5_set_state($e['Id'], 3, $uid);
            m5_lk('RemoveParticipant', $room['LkRoom'], ['identity'=>$e['Ident']], false);   // not connected any more: nothing to remove
            og_audit($uid, $e['UserId'], 'meeting5_removed', null, ['code'=>$room['Code'], 'ident'=>$e['Ident']]);
            return ['ok'=>true];
        case 'mute':   // turns the person's microphone off; they can turn it on again themselves
            $e = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
            $p = m5_lk('GetParticipant', $room['LkRoom'], ['identity'=>$e['Ident']]);
            $n = 0;
            foreach (($p['tracks'] ?? []) as $t) if (($t['type'] ?? '') === 'AUDIO' && empty($t['muted']) && !empty($t['sid'])) {
                m5_lk('MutePublishedTrack', $room['LkRoom'], ['identity'=>$e['Ident'], 'track_sid'=>(string)$t['sid'], 'muted'=>true]); $n++;
            }
            return ['muted'=>$n];
        case 'lock':
            return ['locked'=>!empty(og_proc('usp_Meet_RoomSetLock', ['RoomId'=>$room['Id'], 'ActorId'=>$uid, 'Locked'=>!empty($d['locked'])])[0]['Locked'])];
        case 'cohost':
            og_proc('usp_Meet_CohostSet', ['RoomId'=>$room['Id'], 'ActorId'=>$uid, 'UserId'=>(int)($d['userId'] ?? 0), 'On'=>!empty($d['on'])]);
            og_audit($uid, (int)($d['userId'] ?? 0), 'meeting5_cohost', null, ['code'=>$room['Code'], 'on'=>!empty($d['on'])]);
            return ['ok'=>true];
        case 'end':   // a repeating meeting: only today's date ends; the series stays
            og_proc('usp_Meet_RoomEnd', ['RoomId'=>$room['Id'], 'ActorId'=>$uid, 'OccurrenceId'=>$room['CurrentOccurrenceId'], 'NowUtc'=>m5_now()]);
            m5_lk('DeleteRoom', $room['LkRoom'], [], false);   // disconnects everybody; an empty room may already be gone
            og_audit($uid, null, 'meeting5_ended', null, ['code'=>$room['Code'], 'date'=>$room['CurrentOccurrenceId'] !== null]);
            return ['ended'=>true];
    }
    og_fail('That action is not valid.', 422);
}

/* ------------------------------------------------------------------------------------------------------------ guests (no account) */

/** A guest's own entry, proven by the secret it was given when it knocked. */
function m5_guest_entry(array $room, array $d): array {
    $e = m5_entry($room['Id'], m5_ident_in($d['ident'] ?? ''));
    $secret = is_string($d['secret'] ?? null) ? $d['secret'] : '';
    if ($e['UserId'] !== null || $e['GuestKeyHash'] === null || !preg_match('/^[0-9a-f]{48}$/D', $secret)
        || !hash_equals((string)$e['GuestKeyHash'], hash('sha256', $secret))) og_fail('That person is not in this meeting.', 404);
    return $e;
}
function m5_guest_info(array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''), false);
    return ['code'=>$room['Code'], 'title'=>$room['Title'], 'ended'=>$room['Ended'], 'guests'=>$room['GuestsAllowed'],
        'passcode'=>$room['PasscodeHash'] !== null, 'startsAt'=>$room['NextStart'] ?? $room['StartsAt'], 'open'=>$room['OpenForAll']];
}
function m5_guest_knock(array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    if (!$room['GuestsAllowed']) og_fail('This meeting is for PGR employees only. Sign in to Workspace to join.', 403);
    m5_room_open($room, 0);
    $name = trim((string)($d['name'] ?? ''));
    if (mb_strlen($name) < 2 || mb_strlen($name) > 60 || preg_match('/[\x00-\x1F\x7F<>]/u', $name)) og_fail('Enter your name (2 to 60 characters).', 422);
    $passOk = $room['PasscodeHash'] === null || password_verify((string)($d['passcode'] ?? ''), (string)$room['PasscodeHash']);
    $secret = bin2hex(random_bytes(24));
    $ident = 'g-'.bin2hex(random_bytes(6));
    // A wrong passcode is kept as a denied knock, so it counts toward the limit per address.
    og_proc('usp_Meet_GuestKnock', ['RoomId'=>$room['Id'], 'OccurrenceId'=>$room['CurrentOccurrenceId'], 'Ident'=>$ident, 'GuestName'=>$name,
        'GuestKeyHash'=>hash('sha256', $secret), 'PassOk'=>$passOk, 'Ip'=>m5_ip()]);
    if (!$passOk) og_fail('The passcode is not correct.', 403);
    return ['ident'=>$ident, 'secret'=>$secret, 'state'=>'waiting', 'title'=>$room['Title']];
}
/** Polled by a waiting or admitted guest every few seconds: keeps the place and returns a join ticket once admitted. */
function m5_guest_status(array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''));
    $e = m5_guest_entry($room, $d);
    og_proc('usp_Meet_EntryBeat', ['EntryId'=>$e['Id']]);
    return m5_answer($room, $e, (string)$e['GuestName'], 0);
}
function m5_guest_leave(array $d): array {
    m5_require();
    $room = m5_room(m5_code_in($d['code'] ?? ''), false);
    $e = m5_guest_entry($room, $d);
    og_proc('usp_Meet_EntryLeave', ['EntryId'=>$e['Id']]);
    return ['state'=>'left'];
}

/* ------------------------------------------------------------------------------------------------------------ endpoints */

function m5_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        og_session_start();
        $user = og_user();
        if ($method === 'GET') { og_release_session(); og_reply(m5_upcoming($user)); }
        if ($method !== 'POST') { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $data = m5_input();
        og_csrf($data);
        if (m5_impersonating()) og_fail('You are signed in as another person. Meetings are only for your own account.', 403);
        og_release_session();
        $action = (string)($data['a'] ?? '');
        $out = match ($action) {
            'create' => m5_create($user, $data), 'join' => m5_join($user, $data), 'beat' => m5_beat($user, $data), 'leave' => m5_leave($user, $data),
            'schedule' => m5_schedule($user, $data), 'update' => m5_update($user, $data), 'cancel' => m5_cancel($user, $data), 'detail' => m5_detail($user, $data),
            'invitees' => m5_invitees($user, $data), 'resend' => m5_resend($user, $data), 'people' => m5_people($user, $data),
            'lobby', 'admit', 'deny', 'remove', 'mute', 'lock', 'cohost', 'end' => m5_host($user, $data, $action),
            default => og_fail('That action is not valid.', 422),
        };
        og_reply($out);
    } catch (Throwable $e) { og_error($e); }
}

/** Public endpoint for guests: no session, no Workspace access, only the actions below. */
function m5_guest_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store');
    try {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Method not allowed.', 405); }
        $data = m5_input();
        $action = (string)($data['a'] ?? '');
        $out = match ($action) {
            'info' => m5_guest_info($data), 'knock' => m5_guest_knock($data), 'status' => m5_guest_status($data), 'leave' => m5_guest_leave($data),
            default => og_fail('That action is not valid.', 422),
        };
        og_reply($out);
    } catch (Throwable $e) { og_error($e); }
}
