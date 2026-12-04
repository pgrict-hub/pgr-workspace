<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.12.0 - Meetings: group video rooms for signed-in employees (decision of 2026-12-02: built here, employees only).
 *
 * The server never carries audio or video. Browsers connect to each other (WebRTC, one connection per pair of people, so a room is
 * limited to MT_MAX_PEOPLE). The server keeps, in the PGR-WORKSPACE database (script database/072_meetings.sql):
 *   WS_Meeting        the room: random code (60 bits), title, host, locked, ended;
 *   WS_MeetingPeer    who is in it right now (one row per join, a heartbeat; silent for 20 s = gone);
 *   WS_MeetingSignal  the short-lived connection set-up messages (SDP offer/answer, ICE candidates); deleted once acknowledged by
 *                     the receiver and in any case after 5 minutes. Never logged;
 *   WS_MeetingChat    the in-meeting text chat, deleted with the room after 7 days.
 * Rules
 *  - Only signed-in people (og_user); every POST carries the page token (og_csrf). Nobody is ever signed in "as" someone else here
 *    (an administrator's "Sign in as" session cannot create or join a meeting).
 *  - Knowing the code is not enough to be heard: the connection set-up messages are only accepted between two people who are BOTH
 *    in the room; a peer id belongs to one user and is checked on every request.
 *  - The same person in a second tab or device: the older connection ends ("moved"). A locked room accepts only the host and
 *    people who were already in it. The host can remove a person, lock the room and end it for everybody.
 *  - Bounded sizes (SDP 30,000 characters, 30 ICE candidates per message, chat 1,000 characters) and rate limits per person.
 *  - Nothing is recorded. Only meeting creation / ending (code, no content) is written to the account history (og_audit).
 * STUN / TURN: the same optional file as the Chats calls, app/calls_config.php (see calls_config.sample.php). Without it people can
 * only connect when their computers can reach each other directly (the same office network or VPN).
 */
require_once __DIR__.'/auth.php';

const MT_MAX_PEOPLE = 20;         // a full mesh: every person sends their video to every other person (v4.12.1: 6 -> 20; the page lowers the video quality as the room fills; rooms made before keep their own 6)
const MT_BEAT_GONE = 20;          // seconds without a heartbeat = gone
const MT_MEET_HOURS = 24;         // a room can be entered for 24 hours after it was made
const MT_OPEN_PER_USER = 5;       // open rooms one person can host at once
const MT_SDP_MAX = 30000;
const MT_CAND_MAX = 600;
const MT_CANDS_PER_SIGNAL = 30;
const MT_SIGNALS_PER_MINUTE = 600;   // per person
const MT_CHAT_MAX = 1000;
const MT_CHAT_PER_MINUTE = 30;       // per person
const MT_POLL_SIGNAL_CHARS = 200000; // set-up payload characters in one poll answer (the rest comes next time)
const MT_INPUT_MAX = 65536;          // web.config allows 64 KB; one SDP can be larger than the usual 32 KB of og_input()
const MT_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

/* ======================================================================= tables / settings */

function mt_t(string $name): string {
    if (!ws_enabled()) og_fail('Meetings need the PGR-WORKSPACE database (workspace_database in connection.php).', 503);
    return ws_catalog().'dbo.'.$name;
}
function mt_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ws_enabled()) return $ok = false;
    try {
        $r = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".mt_t('WS_Meeting')."', N'U') IS NOT NULL AND OBJECT_ID(N'".mt_t('WS_MeetingPeer')."', N'U') IS NOT NULL
            AND OBJECT_ID(N'".mt_t('WS_MeetingSignal')."', N'U') IS NOT NULL AND OBJECT_ID(N'".mt_t('WS_MeetingChat')."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
        return $ok = !empty($r['ok']);
    } catch (Throwable $e) { return $ok = false; }
}
function mt_require(): void {
    if (!mt_ready()) og_fail('Meetings are not installed yet. Ask IT to run database/072_meetings.sql on the PGR-WORKSPACE database.', 503);
}
function mt_impersonating(): bool { return function_exists('imp_active') ? imp_active() : !empty($_SESSION[og_sk('og_imp_by')] ?? null); }

