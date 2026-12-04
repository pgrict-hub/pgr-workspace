<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.10.0 - Announcements (the feed in Home's right column).
 * v4.13.0: reactions (Like, Love, Haha, Sad, Angry) on posts and comments, and replies to comments (one level deep). Script 073 adds the
 *          columns/table; before it is run everything still works as likes only (ann_react_ready()).
 *
 * READ     Every signed-in account sees the feed: posts (pinned first), photos, tagged people, likes and comments.
 * POST     Only accounts with the module right 'announce' (Users & Access Rights, default off) write posts, upload photos, tag
 *          HRMIS employees and pin posts. Removing a post: its author or an administrator (the Administration gate).
 * REACT    Everyone may like and comment; a comment is removed by its writer or by anyone who may post.
 * IMPERSONATION  While an administrator is signed in as someone else ("Sign in as"), nothing is written: the feed is read-only.
 * DATA     Five tables in the workspace database (database script 070_announcements.sql): WS_Announcements, WS_AnnouncementPhotos,
 *          WS_AnnouncementTags, WS_AnnouncementLikes, WS_AnnouncementComments. Text is stored and sent as plain text (the browser escapes it);
 *          a background is a key of ANN_BG, never a colour from the request; photos are checked and re-encoded as JPEG (GD) before they are kept.
 */

const ANN_BG = ['blue'=>'#1F5FBF', 'maroon'=>'#7A2E3A', 'green'=>'#1F7A4D', 'amber'=>'#8A5A00', 'slate'=>'#3B4658', 'plum'=>'#5B3A8C'];
const ANN_BODY_MAX = 2000;
const ANN_BG_BODY_MAX = 200;         // a coloured post is a short message (as on Facebook)
const ANN_PHOTOS_MAX = 4;
const ANN_TAGS_MAX = 20;
const ANN_COMMENT_MAX = 1000;
const ANN_PHOTO_BYTES_MAX = 3145728; // 3 MB as received (the browser sends a resized JPEG, usually well under 1 MB)
const ANN_PHOTO_EDGE = 1600;         // longest side kept
const ANN_PAGE = 10;
const ANN_REACTIONS = ['like', 'love', 'haha', 'sad', 'angry'];   // a fixed list: a reaction from the request is never stored unless it is one of these

/** dbo.<name> in the workspace database (the announcement tables are never in PGR-OG). */
function ann_t(string $name): string {
    if (!ws_enabled()) og_fail('Announcements need the PGR-WORKSPACE database (workspace_database in connection.php).', 503);
    return ws_catalog().'dbo.'.$name;
}
/** The tables of script 070 are there (once per request). */
function ann_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ws_enabled()) return $ok = false;
    $row = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".ann_t('WS_Announcements')."', N'U') IS NOT NULL AND OBJECT_ID(N'".ann_t('WS_AnnouncementComments')."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    return $ok = !empty($row['ok']);
}
/** Script 073 is applied (reaction kinds, replies, reactions on comments). Without it the feed is likes and top-level comments only. */
function ann_react_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ann_ready()) return $ok = false;
    $row = og_one("/*pgr-raw*/ SELECT CASE WHEN COL_LENGTH(N'".ann_t('WS_AnnouncementLikes')."', N'Reaction') IS NOT NULL AND COL_LENGTH(N'".ann_t('WS_AnnouncementComments')."', N'ParentId') IS NOT NULL AND OBJECT_ID(N'".ann_t('WS_AnnouncementCommentReactions')."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    return $ok = !empty($row['ok']);
}
function ann_reaction(mixed $v): ?string {
    if ($v === null || $v === '' || $v === false) return null;
    if (!is_string($v) || !in_array($v, ANN_REACTIONS, true)) og_fail('Choose one of the reactions.', 422);
    return $v;
}
function ann_require_ready(): void { if (!ann_ready()) og_fail('Announcements are not set up yet: ask IT to run database/070_announcements.sql on the workspace database.', 503); }
function ann_can_post(array $user): bool { return pgr_module_allowed($user, 'announce'); }
function ann_can_moderate(array $user): bool { return ann_can_post($user) || pgr_is_admin($user); }
function ann_impersonating(): bool { return function_exists('imp_active') ? imp_active() : !empty($_SESSION[og_sk('og_imp_by')] ?? null); }
/** Every write: never while signed in as someone else. */
function ann_write_guard(): void {
    ann_require_ready();
    if (ann_impersonating()) og_fail('You are signed in as another person: announcements are read-only until you return to your own account.', 403);
}
function ann_require_post(array $user): void {
    ann_write_guard();
    if (!ann_can_post($user)) og_fail('Posting announcements is turned off for your account. Ask an administrator if you need it.', 403);
}
function ann_post_id(mixed $v): int {
    if ((!is_int($v) && !is_string($v)) || !preg_match('/^[1-9][0-9]{0,9}$/', (string)$v) || (int)$v > 2147483647) og_fail('Choose a valid announcement.', 422);
    return (int)$v;
}
/** Plain text: trimmed, at most $max characters, no control characters except line breaks and tabs, at most 3 blank lines in a row. */
function ann_text(mixed $v, int $max, string $what): string {
    if (!is_string($v)) og_fail('Check the '.$what.'.', 422);
    $v = trim(str_replace(["\r\n", "\r"], "\n", $v));
    if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) og_fail('The '.$what.' has characters that cannot be saved.', 422);
    $v = (string)preg_replace("/\n{4,}/", "\n\n\n", $v);
    if (mb_strlen($v) > $max) og_fail('The '.$what.' is too long (maximum '.$max.' characters).', 422);
    return $v;
}
function ann_office(array $user): string { return mb_substr(trim((string)($user['department'] ?? '')) ?: trim((string)($user['office_ab'] ?? '')), 0, 200); }
function ann_name(array $user): string { return mb_substr(trim((string)($user['full_name'] ?? '')) ?: (string)($user['username'] ?? 'Employee'), 0, 200); }

