<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — one-to-one voice calls with optional video, inside Chats (WebRTC in the browser). v4.0 phase 3,
 * ported from the DMTS Workspace (ws/lib/calls.php) onto the OG tables of database/042_pgr_chats_calls.sql.
 *
 * The server never carries audio or video. It keeps:
 *   dbo.OGM_Calls        one row per call (the authoritative record, kept as history): who called whom, voice/video,
 *                        state ringing > accepted > connected > ended, outcome, times (SQL Server UTC clock), the
 *                        browser tab that owns each side, heartbeats, and a Version row token for atomic changes;
 *   dbo.OGM_CallActive   one row per person in a call right now (primary key UserId: a second active call is
 *                        impossible, also when two requests arrive at the same moment);
 *   dbo.OGM_CallSignals  the short-lived connection set-up messages (SDP offer/answer, ICE candidates), removed a few
 *                        minutes after the call ends (bounded clean-up on ordinary requests, no scheduled job).
 * A request never creates or changes a table; what is missing is reported (503 naming the script).
 *
 * Rules
 *  - Only the two people of an existing DIRECT conversation; both must still be members and able to use Chats
 *    (checked on every action; a call whose person was removed or switched off ends with reason "removed"). Anybody
 *    else — administrators included — gets 404 for the call, its state and its signals. Group chats: no calls.
 *  - Identity comes from the session (og_user); every write is a POST with the page token (og_csrf).
 *  - Every change is an atomic UPDATE … WHERE State/Version = expected (inside og_tx, rows read WITH (UPDLOCK, HOLDLOCK)),
 *    so two tabs, two people or a retry can never both win: one tab answers (OwnerTab), one request ends the call and
 *    writes its ONE history entry (OGM_Messages.CallId, unique).
 *  - Ringing stops after 30 s (RingUntil, SQL Server clock): "missed". A page that stops sending heartbeats (refreshed
 *    or closed without the goodbye beacon) frees both people within 15–20 s; nobody stays "busy".
 *  - Signals: bounded sizes (SDP 30,000 characters, 30 ICE candidates per message, 400 messages per person per call),
 *    never logged (SDP and ICE addresses stay out of every log); TURN credentials are issued only to the two people.
 *  - Invitations: at most OGC_INVITES_PER_MINUTE per person per minute (dbo.OGD_RateLimit of 021, when present).
 * STUN/TURN: only on the server, in app/calls_config.php (see app/calls_config.sample.php). Nothing public is built in.
 */
require_once __DIR__.'/messenger.php';

const OGC_RING_SECONDS = 30;          // server-enforced ringing time
const OGC_CALLER_GONE = 15;           // ringing: the caller's page silent this long → "cancelled"
const OGC_BEAT_GONE = 20;             // answered: a side silent this long → "lost" (connected) or "failed"
const OGC_SETUP_SECONDS = 45;         // answered but never connected → "failed"
const OGC_SDP_MAX = 30000;            // characters of one SDP
const OGC_CAND_MAX = 600;             // characters of one ICE candidate
const OGC_CANDS_PER_SIGNAL = 30;
const OGC_SIGNALS_PER_CALL = 400;     // per person per call
const OGC_INVITES_PER_MINUTE = 8;
const OGC_SIGNAL_KEEP_MINUTES = 5;    // negotiation payloads kept after the end
const OGC_POLL_BYTES = 200000;        // signal payload characters in one poll answer (the rest comes next time)
const OGC_INPUT_MAX = 65536;          // a signal request (one SDP) may be larger than the usual 32 KB of og_input(); the server limit (web.config) is 64 KB
const OGC_REASONS = ['completed', 'cancelled', 'declined', 'missed', 'busy', 'failed', 'lost', 'nomedia', 'removed'];
const OGC_NOT_INSTALLED = 'Calls are not installed yet. '.OGM_SETUP_042;

/* ======================================================================= configuration (server only) */

/**
 * app/calls_config.php (made by IT from app/calls_config.sample.php; never shipped, so an update never overwrites it;
 * the app folder is hidden from the web by web.config). No file = calls on, no STUN/TURN (direct connections only).
 * A broken file is logged and ignored.
 */
