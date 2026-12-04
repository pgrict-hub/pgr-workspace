<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.5 — profile pictures from HRMIS.
 *
 * HRMIS (OPAD-HRMIS) IS NEVER CHANGED AND NEVER READ FOR PICTURES: PGR-WORKSPACE uses HRMIS only to sign people in and to
 * read their employee details (dbo.UsersProfile and the login procedure dbo.UsersProfileLoad_AssemblyLogin1, as before).
 * No table of HRMIS is read for pictures, no permission is requested, nothing is granted, nothing is written there.
 *
 * WHERE THE PICTURES COME FROM: the result row of the login procedure itself, at the moment a person signs in with their
 * HRMIS username and password. That row carries the columns EmpIdPic (the ID picture) and PhotoThumbnail (the PDS
 * thumbnail); og_hrmis_authenticate() hands them to pgrh_sync_user() (never through the PHP session). A sign-in that
 * carries no password (the employee-portal session, a remembered phone) cannot ask the procedure, so a picture appears at
 * the person's next password sign-in; nobody's picture is fetched in the background.
 *
 * KEPT IN dbo.PGR_HrmisPhotos (database/043_pgr_open_signin_hrmis_photos.sql, the PGR-WORKSPACE database): a small picture
 * for the round avatars (the PDS thumbnail, or the ID picture when it is small) and a larger one for the profile card.
 * Pictures are checked by their first bytes (JPEG, PNG, GIF, WebP, BMP); a column that holds text is read as base64, a
 * data: URI or 0x… hex; a file name or link cannot be shown (setup_check.php says so). With the PHP GD functions (when the
 * server has them) pictures are made smaller; without them, a picture larger than the limits below is not kept.
 * SHOWN: a picture the person uploaded in PGR-WORKSPACE wins; otherwise the HRMIS one. Signed-in users only.
 */
require_once __DIR__.'/core.php';

const PGRH_SMALL_MAX = 400000;      // bytes kept for the avatar when GD cannot make it smaller
const PGRH_LARGE_MAX = 1200000;     // bytes kept for the profile card when GD cannot make it smaller
const PGRH_SOURCE_MAX = 6000000;    // a column larger than this is not read further
const PGRH_NOTE_NO_COLUMNS = 'The HRMIS login result has no EmpIdPic / PhotoThumbnail column';
const PGRH_NOTE_EMPTY = 'No picture in HRMIS';
const PGRH_NOTE_FILE = 'HRMIS holds a file name instead of the picture';
const PGRH_NOTE_UNKNOWN = 'HRMIS holds something that is not a picture';
const PGRH_NOTE_LARGE = 'The HRMIS picture is too large to read';
const PGRH_NOTE_KEEP = 'The HRMIS picture is too large to keep';