/** app/calls_config.php (shared with Chats calls): STUN / TURN servers. A missing or broken file means no STUN / TURN. */
function mt_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $raw = [];
    $file = __DIR__.'/calls_config.php';
    if (is_file($file)) {
        try { $v = (static function (string $f) { return require $f; })($file); if (is_array($v)) $raw = $v; }
        catch (Throwable $e) { error_log('OG meetings: app/calls_config.php could not be read ('.get_class($e).'); ignored.'); }
    }
    $urls = static function (mixed $v, array $schemes): array {
        $out = [];
        foreach ((array)$v as $u) if (is_string($u) && preg_match('/^('.implode('|', $schemes).'):[A-Za-z0-9.\-\[\]:]+(\?transport=(udp|tcp))?$/D', trim($u))) $out[] = trim($u);
        return array_values(array_unique($out));
    };
    $t = is_array($raw['turn'] ?? null) ? $raw['turn'] : [];
    $mode = in_array($t['mode'] ?? 'off', ['off', 'static', 'turn-rest'], true) ? (string)($t['mode'] ?? 'off') : 'off';
    $turn = ['mode'=>$mode, 'urls'=>$urls($t['urls'] ?? [], ['turn', 'turns']), 'username'=>(string)($t['username'] ?? ''), 'credential'=>(string)($t['credential'] ?? ''),
        'secret'=>(string)($t['secret'] ?? ''), 'ttl'=>max(600, min(86400, (int)($t['ttl'] ?? 3600)))];
    if (!$turn['urls'] || ($mode === 'static' && $turn['username'] === '') || ($mode === 'turn-rest' && strlen($turn['secret']) < 16)) $turn['mode'] = 'off';
    return $c = ['enabled'=>($raw['enabled'] ?? true) !== false, 'stun'=>$urls($raw['stun'] ?? [], ['stun', 'stuns']), 'turn'=>$turn,
        'relayOnly'=>!empty($raw['relay_only']) && $turn['mode'] !== 'off'];
}
/** ICE servers for one person in one meeting (TURN credentials only to people in the room). */
function mt_ice(int $userId, int $meetingId): array {
    $cfg = mt_config(); $servers = [];
    if ($cfg['stun']) $servers[] = ['urls'=>$cfg['stun']];
    $t = $cfg['turn'];
    if ($t['mode'] === 'static') $servers[] = ['urls'=>$t['urls'], 'username'=>$t['username'], 'credential'=>$t['credential']];
    if ($t['mode'] === 'turn-rest') {
        $user = (time() + $t['ttl']).':pgr-'.$userId.'-m'.$meetingId;
        $servers[] = ['urls'=>$t['urls'], 'username'=>$user, 'credential'=>base64_encode(hash_hmac('sha1', $user, $t['secret'], true))];
    }
    return ['iceServers'=>$servers, 'iceTransportPolicy'=>$cfg['relayOnly'] ? 'relay' : 'all', 'relay'=>$t['mode'] !== 'off'];
}

/* ======================================================================= input */