function ogc_config(): array {
    static $c = null;
    if ($c !== null) return $c;
    $raw = [];
    $file = __DIR__.'/calls_config.php';
    if (is_file($file)) {
        try { $v = (static function (string $f) { return require $f; })($file); if (is_array($v)) $raw = $v; else error_log('OG calls: app/calls_config.php does not return an array; ignored.'); }
        catch (Throwable $e) { error_log('OG calls: app/calls_config.php could not be read ('.get_class($e).'); ignored.'); }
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
/** ICE servers for one participant of one call (TURN credentials only here, only to the two people). */
function ogc_ice(array $me, array $row): array {
    $cfg = ogc_config(); $servers = [];
    if ($cfg['stun']) $servers[] = ['urls'=>$cfg['stun']];
    $t = $cfg['turn'];
    if ($t['mode'] === 'static') $servers[] = ['urls'=>$t['urls'], 'username'=>$t['username'], 'credential'=>$t['credential']];
    if ($t['mode'] === 'turn-rest') {   // coturn "use-auth-secret": username = "<expiry unix time>:<name>", password = base64(HMAC-SHA1(secret, username))
        $user = (time() + $t['ttl']).':pgr-'.$me['id'].'-c'.(int)$row['Id'];
        $servers[] = ['urls'=>$t['urls'], 'username'=>$user, 'credential'=>base64_encode(hash_hmac('sha1', $user, $t['secret'], true))];
    }
    return ['iceServers'=>$servers, 'iceTransportPolicy'=>$cfg['relayOnly'] ? 'relay' : 'all', 'relay'=>$t['mode'] !== 'off'];
}

/* ======================================================================= installation / input */

function ogc_ready(): bool { return ogm_schema()['calls']; }
function ogc_require(): void {
    if (!ogc_ready()) og_fail(OGC_NOT_INSTALLED, 503);
    if (!ogc_config()['enabled']) og_fail('Calls are switched off on this server (app/calls_config.php).', 503);
}
/** JSON body up to 64 KB (a session description can be larger than the 32 KB og_input() allows). Form bodies as usual. */
function ogc_input(): array {
    if (str_contains(strtolower((string)($_SERVER['CONTENT_TYPE'] ?? '')), 'application/json')) {
        $raw = file_get_contents('php://input', false, null, 0, OGC_INPUT_MAX + 1);
        if ($raw === false || strlen($raw) > OGC_INPUT_MAX) og_fail('This request is too large.', 413);
        try { $data = json_decode($raw, true, 32, JSON_THROW_ON_ERROR); }
        catch (JsonException) { og_fail('The request is not valid JSON.'); }
        if (!is_array($data) || ($data !== [] && array_is_list($data))) og_fail('The request must be an object.');
        return $data;
    }
    return $_POST;
}
function ogc_tab(mixed $v): string {
    if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{8,40}$/D', $v)) og_fail('This page could not be identified. Reload PGR-WORKSPACE and try again.', 422);
    return $v;
}
function ogc_client_id(mixed $v): string {
    if (!is_string($v) || !preg_match('/^[A-Za-z0-9_-]{8,40}$/D', $v)) og_fail('This call could not be started. Reload PGR-WORKSPACE and try again.', 422);
    return $v;
}

/* ======================================================================= the call row */

/** SQL deciding, with SQL Server's clock, whether an open call is over by itself (ring time, silent pages, people). */
function ogc_due_sql(): string {
    return "CASE WHEN c.State=N'ended' THEN NULL
        WHEN c.State=N'ringing' AND c.RingUntil<=SYSUTCDATETIME() THEN N'missed'
        WHEN c.State=N'ringing' AND c.CallerSeenAt<DATEADD(second,-".OGC_CALLER_GONE.",SYSUTCDATETIME()) THEN N'cancelled'
        WHEN c.State IN (N'accepted',N'connected') AND (c.CallerSeenAt<DATEADD(second,-".OGC_BEAT_GONE.",SYSUTCDATETIME()) OR c.CalleeSeenAt IS NULL OR c.CalleeSeenAt<DATEADD(second,-".OGC_BEAT_GONE.",SYSUTCDATETIME()))
            THEN CASE WHEN c.State=N'connected' THEN N'lost' ELSE N'failed' END
        WHEN c.State=N'accepted' AND c.AnsweredAt<DATEADD(second,-".OGC_SETUP_SECONDS.",SYSUTCDATETIME()) THEN N'failed'
        WHEN NOT EXISTS (SELECT 1 FROM dbo.OGM_Members a JOIN dbo.og_users ua ON ua.id=a.UserId WHERE a.ConversationId=c.ConversationId AND a.UserId=c.CallerId AND a.LeftAt IS NULL AND ua.status=N'active' AND ua.login_allowed=1)
          OR NOT EXISTS (SELECT 1 FROM dbo.OGM_Members b JOIN dbo.og_users ub ON ub.id=b.UserId WHERE b.ConversationId=c.ConversationId AND b.UserId=c.CalleeId AND b.LeftAt IS NULL AND ub.status=N'active' AND ub.login_allowed=1)
            THEN N'removed'
        ELSE NULL END";
}
function ogc_row_sql(): string {
    return 'SELECT c.Id, c.ConversationId, c.CallerId, c.CalleeId, c.Kind, c.Upgraded, c.UpgradeBy, c.State, c.EndReason, c.Version, c.CallerTab, c.OwnerTab,
            c.CreatedAt, c.AnsweredAt, c.ConnectedAt, c.EndedAt, c.EndedBy,
            DATEDIFF(second, SYSUTCDATETIME(), c.RingUntil) AS RingLeft,
            CASE WHEN c.ConnectedAt IS NULL THEN 0 ELSE DATEDIFF(second, c.ConnectedAt, COALESCE(c.EndedAt, SYSUTCDATETIME())) END AS Secs,
            '.ogc_due_sql().' AS Due,
            uc.full_name AS CallerName, uc.username AS CallerLogin, ue.full_name AS CalleeName, ue.username AS CalleeLogin
        FROM dbo.OGM_Calls c LEFT JOIN dbo.og_users uc ON uc.id=c.CallerId LEFT JOIN dbo.og_users ue ON ue.id=c.CalleeId';
}
function ogc_row(int $id): ?array { return $id > 0 ? og_one(ogc_row_sql().' WHERE c.Id=?', [$id]) : null; }
/** The call, for one of its two people only (404 for anybody else, administrators included). */
function ogc_for(array $me, int $id): array {
    $r = ogc_row($id);
    if (!$r || !in_array($me['id'], [(int)$r['CallerId'], (int)$r['CalleeId']], true)) og_fail('Call not found.', 404);
    return $r;
}
/** Ends a call that is over by itself (ring time, silent page, person removed); returns the current row. */
function ogc_settle(array $r): array {
    if ($r['Due'] !== null && $r['State'] !== 'ended') { ogc_end($r, (string)$r['Due'], null); $r = ogc_row((int)$r['Id']) ?? $r; }
    return $r;
}
function ogc_settled_for(array $me, int $id): array { return ogc_settle(ogc_for($me, $id)); }
/** My call that is not over (ringing, answered or connected), settled first; null when none. */
function ogc_active(array $me): ?array {
    $a = og_one('SELECT CallId FROM dbo.OGM_CallActive WHERE UserId=?', [$me['id']]);
    if (!$a) return null;
    $r = ogc_row((int)$a['CallId']);
    if (!$r) return null;
    $r = ogc_settle($r);
    return $r['State'] === 'ended' ? null : $r;
}
function ogc_role(array $r, array $me): string { return (int)$r['CallerId'] === $me['id'] ? 'caller' : 'callee'; }
/** Does this browser tab own my side of the call? (the caller's tab that started it; the callee's tab that answered) */
function ogc_owns(array $r, array $me, string $tab): bool {
    return ogc_role($r, $me) === 'caller' ? hash_equals((string)$r['CallerTab'], $tab) : ($r['OwnerTab'] !== null && hash_equals((string)$r['OwnerTab'], $tab));
}
function ogc_name(?string $full, ?string $login): string { return trim((string)$full) ?: ((string)$login ?: 'Former PGR-WORKSPACE user'); }
/** What the browser gets about a call (never another person's tab id, never anything of the signals). */
function ogc_state(array $r, array $me, string $tab = ''): array {
    $caller = ogc_role($r, $me) === 'caller';
    $mineOwned = $caller ? true : $r['OwnerTab'] !== null;
    $here = $tab !== '' && ogc_owns($r, $me, $tab);
    return ['id'=>(int)$r['Id'], 'conversationId'=>(int)$r['ConversationId'], 'kind'=>(string)$r['Kind'], 'video'=>$r['Kind'] === 'video' || (int)$r['Upgraded'] === 1,
        'state'=>(string)$r['State'], 'reason'=>$r['EndReason'] === null ? null : (string)$r['EndReason'], 'role'=>$caller ? 'caller' : 'callee',
        'other'=>['id'=>(int)($caller ? $r['CalleeId'] : $r['CallerId']), 'name'=>$caller ? ogc_name($r['CalleeName'], $r['CalleeLogin']) : ogc_name($r['CallerName'], $r['CallerLogin'])],
        'here'=>$here, 'elsewhere'=>$mineOwned && !$here && $r['State'] !== 'ended' && ($caller || $r['State'] !== 'ringing'),
        'createdAt'=>ogm_at($r['CreatedAt']), 'answeredAt'=>ogm_at($r['AnsweredAt']), 'connectedAt'=>ogm_at($r['ConnectedAt']), 'endedAt'=>ogm_at($r['EndedAt']),
        'ringLeft'=>$r['State'] === 'ringing' ? max(0, (int)$r['RingLeft']) : 0, 'seconds'=>max(0, (int)$r['Secs']),
        'upgrade'=>$r['UpgradeBy'] === null ? null : ((int)$r['UpgradeBy'] === $me['id'] ? 'me' : 'other'), 'v'=>(int)$r['Version']];
}

/* ======================================================================= ending (one winner, one history entry) */

/**
 * Ends an open call with $reason, atomically: only the request whose UPDATE still finds the same Version wins; it frees
 * both people and writes the call's ONE history entry in the same transaction. Returns true for the winner.
 */
function ogc_end(array $r, string $reason, ?int $by): bool {
    if (!in_array($reason, OGC_REASONS, true)) $reason = 'failed';
    $id = (int)$r['Id'];
    $won = og_tx(function () use ($id, $r, $reason, $by) {
        $n = og_exec_n("UPDATE dbo.OGM_Calls SET State=N'ended', EndReason=?, EndedAt=SYSUTCDATETIME(), EndedBy=?, UpgradeBy=NULL, Version=Version+1
            WHERE Id=? AND Version=? AND State<>N'ended'", [$reason, $by, $id, (int)$r['Version']]);
        if ($n !== 1) return false;
        og_exec('DELETE FROM dbo.OGM_CallActive WHERE CallId=?', [$id]);
        ogc_history($id);
        return true;
    });
    if ($won && in_array($reason, ['missed', 'cancelled', 'busy'], true)) ogc_notify_missed($id);
    return $won;
}
/** The call-history entry in the conversation: a 'system' message pointing to the call (one per call; the unique
 *  index UX_OGM_Messages_Call backs the check). The caller has "read" it; a missed call is unread for the callee. */
function ogc_history(int $id): void {
    $c = og_one('SELECT Id, ConversationId, CallerId, CalleeId, Kind, Upgraded, EndReason, CASE WHEN ConnectedAt IS NULL THEN 0 ELSE DATEDIFF(second, ConnectedAt, EndedAt) END AS Secs
        FROM dbo.OGM_Calls WHERE Id=?', [$id]);
    if (!$c || og_one('SELECT TOP (1) Id FROM dbo.OGM_Messages WHERE CallId=?', [$id])) return;
    $cid = (int)$c['ConversationId'];
    $mid = (int)og_one("INSERT dbo.OGM_Messages(ConversationId,SenderId,Body,Kind,CallId) OUTPUT INSERTED.Id AS id VALUES(?,?,?,N'system',?)",
        [$cid, (int)$c['CallerId'], ogc_summary((string)$c['Kind'], (int)$c['Upgraded'] === 1, (string)$c['EndReason'], (int)$c['Secs']), $id])['id'];
    og_exec('UPDATE dbo.OGM_Conversations SET LastMessageId=?, LastMessageAt=SYSUTCDATETIME()'.ogm_bump_sql().' WHERE Id=?', [$mid, $cid]);
    $seen = in_array((string)$c['EndReason'], ['missed', 'cancelled', 'busy'], true) ? [(int)$c['CallerId']] : [(int)$c['CallerId'], (int)$c['CalleeId']];
    foreach ($seen as $uid) og_exec('UPDATE dbo.OGM_Members SET LastReadId=CASE WHEN ?>LastReadId THEN ? ELSE LastReadId END WHERE ConversationId=? AND UserId=?', [$mid, $mid, $cid, $uid]);
}
/** The entry's text (also what older screens and the phone app show). Generic: no names. */
function ogc_summary(string $kind, bool $upgraded, string $reason, int $secs): string {
    $what = ($kind === 'video' || $upgraded) ? 'Video call' : 'Voice call';
    $dur = intdiv($secs, 60).':'.str_pad((string)($secs % 60), 2, '0', STR_PAD_LEFT);
    return match ($reason) {
        'completed' => $what.' · '.$dur,
        'lost' => $what.' · '.$dur.' · connection lost',
        'missed', 'cancelled', 'busy' => 'Missed '.strtolower($what),
        'declined' => $what.' declined',
        default => $what.' failed',
    };
}
/** "You missed a call" on the callee's phone (app/notify.php, kind call_missed), unless they muted the chat. Never throws. */
function ogc_notify_missed(int $id): void {
    try {
        if (!function_exists('notify_event')) return;
        $c = og_one('SELECT c.ConversationId, c.CallerId, c.CalleeId, m.IsMuted, h.Id AS MessageId FROM dbo.OGM_Calls c
            JOIN dbo.OGM_Members m ON m.ConversationId=c.ConversationId AND m.UserId=c.CalleeId LEFT JOIN dbo.OGM_Messages h ON h.CallId=c.Id WHERE c.Id=?', [$id]);
        if (!$c || (int)$c['IsMuted'] === 1) return;
        notify_event('call_missed', [['users', [(int)$c['CalleeId']]]], (int)$c['ConversationId'], notify_route('msg/'.(int)$c['ConversationId'], 'm-'.(int)$c['MessageId']), (int)$c['CallerId'], 'call:'.$id);
    } catch (Throwable $e) { error_log('OG calls notify: '.get_class($e)); }
}

/* ======================================================================= actions */

/** Light rate limit on invitations (per person per minute, SQL Server clock; dbo.OGD_RateLimit of 021 when present). */
function ogc_throttle(int $userId): void {
    if (!ogm_schema()['rateLimit']) return;   // table absent: no limit (calls still work)
    $win = 'DATEADD(minute, DATEDIFF(minute, 0, SYSUTCDATETIME()), 0)';
    $row = og_one("UPDATE dbo.OGD_RateLimit SET Hits=Hits+1 OUTPUT inserted.Hits AS n WHERE UserId=? AND Kind=N'call' AND WindowStart=$win", [$userId]);
    if (!$row) {
        try { $row = og_one("INSERT dbo.OGD_RateLimit(UserId, Kind, WindowStart, Hits) OUTPUT inserted.Hits AS n SELECT ?, N'call', $win, 1
                WHERE NOT EXISTS (SELECT 1 FROM dbo.OGD_RateLimit WHERE UserId=? AND Kind=N'call' AND WindowStart=$win)", [$userId, $userId]); }
        catch (Throwable) { $row = null; }
        if (!$row) $row = og_one("UPDATE dbo.OGD_RateLimit SET Hits=Hits+1 OUTPUT inserted.Hits AS n WHERE UserId=? AND Kind=N'call' AND WindowStart=$win", [$userId]);
    }
    if ((int)($row['n'] ?? 0) > OGC_INVITES_PER_MINUTE) og_fail('Too many calls in a minute. Wait a moment and try again.', 429);
}
/** The other person of a direct conversation I am in (404 if I am not; 409 for a group; 409 if they cannot use Chats). */
function ogc_partner(array $me, int $cid): int {
    $m = ogm_member($me, $cid);
    if ($m['Kind'] !== 'direct') og_fail('Calls are for one-to-one chats only. Group chats have messages only.', 409);
    $o = og_one('SELECT TOP (1) o.UserId FROM dbo.OGM_Members o WHERE o.ConversationId=? AND o.UserId<>? AND o.LeftAt IS NULL', [$cid, $me['id']]);
    if (!$o || !ogm_user_ok((int)$o['UserId'])) og_fail('This person cannot use Chats right now (the account is inactive, or Chats is turned off for it). They cannot be called.', 409);
    return (int)$o['UserId'];
}
function ogc_dup(array $me, string $clientId): ?array { return og_one('SELECT TOP (1) Id, ConversationId FROM dbo.OGM_Calls WHERE CallerId=? AND ClientId=?', [$me['id'], $clientId]); }
function ogc_answer(array $me, int $id, string $tab, array $extra = []): array {
    $r = ogc_for($me, $id);
    return array_merge(['call'=>ogc_state($r, $me, $tab)], $extra);
}

/**
 * Starts a call: rings the other person for 30 s. One active call per person, decided in one transaction (both
 * people's application locks in id order, then the OGM_CallActive rows; its primary key is the last word):
 *   - I am already in a call → 409;
 *   - they are calling me at this moment → {incoming: their call} (the page shows their ringing call instead);
 *   - they are in another call → the call is recorded as "busy" (history entry; they see a missed call).
 * A retry with the same clientId returns the same call (never a second ring).
 */
function ogc_invite(array $me, int $cid, mixed $kind, mixed $clientId, mixed $tab): array {
    ogc_require();
    $tab = ogc_tab($tab); $clientId = ogc_client_id($clientId);
    if (!in_array($kind, ['voice', 'video'], true)) og_fail('Choose a voice call or a video call.', 422);
    $other = ogc_partner($me, $cid);
    if ($dup = ogc_dup($me, $clientId)) {
        if ((int)$dup['ConversationId'] !== $cid) og_fail('This call was already started in another chat. Reload PGR-WORKSPACE and try again.', 409);
        $r = ogc_settle(ogc_for($me, (int)$dup['Id']));
        return ['call'=>ogc_state($r, $me, $tab), 'repeat'=>true, 'ice'=>ogc_ice($me, $r)];
    }
    ogc_throttle($me['id']);
    ogc_claim_key('calls-cleanup');
    foreach ([$me['id'], $other] as $uid) ogc_active(['id'=>$uid]);   // settle calls left by closed pages first (nobody stays busy)
    try {
        $res = og_tx(function () use ($me, $other, $cid, $kind, $clientId, $tab) {
            og_applock('ogm-call-user:'.min($me['id'], $other));
            og_applock('ogm-call-user:'.max($me['id'], $other));
            if ($dup = ogc_dup($me, $clientId)) return ['id'=>(int)$dup['Id']];
            if (og_one('SELECT CallId FROM dbo.OGM_CallActive WITH (UPDLOCK, HOLDLOCK) WHERE UserId=?', [$me['id']])) og_fail('You are already in a call. End it first.', 409);
            $theirs = og_one('SELECT a.CallId, c.CallerId, c.CalleeId FROM dbo.OGM_CallActive a WITH (UPDLOCK, HOLDLOCK) JOIN dbo.OGM_Calls c ON c.Id=a.CallId WHERE a.UserId=?', [$other]);
            if ($theirs && (int)$theirs['CallerId'] === $other && (int)$theirs['CalleeId'] === $me['id']) return ['incoming'=>(int)$theirs['CallId']];
            $busy = (bool)$theirs;
            $id = (int)og_one("INSERT dbo.OGM_Calls(ConversationId,CallerId,CalleeId,Kind,State,EndReason,EndedAt,RingUntil,CallerTab,CallerSeenAt,ClientId)
                OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,".($busy ? 'SYSUTCDATETIME()' : 'NULL').',DATEADD(second,'.OGC_RING_SECONDS.',SYSUTCDATETIME()),?,SYSUTCDATETIME(),?)',
                [$cid, $me['id'], $other, $kind, $busy ? 'ended' : 'ringing', $busy ? 'busy' : null, $tab, $clientId])['id'];
            if ($busy) ogc_history($id);
            else og_exec('INSERT dbo.OGM_CallActive(UserId,CallId) VALUES(?,?),(?,?)', [$me['id'], $id, $other, $id]);
            return ['id'=>$id, 'busy'=>$busy];
        });
    } catch (Throwable $e) {
        // a parallel copy of this request (same clientId), or a call to / from one of us made at the same moment: the
        // unique client id or the one-active-call key refused the second; answer with what won
        if ($dup = ogc_dup($me, $clientId)) { $r = ogc_for($me, (int)$dup['Id']); return ['call'=>ogc_state($r, $me, $tab), 'repeat'=>true, 'ice'=>ogc_ice($me, $r)]; }
        if ($a = ogc_active($me)) {
            if (ogc_role($a, $me) === 'callee' && (int)$a['CallerId'] === $other) return ['incoming'=>ogc_state($a, $me, $tab)];
            og_fail('You are already in a call. End it first.', 409);
        }
        if (og_one('SELECT CallId FROM dbo.OGM_CallActive WHERE UserId=?', [$other])) og_fail('This person is in another call right now. Try again later.', 409);
        throw $e;
    }
    if (isset($res['incoming'])) return ['incoming'=>ogc_state(ogc_for($me, $res['incoming']), $me, $tab)];
    $r = ogc_for($me, $res['id']);
    if (!empty($res['busy'])) ogc_notify_missed($res['id']);
    return ['call'=>ogc_state($r, $me, $tab), 'ice'=>ogc_ice($me, $r)];
}
/** Answers a ringing call from this tab. Only one tab / device can: the UPDATE … WHERE State='ringing' has one winner. */
function ogc_accept(array $me, int $id, mixed $tab): array {
    ogc_require();
    $tab = ogc_tab($tab);
    $r = ogc_settled_for($me, $id);
    if (ogc_role($r, $me) !== 'callee') og_fail('Only the person being called can answer.', 409);
    if ($r['State'] === 'ringing') {
        og_exec_n("UPDATE dbo.OGM_Calls SET State=N'accepted', AnsweredAt=SYSUTCDATETIME(), OwnerTab=?, CalleeSeenAt=SYSUTCDATETIME(), UpgradeBy=NULL, Version=Version+1
            WHERE Id=? AND CalleeId=? AND State=N'ringing' AND RingUntil>SYSUTCDATETIME()", [$tab, $id, $me['id']]);
        $r = ogc_settle(ogc_for($me, $id));
    }
    if ($r['State'] === 'ended') og_fail(ogc_outcome_text($r, $me), 409);
    if (!ogc_owns($r, $me, $tab)) og_fail('This call was answered on another tab or device.', 409);
    return ['call'=>ogc_state($r, $me, $tab), 'signals'=>ogc_signals($me, $r, 0), 'ice'=>ogc_ice($me, $r)];
}
function ogc_outcome_text(array $r, array $me): string {
    return match ((string)$r['EndReason']) {
        'missed' => 'The call was not answered in time.', 'cancelled' => 'The caller hung up.', 'declined' => 'The call was declined.',
        'busy' => 'The call could not ring (busy).', 'removed' => 'The call ended: one of you can no longer use this chat.',
        default => 'The call has ended.',
    };
}
/** Declines a ringing call (any tab of the callee: the call is theirs). Repeating it is harmless. */
function ogc_decline(array $me, int $id): array {
    ogc_require();
    $r = ogc_settled_for($me, $id);
    if (ogc_role($r, $me) !== 'callee') og_fail('Only the person being called can decline.', 409);
    if ($r['State'] === 'ringing') { ogc_end($r, 'declined', $me['id']); $r = ogc_for($me, $id); }
    if ($r['State'] !== 'ended') og_fail('This call was answered on another tab or device.', 409);
    return ['call'=>ogc_state($r, $me)];
}
/**
 * Hangs up / cancels (any tab of either person — signing out ends it everywhere). The outcome follows the state:
 * ringing → cancelled (caller) / declined (callee); answered but never connected → failed when the browser reports a
 * failure ($why failed|lost|nomedia), else cancelled; connected → completed (or lost). A repeat is a no-op.
 */
function ogc_hangup(array $me, int $id, string $why): array {
    ogc_require();
    for ($try = 0; $try < 3; $try++) {
        $r = ogc_settled_for($me, $id);
        if ($r['State'] === 'ended') break;
        $caller = ogc_role($r, $me) === 'caller';
        $reason = match ($r['State']) {
            'ringing' => $why === 'nomedia' ? 'nomedia' : ($caller ? 'cancelled' : 'declined'),
            'accepted' => in_array($why, ['failed', 'lost'], true) ? 'failed' : ($why === 'nomedia' ? 'nomedia' : 'cancelled'),
            default => in_array($why, ['failed', 'lost'], true) ? 'lost' : 'completed',
        };
        if (ogc_end($r, $reason, $me['id'])) break;
    }
    return ['call'=>ogc_state(ogc_for($me, $id), $me)];
}
/** The browser reports media flowing (either side; the first report sets ConnectedAt, a repeat changes nothing). */
function ogc_connected(array $me, int $id, mixed $tab): array {
    ogc_require();
    $tab = ogc_tab($tab);
    $r = ogc_settled_for($me, $id);
    if ($r['State'] === 'ended') og_fail(ogc_outcome_text($r, $me), 409);
    if (!ogc_owns($r, $me, $tab)) og_fail('This call is open in another tab or device.', 409);
    if ($r['State'] === 'ringing') og_fail('The call has not been answered yet.', 409);
    if ($r['State'] === 'accepted') og_exec_n("UPDATE dbo.OGM_Calls SET State=N'connected', ConnectedAt=SYSUTCDATETIME(), Version=Version+1 WHERE Id=? AND State=N'accepted'", [$id]);
    ogc_beat($me, ogc_for($me, $id), $tab, true);
    return ogc_answer($me, $id, $tab);
}
/** Voice → video: one side asks ($on=false withdraws its own request); the other answers with ogc_upgrade_answer(). */
function ogc_upgrade(array $me, int $id, mixed $tab, bool $on): array {
    ogc_require();
    $tab = ogc_tab($tab);
    $r = ogc_settled_for($me, $id);
    if (!in_array($r['State'], ['accepted', 'connected'], true)) og_fail('Video can be added once the call is answered.', 409);
    if (!ogc_owns($r, $me, $tab)) og_fail('This call is open in another tab or device.', 409);
    if ($r['Kind'] === 'video' || (int)$r['Upgraded'] === 1) return ogc_answer($me, $id, $tab);
    if ($on) og_exec_n("UPDATE dbo.OGM_Calls SET UpgradeBy=?, Version=Version+1 WHERE Id=? AND State IN (N'accepted',N'connected') AND UpgradeBy IS NULL AND Upgraded=0", [$me['id'], $id]);
    else og_exec_n('UPDATE dbo.OGM_Calls SET UpgradeBy=NULL, Version=Version+1 WHERE Id=? AND UpgradeBy=?', [$id, $me['id']]);
    return ogc_answer($me, $id, $tab);
}
function ogc_upgrade_answer(array $me, int $id, mixed $tab, bool $accept): array {
    ogc_require();
    $tab = ogc_tab($tab);
    $r = ogc_settled_for($me, $id);
    if (!ogc_owns($r, $me, $tab)) og_fail('This call is open in another tab or device.', 409);
    if ($r['UpgradeBy'] === null || (int)$r['UpgradeBy'] === $me['id'] || !in_array($r['State'], ['accepted', 'connected'], true)) og_fail('There is no request to switch to video.', 409);
    og_exec_n('UPDATE dbo.OGM_Calls SET Upgraded=?, UpgradeBy=NULL, Version=Version+1 WHERE Id=? AND Version=? AND UpgradeBy=?', [$accept ? 1 : 0, $id, (int)$r['Version'], (int)$r['UpgradeBy']]);
    return ogc_answer($me, $id, $tab);
}

/* ======================================================================= signals (connection set-up) */

/** A signal payload checked and re-encoded (only the expected fields, bounded). Never logged. */
function ogc_payload(string $kind, mixed $p): string {
    $bad = fn(string $why, int $status = 422) => og_fail('The call could not be set up ('.$why.'). Try again.', $status);
    switch ($kind) {
        case 'offer': case 'answer':
            if (!is_array($p) || ($p['type'] ?? '') !== $kind || !is_string($p['sdp'] ?? null)) $bad('session description');
            $sdp = $p['sdp'];
            if (strlen($sdp) > OGC_SDP_MAX * 2 || mb_strlen($sdp) > OGC_SDP_MAX) $bad('session description too large', 413);
            if (!mb_check_encoding($sdp, 'UTF-8') || !str_starts_with($sdp, 'v=0') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $sdp)) $bad('session description');
            return og_json(['type'=>$kind, 'sdp'=>$sdp]);
        case 'ice':
            if (!is_array($p) || !array_is_list($p) || !$p) $bad('network candidates');
            if (count($p) > OGC_CANDS_PER_SIGNAL) $bad('too many network candidates', 413);
            $out = [];
            foreach ($p as $c) {
                if ($c === null) { $out[] = null; continue; }   // end of candidates
                if (!is_array($c) || !is_string($c['candidate'] ?? null)) $bad('network candidate');
                if (strlen($c['candidate']) > OGC_CAND_MAX || preg_match('/[\x00-\x1F]/', $c['candidate'])) $bad('network candidate too large', 413);
                $mid = $c['sdpMid'] ?? null; $idx = $c['sdpMLineIndex'] ?? null; $uf = $c['usernameFragment'] ?? null;
                if (($mid !== null && (!is_string($mid) || strlen($mid) > 64)) || ($idx !== null && (!is_int($idx) || $idx < 0 || $idx > 64)) || ($uf !== null && (!is_string($uf) || strlen($uf) > 256))) $bad('network candidate');
                $out[] = ['candidate'=>$c['candidate'], 'sdpMid'=>$mid, 'sdpMLineIndex'=>$idx, 'usernameFragment'=>$uf];
            }
            return og_json($out);
        case 'media':
            if (!is_array($p)) $bad('media state');
            return og_json(['mic'=>!empty($p['mic']), 'cam'=>!empty($p['cam'])]);
    }
    og_fail('Unknown call message.', 422);
}
/** Sends one set-up message to the other person (only from the tab that owns my side of an open call). */
function ogc_signal(array $me, int $id, mixed $tab, mixed $kind, mixed $payload): array {
    ogc_require();
    $tab = ogc_tab($tab);
    if (!in_array($kind, ['offer', 'answer', 'ice', 'media'], true)) og_fail('Unknown call message.', 422);
    $r = ogc_settled_for($me, $id);
    if ($r['State'] === 'ended') og_fail(ogc_outcome_text($r, $me), 409);
    if (!ogc_owns($r, $me, $tab)) og_fail('This call is open in another tab or device.', 409);
    if ($r['State'] === 'ringing' && ogc_role($r, $me) !== 'caller') og_fail('Answer the call first.', 409);
    $json = ogc_payload((string)$kind, $payload);
    if ((int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGM_CallSignals WHERE CallId=? AND FromUserId=?', [$id, $me['id']])['n'] ?? 0) >= OGC_SIGNALS_PER_CALL) og_fail('Too many call messages. End the call and call again.', 429);
    $to = ogc_role($r, $me) === 'caller' ? (int)$r['CalleeId'] : (int)$r['CallerId'];
    $sid = (int)og_one('INSERT dbo.OGM_CallSignals(CallId,FromUserId,ToUserId,Kind,Payload) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?)', [$id, $me['id'], $to, $kind, $json])['id'];
    ogc_beat($me, $r, $tab);
    return ['id'=>$sid];
}
/** Messages waiting for me in this call after a cursor (owner tab only), bounded in number and size. */
function ogc_signals(array $me, array $r, int $after): array {
    $out = []; $size = 0;
    foreach (og_all('SELECT TOP (60) Id, Kind, Payload FROM dbo.OGM_CallSignals WHERE CallId=? AND ToUserId=? AND Id>? ORDER BY Id', [(int)$r['Id'], $me['id'], $after]) as $s) {
        $size += strlen((string)$s['Payload']);
        if ($out && $size > OGC_POLL_BYTES) break;
        try { $p = json_decode((string)$s['Payload'], true, 8, JSON_THROW_ON_ERROR); } catch (JsonException) { continue; }
        $out[] = ['id'=>(int)$s['Id'], 'kind'=>(string)$s['Kind'], 'payload'=>$p];
    }
    return $out;
}
/** Heartbeat of my side (only the owner tab; written at most every 2 s, or now when $force). */
function ogc_beat(array $me, array $r, string $tab, bool $force = false): void {
    if ($r['State'] === 'ended' || !ogc_owns($r, $me, $tab)) return;
    $col = ogc_role($r, $me) === 'caller' ? 'CallerSeenAt' : 'CalleeSeenAt';
    og_exec("UPDATE dbo.OGM_Calls SET $col=SYSUTCDATETIME() WHERE Id=? AND State<>N'ended'".($force ? '' : " AND ($col IS NULL OR $col<DATEADD(second,-2,SYSUTCDATETIME()))"), [(int)$r['Id']]);
}

/* ======================================================================= the shared poll (messenger/api.php ?action=poll&cw=1) */

/**
 * The calls part of the page's ONE poll (window.wsChatPoll): my open call (incoming ringing included, on any page of
 * PGR-WORKSPACE), the call this tab follows ($cc, also after it ended, for its outcome), the set-up messages for it
 * after the cursor $after (owner tab only), and the heartbeat of this tab. Never throws for an installation problem.
 */
function ogc_poll(array $me, int $cc, int $after, string $tab): array {
    if (!ogc_ready()) return ['available'=>false, 'message'=>OGC_NOT_INSTALLED, 'active'=>null];
    if (!ogc_config()['enabled']) return ['available'=>false, 'message'=>'Calls are switched off on this server.', 'active'=>null];
    $followed = null; $signals = [];
    if ($cc > 0) {
        $f = ogc_row($cc);
        if ($f && in_array($me['id'], [(int)$f['CallerId'], (int)$f['CalleeId']], true)) {
            if ($tab !== '') ogc_beat($me, $f, $tab);   // heartbeat before the check, so my own side is never "silent"
            $f = ogc_settle($f);
            if ($tab !== '' && $f['State'] !== 'ended' && ogc_owns($f, $me, $tab)) $signals = ogc_signals($me, $f, $after);
            $followed = ogc_state($f, $me, $tab);
        }
    }
    $a = ogc_active($me);
    $active = $a ? ($followed && $followed['id'] === (int)$a['Id'] ? $followed : ogc_state($a, $me, $tab)) : null;
    ogc_cleanup();
    return ['available'=>true, 'active'=>$active, 'followed'=>$followed, 'signals'=>$signals];
}

/* ======================================================================= clean-up (bounded, at most once a minute, no scheduled job) */

/** The clean-up turn (app/messenger.php ogm_state_claim / ogm_state_key): ONE statement per poll that finds nothing until the turn is due. */
function ogc_claim(string $key, int $seconds): bool { return ogm_state_claim($key, $seconds); }
/** Makes the turn's row once (on "config" and on an invitation, not on every poll). */
function ogc_claim_key(string $key): void { ogm_state_key($key); }
/**
 * At most once a minute for the whole server, on an ordinary poll: ends up to 20 calls whose pages are all gone (so the
 * history is complete even when nobody comes back) and removes the set-up messages (SDP, ICE) of calls that ended more
 * than OGC_SIGNAL_KEEP_MINUTES ago (500 at a time). Calls themselves are kept (history). Never throws.
 * (Never-sent attachments are cleaned by the chat poll: app/messenger.php ogm_cleanup_files.)
 */
function ogc_cleanup(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!ogc_claim('calls-cleanup', 60)) return;
        foreach (og_all("SELECT TOP (20) c.Id FROM dbo.OGM_Calls c WHERE c.State IN (N'ringing',N'accepted',N'connected') AND (".ogc_due_sql().') IS NOT NULL ORDER BY c.Id') as $x) {
            $r = ogc_row((int)$x['Id']);
            if ($r && $r['Due'] !== null && $r['State'] !== 'ended') ogc_end($r, (string)$r['Due'], null);
        }
        og_exec('DELETE FROM dbo.OGM_CallSignals WHERE Id IN (SELECT TOP (500) s.Id FROM dbo.OGM_CallSignals s JOIN dbo.OGM_Calls c ON c.Id=s.CallId
            WHERE c.State=N\'ended\' AND c.EndedAt<DATEADD(minute,-'.OGC_SIGNAL_KEEP_MINUTES.',SYSUTCDATETIME()) ORDER BY s.Id)');
    } catch (Throwable $e) { error_log('OG calls clean-up: '.get_class($e).' '.$e->getMessage()); }
}