/* ======================================================================= reading */

/** The feed: {available, canPost, canModerate, readOnly, colors, posts:[…], more}. $before = the id of the last post already shown (next page). */
function ann_list(array $user, ?int $before): array {
    $base = ['available'=>false, 'canPost'=>false, 'canModerate'=>false, 'readOnly'=>ann_impersonating(), 'colors'=>ANN_BG, 'posts'=>[], 'more'=>false, 'setup'=>'', 'reactReady'=>false];
    if (!ann_ready()) return ['setup'=>ws_enabled() ? 'Announcements are not set up yet (database/070_announcements.sql).' : 'Announcements need the PGR-WORKSPACE database.'] + $base;
    $A = ann_t('WS_Announcements');
    if ($before === null) {
        $pinned = og_all("SELECT TOP (5) * FROM $A WHERE Deleted=0 AND Pinned=1 ORDER BY Id DESC");
        $rows = og_all('SELECT TOP ('.(ANN_PAGE + 1).") * FROM $A WHERE Deleted=0 AND Pinned=0 ORDER BY Id DESC");
    } else {
        $pinned = [];
        $rows = og_all('SELECT TOP ('.(ANN_PAGE + 1).") * FROM $A WHERE Deleted=0 AND Pinned=0 AND Id<? ORDER BY Id DESC", [$before]);
    }
    $more = count($rows) > ANN_PAGE; $rows = array_slice($rows, 0, ANN_PAGE);
    return ['available'=>true, 'canPost'=>ann_can_post($user), 'canModerate'=>ann_can_moderate($user), 'posts'=>ann_shape($user, array_merge($pinned, $rows)), 'more'=>$more, 'reactReady'=>ann_react_ready()] + $base;
}
/** Rows of WS_Announcements as the browser gets them, with photos, tags, counts and "liked by me" (one statement each, never one per post). */
function ann_shape(array $user, array $rows): array {
    if (!$rows) return [];
    $in = implode(',', array_map(fn($r) => (int)$r['Id'], $rows));   // integers from the database: safe to inline
    $photos = []; foreach (og_all('SELECT Id, AnnouncementId, Width, Height FROM '.ann_t('WS_AnnouncementPhotos')." WHERE AnnouncementId IN ($in) ORDER BY Sort, Id") as $p)
        $photos[(int)$p['AnnouncementId']][] = ['id'=>(int)$p['Id'], 'w'=>(int)$p['Width'], 'h'=>(int)$p['Height']];
    $tags = []; foreach (og_all('SELECT AnnouncementId, HrmisId, Name, Office FROM '.ann_t('WS_AnnouncementTags')." WHERE AnnouncementId IN ($in) ORDER BY Name") as $t)
        $tags[(int)$t['AnnouncementId']][] = ['id'=>(string)$t['HrmisId'], 'name'=>(string)$t['Name'], 'office'=>(string)($t['Office'] ?? '')];
    $likes = [];   // per post: n = all reactions, by = count per kind, my = my kind (or absent)
    if (ann_react_ready()) {
        foreach (og_all('SELECT AnnouncementId, Reaction, COUNT(*) AS n FROM '.ann_t('WS_AnnouncementLikes')." WHERE AnnouncementId IN ($in) GROUP BY AnnouncementId, Reaction") as $l) {
            $k = (string)$l['Reaction']; if (!in_array($k, ANN_REACTIONS, true)) continue;
            $a = (int)$l['AnnouncementId']; $likes[$a]['by'][$k] = (int)$l['n']; $likes[$a]['n'] = ($likes[$a]['n'] ?? 0) + (int)$l['n'];
        }
        foreach (og_all('SELECT AnnouncementId, Reaction FROM '.ann_t('WS_AnnouncementLikes')." WHERE UserId=? AND AnnouncementId IN ($in)", [(int)$user['id']]) as $l)
            if (in_array((string)$l['Reaction'], ANN_REACTIONS, true)) $likes[(int)$l['AnnouncementId']]['my'] = (string)$l['Reaction'];
    } else {
        foreach (og_all('SELECT AnnouncementId, COUNT(*) AS n, MAX(CASE WHEN UserId=? THEN 1 ELSE 0 END) AS mine FROM '.ann_t('WS_AnnouncementLikes')." WHERE AnnouncementId IN ($in) GROUP BY AnnouncementId", [(int)$user['id']]) as $l) {
            $a = (int)$l['AnnouncementId']; $likes[$a] = ['n'=>(int)$l['n'], 'by'=>['like'=>(int)$l['n']]];
            if ((int)$l['mine'] === 1) $likes[$a]['my'] = 'like';
        }
    }
    $comments = []; foreach (og_all('SELECT AnnouncementId, COUNT(*) AS n FROM '.ann_t('WS_AnnouncementComments')." WHERE AnnouncementId IN ($in) AND Deleted=0 GROUP BY AnnouncementId") as $c)
        $comments[(int)$c['AnnouncementId']] = (int)$c['n'];
    $me = (int)$user['id']; $ro = ann_impersonating(); $admin = pgr_is_admin($user); $canPost = ann_can_post($user);
    return array_map(function (array $r) use ($photos, $tags, $likes, $comments, $me, $ro, $admin, $canPost): array {
        $id = (int)$r['Id'];
        $bg = isset(ANN_BG[(string)($r['Bg'] ?? '')]) ? (string)$r['Bg'] : null;
        return ['id'=>$id, 'author'=>['id'=>(int)$r['AuthorId'], 'name'=>(string)$r['AuthorName'], 'office'=>(string)($r['AuthorOffice'] ?? '')],
            'body'=>(string)$r['Body'], 'bg'=>$bg, 'pinned'=>(bool)(int)$r['Pinned'], 'at'=>ann_utc((string)$r['CreatedAt']),
            'photos'=>$photos[$id] ?? [], 'tags'=>$tags[$id] ?? [], 'likes'=>$likes[$id]['n'] ?? 0, 'liked'=>isset($likes[$id]['my']), 'reactions'=>(object)($likes[$id]['by'] ?? []), 'my'=>$likes[$id]['my'] ?? null,
            'comments'=>$comments[$id] ?? 0, 'canDelete'=>!$ro && ((int)$r['AuthorId'] === $me || $admin), 'canPin'=>!$ro && $canPost];
    }, $rows);
}
/** A datetime2 from the database (UTC) as ISO 8601 with Z, for the browser to show in Manila time. */
function ann_utc(string $v): string { return str_replace(' ', 'T', substr($v, 0, 19)).'Z'; }
function ann_post_row(int $id, bool $lock = false): array {
    $r = og_one('SELECT Id, AuthorId, Pinned, Deleted FROM '.ann_t('WS_Announcements').($lock ? ' WITH (UPDLOCK, ROWLOCK)' : '').' WHERE Id=?', [$id]);
    if (!$r || (int)$r['Deleted'] === 1) og_fail('This announcement was removed.', 404);
    return $r;
}
/** The comments of one post, oldest first (at most 200). */
function ann_comments(array $user, int $postId): array {
    ann_require_ready(); ann_post_row($postId);
    $me = (int)$user['id']; $ro = ann_impersonating(); $mod = ann_can_moderate($user); $rd = ann_react_ready();
    $rows = og_all('SELECT TOP (200) Id, UserId, AuthorName, Body, CreatedAt'.($rd ? ', ParentId' : '').' FROM '.ann_t('WS_AnnouncementComments').' WHERE AnnouncementId=? AND Deleted=0 ORDER BY Id', [$postId]);
    $by = []; $my = [];
    if ($rows && $rd) {
        $in = implode(',', array_map(fn($c) => (int)$c['Id'], $rows)); $R = ann_t('WS_AnnouncementCommentReactions');
        foreach (og_all("SELECT CommentId, Reaction, COUNT(*) AS n FROM $R WHERE CommentId IN ($in) GROUP BY CommentId, Reaction") as $x) $by[(int)$x['CommentId']][(string)$x['Reaction']] = (int)$x['n'];
        foreach (og_all("SELECT CommentId, Reaction FROM $R WHERE UserId=? AND CommentId IN ($in)", [$me]) as $x) $my[(int)$x['CommentId']] = (string)$x['Reaction'];
    }
    return array_map(fn($c) => ['id'=>(int)$c['Id'], 'author'=>['id'=>(int)$c['UserId'], 'name'=>(string)$c['AuthorName']], 'body'=>(string)$c['Body'], 'at'=>ann_utc((string)$c['CreatedAt']),
        'parent'=>isset($c['ParentId']) ? (int)$c['ParentId'] : null, 'reactions'=>(object)($by[(int)$c['Id']] ?? []), 'my'=>$my[(int)$c['Id']] ?? null, 'likes'=>array_sum($by[(int)$c['Id']] ?? []),
        'canDelete'=>!$ro && ((int)$c['UserId'] === $me || $mod)], $rows);
}
/** HRMIS employees for the tag box (people who may post only): id, name and office; never the username. */
function ann_people(array $user, string $q): array {
    ann_require_post($user);
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    if (mb_strlen($q) > 60) og_fail('Type a shorter name.', 422);
    $found = dir_hrmis_search($q, 12);
    if ($found === null) og_fail('HRMIS cannot be read right now. Try again in a moment.', 503);
    return array_map(fn($p) => ['id'=>$p['hrmis_id'], 'name'=>$p['full_name'], 'office'=>$p['department']], $found);
}

