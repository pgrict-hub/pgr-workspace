<?php
declare(strict_types=1);
/*
 * Profile pictures of PGR-WORKSPACE users. One small square JPEG per person (made 256×256 on the device, about 20 KB),
 * kept in dbo.OG_UserPhotos (created by OG itself). Shown only to signed-in OG users.
 */
require_once __DIR__.'/core.php';
require_once __DIR__.'/hrmis_photos.php';   // v4.0.4: the HRMIS picture is shown when the person has not added one here
const OGP_MAX_BYTES = 200000;

function ogp_install(): void {
    static $done = false; if ($done) return;
    if (!(og_one("SELECT OBJECT_ID(N'dbo.OG_UserPhotos', N'U') AS t")['t'] ?? null)) {
        $st = @sqlsrv_query(og_db(), "IF OBJECT_ID(N'dbo.OG_UserPhotos', N'U') IS NULL CREATE TABLE dbo.OG_UserPhotos (UserId int NOT NULL CONSTRAINT PK_OG_UserPhotos PRIMARY KEY,
            Photo varbinary(max) NOT NULL, UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_UserPhotos_At DEFAULT (SYSUTCDATETIME()))");
        if ($st !== false) sqlsrv_free_stmt($st);
        if (!(og_one("SELECT OBJECT_ID(N'dbo.OG_UserPhotos', N'U') AS t")['t'] ?? null)) og_fail('Profile pictures need a small database table (OG_UserPhotos). Ask IT to allow OG to create it, or run database/015_og_user_photos.sql.', 503);
    }
    $done = true;
}
/**
 * [userId => version] for everyone who has a photo (versions bust the browser cache when a photo changes): a number for
 * a picture added in PGR-WORKSPACE, 'h<number>' for an HRMIS picture (v4.0.4; used when the person added none).
 */
function ogp_versions(): array {
    $out = pgrh_versions();
    try { if (!(og_one("SELECT OBJECT_ID(N'dbo.OG_UserPhotos', N'U') AS t")['t'] ?? null)) return $out; } catch (Throwable) { return $out; }
    foreach (og_all('SELECT UserId, DATEDIFF(second, \'2020-01-01\', UpdatedAt) AS v FROM dbo.OG_UserPhotos') as $r) $out[(int)$r['UserId']] = (int)$r['v'];
    return $out;
}
/** The signed-in person's own picture state: version (own or HRMIS), own = added in PGR-WORKSPACE, hrmis = an HRMIS one exists. */
function ogp_mine(int $userId): array {
    $own = null; $h = null;
    try { if (og_one("SELECT OBJECT_ID(N'dbo.OG_UserPhotos', N'U') AS t")['t'] ?? null) { $r = og_one("SELECT DATEDIFF(second, '2020-01-01', UpdatedAt) AS v FROM dbo.OG_UserPhotos WHERE UserId=?", [$userId]); $own = $r ? (int)$r['v'] : null; } } catch (Throwable) {}
    try { if (pgrh_installed()) { $r = og_one("SELECT DATEDIFF(second, '2020-01-01', UpdatedAt) AS v FROM dbo.PGR_HrmisPhotos WHERE UserId=? AND Hash IS NOT NULL", [$userId]); $h = $r ? 'h'.(int)$r['v'] : null; } } catch (Throwable) {}
    return ['version'=>$own ?? $h, 'own'=>$own !== null, 'hrmis'=>$h !== null, 'hrmisVersion'=>$h, 'hrmisReady'=>pgrh_installed()];
}
function ogp_save(int $userId, string $bytes): int {
    ogp_install();
    if ($bytes === '' || strlen($bytes) > OGP_MAX_BYTES) og_fail('The picture is too large. Choose another photo.', 413);
    if (!str_starts_with($bytes, "\xFF\xD8\xFF")) og_fail('The picture must be a JPEG photo.', 422);
    $bytes = ogp_clean_jpeg($bytes);   // v3.29: checked as a real image, location and camera details (EXIF) removed
    $bin = [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')];
    og_exec('IF EXISTS (SELECT 1 FROM dbo.OG_UserPhotos WHERE UserId=?) UPDATE dbo.OG_UserPhotos SET Photo=?, UpdatedAt=SYSUTCDATETIME() WHERE UserId=?
        ELSE INSERT dbo.OG_UserPhotos(UserId,Photo) VALUES(?,?)', [$userId, $bin, $userId, $userId, $bin]);
    return ogp_versions()[$userId] ?? time();
}
function ogp_remove(int $userId): void { ogp_install(); og_exec('DELETE dbo.OG_UserPhotos WHERE UserId=?', [$userId]); }

/**
 * A real JPEG of sensible size, with every metadata segment removed (EXIF/GPS, XMP, comments). Re-encoded with GD when
 * the server has it; otherwise the APPn/COM segments are cut out of the file directly.
 */
function ogp_clean_jpeg(string $bytes): string {
    $info = @getimagesizefromstring($bytes);
    if (!$info || ($info[2] ?? 0) !== IMAGETYPE_JPEG) og_fail('The picture must be a JPEG photo.', 422);
    if ($info[0] < 16 || $info[1] < 16 || $info[0] > 2048 || $info[1] > 2048) og_fail('The picture size is not supported. Choose another photo.', 422);
    if (function_exists('imagecreatefromstring') && function_exists('imagejpeg')) {
        $im = @imagecreatefromstring($bytes);
        if ($im !== false) {
            ob_start(); imagejpeg($im, null, 85); $out = (string)ob_get_clean(); imagedestroy($im);
            if ($out !== '' && strlen($out) <= OGP_MAX_BYTES) return $out;
        }
    }
    $out = "\xFF\xD8"; $i = 2; $n = strlen($bytes);
    while ($i + 4 <= $n && $bytes[$i] === "\xFF") {
        $m = ord($bytes[$i + 1]);
        if ($m === 0xDA) { $out .= substr($bytes, $i); return $out; }            // start of image data: copy the rest
        if ($m === 0xD8 || $m === 0x01 || ($m >= 0xD0 && $m <= 0xD7)) { $out .= substr($bytes, $i, 2); $i += 2; continue; }
        $len = (ord($bytes[$i + 2]) << 8) | ord($bytes[$i + 3]);
        if ($len < 2 || $i + 2 + $len > $n) og_fail('That picture could not be read. Choose another photo.', 422);
        $keep = !(($m >= 0xE1 && $m <= 0xEF) || $m === 0xFE);                   // drop APP1..APP15 (EXIF, XMP, …) and comments; keep APP0 (JFIF)
        if ($keep) $out .= substr($bytes, $i, 2 + $len);
        $i += 2 + $len;
    }
    og_fail('That picture could not be read. Choose another photo.', 422);
}