function pgrh_installed(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    try { $r = og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_HrmisPhotos', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok"); }
    catch (Throwable) { return $ok = false; }
    return $ok = !empty($r['ok']);
}

/** The picture type of these bytes by their first bytes, or '' (a quick test; pgrh_valid() reads the whole header). */
function pgrh_mime(string $b): string {
    if (strlen($b) < 12) return '';
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG\r\n\x1A\n")) return 'image/png';
    if (str_starts_with($b, 'GIF87a') || str_starts_with($b, 'GIF89a')) return 'image/gif';
    if (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($b, 'BM') && strlen($b) > 26) return 'image/bmp';
    return '';
}
/** A real picture: the first bytes AND PHP's own image header reader (core PHP, no GD) agree on the type and a size. */
function pgrh_valid(string $b): string {
    $m = pgrh_mime($b); if ($m === '') return '';
    $info = @getimagesizefromstring($b);
    $types = ['image/jpeg'=>IMAGETYPE_JPEG, 'image/png'=>IMAGETYPE_PNG, 'image/gif'=>IMAGETYPE_GIF, 'image/webp'=>IMAGETYPE_WEBP, 'image/bmp'=>IMAGETYPE_BMP];
    if (!$info || ($info[2] ?? 0) !== $types[$m] || $info[0] < 8 || $info[1] < 8 || $info[0] > 8000 || $info[1] > 8000) return '';
    return $m;
}
/** A JPEG without its metadata segments (camera, GPS, comments) — the same cleaning as a picture uploaded here; null if unreadable. */
function pgrh_strip_jpeg(string $bytes): ?string {
    $out = "\xFF\xD8"; $i = 2; $n = strlen($bytes);
    while ($i + 4 <= $n && $bytes[$i] === "\xFF") {
        $m = ord($bytes[$i + 1]);
        if ($m === 0xDA) return $out.substr($bytes, $i);
        if ($m === 0xD8 || $m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) { $out .= substr($bytes, $i, 2); $i += 2; continue; }
        $len = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
        if ($len < 2 || $i + 2 + $len > $n) return null;
        if (!(($m >= 0xE1 && $m <= 0xEF) || $m === 0xFE)) $out .= substr($bytes, $i, 2 + $len);
        $i += 2 + $len;
    }
    return null;
}
/**
 * A column value as picture bytes: binary as stored, or text holding base64 / a data: URI / 0x… hex.
 * Returns ['bytes'=>…, 'mime'=>…] or ['bytes'=>'', 'why'=>'empty'|'path'|'unknown'|'large'].
 */
function pgrh_decode(mixed $v): array {
    if ($v === null) return ['bytes'=>'', 'why'=>'empty'];
    if (is_resource($v)) { $v = stream_get_contents($v, PGRH_SOURCE_MAX + 1); if (!is_string($v)) return ['bytes'=>'', 'why'=>'unknown']; }
    if (!is_string($v) || $v === '') return ['bytes'=>'', 'why'=>'empty'];
    if (strlen($v) > PGRH_SOURCE_MAX) return ['bytes'=>'', 'why'=>'large'];
    if (pgrh_mime($v) !== '') { $m = pgrh_valid($v); return $m !== '' ? ['bytes'=>$v, 'mime'=>$m] : ['bytes'=>'', 'why'=>'unknown']; }
    $t = trim($v);
    if (preg_match('/^data:image\/[a-z0-9.+-]+;base64,/i', $t)) $t = substr($t, strpos($t, ',') + 1);
    if (preg_match('/^0x[0-9a-f]+$/i', $t) && strlen($t) % 2 === 0) { $b = (string)hex2bin(substr($t, 2)); if (($m = pgrh_valid($b)) !== '') return ['bytes'=>$b, 'mime'=>$m]; }
    $c = preg_replace('/\s+/', '', $t);
    if ($c !== '' && strlen($c) >= 16 && preg_match('/^[A-Za-z0-9+\/_-]+={0,2}$/', $c)) {
        $b = base64_decode(strtr($c, '-_', '+/'), true);
        if (is_string($b) && ($m = pgrh_valid($b)) !== '') return ['bytes'=>$b, 'mime'=>$m];
    }
    if (preg_match('/\.(jpe?g|png|gif|bmp|webp)$/i', $t) || preg_match('#[\\\\/]#', $t)) return ['bytes'=>'', 'why'=>'path'];
    return ['bytes'=>'', 'why'=>'unknown'];
}
/** Makes a picture at most $box pixels on its longer side as a JPEG (GD only); null when GD is missing or fails. */
function pgrh_shrink(string $bytes, int $box): ?string {
    if (!function_exists('imagecreatefromstring') || !function_exists('imagejpeg') || !function_exists('imagescale')) return null;
    $info = @getimagesizefromstring($bytes);
    if (!$info || $info[0] < 8 || $info[1] < 8 || $info[0] * $info[1] > 6000000) return null;   // larger pictures would need too much memory
    $im = @imagecreatefromstring($bytes); if ($im === false) return null;
    [$w, $h] = [$info[0], $info[1]];
    if (max($w, $h) > $box) {
        $nw = $w >= $h ? $box : max(1, (int)round($w * $box / $h));
        $nh = $w >= $h ? max(1, (int)round($h * $box / $w)) : $box;
        $s = @imagescale($im, $nw, $nh, IMG_BICUBIC); imagedestroy($im); if ($s === false) return null; $im = $s;
    }
    $flat = imagecreatetruecolor(imagesx($im), imagesy($im));   // transparent PNG / GIF on white
    imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255)); imagecopy($flat, $im, 0, 0, 0, 0, imagesx($im), imagesy($im)); imagedestroy($im);
    ob_start(); imagejpeg($flat, null, 85); $out = (string)ob_get_clean(); imagedestroy($flat);
    return $out !== '' ? $out : null;
}
/**
 * The two pictures to keep from what HRMIS gave: [small, smallMime, large, largeMime, note].
 * $idPic = ID_Information.EmpIdPic, $thumb = PDS_File_Photo.PhotoThumbnail (raw column values).
 */
