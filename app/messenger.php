<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — Chats (v4.0 phase 3: the Chats of the DMTS Workspace brought back into PGR-WORKSPACE, with voice /
 * video calls, attachments, Focus mode and the Online / Offline people panel).
 *
 * Decisions kept: only PGR-WORKSPACE users · messages are kept permanently (edits and unsends keep the original text in
 * OGM_MessageAudit; an unsent message's attachments are no longer served) · nobody reads other people's chats: every
 * call checks a CURRENT membership (OGM_Members.LeftAt IS NULL) and there is no administrator view · lock screen: only
 * "New message from <name>" unless the person chose to show the text (v3.29).
 *
 * How it works (no long-lived connections, no service: IIS + PHP only):
 *  - ONE request per page ("poll", window.wsChatPoll in assets/messenger.js): the unread badge, the newest buzz, every
 *    open conversation (Chats page + chat boxes), typing, the conversation list only when its signature changed, and
 *    the calls part (app/calls.php). One browser tab polls for all tabs of the same person.
 *  - every time rule (edit / unsend window, buzz limit, typing, presence, call ringing) is evaluated by SQL Server
 *    (SYSUTCDATETIME), never by the web server clock; times are stored in UTC and shown in Manila time;
 *  - a resent message with the same client id from the same sender returns the first message (checked here and
 *    enforced by the unique index UX_OGM_Messages_Client of database/042_pgr_chats_calls.sql);
 *  - people = og_users that are active, allowed to sign in and have the Chats module (app/access.php); the pickers (v4.5.0) offer the directory's people (app/people_dir.php): those, and
 *    employees who never signed in, who get their account when they are chosen;
 *  - attachments (photos, PDF, Word / Excel / PowerPoint, text; up to 8 MB, 5 per message) are stored in dbo.OGM_Files,
 *    received in small parts (the server's request limit is 64 KB, web.config) and checked by their content;
 *  - "active now" / Online / Offline: dbo.OGM_Presence, a page open in the last 90 s. Only yes / no leaves the server.
 * Tables dbo.OGM_* : database/012, 020, 025 (older) and 042_pgr_chats_calls.sql (phase 3: presence, calls, files,
 * ListVersion, CallId). The older tables are still created by OG itself on first use (as before); everything of 042 is
 * made by the script only — a request never creates or changes a table of 042; what is missing is reported.
 */
require_once __DIR__.'/core.php';
if (is_file(__DIR__.'/notify.php')) require_once __DIR__.'/notify.php';
require_once __DIR__.'/photos.php';
require_once __DIR__.'/people_dir.php';   // v4.5.0: the picker of "New message" / "New group" / "Add people" is the directory's (ogm_people, ogm_person_ids)

const OGM_MAX = 4000;                // characters per message
const OGM_EDIT_MINUTES = 15;         // edit / unsend window
const OGM_REACTIONS = ['👍', '❤️', '😂', '😮', '✅'];          // ✅ = acknowledged / received / done (😢 🙏 from earlier versions still show on old messages)
const OGM_GROUP_MAX = 100;           // people in a group (creator included)
const OGM_ADD_MAX = 50;              // people added in one go
const OGM_BUZZ_SECONDS = 30;         // one buzz per person per chat every 30 seconds
const OGM_PIN_MAX = 10;              // pinned messages per conversation
const OGM_SYNC_MANY = 8;             // conversations per poll (open chat + chat boxes)
const OGM_ONLINE_SECONDS = 90;       // "active now" / Online
const OGM_PEOPLE_MAX = 1000;         // people panel rows
const OGM_SCRIPT_042 = 'database/042_pgr_chats_calls.sql';
const OGM_SETUP_042 = 'Ask IT to run '.OGM_SCRIPT_042.' on the OG database in SQL Server Management Studio.';
/* attachments */
const OGM_FILE_MAX = 8 * 1024 * 1024;        // one attachment
const OGM_FILE_PART = 64 * 1024;             // the largest part the server accepts (the page sends 48 KB parts, smaller after a 413)
const OGM_FILES_PER_MESSAGE = 5;
const OGM_THUMB_MAX = 60 * 1024;             // a small preview the page makes itself (JPEG, up to 400 px)
const OGM_PENDING_MAX = 30;                  // uploaded but not yet posted files per person
const OGM_FILE_TYPES = [                     // mime (decided from the file's content) => extension
    'image/jpeg'=>'jpg', 'image/png'=>'png', 'image/gif'=>'gif', 'image/webp'=>'webp', 'application/pdf'=>'pdf',
    'application/vnd.openxmlformats-officedocument.wordprocessingml.document'=>'docx',
    'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'=>'xlsx',
    'application/vnd.openxmlformats-officedocument.presentationml.presentation'=>'pptx',
    'text/plain'=>'txt', 'text/csv'=>'csv',
];
const OGM_FILE_WORDS = 'photos (JPG, PNG, GIF, WebP), PDF, Word, Excel and PowerPoint files (DOCX, XLSX, PPTX) and text files (TXT, CSV)';
const OGM_BASE_TABLES = ['OGM_Conversations', 'OGM_Members', 'OGM_Messages', 'OGM_Reactions', 'OGM_Prefs', 'OGM_Pins'];
const OGM_042_TABLES = ['OGM_Presence', 'OGM_Calls', 'OGM_CallActive', 'OGM_CallSignals', 'OGM_Files', 'OGM_State'];

/* ======================================================================= installation */

/** The older tables (012 / 020 / 025) are created by OG itself on first use, as in every earlier version. */
function ogm_install(): void {
    static $done = false;
    if ($done) return;
    $have = array_column(og_all("SELECT name FROM sys.tables WHERE name LIKE N'OGM[_]%'"), 'name');
    if (array_diff(OGM_BASE_TABLES, $have)) {
        foreach (['012_og_messenger.sql', '020_og_messenger_v329.sql'] as $file) ogm_run_sql_file($file);
        $have = array_column(og_all("SELECT name FROM sys.tables WHERE name LIKE N'OGM[_]%'"), 'name');
        if ($missing = array_diff(OGM_BASE_TABLES, $have)) og_fail('Chats is not installed yet. Run database/012_og_messenger.sql and database/020_og_messenger_v329.sql in SQL Server Management Studio on the OG database (missing: '.implode(', ', $missing).').', 503);
    }
    if (!og_one("SELECT COL_LENGTH('OGM_Members', 'DeliveredId') AS n")['n'])   // v3.73: delivered receipts
        @sqlsrv_query(og_db(), 'ALTER TABLE dbo.OGM_Members ADD DeliveredId int NOT NULL CONSTRAINT DF_OGM_Members_DeliveredId DEFAULT (0)');
    $done = true;
}
function ogm_run_sql_file(string $file): void {
    foreach (preg_split('/^\s*GO\s*$/mi', (string)@file_get_contents(dirname(__DIR__).'/database/'.$file)) ?: [] as $batch) {
        $batch = trim($batch); if ($batch === '' || stripos($batch, 'AS created_table') !== false) continue;
        $st = @sqlsrv_query(og_db(), $batch); if ($st !== false) sqlsrv_free_stmt($st);
    }
}
/** true when the table can be read; when it cannot, the database/ script is run once and the check repeated (025 only). */
function ogm_table_ready(string $table, string $file): bool {
    $try = function () use ($table) { try { og_one("SELECT TOP (1) 1 AS x FROM dbo.$table"); return true; } catch (Throwable $e) { return false; } };
    if ($try()) return true;
    try { ogm_run_sql_file($file); } catch (Throwable $e) { error_log("OG messenger $table: ".$e->getMessage()); }
    return $try();
}
function ogm_audit_ready(): bool { static $ok = null; return $ok ??= ogm_table_ready('OGM_MessageAudit', '025_og_messenger_audit.sql'); }
/**
 * What of phase 3 (042) is installed, from ONE catalog query per request (nothing is ever created here):
 * presence, the calls tables, the files table, the clean-up turns table, ListVersion, CallId, and the rate-limit table of 021.
 */
function ogm_schema(): array {
    static $s = null;
    if ($s !== null) return $s;
    $parts = [];
    foreach (OGM_042_TABLES as $i => $t) $parts[] = "CASE WHEN OBJECT_ID(N'dbo.$t', N'U') IS NULL THEN 0 ELSE 1 END AS t$i";
    $parts[] = "CASE WHEN COL_LENGTH(N'dbo.OGM_Conversations', N'ListVersion') IS NULL THEN 0 ELSE 1 END AS lv";
    $parts[] = "CASE WHEN COL_LENGTH(N'dbo.OGM_Messages', N'CallId') IS NULL THEN 0 ELSE 1 END AS cc";
    $parts[] = "CASE WHEN OBJECT_ID(N'dbo.OGD_RateLimit', N'U') IS NULL THEN 0 ELSE 1 END AS rl";
    $row = og_one('SELECT '.implode(', ', $parts)) ?? [];
    $has = fn(int $i) => (int)($row['t'.$i] ?? 0) === 1;
    $calls = $has(1) && $has(2) && $has(3) && (int)($row['cc'] ?? 0) === 1;
    $missing = [];
    foreach (OGM_042_TABLES as $i => $t) if (!$has($i)) $missing[] = $t;
    if ((int)($row['lv'] ?? 0) !== 1) $missing[] = 'OGM_Conversations.ListVersion';
    if ((int)($row['cc'] ?? 0) !== 1) $missing[] = 'OGM_Messages.CallId';
    return $s = ['presence'=>$has(0), 'calls'=>$calls, 'files'=>$has(4), 'state'=>$has(5), 'listVersion'=>(int)($row['lv'] ?? 0) === 1,
        'rateLimit'=>(int)($row['rl'] ?? 0) === 1, 'missing'=>$missing];
}
/** For "init": what the page may offer, and the setup line (administrators see it) when 042 has not been run. */
function ogm_features(): array {
    $s = ogm_schema();
    $calls = $s['calls'];
    $callsWhy = '';
    if ($calls) {
        require_once __DIR__.'/calls.php';
        if (!ogc_config()['enabled']) { $calls = false; $callsWhy = 'Calls are switched off on this server (app/calls_config.php).'; }
    } else $callsWhy = 'Calls need the database update '.OGM_SCRIPT_042.'.';
    return ['calls'=>$calls, 'callsWhy'=>$callsWhy, 'attachments'=>$s['files'], 'presence'=>$s['presence'],
        'setup'=>$s['missing'] ? 'The Chats database update ('.OGM_SCRIPT_042.') has not been run: '.implode(', ', array_slice($s['missing'], 0, 4)).(count($s['missing']) > 4 ? ', …' : '').' missing. Until then: no calls, no attachments and no Online / Offline list. '.OGM_SETUP_042 : ''];
}
function ogm_me(array $user): array { return ['id'=>(int)$user['id'], 'name'=>(string)$user['full_name']]; }

/* ======================================================================= input helpers */

/** A positive int id from a request value (int or digits), 0 otherwise. */
function ogm_int(mixed $v): int {
    if (is_int($v)) return $v > 0 ? $v : 0;
    if (is_string($v) && preg_match('/^[1-9][0-9]{0,9}$/D', $v) && (int)$v <= 2147483647) return (int)$v;
    return 0;
}
/** A list of positive int ids (anything else is left out), at most $max. */
function ogm_ids(mixed $v, int $max): array {
    if (!is_array($v)) return [];
    $out = [];
    foreach ($v as $x) { $i = ogm_int($x); if ($i > 0) $out[$i] = $i; if (count($out) > $max) break; }
    return array_values($out);
}
/** Message text: kept as written (only trailing spaces and Windows line ends are tidied). */
function ogm_body(mixed $text): string {
    if (!is_string($text)) og_fail('Write a message.', 422);
    $text = rtrim(str_replace("\r\n", "\n", $text));
    if (trim($text) === '') og_fail('Write a message.', 422);
    if (!mb_check_encoding($text, 'UTF-8') || mb_strlen($text) > OGM_MAX || ogm_units($text) > OGM_MAX) og_fail('A message can be up to '.number_format(OGM_MAX).' characters (some emoji count as two).', 422);
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', $text)) og_fail('The message has characters that cannot be sent.', 422);
    return $text;
}
/** Length as SQL Server counts nvarchar (UTF-16 code units: an emoji outside the basic plane takes two). */
function ogm_units(string $s): int { return intdiv(strlen((string)mb_convert_encoding($s, 'UTF-16LE', 'UTF-8')), 2); }
/** A group name (up to 120 characters as nvarchar(120) counts them). */
function ogm_title(array $d, bool $required): string {
    $t = og_text($d, 'title', 120, $required);
    if (ogm_units($t) > 120) og_fail('A group name can be up to 120 characters (some emoji count as two).', 422);
    return $t;
}
function ogm_name(array $r): string { return trim((string)($r['full_name'] ?? '')) ?: (string)($r['username'] ?? 'Someone'); }
function ogm_flat(?string $text, int $max): string { return mb_substr(preg_replace('/\s+/u', ' ', (string)$text) ?? '', 0, $max); }
function ogm_at(mixed $v): ?string { return $v === null ? null : substr((string)$v, 0, 19); }
/** Cuts text to fit an nvarchar(n) column (counted in UTF-16 units), with … when cut. */
function ogm_fit(string $text, int $units): string {
    if (ogm_units($text) <= $units) return $text;
    $out = mb_substr($text, 0, $units - 1);
    while ($out !== '' && ogm_units($out) > $units - 1) $out = mb_substr($out, 0, -1);
    return rtrim($out).'…';
}

/* ======================================================================= people */

/** Who may use Chats: active, allowed to sign in, and the Chats module not turned off (app/access.php). */
const OGM_USER_OK = "u.status=N'active' AND u.login_allowed=1";
function ogm_chats_users(array $ids): array { return $ids ? pgr_filter_module_users($ids, 'chats') : []; }
function ogm_user_ok(int $id): ?array {
    if ($id <= 0) return null;
    $u = og_one('SELECT u.id, u.username, u.full_name FROM dbo.og_users u WHERE u.id=? AND '.OGM_USER_OK, [$id]);
    return $u && ogm_chats_users([$id]) === [$id] ? $u : null;
}
/**
 * People (not me) for "New message", "New group", "Add people" and the Chats search: up to 30 matches from the directory's picker (app/people_dir.php, v4.5.0): people who have signed in, by their
 * account id (and they must pass the Chats filter), and people who never have but could, as "h:<HRMIS id>" — ogm_person_ids gives her an account when she is chosen. `office` is the directory's office
 * code ('' = none). Nothing that identifies a login leaves: no username, no e-mail. When HRMIS cannot be read the picker offers the signed-in accounts that have an HRMIS id; an account with no HRMIS id, or (while HRMIS can be read) whose HRMIS profile is missing or inactive, is no longer offered here (the People panel still lists it).
 */
function ogm_people(array $me, string $q): array {
    $mine = og_one('SELECT hrmis_id FROM dbo.og_users WHERE id=?', [$me['id']]);
    $found = dir_picker(['q'=>$q, 'limit'=>60, 'exclude_hrmis_id'=>trim((string)($mine['hrmis_id'] ?? ''))])['people'];
    $ok = array_flip(ogm_chats_users(array_values(array_filter(array_map(fn($p) => (int)$p['og_user_id'], $found)))));
    $out = [];
    foreach ($found as $p) {
        if ($p['account'] === 'active') { $id = (int)$p['og_user_id']; if ($id === $me['id'] || !isset($ok[$id])) continue; }
        elseif ($p['account'] === 'none' && $p['create_ok']) $id = 'h:'.$p['hrmis_id'];
        else continue;
        $out[] = ['id'=>$id, 'name'=>$p['full_name'] !== '' ? $p['full_name'] : 'Someone', 'position'=>$p['position'], 'department'=>$p['department'], 'office'=>$p['office_ab']];
        if (count($out) >= 30) break;
    }
    return $out;
}
/**
 * Like ogm_ids, for the ids a picker hands back: an account id, or "h:<HRMIS id>" for a person who has never signed in. Each h: id becomes the id of her account, made now when she has none
 * (dir_ensure_account: it refuses with 422 / 409 / 503 when she cannot be given one); $by is the person who chose her, for the audit row. Order and de-duplication are those of ogm_ids, counted
 * by person: an h: id is the same person whatever its case and spaces (the first spelling is the one looked up), so no list makes more than $max look-ups of HRMIS. A list of more than $max people is cut
 * at $max + 1 entries, as ogm_ids cuts it, for the caller to refuse; nobody is looked up then, so a request refused as too long makes no account, and an h: person is 0 in it. Otherwise it opens
 * a transaction for each account it makes: never call it inside og_tx. (An account made stays when the caller then refuses the request for another person: it is what her first sign-in would make.)
 */
function ogm_person_ids(mixed $v, int $max, ?int $by = null): array {
    if (!is_array($v)) return [];
    $want = [];   // the people named, each once, in order: an account id (int key) or the HRMIS id to look up ('h:' + lower case trimmed id as key, the first spelling as value)
    foreach ($v as $x) {
        if (is_string($x) && str_starts_with($x, 'h:')) $want['h:'.mb_strtolower(trim(substr($x, 2)))] ??= substr($x, 2);
        elseif (($i = ogm_int($x)) > 0) $want[$i] ??= $i;
        if (count($want) > $max) break;
    }
    if (count($want) > $max) return array_map(fn($w) => is_int($w) ? $w : 0, array_values($want));
    $out = [];
    foreach ($want as $w) { $i = is_int($w) ? $w : dir_ensure_account($w, $by); if ($i > 0) $out[$i] = $i; }   // two entries can be one account (her id and her h: id)
    return array_values($out);
}
/** The people panel (Chats) and the Directory: everyone who can use Chats, with their online state. Never a time. */
function ogm_people_status(array $me): array {
    $rows = og_all('SELECT TOP ('.OGM_PEOPLE_MAX.') u.id, u.username, u.full_name, u.position, u.department FROM dbo.og_users u WHERE '.OGM_USER_OK.' ORDER BY u.full_name, u.id');
    $ok = array_flip(ogm_chats_users(array_map(fn($r) => (int)$r['id'], $rows)));
    $on = ogm_online($me, array_keys($ok));
    $people = [];
    foreach ($rows as $r) {
        $id = (int)$r['id'];
        if (!isset($ok[$id])) continue;
        $people[] = ['id'=>$id, 'name'=>ogm_name($r), 'position'=>(string)($r['position'] ?? ''), 'department'=>(string)($r['department'] ?? ''), 'me'=>$id === $me['id'], 'online'=>$id === $me['id'] ? ogm_presence_show($me) : isset($on[$id])];
    }
    return ['people'=>$people, 'available'=>ogm_schema()['presence'], 'hidden'=>!ogm_presence_show($me), 'photos'=>(object)ogp_versions()];
}

/* ======================================================================= membership */

/** The person's CURRENT membership — the only door to a conversation (404 otherwise, for everyone, administrators included). */
function ogm_member(array $me, int $cid): array {
    if ($cid <= 0) og_fail('Conversation not found.', 404);
    $m = og_one('SELECT m.ConversationId, m.UserId, m.RoleName, m.LastReadId, m.DeliveredId, m.IsMuted, m.IsPinned, c.Kind, c.Title, c.CreatedBy
        FROM dbo.OGM_Members m JOIN dbo.OGM_Conversations c ON c.Id=m.ConversationId WHERE m.ConversationId=? AND m.UserId=? AND m.LeftAt IS NULL', [$cid, $me['id']]);
    if (!$m) og_fail('Conversation not found.', 404);
    return $m;
}
function ogm_members(int $cid): array {
    $rows = og_all('SELECT m.UserId, m.RoleName, m.LastReadId, m.DeliveredId, u.full_name, u.username, u.position, u.status, u.login_allowed FROM dbo.OGM_Members m LEFT JOIN dbo.og_users u ON u.id=m.UserId
        WHERE m.ConversationId=? AND m.LeftAt IS NULL ORDER BY u.full_name, m.UserId', [$cid]);
    $ok = array_flip(ogm_chats_users(array_map(fn($r) => (int)$r['UserId'], $rows)));
    return array_map(fn($r) => ['id'=>(int)$r['UserId'], 'name'=>ogm_name($r), 'position'=>(string)($r['position'] ?? ''), 'admin'=>$r['RoleName'] === 'admin',
            'lastRead'=>(int)$r['LastReadId'], 'delivered'=>max((int)$r['DeliveredId'], (int)$r['LastReadId']),
            'active'=>($r['status'] ?? '') === 'active' && (int)($r['login_allowed'] ?? 0) === 1 && isset($ok[(int)$r['UserId']])], $rows);
}
/** A direct chat can be written to only while the other person can use Chats. */
function ogm_can_write(array $me, array $member): void {
    if ($member['Kind'] !== 'direct') return;
    $o = og_one('SELECT TOP (1) o.UserId FROM dbo.OGM_Members o WHERE o.ConversationId=? AND o.UserId<>?', [(int)$member['ConversationId'], $me['id']]);
    if (!$o || !ogm_user_ok((int)$o['UserId'])) og_fail('This person cannot use Chats right now (the account is inactive, or Chats is turned off for it). Messages cannot be sent to them.', 409);
}
/** The other person of a direct conversation (0 for a group). */
function ogm_other_id(array $me, int $cid): int {
    return (int)(og_one('SELECT TOP (1) UserId FROM dbo.OGM_Members WHERE ConversationId=? AND UserId<>?', [$cid, $me['id']])['UserId'] ?? 0);
}

/* ======================================================================= conversations */

function ogm_title_sql(): string {
    return "CASE WHEN c.Kind=N'group' THEN c.Title ELSE (SELECT TOP (1) u.full_name FROM dbo.OGM_Members o JOIN dbo.og_users u ON u.id=o.UserId WHERE o.ConversationId=c.Id AND o.UserId<>m.UserId) END";
}
/** My conversations (up to 200), pinned first, then the newest. $q searches titles and message text. */
function ogm_conversations(array $me, string $q = ''): array {
    $w = ''; $p = [$me['id']];
    if ($q !== '') { $w = ' AND ('.ogm_title_sql()." LIKE ? OR EXISTS (SELECT 1 FROM dbo.OGM_Messages s WHERE s.ConversationId=c.Id AND s.DeletedAt IS NULL AND s.Kind=N'text' AND s.Body LIKE ?))"; array_push($p, og_like($q), og_like($q)); }
    $s = ogm_schema(); $calls = $s['calls']; $files = $s['files'];
    $rows = og_all('SELECT TOP (200) c.Id, c.Kind, '.ogm_title_sql()." AS Title, c.LastMessageAt, m.IsMuted, m.IsPinned, m.LastReadId,
            lm.Body AS LastBody, lm.SenderId AS LastSender, lm.DeletedAt AS LastDeleted, lm.Kind AS LastKind, su.full_name AS LastSenderName,"
            .($calls ? ' lk.Kind AS LastCallKind, lk.Upgraded AS LastCallUp, lk.EndReason AS LastCallReason, lk.CallerId AS LastCallBy,
            CASE WHEN lk.ConnectedAt IS NULL THEN 0 ELSE DATEDIFF(second, lk.ConnectedAt, lk.EndedAt) END AS LastCallSecs,' : '')
            .($files ? ' (SELECT COUNT(*) FROM dbo.OGM_Files f WHERE f.MessageId=lm.Id) AS LastFiles, (SELECT TOP (1) f.Mime FROM dbo.OGM_Files f WHERE f.MessageId=lm.Id ORDER BY f.Id) AS LastFileMime,' : '')."
            (SELECT COUNT(*) FROM dbo.OGM_Messages x WHERE x.ConversationId=c.Id AND x.Id>m.LastReadId AND x.SenderId<>m.UserId AND x.DeletedAt IS NULL) AS Unread,
            (SELECT COUNT(*) FROM dbo.OGM_Members k WHERE k.ConversationId=c.Id AND k.LeftAt IS NULL) AS Members,
            (SELECT TOP (1) o.UserId FROM dbo.OGM_Members o WHERE o.ConversationId=c.Id AND o.UserId<>m.UserId) AS OtherId
        FROM dbo.OGM_Members m JOIN dbo.OGM_Conversations c ON c.Id=m.ConversationId
        LEFT JOIN dbo.OGM_Messages lm ON lm.Id=c.LastMessageId LEFT JOIN dbo.og_users su ON su.id=lm.SenderId".($calls ? ' LEFT JOIN dbo.OGM_Calls lk ON lk.Id=lm.CallId' : '')."
        WHERE m.UserId=? AND m.LeftAt IS NULL AND (c.LastMessageId IS NOT NULL OR c.Kind=N'group')$w
        ORDER BY m.IsPinned DESC, COALESCE(c.LastMessageAt, c.CreatedAt) DESC, c.Id DESC", $p);
    $on = ogm_online($me, array_map(fn($r) => $r['Kind'] === 'direct' ? (int)$r['OtherId'] : 0, $rows));
    return array_map(fn($r) => ['id'=>(int)$r['Id'], 'online'=>$r['Kind'] === 'direct' && isset($on[(int)$r['OtherId']]), 'kind'=>(string)$r['Kind'], 'title'=>(string)$r['Title'], 'at'=>ogm_at($r['LastMessageAt']),
        'muted'=>(int)$r['IsMuted'] === 1, 'pinned'=>(int)$r['IsPinned'] === 1, 'unread'=>(int)$r['Unread'], 'members'=>(int)$r['Members'], 'otherId'=>(int)$r['OtherId'],
        'last'=>$r['LastBody'] === null ? '' : ($r['LastKind'] === 'buzz' ? '🔔 Buzz' : ($r['LastDeleted'] !== null ? 'Message removed'
            : (($r['LastCallReason'] ?? null) !== null ? ogm_call_text((string)$r['LastCallKind'], $r['LastCallKind'] === 'video' || (int)$r['LastCallUp'] === 1, (string)$r['LastCallReason'], (int)$r['LastCallSecs'], (int)$r['LastCallBy'] === $me['id'])
            : ogm_preview((string)$r['LastBody'], (int)($r['LastFiles'] ?? 0), (string)($r['LastFileMime'] ?? ''), 120)))),
        'lastMine'=>(int)$r['LastSender'] === $me['id'], 'lastSender'=>(string)($r['LastSenderName'] ?? ''), 'lastSystem'=>$r['LastKind'] === 'system'], $rows);
}
/** The one-line preview of a message: its text, or what was attached when it has no text. */
function ogm_preview(string $body, int $files, string $mime, int $max): string {
    if (trim($body) !== '' || $files <= 0) return ogm_flat($body, $max);
    if ($files > 1) return '📎 '.$files.' files';
    return str_starts_with($mime, 'image/') ? '📷 Photo' : '📎 Attachment';
}
/** A call-history entry as one person reads it (the list preview; the browser builds the same words from the call). */
function ogm_call_text(string $kind, bool $video, string $reason, int $secs, bool $mine): string {
    $what = $video ? 'video call' : 'voice call';
    $dur = intdiv($secs, 60).':'.str_pad((string)($secs % 60), 2, '0', STR_PAD_LEFT);
    return match ($reason) {
        'completed' => ucfirst($what).' · '.$dur,
        'lost' => ucfirst($what).' · '.$dur.' · connection lost',
        'missed' => $mine ? 'No answer · '.$what : 'Missed '.$what,
        'cancelled' => $mine ? 'Cancelled '.$what : 'Missed '.$what,
        'busy' => $mine ? 'Busy · '.$what : 'Missed '.$what,
        'declined' => $mine ? ucfirst($what).' declined' : 'You declined a '.$what,
        default => ucfirst($what).' failed',
    };
}
/** The badge: conversations (not muted) with a message from someone else that I have not read. */
function ogm_unread_total(array $me): int {
    return (int)(og_one("SELECT COUNT(*) AS n FROM dbo.OGM_Members m WHERE m.UserId=? AND m.LeftAt IS NULL AND m.IsMuted=0
        AND EXISTS (SELECT 1 FROM dbo.OGM_Messages x WHERE x.ConversationId=m.ConversationId AND x.Id>m.LastReadId AND x.SenderId<>m.UserId AND x.DeletedAt IS NULL)", [$me['id']])['n'] ?? 0);
}
/** v3.73: "Delivered" = the person's PGR-WORKSPACE page (or app) has received the newest message of each of their chats. Called whenever their page polls. */
function ogm_delivered(array $me): void {
    og_exec('UPDATE dbo.OGM_Members SET DeliveredId=(SELECT c.LastMessageId FROM dbo.OGM_Conversations c WHERE c.Id=OGM_Members.ConversationId)
        WHERE UserId=? AND LeftAt IS NULL AND DeliveredId<COALESCE((SELECT c.LastMessageId FROM dbo.OGM_Conversations c WHERE c.Id=OGM_Members.ConversationId),0)', [$me['id']]);
}
/** The 1-to-1 conversation with someone (made on first use; one per pair, also when both click at the same moment). */
function ogm_direct(array $me, int $otherId): array {
    if ($otherId === $me['id']) og_fail('Choose someone else.', 422);
    if (!ogm_user_ok($otherId)) og_fail('That person cannot use Chats right now.', 404);
    $key = min($me['id'], $otherId).':'.max($me['id'], $otherId);
    $find = fn() => og_one('SELECT Id FROM dbo.OGM_Conversations WHERE DirectKey=?', [$key]);
    if (!($c = $find())) {
        try {
            og_tx(function () use ($me, $otherId, $key) {
                if (og_one('SELECT Id FROM dbo.OGM_Conversations WITH (UPDLOCK, HOLDLOCK) WHERE DirectKey=?', [$key])) return;
                $id = (int)og_one("INSERT dbo.OGM_Conversations(Kind,DirectKey,CreatedBy) OUTPUT INSERTED.Id AS id VALUES(N'direct',?,?)", [$key, $me['id']])['id'];
                og_exec('INSERT dbo.OGM_Members(ConversationId,UserId) VALUES(?,?),(?,?)', [$id, $me['id'], $id, $otherId]);
            });
        } catch (Throwable $e) { if (!$find()) throw $e; }   // the unique index refused a second copy made at the same moment
        $c = $find();
        if (!$c) og_fail('The chat could not be opened. Try again.', 409);
    }
    og_exec('UPDATE dbo.OGM_Members SET LeftAt=NULL WHERE ConversationId=? AND UserId IN (?,?) AND LeftAt IS NOT NULL', [(int)$c['Id'], $me['id'], $otherId]);
    return ['id'=>(int)$c['Id']];
}
function ogm_group_create(array $me, string $title, array $ids): array {
    $ids = array_values(array_filter($ids, fn($x) => $x !== $me['id']));
    if (count($ids) < 2) og_fail('Choose at least two people (for one person, open a normal chat).', 422);
    if (count($ids) + 1 > OGM_GROUP_MAX) og_fail('A group can have up to '.OGM_GROUP_MAX.' people.', 422);
    $ok = [];
    foreach ($ids as $uid) { $u = ogm_user_ok($uid); if (!$u) og_fail('Only people who can use Chats can be added. Remove the person who cannot and try again.', 422); $ok[] = $u; }
    if ($title === '') $title = ogm_auto_title($me, $ok);   // name optional: "Ana, Ben, Carla +2"
    return og_tx(function () use ($me, $title, $ok) {
        $id = (int)og_one("INSERT dbo.OGM_Conversations(Kind,Title,CreatedBy) OUTPUT INSERTED.Id AS id VALUES(N'group',?,?)", [$title, $me['id']])['id'];
        og_exec("INSERT dbo.OGM_Members(ConversationId,UserId,RoleName) VALUES(?,?,N'admin')", [$id, $me['id']]);
        foreach ($ok as $u) og_exec('INSERT dbo.OGM_Members(ConversationId,UserId) VALUES(?,?)', [$id, (int)$u['id']]);
        ogm_system($id, $me, $me['name'].' created the group “'.$title.'”.');
        return ['id'=>$id, 'added'=>count($ok)];
    });
}
/** A group with no name is called after its people: "Ana, Ben, Carla +2" (first names, the creator first). */
function ogm_auto_title(array $me, array $users): string {
    $first = fn(string $n) => explode(' ', trim($n))[0] ?: $n;
    $names = array_merge([$first($me['name'])], array_map(fn($u) => $first(ogm_name($u)), $users));
    $t = implode(', ', array_slice($names, 0, 3)).(count($names) > 3 ? ' +'.(count($names) - 3) : '');
    return mb_substr($t, 0, 120) ?: 'Group';
}
/** Rename / add / remove / make admin / leave (groups). Admin-only except leave. */
function ogm_group_change(array $me, int $cid, string $what, array $d): array {
    $m = ogm_member($me, $cid);
    if ($m['Kind'] !== 'group') og_fail('Only group chats can be changed.', 409);
    $admin = $m['RoleName'] === 'admin';
    $name = fn(int $uid) => ogm_name(og_one('SELECT full_name, username FROM dbo.og_users WHERE id=?', [$uid]) ?? []);
    $current = fn(int $uid) => (bool)og_one('SELECT 1 AS x FROM dbo.OGM_Members WHERE ConversationId=? AND UserId=? AND LeftAt IS NULL', [$cid, $uid]);
    switch ($what) {
        case 'rename':
            if (!$admin) og_fail('Only group admins can rename it.', 403);
            $t = ogm_title($d, true);
            og_tx(function () use ($cid, $me, $t) {
                og_exec('UPDATE dbo.OGM_Conversations SET Title=?'.ogm_bump_sql().' WHERE Id=?', [$t, $cid]);
                ogm_system($cid, $me, $me['name'].' renamed the group “'.$t.'”.');
            });
            break;
        case 'add':
            if (!$admin) og_fail('Only group admins can add people.', 403);
            $want = ogm_person_ids($d['ids'] ?? [], OGM_ADD_MAX, $me['id']);   // v4.5.0: before the transaction below (an account is made in a transaction of its own)
            if (count($want) > OGM_ADD_MAX) og_fail('Add up to '.OGM_ADD_MAX.' people at a time.', 422);
            if (!$want) og_fail('Choose people to add.', 422);
            foreach ($want as $uid) if (!ogm_user_ok($uid)) og_fail('Only people who can use Chats can be added to a group.', 422);
            og_tx(function () use ($cid, $me, $want, $name) {
                og_applock('ogm-group:'.$cid);
                $now = array_map('intval', array_column(og_all('SELECT UserId FROM dbo.OGM_Members WHERE ConversationId=? AND LeftAt IS NULL', [$cid]), 'UserId'));
                $add = array_values(array_diff($want, $now));
                if (!$add) og_fail('They are already in this group.', 422);
                if (count($now) + count($add) > OGM_GROUP_MAX) og_fail('A group can have up to '.OGM_GROUP_MAX.' people (it has '.count($now).').', 422);
                foreach ($add as $uid) {
                    if (og_one('SELECT 1 AS x FROM dbo.OGM_Members WHERE ConversationId=? AND UserId=?', [$cid, $uid]))
                        og_exec("UPDATE dbo.OGM_Members SET LeftAt=NULL, JoinedAt=SYSUTCDATETIME(), RoleName=N'member' WHERE ConversationId=? AND UserId=?", [$cid, $uid]);
                    else og_exec('INSERT dbo.OGM_Members(ConversationId,UserId) VALUES(?,?)', [$cid, $uid]);
                    ogm_system($cid, $me, $me['name'].' added '.$name($uid).'.');
                }
            });
            break;
        case 'remove':
            $uid = ogm_int($d['userId'] ?? 0);
            if (!$admin || $uid === $me['id']) og_fail('Only group admins can remove people (use Leave to leave).', 403);
            if (!$current($uid)) og_fail('That person is not in this group.', 404);
            og_tx(function () use ($cid, $me, $uid, $name) {
                og_exec('UPDATE dbo.OGM_Members SET LeftAt=SYSUTCDATETIME(), TypingUntil=NULL WHERE ConversationId=? AND UserId=? AND LeftAt IS NULL', [$cid, $uid]);
                ogm_system($cid, $me, $me['name'].' removed '.$name($uid).'.');
            });
            break;
        case 'admin':
            $uid = ogm_int($d['userId'] ?? 0);
            if (!$admin) og_fail('Only group admins can do that.', 403);
            if (!$current($uid)) og_fail('That person is not in this group.', 404);
            og_tx(function () use ($cid, $me, $uid, $name) {
                og_exec("UPDATE dbo.OGM_Members SET RoleName=N'admin' WHERE ConversationId=? AND UserId=? AND LeftAt IS NULL", [$cid, $uid]);
                ogm_system($cid, $me, $me['name'].' made '.$name($uid).' an admin.');
            });
            break;
        case 'leave':
            og_tx(function () use ($cid, $me, $admin) {
                og_applock('ogm-group:'.$cid);
                og_exec('UPDATE dbo.OGM_Members SET LeftAt=SYSUTCDATETIME(), TypingUntil=NULL WHERE ConversationId=? AND UserId=?', [$cid, $me['id']]);
                ogm_system($cid, $me, $me['name'].' left the group.');
                if ($admin && !og_one("SELECT TOP (1) 1 AS x FROM dbo.OGM_Members WHERE ConversationId=? AND LeftAt IS NULL AND RoleName=N'admin'", [$cid])) {   // never leave a group without an admin
                    $next = og_one('SELECT TOP (1) UserId FROM dbo.OGM_Members WHERE ConversationId=? AND LeftAt IS NULL ORDER BY JoinedAt, UserId', [$cid]);
                    if ($next) og_exec("UPDATE dbo.OGM_Members SET RoleName=N'admin' WHERE ConversationId=? AND UserId=?", [$cid, (int)$next['UserId']]);
                }
            });
            return ['left'=>true];
        default: og_fail('Unknown change.', 400);
    }
    return ogm_info($me, $cid);
}
function ogm_info(array $me, int $cid): array {
    $m = ogm_member($me, $cid);
    $members = ogm_members($cid);
    $other = array_values(array_filter($members, fn($x) => $x['id'] !== $me['id']))[0] ?? null;
    if ($m['Kind'] === 'direct' && !$other) {   // the other person's row is missing from the list (an account removed)
        $oid = ogm_other_id($me, $cid);
        $other = $oid > 0 ? ['id'=>$oid, 'name'=>'Former PGR-WORKSPACE user', 'active'=>false] : null;
    }
    $title = $m['Kind'] === 'group' ? (string)$m['Title'] : (string)($other['name'] ?? 'Chat');
    $oid = $m['Kind'] === 'direct' ? (int)($other['id'] ?? 0) : 0;
    return ['id'=>$cid, 'online'=>$oid > 0 && isset(ogm_online($me, [$oid])[$oid]), 'kind'=>(string)$m['Kind'], 'title'=>$title, 'members'=>$members, 'otherId'=>$oid,
        'admin'=>$m['RoleName'] === 'admin', 'muted'=>(int)$m['IsMuted'] === 1, 'pinned'=>(int)$m['IsPinned'] === 1,
        'blocked'=>$m['Kind'] === 'direct' && !($other['active'] ?? false)];
}
function ogm_flag(array $me, int $cid, string $flag, bool $on): array {
    ogm_member($me, $cid);
    $col = match ($flag) { 'mute' => 'IsMuted', 'pin' => 'IsPinned', default => og_fail('Unknown setting.', 400) };
    og_exec("UPDATE dbo.OGM_Members SET $col=? WHERE ConversationId=? AND UserId=? AND LeftAt IS NULL", [$on ? 1 : 0, $cid, $me['id']]);
    return ogm_info($me, $cid);
}

/* ======================================================================= messages */

/* Fresh = still inside the edit/unsend window, decided by SQL Server's clock. A call-history entry (a 'system' message
   with CallId) carries its call: voice/video, who called, outcome, start time and duration. */
function ogm_msg_sql(): string {
    $calls = ogm_schema()['calls'];
    return 'SELECT m.Id, m.ConversationId, m.SenderId, m.Body, m.Kind, m.ReplyToId, m.CreatedAt, m.EditedAt, m.DeletedAt, u.full_name AS SenderName, u.username AS SenderLogin,
        r.Body AS ReplyBody, r.DeletedAt AS ReplyDeleted, ru.full_name AS ReplyName,
        CASE WHEN m.CreatedAt > DATEADD(minute, -'.OGM_EDIT_MINUTES.', SYSUTCDATETIME()) THEN 1 ELSE 0 END AS Fresh'
        .($calls ? ', m.CallId, k.Kind AS CallKind, k.Upgraded AS CallUpgraded, k.CallerId AS CallBy, k.EndReason AS CallReason, k.CreatedAt AS CallStarted,
        CASE WHEN k.ConnectedAt IS NULL THEN 0 ELSE DATEDIFF(second, k.ConnectedAt, k.EndedAt) END AS CallSecs' : '').'
    FROM dbo.OGM_Messages m LEFT JOIN dbo.og_users u ON u.id=m.SenderId LEFT JOIN dbo.OGM_Messages r ON r.Id=m.ReplyToId LEFT JOIN dbo.og_users ru ON ru.id=r.SenderId'
        .($calls ? ' LEFT JOIN dbo.OGM_Calls k ON k.Id=m.CallId' : '');
}
function ogm_msg_row(array $r, int $meId): array {
    $deleted = $r['DeletedAt'] !== null;
    $call = !empty($r['CallId']) && ($r['CallReason'] ?? null) !== null ? ['id'=>(int)$r['CallId'], 'kind'=>(string)$r['CallKind'], 'video'=>$r['CallKind'] === 'video' || (int)$r['CallUpgraded'] === 1,
        'by'=>(int)$r['CallBy'], 'mine'=>(int)$r['CallBy'] === $meId, 'reason'=>(string)$r['CallReason'], 'seconds'=>max(0, (int)$r['CallSecs']), 'started'=>ogm_at($r['CallStarted'])] : null;
    return ['id'=>(int)$r['Id'], 'from'=>(int)$r['SenderId'], 'name'=>ogm_name(['full_name'=>$r['SenderName'] ?? '', 'username'=>$r['SenderLogin'] ?? 'Someone']), 'mine'=>(int)$r['SenderId'] === $meId,
        'kind'=>(string)$r['Kind'], 'text'=>$deleted ? '' : (string)$r['Body'], 'deleted'=>$deleted, 'edited'=>$r['EditedAt'] !== null && !$deleted, 'at'=>ogm_at($r['CreatedAt']),
        'reply'=>$r['ReplyToId'] ? ['id'=>(int)$r['ReplyToId'], 'name'=>(string)($r['ReplyName'] ?? ''), 'text'=>$r['ReplyDeleted'] !== null ? 'Message removed' : ogm_flat((string)$r['ReplyBody'], 80)] : null,
        'reactions'=>[], 'files'=>[], 'canChange'=>!$deleted && (int)$r['SenderId'] === $meId && $r['Kind'] === 'text' && (int)$r['Fresh'] === 1, 'call'=>$call];
}
/** Reactions and attachments of a list of message rows (two queries for the whole list). */
function ogm_with_extras(array $msgs, int $meId): array {
    if (!$msgs) return [];
    $ids = array_column($msgs, 'id');
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $by = [];
    foreach (og_all('SELECT r.MessageId, r.Emoji, r.UserId, u.full_name, u.username FROM dbo.OGM_Reactions r LEFT JOIN dbo.og_users u ON u.id=r.UserId WHERE r.MessageId IN ('.$marks.') ORDER BY r.CreatedAt, r.UserId', $ids) as $r) {
        $k = (int)$r['MessageId']; $e = (string)$r['Emoji'];
        $by[$k][$e] ??= ['emoji'=>$e, 'n'=>0, 'mine'=>false, 'who'=>[]];
        $by[$k][$e]['n']++; $by[$k][$e]['who'][] = ogm_name($r); if ((int)$r['UserId'] === $meId) $by[$k][$e]['mine'] = true;
    }
    $files = [];
    if (ogm_schema()['files']) {
        foreach (og_all('SELECT Id, MessageId, FileName, Mime, SizeBytes, Width, Height, CASE WHEN Thumb IS NULL THEN 0 ELSE 1 END AS HasThumb FROM dbo.OGM_Files WHERE IsComplete=1 AND MessageId IN ('.$marks.') ORDER BY Id', $ids) as $f)
            $files[(int)$f['MessageId']][] = ogm_file_row($f);
    }
    foreach ($msgs as &$m) { $m['reactions'] = array_values($by[$m['id']] ?? []); $m['files'] = $m['deleted'] ? [] : ($files[$m['id']] ?? []); }
    return $msgs;
}
/** Opening a chat: the latest 50 messages (or 50 before a message), members with how far they have read, pins. */
function ogm_open(array $me, int $cid, int $before = 0): array {
    ogm_member($me, $cid);
    $rows = og_all(ogm_msg_sql().' WHERE m.ConversationId=?'.($before > 0 ? ' AND m.Id<?' : '').' ORDER BY m.Id DESC OFFSET 0 ROWS FETCH NEXT 50 ROWS ONLY', $before > 0 ? [$cid, $before] : [$cid]);
    $msgs = ogm_with_extras(array_map(fn($r) => ogm_msg_row($r, $me['id']), array_reverse($rows)), $me['id']);
    return ['info'=>ogm_info($me, $cid), 'messages'=>$msgs, 'more'=>count($rows) === 50, 'now'=>ogm_now(), 'reactions'=>OGM_REACTIONS, 'pins'=>ogm_pins($me, $cid)];
}
/** SQL Server's own UTC clock (ChangedAt is written by it), so a web server clock that runs early or late never hides a change. */
function ogm_now(): string { return (string)(og_one('SELECT CONVERT(varchar(19), SYSUTCDATETIME(), 120) AS n')['n'] ?? gmdate('Y-m-d H:i:s')); }
/** One open conversation: new messages after $after, messages changed since $since (edits, unsends, reactions), typing, read / delivered positions, pins. */
function ogm_sync(array $me, int $cid, int $after, string $since, ?string $now = null): array {
    $mem = ogm_member($me, $cid);
    $now ??= ogm_now();   // read BEFORE the queries: anything changed while they run is caught by the next call
    if (!preg_match('/^\d{4}-\d{2}-\d{2}[ T]\d{2}:\d{2}:\d{2}$/D', $since)) $since = gmdate('Y-m-d H:i:s', (int)strtotime($now.' UTC') - 10);
    $new = og_all(ogm_msg_sql().' WHERE m.ConversationId=? AND m.Id>? ORDER BY m.Id OFFSET 0 ROWS FETCH NEXT 200 ROWS ONLY', [$cid, $after]);
    $chg = og_all(ogm_msg_sql().' WHERE m.ConversationId=? AND m.Id<=? AND m.ChangedAt>=DATEADD(second,-2,CAST(? AS datetime2)) ORDER BY m.Id OFFSET 0 ROWS FETCH NEXT 200 ROWS ONLY', [$cid, $after, str_replace(' ', 'T', $since)]);
    $typing = array_map('ogm_name', og_all('SELECT u.full_name, u.username FROM dbo.OGM_Members t JOIN dbo.og_users u ON u.id=t.UserId WHERE t.ConversationId=? AND t.UserId<>? AND t.LeftAt IS NULL AND t.TypingUntil>SYSUTCDATETIME()', [$cid, $me['id']]));
    $seen = array_map(fn($r) => ['id'=>(int)$r['UserId'], 'lastRead'=>(int)$r['LastReadId'], 'delivered'=>max((int)$r['DeliveredId'], (int)$r['LastReadId'])], og_all('SELECT UserId, LastReadId, DeliveredId FROM dbo.OGM_Members WHERE ConversationId=? AND LeftAt IS NULL', [$cid]));
    $online = null;
    if ($mem['Kind'] === 'direct') { $oid = ogm_other_id($me, $cid); $online = $oid > 0 && isset(ogm_online($me, [$oid])[$oid]); }
    return ['messages'=>ogm_with_extras(array_map(fn($r) => ogm_msg_row($r, $me['id']), $new), $me['id']),
        'changed'=>ogm_with_extras(array_map(fn($r) => ogm_msg_row($r, $me['id']), $chg), $me['id']), 'typing'=>$typing, 'seen'=>$seen, 'pins'=>ogm_pins($me, $cid), 'online'=>$online, 'now'=>$now];
}
/** "c" of poll / sync_many: a JSON list [{id, after, since}, …] (up to OGM_SYNC_MANY are used). */
function ogm_poll_list(mixed $c): array {
    if ($c === null || $c === '') return [];
    if (!is_string($c) || strlen($c) > 4000) og_fail('Check the list of open chats.', 422);
    try { $v = json_decode($c, true, 4, JSON_THROW_ON_ERROR); } catch (JsonException) { og_fail('Check the list of open chats.', 422); }
    if (!is_array($v) || ($v !== [] && !array_is_list($v))) og_fail('Check the list of open chats.', 422);
    return array_values(array_filter($v, 'is_array'));
}
/**
 * THE one request of the page (window.wsChatPoll in assets/messenger.js): the unread badge, the newest buzz, every open
 * conversation (Chats page + chat boxes, up to 8), typing, and — when the page asks with lsig — the list of
 * conversations, only when it changed; with $online, the ids of the people who are online (people panel, Directory).
 *   $watch = the newest message id the page already knows; 'fresh' = conversations (not muted) whose newest message from
 *   someone else is newer than that and still unread (the chat boxes pop a bubble). 'top' = the new watermark.
 *   A conversation I am no longer in comes back as {gone:true}; any other problem is an error for the whole request.
 */
function ogm_poll(array $me, array $list, int $watch, ?string $lsig = null, bool $online = false): array {
    $now = ogm_now(); $out = [];
    foreach (array_slice($list, 0, OGM_SYNC_MANY) as $c) {
        $cid = ogm_int($c['id'] ?? 0); if ($cid <= 0 || isset($out[$cid])) continue;
        try { $out[$cid] = ogm_sync($me, $cid, ogm_int($c['after'] ?? 0), is_string($c['since'] ?? null) ? $c['since'] : '', $now); }
        catch (OgError $e) { if ($e->status !== 404) throw $e; $out[$cid] = ['gone'=>true]; }
    }
    $s = ogm_list_state($me);
    $top = $s['top'];
    $fresh = [];
    if ($watch > 0 && $top > $watch) {
        $files = ogm_schema()['files'];
        $fresh = array_map(fn($r) => ['id'=>(int)$r['Id'], 'message'=>(int)$r['LastMessageId'], 'kind'=>(string)$r['Kind'], 'from'=>ogm_name($r), 'title'=>(string)($r['Title'] ?? ''), 'buzz'=>$r['LastKind'] === 'buzz',
                'text'=>ogm_preview((string)$r['Body'], (int)($r['LastFiles'] ?? 0), (string)($r['LastFileMime'] ?? ''), 90)],
            og_all("SELECT TOP (10) c.Id, c.LastMessageId, c.Kind, c.Title, lm.Body, lm.Kind AS LastKind, su.full_name, su.username"
                .($files ? ', (SELECT COUNT(*) FROM dbo.OGM_Files f WHERE f.MessageId=lm.Id) AS LastFiles, (SELECT TOP (1) f.Mime FROM dbo.OGM_Files f WHERE f.MessageId=lm.Id ORDER BY f.Id) AS LastFileMime' : '')."
                FROM dbo.OGM_Members m JOIN dbo.OGM_Conversations c ON c.Id=m.ConversationId
                JOIN dbo.OGM_Messages lm ON lm.Id=c.LastMessageId JOIN dbo.og_users su ON su.id=lm.SenderId
                WHERE m.UserId=? AND m.LeftAt IS NULL AND m.IsMuted=0 AND c.LastMessageId>? AND c.LastMessageId>m.LastReadId
                  AND lm.SenderId<>? AND lm.Kind IN (N'text', N'buzz') AND lm.DeletedAt IS NULL ORDER BY c.LastMessageId DESC", [$me['id'], $watch, $me['id']]));
    }
    $unread = ogm_unread_total($me);
    $res = ['convs'=>(object)$out, 'fresh'=>$fresh, 'top'=>$top, 'unread'=>$unread, 'buzz'=>ogm_latest_buzz($me), 'now'=>$now];
    if ($lsig !== null) {
        $sig = $s['sig'].':'.$unread;
        if ($lsig !== $sig) $res['list'] = ['rows'=>ogm_conversations($me), 'sig'=>$sig, 'photos'=>(object)ogp_versions()];
    }
    if ($online) $res['online'] = ogm_online_ids($me);
    ogm_cleanup_files();
    return $res;
}
/**
 * What the conversation list depends on, in ONE cheap query: newest message of my chats (top), which chats (count and
 * id sum), how far I have read in each, mute / pin flags, and the sum of the conversations' ListVersion counters (042:
 * +1 on every new message, on an edit or unsend of the LAST message, on a rename and on every membership or role
 * change). The list is sent again only when this "signature" (plus the unread total) changes.
 */
function ogm_list_state(array $me): array {
    // "newest_id", not "top": TOP is a reserved word in T-SQL. The JSON key stays "top".
    $lv = ogm_schema()['listVersion'];
    $s = og_one('SELECT MAX(c.LastMessageId) AS newest_id, COUNT(*) AS n, SUM(CAST(m.LastReadId AS bigint)) AS r, SUM(CAST(m.IsMuted AS int) + 2 * CAST(m.IsPinned AS int)) AS f,
            SUM(CAST(c.Id AS bigint)) AS ids'.($lv ? ', SUM(CAST(c.ListVersion AS bigint)) AS v' : '').'
        FROM dbo.OGM_Members m JOIN dbo.OGM_Conversations c ON c.Id=m.ConversationId WHERE m.UserId=? AND m.LeftAt IS NULL', [$me['id']]) ?? [];
    $top = (int)($s['newest_id'] ?? 0);
    return ['top'=>$top, 'sig'=>implode(':', [$top, (int)($s['n'] ?? 0), (string)($s['r'] ?? '0'), (int)($s['f'] ?? 0), (string)($s['ids'] ?? '0'), (string)($s['v'] ?? '-')])];
}
/** SQL to add to an UPDATE of dbo.OGM_Conversations: the list signature moves (042; nothing before it). */
function ogm_bump_sql(): string { return ogm_schema()['listVersion'] ? ', ListVersion=ListVersion+1' : ''; }
/** An edit / unsend changes the conversation list only when it is the LAST message of the conversation. */
function ogm_bump_if_last(int $cid, int $mid): void {
    if (ogm_schema()['listVersion']) og_exec('UPDATE dbo.OGM_Conversations SET ListVersion=ListVersion+1 WHERE Id=? AND LastMessageId=?', [$cid, $mid]);
}
/** Sends a message (text, attachments, or both). A retry with the same client id returns the first message (never a duplicate). */
function ogm_send(array $me, int $cid, mixed $text, int $replyTo, mixed $clientId, array $mentions = [], array $files = []): array {
    $m = ogm_member($me, $cid);
    $files = array_values(array_unique(array_filter(array_map('ogm_int', $files))));
    if (count($files) > OGM_FILES_PER_MESSAGE) og_fail('Up to '.OGM_FILES_PER_MESSAGE.' files can be attached to one message.', 422);
    if ($files && !ogm_schema()['files']) og_fail('Attachments need the database update '.OGM_SCRIPT_042.'.', 503);
    $text = $files && (!is_string($text) || trim($text) === '') ? '' : ogm_body($text);
    $clientId = is_string($clientId) ? trim($clientId) : (is_int($clientId) ? (string)$clientId : '');
    if ($clientId !== '' && !preg_match('/^[A-Za-z0-9_-]{8,40}$/D', $clientId)) og_fail('This message could not be sent. Reload the page and try again.', 422);
    $clientId = $clientId === '' ? null : $clientId;
    if ($clientId !== null && ($dup = ogm_client_dup($me, $clientId))) return ogm_repeat($dup, $cid);
    ogm_can_write($me, $m);
    if ($replyTo > 0 && !og_one('SELECT 1 AS x FROM dbo.OGM_Messages WHERE Id=? AND ConversationId=?', [$replyTo, $cid])) $replyTo = 0;
    try {
        $id = og_tx(function () use ($me, $cid, $text, $replyTo, $clientId, $files) {
            $id = (int)og_one('INSERT dbo.OGM_Messages(ConversationId,SenderId,Body,ReplyToId,ClientId) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?)', [$cid, $me['id'], $text, $replyTo > 0 ? $replyTo : null, $clientId])['id'];
            if ($files) {   // only my own finished uploads of this chat that are not posted yet; all of them, or nothing
                $n = og_exec_n('UPDATE dbo.OGM_Files SET MessageId=? WHERE Id IN ('.implode(',', array_fill(0, count($files), '?')).') AND ConversationId=? AND UploaderId=? AND MessageId IS NULL AND IsComplete=1', array_merge([$id], $files, [$cid, $me['id']]));
                if ($n !== count($files)) og_fail('An attachment is missing. Attach the files again.', 409);
            }
            og_exec('UPDATE dbo.OGM_Conversations SET LastMessageId=?, LastMessageAt=SYSUTCDATETIME()'.ogm_bump_sql().' WHERE Id=?', [$id, $cid]);
            og_exec('UPDATE dbo.OGM_Members SET LastReadId=?, TypingUntil=NULL WHERE ConversationId=? AND UserId=?', [$id, $cid, $me['id']]);
            og_exec("UPDATE dbo.OGM_Members SET LeftAt=NULL WHERE ConversationId=? AND LeftAt IS NOT NULL AND EXISTS (SELECT 1 FROM dbo.OGM_Conversations c WHERE c.Id=? AND c.Kind=N'direct')", [$cid, $cid]);   // a direct chat reappears for both
            return $id;
        });
    } catch (Throwable $e) {
        // two copies of the same retry raced: the unique index (SenderId, ClientId) refused the second one
        if ($clientId !== null && ($dup = ogm_client_dup($me, $clientId))) return ogm_repeat($dup, $cid);
        throw $e;
    }
    $mentions = array_values(array_filter($mentions, fn($x) => $x !== $me['id']));
    if ($mentions) $mentions = array_map('intval', array_column(og_all('SELECT UserId FROM dbo.OGM_Members WHERE ConversationId=? AND LeftAt IS NULL AND UserId IN ('.implode(',', array_fill(0, count($mentions), '?')).')', array_merge([$cid], $mentions)), 'UserId'));
    ogm_notify($me, $cid, $m, $text !== '' ? $text : ogm_preview('', count($files), '', 90), $id, 'message', $mentions);
    return ['id'=>$id];
}
function ogm_client_dup(array $me, string $clientId): ?array { return og_one('SELECT TOP (1) Id, ConversationId FROM dbo.OGM_Messages WHERE SenderId=? AND ClientId=?', [$me['id'], $clientId]); }
function ogm_repeat(array $dup, int $cid): array {
    if ((int)$dup['ConversationId'] !== $cid) og_fail('This message was already sent in another chat. Reload the page and send it again.', 409);
    return ['id'=>(int)$dup['Id'], 'repeat'=>true];
}
/** Buzz: an attention signal to the other people in the chat (sound and shake on their open page; sound and vibration on their phones). */
function ogm_buzz(array $me, int $cid): array {
    $m = ogm_member($me, $cid);
    ogm_can_write($me, $m);
    $id = og_tx(function () use ($me, $cid) {
        og_applock('ogm-buzz:'.$cid.':'.$me['id']);   // two clicks at the same moment cannot both pass the limit
        if (og_one("SELECT TOP (1) 1 AS x FROM dbo.OGM_Messages WHERE ConversationId=? AND SenderId=? AND Kind=N'buzz' AND CreatedAt > DATEADD(second, -".OGM_BUZZ_SECONDS.', SYSUTCDATETIME())', [$cid, $me['id']]))
            og_fail('You just buzzed. Wait a few seconds before buzzing again.', 429);
        $id = (int)og_one("INSERT dbo.OGM_Messages(ConversationId,SenderId,Body,Kind) OUTPUT INSERTED.Id AS id VALUES(?,?,N'',N'buzz')", [$cid, $me['id']])['id'];
        og_exec('UPDATE dbo.OGM_Conversations SET LastMessageId=?, LastMessageAt=SYSUTCDATETIME()'.ogm_bump_sql().' WHERE Id=?', [$id, $cid]);
        og_exec('UPDATE dbo.OGM_Members SET LastReadId=? WHERE ConversationId=? AND UserId=?', [$id, $cid, $me['id']]);
        return $id;
    });
    ogm_notify($me, $cid, $m, '', $id, 'buzz');
    return ['id'=>$id];
}
/** The newest buzz sent to me in the last 2 minutes that I have not read (so an open page can ring at once). */
function ogm_latest_buzz(array $me): ?array {
    $r = og_one("SELECT TOP (1) m.Id, m.ConversationId, u.full_name, u.username, CASE WHEN c.Kind=N'group' THEN c.Title ELSE N'' END AS GroupTitle
        FROM dbo.OGM_Messages m JOIN dbo.OGM_Members k ON k.ConversationId=m.ConversationId AND k.UserId=? AND k.LeftAt IS NULL AND k.IsMuted=0
        JOIN dbo.OGM_Conversations c ON c.Id=m.ConversationId JOIN dbo.og_users u ON u.id=m.SenderId
        WHERE m.Kind=N'buzz' AND m.SenderId<>? AND m.Id>k.LastReadId AND m.CreatedAt>DATEADD(minute,-2,SYSUTCDATETIME()) ORDER BY m.Id DESC", [$me['id'], $me['id']]);
    return $r ? ['id'=>(int)$r['Id'], 'conversation'=>(int)$r['ConversationId'], 'from'=>ogm_name($r), 'group'=>(string)$r['GroupTitle']] : null;
}

/* ======================================================================= pinned messages */

/** Pinned messages of a conversation, newest pin first. */
function ogm_pins(array $me, int $cid): array {
    return array_map(fn($r) => ['id'=>(int)$r['MessageId'], 'name'=>ogm_name(['full_name'=>$r['SenderName'] ?? '', 'username'=>'Someone']), 'text'=>$r['DeletedAt'] !== null ? 'Message removed' : (ogm_flat((string)$r['Body'], 120) ?: '📎 Attachment'),
            'at'=>ogm_at($r['CreatedAt']), 'by'=>(string)($r['ByName'] ?? ''), 'byId'=>(int)$r['PinnedBy'], 'pinnedAt'=>ogm_at($r['PinnedAt'])],
        og_all('SELECT TOP ('.OGM_PIN_MAX.') p.MessageId, p.PinnedBy, p.PinnedAt, m.Body, m.DeletedAt, m.CreatedAt, u.full_name AS SenderName, b.full_name AS ByName
            FROM dbo.OGM_Pins p JOIN dbo.OGM_Messages m ON m.Id=p.MessageId LEFT JOIN dbo.og_users u ON u.id=m.SenderId LEFT JOIN dbo.og_users b ON b.id=p.PinnedBy
            WHERE p.ConversationId=? ORDER BY p.PinnedAt DESC, p.MessageId DESC', [$cid]));
}
/** Who may pin / unpin: in a group, its admins and the person who sent the message; in a 1-to-1 chat, either person. */
function ogm_can_pin(array $me, array $member, array $msg): bool {
    return $member['Kind'] !== 'group' || $member['RoleName'] === 'admin' || (int)$msg['SenderId'] === $me['id'];
}
function ogm_pin(array $me, int $mid, bool $on): array {
    $r = ogm_own($me, $mid); $cid = (int)$r['ConversationId'];
    $member = ogm_member($me, $cid);
    if ($on && ($r['Kind'] !== 'text' || $r['DeletedAt'] !== null)) og_fail('This message cannot be pinned.', 409);
    if (!ogm_can_pin($me, $member, $r)) og_fail('In a group, only its admins and the person who sent the message can pin it.', 403);
    og_tx(function () use ($me, $cid, $mid, $on) {
        og_applock('ogm-pins:'.$cid);
        if (!$on) { og_exec('DELETE dbo.OGM_Pins WHERE ConversationId=? AND MessageId=?', [$cid, $mid]); return; }
        if (og_one('SELECT 1 AS x FROM dbo.OGM_Pins WHERE ConversationId=? AND MessageId=?', [$cid, $mid])) return;
        $n = (int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGM_Pins WITH (UPDLOCK, HOLDLOCK) WHERE ConversationId=?', [$cid])['n'] ?? 0);
        if ($n >= OGM_PIN_MAX) og_fail('Up to '.OGM_PIN_MAX.' messages can be pinned. Unpin one first.', 409);
        og_exec('INSERT dbo.OGM_Pins(ConversationId,MessageId,PinnedBy) VALUES(?,?,?)', [$cid, $mid, $me['id']]);
        ogm_system($cid, $me, $me['name'].' pinned a message.');
    });
    return ['pins'=>ogm_pins($me, $cid)];
}
/** Read receipts for one message: who has seen it, who has received it (delivered) and who has not. */
function ogm_seen_by(array $me, int $mid): array {
    $r = ogm_own($me, $mid); $cid = (int)$r['ConversationId'];
    $seen = []; $not = []; $dlv = [];
    foreach (ogm_members($cid) as $p) {
        if ($p['id'] === (int)$r['SenderId']) continue;
        $row = ['id'=>$p['id'], 'name'=>$p['name']];
        if ($p['lastRead'] >= $mid) $seen[] = $row; elseif ($p['delivered'] >= $mid) $dlv[] = $row; else $not[] = $row;
    }
    return ['id'=>$mid, 'seen'=>$seen, 'delivered'=>$dlv, 'notSeen'=>$not, 'total'=>count($seen) + count($dlv) + count($not)];
}
function ogm_system(int $cid, array $me, string $text): void {
    $id = (int)og_one("INSERT dbo.OGM_Messages(ConversationId,SenderId,Body,Kind) OUTPUT INSERTED.Id AS id VALUES(?,?,?,N'system')", [$cid, $me['id'], mb_substr($text, 0, 500)])['id'];
    og_exec('UPDATE dbo.OGM_Conversations SET LastMessageId=?, LastMessageAt=SYSUTCDATETIME()'.ogm_bump_sql().' WHERE Id=?', [$id, $cid]);
}
/** A message in a conversation I am CURRENTLY in (404 otherwise). Fresh = inside the edit window (SQL Server clock). */
function ogm_own(array $me, int $mid): array {
    if ($mid <= 0) og_fail('Message not found.', 404);
    $r = og_one('SELECT m.Id, m.ConversationId, m.SenderId, m.Body, m.Kind, m.DeletedAt, m.CreatedAt, k.LeftAt,
            CASE WHEN m.CreatedAt > DATEADD(minute, -'.OGM_EDIT_MINUTES.', SYSUTCDATETIME()) THEN 1 ELSE 0 END AS Fresh
        FROM dbo.OGM_Messages m JOIN dbo.OGM_Members k ON k.ConversationId=m.ConversationId AND k.UserId=? WHERE m.Id=?', [$me['id'], $mid]);
    if (!$r || $r['LeftAt'] !== null) og_fail('Message not found.', 404);
    return $r;
}

/* ======================================================================= edit / unsend (audited) */

/** Keeps the original text before a message is edited or unsent (same transaction: no record, no change). */
function ogm_audit(array $me, array $msg, string $action, ?string $newBody): void {
    og_exec('INSERT dbo.OGM_MessageAudit(MessageId,ConversationId,Action,ActorId,OldBody,NewBody) VALUES(?,?,?,?,?,?)',
        [(int)$msg['Id'], (int)$msg['ConversationId'], $action, $me['id'], (string)$msg['Body'], $newBody]);
}
function ogm_audit_require(): void {
    if (!ogm_audit_ready()) og_fail('Editing and unsending need the message audit table. Ask IT to run database/025_og_messenger_audit.sql on the OG database.', 503);
}
/** The message re-read under an update lock inside the transaction (so the audit keeps exactly the text replaced). */
function ogm_lock_own(array $me, int $mid): array {
    $r = og_one('SELECT Id, ConversationId, SenderId, Body, Kind, DeletedAt, CASE WHEN CreatedAt > DATEADD(minute, -'.OGM_EDIT_MINUTES.', SYSUTCDATETIME()) THEN 1 ELSE 0 END AS Fresh
        FROM dbo.OGM_Messages WITH (UPDLOCK, HOLDLOCK) WHERE Id=? AND SenderId=?', [$mid, $me['id']]);
    if (!$r) og_fail('Message not found.', 404);
    return $r;
}
function ogm_edit(array $me, int $mid, mixed $text): array {
    $r = ogm_own($me, $mid);
    if ((int)$r['SenderId'] !== $me['id'] || $r['Kind'] !== 'text' || $r['DeletedAt'] !== null) og_fail('You can only edit your own messages.', 403);
    if ((int)$r['Fresh'] !== 1) og_fail('Messages can be edited within '.OGM_EDIT_MINUTES.' minutes of sending.', 409);
    $text = ogm_body($text);
    ogm_audit_require();
    og_tx(function () use ($me, $mid, $text) {
        $r = ogm_lock_own($me, $mid);
        if ($r['Kind'] !== 'text' || $r['DeletedAt'] !== null) og_fail('You can only edit your own messages.', 403);
        if ((int)$r['Fresh'] !== 1) og_fail('Messages can be edited within '.OGM_EDIT_MINUTES.' minutes of sending.', 409);
        if ((string)$r['Body'] === $text) return;
        ogm_audit($me, $r, 'edit', $text);
        og_exec('UPDATE dbo.OGM_Messages SET Body=?, EditedAt=SYSUTCDATETIME(), ChangedAt=SYSUTCDATETIME() WHERE Id=?', [$text, $mid]);
        ogm_bump_if_last((int)$r['ConversationId'], $mid);
    });
    return ['id'=>$mid];
}
function ogm_unsend(array $me, int $mid): array {
    $r = ogm_own($me, $mid);
    if ((int)$r['SenderId'] !== $me['id'] || $r['Kind'] !== 'text') og_fail('You can only unsend your own messages.', 403);
    if ($r['DeletedAt'] !== null) return ['id'=>$mid];   // already unsent (a repeated click)
    if ((int)$r['Fresh'] !== 1) og_fail('Messages can be unsent within '.OGM_EDIT_MINUTES.' minutes of sending.', 409);
    ogm_audit_require();
    og_tx(function () use ($me, $mid) {
        $r = ogm_lock_own($me, $mid);
        if ($r['DeletedAt'] !== null) return;
        if ((int)$r['Fresh'] !== 1) og_fail('Messages can be unsent within '.OGM_EDIT_MINUTES.' minutes of sending.', 409);
        ogm_audit($me, $r, 'unsend', null);
        og_exec("UPDATE dbo.OGM_Messages SET Body=N'', DeletedAt=SYSUTCDATETIME(), ChangedAt=SYSUTCDATETIME() WHERE Id=?", [$mid]);
        og_exec('DELETE dbo.OGM_Reactions WHERE MessageId=?', [$mid]);
        ogm_bump_if_last((int)$r['ConversationId'], $mid);
    });
    return ['id'=>$mid];
}
/** One reaction per person per message; '' removes mine (the screen sends '' when the same emoji is chosen again). */
function ogm_react(array $me, int $mid, mixed $emoji): array {
    $r = ogm_own($me, $mid);
    if ($r['DeletedAt'] !== null || $r['Kind'] !== 'text') og_fail('This message cannot be reacted to.', 409);
    $emoji = is_string($emoji) ? $emoji : '';
    if ($emoji !== '' && !in_array($emoji, OGM_REACTIONS, true)) og_fail('Choose a reaction.', 422);
    og_tx(function () use ($me, $mid, $emoji) {
        og_exec('DELETE dbo.OGM_Reactions WHERE MessageId=? AND UserId=?', [$mid, $me['id']]);
        if ($emoji !== '') og_exec('INSERT dbo.OGM_Reactions(MessageId,UserId,Emoji) VALUES(?,?,?)', [$mid, $me['id'], $emoji]);
        og_exec('UPDATE dbo.OGM_Messages SET ChangedAt=SYSUTCDATETIME() WHERE Id=?', [$mid]);
    });
    return ['id'=>$mid];
}
/** Marks read up to a message (never backwards, never past the newest message) and clears this chat's phone notifications. */
function ogm_read(array $me, int $cid, int $lastId): void {
    ogm_member($me, $cid);
    $max = (int)(og_one('SELECT MAX(Id) AS n FROM dbo.OGM_Messages WHERE ConversationId=?', [$cid])['n'] ?? 0);
    $lastId = min($lastId, $max);
    if ($lastId > 0) og_exec('UPDATE dbo.OGM_Members SET LastReadId=CASE WHEN ?>LastReadId THEN ? ELSE LastReadId END WHERE ConversationId=? AND UserId=?', [$lastId, $lastId, $cid, $me['id']]);
    try { og_exec("UPDATE dbo.OG_Notifications SET ReadAt=SYSUTCDATETIME() WHERE UserId=? AND EventType IN (N'message', N'buzz', N'call_missed') AND ObjectId=? AND ReadAt IS NULL", [$me['id'], $cid]); } catch (Throwable) {}
}
function ogm_typing(array $me, int $cid): void {
    ogm_member($me, $cid);
    og_exec('UPDATE dbo.OGM_Members SET TypingUntil=DATEADD(second,6,SYSUTCDATETIME()) WHERE ConversationId=? AND UserId=? AND LeftAt IS NULL', [$cid, $me['id']]);
}
/** Search my messages (only conversations I am in now). */
function ogm_search(array $me, string $q): array {
    if (mb_strlen($q) < 2) return [];
    return array_map(fn($r) => ['conversation'=>(int)$r['ConversationId'], 'id'=>(int)$r['Id'], 'name'=>ogm_name($r), 'text'=>mb_substr((string)$r['Body'], 0, 160), 'at'=>ogm_at($r['CreatedAt'])],
        og_all("SELECT TOP (40) m.ConversationId, m.Id, m.Body, m.CreatedAt, u.full_name, u.username FROM dbo.OGM_Messages m
            JOIN dbo.OGM_Members k ON k.ConversationId=m.ConversationId AND k.UserId=? AND k.LeftAt IS NULL
            LEFT JOIN dbo.og_users u ON u.id=m.SenderId WHERE m.DeletedAt IS NULL AND m.Kind=N'text' AND m.Body LIKE ? ORDER BY m.Id DESC", [$me['id'], og_like($q)]));
}
/** Search in one conversation I belong to; newest first, up to 40. */
function ogm_search_in(array $me, int $cid, string $q): array {
    ogm_member($me, $cid);
    if (mb_strlen($q) < 2) return [];
    return array_map(fn($r) => ['id'=>(int)$r['Id'], 'name'=>ogm_name($r), 'mine'=>(int)$r['SenderId'] === $me['id'], 'text'=>mb_substr((string)$r['Body'], 0, 160), 'at'=>ogm_at($r['CreatedAt'])],
        og_all("SELECT TOP (40) m.Id, m.SenderId, m.Body, m.CreatedAt, u.full_name, u.username FROM dbo.OGM_Messages m LEFT JOIN dbo.og_users u ON u.id=m.SenderId
            WHERE m.ConversationId=? AND m.DeletedAt IS NULL AND m.Kind=N'text' AND m.Body LIKE ? ORDER BY m.Id DESC", [$cid, og_like($q)]));
}

/* ======================================================================= presence ("active now", Online / Offline)
 * Only a yes/no ever leaves the server — never a time. Not logged, not reported, never used for attendance.
 * dbo.OGM_Presence comes from 042; without it everyone is simply "offline" and nothing is written. */

/** Called while a person has Chats / a chat box / the people list on screen (the browser sends vis=1 only then). One read; a write at most every 30 s. */
function ogm_touch(array $me): void {
    static $done = false; if ($done || !ogm_schema()['presence']) return; $done = true;
    try {
        $r = og_one('SELECT CASE WHEN SeenAt < DATEADD(second, -30, SYSUTCDATETIME()) THEN 1 ELSE 0 END AS stale FROM dbo.OGM_Presence WHERE UserId=?', [$me['id']]);
        if (!$r) og_exec('INSERT dbo.OGM_Presence(UserId) VALUES(?)', [$me['id']]);
        elseif ((int)$r['stale'] === 1) og_exec('UPDATE dbo.OGM_Presence SET SeenAt=SYSUTCDATETIME() WHERE UserId=?', [$me['id']]);
    } catch (Throwable $e) { /* presence is a convenience: never break chat */ }
}
/** [userId => true] for the people (of $ids) who are active now. Empty when this person hid their own dot (it works both ways). */
function ogm_online(array $me, array $ids): array {
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids), fn($i) => $i > 0 && $i !== $me['id']))); if (!$ids || !ogm_schema()['presence']) return [];
    try {
        if (!ogm_presence_show($me)) return [];
        $out = [];
        foreach (array_chunk($ids, 1000) as $part)
            foreach (og_all('SELECT UserId FROM dbo.OGM_Presence WHERE Hidden=0 AND SeenAt > DATEADD(second, -'.OGM_ONLINE_SECONDS.', SYSUTCDATETIME()) AND UserId IN ('.implode(',', array_fill(0, count($part), '?')).')', $part) as $r) $out[(int)$r['UserId']] = true;
        return $out;
    } catch (Throwable $e) { return []; }
}
/** The ids of everyone who is online now (for the people panel and the Directory); [] when I hide my own status. */
function ogm_online_ids(array $me): array {
    if (!ogm_schema()['presence'] || !ogm_presence_show($me)) return [];
    try { return array_map(fn($r) => (int)$r['UserId'], og_all('SELECT TOP ('.OGM_PEOPLE_MAX.') p.UserId FROM dbo.OGM_Presence p JOIN dbo.og_users u ON u.id=p.UserId WHERE p.Hidden=0 AND p.SeenAt > DATEADD(second, -'.OGM_ONLINE_SECONDS.', SYSUTCDATETIME()) AND '.OGM_USER_OK)); }
    catch (Throwable $e) { return []; }
}
function ogm_presence_show(array $me): bool {
    static $cache = [];
    if (isset($cache[$me['id']])) return $cache[$me['id']];
    if (!ogm_schema()['presence']) return $cache[$me['id']] = true;
    $r = og_one('SELECT Hidden FROM dbo.OGM_Presence WHERE UserId=?', [$me['id']]);
    return $cache[$me['id']] = !($r && (int)$r['Hidden'] === 1);
}
function ogm_presence_set(array $me, bool $show): array {
    if (ogm_schema()['presence']) {
        if (og_exec_n('UPDATE dbo.OGM_Presence SET Hidden=? WHERE UserId=?', [$show ? 0 : 1, $me['id']]) === 0) {
            try { og_exec('INSERT dbo.OGM_Presence(UserId, Hidden) VALUES(?,?)', [$me['id'], $show ? 0 : 1]); }
            catch (Throwable $e) { og_exec('UPDATE dbo.OGM_Presence SET Hidden=? WHERE UserId=?', [$show ? 0 : 1, $me['id']]); }   // made at the same moment
        }
    }
    return ogm_prefs($me);
}
/** Lock-screen previews are hidden unless the person chose to show them (no row = hidden, v3.29). */
function ogm_prefs(array $me): array {
    $r = og_one('SELECT HidePreview FROM dbo.OGM_Prefs WHERE UserId=?', [$me['id']]);
    return ['hidePreview'=>$r ? (int)$r['HidePreview'] === 1 : true, 'showPresence'=>ogm_presence_show($me)];
}
function ogm_prefs_save(array $me, bool $hide): array {
    if (og_exec_n('UPDATE dbo.OGM_Prefs SET HidePreview=? WHERE UserId=?', [$hide ? 1 : 0, $me['id']]) === 0) {
        try { og_exec('INSERT dbo.OGM_Prefs(UserId,HidePreview) VALUES(?,?)', [$me['id'], $hide ? 1 : 0]); }
        catch (Throwable $e) { og_exec('UPDATE dbo.OGM_Prefs SET HidePreview=? WHERE UserId=?', [$hide ? 1 : 0, $me['id']]); }
    }
    return ogm_prefs($me);
}

/* ======================================================================= attachments (dbo.OGM_Files, 042)
 * Received in parts of up to 64 KB (the server's request limit, web.config) as raw bytes; details travel in the address.
 * The kind of file is decided from its content (never from its name), at the first part and again on the whole file.
 * Photos keep their bytes as sent (no re-drawing on the server: no GD needed); the page makes the small preview itself. */

function ogm_files_require(): void { if (!ogm_schema()['files']) og_fail('Attachments need the database update '.OGM_SCRIPT_042.'.', 503); }
function ogm_bin(string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
function ogm_blob(string $sql, array $params): ?string {
    $st = og_query($sql, $params);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) og_sql_error('fetch file');
        if ($has === null) return null;
        $data = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        return $data === false ? null : ($data ?? '');
    } finally { sqlsrv_free_stmt($st); }
}
/** What a file's first bytes say it is: an image / PDF mime, 'zip' (an Office file, decided on the whole file), 'text', or null. */
function ogm_sniff(string $b): ?string {
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG\r\n\x1A\n")) return 'image/png';
    if (str_starts_with($b, 'GIF87a') || str_starts_with($b, 'GIF89a')) return 'image/gif';
    if (strlen($b) >= 12 && substr($b, 0, 4) === 'RIFF' && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($b, '%PDF-')) return 'application/pdf';
    if (str_starts_with($b, "PK\x03\x04")) return 'zip';
    // text: no NUL / control bytes (tab, new line, form feed allowed); any 8-bit encoding is accepted (it is only ever downloaded, never shown as a page)
    if ($b !== '' && !preg_match('/[\x00-\x08\x0B\x0E-\x1F]/', $b)) return 'text';
    return null;
}
/** An Office Open XML file: a ZIP whose entries name word/, xl/ or ppt/ — never a macro-enabled one (docm, xlsm, pptm). */
function ogm_office_mime(string $all): ?string {
    if (!str_contains($all, '[Content_Types].xml')) return null;
    if (stripos($all, 'macroEnabled') !== false || str_contains($all, 'vbaProject.bin')) return null;
    if (str_contains($all, 'word/document.xml')) return 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';
    if (str_contains($all, 'xl/workbook.xml')) return 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet';
    if (str_contains($all, 'ppt/presentation.xml')) return 'application/vnd.openxmlformats-officedocument.presentationml.presentation';
    return null;
}
function ogm_file_row(array $f): array {
    $mime = (string)$f['Mime'];
    return ['id'=>(int)$f['Id'], 'name'=>(string)$f['FileName'], 'mime'=>$mime, 'size'=>(int)$f['SizeBytes'], 'image'=>str_starts_with($mime, 'image/'),
        'w'=>(int)($f['Width'] ?? 0), 'h'=>(int)($f['Height'] ?? 0), 'thumb'=>(int)($f['HasThumb'] ?? 0) === 1, 'ext'=>OGM_FILE_TYPES[$mime] ?? 'bin'];
}
/**
 * Receives one part of an attachment for a message that is about to be sent in conversation $cid (membership checked).
 * d: uploadId (uuid made by the page), index, total, name. Returns {received,total} or, after the last part, {file:{…}}.
 */
function ogm_file_part(array $me, int $cid, array $d, string $bytes): array {
    ogm_files_require();
    $m = ogm_member($me, $cid);
    ogm_can_write($me, $m);
    $key = strtolower((string)($d['uploadId'] ?? ''));
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $key)) og_fail('Invalid upload. Choose the file again.', 400);
    $index = filter_var($d['index'] ?? null, FILTER_VALIDATE_INT); $total = filter_var($d['total'] ?? null, FILTER_VALIDATE_INT);
    $maxParts = (int)ceil(OGM_FILE_MAX / (16 * 1024));
    if ($index === false || $total === false || $total < 1 || $total > $maxParts || $index < 0 || $index >= $total) og_fail('Invalid upload part. Try again.', 400);
    if ($bytes === '' || strlen($bytes) > OGM_FILE_PART) og_fail('Part of the file did not arrive correctly. Try again.', 422);
    $claimed = mb_strtolower((string)pathinfo(mb_substr(trim((string)($d['name'] ?? '')), 0, 150), PATHINFO_EXTENSION));
    if ($index === 0) {
        $kind = ogm_sniff($bytes);
        if (!$kind) og_fail('Only '.OGM_FILE_WORDS.' can be attached.', 422);
        if ($kind === 'zip' && !in_array($claimed, ['docx', 'xlsx', 'pptx'], true)) og_fail('Only Word, Excel and PowerPoint files (DOCX, XLSX, PPTX) can be attached, not other ZIP files.', 422);
        $mime = match ($kind) { 'zip' => 'application/zip', 'text' => $claimed === 'csv' ? 'text/csv' : 'text/plain', default => $kind };
        $name = ogm_fit(preg_replace('/[\x00-\x1F\x7F\/\\\\:*?"<>|]+/u', '_', mb_substr(trim((string)($d['name'] ?? '')), 0, 150)) ?: '', 190);
        if ($name === '' || $name === '.') $name = 'attachment';
        if ((int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGM_Files WHERE UploaderId=? AND MessageId IS NULL', [$me['id']])['n'] ?? 0) >= OGM_PENDING_MAX)
            og_fail('Too many files waiting to be sent. Send your message, remove the files you do not need, or wait a day.', 429);
        $fid = (int)og_one('INSERT dbo.OGM_Files(ConversationId,UploadKey,UploaderId,FileName,Mime,SizeBytes,Content,PartsDone,PartsTotal,IsComplete) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,1,?,0)',
            [$cid, $key, $me['id'], mb_substr($name, 0, 200), $mime, strlen($bytes), ogm_bin($bytes), $total])['id'];
    } else {
        $row = og_one('UPDATE dbo.OGM_Files SET Content.WRITE(?,NULL,NULL), PartsDone=PartsDone+1, SizeBytes=SizeBytes+? OUTPUT INSERTED.Id AS id
            WHERE UploadKey=? AND ConversationId=? AND UploaderId=? AND IsComplete=0 AND PartsDone=? AND PartsTotal=? AND SizeBytes+?<=?',
            [ogm_bin($bytes), strlen($bytes), $key, $cid, $me['id'], $index, $total, strlen($bytes), OGM_FILE_MAX]);
        if (!$row) {
            $f = og_one('SELECT SizeBytes FROM dbo.OGM_Files WHERE UploadKey=? AND UploaderId=? AND IsComplete=0', [$key, $me['id']]);
            if ($f && (int)$f['SizeBytes'] + strlen($bytes) > OGM_FILE_MAX) { og_exec('DELETE dbo.OGM_Files WHERE UploadKey=? AND UploaderId=? AND IsComplete=0', [$key, $me['id']]); og_fail('The file is larger than 8 MB.', 413); }
            og_fail('The upload was interrupted. Attach the file again.', 409);
        }
        $fid = (int)$row['id'];
    }
    if ($index < $total - 1) return ['received'=>$index + 1, 'total'=>$total];
    // last part: check the whole file and finish it
    $f = og_one('SELECT Id, Mime, FileName FROM dbo.OGM_Files WHERE Id=?', [$fid]);
    $all = (string)ogm_blob('SELECT Content FROM dbo.OGM_Files WHERE Id=?', [$fid]);
    $bad = fn(string $msg, int $s) => (function () use ($fid, $msg, $s) { og_exec('DELETE dbo.OGM_Files WHERE Id=?', [$fid]); og_fail($msg, $s); })();
    if (strlen($all) > OGM_FILE_MAX) $bad('The file is larger than 8 MB.', 413);
    $kind = ogm_sniff($all);
    $mime = match ($kind) { 'zip' => ogm_office_mime($all), 'text' => (string)$f['Mime'], null => null, default => $kind };
    if ($mime === null || ($kind !== 'zip' && $mime !== $f['Mime']) || ($kind === 'zip' && !str_starts_with((string)$f['Mime'], 'application/zip')))
        $bad($kind === 'zip' ? 'Only Word, Excel and PowerPoint files (DOCX, XLSX, PPTX) can be attached, not other ZIP files or macro-enabled files.' : 'Only '.OGM_FILE_WORDS.' can be attached.', 422);
    if ($mime === 'application/pdf' && !str_contains(substr($all, -65536), '%%EOF')) $bad('This PDF is incomplete or damaged. Save it again and retry.', 422);
    $w = 0; $h = 0;
    if (str_starts_with($mime, 'image/')) {
        $info = @getimagesizefromstring($all);
        if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] > 20000 || $info[1] > 20000) $bad('This picture could not be read. Choose another photo.', 422);
        $w = (int)$info[0]; $h = (int)$info[1];
    }
    $name = (string)$f['FileName'];
    $ext = OGM_FILE_TYPES[$mime];
    if (!preg_match('/\.'.preg_quote($ext, '/').'$/i', $name)) $name = ogm_fit(preg_replace('/\.[A-Za-z0-9]{1,5}$/', '', $name), 190).'.'.$ext;
    og_exec('UPDATE dbo.OGM_Files SET Mime=?, SizeBytes=?, FileName=?, Width=?, Height=?, Sha256=?, IsComplete=1 WHERE Id=?', [$mime, strlen($all), $name, $w, $h, hash('sha256', $all), $fid]);
    return ['file'=>ogm_file_row(['Id'=>$fid, 'FileName'=>$name, 'Mime'=>$mime, 'SizeBytes'=>strlen($all), 'Width'=>$w, 'Height'=>$h, 'HasThumb'=>0])];
}
/** The small preview (JPEG, up to 400 px, up to 60 KB) the page made for one of my own photos (once, within an hour of the upload). */
function ogm_file_thumb(array $me, int $fid, string $bytes): array {
    ogm_files_require();
    if ($bytes === '' || strlen($bytes) > OGM_THUMB_MAX || ogm_sniff($bytes) !== 'image/jpeg') og_fail('The preview could not be read.', 422);
    $info = @getimagesizefromstring($bytes);
    if (!$info || $info[0] < 1 || $info[1] < 1 || $info[0] > 400 || $info[1] > 400) og_fail('The preview could not be read.', 422);
    $n = og_exec_n("UPDATE dbo.OGM_Files SET Thumb=? WHERE Id=? AND UploaderId=? AND IsComplete=1 AND Thumb IS NULL AND Mime LIKE N'image/%' AND CreatedAt>DATEADD(hour,-1,SYSUTCDATETIME())", [ogm_bin($bytes), $fid, $me['id']]);
    return ['ok'=>$n === 1];
}
/** Removes a file I uploaded but have not sent (the person changed their mind, or the message was never sent). */
function ogm_file_discard(array $me, int $fid): array {
    ogm_files_require();
    og_exec('DELETE dbo.OGM_Files WHERE Id=? AND MessageId IS NULL AND UploaderId=?', [$fid, $me['id']]);
    return ['discarded'=>$fid];
}
/** One attachment, for messenger/file.php: only current members of its conversation; an unsent message's files are not served. */
function ogm_file_get(array $me, int $fid, bool $thumb): array {
    ogm_files_require();
    $f = og_one('SELECT f.Id, f.ConversationId, f.MessageId, f.UploaderId, f.FileName, f.Mime, f.SizeBytes, f.IsComplete, m.DeletedAt FROM dbo.OGM_Files f LEFT JOIN dbo.OGM_Messages m ON m.Id=f.MessageId WHERE f.Id=?', [$fid]);
    if (!$f || !(int)$f['IsComplete'] || ($f['MessageId'] === null && (int)$f['UploaderId'] !== $me['id']) || ($f['MessageId'] !== null && $f['DeletedAt'] !== null)) og_fail('File not found.', 404);
    try { ogm_member($me, (int)$f['ConversationId']); } catch (OgError $e) { og_fail('File not found.', 404); }   // one answer for "no such file" and "not your chat"
    $bytes = ogm_blob($thumb ? 'SELECT Thumb FROM dbo.OGM_Files WHERE Id=?' : 'SELECT Content FROM dbo.OGM_Files WHERE Id=?', [$fid]);
    if ($bytes === null || $bytes === '') og_fail('File not found.', 404);
    return ['id'=>$fid, 'name'=>(string)$f['FileName'], 'mime'=>$thumb ? 'image/jpeg' : (string)$f['Mime'], 'bytes'=>$bytes];
}

/* ======================================================================= clean-up turns (dbo.OGM_State, 042): one UPDATE per poll that finds nothing until the turn is due */

function ogm_state_claim(string $key, int $seconds): bool {
    if (!ogm_schema()['state']) return false;
    return (bool)og_one('UPDATE dbo.OGM_State SET StampedAt=SYSUTCDATETIME() OUTPUT inserted.KeyName AS k WHERE KeyName=? AND StampedAt < DATEADD(second, ?, SYSUTCDATETIME())', [$key, -$seconds]);
}
/** Makes the turn's row once (on "init", not on every poll). */
function ogm_state_key(string $key): void {
    if (!ogm_schema()['state']) return;
    try { og_exec('INSERT dbo.OGM_State(KeyName, StampedAt) SELECT ?, DATEADD(year, -1, SYSUTCDATETIME()) WHERE NOT EXISTS (SELECT 1 FROM dbo.OGM_State WHERE KeyName=?)', [$key, $key]); }
    catch (Throwable) { /* another request inserted it first */ }
}
/** Once an hour for the whole server: removes up to 200 attachments that were uploaded but never sent (older than a day). Sent files are kept. Never throws. */
function ogm_cleanup_files(): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        if (!ogm_schema()['files'] || !ogm_state_claim('files-cleanup', 3600)) return;
        og_exec('DELETE FROM dbo.OGM_Files WHERE Id IN (SELECT TOP (200) f.Id FROM dbo.OGM_Files f WHERE f.MessageId IS NULL AND f.CreatedAt<DATEADD(day,-1,SYSUTCDATETIME()) ORDER BY f.Id)');
    } catch (Throwable $e) { error_log('OG chats clean-up: '.get_class($e).' '.$e->getMessage()); }
}

/* ======================================================================= phone notifications */

/**
 * One notification per recipient, queued to each of their phones. Never throws.
 * Recipients: current members only (removed / left people never), who can still use Chats, not muted (a muted person
 * still hears an @mention of them — v3.28), with this kind of notification switched on.
 * Lock screen (v3.29): hidden unless the person chose "Show message text on the lock screen" — then the title is
 * "PGR-WORKSPACE" and the body only names the sender; the message text is NOT stored in OG_Notifications at all.
 */
function ogm_notify(array $me, int $cid, array $member, string $text, int $msgId, string $kind = 'message', array $mentions = []): void {
    try {
        if (!function_exists('push_ready') || !push_ready()) return;
        $group = $member['Kind'] === 'group';
        $title = $group ? $me['name'].' · '.(string)$member['Title'] : $me['name'];
        $route = function_exists('notify_route') ? notify_route('msg/'.$cid, 'm-'.$msgId) : 'msg/'.$cid;
        $rec = og_all("SELECT k.UserId, ISNULL(p.HidePreview,1) AS Hide FROM dbo.OGM_Members k JOIN dbo.og_users u ON u.id=k.UserId
            LEFT JOIN dbo.OGM_Prefs p ON p.UserId=k.UserId
            WHERE k.ConversationId=? AND k.UserId<>? AND k.LeftAt IS NULL AND u.status=N'active' AND u.login_allowed=1 AND (k.IsMuted=0 OR k.UserId IN (".($mentions ? implode(',', array_fill(0, count($mentions), '?')) : '0')."))
              AND NOT EXISTS (SELECT 1 FROM dbo.OG_NotifyPrefs x WHERE x.UserId=k.UserId AND x.EventType=? AND x.Enabled=0)", array_merge([$cid, $me['id']], $mentions, [$kind === 'buzz' ? 'buzz' : 'message']));   // v3.29: "Buzz" switched off in settings is respected
        $allowed = array_flip(ogm_chats_users(array_map(fn($r) => (int)$r['UserId'], $rec)));   // v4.0: nobody is notified about a module turned off for them
        foreach ($rec as $r) {
            $uid = (int)$r['UserId']; $hide = (int)$r['Hide'] === 1; $tagged = in_array($uid, $mentions, true);
            if (!isset($allowed[$uid])) continue;
            if ($kind === 'buzz') { $t = '🔔 '.$me['name'].' buzzed '.($group ? 'the group' : 'you'); $body = $group && !$hide ? (string)$member['Title'] : 'Tap to open the chat'; }
            elseif ($hide) { $t = 'PGR-WORKSPACE';
                $body = $tagged ? $me['name'].' mentioned you in a chat' : 'New message from '.$me['name'].($group ? ' in a group chat' : ''); }
            else { $t = $tagged ? $me['name'].' mentioned you'.($group ? ' · '.(string)$member['Title'] : '') : $title;
                $body = preg_replace('/\s+/u', ' ', $text) ?? ''; }
            $nid = (int)og_one("INSERT dbo.OG_Notifications(UserId,EventType,Module,ObjectId,Route,NeedRoles,DedupeKey,Title,Body) OUTPUT INSERTED.Id AS id VALUES(?,?,N'messenger',?,?,N'',NULL,?,?)",
                [$uid, $kind === 'buzz' ? 'buzz' : 'message', $cid, $route, ogm_fit($t, 118), ogm_fit($body, 190)])['id'];
            foreach (og_all('SELECT Id FROM dbo.OG_PushSubscriptions WHERE UserId=? AND IsActive=1', [$uid]) as $s)
                og_exec('INSERT dbo.OG_PushDeliveries(NotificationId,SubscriptionId) VALUES(?,?)', [$nid, (int)$s['Id']]);
        }
    } catch (Throwable $e) { error_log('OG messenger notify: '.$e->getMessage()); }
}