/* ======================================================================= photos */

/** Keeps one photo the browser sent (raw bytes) as a draft of its owner; returns {id, w, h}. It is attached when the post is saved. */
function ann_photo_upload(array $user, string $raw): array {
    ann_require_post($user);
    if ($raw === '' || strlen($raw) > ANN_PHOTO_BYTES_MAX) og_fail('Choose a photo of at most 3 MB.', 413);
    $info = @getimagesizefromstring($raw);
    if (!$info || !in_array($info[2] ?? 0, [IMAGETYPE_JPEG, IMAGETYPE_PNG, IMAGETYPE_WEBP], true)) og_fail('Choose a JPG, PNG or WebP photo.', 422);
    [$w, $h] = [(int)$info[0], (int)$info[1]];
    if ($w < 1 || $h < 1 || $w > 8000 || $h > 8000) og_fail('This photo is too large in size. Choose a smaller one.', 422);
    $mime = (string)$info['mime']; $bytes = $raw;
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {   // re-encode: drops anything that is not the picture (location data, embedded content)
        $im = @imagecreatefromstring($raw);
        if ($im === false) og_fail('This photo could not be read. Choose another one.', 422);
        $scale = min(1, ANN_PHOTO_EDGE / max($w, $h));
        $nw = max(1, (int)round($w * $scale)); $nh = max(1, (int)round($h * $scale));
        $out = imagecreatetruecolor($nw, $nh);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));   // transparent PNG on white
        imagecopyresampled($out, $im, 0, 0, 0, 0, $nw, $nh, $w, $h);
        ob_start(); imagejpeg($out, null, 84); $bytes = (string)ob_get_clean();
        unset($im, $out);
        [$w, $h, $mime] = [$nw, $nh, 'image/jpeg'];
    }
    $P = ann_t('WS_AnnouncementPhotos'); $uid = (int)$user['id'];
    og_exec("DELETE FROM $P WHERE AnnouncementId IS NULL AND CreatedAt < DATEADD(day, -1, SYSUTCDATETIME())");   // drafts nobody posted
    if ((int)(og_one("SELECT COUNT(*) AS n FROM $P WHERE AnnouncementId IS NULL AND OwnerId=?", [$uid])['n'] ?? 0) >= 12) og_fail('Too many photos are waiting. Post or discard your draft first.', 429);
    $bin = [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')];
    $row = og_one("INSERT INTO $P (OwnerId, Mime, Data, ByteSize, Width, Height) OUTPUT INSERTED.Id VALUES (?,?,?,?,?,?)", [$uid, $mime, $bin, strlen($bytes), $w, $h]);
    return ['id'=>(int)$row['Id'], 'w'=>$w, 'h'=>$h];
}
/** Discards one of my unposted photos. */
function ann_photo_discard(array $user, int $id): void {
    ann_write_guard();
    og_exec('DELETE FROM '.ann_t('WS_AnnouncementPhotos').' WHERE Id=? AND OwnerId=? AND AnnouncementId IS NULL', [$id, (int)$user['id']]);
}
/** One photo for <img>: of a post that is not removed, or a draft of the person asking. null = not found. */
function ann_photo_get(array $user, int $id): ?array {
    if (!ann_ready()) return null;
    $st = og_query('SELECT p.Mime, p.Data FROM '.ann_t('WS_AnnouncementPhotos').' p LEFT JOIN '.ann_t('WS_Announcements')
        .' a ON a.Id=p.AnnouncementId WHERE p.Id=? AND ((p.AnnouncementId IS NOT NULL AND a.Deleted=0) OR (p.AnnouncementId IS NULL AND p.OwnerId=?))', [$id, (int)$user['id']]);
    try {
        if (sqlsrv_fetch($st) !== true) return null;
        $mime = (string)sqlsrv_get_field($st, 0);
        $bytes = sqlsrv_get_field($st, 1, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
    } finally { sqlsrv_free_stmt($st); }
    if (!is_string($bytes) || $bytes === '' || !in_array($mime, ['image/jpeg', 'image/png', 'image/webp'], true)) return null;
    return ['mime'=>$mime, 'bytes'=>$bytes];
}

/* ======================================================================= writing */

function ann_create(array $user, array $d): array {
    ann_require_post($user);
    $body = ann_text($d['body'] ?? '', ANN_BODY_MAX, 'announcement');
    $photoIds = $d['photos'] ?? [];
    if (!is_array($photoIds) || count($photoIds) > ANN_PHOTOS_MAX) og_fail('Add at most '.ANN_PHOTOS_MAX.' photos.', 422);
    $photoIds = array_values(array_unique(array_map('ann_post_id', $photoIds)));
    if ($body === '' && !$photoIds) og_fail('Write something or add a photo.', 422);
    $bg = $d['bg'] ?? null;
    if ($bg !== null && $bg !== '') {
        if (!is_string($bg) || !isset(ANN_BG[$bg])) og_fail('Choose one of the background colours.', 422);
        if ($photoIds || $body === '' || mb_strlen($body) > ANN_BG_BODY_MAX) $bg = null;   // a background is for a short text-only post: otherwise it is dropped
    } else $bg = null;
    $tagIds = $d['tags'] ?? [];
    if (!is_array($tagIds) || count($tagIds) > ANN_TAGS_MAX) og_fail('Tag at most '.ANN_TAGS_MAX.' people.', 422);
    $tags = [];
    if ($tagIds) {
        foreach ($tagIds as $t) if (!is_string($t) || trim($t) === '' || mb_strlen($t) > 128) og_fail('Choose valid people to tag.', 422);
        $tags = dir_hrmis_by_ids($tagIds);
        if ($tags === null) og_fail('HRMIS cannot be read right now, so people cannot be tagged. Try again in a moment.', 503);
        if (count($tags) !== count(array_unique(array_map(fn($t) => mb_strtolower(trim($t)), $tagIds)))) og_fail('Someone you tagged is no longer an active employee. Remove them and post again.', 422);
    }
    $A = ann_t('WS_Announcements'); $P = ann_t('WS_AnnouncementPhotos'); $T = ann_t('WS_AnnouncementTags'); $uid = (int)$user['id'];
    if ((int)(og_one("SELECT COUNT(*) AS n FROM $A WHERE AuthorId=? AND CreatedAt > DATEADD(hour, -1, SYSUTCDATETIME())", [$uid])['n'] ?? 0) >= 20) og_fail('You have posted many announcements in the last hour. Try again later.', 429);
    $id = og_tx(function () use ($user, $body, $bg, $photoIds, $tags, $A, $P, $T, $uid): int {
        $id = (int)og_one("INSERT INTO $A (AuthorId, AuthorName, AuthorOffice, Body, Bg) OUTPUT INSERTED.Id VALUES (?,?,?,?,?)", [$uid, ann_name($user), ann_office($user) ?: null, $body, $bg])['Id'];
        foreach ($photoIds as $i => $pid) {
            if (og_exec_n("UPDATE $P SET AnnouncementId=?, Sort=? WHERE Id=? AND OwnerId=? AND AnnouncementId IS NULL", [$id, $i, $pid, $uid]) !== 1)
                og_fail('A photo of this post is no longer there. Add it again.', 409);
        }
        foreach ($tags as $t) og_exec("INSERT INTO $T (AnnouncementId, HrmisId, Name, Office) VALUES (?,?,?,?)", [$id, $t['hrmis_id'], mb_substr($t['full_name'], 0, 200), mb_substr($t['department'], 0, 200) ?: null]);
        og_audit($uid, null, 'announcement.create', null, ['id'=>$id, 'photos'=>count($photoIds), 'tags'=>count($tags), 'bg'=>$bg]);
        return $id;
    });
    return ann_shape($user, og_all("SELECT * FROM $A WHERE Id=?", [$id]))[0];
}
function ann_delete(array $user, int $id): void {
    ann_write_guard();
    og_tx(function () use ($user, $id): void {
        $r = ann_post_row($id, true);
        if ((int)$r['AuthorId'] !== (int)$user['id'] && !pgr_is_admin($user)) og_fail('Only the author or an administrator can remove this announcement.', 403);
        og_exec('UPDATE '.ann_t('WS_Announcements').' SET Deleted=1, DeletedBy=?, Pinned=0, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [(int)$user['id'], $id]);
        og_audit((int)$user['id'], null, 'announcement.delete', ['id'=>$id, 'author'=>(int)$r['AuthorId']], null);
    });
}
function ann_pin(array $user, int $id, bool $on): void {
    ann_require_post($user);
    og_tx(function () use ($user, $id, $on): void {
        ann_post_row($id, true);
        if ($on && (int)(og_one('SELECT COUNT(*) AS n FROM '.ann_t('WS_Announcements').' WHERE Deleted=0 AND Pinned=1 AND Id<>?', [$id])['n'] ?? 0) >= 5) og_fail('At most 5 announcements can be pinned. Unpin one first.', 422);
        og_exec('UPDATE '.ann_t('WS_Announcements').' SET Pinned=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$on ? 1 : 0, $id]);
        og_audit((int)$user['id'], null, $on ? 'announcement.pin' : 'announcement.unpin', null, ['id'=>$id]);
    });
}
/** One reaction per person: sets (or changes) it, or removes it when $reaction is null. $table and $col are fixed names from this file, never from the request. */
function ann_react_set(string $table, string $col, int $id, int $uid, ?string $reaction): void {
    if ($reaction === null) { og_exec("DELETE FROM $table WHERE $col=? AND UserId=?", [$id, $uid]); return; }
    og_exec("IF EXISTS (SELECT 1 FROM $table WITH (UPDLOCK, HOLDLOCK) WHERE $col=? AND UserId=?) UPDATE $table SET Reaction=? WHERE $col=? AND UserId=? ELSE INSERT INTO $table ($col, UserId, Reaction) VALUES (?,?,?)",
        [$id, $uid, $reaction, $id, $uid, $id, $uid, $reaction]);
}
/** {likes: all reactions, liked, reactions: {kind: n}, my} for a post ($table = likes) or a comment. */
function ann_react_summary(string $table, string $col, int $id, int $uid): array {
    $by = []; foreach (og_all("SELECT Reaction, COUNT(*) AS n FROM $table WHERE $col=? GROUP BY Reaction", [$id]) as $r) $by[(string)$r['Reaction']] = (int)$r['n'];
    $mine = og_one("SELECT Reaction FROM $table WHERE $col=? AND UserId=?", [$id, $uid]);
    return ['likes'=>array_sum($by), 'liked'=>$mine !== null && $mine !== false, 'reactions'=>(object)$by, 'my'=>$mine ? (string)$mine['Reaction'] : null];
}
/** Reacts to a post ($reaction = like|love|haha|sad|angry) or takes the reaction back (null). */
function ann_react(array $user, int $id, ?string $reaction): array {
    ann_write_guard();
    ann_post_row($id);
    $L = ann_t('WS_AnnouncementLikes'); $uid = (int)$user['id'];
    if (!ann_react_ready()) {   // script 073 not run yet: a like only
        if ($reaction !== null) og_exec("IF NOT EXISTS (SELECT 1 FROM $L WHERE AnnouncementId=? AND UserId=?) INSERT INTO $L (AnnouncementId, UserId) VALUES (?,?)", [$id, $uid, $id, $uid]);
        else og_exec("DELETE FROM $L WHERE AnnouncementId=? AND UserId=?", [$id, $uid]);
        $n = (int)(og_one("SELECT COUNT(*) AS n FROM $L WHERE AnnouncementId=?", [$id])['n'] ?? 0);
        return ['likes'=>$n, 'liked'=>$reaction !== null, 'reactions'=>(object)($n ? ['like'=>$n] : []), 'my'=>$reaction !== null ? 'like' : null];
    }
    ann_react_set($L, 'AnnouncementId', $id, $uid, $reaction);
    return ann_react_summary($L, 'AnnouncementId', $id, $uid);
}
/** The old like button / old browsers: on = a like, off = take the reaction back. */
function ann_like(array $user, int $id, bool $on): array { return ann_react($user, $id, $on ? 'like' : null); }
/** Reacts to a comment or reply. Returns {likes, liked, reactions, my} for that comment. */
function ann_comment_react(array $user, int $commentId, ?string $reaction): array {
    ann_write_guard();
    if (!ann_react_ready()) og_fail('Reactions on comments need database/073_announcement_reactions.sql: ask IT to run it.', 503);
    $C = ann_t('WS_AnnouncementComments'); $R = ann_t('WS_AnnouncementCommentReactions'); $uid = (int)$user['id'];
    $c = og_one("SELECT Id, AnnouncementId FROM $C WHERE Id=? AND Deleted=0", [$commentId]);
    if (!$c) og_fail('This comment was removed.', 404);
    ann_post_row((int)$c['AnnouncementId']);
    ann_react_set($R, 'CommentId', $commentId, $uid, $reaction);
    return ann_react_summary($R, 'CommentId', $commentId, $uid);
}
function ann_comment_add(array $user, int $id, mixed $text, ?int $parent = null): array {
    ann_write_guard();
    $body = ann_text($text, ANN_COMMENT_MAX, 'comment');
    if ($body === '') og_fail('Write a comment first.', 422);
    ann_post_row($id);
    $C = ann_t('WS_AnnouncementComments'); $uid = (int)$user['id'];
    if ($parent !== null) {   // a reply: one level deep (a reply to a reply goes under the same comment, as on Facebook)
        if (!ann_react_ready()) og_fail('Replies need database/073_announcement_reactions.sql: ask IT to run it.', 503);
        $p = og_one("SELECT Id, ParentId FROM $C WHERE Id=? AND AnnouncementId=? AND Deleted=0", [$parent, $id]);
        if (!$p) og_fail('The comment you are replying to was removed.', 404);
        if ($p['ParentId'] !== null) $parent = (int)$p['ParentId'];
    }
    if ((int)(og_one("SELECT COUNT(*) AS n FROM $C WHERE UserId=? AND CreatedAt > DATEADD(minute, -10, SYSUTCDATETIME())", [$uid])['n'] ?? 0) >= 30) og_fail('You have commented many times in the last few minutes. Try again later.', 429);
    if ($parent !== null) og_exec("INSERT INTO $C (AnnouncementId, UserId, AuthorName, Body, ParentId) VALUES (?,?,?,?,?)", [$id, $uid, ann_name($user), $body, $parent]);
    else og_exec("INSERT INTO $C (AnnouncementId, UserId, AuthorName, Body) VALUES (?,?,?,?)", [$id, $uid, ann_name($user), $body]);
    return ann_comments($user, $id);
}
function ann_comment_delete(array $user, int $commentId): array {
    ann_write_guard();
    $C = ann_t('WS_AnnouncementComments');
    $c = og_one("SELECT Id, AnnouncementId, UserId FROM $C WHERE Id=? AND Deleted=0", [$commentId]);
    if (!$c) og_fail('This comment was removed.', 404);
    if ((int)$c['UserId'] !== (int)$user['id'] && !ann_can_moderate($user)) og_fail('Only the writer or someone who posts announcements can remove this comment.', 403);
    if (ann_react_ready()) og_exec("UPDATE $C SET Deleted=1, DeletedBy=? WHERE Id=? OR ParentId=?", [(int)$user['id'], $commentId, $commentId]);   // its replies go with it
    else og_exec("UPDATE $C SET Deleted=1, DeletedBy=? WHERE Id=?", [(int)$user['id'], $commentId]);
    if ((int)$c['UserId'] !== (int)$user['id']) og_audit((int)$user['id'], (int)$c['UserId'], 'announcement.comment_delete', ['comment'=>$commentId, 'post'=>(int)$c['AnnouncementId']], null);
    return ann_comments($user, (int)$c['AnnouncementId']);
}