function pgrh_pick(mixed $idPic, mixed $thumb): array {
    $a = pgrh_decode($idPic); $b = pgrh_decode($thumb);
    $large = $a['bytes'] !== '' ? $a : ($b['bytes'] !== '' ? $b : null);
    $small = $b['bytes'] !== '' ? $b : ($a['bytes'] !== '' ? $a : null);
    $note = '';
    if (!$large) { $w = [$a['why'] ?? '', $b['why'] ?? ''];
        return [null, null, null, null, in_array('path', $w, true) ? PGRH_NOTE_FILE : (in_array('unknown', $w, true) ? PGRH_NOTE_UNKNOWN : (in_array('large', $w, true) ? PGRH_NOTE_LARGE : PGRH_NOTE_EMPTY))]; }
    $gd = function_exists('imagecreatefromstring') && function_exists('imagescale');
    $huge = fn(string $b) => (($i = @getimagesizefromstring($b)) ? $i[0] * $i[1] : 0) > 6000000;   // too big for GD's memory
    // made smaller with GD; kept as it is without GD (or when too big for GD) — JPEG metadata removed all the same;
    // with GD, a picture GD cannot read is not kept at all
    $keep = function (array $d, int $box, int $max) use ($gd, $huge, &$note): array {
        $r = pgrh_shrink($d['bytes'], $box);
        if ($r !== null) return [$r, 'image/jpeg'];
        if ($gd && !$huge($d['bytes'])) return [null, null];
        $b = $d['mime'] === 'image/jpeg' ? pgrh_strip_jpeg($d['bytes']) : $d['bytes'];
        if ($b === null) return [null, null];
        if (strlen($b) > $max) { $note = PGRH_NOTE_KEEP; return [null, null]; }
        return [$b, $d['mime']];
    };
    [$lb, $lm] = $keep($large, 600, PGRH_LARGE_MAX);
    [$sb, $sm] = $keep($small, 192, PGRH_SMALL_MAX);
    if ($sb === null && $lb !== null && strlen($lb) <= PGRH_SMALL_MAX) { $sb = $lb; $sm = $lm; }
    if ($sb === null && $lb === null) return [null, null, null, null, $note ?: PGRH_NOTE_UNKNOWN];
    return [$sb, $sm, $lb, $lm, $note];
}

/**
 * The picture columns of the HRMIS login procedure's result row (matched by name, any letter case):
 * ['has'=>bool, 'id'=>EmpIdPic value, 'thumb'=>PhotoThumbnail value]. 'has' is false when the row carries neither column.
 */
function pgrh_from_login_row(array $row): array {
    $k = array_change_key_case($row, CASE_LOWER);
    $has = array_key_exists('empidpic', $k) || array_key_exists('photothumbnail', $k);
    return ['has'=>$has, 'id'=>$k['empidpic'] ?? null, 'thumb'=>$k['photothumbnail'] ?? null];
}

/**
 * Keeps what the login procedure returned for one person. A change in the picture replaces the stored one; an unchanged
 * picture only moves the check time (a light statement, the picture is not sent to the database again). Empty columns remove
 * the stored picture (HRMIS has none); a value that cannot be shown never does.
 * $raw = ['id'=>EmpIdPic value, 'thumb'=>PhotoThumbnail value].
 */