function mt_input(): array {
    $raw = file_get_contents('php://input', false, null, 0, MT_INPUT_MAX + 1);
    if ($raw === false || strlen($raw) > MT_INPUT_MAX) og_fail('This request is too large.', 413);
    if ($raw === '') return [];
    try { $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
    catch (JsonException) { og_fail('The request is not valid JSON.'); }
    if (!is_array($data) || ($data !== [] && array_is_list($data))) og_fail('The request must be an object.');
    return $data;
}
/** "abcd efgh jkmn", "ABCDEFGHJKMN" or "ABCD-EFGH-JKMN" -> "ABCD-EFGH-JKMN"; anything else is refused. */
function mt_code_in(mixed $v): string {
    $s = strtoupper(preg_replace('/[\s-]+/', '', is_string($v) ? $v : '') ?? '');
    if (!preg_match('/^['.MT_ALPHABET.']{12}$/D', $s)) og_fail('That meeting code is not valid. It looks like ABCD-EFGH-JKMN.', 422);
    return substr($s, 0, 4).'-'.substr($s, 4, 4).'-'.substr($s, 8, 4);
}
function mt_peer_in(mixed $v): string {
    if (!is_string($v) || !preg_match('/^[0-9a-f]{16}$/D', $v)) og_fail('This page could not be identified. Reload and join again.', 422);
    return $v;
}
function mt_name(array $user): string { return trim((string)($user['full_name'] ?? '')) !== '' ? trim((string)$user['full_name']) : (string)($user['username'] ?? 'Employee'); }

/* ======================================================================= rooms */

/** The room for a code; 404 when unknown, 410 when ended or older than MT_MEET_HOURS. */
function mt_meeting(string $code): array {
    $m = og_one('/*pgr-raw*/ SELECT Id, Code, Title, HostId, Locked, MaxPeople, EndedAt,
        CASE WHEN CreatedAt < DATEADD(HOUR, -'.MT_MEET_HOURS.', SYSUTCDATETIME()) THEN 1 ELSE 0 END AS Old
        FROM '.mt_t('WS_Meeting').' WHERE Code=?', [$code]);
    if (!$m) og_fail('There is no meeting with that code.', 404);
    if ($m['EndedAt'] !== null || !empty($m['Old'])) og_fail('This meeting has ended.', 410);
    $m['Id'] = (int)$m['Id']; $m['HostId'] = (int)$m['HostId']; $m['Locked'] = !empty($m['Locked']); $m['MaxPeople'] = max(2, min(MT_MAX_PEOPLE, (int)$m['MaxPeople']));
    return $m;
}
/** People who stopped sending heartbeats leave the room. */
function mt_reap(int $meetingId): void {
    og_exec('/*pgr-raw*/ UPDATE '.mt_t('WS_MeetingPeer').' SET LeftAt=SYSUTCDATETIME(), LeftReason=\'lost\'
        WHERE MeetingId=? AND LeftAt IS NULL AND LastBeat < DATEADD(SECOND, -'.MT_BEAT_GONE.', SYSUTCDATETIME())', [$meetingId]);
}
/** Old set-up messages, and rooms older than 7 days with everything in them. Bounded; a failure is ignored. */
function mt_clean(): void {
    try {
        og_exec('/*pgr-raw*/ DELETE TOP (500) FROM '.mt_t('WS_MeetingSignal').' WHERE CreatedAt < DATEADD(MINUTE, -5, SYSUTCDATETIME())');
        $old = og_all('/*pgr-raw*/ SELECT TOP (20) Id FROM '.mt_t('WS_Meeting').' WHERE CreatedAt < DATEADD(DAY, -7, SYSUTCDATETIME()) ORDER BY Id');
        foreach ($old as $o) {
            $id = (int)$o['Id'];
            foreach (['WS_MeetingChat', 'WS_MeetingSignal', 'WS_MeetingPeer'] as $tbl) og_exec('/*pgr-raw*/ DELETE FROM '.mt_t($tbl).' WHERE MeetingId=?', [$id]);
            og_exec('/*pgr-raw*/ DELETE FROM '.mt_t('WS_Meeting').' WHERE Id=?', [$id]);
        }
    } catch (Throwable $e) { error_log('OG meetings clean-up: '.get_class($e)); }
}
/** The caller's own live connection in a room. A person who was removed, moved or timed out gets a clear 409. */
function mt_me(array $m, array $u, string $peerId): array {
    $p = og_one('/*pgr-raw*/ SELECT PeerId, UserId, State, LeftAt, LeftReason FROM '.mt_t('WS_MeetingPeer').' WHERE MeetingId=? AND PeerId=? AND UserId=?', [$m['Id'], $peerId, (int)$u['id']]);
    if (!$p) og_fail('You are not in this meeting. Join again.', 409);
    return $p;
}
function mt_gone_text(?string $why): string {
    return match ($why) { 'removed'=>'The host removed you from this meeting.', 'moved'=>'You joined this meeting from another window, so this one was closed.', 'ended'=>'The host ended this meeting.',
        'left'=>'You left this meeting.', default=>'You were disconnected from this meeting.' };
}
function mt_peers(int $meetingId, string $exceptPeer): array {
    $rows = og_all('/*pgr-raw*/ SELECT p.PeerId, p.UserId, p.State, u.full_name, u.username FROM '.mt_t('WS_MeetingPeer').' p JOIN '.mt_t('og_users').' u ON u.id=p.UserId
        WHERE p.MeetingId=? AND p.LeftAt IS NULL AND p.PeerId<>? ORDER BY p.Id', [$meetingId, $exceptPeer]);
    return array_map(static fn(array $r): array => ['peer'=>trim((string)$r['PeerId']), 'user'=>(int)$r['UserId'], 'name'=>mt_name(['full_name'=>$r['full_name'], 'username'=>$r['username']]), 'state'=>(int)$r['State']], $rows);
}
function mt_chat_rows(int $meetingId, int $since, int $limit): array {
    $rows = og_all('/*pgr-raw*/ SELECT TOP ('.(int)$limit.') c.Id, c.UserId, u.full_name, u.username, c.Body, CONVERT(VARCHAR(19), c.CreatedAt, 126) AS At
        FROM '.mt_t('WS_MeetingChat').' c JOIN '.mt_t('og_users').' u ON u.id=c.UserId WHERE c.MeetingId=? AND c.Id>? ORDER BY c.Id', [$meetingId, $since]);
    return array_map(static fn(array $r): array => ['id'=>(int)$r['Id'], 'user'=>(int)$r['UserId'], 'name'=>mt_name(['full_name'=>$r['full_name'], 'username'=>$r['username']]),
        'text'=>(string)$r['Body'], 'at'=>$r['At'].'Z'], $rows);
}

/* ======================================================================= actions */

function mt_create(array $u, array $d): array {
    mt_require();
    $title = trim((string)($d['title'] ?? ''));
    if (mb_strlen($title) > 120) og_fail('The title can have at most 120 characters.', 422);
    if ($title === '') $title = 'Meeting of '.mt_name($u);
    mt_clean();
    $open = og_one('/*pgr-raw*/ SELECT COUNT(*) AS n FROM '.mt_t('WS_Meeting').' WHERE HostId=? AND EndedAt IS NULL AND CreatedAt >= DATEADD(HOUR, -'.MT_MEET_HOURS.', SYSUTCDATETIME())', [(int)$u['id']]);
    if ((int)($open['n'] ?? 0) >= MT_OPEN_PER_USER) og_fail('You already have '.MT_OPEN_PER_USER.' open meetings. End one first.', 429);
    $code = '';
    for ($try = 0; $try < 5; $try++) {
        $raw = ''; for ($i = 0; $i < 12; $i++) $raw .= MT_ALPHABET[random_int(0, strlen(MT_ALPHABET) - 1)];
        $c = substr($raw, 0, 4).'-'.substr($raw, 4, 4).'-'.substr($raw, 8, 4);
        if (!og_one('/*pgr-raw*/ SELECT 1 AS x FROM '.mt_t('WS_Meeting').' WHERE Code=?', [$c])) { $code = $c; break; }
    }
    if ($code === '') og_fail('A meeting code could not be made. Try again.', 503);
    og_exec('/*pgr-raw*/ INSERT INTO '.mt_t('WS_Meeting').' (Code, Title, HostId, MaxPeople) VALUES (?,?,?,?)', [$code, $title, (int)$u['id'], MT_MAX_PEOPLE]);
    og_audit((int)$u['id'], null, 'meeting_created', null, ['code'=>$code]);
    return ['code'=>$code, 'title'=>$title];
}

function mt_join(array $u, array $d): array {
    mt_require();
    $m = mt_meeting(mt_code_in($d['code'] ?? ''));
    $uid = (int)$u['id']; $isHost = $m['HostId'] === $uid;
    $peer = bin2hex(random_bytes(8));
    // the list of people already here is read INSIDE the same locked transaction, so of two people joining at the same moment only the
    // later one sees the earlier one (and sends the offers); they can never both send offers to each other
    $others = og_tx(static function () use ($m, $uid, $isHost, $peer): array {
        og_applock('meet-'.$m['Id']);
        mt_reap($m['Id']);
        og_exec('/*pgr-raw*/ UPDATE '.mt_t('WS_MeetingPeer').' SET LeftAt=SYSUTCDATETIME(), LeftReason=\'moved\' WHERE MeetingId=? AND UserId=? AND LeftAt IS NULL', [$m['Id'], $uid]);
        if ($m['Locked'] && !$isHost) {
            // people who were in the room may come back into a locked room, unless the host removed them at any time
            $was = og_one('/*pgr-raw*/ SELECT TOP (1) 1 AS x FROM '.mt_t('WS_MeetingPeer').' p WHERE p.MeetingId=? AND p.UserId=?
                AND NOT EXISTS (SELECT 1 FROM '.mt_t('WS_MeetingPeer').' r WHERE r.MeetingId=p.MeetingId AND r.UserId=p.UserId AND r.LeftReason=\'removed\')', [$m['Id'], $uid]);
            if (!$was) og_fail('The host has locked this meeting.', 403);
        }
        $n = og_one('/*pgr-raw*/ SELECT COUNT(*) AS n FROM '.mt_t('WS_MeetingPeer').' WHERE MeetingId=? AND LeftAt IS NULL', [$m['Id']]);
        if ((int)($n['n'] ?? 0) >= $m['MaxPeople']) og_fail('This meeting is full ('.$m['MaxPeople'].' people).', 409);
        $list = mt_peers($m['Id'], $peer);
        og_exec('/*pgr-raw*/ INSERT INTO '.mt_t('WS_MeetingPeer').' (MeetingId, PeerId, UserId) VALUES (?,?,?)', [$m['Id'], $peer, $uid]);
        return $list;
    });
    $chat = mt_chat_rows($m['Id'], 0, 200);
    return ['meeting'=>['code'=>$m['Code'], 'title'=>$m['Title'], 'host'=>$isHost, 'hostUser'=>$m['HostId'], 'locked'=>$m['Locked'], 'max'=>$m['MaxPeople']],
        'me'=>['peer'=>$peer, 'user'=>$uid, 'name'=>mt_name($u)], 'peers'=>$others, 'ice'=>mt_ice($uid, $m['Id']),
        'chat'=>$chat, 'chatLast'=>$chat ? $chat[count($chat) - 1]['id'] : 0];
}

/** The heartbeat and everything new for this person: who is in the room, set-up messages for them, chat. */
function mt_poll(array $u, array $d): array {
    mt_require();
    $code = mt_code_in($d['code'] ?? ''); $peer = mt_peer_in($d['peer'] ?? null);
    $row = og_one('/*pgr-raw*/ SELECT Id, Code, Title, HostId, Locked, EndedAt FROM '.mt_t('WS_Meeting').' WHERE Code=?', [$code]);
    if (!$row) og_fail('There is no meeting with that code.', 404);
    $mid = (int)$row['Id'];
    $me = og_one('/*pgr-raw*/ SELECT State, LeftAt, LeftReason FROM '.mt_t('WS_MeetingPeer').' WHERE MeetingId=? AND PeerId=? AND UserId=?', [$mid, $peer, (int)$u['id']]);
    if (!$me) og_fail('You are not in this meeting. Join again.', 409);
    if ($me['LeftAt'] !== null || $row['EndedAt'] !== null) {
        $why = (string)($me['LeftReason'] ?? '');
        if ($why === '') $why = 'ended';
        return ['gone'=>true, 'reason'=>$why, 'message'=>mt_gone_text($why)];
    }
    $state = max(0, min(7, (int)($d['state'] ?? 0)));
    og_exec('/*pgr-raw*/ UPDATE '.mt_t('WS_MeetingPeer').' SET LastBeat=SYSUTCDATETIME(), State=? WHERE MeetingId=? AND PeerId=? AND LeftAt IS NULL', [$state, $mid, $peer]);
    mt_reap($mid);
    // acknowledged set-up messages are removed; new ones are returned (at-least-once: the browser ignores a message it already handled)
    $since = max(0, (int)($d['since'] ?? 0));
    if ($since > 0) og_exec('/*pgr-raw*/ DELETE FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=? AND ToPeer=? AND Id<=?', [$mid, $peer, $since]);
    $signals = []; $chars = 0;
    foreach (og_all('/*pgr-raw*/ SELECT TOP (100) Id, FromPeer, Kind, Payload FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=? AND ToPeer=? AND Id>? ORDER BY Id', [$mid, $peer, $since]) as $s) {
        $chars += strlen((string)$s['Payload']);
        if ($signals && $chars > MT_POLL_SIGNAL_CHARS) break;
        $signals[] = ['id'=>(int)$s['Id'], 'from'=>trim((string)$s['FromPeer']), 'kind'=>(string)$s['Kind'], 'data'=>json_decode((string)$s['Payload'], true)];
    }
    $chat = mt_chat_rows($mid, max(0, (int)($d['chat'] ?? 0)), 100);
    return ['gone'=>false, 'peers'=>mt_peers($mid, $peer), 'signals'=>$signals, 'chat'=>$chat, 'locked'=>!empty($row['Locked']), 'host'=>(int)$row['HostId'] === (int)$u['id'], 'hostUser'=>(int)$row['HostId']];
}

/** A connection set-up message to one other person who is in the same room right now. */
function mt_signal(array $u, array $d): array {
    mt_require();
    $m = mt_meeting(mt_code_in($d['code'] ?? '')); $peer = mt_peer_in($d['peer'] ?? null); $to = mt_peer_in($d['to'] ?? null);
    $me = mt_me($m, $u, $peer);
    if ($me['LeftAt'] !== null) og_fail('You are not in this meeting. Join again.', 409);
    if ($to === $peer) og_fail('That message is not for another person.', 422);
    $kind = (string)($d['kind'] ?? '');
    if (!in_array($kind, ['offer', 'answer', 'ice'], true)) og_fail('That message type is not valid.', 422);
    $data = $d['data'] ?? null;
    if ($kind === 'ice') {
        if (!is_array($data) || !array_is_list($data) || !$data || count($data) > MT_CANDS_PER_SIGNAL) og_fail('The connection details are not valid.', 422);
        $clean = [];
        foreach ($data as $c) {
            if (!is_array($c) || !is_string($c['candidate'] ?? null) || strlen($c['candidate']) > MT_CAND_MAX) og_fail('The connection details are not valid.', 422);
            $clean[] = ['candidate'=>$c['candidate'], 'sdpMid'=>is_string($c['sdpMid'] ?? null) ? substr($c['sdpMid'], 0, 40) : null, 'sdpMLineIndex'=>is_int($c['sdpMLineIndex'] ?? null) ? $c['sdpMLineIndex'] : null];
        }
    } else {
        if (!is_array($data) || ($data['type'] ?? '') !== $kind || !is_string($data['sdp'] ?? null) || $data['sdp'] === '' || strlen($data['sdp']) > MT_SDP_MAX) og_fail('The connection details are not valid.', 422);
        $clean = ['type'=>$kind, 'sdp'=>$data['sdp']];
    }
    $there = og_one('/*pgr-raw*/ SELECT 1 AS x FROM '.mt_t('WS_MeetingPeer').' WHERE MeetingId=? AND PeerId=? AND LeftAt IS NULL', [$m['Id'], $to]);
    if (!$there) og_fail('That person has left the meeting.', 410);
    $rate = og_one('/*pgr-raw*/ SELECT COUNT(*) AS n FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=? AND FromPeer=? AND CreatedAt >= DATEADD(MINUTE, -1, SYSUTCDATETIME())', [$m['Id'], $peer]);
    if ((int)($rate['n'] ?? 0) >= MT_SIGNALS_PER_MINUTE) og_fail('Too many connection messages. Wait a moment.', 429);
    og_exec('/*pgr-raw*/ INSERT INTO '.mt_t('WS_MeetingSignal').' (MeetingId, FromPeer, ToPeer, Kind, Payload) VALUES (?,?,?,?,?)', [$m['Id'], $peer, $to, $kind, json_encode($clean, JSON_UNESCAPED_SLASHES)]);
    return ['sent'=>true];
}

function mt_chat(array $u, array $d): array {
    mt_require();
    $m = mt_meeting(mt_code_in($d['code'] ?? '')); $peer = mt_peer_in($d['peer'] ?? null);
    $me = mt_me($m, $u, $peer);
    if ($me['LeftAt'] !== null) og_fail('You are not in this meeting. Join again.', 409);
    $text = trim((string)($d['text'] ?? ''));
    if ($text === '' || mb_strlen($text) > MT_CHAT_MAX) og_fail('Write a message of 1 to '.MT_CHAT_MAX.' characters.', 422);
    $rate = og_one('/*pgr-raw*/ SELECT COUNT(*) AS n FROM '.mt_t('WS_MeetingChat').' WHERE MeetingId=? AND UserId=? AND CreatedAt >= DATEADD(MINUTE, -1, SYSUTCDATETIME())', [$m['Id'], (int)$u['id']]);
    if ((int)($rate['n'] ?? 0) >= MT_CHAT_PER_MINUTE) og_fail('You are sending messages too fast.', 429);
    og_exec('/*pgr-raw*/ INSERT INTO '.mt_t('WS_MeetingChat').' (MeetingId, UserId, Body) VALUES (?,?,?)', [$m['Id'], (int)$u['id'], $text]);
    return ['sent'=>true];
}

function mt_leave(array $u, array $d): array {
    mt_require();
    $code = mt_code_in($d['code'] ?? ''); $peer = mt_peer_in($d['peer'] ?? null);
    $row = og_one('/*pgr-raw*/ SELECT Id FROM '.mt_t('WS_Meeting').' WHERE Code=?', [$code]);
    // only the owner of a peer id can end it (and clear its set-up messages); another person's id changes nothing
    $own = $row ? og_one('/*pgr-raw*/ SELECT 1 AS x FROM '.mt_t('WS_MeetingPeer').' WHERE MeetingId=? AND PeerId=? AND UserId=?', [(int)$row['Id'], $peer, (int)$u['id']]) : null;
    if ($row && $own) {
        og_exec('/*pgr-raw*/ UPDATE '.mt_t('WS_MeetingPeer').' SET LeftAt=SYSUTCDATETIME(), LeftReason=\'left\' WHERE MeetingId=? AND PeerId=? AND UserId=? AND LeftAt IS NULL', [(int)$row['Id'], $peer, (int)$u['id']]);
        og_exec('/*pgr-raw*/ DELETE FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=? AND (FromPeer=? OR ToPeer=?)', [(int)$row['Id'], $peer, $peer]);
    }
    return ['left'=>true];
}

/** Host only: lock / unlock, remove a person, end the meeting for everybody. */
function mt_host(array $u, array $d, string $action): array {
    mt_require();
    $m = mt_meeting(mt_code_in($d['code'] ?? ''));
    if ($m['HostId'] !== (int)$u['id']) og_fail('Only the host can do that.', 403);
    $mt = mt_t('WS_Meeting'); $pt = mt_t('WS_MeetingPeer');
    if ($action === 'lock') {
        $lock = ($d['locked'] ?? false) === true ? 1 : 0;
        og_exec('/*pgr-raw*/ UPDATE '.$mt.' SET Locked=? WHERE Id=?', [$lock, $m['Id']]);
        return ['locked'=>(bool)$lock];
    }
    if ($action === 'remove') {
        $to = mt_peer_in($d['to'] ?? null);
        $t = og_one('/*pgr-raw*/ SELECT UserId FROM '.$pt.' WHERE MeetingId=? AND PeerId=? AND LeftAt IS NULL', [$m['Id'], $to]);
        if (!$t) og_fail('That person has already left.', 410);
        if ((int)$t['UserId'] === $m['HostId']) og_fail('The host cannot be removed. End the meeting instead.', 422);
        og_exec('/*pgr-raw*/ UPDATE '.$pt.' SET LeftAt=SYSUTCDATETIME(), LeftReason=\'removed\' WHERE MeetingId=? AND PeerId=? AND LeftAt IS NULL', [$m['Id'], $to]);
        og_exec('/*pgr-raw*/ DELETE FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=? AND (FromPeer=? OR ToPeer=?)', [$m['Id'], $to, $to]);
        return ['removed'=>true];
    }
    // end
    og_tx(static function () use ($m, $mt, $pt): void {
        og_exec('/*pgr-raw*/ UPDATE '.$mt.' SET EndedAt=SYSUTCDATETIME() WHERE Id=? AND EndedAt IS NULL', [$m['Id']]);
        og_exec('/*pgr-raw*/ UPDATE '.$pt.' SET LeftAt=SYSUTCDATETIME(), LeftReason=\'ended\' WHERE MeetingId=? AND LeftAt IS NULL', [$m['Id']]);
        og_exec('/*pgr-raw*/ DELETE FROM '.mt_t('WS_MeetingSignal').' WHERE MeetingId=?', [$m['Id']]);
    });
    og_audit((int)$u['id'], null, 'meeting_ended', null, ['code'=>$m['Code']]);
    return ['ended'=>true];
}

/** The open meetings this person made (for the first screen). */
function mt_mine(array $u): array {
    mt_require();
    $rows = og_all('/*pgr-raw*/ SELECT m.Code, m.Title, CONVERT(VARCHAR(19), m.CreatedAt, 126) AS At,
        (SELECT COUNT(*) FROM '.mt_t('WS_MeetingPeer').' p WHERE p.MeetingId=m.Id AND p.LeftAt IS NULL AND p.LastBeat >= DATEADD(SECOND, -'.MT_BEAT_GONE.', SYSUTCDATETIME())) AS Live
        FROM '.mt_t('WS_Meeting').' m WHERE m.HostId=? AND m.EndedAt IS NULL AND m.CreatedAt >= DATEADD(HOUR, -'.MT_MEET_HOURS.', SYSUTCDATETIME()) ORDER BY m.Id DESC', [(int)$u['id']]);
    return ['meetings'=>array_map(static fn(array $r): array => ['code'=>$r['Code'], 'title'=>$r['Title'], 'at'=>$r['At'].'Z', 'live'=>(int)$r['Live']], $rows), 'max'=>MT_MAX_PEOPLE, 'relay'=>mt_config()['turn']['mode'] !== 'off', 'stun'=>(bool)mt_config()['stun']];
}

/* ======================================================================= entry point */

/** meet_api.php: GET = my open meetings; POST JSON {csrf, a: create|join|poll|signal|chat|leave|lock|remove|end, ...}. */
function mt_handle(): never {
    og_headers();
    og_json_endpoint();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    header('Cache-Control: no-store');
    try {
        $method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
        og_session_start();
        $user = og_user();
        if ($method === 'GET') { $out = mt_mine($user); og_release_session(); og_reply($out); }
        if ($method !== 'POST') { header('Allow: GET, POST'); og_fail('Method not allowed.', 405); }
        $data = mt_input();
        og_csrf($data);
        if (mt_impersonating()) og_fail('You are signed in as another person. Meetings are only for your own account.', 403);
        og_release_session();   // the session is not needed any more: polls of one person do not wait for each other
        if (!mt_config()['enabled']) og_fail('Meetings are switched off on this server (app/calls_config.php).', 503);
        $action = (string)($data['a'] ?? '');
        $out = match ($action) {
            'create' => mt_create($user, $data), 'join' => mt_join($user, $data), 'poll' => mt_poll($user, $data), 'signal' => mt_signal($user, $data),
            'chat' => mt_chat($user, $data), 'leave' => mt_leave($user, $data),
            'lock', 'remove', 'end' => mt_host($user, $data, $action),
            default => og_fail('That action is not valid.', 422),
        };
        og_reply($out);
    } catch (Throwable $e) { og_error($e); }
}