function pgrh_store(int $userId, string $hrmisId, array $raw): void {
    [$s, $sm, $l, $lm, $note] = pgrh_pick($raw['id'] ?? null, $raw['thumb'] ?? null);
    $none = $s === null && $l === null;
    // HRMIS returned something that cannot be shown (a file name, text, too large): a picture kept earlier stays and only the
    // note moves. Only empty columns mean "HRMIS has no picture", and then the stored picture is removed.
    if ($none && $note !== PGRH_NOTE_EMPTY) { pgrh_note($userId, $hrmisId, $note); return; }
    $hash = $none ? '' : hash('sha256', (string)$s.'|'.(string)$l);
    $note = mb_substr((string)$note, 0, 200);
    if (og_exec_n('UPDATE dbo.PGR_HrmisPhotos SET HrmisId = ?, Note = ?, CheckedAt = SYSUTCDATETIME() WHERE UserId = ? AND ISNULL(Hash, \'\') = ?', [$hrmisId, $note, $userId, $hash]) === 1) return;
    $bin = fn(?string $b) => [$b, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')];
    og_exec('MERGE dbo.PGR_HrmisPhotos WITH (HOLDLOCK) AS t USING (SELECT ? AS UserId) AS s ON t.UserId = s.UserId
        WHEN MATCHED THEN UPDATE SET HrmisId = ?, Small = ?, SmallMime = ?, Large = ?, LargeMime = ?, Hash = NULLIF(?, \'\'), Note = ?, CheckedAt = SYSUTCDATETIME(), UpdatedAt = SYSUTCDATETIME()
        WHEN NOT MATCHED THEN INSERT (UserId, HrmisId, Small, SmallMime, Large, LargeMime, Hash, Note, CheckedAt, UpdatedAt)
            VALUES (s.UserId, ?, ?, ?, ?, ?, NULLIF(?, \'\'), ?, SYSUTCDATETIME(), SYSUTCDATETIME());', [
        $userId,
        $hrmisId, $bin($s), $sm, $bin($l), $lm, $hash, $note,
        $hrmisId, $bin($s), $sm, $bin($l), $lm, $hash, $note,
    ]);
}
/** Only a note (the login result had no picture column): a picture kept earlier stays, nothing else changes. */
function pgrh_note(int $userId, string $hrmisId, string $note): void {
    og_exec('MERGE dbo.PGR_HrmisPhotos WITH (HOLDLOCK) AS t USING (SELECT ? AS UserId) AS s ON t.UserId = s.UserId
        WHEN MATCHED THEN UPDATE SET HrmisId = ?, Note = CASE WHEN t.Hash IS NULL THEN ? ELSE t.Note END, CheckedAt = SYSUTCDATETIME()
        WHEN NOT MATCHED THEN INSERT (UserId, HrmisId, Note, CheckedAt, UpdatedAt) VALUES (s.UserId, ?, ?, SYSUTCDATETIME(), SYSUTCDATETIME());',
        [$userId, $hrmisId, $note, $hrmisId, $note]);
}

/**
 * After a sign-in with the HRMIS password: keeps the person's own picture from the login procedure's result row
 * ($fromLogin = pgrh_from_login_row()). No row (a sign-in without a password) = nothing to do. Never fails the sign-in.
 */
function pgrh_sync_user(int $userId, string $hrmisId, ?array $fromLogin = null): void {
    try {
        if ($fromLogin === null || !pgrh_installed() || $userId <= 0 || $hrmisId === '') return;
        if (empty($fromLogin['has'])) { pgrh_note($userId, $hrmisId, PGRH_NOTE_NO_COLUMNS); return; }
        pgrh_store($userId, $hrmisId, $fromLogin);
    } catch (Throwable $e) { error_log('PGR-WORKSPACE HRMIS photo at sign-in: '.get_class($e)); }
}

/** [userId => 'h<seconds>'] for everyone with an HRMIS picture. */
function pgrh_versions(): array {
    if (!pgrh_installed()) return [];
    $out = [];
    try { foreach (og_all("SELECT UserId, DATEDIFF(second, '2020-01-01', UpdatedAt) AS v FROM dbo.PGR_HrmisPhotos WHERE Hash IS NOT NULL") as $r) $out[(int)$r['UserId']] = 'h'.(int)$r['v']; }   // Hash is set exactly when a picture is kept
    catch (Throwable) { return []; }
    return $out;
}
/** The stored HRMIS picture of one person: ['bytes', 'mime'] (the large one for the profile card), or null. */
function pgrh_picture(int $userId, bool $large): ?array {
    if (!pgrh_installed() || $userId <= 0) return null;
    // only the one picture needed is read (the wanted size, else the other one)
    $col = $large ? 'CASE WHEN Large IS NOT NULL THEN Large ELSE Small END' : 'CASE WHEN Small IS NOT NULL THEN Small ELSE Large END';
    $st = og_query("SELECT $col AS Pic FROM dbo.PGR_HrmisPhotos WHERE UserId = ? AND Hash IS NOT NULL", [$userId]);
    try {
        if (sqlsrv_fetch($st) !== true) return null;
        $bytes = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
    } finally { sqlsrv_free_stmt($st); }
    $bytes = is_string($bytes) ? $bytes : ''; $mime = pgrh_mime($bytes);   // the type is decided again from the bytes
    return $bytes !== '' && $mime !== '' ? ['bytes'=>$bytes, 'mime'=>$mime] : null;
}
