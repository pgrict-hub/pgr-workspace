<?php
declare(strict_types=1);
/*
 * Job Orders (JO) module — Provincial Government of Romblon, Office of the Governor.
 *
 * One province-wide control-number series per year (0001-2026 …), assigned when the Governor (or the EA on her
 * instructions) approves. Approval generates the order as a PDF from the Office's letter layout and, when the
 * Governor's PNPKI certificate (.p12) is on file, signs it digitally — no PIN, as the Office decided.
 * OG-charged job orders carry a full person profile (Landbank account encrypted at rest, reveals logged) and a
 * monthly DTR / accomplishment-report record.
 *
 * Tables (dbo.OGJO_*) come from database/004_og_joborders.sql (JO_TABLES below is the same definition, kept for reference
 * and for setup_check.php). Nothing here changes IIS, web.config or php.ini.
 */
require_once __DIR__.'/core.php';
require_once __DIR__.'/notify.php';

const JO_ROLES   = ['staff', 'approver', 'viewer'];              // + 'admin' for Super Admins
const JO_STATUS  = ['draft'=>'Draft', 'for_approval'=>'For approval', 'signed'=>'Signed', 'cancelled'=>'Cancelled', 'ended'=>'Ended early'];
const JO_SIGN    = ['digital'=>'PNPKI digital signature', 'pending'=>'Digital signature pending', 'esig'=>'E-signature', 'wet'=>'Signed by hand', 'imported'=>'Imported record'];
const JO_SETTINGS = ['governor_name', 'governor_title', 'office_line1', 'office_line2', 'footer_line1', 'footer_line2', 'og_office_code', 'cert_p12', 'cert_pass', 'cert_info', 'sign_image', 'cron_key', 'last_sweep'];
const JO_SETTING_DEFAULTS = [
    'governor_name'=>'TRINA ALEJANDRA Q. FIRMALO-FABIC', 'governor_title'=>'Governor',
    'office_line1'=>'PROVINCIAL GOVERNMENT OF ROMBLON', 'office_line2'=>'OFFICE OF THE GOVERNOR',
    'footer_line1'=>'OFFICE OF THE PROVINCIAL GOVERNOR',
    'footer_line2'=>'Second Floor, Capitol Building, Capaclan, Romblon, Romblon ■ govtrina@gmail.com ■ fb.com/govtrina',
    'og_office_code'=>'OG',
];
const JO_SECRET_KEYS = ['cert_p12', 'cert_pass', 'sign_image'];     // never sent to the browser
const JO_MAX_UPLOAD = 6 << 20;
const JO_SYSTEM = ['id'=>'system', 'name'=>'PGR-WORKSPACE'];

/* ======================================================================= install */

const JO_TABLES = [
    ['OGJO_Access', "CREATE TABLE dbo.OGJO_Access (ActorId nvarchar(40) NOT NULL, DisplayName nvarchar(160) NOT NULL, RoleName nvarchar(20) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Access_Active DEFAULT (1), CONSTRAINT PK_OGJO_Access PRIMARY KEY (ActorId, RoleName))"],
    ['OGJO_Settings', "CREATE TABLE dbo.OGJO_Settings (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGJO_Settings PRIMARY KEY, Value nvarchar(max) NOT NULL, UpdatedBy nvarchar(40) NULL, UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_Settings_At DEFAULT (SYSUTCDATETIME()))"],
    ['OGJO_Offices', "CREATE TABLE dbo.OGJO_Offices (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Offices PRIMARY KEY, Code nvarchar(40) NOT NULL, Name nvarchar(200) NOT NULL, SysId int NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Offices_Active DEFAULT (1), SortOrder int NOT NULL CONSTRAINT DF_OGJO_Offices_Sort DEFAULT (100), CONSTRAINT UQ_OGJO_Offices_Code UNIQUE (Code))"],
    ['OGJO_Stations', "CREATE TABLE dbo.OGJO_Stations (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Stations PRIMARY KEY, OfficeId int NOT NULL, Name nvarchar(160) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Stations_Active DEFAULT (1), CONSTRAINT UQ_OGJO_Stations UNIQUE (OfficeId, Name))"],
    ['OGJO_Funds', "CREATE TABLE dbo.OGJO_Funds (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Funds PRIMARY KEY, OfficeId int NOT NULL, Name nvarchar(160) NOT NULL, IsActive bit NOT NULL CONSTRAINT DF_OGJO_Funds_Active DEFAULT (1), CONSTRAINT UQ_OGJO_Funds UNIQUE (OfficeId, Name))"],
    ['OGJO_Positions', "CREATE TABLE dbo.OGJO_Positions (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Positions PRIMARY KEY, Name nvarchar(120) NOT NULL, UsedCount int NOT NULL CONSTRAINT DF_OGJO_Positions_Used DEFAULT (0), CONSTRAINT UQ_OGJO_Positions UNIQUE (Name))"],
    ['OGJO_Persons', "CREATE TABLE dbo.OGJO_Persons (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Persons PRIMARY KEY,
        FullName nvarchar(200) NOT NULL, LastName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_Last DEFAULT (N''), FirstName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_First DEFAULT (N''), MiddleName nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_Middle DEFAULT (N''), ExtName nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_P_Ext DEFAULT (N''),
        NameKey nvarchar(200) NOT NULL, Sex nvarchar(10) NOT NULL CONSTRAINT DF_OGJO_P_Sex DEFAULT (N''), BirthDate date NULL, Mobile nvarchar(40) NOT NULL CONSTRAINT DF_OGJO_P_Mobile DEFAULT (N''), Email nvarchar(160) NOT NULL CONSTRAINT DF_OGJO_P_Email DEFAULT (N''),
        RegionCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Reg DEFAULT (N''), ProvCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Prov DEFAULT (N''), CityMunCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_City DEFAULT (N''), BrgyCode nvarchar(12) NOT NULL CONSTRAINT DF_OGJO_P_Brgy DEFAULT (N''),
        StreetAddress nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_P_Street DEFAULT (N''), AddressText nvarchar(300) NOT NULL CONSTRAINT DF_OGJO_P_Addr DEFAULT (N''),
        Tin nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_Tin DEFAULT (N''), PhilHealth nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_PH DEFAULT (N''), PagIbig nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_PI DEFAULT (N''), Sss nvarchar(30) NOT NULL CONSTRAINT DF_OGJO_P_Sss DEFAULT (N''),
        BankAccountEnc nvarchar(max) NULL, BankLast4 nvarchar(4) NOT NULL CONSTRAINT DF_OGJO_P_Last4 DEFAULT (N''), BankName nvarchar(60) NOT NULL CONSTRAINT DF_OGJO_P_Bank DEFAULT (N'Landbank'),
        EmergencyName nvarchar(120) NOT NULL CONSTRAINT DF_OGJO_P_EmN DEFAULT (N''), EmergencyContact nvarchar(80) NOT NULL CONSTRAINT DF_OGJO_P_EmC DEFAULT (N''),
        Photo varbinary(max) NULL, PhotoType nvarchar(40) NULL, IdScan varbinary(max) NULL, IdScanType nvarchar(40) NULL, IdScanName nvarchar(160) NULL,
        IsOgCharged bit NOT NULL CONSTRAINT DF_OGJO_P_Og DEFAULT (0), Notes nvarchar(1000) NOT NULL CONSTRAINT DF_OGJO_P_Notes DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_P_Created DEFAULT (SYSUTCDATETIME()), UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_P_Updated DEFAULT (SYSUTCDATETIME()), Version int NOT NULL CONSTRAINT DF_OGJO_P_Ver DEFAULT (1))"],
    ['OGJO_Orders', "CREATE TABLE dbo.OGJO_Orders (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Orders PRIMARY KEY,
        Yr smallint NOT NULL, Seq int NULL, ControlNo nvarchar(20) NULL, TempNo nvarchar(24) NOT NULL,
        PersonId int NOT NULL, Position nvarchar(120) NOT NULL, OfficeId int NOT NULL, Station nvarchar(160) NOT NULL CONSTRAINT DF_OGJO_O_Station DEFAULT (N''),
        FundOfficeId int NOT NULL, FundName nvarchar(200) NOT NULL,
        OrderDate date NOT NULL, EffectiveFrom date NOT NULL, EffectiveTo date NOT NULL,
        Status nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_O_Status DEFAULT (N'draft'), SignatureMode nvarchar(20) NOT NULL CONSTRAINT DF_OGJO_O_Sign DEFAULT (N''),
        Remarks nvarchar(1000) NOT NULL CONSTRAINT DF_OGJO_O_Remarks DEFAULT (N''), ImportRemarks nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_ImpRem DEFAULT (N''), RenewalOfId int NULL, IsImported bit NOT NULL CONSTRAINT DF_OGJO_O_Imp DEFAULT (0),
        CreatedBy nvarchar(40) NOT NULL, CreatedByName nvarchar(160) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_O_Created DEFAULT (SYSUTCDATETIME()),
        SubmittedAt datetime2(0) NULL, ApprovedBy nvarchar(40) NULL, ApprovedByName nvarchar(160) NULL, ApprovedAt datetime2(0) NULL, SignedAt datetime2(0) NULL, SignCertSerial nvarchar(80) NULL,
        EndedAt datetime2(0) NULL, EndedBy nvarchar(40) NULL, EndedByName nvarchar(160) NULL,
        Pdf varbinary(max) NULL, PdfSigned bit NOT NULL CONSTRAINT DF_OGJO_O_PdfSigned DEFAULT (0), Version int NOT NULL CONSTRAINT DF_OGJO_O_Ver DEFAULT (1))"],
    ['OGJO_Sequences', "CREATE TABLE dbo.OGJO_Sequences (Yr smallint NOT NULL CONSTRAINT PK_OGJO_Sequences PRIMARY KEY, LastSeq int NOT NULL CONSTRAINT DF_OGJO_Seq DEFAULT (0), LastTemp int NOT NULL CONSTRAINT DF_OGJO_Temp DEFAULT (0))"],
    ['OGJO_Compliance', "CREATE TABLE dbo.OGJO_Compliance (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Compliance PRIMARY KEY, PersonId int NOT NULL, OrderId int NULL, Period char(7) NOT NULL,
        DtrAt datetime2(0) NULL, DtrBy nvarchar(160) NULL, ArAt datetime2(0) NULL, ArBy nvarchar(160) NULL, Note nvarchar(300) NOT NULL CONSTRAINT DF_OGJO_C_Note DEFAULT (N''), CONSTRAINT UQ_OGJO_Compliance UNIQUE (PersonId, Period))"],
    ['OGJO_Audit', "CREATE TABLE dbo.OGJO_Audit (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGJO_Audit PRIMARY KEY, OrderId int NULL, PersonId int NULL, ActorId nvarchar(40) NOT NULL, ActorName nvarchar(160) NOT NULL, ActionName nvarchar(40) NOT NULL, Summary nvarchar(500) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_A_At DEFAULT (SYSUTCDATETIME()))"],
    ['OGJO_Uploads', "CREATE TABLE dbo.OGJO_Uploads (Id char(36) NOT NULL CONSTRAINT PK_OGJO_Uploads PRIMARY KEY, Kind nvarchar(20) NOT NULL, Name nvarchar(200) NOT NULL, Content varbinary(max) NOT NULL, ActorId nvarchar(40) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGJO_U_At DEFAULT (SYSUTCDATETIME()))"],
];
const JO_INDEXES = [
    ['IX_OGJO_Orders_Control', 'CREATE UNIQUE INDEX IX_OGJO_Orders_Control ON dbo.OGJO_Orders(Yr, Seq) WHERE Seq IS NOT NULL'],
    ['IX_OGJO_Orders_Person', 'CREATE INDEX IX_OGJO_Orders_Person ON dbo.OGJO_Orders(PersonId, Status)'],
    ['IX_OGJO_Orders_Status', 'CREATE INDEX IX_OGJO_Orders_Status ON dbo.OGJO_Orders(Status, Yr, Seq)'],
    ['IX_OGJO_Persons_Key', 'CREATE INDEX IX_OGJO_Persons_Key ON dbo.OGJO_Persons(NameKey)'],
    ['IX_OGJO_Audit_Order', 'CREATE INDEX IX_OGJO_Audit_Order ON dbo.OGJO_Audit(OrderId, Id)'],
];

/* "Charged to (fund office)" and "Report to (office)" are typed by hand (Oct 5, 2026). The typed text is what prints;
   the office link (OfficeId / FundOfficeId) is kept when the text matches an office, for filters and the DTR list. */
const JO_UPGRADES = [
    ["COL_LENGTH(N'dbo.OGJO_Orders', N'OfficeText')", "ALTER TABLE dbo.OGJO_Orders ADD OfficeText nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_OfficeText DEFAULT (N''), FundOfficeText nvarchar(200) NOT NULL CONSTRAINT DF_OGJO_O_FundText DEFAULT (N'')", 'typed office columns'],
    ["(SELECT CASE WHEN COLUMNPROPERTY(OBJECT_ID(N'dbo.OGJO_Orders'), N'OfficeId', 'AllowsNull')=1 AND COLUMNPROPERTY(OBJECT_ID(N'dbo.OGJO_Orders'), N'FundOfficeId', 'AllowsNull')=1 THEN 1 END)",
     "ALTER TABLE dbo.OGJO_Orders ALTER COLUMN OfficeId int NULL; ALTER TABLE dbo.OGJO_Orders ALTER COLUMN FundOfficeId int NULL", 'optional office link'],
];
const JO_DEFAULT_POSITIONS = ['Support Staff', 'Laborer'];   // offered first in the Position box; anything else can be typed
/** Checks the module's tables exist (database/004_og_joborders.sql). Cached per request. */
function jo_install(): void {
    static $done = false;
    if ($done) return;
    $need = array_column(JO_TABLES, 0);
    $have = array_column(og_all("SELECT TABLE_NAME AS t FROM INFORMATION_SCHEMA.TABLES WHERE TABLE_SCHEMA='dbo' AND TABLE_NAME LIKE 'OGJO[_]%'"), 't');
    $missing = array_values(array_diff($need, $have));
    if ($missing) og_fail('Job Orders is not installed yet. Run database/004_og_joborders.sql in SQL Server Management Studio on the OG database (missing: '.implode(', ', $missing).').', 503);
    // Small changes applied automatically on first use (database/006_og_joborders_typed_offices.sql does the same by hand).
    $have = og_one('SELECT '.implode(',', array_map(fn($u, $i) => 'CASE WHEN '.$u[0].' IS NULL THEN 0 ELSE 1 END AS c'.$i, JO_UPGRADES, array_keys(JO_UPGRADES))));
    $failed = [];
    foreach (JO_UPGRADES as $i => $u) {
        if ((int)$have['c'.$i] === 1) continue;
        $st = @sqlsrv_query(og_db(), $u[1]);
        if ($st === false) $failed[] = $u[2]; else { sqlsrv_free_stmt($st); error_log('OG schema upgrade applied: '.$u[2]); }
    }
    if ($failed) og_fail('Job Orders needs a small database update that OG could not apply itself (missing: '.implode(', ', $failed).'). Run database/006_og_joborders_typed_offices.sql in SQL Server Management Studio, then reload.', 503);
    $done = true;
}
function jo_available(): bool {
    return (bool)og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.OGJO_Access',N'U') IS NULL THEN 0 ELSE 1 END AS available")['available'];
}

/* ======================================================================= basics */

function jo_tz(): DateTimeZone { static $tz; return $tz ??= new DateTimeZone('Asia/Manila'); }
function jo_now(): DateTimeImmutable { return new DateTimeImmutable('now', jo_tz()); }
function jo_today(): string { return jo_now()->format('Y-m-d'); }
function jo_roles(array $user): array {
    $roles = array_column(og_all('SELECT RoleName FROM dbo.OGJO_Access WHERE ActorId=? AND IsActive=1', [(string)$user['id']]), 'RoleName');
    pgr_require_module($user, 'joborders');   // v4.0: module turned off for this account
    if (pgr_admin_can($user, 'modules')) $roles[] = 'admin';   // v4.0: Business-module administrator right (was: every Super Admin)
    if (!$roles) og_fail('You do not have access to Job Orders yet. Ask a PGR-WORKSPACE administrator to give you a role in Users & Access Rights.', 403);
    return array_values(array_unique($roles));
}
function jo_can(array $roles, string ...$allowed): bool { return (bool)array_intersect($roles, $allowed); }
function jo_audit(?int $orderId, ?int $personId, array $actor, string $action, string $summary): void {
    og_exec('INSERT dbo.OGJO_Audit(OrderId,PersonId,ActorId,ActorName,ActionName,Summary) VALUES(?,?,?,?,?,?)',
        [$orderId, $personId, (string)$actor['id'], mb_substr((string)$actor['name'], 0, 160), $action, mb_substr($summary, 0, 500)]);
}
function jo_text(array $d, string $k, int $max, bool $required = false, string $label = ''): string {
    $v = $d[$k] ?? '';
    if (!is_scalar($v)) $v = '';
    $v = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/u', '', (string)$v) ?? '');
    if ($required && $v === '') og_fail('Please enter '.($label ?: str_replace('_', ' ', $k)).'.', 422);
    return mb_substr($v, 0, $max);
}
function jo_date(mixed $v, string $label, bool $required = true): ?string {
    $v = is_scalar($v) ? trim((string)$v) : '';
    if ($v === '') { if ($required) og_fail("Please enter the $label.", 422); return null; }
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) og_fail("The $label is not a valid date.", 422);
    return "$m[1]-$m[2]-$m[3]";
}
function jo_long_date(string $ymd): string { $d = DateTimeImmutable::createFromFormat('!Y-m-d', $ymd); return $d ? $d->format('F j, Y') : $ymd; }

/* ======================================================================= settings + encryption */

function jo_settings(bool $reset = false): array {
    static $cache;
    if ($reset) { $cache = null; return []; }
    if ($cache !== null) return $cache;
    $out = JO_SETTING_DEFAULTS + array_fill_keys(JO_SETTINGS, '');
    foreach (og_all('SELECT KeyName, Value FROM dbo.OGJO_Settings') as $r) if (array_key_exists($r['KeyName'], $out)) $out[$r['KeyName']] = (string)$r['Value'];
    return $cache = $out;
}
function jo_setting_set(string $key, string $value, array $actor): void {
    og_exec('UPDATE dbo.OGJO_Settings SET Value=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [$value, (string)$actor['id'], $key]);
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Settings WHERE KeyName=?) INSERT dbo.OGJO_Settings(KeyName,Value,UpdatedBy) VALUES(?,?,?)', [$key, $key, $value, (string)$actor['id']]);
    jo_settings(true);
}
function jo_public_settings(): array {
    $s = jo_settings();
    foreach (JO_SECRET_KEYS as $k) unset($s[$k]);
    $s['cert_info'] = $s['cert_info'] !== '' ? json_decode($s['cert_info'], true) : null;
    $s['has_cert'] = jo_settings()['cert_p12'] !== '';
    $s['has_sign_image'] = jo_settings()['sign_image'] !== '';
    $s['cron_url'] = jo_cron_url();
    return $s;
}
/**
 * Encryption key for the certificate, its password and bank account numbers: derived from connection.php values, so a copy
 * of the database alone cannot reveal them. Add 'jo_secret' => 'a long random string' to connection.php for a stronger,
 * independent key (do it before any secret is stored, or re-enter the secrets afterwards).
 */
function jo_key(): string {
    $c = og_config();
    return hash('sha256', 'OGJO|'.($c['server'] ?? '').'|'.($c['database'] ?? '').'|'.($c['password'] ?? '').'|'.($c['jo_secret'] ?? ''), true);
}
function jo_seal(string $plain): string {
    $iv = random_bytes(12); $tag = '';
    $ct = openssl_encrypt($plain, 'aes-256-gcm', jo_key(), OPENSSL_RAW_DATA, $iv, $tag, '', 16);
    if ($ct === false) og_fail('Encryption is not available on this server (OpenSSL).', 500);
    return 'v1:'.base64_encode($iv.$tag.$ct);
}
function jo_open(?string $blob): string {
    if ($blob === null || $blob === '') return '';
    if (!str_starts_with($blob, 'v1:')) return '';
    $raw = base64_decode(substr($blob, 3), true);
    if ($raw === false || strlen($raw) < 29) return '';
    $plain = openssl_decrypt(substr($raw, 28), 'aes-256-gcm', jo_key(), OPENSSL_RAW_DATA, substr($raw, 0, 12), substr($raw, 12, 16));
    return $plain === false ? '' : $plain;
}
function jo_cron_url(): string {
    $s = jo_settings();
    $base = (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https' : 'http').'://'.($_SERVER['HTTP_HOST'] ?? 'localhost').rtrim(dirname(dirname($_SERVER['SCRIPT_NAME'] ?? '/OG/joborders/api.php')), '/');
    return $s['cron_key'] !== '' ? $base.'/joborders/cron.php?key='.$s['cron_key'] : '';
}

/* ======================================================================= offices (MasterList), stations, funds, positions */

/*
 * Reference databases (MasterList offices, `philippines` PSGC addresses) are read the way the Province's address_api.php
 * reads them: if the OG SQL login may not read them, OG connects with Windows authentication — the identity IIS runs
 * the site under, which IT has given read access. Order tried:
 *   1. 'lookup_username' / 'lookup_password' from connection.php (if set)
 *   2. the OG login ('username' / 'password')
 *   3. Windows authentication (no username), exactly like address_api.php
 * Optional connection.php keys: 'lookup_server' => 'YOUR-SQL-SERVER\\INSTANCE' (default: 'server'), 'masterlist_database', 'psgc_database'.
 */
function jo_lookup_db(string $database, string $probe): mixed {
    static $cache = [];
    if (array_key_exists($database, $cache)) return $cache[$database]['conn'];
    $cache[$database] = ['conn'=>null, 'via'=>'', 'error'=>''];
    if (!function_exists('sqlsrv_connect')) { $cache[$database]['error'] = 'SQLSRV extension missing'; return null; }
    $c = og_config();
    $server = (string)($c['lookup_server'] ?? '') !== '' ? (string)$c['lookup_server'] : (string)$c['server'];
    $base = ['Database'=>$database, 'CharacterSet'=>'UTF-8', 'ReturnDatesAsStrings'=>true, 'TrustServerCertificate'=>(bool)($c['trust_certificate'] ?? true), 'Encrypt'=>(bool)($c['encrypt'] ?? false), 'LoginTimeout'=>5];
    $tries = [];
    if ((string)($c['lookup_username'] ?? '') !== '') $tries['lookup login'] = $base + ['UID'=>(string)$c['lookup_username'], 'PWD'=>(string)($c['lookup_password'] ?? '')];
    if ((string)($c['username'] ?? '') !== '') $tries['OG login'] = $base + ['UID'=>(string)$c['username'], 'PWD'=>(string)($c['password'] ?? '')];
    $tries['Windows authentication'] = $base;            // no UID/PWD = integrated security, as in address_api.php
    $errors = [];
    foreach ($tries as $via => $info) {
        $conn = @sqlsrv_connect($server, $info);
        if ($conn === false) { $errors[] = $via.': '.jo_sqlsrv_message(); continue; }
        $st = @sqlsrv_query($conn, $probe);
        if ($st === false) { $errors[] = $via.': '.jo_sqlsrv_message(); sqlsrv_close($conn); continue; }
        sqlsrv_free_stmt($st);
        $cache[$database] = ['conn'=>$conn, 'via'=>$via, 'error'=>''];
        $GLOBALS['jo_lookup_meta'][$database] = ['via'=>$via, 'error'=>''];
        return $conn;
    }
    $cache[$database]['error'] = implode(' · ', $errors);
    $GLOBALS['jo_lookup_meta'][$database] = ['via'=>'', 'error'=>$cache[$database]['error']];
    error_log('OG Job Orders lookup '.$database.' unreachable — '.$cache[$database]['error']);
    return null;
}
function jo_sqlsrv_message(): string {
    $e = function_exists('sqlsrv_errors') ? (sqlsrv_errors(SQLSRV_ERR_ERRORS) ?: []) : [];
    return $e ? trim((string)preg_replace('/^(\[[^\]]*\])+/', '', (string)($e[0]['message'] ?? ''))) : 'unknown error';
}
function jo_masterlist_db(): mixed { return jo_lookup_db((string)(og_config()['masterlist_database'] ?? 'MasterList'), 'SELECT TOP (1) OfficeName FROM dbo.OfficeMainCat'); }
function jo_psgc_db(): mixed { return jo_lookup_db((string)(og_config()['psgc_database'] ?? 'philippines'), 'SELECT TOP (1) regCode FROM dbo.refregion'); }
/** How each reference database is being read — shown in Settings and setup_check.php. */
function jo_lookup_status(): array {
    $out = [];
    foreach (['masterlist'=>'jo_masterlist_db', 'psgc'=>'jo_psgc_db'] as $k => $fn) {
        $conn = $fn();
        $db = $k === 'masterlist' ? (string)(og_config()['masterlist_database'] ?? 'MasterList') : (string)(og_config()['psgc_database'] ?? 'philippines');
        $out[$k] = ['ok'=>$conn !== null, 'database'=>$db, 'via'=>jo_lookup_via($db), 'error'=>jo_lookup_error($db)];
    }
    return $out;
}
function jo_lookup_via(string $db): string { return jo_lookup_meta($db, 'via'); }
function jo_lookup_error(string $db): string { return jo_lookup_meta($db, 'error'); }
function jo_lookup_meta(string $db, string $k): string { return (string)($GLOBALS['jo_lookup_meta'][$db][$k] ?? ''); }
function jo_ext_all(mixed $conn, string $sql, array $params = []): array {
    if (!$conn) return [];
    $st = @sqlsrv_query($conn, $sql, $params);
    if ($st === false) return [];
    $rows = [];
    while ($r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) $rows[] = $r;
    sqlsrv_free_stmt($st);
    return $rows;
}
/** Pulls the official office list from MasterList.dbo.OfficeMainCat into OGJO_Offices (adds and renames; never deletes). */
function jo_offices_sync(array $actor): array {
    $rows = jo_ext_all(jo_masterlist_db(), 'SELECT OfficeSysID, OfficeName, OfficeAb, OfficeCode FROM dbo.OfficeMainCat ORDER BY OfficeName');
    if (!$rows) og_fail('The MasterList office list could not be read (tried the OG login and Windows authentication'.(jo_lookup_error((string)(og_config()['masterlist_database'] ?? 'MasterList')) !== '' ? ': '.jo_lookup_error((string)(og_config()['masterlist_database'] ?? 'MasterList')) : '').'). Offices can still be added by hand below.', 503);
    $added = 0; $updated = 0;
    og_tx(function () use ($rows, &$added, &$updated) {
        foreach ($rows as $r) {
            $name = trim((string)$r['OfficeName']); $sys = (int)$r['OfficeSysID'];
            $code = mb_substr(mb_strtoupper(trim((string)($r['OfficeAb'] ?: $r['OfficeCode'] ?: $name))), 0, 40);
            if ($code === '' || $name === '') continue;
            $name = mb_substr($name, 0, 200);
            // same office already here? match by MasterList id first, then by code
            $ex = $sys ? og_one('SELECT Id, Code, Name, SysId FROM dbo.OGJO_Offices WHERE SysId=?', [$sys]) : null;
            if (!$ex) { $ex = og_one('SELECT Id, Code, Name, SysId FROM dbo.OGJO_Offices WHERE Code=?', [$code]); if ($ex && $ex['SysId'] !== null && (int)$ex['SysId'] !== $sys) $ex = null; }
            if ($ex) {
                $newCode = $ex['Code'];
                if ($code !== $ex['Code'] && !og_one('SELECT Id FROM dbo.OGJO_Offices WHERE Code=? AND Id<>?', [$code, $ex['Id']])) $newCode = $code;
                if ($ex['Name'] !== $name || $newCode !== $ex['Code'] || (int)$ex['SysId'] !== $sys) { og_exec('UPDATE dbo.OGJO_Offices SET Name=?, SysId=?, Code=? WHERE Id=?', [$name, $sys ?: null, $newCode, $ex['Id']]); $updated++; }
            } else {
                // two MasterList offices with the same abbreviation: keep both, the second gets its MasterList id appended
                if (og_one('SELECT Id FROM dbo.OGJO_Offices WHERE Code=?', [$code])) $code = mb_substr($code, 0, 30).'-'.$sys;
                og_exec('INSERT dbo.OGJO_Offices(Code,Name,SysId) VALUES(?,?,?)', [$code, $name, $sys ?: null]);
                $added++;
            }
        }
    });
    jo_audit(null, null, $actor, 'offices_synced', "Office list synced from MasterList: $added added, $updated renamed");
    return ['added'=>$added, 'updated'=>$updated, 'total'=>count($rows)];
}
function jo_offices(bool $activeOnly = true): array {
    $rows = og_all('SELECT Id, Code, Name, SysId, IsActive, SortOrder FROM dbo.OGJO_Offices'.($activeOnly ? ' WHERE IsActive=1' : '').' ORDER BY SortOrder, Name');
    $stations = []; foreach (og_all('SELECT Id, OfficeId, Name FROM dbo.OGJO_Stations WHERE IsActive=1 ORDER BY Name') as $s) $stations[(int)$s['OfficeId']][] = ['id'=>(int)$s['Id'], 'name'=>$s['Name']];
    $funds = []; foreach (og_all('SELECT Id, OfficeId, Name FROM dbo.OGJO_Funds WHERE IsActive=1 ORDER BY Name') as $f) $funds[(int)$f['OfficeId']][] = ['id'=>(int)$f['Id'], 'name'=>$f['Name']];
    foreach ($rows as &$o) { $o['Id'] = (int)$o['Id']; $o['IsActive'] = (int)$o['IsActive']; $o['stations'] = $stations[$o['Id']] ?? []; $o['funds'] = $funds[$o['Id']] ?? []; }
    unset($o);
    return $rows;
}
function jo_office(int $id): array {
    $o = og_one('SELECT Id, Code, Name, IsActive FROM dbo.OGJO_Offices WHERE Id=?', [$id]);
    if (!$o) og_fail('Office not found.', 404);
    return $o;
}
function jo_og_office_id(): ?int {
    $code = jo_settings()['og_office_code'];
    $o = og_one('SELECT Id FROM dbo.OGJO_Offices WHERE Code=?', [$code]);
    return $o ? (int)$o['Id'] : null;
}
function jo_office_save(array $actor, array $d): array {
    $id = (int)($d['id'] ?? 0);
    $code = mb_strtoupper(jo_text($d, 'code', 40, true, 'the office code'));
    $name = jo_text($d, 'name', 200, true, 'the office name');
    $active = !empty($d['active']) ? 1 : 0;
    if ($id) { og_exec('UPDATE dbo.OGJO_Offices SET Code=?, Name=?, IsActive=? WHERE Id=?', [$code, $name, $active, $id]); }
    else {
        if (og_one('SELECT Id FROM dbo.OGJO_Offices WHERE Code=?', [$code])) og_fail('That office code already exists.', 409);
        $id = (int)og_one('INSERT dbo.OGJO_Offices(Code,Name) OUTPUT INSERTED.Id AS id VALUES(?,?)', [$code, $name])['id'];
    }
    jo_audit(null, null, $actor, 'office_saved', "Office $code — $name");
    return jo_office($id);
}
function jo_sub_save(array $actor, string $kind, array $d): array {
    $table = $kind === 'fund' ? 'OGJO_Funds' : 'OGJO_Stations';
    $officeId = og_id($d['officeId'] ?? null); jo_office($officeId);
    $name = jo_text($d, 'name', 160, true, $kind === 'fund' ? 'the fund name' : 'the station or unit name');
    $ex = og_one("SELECT Id FROM dbo.$table WHERE OfficeId=? AND Name=?", [$officeId, $name]);
    if ($ex) og_exec("UPDATE dbo.$table SET IsActive=1 WHERE Id=?", [$ex['Id']]);
    else og_exec("INSERT dbo.$table(OfficeId,Name) VALUES(?,?)", [$officeId, $name]);
    jo_audit(null, null, $actor, $kind.'_saved', ucfirst($kind)." “{$name}” under office #$officeId");
    return ['ok'=>true];
}
function jo_sub_delete(array $actor, string $kind, array $d): array {
    $table = $kind === 'fund' ? 'OGJO_Funds' : 'OGJO_Stations';
    $id = og_id($d['id'] ?? null);
    og_exec("UPDATE dbo.$table SET IsActive=0 WHERE Id=?", [$id]);
    jo_audit(null, null, $actor, $kind.'_removed', ucfirst($kind)." #$id removed from the list");
    return ['ok'=>true];
}
function jo_positions(string $q = ''): array {
    if ($q !== '') return array_column(og_all('SELECT TOP (12) Name FROM dbo.OGJO_Positions WHERE Name LIKE ? ORDER BY UsedCount DESC, Name', [og_like($q)]), 'Name');
    $used = array_column(og_all('SELECT TOP (40) Name FROM dbo.OGJO_Positions ORDER BY UsedCount DESC, Name'), 'Name');
    return array_values(array_unique(array_merge(JO_DEFAULT_POSITIONS, $used)));   // Support Staff and Laborer always first
}
function jo_position_touch(string $name): void {
    if ($name === '') return;
    og_exec('UPDATE dbo.OGJO_Positions SET UsedCount=UsedCount+1 WHERE Name=?', [$name]);
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Positions WHERE Name=?) INSERT dbo.OGJO_Positions(Name,UsedCount) VALUES(?,1)', [$name, $name]);
}

/* ======================================================================= persons */

function jo_name_key(string $full): string {
    $k = mb_strtoupper(trim($full));
    $k = preg_replace('/\s*-\s*(SUB|ON)\s*$/u', '', $k) ?? $k;                  // spreadsheet habit: "NAME- sub"
    $k = preg_replace('/[^\p{L}\p{N} ]/u', '', $k) ?? $k;
    $k = preg_replace('/\s+/', ' ', $k) ?? $k;
    return mb_substr(trim($k), 0, 200);
}
/** Best-effort split of "FIRST M. LAST [JR.]" into parts; the full name as typed is kept as the official value. */
function jo_split_name(string $full): array {
    $clean = trim(preg_replace('/\s+/', ' ', preg_replace('/\s*-\s*(sub|on)\s*$/iu', '', $full) ?? $full) ?? $full);
    $tokens = explode(' ', $clean);
    $ext = '';
    $last = end($tokens);
    if ($last !== false && preg_match('/^(JR\.?|SR\.?|II|III|IV)$/i', $last)) { $ext = array_pop($tokens); }
    $lastName = count($tokens) ? array_pop($tokens) : '';
    while (count($tokens) > 1 && preg_match('/^(DELA|DELOS|DELAS|DE|DEL|LA|LOS|SAN|SANTA|STA\.?|STO\.?|VAN|VON|MC|MAC)$/i', end($tokens))) $lastName = array_pop($tokens).' '.$lastName;   // compound surnames
    $middle = '';
    if (count($tokens) > 1 && preg_match('/^[A-Za-zÑñ]\.?$/u', end($tokens))) { $middle = array_pop($tokens); }
    return ['first'=>implode(' ', $tokens), 'middle'=>$middle, 'last'=>$lastName, 'ext'=>$ext, 'full'=>$clean];
}
function jo_person_row(array $p, bool $withSecrets = false): array {
    $out = [
        'Id'=>(int)$p['Id'], 'FullName'=>$p['FullName'], 'LastName'=>$p['LastName'], 'FirstName'=>$p['FirstName'], 'MiddleName'=>$p['MiddleName'], 'ExtName'=>$p['ExtName'],
        'Sex'=>$p['Sex'], 'BirthDate'=>$p['BirthDate'] ? substr((string)$p['BirthDate'], 0, 10) : '', 'Mobile'=>$p['Mobile'], 'Email'=>$p['Email'],
        'RegionCode'=>$p['RegionCode'], 'ProvCode'=>$p['ProvCode'], 'CityMunCode'=>$p['CityMunCode'], 'BrgyCode'=>$p['BrgyCode'], 'StreetAddress'=>$p['StreetAddress'], 'AddressText'=>$p['AddressText'],
        'Tin'=>$p['Tin'], 'PhilHealth'=>$p['PhilHealth'], 'PagIbig'=>$p['PagIbig'], 'Sss'=>$p['Sss'], 'BankName'=>$p['BankName'], 'BankLast4'=>$p['BankLast4'], 'HasBank'=>$p['BankAccountEnc'] !== null && $p['BankAccountEnc'] !== '',
        'EmergencyName'=>$p['EmergencyName'], 'EmergencyContact'=>$p['EmergencyContact'], 'HasPhoto'=>$p['HasPhoto'] ?? 0, 'HasIdScan'=>$p['HasIdScan'] ?? 0, 'IdScanName'=>$p['IdScanName'] ?? '',
        'IsOgCharged'=>(int)$p['IsOgCharged'], 'Notes'=>$p['Notes'], 'CreatedAt'=>$p['CreatedAt'], 'UpdatedAt'=>$p['UpdatedAt'], 'Version'=>(int)$p['Version'],
    ];
    return $out;
}
const JO_PERSON_COLS = 'p.Id, p.FullName, p.LastName, p.FirstName, p.MiddleName, p.ExtName, p.Sex, p.BirthDate, p.Mobile, p.Email, p.RegionCode, p.ProvCode, p.CityMunCode, p.BrgyCode, p.StreetAddress, p.AddressText,
    p.Tin, p.PhilHealth, p.PagIbig, p.Sss, p.BankAccountEnc, p.BankLast4, p.BankName, p.EmergencyName, p.EmergencyContact, CASE WHEN p.Photo IS NULL THEN 0 ELSE 1 END AS HasPhoto, CASE WHEN p.IdScan IS NULL THEN 0 ELSE 1 END AS HasIdScan, p.IdScanName,
    p.IsOgCharged, p.Notes, p.CreatedAt, p.UpdatedAt, p.Version';
function jo_person(int $id): array {
    $p = og_one('SELECT '.JO_PERSON_COLS.' FROM dbo.OGJO_Persons p WHERE p.Id=?', [$id]);
    if (!$p) og_fail('Person not found.', 404);
    return $p;
}
function jo_persons_list(array $q): array {
    $where = []; $params = [];
    $search = trim((string)($q['q'] ?? ''));
    if ($search !== '') { $where[] = '(p.FullName LIKE ? OR p.NameKey LIKE ? OR p.Mobile LIKE ?)'; $like = og_like($search); array_push($params, $like, og_like(jo_name_key($search)), $like); }
    if (($q['og'] ?? '') === '1') $where[] = 'p.IsOgCharged=1';
    if (($q['active'] ?? '') === '1') { $where[] = "EXISTS (SELECT 1 FROM dbo.OGJO_Orders o WHERE o.PersonId=p.Id AND o.Status='signed' AND o.EffectiveTo>=? )"; $params[] = jo_today(); }
    if (($q['missing'] ?? '') === 'bank') $where[] = 'p.IsOgCharged=1 AND p.BankAccountEnc IS NULL';
    $w = $where ? 'WHERE '.implode(' AND ', $where) : '';
    $size = max(10, min(200, (int)($q['pageSize'] ?? 50))); $page = max(1, (int)($q['page'] ?? 1));
    $total = (int)og_one("SELECT COUNT(*) AS n FROM dbo.OGJO_Persons p $w", $params)['n'];
    $rows = og_all("SELECT ".JO_PERSON_COLS.",
        (SELECT TOP (1) o.ControlNo FROM dbo.OGJO_Orders o WHERE o.PersonId=p.Id AND o.Status='signed' ORDER BY o.EffectiveTo DESC, o.Id DESC) AS LastControlNo,
        (SELECT TOP (1) o.EffectiveTo FROM dbo.OGJO_Orders o WHERE o.PersonId=p.Id AND o.Status='signed' ORDER BY o.EffectiveTo DESC, o.Id DESC) AS LastEffectiveTo,
        (SELECT TOP (1) COALESCE(f.Code, NULLIF(o.OfficeText, N'')) FROM dbo.OGJO_Orders o LEFT JOIN dbo.OGJO_Offices f ON f.Id=o.OfficeId WHERE o.PersonId=p.Id AND o.Status='signed' ORDER BY o.EffectiveTo DESC, o.Id DESC) AS LastOffice,
        (SELECT TOP (1) o.Position FROM dbo.OGJO_Orders o WHERE o.PersonId=p.Id AND o.Status='signed' ORDER BY o.EffectiveTo DESC, o.Id DESC) AS LastPosition
        FROM dbo.OGJO_Persons p $w ORDER BY p.LastName, p.FirstName, p.FullName OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($params, [($page - 1) * $size, $size]));
    $out = [];
    foreach ($rows as $r) { $x = jo_person_row($r); $x['LastControlNo'] = $r['LastControlNo']; $x['LastEffectiveTo'] = $r['LastEffectiveTo'] ? substr((string)$r['LastEffectiveTo'], 0, 10) : ''; $x['LastOffice'] = $r['LastOffice']; $x['LastPosition'] = $r['LastPosition']; $out[] = $x; }
    return ['rows'=>$out, 'total'=>$total, 'page'=>$page, 'pageSize'=>$size];
}
function jo_person_detail(int $id): array {
    $p = jo_person_row(jo_person($id));
    $p['orders'] = array_map('jo_order_row', og_all(jo_order_select()." WHERE o.PersonId=? ORDER BY o.EffectiveFrom DESC, o.Id DESC", [$id]));
    $p['compliance'] = og_all('SELECT Period, DtrAt, DtrBy, ArAt, ArBy, Note FROM dbo.OGJO_Compliance WHERE PersonId=? ORDER BY Period DESC', [$id]);
    $p['history'] = og_all('SELECT TOP (40) Id, OrderId, ActorName, ActionName, Summary, CreatedAt FROM dbo.OGJO_Audit WHERE PersonId=? ORDER BY Id DESC', [$id]);
    return $p;
}
function jo_person_save(array $actor, array $d): array {
    $id = (int)($d['id'] ?? 0);
    $full = jo_text($d, 'fullName', 200, true, 'the full name');
    $parts = jo_split_name($full);
    $v = [
        'FullName'=>mb_strtoupper($parts['full']), 'LastName'=>mb_strtoupper(jo_text($d, 'lastName', 80) ?: $parts['last']), 'FirstName'=>mb_strtoupper(jo_text($d, 'firstName', 80) ?: $parts['first']),
        'MiddleName'=>mb_strtoupper(jo_text($d, 'middleName', 80) ?: $parts['middle']), 'ExtName'=>mb_strtoupper(jo_text($d, 'extName', 20) ?: $parts['ext']),
        'NameKey'=>jo_name_key($full), 'Sex'=>in_array($d['sex'] ?? '', ['Male', 'Female'], true) ? $d['sex'] : '', 'BirthDate'=>jo_date($d['birthDate'] ?? '', 'birth date', false),
        'Mobile'=>jo_text($d, 'mobile', 40), 'Email'=>jo_text($d, 'email', 160),
        'RegionCode'=>jo_text($d, 'regionCode', 12), 'ProvCode'=>jo_text($d, 'provCode', 12), 'CityMunCode'=>jo_text($d, 'cityMunCode', 12), 'BrgyCode'=>jo_text($d, 'brgyCode', 12),
        'StreetAddress'=>jo_text($d, 'streetAddress', 200), 'AddressText'=>jo_text($d, 'addressText', 300),
        'Tin'=>jo_text($d, 'tin', 30), 'PhilHealth'=>jo_text($d, 'philHealth', 30), 'PagIbig'=>jo_text($d, 'pagIbig', 30), 'Sss'=>jo_text($d, 'sss', 30),
        'BankName'=>jo_text($d, 'bankName', 60) ?: 'Landbank', 'EmergencyName'=>jo_text($d, 'emergencyName', 120), 'EmergencyContact'=>jo_text($d, 'emergencyContact', 80),
        'IsOgCharged'=>!empty($d['isOgCharged']) ? 1 : 0, 'Notes'=>jo_text($d, 'notes', 1000),
    ];
    if ($v['Email'] !== '' && !filter_var($v['Email'], FILTER_VALIDATE_EMAIL)) og_fail('The email address does not look right.', 422);
    // Landbank account: only replaced when a new number is typed; blank keeps the stored one, "clear" removes it.
    $bank = isset($d['bankAccount']) && is_scalar($d['bankAccount']) ? preg_replace('/[^\d]/', '', (string)$d['bankAccount']) : '';
    $clearBank = !empty($d['clearBank']);
    if ($bank !== '' && (strlen($bank) < 8 || strlen($bank) > 20)) og_fail('The bank account number should have 8 to 20 digits.', 422);
    return og_tx(function () use ($actor, $id, $v, $bank, $clearBank) {
        if ($id) {
            $before = og_one('SELECT Id, Version, BankLast4 FROM dbo.OGJO_Persons WITH(UPDLOCK,HOLDLOCK) WHERE Id=?', [$id]);
            if (!$before) og_fail('Person not found.', 404);
            $set = implode(', ', array_map(fn($k) => "$k=?", array_keys($v)));
            og_exec("UPDATE dbo.OGJO_Persons SET $set, UpdatedAt=SYSUTCDATETIME(), Version=Version+1 WHERE Id=?", array_merge(array_values($v), [$id]));
            jo_audit(null, $id, $actor, 'person_updated', 'Profile updated — '.$v['FullName']);
        } else {
            $cols = implode(',', array_keys($v)); $marks = implode(',', array_fill(0, count($v), '?'));
            $id = (int)og_one("INSERT dbo.OGJO_Persons($cols) OUTPUT INSERTED.Id AS id VALUES($marks)", array_values($v))['id'];
            jo_audit(null, $id, $actor, 'person_created', 'Profile created — '.$v['FullName']);
        }
        if ($bank !== '') {
            og_exec('UPDATE dbo.OGJO_Persons SET BankAccountEnc=?, BankLast4=? WHERE Id=?', [jo_seal($bank), substr($bank, -4), $id]);
            jo_audit(null, $id, $actor, 'bank_set', 'Bank account number recorded (ending '.substr($bank, -4).')');
        } elseif ($clearBank) {
            og_exec('UPDATE dbo.OGJO_Persons SET BankAccountEnc=NULL, BankLast4=N\'\' WHERE Id=?', [$id]);
            jo_audit(null, $id, $actor, 'bank_cleared', 'Bank account number removed');
        }
        return jo_person_detail($id);
    });
}
/** Reveals the full bank account number — every reveal is written to the audit trail. */
function jo_bank_reveal(array $actor, int $id): array {
    $p = jo_person($id);
    $n = jo_open($p['BankAccountEnc']);
    jo_audit(null, $id, $actor, 'bank_revealed', 'Bank account number viewed by '.$actor['name']);
    return ['account'=>$n, 'bank'=>$p['BankName']];
}
function jo_person_file_save(array $actor, int $id, string $kind, string $name, string $type, string $bytes): array {
    jo_person($id);
    if (strlen($bytes) > JO_MAX_UPLOAD) og_fail('The file is larger than 6 MB.', 413);
    $okTypes = $kind === 'photo' ? ['image/jpeg', 'image/png', 'image/webp'] : ['image/jpeg', 'image/png', 'image/webp', 'application/pdf'];
    $type = jo_sniff($bytes);
    if (!in_array($type, $okTypes, true)) og_fail($kind === 'photo' ? 'The photo must be a JPG, PNG or WebP image.' : 'The ID scan must be a JPG, PNG, WebP or PDF file.', 422);
    if ($kind === 'photo') og_exec('UPDATE dbo.OGJO_Persons SET Photo=?, PhotoType=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [[$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')], $type, $id]);
    else og_exec('UPDATE dbo.OGJO_Persons SET IdScan=?, IdScanType=?, IdScanName=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [[$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')], $type, mb_substr($name, 0, 160), $id]);
    jo_audit(null, $id, $actor, $kind === 'photo' ? 'photo_saved' : 'idscan_saved', ($kind === 'photo' ? 'Photo' : 'ID scan').' uploaded');
    return jo_person_detail($id);
}
function jo_sniff(string $b): string {
    if (str_starts_with($b, "\xFF\xD8\xFF")) return 'image/jpeg';
    if (str_starts_with($b, "\x89PNG")) return 'image/png';
    if (str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP') return 'image/webp';
    if (str_starts_with($b, '%PDF')) return 'application/pdf';
    if (str_starts_with($b, "PK\x03\x04")) return 'application/zip';
    return 'application/octet-stream';
}

/* ======================================================================= PSGC address lookups (philippines DB) */

function jo_psgc(string $what, string $code): array {
    $db = jo_psgc_db();
    if (!$db) return [];
    switch ($what) {
        case 'regions':   return jo_ext_all($db, 'SELECT regCode AS code, regDesc AS name FROM dbo.refregion ORDER BY regDesc');
        case 'provinces': return jo_ext_all($db, 'SELECT provCode AS code, provDesc AS name FROM dbo.refprovince WHERE regCode=? ORDER BY provDesc', [$code]);
        case 'cities':    return jo_ext_all($db, 'SELECT citymunCode AS code, citymunDesc AS name FROM dbo.refcitymun WHERE provCode=? ORDER BY citymunDesc', [$code]);
        case 'barangays': return jo_ext_all($db, 'SELECT brgyCode AS code, brgyDesc AS name FROM dbo.refbrgy WHERE citymunCode=? ORDER BY brgyDesc', [$code]);
    }
    return [];
}

/* ======================================================================= binary helpers */

function jo_bin(string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
function jo_blob(string $sql, array $params): ?string {
    $st = og_query($sql, $params);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) og_sql_error('fetch file');
        if ($has === null) return null;
        $data = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        return $data === false ? null : ($data ?? '');
    } finally { sqlsrv_free_stmt($st); }
}

/* ======================================================================= orders */

function jo_order_select(): string {
    return "SELECT o.Id, o.Yr, o.Seq, o.ControlNo, o.TempNo, o.PersonId, p.FullName, p.LastName, p.IsOgCharged, o.Position, o.OfficeId, f.Code AS OfficeCode, COALESCE(NULLIF(o.OfficeText, N''), f.Name, N'') AS OfficeName, o.Station,
        o.FundOfficeId, g.Code AS FundCode, COALESCE(NULLIF(o.FundOfficeText, N''), g.Name, N'') AS FundOffice, o.FundName, o.OfficeText, o.FundOfficeText,
        o.OrderDate, o.EffectiveFrom, o.EffectiveTo, o.Status, o.SignatureMode, o.Remarks, o.ImportRemarks, o.RenewalOfId, o.IsImported, o.CreatedBy, o.CreatedByName, o.CreatedAt, o.SubmittedAt, o.ApprovedByName, o.ApprovedAt, o.SignedAt, o.EndedAt, o.EndedByName,
        CASE WHEN o.Pdf IS NULL THEN 0 ELSE 1 END AS HasPdf, o.PdfSigned, o.Version
        FROM dbo.OGJO_Orders o JOIN dbo.OGJO_Persons p ON p.Id=o.PersonId LEFT JOIN dbo.OGJO_Offices f ON f.Id=o.OfficeId LEFT JOIN dbo.OGJO_Offices g ON g.Id=o.FundOfficeId";
}
function jo_order_row(array $r): array {
    foreach (['OrderDate', 'EffectiveFrom', 'EffectiveTo'] as $k) $r[$k] = $r[$k] ? substr((string)$r[$k], 0, 10) : '';
    foreach (['Id', 'Yr', 'PersonId', 'OfficeId', 'FundOfficeId', 'IsOgCharged', 'IsImported', 'HasPdf', 'PdfSigned', 'Version'] as $k) $r[$k] = (int)($r[$k] ?? 0);
    $r['Seq'] = $r['Seq'] === null ? null : (int)$r['Seq'];
    // Typed offices: when the text matches no office there is no code, so lists show the typed text instead.
    $r['OfficeLinked'] = $r['OfficeCode'] !== null; $r['FundLinked'] = $r['FundCode'] !== null;
    if ($r['OfficeCode'] === null) $r['OfficeCode'] = $r['OfficeName'];
    if ($r['FundCode'] === null) $r['FundCode'] = $r['FundOffice'];
    $r['Number'] = $r['ControlNo'] ?: $r['TempNo'];
    if (($r['LastName'] ?? '') === '') $r['LastName'] = mb_strtoupper(jo_split_name((string)$r['FullName'])['last']);
    $r['StatusLabel'] = JO_STATUS[$r['Status']] ?? $r['Status'];
    $r['Active'] = $r['Status'] === 'signed' && $r['EffectiveTo'] >= jo_today();
    $r['ReportTo'] = $r['OfficeName'].($r['Station'] !== '' ? ' - '.$r['Station'] : '');
    return $r;
}
function jo_order(int $id): array {
    $r = og_one(jo_order_select()." WHERE o.Id=?", [$id]);
    if (!$r) og_fail('Job order not found.', 404);
    return jo_order_row($r);
}
function jo_order_lock(int $id): array {
    $r = og_one('SELECT * FROM dbo.OGJO_Orders WITH(UPDLOCK,HOLDLOCK) WHERE Id=?', [$id]);
    if (!$r) og_fail('Job order not found.', 404);
    return $r;
}
function jo_counts(array $roles): array {
    $today = jo_today(); $period = jo_now()->format('Y-m');
    $c = og_one("SELECT
        SUM(CASE WHEN Status='draft' THEN 1 ELSE 0 END) AS drafts,
        SUM(CASE WHEN Status='for_approval' THEN 1 ELSE 0 END) AS for_approval,
        SUM(CASE WHEN Status='signed' AND EffectiveTo>=? THEN 1 ELSE 0 END) AS active,
        SUM(CASE WHEN Status='signed' AND SignatureMode='pending' THEN 1 ELSE 0 END) AS unsigned_pdf,
        SUM(CASE WHEN Status='signed' AND EffectiveTo>=CAST(? AS date) AND EffectiveTo<=DATEADD(day, 30, CAST(? AS date)) THEN 1 ELSE 0 END) AS ending_soon,
        SUM(CASE WHEN Yr=? THEN 1 ELSE 0 END) AS this_year,
        SUM(CASE WHEN Status IN ('signed','ended') AND IsImported=0 AND ControlNo IS NOT NULL AND CAST(DATEADD(hour, 8, ApprovedAt) AS date)=CAST(? AS date) THEN 1 ELSE 0 END) AS approved_today
        FROM dbo.OGJO_Orders", [$today, $today, $today, (int)substr($today, 0, 4), $today]);
    $d = og_one('SELECT COUNT(*) AS n, SUM(CASE WHEN DtrAt IS NULL THEN 1 ELSE 0 END) AS dtr_missing, SUM(CASE WHEN ArAt IS NULL THEN 1 ELSE 0 END) AS ar_missing FROM dbo.OGJO_Compliance WHERE Period=?', [$period]);
    return ['drafts'=>(int)$c['drafts'], 'for_approval'=>(int)$c['for_approval'], 'active'=>(int)$c['active'], 'unsigned_pdf'=>(int)$c['unsigned_pdf'], 'ending_soon'=>(int)$c['ending_soon'], 'this_year'=>(int)$c['this_year'], 'approved_today'=>(int)$c['approved_today'],
        'period'=>$period, 'dtr_total'=>(int)$d['n'], 'dtr_missing'=>(int)$d['dtr_missing'], 'ar_missing'=>(int)$d['ar_missing']];
}
/** LIKE pattern for "starts with". */
function jo_like_start(string $v): string { return substr(og_like($v), 1); }
/** WHERE clause of the order lists (tab + filters), shared by the list, the print copy and the export. Returns [sql, params]. */
function jo_list_where(array $q): array {
    $where = []; $params = [];
    $tab = (string)($q['tab'] ?? 'all');
    $today = jo_today();
    switch ($tab) {
        case 'drafts':   $where[] = "o.Status='draft'"; break;
        case 'approval': $where[] = "o.Status='for_approval'"; break;
        case 'approved': $where[] = "o.Status IN ('signed','ended') AND o.IsImported=0 AND o.ControlNo IS NOT NULL"; break;   // approved and generated by OG
        case 'active':   $where[] = "o.Status='signed' AND o.EffectiveTo>=?"; $params[] = $today; break;
        case 'ending':   $where[] = "o.Status='signed' AND o.EffectiveTo>=CAST(? AS date) AND o.EffectiveTo<=DATEADD(day, 30, CAST(? AS date))"; array_push($params, $today, $today); break;
        case 'ended':    $where[] = "(o.Status IN ('ended','cancelled') OR (o.Status='signed' AND o.EffectiveTo<?))"; $params[] = $today; break;
        case 'unsigned': $where[] = "o.Status='signed' AND o.SignatureMode='pending'"; break;
    }
    if (($q['year'] ?? '') !== '' && ctype_digit((string)$q['year'])) { $where[] = 'o.Yr=?'; $params[] = (int)$q['year']; }
    // office filters: an office id (from a list) or typed text (matches the typed office, the linked office's name or code)
    foreach (['office'=>['o.OfficeId', 'o.OfficeText', 'f'], 'fund'=>['o.FundOfficeId', 'o.FundOfficeText', 'g']] as $k => [$idCol, $textCol, $alias]) {
        $v = trim((string)($q[$k] ?? ''));
        if ($v === '') continue;
        if (ctype_digit($v)) { $where[] = "$idCol=?"; $params[] = (int)$v; continue; }
        $like = og_like($v);
        $where[] = "($textCol LIKE ? OR $alias.Name LIKE ? OR $alias.Code=?".($k === 'fund' ? ' OR o.FundName LIKE ?' : ' OR o.Station LIKE ?').')';
        array_push($params, $like, $like, $v, $like);
    }
    if (($q['og'] ?? '') === '1') $where[] = 'p.IsOgCharged=1';
    $surname = trim((string)($q['surname'] ?? ''));
    if ($surname !== '') { $where[] = "(p.LastName LIKE ? OR (p.LastName=N'' AND p.FullName LIKE ?))"; array_push($params, jo_like_start(mb_strtoupper($surname)), og_like(' '.mb_strtoupper($surname))); }
    $letter = strtoupper(trim((string)($q['letter'] ?? '')));
    if (preg_match('/^[A-Z]$/', $letter)) { $where[] = "COALESCE(NULLIF(p.LastName, N''), p.FullName) LIKE ?"; $params[] = $letter.'%'; }
    if (($q['position'] ?? '') !== '') { $where[] = 'o.Position LIKE ?'; $params[] = og_like(trim((string)$q['position'])); }
    if (($q['status'] ?? '') !== '' && isset(JO_STATUS[$q['status']])) { $where[] = 'o.Status=?'; $params[] = (string)$q['status']; }
    if (($q['sign'] ?? '') !== '' && isset(JO_SIGN[$q['sign']])) { $where[] = 'o.SignatureMode=?'; $params[] = (string)$q['sign']; }
    if (($q['createdBy'] ?? '') !== '') { $where[] = 'o.CreatedByName LIKE ?'; $params[] = og_like(trim((string)$q['createdBy'])); }
    // dates: which date, from, to (inclusive). "period" = the order is in force on any day of the range.
    $from = jo_date($q['from'] ?? '', 'the "from" date', false); $to = jo_date($q['to'] ?? '', 'the "to" date', false);
    if ($from || $to) {
        $field = (string)($q['dateField'] ?? 'period');
        if ($field === 'period') {
            if ($to) { $where[] = 'o.EffectiveFrom<=?'; $params[] = $to; }
            if ($from) { $where[] = 'o.EffectiveTo>=?'; $params[] = $from; }
        } else {
            $col = ['order'=>'o.OrderDate', 'start'=>'o.EffectiveFrom', 'end'=>'o.EffectiveTo', 'approved'=>'CAST(DATEADD(hour, 8, o.ApprovedAt) AS date)', 'sent'=>'CAST(DATEADD(hour, 8, o.SubmittedAt) AS date)', 'created'=>'CAST(DATEADD(hour, 8, o.CreatedAt) AS date)'][$field] ?? 'o.OrderDate';
            if ($from) { $where[] = "$col>=?"; $params[] = $from; }
            if ($to) { $where[] = "$col<=?"; $params[] = $to; }
        }
    }
    $search = trim((string)($q['q'] ?? ''));
    if ($search !== '') {
        $like = og_like($search);
        $where[] = '(p.FullName LIKE ? OR p.NameKey LIKE ? OR o.ControlNo LIKE ? OR o.TempNo LIKE ? OR o.Position LIKE ? OR o.Station LIKE ? OR f.Name LIKE ? OR f.Code LIKE ? OR o.OfficeText LIKE ? OR o.FundOfficeText LIKE ? OR o.FundName LIKE ?)';
        array_push($params, $like, og_like(jo_name_key($search)), $like, $like, $like, $like, $like, $like, $like, $like, $like);
    }
    if (!empty($q['ids'])) {   // a chosen set (print / export of the ticked rows)
        $ids = array_values(array_unique(array_filter(array_map('intval', is_array($q['ids']) ? $q['ids'] : explode(',', (string)$q['ids'])))));
        if (!$ids) og_fail('Choose at least one order.', 422);
        if (count($ids) > 1000) og_fail('Choose at most 1,000 orders.', 422);
        $where[] = 'o.Id IN ('.implode(',', $ids).')';   // integers only
    }
    return [$where ? 'WHERE '.implode(' AND ', $where) : '', $params];
}
const JO_SORTS = [
    'number'=>'o.Yr DESC, ISNULL(o.Seq, 2147483647) DESC, o.Id DESC', 'number_asc'=>'o.Yr, ISNULL(o.Seq, 2147483647), o.Id',
    'surname'=>"COALESCE(NULLIF(p.LastName, N''), p.FullName), p.FirstName, p.FullName, o.Id", 'surname_desc'=>"COALESCE(NULLIF(p.LastName, N''), p.FullName) DESC, p.FirstName DESC, o.Id",
    'name'=>'p.FullName, o.Id', 'date'=>'o.OrderDate DESC, o.Id DESC', 'ending'=>'o.EffectiveTo, p.FullName', 'start'=>'o.EffectiveFrom, p.FullName',
    'office'=>"COALESCE(NULLIF(o.OfficeText, N''), f.Name), o.Station, COALESCE(NULLIF(p.LastName, N''), p.FullName), p.FirstName",
    'fund'=>"COALESCE(NULLIF(o.FundOfficeText, N''), g.Name), COALESCE(NULLIF(p.LastName, N''), p.FullName), p.FirstName",
    'submitted'=>'o.SubmittedAt, o.Id', 'approved'=>'o.ApprovedAt DESC, ISNULL(o.Seq, 2147483647) DESC', 'position'=>"o.Position, COALESCE(NULLIF(p.LastName, N''), p.FullName)",
];
function jo_list_order(array $q): string {
    $tab = (string)($q['tab'] ?? 'all');
    return JO_SORTS[$q['sort'] ?? ''] ?? match ($tab) { 'approval' => JO_SORTS['submitted'], 'ending' => JO_SORTS['ending'], 'approved' => JO_SORTS['approved'], default => JO_SORTS['number'] };
}
const JO_LIST_FROM = 'FROM dbo.OGJO_Orders o JOIN dbo.OGJO_Persons p ON p.Id=o.PersonId LEFT JOIN dbo.OGJO_Offices f ON f.Id=o.OfficeId LEFT JOIN dbo.OGJO_Offices g ON g.Id=o.FundOfficeId';
function jo_list(array $roles, array $q): array {
    [$w, $params] = jo_list_where($q);
    $tab = (string)($q['tab'] ?? 'all');
    $order = jo_list_order($q);
    $size = max(10, min(500, (int)($q['pageSize'] ?? 50))); $page = max(1, (int)($q['page'] ?? 1));
    $total = (int)og_one('SELECT COUNT(*) AS n '.JO_LIST_FROM." $w", $params)['n'];
    $rows = og_all(jo_order_select()." $w ORDER BY $order OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($params, [($page - 1) * $size, $size]));
    return ['rows'=>array_map('jo_order_row', $rows), 'total'=>$total, 'page'=>$page, 'pageSize'=>$size, 'tab'=>$tab];
}
/** Every order matching the list filters (no paging), for the print copy and the export. */
function jo_list_all(array $q, int $max = 1000): array {
    [$w, $params] = jo_list_where($q);
    $n = (int)og_one('SELECT COUNT(*) AS n '.JO_LIST_FROM." $w", $params)['n'];
    if ($n > $max) og_fail("That is $n orders — narrow the filters to at most ".number_format($max).'.', 422);
    return array_map('jo_order_row', og_all(jo_order_select()." $w ORDER BY ".jo_list_order($q), $params));
}
function jo_detail(int $id): array {
    $o = jo_order($id);
    $o['person'] = jo_person_row(jo_person($o['PersonId']));
    $o['history'] = og_all('SELECT Id, ActorName, ActionName, Summary, CreatedAt FROM dbo.OGJO_Audit WHERE OrderId=? ORDER BY Id', [$id]);
    $o['previous'] = $o['RenewalOfId'] ? og_one('SELECT Id, ControlNo, EffectiveFrom, EffectiveTo FROM dbo.OGJO_Orders WHERE Id=?', [$o['RenewalOfId']]) : null;
    $o['renewedBy'] = og_one('SELECT TOP (1) Id, ControlNo, TempNo, Status, EffectiveFrom, EffectiveTo FROM dbo.OGJO_Orders WHERE RenewalOfId=? ORDER BY Id DESC', [$id]);
    return $o;
}
/** Validates a draft from the form. Returns column values ready for INSERT/UPDATE. */
/** Finds the office a typed name refers to: same name or code, or text starting with the code ("OG MOOE" → OG). Null if none. */
function jo_match_office(string $text): ?int {
    $t = mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $text) ?? $text));
    if ($t === '') return null;
    static $offices = null;
    if ($offices === null) {   // same list as the form's suggestions; longest code first so "PGSO" wins over "PG"
        $offices = og_all('SELECT Id, Code, Name FROM dbo.OGJO_Offices WHERE IsActive=1');
        usort($offices, fn($a, $b) => mb_strlen((string)$b['Code']) <=> mb_strlen((string)$a['Code']));
    }
    foreach ($offices as $o) if (mb_strtoupper(trim((string)$o['Name'])) === $t || mb_strtoupper(trim((string)$o['Code'])) === $t) return (int)$o['Id'];
    foreach ($offices as $o) { $c = mb_strtoupper(trim((string)$o['Code'])); if ($c !== '' && preg_match('/^'.preg_quote($c, '/').'([\s\-–—:,(]|$)/u', $t)) return (int)$o['Id']; }
    return null;
}
/** Validates a draft from the form. Returns column values ready for INSERT/UPDATE (without the person). */
function jo_order_input(array $d): array {
    // "Report to (office)" and "Charged to (fund office)" are typed. Older callers may still send an office id.
    $officeText = jo_text($d, 'officeText', 200);
    if ($officeText === '' && !empty($d['officeId'])) $officeText = (string)jo_office(og_id($d['officeId']))['Name'];
    if ($officeText === '') og_fail('Type the office the job order reports to.', 422);
    $fundText = jo_text($d, 'fundOfficeText', 200);
    if ($fundText === '' && !empty($d['fundOfficeId'])) $fundText = (string)jo_office(og_id($d['fundOfficeId']))['Name'];
    if ($fundText === '') og_fail('Type the office the job order is charged to.', 422);
    $position = jo_text($d, 'position', 120, true, 'the position');
    $station = jo_text($d, 'station', 160);
    $fundName = jo_text($d, 'fundName', 200) ?: $fundText;
    $from = jo_date($d['effectiveFrom'] ?? '', 'start of the period');
    $to = jo_date($d['effectiveTo'] ?? '', 'end of the period');
    if ($to < $from) og_fail('The end of the period is before its start.', 422);
    if ((int)substr($to, 0, 4) - (int)substr($from, 0, 4) > 1) og_fail('A job order period cannot span more than two calendar years.', 422);
    $orderDate = jo_date($d['orderDate'] ?? $from, 'date of the order');
    $yr = (int)substr($orderDate, 0, 4);
    if ($yr < 2020 || $yr > (int)substr(jo_today(), 0, 4) + 1) og_fail('The date of the order is outside the allowed years.', 422);
    return ['Yr'=>$yr, 'Position'=>$position, 'OfficeId'=>jo_match_office($officeText), 'OfficeText'=>$officeText, 'Station'=>$station,
        'FundOfficeId'=>jo_match_office($fundText), 'FundOfficeText'=>$fundText, 'FundName'=>$fundName,
        'OrderDate'=>$orderDate, 'EffectiveFrom'=>$from, 'EffectiveTo'=>$to, 'Remarks'=>jo_text($d, 'remarks', 1000), 'RenewalOfId'=>!empty($d['renewalOfId']) ? og_id($d['renewalOfId']) : null];
}
/** The people of a new batch: picked from Personnel ({id}) or typed new names ({name}) — a new name gets a basic profile,
 *  unless someone with the same name already exists (then that person is used). Returns [personId => FullName]. */
function jo_batch_persons(array $actor, array $d): array {
    $list = $d['persons'] ?? null;
    if (!is_array($list) || !$list) { if (!empty($d['personId'])) $list = [['id'=>$d['personId']]]; else og_fail('Add at least one name.', 422); }
    if (count($list) > 200) og_fail('Add at most 200 names at a time.', 422);
    $out = [];
    foreach ($list as $item) {
        if (!is_array($item)) og_fail('Check the list of names.', 422);
        if (!empty($item['id'])) { $p = jo_person(og_id($item['id'])); $out[(int)$p['Id']] = $p['FullName']; continue; }
        $name = trim(preg_replace('/\s+/u', ' ', (string)($item['name'] ?? '')) ?? '');
        if (mb_strlen($name) < 3) og_fail('Type the full name of each new person.', 422);
        if (mb_strlen($name) > 200) og_fail('A name is too long: '.mb_substr($name, 0, 40).'…', 422);
        $key = jo_name_key($name);
        $ex = og_one('SELECT Id, FullName FROM dbo.OGJO_Persons WHERE NameKey=?', [$key]);
        if ($ex) { $out[(int)$ex['Id']] = $ex['FullName']; continue; }
        $p = jo_split_name($name);
        $pid = (int)og_one('INSERT dbo.OGJO_Persons(FullName,LastName,FirstName,MiddleName,ExtName,NameKey) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?)',
            [mb_strtoupper($p['full']), mb_strtoupper($p['last']), mb_strtoupper($p['first']), mb_strtoupper($p['middle']), mb_strtoupper($p['ext']), $key])['id'];
        jo_audit(null, $pid, $actor, 'person_created', 'Basic profile created from a new job order — '.mb_strtoupper($p['full']).' (complete it in Personnel)');
        $out[$pid] = mb_strtoupper($p['full']);
    }
    return $out;
}
function jo_next_temp(int $yr): string {
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Sequences WHERE Yr=?) INSERT dbo.OGJO_Sequences(Yr) VALUES(?)', [$yr, $yr]);
    og_exec('UPDATE dbo.OGJO_Sequences SET LastTemp=LastTemp+1 WHERE Yr=?', [$yr]);
    $n = (int)og_one('SELECT LastTemp FROM dbo.OGJO_Sequences WHERE Yr=?', [$yr])['LastTemp'];
    return sprintf('TMP-%d-%05d', $yr, $n);
}
/** Next control number of the year — atomic; the row lock serialises concurrent approvals. */
function jo_next_seq(int $yr): int {
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Sequences WHERE Yr=?) INSERT dbo.OGJO_Sequences(Yr) VALUES(?)', [$yr, $yr]);
    og_exec('UPDATE dbo.OGJO_Sequences SET LastSeq=LastSeq+1 WHERE Yr=?', [$yr]);
    return (int)og_one('SELECT LastSeq FROM dbo.OGJO_Sequences WITH(UPDLOCK) WHERE Yr=?', [$yr])['LastSeq'];
}
function jo_control_no(int $yr, int $seq): string { return sprintf('%04d-%d', $seq, $yr); }
/** Saves one draft (edit), or creates one draft per person for a new batch — same details for everyone, separate numbers. */
function jo_order_save(array $actor, array $d): array {
    $id = (int)($d['id'] ?? 0);
    $v = jo_order_input($d);
    $res = og_tx(function () use ($actor, $id, $v, $d) {
        if ($id) {
            $v['PersonId'] = og_id($d['personId'] ?? null); jo_person($v['PersonId']);
            $cur = jo_order_lock($id);
            if (!in_array($cur['Status'], ['draft', 'for_approval'], true)) og_fail('Only drafts and orders awaiting approval can be edited.', 409);
            if ((int)$cur['Yr'] !== $v['Yr']) { $v['TempNo'] = jo_next_temp($v['Yr']); }
            $set = implode(', ', array_map(fn($k) => "$k=?", array_keys($v)));
            og_exec("UPDATE dbo.OGJO_Orders SET $set, Version=Version+1 WHERE Id=?", array_merge(array_values($v), [$id]));
            jo_audit($id, $v['PersonId'], $actor, 'order_edited', 'Draft edited');
            return ['ids'=>[$id]];
        }
        $persons = jo_batch_persons($actor, $d);
        // Someone already holding a draft, pending or signed order for an overlapping period is flagged first.
        if (empty($d['allowOverlap'])) {
            $marks = implode(',', array_fill(0, count($persons), '?'));
            $hits = og_all("SELECT p.FullName, o.ControlNo, o.TempNo, o.EffectiveFrom, o.EffectiveTo FROM dbo.OGJO_Orders o JOIN dbo.OGJO_Persons p ON p.Id=o.PersonId
                WHERE o.PersonId IN ($marks) AND o.Status IN ('draft','for_approval','signed') AND o.EffectiveFrom<=? AND o.EffectiveTo>=? ORDER BY p.FullName",
                array_merge(array_keys($persons), [$v['EffectiveTo'], $v['EffectiveFrom']]));
            if ($hits) og_fail('Already has a job order for these dates: '.implode('; ', array_map(fn($h) => $h['FullName'].' ('.($h['ControlNo'] ?: $h['TempNo']).', '.substr((string)$h['EffectiveFrom'], 0, 10).' to '.substr((string)$h['EffectiveTo'], 0, 10).')', $hits))
                .'. Remove the name, or tick "Create anyway".', 409);
        }
        $ids = [];
        foreach ($persons as $pid => $name) {
            $row = $v + ['PersonId'=>$pid, 'TempNo'=>jo_next_temp($v['Yr']), 'CreatedBy'=>(string)$actor['id'], 'CreatedByName'=>mb_substr((string)$actor['name'], 0, 160)];
            $cols = implode(',', array_keys($row)); $q = implode(',', array_fill(0, count($row), '?'));
            $oid = (int)og_one("INSERT dbo.OGJO_Orders($cols) OUTPUT INSERTED.Id AS id VALUES($q)", array_values($row))['id'];
            jo_audit($oid, $pid, $actor, 'order_drafted', 'Draft created ('.$row['TempNo'].') — '.$v['Position'].', '.jo_long_date($v['EffectiveFrom']).' to '.jo_long_date($v['EffectiveTo'])
                .(count($persons) > 1 ? ' · batch of '.count($persons) : ''));
            $ids[] = $oid;
        }
        return ['ids'=>$ids];
    });
    if (count($res['ids']) === 1) return jo_detail($res['ids'][0]) + ['ids'=>$res['ids'], 'created'=>$id ? 0 : 1];
    return ['ids'=>$res['ids'], 'created'=>count($res['ids'])];
}
function jo_order_submit(array $actor, array $ids): array {
    $done = 0;
    og_tx(function () use ($actor, $ids, &$done) {
        foreach ($ids as $id) {
            $cur = jo_order_lock($id);
            if ($cur['Status'] !== 'draft') continue;
            og_exec("UPDATE dbo.OGJO_Orders SET Status='for_approval', SubmittedAt=SYSUTCDATETIME(), Version=Version+1 WHERE Id=?", [$id]);
            jo_audit($id, (int)$cur['PersonId'], $actor, 'order_submitted', 'Sent for the Governor\'s approval');
            $done++;
        }
        if ($done) notify_event('jo_for_approval', [['OGJO', ['approver']]], count($ids) === 1 ? (int)$ids[0] : null, 'jo-approval', ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null, null, $done);
    });
    return ['submitted'=>$done];
}
function jo_order_return(array $actor, int $id, string $note): array {
    return og_tx(function () use ($actor, $id, $note) {
        $cur = jo_order_lock($id);
        if ($cur['Status'] !== 'for_approval') og_fail('Only orders awaiting approval can be returned.', 409);
        og_exec("UPDATE dbo.OGJO_Orders SET Status='draft', SubmittedAt=NULL, Version=Version+1 WHERE Id=?", [$id]);
        jo_audit($id, (int)$cur['PersonId'], $actor, 'order_returned', 'Returned to draft'.($note !== '' ? ' — '.$note : ''));
        notify_event('jo_returned', [['OGJO', ['staff']]], $id, 'jo/'.$id, ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null);
        return jo_detail($id);
    });
}
function jo_order_delete(array $actor, int $id): array {
    return og_tx(function () use ($actor, $id) {
        $cur = jo_order_lock($id);
        if ($cur['Status'] !== 'draft') og_fail('Only drafts can be deleted. Signed orders are cancelled instead.', 409);
        og_exec('DELETE dbo.OGJO_Orders WHERE Id=?', [$id]);
        jo_audit(null, (int)$cur['PersonId'], $actor, 'order_deleted', 'Draft '.$cur['TempNo'].' deleted');
        return ['deleted'=>true];
    });
}
/**
 * Approval = numbering + document + signature, one order at a time inside the batch transaction.
 * $overrides may carry orderDate per id ({id: 'YYYY-MM-DD'}) when the approver changes the date before approving.
 */
function jo_order_approve(array $actor, array $ids, array $overrides = []): array {
    $cert = jo_cert_material();
    $results = ['approved'=>[], 'skipped'=>[], 'signed'=>0];
    foreach ($ids as $id) {
        og_tx(function () use ($actor, $id, $overrides, $cert, &$results) {
            $cur = jo_order_lock($id);
            if ($cur['Status'] !== 'for_approval') { $results['skipped'][] = ['id'=>$id, 'why'=>'not awaiting approval']; return; }
            $orderDate = isset($overrides[(string)$id]) ? jo_date($overrides[(string)$id], 'date of the order') : substr((string)$cur['OrderDate'], 0, 10);
            $yr = (int)substr($orderDate, 0, 4);
            $seq = jo_next_seq($yr);
            $no = jo_control_no($yr, $seq);
            og_exec("UPDATE dbo.OGJO_Orders SET Yr=?, Seq=?, ControlNo=?, OrderDate=?, Status='signed', ApprovedBy=?, ApprovedByName=?, ApprovedAt=SYSUTCDATETIME(), Version=Version+1 WHERE Id=?",
                [$yr, $seq, $no, $orderDate, (string)$actor['id'], mb_substr((string)$actor['name'], 0, 160), $id]);
            jo_position_touch((string)$cur['Position']);
            jo_audit($id, (int)$cur['PersonId'], $actor, 'order_approved', 'Approved — control number '.$no.' assigned');
            $signed = jo_order_render($actor, $id, $cert);
            if ($signed) $results['signed']++;
            $results['approved'][] = ['id'=>$id, 'controlNo'=>$no, 'signed'=>$signed];
        });
    }
    return $results;
}
/** Builds (and signs when the certificate is on file) the PDF of a signed order and stores it. Returns true when digitally signed. */
function jo_order_render(array $actor, int $id, ?array $cert = null): bool {
    $cert ??= jo_cert_material();
    $o = jo_order($id);
    if ($o['Status'] !== 'signed') og_fail('Only approved orders have a document.', 409);
    $s = jo_settings();
    [$pdf, $signed] = jo_pdf_build($o, $s, $cert);
    og_exec('UPDATE dbo.OGJO_Orders SET Pdf=?, PdfSigned=?, SignatureMode=?, SignedAt=CASE WHEN ?=1 THEN SYSUTCDATETIME() ELSE SignedAt END, SignCertSerial=? WHERE Id=?',
        [jo_bin($pdf), $signed ? 1 : 0, $signed ? 'digital' : 'pending', $signed ? 1 : 0, $signed ? ($cert['serial'] ?? null) : null, $id]);
    jo_audit($id, $o['PersonId'], $actor, $signed ? 'order_signed' : 'order_pdf', $signed ? 'Job order PDF generated and signed with the Governor\'s PNPKI certificate'.(!empty($cert['serial']) ? ' (serial '.$cert['serial'].')' : '') : 'Job order PDF generated — digital signature pending (no certificate on file)');
    return $signed;
}
function jo_sign_pending(array $actor): array {
    $cert = jo_cert_material();
    if (!$cert) og_fail('Upload the Governor\'s PNPKI certificate in Settings first.', 422);
    $ids = array_column(og_all("SELECT Id FROM dbo.OGJO_Orders WHERE Status='signed' AND SignatureMode='pending' AND IsImported=0 ORDER BY Id"), 'Id');
    $n = 0;
    foreach ($ids as $id) { if (jo_order_render($actor, (int)$id, $cert)) $n++; }
    return ['signed'=>$n] + jo_sign_repair($actor, $cert);
}
/** Verifies a signed PDF on the server: the signature must match the signed bytes exactly (certificate trust not checked).
 *  Returns ['ok'=>bool, 'why'=>plain-language reason, 'detail'=>OpenSSL message]. */
function jo_pdf_signature_verify(string $pdf): array {
    if (!jo_pdf_signature_fits($pdf)) return ['ok'=>false, 'why'=>'The signature does not fit its reserved space — the PDF\'s byte ranges are broken.', 'detail'=>''];
    if (!function_exists('openssl_cms_verify')) return ['ok'=>null, 'why'=>'This PHP cannot verify signatures (openssl_cms_verify missing).', 'detail'=>''];
    preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m, PREG_SET_ORDER);
    [, , $b, $c, $d] = array_map('intval', end($m));
    $der = (string)hex2bin(substr($pdf, $b + 1, $c - $b - 2));
    if (strlen($der) < 4 || $der[0] !== "\x30") return ['ok'=>false, 'why'=>'The signature space holds no valid signature.', 'detail'=>''];
    $l = ord($der[1]); $len = $l + 2;
    if ($l >= 0x80) { $n = $l & 0x7f; $v = 0; for ($i = 0; $i < $n; $i++) $v = ($v << 8) | ord($der[2 + $i]); $len = $v + 2 + $n; }
    $tmp = sys_get_temp_dir().DIRECTORY_SEPARATOR.'ogjo-verify-'.bin2hex(random_bytes(6));
    file_put_contents($tmp.'.sig', substr($der, 0, $len)); file_put_contents($tmp.'.dat', substr($pdf, 0, $b).substr($pdf, $c, $d));
    while (openssl_error_string() !== false) {}
    $ok = openssl_cms_verify($tmp.'.dat', OPENSSL_CMS_NOVERIFY | OPENSSL_CMS_BINARY | OPENSSL_CMS_DETACHED, $tmp.'.crt', [], null, null, null, $tmp.'.sig', OPENSSL_ENCODING_DER);
    $err = ''; while (($e = openssl_error_string()) !== false) $err .= $e.' ';
    $signer = is_file($tmp.'.crt') ? (string)(openssl_x509_parse((string)file_get_contents($tmp.'.crt'))['subject']['CN'] ?? '') : '';
    foreach (['.sig', '.dat', '.crt'] as $x) @unlink($tmp.$x);
    if ($ok === true) return ['ok'=>true, 'why'=>'Signature matches the document'.($signer !== '' ? ' (signed by '.$signer.')' : '').'.', 'detail'=>''];
    $why = stripos($err, 'content verify') !== false || stripos($err, 'digest') !== false ? 'The document bytes do not match what was signed (digest mismatch).'
        : (stripos($err, 'signature failure') !== false || stripos($err, 'verification failure') !== false ? 'The signature value is wrong — the private key may not belong to the certificate.' : 'The signature could not be verified.');
    return ['ok'=>false, 'why'=>$why, 'detail'=>trim($err)];
}
/** "Test the signature" in Settings: checks the certificate, signs a sample order and verifies it, and checks the latest
 *  signed order as stored. Nothing is saved. Each line: [label, ok (true/false/null), text]. */
function jo_sign_selftest(?int $orderId = null): array {
    $out = [];
    $out[] = ['Server', null, 'PHP '.PHP_VERSION.' · '.OPENSSL_VERSION_TEXT.' · TCPDF '.(function () { jo_tcpdf(); return TCPDF_STATIC::getTCPDFVersion(); })()];
    $cert = jo_cert_material();
    if (!$cert) { $out[] = ['Certificate', false, 'No certificate on file, or it cannot be opened with the saved password.']; return ['checks'=>$out]; }
    $info = openssl_x509_parse($cert['cert']);
    $out[] = ['Certificate', true, ($info['subject']['CN'] ?? '?').' · issued by '.($info['issuer']['CN'] ?? '?').' · valid to '.gmdate('Y-m-d', (int)$info['validTo_time_t']).' · '.count((array)$cert['extra']).' chain certificate(s)'];
    $match = openssl_x509_check_private_key($cert['cert'], $cert['pkey']);
    $out[] = ['Private key matches the certificate', $match, $match ? 'Yes.' : 'NO — the private key in the file belongs to a different certificate. Re-export the Governor\'s certificate with its own private key.'];
    $alg = (string)($info['signatureTypeSN'] ?? '');
    $need = jo_signature_space($cert);
    if ($cert['image'] !== '') { $sz = @getimagesizefromstring($cert['image']); $draw = jo_sign_image_drawable($cert['image']);
        $out[] = ['Signature image', $draw, ($sz ? $sz[0].'×'.$sz[1].' px ' : '').(jo_sniff($cert['image']) === 'image/jpeg' ? 'JPG' : 'PNG').($draw ? ' — prints on the order.' : ' — cannot be placed on the PDF. Upload it again.')]; }
    else $out[] = ['Signature image', null, 'None uploaded (optional). Only the "Digitally signed by" text shows.'];
    $out[] = ['Room for the signature', true, number_format($need).' characters reserved (TCPDF default was 11,742).'];
    $sample = ['ControlNo'=>'TEST-'.date('Y'), 'FullName'=>'SIGNATURE TEST', 'OrderDate'=>jo_today(), 'Position'=>'Support Staff', 'ReportTo'=>'Office of the Governor',
        'EffectiveFrom'=>jo_today(), 'EffectiveTo'=>jo_today(), 'FundName'=>'OG'];
    try {
        [$pdf, $signed] = jo_pdf_build($sample, jo_settings(), $cert);
        $v = jo_pdf_signature_verify($pdf);
        $out[] = ['Sample order signed now', $v['ok'], $v['why'].($v['detail'] !== '' ? ' ['.$v['detail'].']' : '').' Certificate signature algorithm: '.$alg.'.'];
    } catch (Throwable $e) { $out[] = ['Sample order signed now', false, 'Signing failed: '.$e->getMessage()]; }
    $row = $orderId ? og_one("SELECT Id, ControlNo FROM dbo.OGJO_Orders WHERE Id=? AND PdfSigned=1", [$orderId])
                    : og_one("SELECT TOP (1) Id, ControlNo FROM dbo.OGJO_Orders WHERE PdfSigned=1 AND IsImported=0 ORDER BY SignedAt DESC, Id DESC");
    if ($row) {
        $stored = (string)jo_blob('SELECT Pdf FROM dbo.OGJO_Orders WHERE Id=?', [(int)$row['Id']]);
        $v = jo_pdf_signature_verify($stored);
        $out[] = ['Stored PDF of '.$row['ControlNo'], $v['ok'], $v['why'].($v['ok'] === false ? ' Use "Check and repair signatures".' : '').($v['detail'] !== '' ? ' ['.$v['detail'].']' : '')];
    }
    return ['checks'=>$out];
}
/** Re-signs orders whose stored PDF carries a damaged signature (made before v3.10.2). Same content, new valid signature. */
function jo_sign_repair(array $actor, ?array $cert = null): array {
    $cert ??= jo_cert_material();
    if (!$cert) og_fail('Upload the Governor\'s PNPKI certificate in Settings first.', 422);
    $fixed = 0; $checked = 0;
    foreach (array_column(og_all("SELECT Id FROM dbo.OGJO_Orders WHERE Status IN ('signed','ended') AND PdfSigned=1 AND IsImported=0 ORDER BY Id"), 'Id') as $id) {
        $checked++;
        $pdf = jo_blob('SELECT Pdf FROM dbo.OGJO_Orders WHERE Id=?', [(int)$id]);
        // up to date = valid signature AND the current visible signature (same certificate and picture)
        if ($pdf !== null && $pdf !== '' && jo_pdf_signature_fits($pdf) && jo_pdf_has_mark($pdf, jo_sign_mark($cert))) continue;
        $o = jo_order((int)$id);
        [$bytes, $signed] = jo_pdf_build($o, jo_settings(), $cert);
        if (!$signed) continue;
        og_exec('UPDATE dbo.OGJO_Orders SET Pdf=?, PdfSigned=1, SignatureMode=N\'digital\', SignCertSerial=? WHERE Id=?', [jo_bin($bytes), $cert['serial'] ?? null, (int)$id]);
        jo_audit((int)$id, (int)$o['PersonId'], $actor, 'order_resigned', 'Re-signed with the same content — visible PNPKI signature'.($cert['image'] !== '' ? ' and the Governor\'s signature picture' : '').' updated'.($pdf !== null && $pdf !== '' && !jo_pdf_signature_fits($pdf) ? ' and damaged signature repaired' : ''));
        $fixed++;
    }
    return ['repaired'=>$fixed, 'checked'=>$checked];
}
function jo_order_end(array $actor, int $id, string $how, string $note, ?string $endDate): array {
    if (!in_array($how, ['cancelled', 'ended'], true)) og_fail('Unknown action.', 400);
    return og_tx(function () use ($actor, $id, $how, $note, $endDate) {
        $cur = jo_order_lock($id);
        if ($cur['Status'] !== 'signed') og_fail('Only signed orders can be cancelled or ended.', 409);
        $remarks = trim($cur['Remarks'].($note !== '' ? ($cur['Remarks'] !== '' ? "\n" : '').jo_now()->format('Y-m-d').' — '.$note : ''));
        if ($how === 'ended' && $endDate) og_exec('UPDATE dbo.OGJO_Orders SET EffectiveTo=? WHERE Id=? AND EffectiveTo>?', [$endDate, $id, $endDate]);
        og_exec("UPDATE dbo.OGJO_Orders SET Status=?, Remarks=?, EndedAt=SYSUTCDATETIME(), EndedBy=?, EndedByName=?, Version=Version+1 WHERE Id=?", [$how, mb_substr($remarks, 0, 1000), (string)$actor['id'], mb_substr((string)$actor['name'], 0, 160), $id]);
        jo_audit($id, (int)$cur['PersonId'], $actor, $how === 'cancelled' ? 'order_cancelled' : 'order_ended', ($how === 'cancelled' ? 'Cancelled' : 'Ended early'.($endDate ? ' on '.jo_long_date($endDate) : '')).' (reason kept in confidential remarks)');
        return jo_detail($id);
    });
}
function jo_order_remarks(array $actor, int $id, string $remarks): array {
    $cur = jo_order_lock($id);
    og_exec('UPDATE dbo.OGJO_Orders SET Remarks=?, Version=Version+1 WHERE Id=?', [mb_substr($remarks, 0, 1000), $id]);
    jo_audit($id, (int)$cur['PersonId'], $actor, 'order_remarks', 'Confidential remarks updated');
    return jo_detail($id);
}
/** Starts a renewal draft from a signed order: same person, position, office, fund; next period proposed. */
function jo_order_renew(array $actor, int $id): array {
    $o = jo_order($id);
    if (!in_array($o['Status'], ['signed', 'ended'], true)) og_fail('Only signed orders can be renewed.', 409);
    $from = (new DateTimeImmutable($o['EffectiveTo']))->modify('+1 day');
    $months = max(1, (int)round(((new DateTimeImmutable($o['EffectiveFrom']))->diff(new DateTimeImmutable($o['EffectiveTo']))->days + 1) / 30));
    $to = $from->modify('+'.$months.' months')->modify('-1 day');
    return jo_order_save($actor, ['personId'=>$o['PersonId'], 'position'=>$o['Position'], 'officeText'=>$o['OfficeName'], 'station'=>$o['Station'], 'fundOfficeText'=>$o['FundOffice'], 'fundName'=>$o['FundName'], 'allowOverlap'=>true,
        'effectiveFrom'=>$from->format('Y-m-d'), 'effectiveTo'=>$to->format('Y-m-d'), 'orderDate'=>$from->format('Y-m-d'), 'renewalOfId'=>$id]);
}

/* ======================================================================= the PDF (letter layout of the Office) + PNPKI signature */

/** Decrypts the stored .p12 into PEM pieces for TCPDF. Returns null when no certificate is on file. */
function jo_cert_material(): ?array {
    $s = jo_settings();
    if ($s['cert_p12'] === '') return null;
    $p12 = jo_open($s['cert_p12']); $pass = jo_open($s['cert_pass']);
    if ($p12 === '') return null;
    $certs = [];
    if (!openssl_pkcs12_read($p12, $certs, $pass)) return null;
    $info = openssl_x509_parse($certs['cert']);
    return ['cert'=>$certs['cert'], 'pkey'=>$certs['pkey'], 'extra'=>$certs['extracerts'] ?? [], 'serial'=>(string)($info['serialNumberHex'] ?? $info['serialNumber'] ?? ''), 'name'=>(string)($info['subject']['CN'] ?? ''), 'issuer'=>(string)($info['issuer']['CN'] ?? ''), 'image'=>$s['sign_image'] !== '' ? jo_open($s['sign_image']) : ''];
}
/** Marker written into each signed PDF: visible-signature version + certificate + signature picture. When the picture or
 *  the certificate changes, "Update signatures on earlier orders" re-signs the orders that still carry the old one. */
function jo_sign_mark(array $cert): string {
    return 'OGSIG5-'.substr(hash('sha256', (string)($cert['serial'] ?? '').'|'.(string)($cert['image'] ?? '')), 0, 12);
}
/** True when a stored PDF carries exactly this marker (TCPDF stores the keywords as UTF-16). */
function jo_pdf_has_mark(string $pdf, string $mark): bool {
    return str_contains($pdf, (string)mb_convert_encoding($mark, 'UTF-16BE', 'UTF-8')) || str_contains($pdf, $mark);
}
/** The signer's name as printed under "Digitally signed by": the name on the PNPKI certificate. */
function jo_cert_display_name(array $cert): string {
    $n = trim((string)($cert['name'] ?? ''));
    return $n !== '' ? $n : 'Governor';
}
function jo_cert_upload(array $actor, string $bytes, string $password): array {
    if (strlen($bytes) < 100) og_fail('The file does not look like a .p12 / .pfx certificate.', 422);
    $certs = [];
    if (str_contains($bytes, '-----BEGIN')) {
        // PEM bundle (certificate + private key, optionally the CA chain) — the fallback when the .p12 uses legacy ciphers
        $key = openssl_pkey_get_private($bytes, $password);
        if ($key === false) og_fail('The PEM file has no private key, or the password is wrong.', 422);
        preg_match_all('/-----BEGIN CERTIFICATE-----.*?-----END CERTIFICATE-----/s', $bytes, $m);
        if (!$m[0]) og_fail('The PEM file has no certificate.', 422);
        $leaf = null; $extra = [];
        foreach ($m[0] as $pem) { if ($leaf === null && openssl_x509_check_private_key($pem, $key)) $leaf = $pem; else $extra[] = $pem; }
        if ($leaf === null) og_fail('None of the certificates in the file matches the private key.', 422);
        $out = '';
        if (!openssl_pkcs12_export($leaf, $out, $key, $password, $extra ? ['extracerts'=>$extra] : [])) og_fail('The certificate could not be repacked.', 500);
        $bytes = $out;
    }
    if (!openssl_pkcs12_read($bytes, $certs, $password)) {
        $err = ''; while (($e = openssl_error_string()) !== false) $err .= $e.' ';
        if (stripos($err, 'unsupported') !== false || stripos($err, 'digital envelope') !== false)
            og_fail('This .p12 was packed with an old cipher (RC2-40 / 3DES) that this server\'s OpenSSL no longer opens. Re-export it from Windows: certmgr → Personal → the Governor\'s PNPKI certificate → Export → “Yes, export the private key” → choose TripleDES-SHA1 or AES256-SHA256 → set a password; then upload that file. Or upload a PEM bundle (certificate + private key).', 422);
        og_fail('The certificate could not be opened. Check the file and its password.', 422);
    }
    $info = openssl_x509_parse($certs['cert']);
    if (!$info) og_fail('The certificate inside the file could not be read.', 422);
    $pub = ['subject'=>(string)($info['subject']['CN'] ?? ''), 'org'=>(string)($info['subject']['O'] ?? ''), 'issuer'=>(string)($info['issuer']['CN'] ?? ''), 'serial'=>(string)($info['serialNumberHex'] ?? ''),
        'validFrom'=>gmdate('Y-m-d', (int)$info['validFrom_time_t']), 'validTo'=>gmdate('Y-m-d', (int)$info['validTo_time_t']), 'uploadedBy'=>(string)$actor['name'], 'uploadedAt'=>jo_now()->format('Y-m-d H:i')];
    if ((int)$info['validTo_time_t'] < time()) og_fail('This certificate expired on '.$pub['validTo'].'. Upload the renewed PNPKI certificate.', 422);
    jo_setting_set('cert_p12', jo_seal($bytes), $actor);
    jo_setting_set('cert_pass', jo_seal($password), $actor);
    jo_setting_set('cert_info', json_encode($pub, JSON_UNESCAPED_UNICODE), $actor);
    jo_audit(null, null, $actor, 'cert_uploaded', 'PNPKI certificate uploaded — '.$pub['subject'].', valid to '.$pub['validTo']);
    return $pub;
}
function jo_cert_remove(array $actor): void {
    foreach (['cert_p12', 'cert_pass', 'cert_info'] as $k) jo_setting_set($k, '', $actor);
    jo_audit(null, null, $actor, 'cert_removed', 'PNPKI certificate removed from the workspace');
}
/** Stores the Governor's handwritten signature (PNG or JPG). The browser has already scaled it down, trimmed the margins and
 *  put it on a white background, so it prints without needing any image extension on the server. */
function jo_sign_image_upload(array $actor, string $bytes): void {
    $type = jo_sniff($bytes);
    if (!in_array($type, ['image/png', 'image/jpeg'], true)) og_fail('Use a PNG or JPG picture of the signature.', 422);
    if (strlen($bytes) > (2 << 20)) og_fail('The signature picture is larger than 2 MB. Use a smaller picture.', 413);
    $size = @getimagesizefromstring($bytes);
    if (!$size || $size[0] < 40 || $size[1] < 15) og_fail('The signature picture could not be read, or it is too small.', 422);
    // With GD (most PHP builds): re-save as a plain PNG on white, which TCPDF draws without extra extensions.
    if (function_exists('imagecreatefromstring')) {
        $im = @imagecreatefromstring($bytes);
        if ($im !== false) {
            $w = imagesx($im); $h = imagesy($im);
            $flat = imagecreatetruecolor($w, $h); imagefill($flat, 0, 0, imagecolorallocate($flat, 255, 255, 255));
            imagecopy($flat, $im, 0, 0, 0, 0, $w, $h);
            ob_start(); imagepng($flat, null, 6); $png = (string)ob_get_clean();
            if ($png !== '') $bytes = $png;
        }
    }
    if (!jo_sign_image_drawable($bytes)) og_fail('This picture cannot be placed on the PDF. Save it again as an ordinary PNG or JPG and retry.', 422);
    jo_setting_set('sign_image', jo_seal($bytes), $actor);
    jo_audit(null, null, $actor, 'sign_image_uploaded', 'Governor\'s signature image uploaded ('.$size[0].'×'.$size[1].' px)');
}
/** Receives the signature picture in small parts (big request bodies are refused by IIS on this server). */
function jo_sign_image_part(array $actor, array $d, string $bytes): array {
    $id = (string)($d['uploadId'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) og_fail('Invalid upload. Choose the picture again.', 400);
    $index = filter_var($d['index'] ?? null, FILTER_VALIDATE_INT); $total = filter_var($d['total'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || $total === false || $total < 1 || $total > 120 || $index < 0 || $index >= $total) og_fail('Invalid upload part. Try again.', 400);
    if ($bytes === '' || strlen($bytes) > 64 * 1024) og_fail('Part of the picture did not arrive correctly. Try again.', 422);
    $done = og_tx(function () use ($actor, $id, $index, $total, $bytes) {
        if ($index === 0) {
            og_exec('DELETE dbo.OGJO_Uploads WHERE CreatedAt < DATEADD(hour, -6, SYSUTCDATETIME())');
            og_exec('INSERT dbo.OGJO_Uploads(Id,Kind,Name,Content,ActorId) VALUES(?,?,?,?,?)', [$id, 'sign', '1/'.$total, jo_bin($bytes), (string)$actor['id']]);
        } else {
            $u = og_one('SELECT Name, ActorId FROM dbo.OGJO_Uploads WITH(UPDLOCK,HOLDLOCK) WHERE Id=? AND Kind=?', [$id, 'sign']);
            if (!$u || $u['ActorId'] !== (string)$actor['id'] || $u['Name'] !== $index.'/'.$total) og_fail('The upload was interrupted. Choose the picture again.', 409);
            og_exec('UPDATE dbo.OGJO_Uploads SET Content.WRITE(?,NULL,NULL), Name=? WHERE Id=?', [jo_bin($bytes), ($index + 1).'/'.$total, $id]);
        }
        if ($index < $total - 1) return null;
        $all = (string)jo_blob('SELECT Content FROM dbo.OGJO_Uploads WHERE Id=?', [$id]);
        og_exec('DELETE dbo.OGJO_Uploads WHERE Id=?', [$id]);
        return $all;
    });
    if ($done === null) return ['received'=>$index + 1, 'total'=>$total];
    jo_sign_image_upload($actor, $done);
    return jo_public_settings() + ['complete'=>true];
}
/** True when TCPDF can place the picture (tested on a scratch page, nothing kept). */
function jo_sign_image_drawable(string $bytes): bool {
    jo_tcpdf();
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    try { $t = new TCPDF('P', 'mm', 'LETTER', true, 'UTF-8', false); $t->setPrintHeader(false); $t->setPrintFooter(false); $t->AddPage();
        $t->Image('@'.$bytes, 20, 20, 40, 15, jo_sniff($bytes) === 'image/jpeg' ? 'JPEG' : 'PNG', '', '', false, 300, '', false, false, 0, 'LM'); return true; }
    catch (Throwable $e) { error_log('OG signature image not drawable: '.$e->getMessage()); return false; }
    finally { error_reporting($level); }
}
/** Small preview of the stored signature for the Settings page (Super Admins only). */
function jo_sign_image_preview(): ?string {
    $b = jo_settings()['sign_image'] !== '' ? jo_open(jo_settings()['sign_image']) : '';
    return $b !== '' ? 'data:'.jo_sniff($b).';base64,'.base64_encode($b) : null;
}
function jo_sign_image_remove(array $actor): void {
    jo_setting_set('sign_image', '', $actor);
    jo_audit(null, null, $actor, 'sign_image_removed', 'Governor\'s signature image removed');
}
function jo_tcpdf(): void {
    if (class_exists('TCPDF')) return;
    $root = dirname(__DIR__).'/lib/tcpdf/';
    if (!defined('K_TCPDF_EXTERNAL_CONFIG')) {
        define('K_TCPDF_EXTERNAL_CONFIG', true);
        define('K_PATH_MAIN', $root); define('K_PATH_URL', ''); define('K_PATH_FONTS', $root.'fonts/'); define('K_PATH_CACHE', sys_get_temp_dir().'/');
        define('K_PATH_IMAGES', dirname(__DIR__).'/assets/'); define('K_BLANK_IMAGE', $root.'blank.png'); define('PDF_PAGE_FORMAT', 'A4'); define('PDF_PAGE_ORIENTATION', 'P');
        define('PDF_CREATOR', 'PGR-WORKSPACE'); define('PDF_AUTHOR', 'Office of the Governor, Province of Romblon'); define('PDF_UNIT', 'mm');
        define('PDF_MARGIN_HEADER', 5); define('PDF_MARGIN_FOOTER', 10); define('PDF_MARGIN_TOP', 27); define('PDF_MARGIN_BOTTOM', 25); define('PDF_MARGIN_LEFT', 25.4); define('PDF_MARGIN_RIGHT', 25.4);
        define('PDF_FONT_NAME_MAIN', 'helvetica'); define('PDF_FONT_SIZE_MAIN', 10.5); define('PDF_FONT_NAME_DATA', 'helvetica'); define('PDF_FONT_SIZE_DATA', 8); define('PDF_FONT_MONOSPACED', 'courier');
        define('PDF_IMAGE_SCALE_RATIO', 1.25); define('HEAD_MAGNIFICATION', 1.1); define('K_CELL_HEIGHT_RATIO', 1.25); define('K_TITLE_MAGNIFICATION', 1.3); define('K_SMALL_RATIO', 2/3);
        define('K_THAI_TOPCHARS', false); define('K_TCPDF_CALLS_IN_HTML', false); define('K_TCPDF_THROW_EXCEPTION_ERROR', true); define('K_TIMEZONE', 'Asia/Manila');
    }
    require_once $root.'tcpdf.php';
}
/**
 * The Job Order document, following the Office's Word format (Format.docx, Oct 2026): A4, 1-inch margins, Charter
 * (Bitstream Charter, embedded) for the body, Helvetica for the letterhead line and footer, a rule under the number.
 * Returns [pdfBytes, signed].
 */
function jo_pdf_build(array $o, array $s, ?array $cert): array {
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);   // TCPDF 6 announces its own deprecation on every use
    try { return jo_pdf_draw($o, $s, $cert); } finally { error_reporting($level); }
}
/** A blank TCPDF document set up for job orders (A4, no automatic header/footer, room for a large PNPKI signature). */
function jo_pdf_new(array $s, string $title): TCPDF {
    jo_tcpdf();
    // TCPDF reserves a fixed 11,742 hex characters for the signature. A real PNPKI signature carries the Governor's
    // certificate plus the PNPKI Government CA and Root CA (4096-bit) and does not fit: TCPDF then writes past the
    // reserved space, the byte ranges no longer match and readers report "Signature is invalid". Reserve enough room.
    $pdf = new class('P', 'mm', 'A4', true, 'UTF-8', false) extends TCPDF {
        public function reserveSignatureSpace(int $hexChars): void { $this->signature_max_length = max($this->signature_max_length, $hexChars); }
        public function hideTcpdfLink(): void { $this->tcpdflink = false; }          // no "Powered by TCPDF" line on an official document
    };
    $pdf->hideTcpdfLink();
    $pdf->SetCreator('PGR-WORKSPACE'); $pdf->SetAuthor($s['office_line2'].', '.$s['office_line1']); $pdf->SetTitle($title);
    $pdf->setPrintHeader(false); $pdf->setPrintFooter(false);
    $pdf->SetMargins(25.4, 25.4, 25.4); $pdf->SetAutoPageBreak(false); $pdf->setCellPaddings(0, 0, 0, 0);
    return $pdf;
}
/** Charter when its font files are in lib/tcpdf/fonts (shipped with v3.11), otherwise Times. */
function jo_pdf_serif(): string {
    static $f = null;
    return $f ??= is_file(dirname(__DIR__).'/lib/tcpdf/fonts/charter.php') && is_file(dirname(__DIR__).'/lib/tcpdf/fonts/charterb.php') ? 'charter' : 'times';
}
/**
 * Draws one order on a new page. $stamp (optional) is the visible signature: ['image'=>bytes, 'who'=>name, 'when'=>text, 'issuer'=>text].
 * Returns the signature box [x, y, w, h] (where the signature field goes).
 * Measurements are taken from the Word format: text tops at 36.1 (JOB ORDER), 43.0 (No.), rule at 48.9, DATE 54.5, TO 64.9,
 * body from 75.3 on a 5.2 mm line pitch, footer rule at 272.4.
 */
function jo_pdf_page(TCPDF $pdf, array $o, array $s, ?array $stamp): array {
    $serif = jo_pdf_serif(); $L = 25.4; $W = 210 - 2 * $L; $lh = 5.2;
    $pdf->AddPage();
    $pdf->SetTextColor(0, 0, 0); $pdf->SetDrawColor(0, 0, 0);
    // text placed by the top of its line box (valign T), like Word does
    $put = function (float $x, float $y, string $font, string $style, float $size, string $text, float $w = 0, string $align = 'L') use ($pdf): void {
        $pdf->SetFont($font, $style, $size); $pdf->SetXY($x, $y); $pdf->Cell($w, $size * 0.3528 * 1.2, $text, 0, 0, $align, false, '', 0, false, 'T', 'T');
    };
    // letterhead: seal, then Helvetica 8 / Helvetica bold 10 / Charter bold 14
    $seal = dirname(__DIR__).'/assets/logo.png';
    if (is_file($seal)) $pdf->Image($seal, 26.3, 10.4, 20.7, 20.7, 'PNG', '', '', true, 300);
    $put(50.8, 12.6, 'helvetica', '', 8, 'Republic of the Philippines');
    $put(50.8, 15.7, 'helvetica', 'B', 10, $s['office_line1']);
    $put(50.8, 20.0, $serif, 'B', 14, $s['office_line2']);
    // title, number and the rule under it (1.5 pt, full text width)
    $put($L, 35.8, $serif, 'B', 14, 'JOB ORDER');
    $put($L, 42.8, $serif, '', 12, 'No.  '.(string)$o['ControlNo']);
    $pdf->SetLineStyle(['width'=>0.53, 'cap'=>'butt', 'join'=>'miter', 'dash'=>0, 'color'=>[0, 0, 0]]);
    $pdf->Line($L, 48.9, $L + $W, 48.9);
    // date and addressee (value at the 2-inch tab)
    $put($L, 54.4, $serif, 'B', 10.5, 'DATE:'); $put(50.8, 54.4, $serif, 'B', 10.5, jo_long_date((string)$o['OrderDate']));
    $put($L, 64.8, $serif, 'B', 10.5, 'TO:');   $put(50.8, 64.8, $serif, 'B', 10.5, mb_strtoupper((string)$o['FullName']));
    // body, justified, office in bold
    $body = 'In the exigency and to the best interest of public service, you are hereby hired as '.og_html((string)$o['Position']).' on a Job Order status and is directed to report to the <b>'.og_html((string)$o['ReportTo']).'</b> effective '
        .jo_long_date((string)$o['EffectiveFrom']).' to '.jo_long_date((string)$o['EffectiveTo']).', charged to the '.og_html((string)$o['FundName']).' funds.';
    $pdf->SetFont($serif, '', 10.5);
    $pdf->setCellHeightRatio($lh / (10.5 * 0.3528));
    $pdf->writeHTMLCell($W, 0, $L, 74.9, '<p style="text-align:justify">'.$body.'</p>', 0, 1, false, true, 'J');
    $pdf->setCellHeightRatio(1.25);
    $y = max(75.2 + 3 * $lh, $pdf->GetY()) + $lh;                     // one blank line after the paragraph
    $put($L, $y, $serif, '', 10.5, 'This order shall continue to be in full force and effect unless revoked.'); $y += 2 * $lh;
    $put($L, $y, $serif, '', 10.5, 'Please be guided accordingly.'); $y += 5 * $lh;
    // Governor; the visible signature sits in the blank lines above the name
    // smaller picture (24 × 10 mm) and no date/time line (Oct 5, 2026 — the signing time stays inside the digital signature)
    $sigH = 10; $sigW = 110; $sigX = $L; $sigY = $y - $sigH - 1.4;
    if ($stamp) {
        $textX = $sigX;
        if (($stamp['image'] ?? '') !== '') {   // never let a bad picture stop the signing
            try { $pdf->Image('@'.$stamp['image'], $sigX, $sigY, 24, $sigH, jo_sniff($stamp['image']) === 'image/jpeg' ? 'JPEG' : 'PNG', '', '', false, 300, '', false, false, 0, 'LM'); $textX = $sigX + 26; }
            catch (Throwable $e) { error_log('OG signature image skipped: '.$e->getMessage()); }
        }
        $pdf->SetTextColor(40, 40, 40);
        $put($textX, $sigY + 0.9, 'helvetica', '', 6.5, 'Digitally signed by');
        $put($textX, $sigY + 3.5, 'helvetica', 'B', 8, mb_substr((string)$stamp['who'], 0, 70));
        $put($textX, $sigY + 7.0, 'helvetica', '', 6.5, 'PNPKI · '.mb_substr((string)($stamp['issuer'] ?? 'DICT'), 0, 60));
        $pdf->SetTextColor(0, 0, 0);
    }
    $put($L, $y, $serif, 'B', 10.5, mb_strtoupper((string)$s['governor_name'])); $y += $lh;
    $put($L, $y, $serif, '', 10.5, (string)$s['governor_title']); $y += 4 * $lh;
    // conforme
    $put($L, $y, $serif, '', 10.5, 'Conforme:'); $y += 2 * $lh;
    $put($L, $y, $serif, '', 10.5, str_repeat('_', 42)); $y += $lh;
    $put($L, $y, $serif, 'B', 10.5, mb_strtoupper((string)$o['FullName'])); $y += $lh;
    $put($L, $y, $serif, '', 10.5, 'Job Order'); $y += 2 * $lh;
    $put($L, $y, $serif, '', 10.5, str_repeat('_', 42)); $y += $lh;
    $put($L, $y, $serif, '', 10.5, 'Date Signed');
    // footer: rule, then Helvetica 8 bold / regular; "■" separators drawn as small squares, e-mail addresses in blue
    $pdf->Line($L, 272.4, $L + $W, 272.4);
    $put($L, 276.5, 'helvetica', 'B', 8, (string)$s['footer_line1']);
    $x = $L; $fy = 280.2;
    foreach (preg_split('/\s*[■▪●•|]\s*/u', (string)$s['footer_line2']) as $i => $part) {
        if ($i > 0) { $pdf->SetFillColor(0, 0, 0); $pdf->Rect($x + 1.0, $fy + 0.95, 1.25, 1.25, 'F'); $x += 3.3; }
        $part = trim($part); if ($part === '') continue;
        $mail = (bool)preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $part);
        $pdf->SetFont('helvetica', $mail ? 'U' : '', 8); if ($mail) $pdf->SetTextColor(5, 99, 193);
        $w = $pdf->GetStringWidth($part);
        $pdf->SetXY($x, $fy); $pdf->Cell($w, 8 * 0.3528 * 1.2, $part, 0, 0, 'L', false, $mail ? 'mailto:'.$part : '', 0, false, 'T', 'T');
        $pdf->SetTextColor(0, 0, 0); $x += $w;
    }
    return [$sigX, $sigY, $sigW, $sigH];
}
/** The visible-signature text for a certificate (used when signing now, and on print copies of signed orders). */
function jo_pdf_stamp(?array $cert, string $when, string $fallbackName = 'Governor'): array {
    return ['image'=>(string)($cert['image'] ?? ''), 'who'=>$cert ? jo_cert_display_name($cert) : $fallbackName, 'when'=>$when, 'issuer'=>(string)($cert['issuer'] ?? 'DICT')];
}
function jo_pdf_draw(array $o, array $s, ?array $cert): array {
    $pdf = jo_pdf_new($s, 'Job Order No. '.$o['ControlNo'].' — '.$o['FullName']);
    // Visible PNPKI signature above the Governor's name (like documents signed with the PNPKI signing tool): the uploaded
    // signature image, if any, and "Digitally signed by <name on the certificate> · Date: …". The signature field sits on
    // top of it, so clicking it in Acrobat opens the signature details.
    $stamp = $cert ? jo_pdf_stamp($cert, jo_now()->format('Y.m.d H:i:s').' +08\'00\'') : null;
    if ($cert) $pdf->SetKeywords(jo_sign_mark($cert));                     // which visible signature this PDF carries (see jo_sign_repair)
    [$sigX, $sigY, $sigW, $sigH] = jo_pdf_page($pdf, $o, $s, $stamp);
    $signed = false; $extra = '';
    if ($cert) {
        $info = ['Name'=>$s['governor_name'], 'Location'=>'Romblon, Romblon, Philippines', 'Reason'=>'Job Order No. '.$o['ControlNo'], 'ContactInfo'=>''];
        if ($cert['extra']) { $extra = tempnam(sys_get_temp_dir(), 'ogjo'); file_put_contents($extra, implode("\n", $cert['extra'])); }
        $pdf->setSignature($cert['cert'], $cert['pkey'], '', $extra ?: '', 2, $info, 'A');
        $pdf->reserveSignatureSpace(jo_signature_space($cert));
        $pdf->setSignatureAppearance($sigX, $sigY, $sigW, $sigH, 1, 'Governor');   // clickable area over the visible signature
        $signed = true;
    }
    $bytes = $pdf->Output('order.pdf', 'S');
    if ($extra !== '' && is_file($extra)) @unlink($extra);
    if ($signed && !jo_pdf_signature_fits($bytes)) og_fail('The digital signature did not fit in the document, so it was not saved. Please send this message to IT.', 500);
    return [$bytes, $signed];
}
/**
 * One PDF with many approved orders, one per page, for printing in one go. It is a print copy: the signed originals stay
 * as they are (each carries its own PNPKI signature, which cannot survive being merged). Orders signed digitally show the
 * same visible signature, dated when they were signed.
 */
function jo_pdf_print(array $orders): string {
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    try {
        $s = jo_settings(); $cert = jo_cert_material();
        $pdf = jo_pdf_new($s, count($orders) === 1 ? 'Job Order No. '.$orders[0]['ControlNo'] : count($orders).' job orders');
        foreach ($orders as $o) {
            $stamp = null;
            if ((int)$o['PdfSigned'] === 1 && $o['SignatureMode'] === 'digital') {
                $at = $o['SignedAt'] ? (new DateTimeImmutable(substr((string)$o['SignedAt'], 0, 19), new DateTimeZone('UTC')))->setTimezone(jo_tz())->format('Y.m.d H:i:s').' +08\'00\'' : '';
                $stamp = jo_pdf_stamp($cert, $at, (string)$s['governor_name']);
            }
            jo_pdf_page($pdf, $o, $s, $stamp);
        }
        if (!$orders) { $pdf->AddPage(); $pdf->SetFont('helvetica', '', 11); $pdf->Text(25.4, 40, 'No approved orders match.'); }
        return $pdf->Output('orders.pdf', 'S');
    } finally { error_reporting($level); }
}
/** Room for the signature (hex characters): every certificate it carries, twice (hex), plus the signature itself and headroom. */
function jo_signature_space(array $cert): int {
    $der = fn(string $pem) => strlen((string)base64_decode(preg_replace('/-----[^-]+-----|\s+/', '', $pem)));
    $bytes = $der((string)$cert['cert']);
    foreach ((array)$cert['extra'] as $pem) $bytes += $der((string)$pem);
    return max(11742, ($bytes + 4096) * 2);
}
/** Checks a signed PDF's byte ranges: the gap between them must be exactly the <…> that holds the signature, and the
 *  second range must end at the last byte. A damaged signature ("Signature is invalid") fails this check. */
function jo_pdf_signature_fits(string $pdf): bool {
    if (!preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m, PREG_SET_ORDER)) return false;
    [, $a, $b, $c, $d] = array_map('intval', end($m));
    $len = strlen($pdf);
    return $a === 0 && $c + $d === $len && $b < $c && ($pdf[$b] ?? '') === '<' && ($pdf[$c - 1] ?? '') === '>';
}

/* ======================================================================= monthly DTR / accomplishment report */

/**
 * Creates the month's compliance rows for EVERY job order in force during the month (all offices — the OG staff tracks
 * the DTR and accomplishment report of all ~400 personnel, Oct 2026). Idempotent: only people not yet on the list are added,
 * so it also picks up orders approved later in the month. Before Oct 2026 only OG-charged orders were listed.
 */
function jo_sweep(?string $period = null, bool $force = false): array {
    $current = jo_now()->format('Y-m');
    $period ??= $current;
    $s = jo_settings();
    $mark = $period.'|all';
    if (!$force && $s['last_sweep'] === $mark) return ['period'=>$period, 'created'=>0, 'skipped'=>true];
    if ($period > $current) return ['period'=>$period, 'created'=>0, 'skipped'=>true];        // months that have not started
    $first = $period.'-01'; $last = (new DateTimeImmutable($first))->modify('last day of this month')->format('Y-m-d');
    $rows = og_all("SELECT o.Id, o.PersonId FROM dbo.OGJO_Orders o
        WHERE o.Status IN ('signed','ended') AND o.EffectiveFrom<=? AND o.EffectiveTo>=?
        AND NOT EXISTS (SELECT 1 FROM dbo.OGJO_Compliance c WHERE c.PersonId=o.PersonId AND c.Period=?) ORDER BY o.EffectiveTo DESC, o.Id DESC", [$last, $first, $period]);
    $n = 0; $seen = [];
    foreach ($rows as $r) {
        if (isset($seen[$r['PersonId']])) continue;                 // one row per person; the latest order of the month
        $seen[$r['PersonId']] = true;
        og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Compliance WHERE PersonId=? AND Period=?) INSERT dbo.OGJO_Compliance(PersonId,OrderId,Period) VALUES(?,?,?)', [(int)$r['PersonId'], $period, (int)$r['PersonId'], (int)$r['Id'], $period]);
        $n++;
    }
    if ($period === $current && $s['last_sweep'] !== $mark) jo_setting_set('last_sweep', $mark, JO_SYSTEM);
    if ($n && $period === $current) notify_event('jo_dtr_open', [['OGJO', ['staff']]], null, 'jo-dtr', null, 'jo_dtr_open:'.$period);
    if ($n) jo_audit(null, null, JO_SYSTEM, 'dtr_month_opened', "DTR and accomplishment report list for $period — $n job order personnel added");
    return ['period'=>$period, 'created'=>$n, 'skipped'=>false];
}
/** The month's list: every row (the screen filters, sorts and groups them), with office, surname and earlier months still missing. */
function jo_compliance(string $period, array $q = []): array {
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) og_fail('Choose a month.', 422);
    if ($period === jo_now()->format('Y-m')) jo_sweep($period, true);     // adds orders approved since the list was opened (earlier months: "Add everyone")
    $rows = og_all("SELECT c.Id, c.PersonId, c.OrderId, c.Period, c.DtrAt, c.DtrBy, c.ArAt, c.ArBy, c.Note, p.FullName, p.LastName, p.FirstName, p.IsOgCharged, p.Mobile,
            o.ControlNo, o.Position, o.Status AS OrderStatus, o.EffectiveFrom, o.EffectiveTo,
            COALESCE(f.Code, NULLIF(o.OfficeText, N''), N'') AS OfficeCode, COALESCE(NULLIF(o.OfficeText, N''), f.Name, N'') AS OfficeName, o.Station,
            COALESCE(g.Code, NULLIF(o.FundOfficeText, N''), N'') AS FundCode, COALESCE(NULLIF(o.FundOfficeText, N''), g.Name, N'') AS FundOffice
        FROM dbo.OGJO_Compliance c JOIN dbo.OGJO_Persons p ON p.Id=c.PersonId LEFT JOIN dbo.OGJO_Orders o ON o.Id=c.OrderId
        LEFT JOIN dbo.OGJO_Offices f ON f.Id=o.OfficeId LEFT JOIN dbo.OGJO_Offices g ON g.Id=o.FundOfficeId
        WHERE c.Period=? ORDER BY COALESCE(NULLIF(p.LastName, N''), p.FullName), p.FirstName, p.FullName", [$period]);
    $earlier = [];
    foreach (og_all('SELECT PersonId, COUNT(*) AS n FROM dbo.OGJO_Compliance WHERE Period<? AND (DtrAt IS NULL OR ArAt IS NULL) GROUP BY PersonId', [$period]) as $e) $earlier[(int)$e['PersonId']] = (int)$e['n'];
    foreach ($rows as &$r) {
        foreach (['Id', 'PersonId', 'OrderId', 'IsOgCharged'] as $k) $r[$k] = (int)$r[$k];
        if ($r['LastName'] === '') $r['LastName'] = mb_strtoupper(jo_split_name((string)$r['FullName'])['last']);
        $r['EffectiveFrom'] = $r['EffectiveFrom'] ? substr((string)$r['EffectiveFrom'], 0, 10) : ''; $r['EffectiveTo'] = $r['EffectiveTo'] ? substr((string)$r['EffectiveTo'], 0, 10) : '';
        $r['EarlierMissing'] = $earlier[$r['PersonId']] ?? 0;
    }
    unset($r);
    $t = og_one('SELECT COUNT(*) AS n, SUM(CASE WHEN DtrAt IS NULL THEN 0 ELSE 1 END) AS dtr, SUM(CASE WHEN ArAt IS NULL THEN 0 ELSE 1 END) AS ar FROM dbo.OGJO_Compliance WHERE Period=?', [$period]);
    $months = array_column(og_all('SELECT DISTINCT Period FROM dbo.OGJO_Compliance ORDER BY Period DESC'), 'Period');
    return ['period'=>$period, 'rows'=>$rows, 'total'=>(int)$t['n'], 'dtr'=>(int)$t['dtr'], 'ar'=>(int)$t['ar'], 'months'=>$months];
}
/** "Received on" for a mark: today = now; an earlier day = noon of that day (Manila), stored in UTC like the rest. */
function jo_received_at(?string $day): ?string {
    if ($day === null || $day === '' || $day === jo_today()) return null;      // null = SYSUTCDATETIME()
    if ($day > jo_today()) og_fail('The date received cannot be in the future.', 422);
    return (new DateTimeImmutable($day.' 12:00:00', jo_tz()))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}
function jo_compliance_mark(array $actor, int $id, string $doc, bool $on, string $note = '', ?string $day = null): array {
    if (!in_array($doc, ['dtr', 'ar', 'note'], true)) og_fail('Unknown document.', 400);
    $c = og_one('SELECT Id, PersonId, Period FROM dbo.OGJO_Compliance WHERE Id=?', [$id]);
    if (!$c) og_fail('Row not found.', 404);
    $by = mb_substr((string)$actor['name'], 0, 160);
    $at = jo_received_at($day);
    if ($doc === 'note') og_exec('UPDATE dbo.OGJO_Compliance SET Note=? WHERE Id=?', [mb_substr($note, 0, 300), $id]);
    else {
        $col = $doc === 'dtr' ? 'Dtr' : 'Ar';
        if (!$on) og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=NULL, {$col}By=NULL WHERE Id=?", [$id]);
        elseif ($at === null) og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=SYSUTCDATETIME(), {$col}By=? WHERE Id=?", [$by, $id]);
        else og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=?, {$col}By=? WHERE Id=?", [$at, $by, $id]);
    }
    if ($doc !== 'note') jo_audit(null, (int)$c['PersonId'], $actor, $doc === 'dtr' ? ($on ? 'dtr_received' : 'dtr_unmarked') : ($on ? 'ar_received' : 'ar_unmarked'), ($doc === 'dtr' ? 'DTR' : 'Accomplishment report').' for '.$c['Period'].($on ? ' received'.($day && $day !== jo_today() ? ' on '.jo_long_date($day) : '') : ' mark removed'));
    return og_one('SELECT Id, DtrAt, DtrBy, ArAt, ArBy, Note FROM dbo.OGJO_Compliance WHERE Id=?', [$id]);
}
/**
 * Marks many rows at once: $docs = ['dtr'], ['ar'] or ['dtr','ar']; $on false removes the marks. Rows already marked keep
 * their first date. One audit line per person and document, like marking one by one.
 */
function jo_compliance_bulk(array $actor, array $ids, array $docs, bool $on, ?string $day): array {
    $docs = array_values(array_intersect(['dtr', 'ar'], $docs));
    if (!$docs) og_fail('Choose DTR, accomplishment report, or both.', 422);
    $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
    if (!$ids) og_fail('Tick at least one person.', 422);
    if (count($ids) > 1500) og_fail('Mark at most 1,500 at a time.', 422);
    $at = jo_received_at($day); $by = mb_substr((string)$actor['name'], 0, 160);
    $changed = 0;
    og_tx(function () use ($actor, $ids, $docs, $on, $at, $day, $by, &$changed) {
        foreach (array_chunk($ids, 200) as $chunk) {
            $in = implode(',', $chunk);    // integers only
            $rows = og_all("SELECT Id, PersonId, Period, DtrAt, ArAt FROM dbo.OGJO_Compliance WHERE Id IN ($in)");
            foreach ($rows as $c) {
                foreach ($docs as $doc) {
                    $col = $doc === 'dtr' ? 'Dtr' : 'Ar';
                    $has = $c[$col.'At'] !== null;
                    if ($on === $has) continue;                    // already as asked
                    if (!$on) og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=NULL, {$col}By=NULL WHERE Id=?", [(int)$c['Id']]);
                    elseif ($at === null) og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=SYSUTCDATETIME(), {$col}By=? WHERE Id=?", [$by, (int)$c['Id']]);
                    else og_exec("UPDATE dbo.OGJO_Compliance SET {$col}At=?, {$col}By=? WHERE Id=?", [$at, $by, (int)$c['Id']]);
                    jo_audit(null, (int)$c['PersonId'], $actor, $doc === 'dtr' ? ($on ? 'dtr_received' : 'dtr_unmarked') : ($on ? 'ar_received' : 'ar_unmarked'),
                        ($doc === 'dtr' ? 'DTR' : 'Accomplishment report').' for '.$c['Period'].($on ? ' received'.($day && $day !== jo_today() ? ' on '.jo_long_date($day) : '') : ' mark removed').' (batch)');
                    $changed++;
                }
            }
        }
    });
    return ['changed'=>$changed];
}
/** Office the row is grouped under: the "report to" office (by=office) or the "charged to" office (by=fund). Same rule as the screen. */
function jo_compliance_group(array $r, string $by): string {
    $v = $by === 'fund' ? trim((string)($r['FundOffice'] ?: $r['FundCode'])) : trim((string)($r['OfficeName'] ?: $r['OfficeCode']));
    return $v !== '' ? $v : '(no office)';
}
/** The screen's filters and sort, for the printed checklist and the export (assets/joborders.js dtrView does the same). */
function jo_compliance_filter(array $rows, array $q): array {
    $by = ($q['by'] ?? '') === 'fund' ? 'fund' : 'office';
    $needle = mb_strtoupper(trim((string)($q['q'] ?? '')));
    $office = trim((string)($q['office'] ?? ''));
    $show = (string)($q['show'] ?? 'all');
    $rows = array_values(array_filter($rows, function ($r) use ($by, $needle, $office, $show, $q) {
        if ($office !== '' && jo_compliance_group($r, $by) !== $office) return false;
        if (($q['og'] ?? '') === '1' && !$r['IsOgCharged']) return false;
        $dtr = $r['DtrAt'] !== null; $ar = $r['ArAt'] !== null;
        if ($show === 'missing_dtr' && $dtr) return false;
        if ($show === 'missing_ar' && $ar) return false;
        if ($show === 'missing' && $dtr && $ar) return false;
        if ($show === 'complete' && !($dtr && $ar)) return false;
        if ($needle !== '') {
            $hay = mb_strtoupper(implode(' ', [$r['FullName'], $r['ControlNo'], $r['OfficeName'], $r['OfficeCode'], $r['Station'], $r['Position'], $r['FundOffice'], $r['Note']]));
            if (!str_contains($hay, $needle)) return false;
        }
        return true;
    }));
    $sort = (string)($q['sort'] ?? 'surname');
    $name = fn($r) => mb_strtoupper($r['LastName'].' '.$r['FullName']);
    usort($rows, function ($a, $b) use ($sort, $name, $by, $q) {
        if (($q['group'] ?? '') === '1' || $sort === 'office') { $c = strcmp(mb_strtoupper(jo_compliance_group($a, $by)), mb_strtoupper(jo_compliance_group($b, $by))); if ($c) return $c; }
        return match ($sort) {
            'surname_desc' => strcmp($name($b), $name($a)),
            'number' => strcmp((string)$a['ControlNo'], (string)$b['ControlNo']) ?: strcmp($name($a), $name($b)),
            'received' => strcmp((string)max($b['DtrAt'], $b['ArAt']), (string)max($a['DtrAt'], $a['ArAt'])) ?: strcmp($name($a), $name($b)),
            default => strcmp($name($a), $name($b)),
        };
    });
    return $rows;
}
/** Printable checklist of the month (A4): one block per office with a tick for each document received and room for notes. */
function jo_compliance_pdf(string $period, array $rows, array $q): string {
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    try {
        $s = jo_settings(); $by = ($q['by'] ?? '') === 'fund' ? 'fund' : 'office';
        $label = (new DateTimeImmutable($period.'-01'))->format('F Y');
        $pdf = jo_pdf_new($s, 'DTR and accomplishment reports — '.$label);
        $pdf->SetMargins(15, 15, 15); $pdf->SetAutoPageBreak(true, 15);
        $show = ['all'=>'Everyone', 'missing_dtr'=>'DTR not yet received', 'missing_ar'=>'Accomplishment report not yet received', 'missing'=>'Still missing a document', 'complete'=>'Complete'][(string)($q['show'] ?? 'all')] ?? 'Everyone';
        $groups = [];
        foreach ($rows as $r) $groups[jo_compliance_group($r, $by)][] = $r;
        if (($q['group'] ?? '') !== '1' && ($q['sort'] ?? '') !== 'office') $groups = ['' => $rows];
        $W = [9, 62, 34, 22, 20, 20, 13];   // #, name, position, order, DTR, AR, earlier
        $head = function () use ($pdf, $W, $label, $show, $s, $rows, $q) {
            $pdf->AddPage();
            $pdf->SetFont('helvetica', '', 8); $pdf->Cell(0, 4, $s['office_line1'].' · '.$s['office_line2'], 0, 1);
            $pdf->SetFont(jo_pdf_serif(), 'B', 14); $pdf->Cell(0, 7, 'DTR and accomplishment reports — '.$label, 0, 1);
            $pdf->SetFont('helvetica', '', 8.5);
            $pdf->Cell(0, 5, $show.(trim((string)($q['q'] ?? '')) !== '' ? ' · search “'.trim((string)$q['q']).'”' : '').(trim((string)($q['office'] ?? '')) !== '' ? ' · '.trim((string)$q['office']) : '').' · '.count($rows).' personnel · printed '.jo_now()->format('M j, Y g:i A'), 0, 1);
            $pdf->Ln(1);
        };
        $cols = function () use ($pdf, $W) {
            $pdf->SetFont('helvetica', 'B', 7.5); $pdf->SetFillColor(238, 242, 241);
            foreach (['#', 'Name', 'Position', 'Order no.', 'DTR', 'Acc. report', 'Earlier'] as $i => $t) $pdf->Cell($W[$i], 6, $t, 'B', 0, $i >= 4 ? 'C' : 'L', true);
            $pdf->Ln();
        };
        $head();
        $n = 0;
        foreach ($groups as $g => $list) {
            if ($pdf->GetY() > 255) $head();
            if ($g !== '') {
                $dtr = count(array_filter($list, fn($r) => $r['DtrAt'] !== null)); $ar = count(array_filter($list, fn($r) => $r['ArAt'] !== null));
                $pdf->Ln(2); $pdf->SetFont('helvetica', 'B', 10); $pdf->Cell(120, 6, $g, 0, 0);
                $pdf->SetFont('helvetica', '', 8); $pdf->Cell(0, 6, count($list).' · DTR '.$dtr.'/'.count($list).' · AR '.$ar.'/'.count($list), 0, 1, 'R');
            }
            $cols(); $i = 0;
            foreach ($list as $r) {
                if ($pdf->GetY() > 275) { $head(); $cols(); }
                $i++; $n++;
                $pdf->SetFont('helvetica', '', 8);
                $name = $r['LastName'] !== '' && str_ends_with(mb_strtoupper($r['FullName']), mb_strtoupper($r['LastName'])) ? $r['LastName'].', '.trim(mb_substr($r['FullName'], 0, mb_strlen($r['FullName']) - mb_strlen($r['LastName']))) : $r['FullName'];
                $pdf->Cell($W[0], 6, (string)$i, 'B', 0, 'L');
                $pdf->Cell($W[1], 6, mb_strimwidth($name, 0, 40, '…'), 'B', 0, 'L');
                $pdf->Cell($W[2], 6, mb_strimwidth((string)$r['Position'], 0, 22, '…'), 'B', 0, 'L');
                $pdf->Cell($W[3], 6, (string)$r['ControlNo'], 'B', 0, 'L');
                foreach (['DtrAt', 'ArAt'] as $k => $col) {
                    $x = $pdf->GetX(); $y = $pdf->GetY(); $w = $W[4 + $k];
                    $pdf->Cell($w, 6, '', 'B', 0);
                    if ($r[$col] !== null) {
                        $d = (new DateTimeImmutable(substr((string)$r[$col], 0, 19), new DateTimeZone('UTC')))->setTimezone(jo_tz())->format('M j');
                        $pdf->SetFont('zapfdingbats', '', 8); $pdf->Text($x + 3, $y + 1.3, '4');
                        $pdf->SetFont('helvetica', '', 7); $pdf->Text($x + 7.5, $y + 1.5, $d);
                    } else { $pdf->Rect($x + $w / 2 - 1.8, $y + 1.2, 3.6, 3.6); }
                    $pdf->SetXY($x + $w, $y);
                }
                $pdf->SetFont('helvetica', '', 7.5);
                $pdf->Cell($W[6], 6, $r['EarlierMissing'] ? (string)$r['EarlierMissing'] : '', 'B', 1, 'C');
            }
        }
        if (!$rows) { $pdf->SetFont('helvetica', '', 10); $pdf->Cell(0, 10, 'No one matches.', 0, 1); }
        $pdf->Ln(4); $pdf->SetFont('helvetica', '', 7); $pdf->MultiCell(0, 4, 'A tick with a date: received on that day. Empty box: not yet received. "Earlier": earlier months still missing a DTR or accomplishment report.', 0, 'L');
        return $pdf->Output('dtr.pdf', 'S');
    } finally { error_reporting($level); }
}
function jo_compliance_add(array $actor, string $period, int $personId): array {
    jo_person($personId);
    if (!preg_match('/^\d{4}-\d{2}$/', $period)) og_fail('Choose a month.', 422);
    $o = og_one("SELECT TOP (1) Id FROM dbo.OGJO_Orders WHERE PersonId=? AND Status='signed' ORDER BY EffectiveTo DESC", [$personId]);
    og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Compliance WHERE PersonId=? AND Period=?) INSERT dbo.OGJO_Compliance(PersonId,OrderId,Period) VALUES(?,?,?)', [$personId, $period, $personId, $o['Id'] ?? null, $period]);
    jo_audit(null, $personId, $actor, 'dtr_row_added', "Added to the DTR / AR list for $period");
    return ['ok'=>true];
}

/* ======================================================================= activity */

function jo_activity(int $page = 1): array {
    $rows = og_all("SELECT TOP (80) a.Id, a.OrderId, a.PersonId, a.ActorName, a.ActionName, a.Summary, a.CreatedAt, o.ControlNo, o.TempNo, p.FullName
        FROM dbo.OGJO_Audit a LEFT JOIN dbo.OGJO_Orders o ON o.Id=a.OrderId LEFT JOIN dbo.OGJO_Persons p ON p.Id=COALESCE(a.PersonId, o.PersonId) ORDER BY a.Id DESC");
    return ['rows'=>$rows, 'page'=>$page];
}

/* ======================================================================= import of the JO Database spreadsheet (.xlsx) */

/** Minimal .xlsx reader: returns ['SheetName' => [[cell, cell, …], …]] with dates converted to 'YYYY-MM-DD'. */
function jo_xlsx_read(string $bytes): array {
    if (!class_exists('ZipArchive')) og_fail('The PHP zip extension is needed to read .xlsx files.', 503);
    $tmp = tempnam(sys_get_temp_dir(), 'ogjo'); file_put_contents($tmp, $bytes);
    $zip = new ZipArchive();
    if ($zip->open($tmp) !== true) { @unlink($tmp); og_fail('The file is not a valid .xlsx workbook.', 422); }
    $read = fn(string $name) => ($x = $zip->getFromName($name)) === false ? null : $x;
    $shared = [];
    if (($ss = $read('xl/sharedStrings.xml')) !== null) {
        $sx = simplexml_load_string($ss); if ($sx) foreach ($sx->si as $si) { $t = ''; foreach ($si->xpath('.//*[local-name()="t"]') as $tt) $t .= (string)$tt; $shared[] = $t; }
    }
    // date styles: cellXfs with a numFmtId that is a date format
    $dateXf = [];
    if (($st = $read('xl/styles.xml')) !== null && ($sx = simplexml_load_string($st))) {
        $custom = []; foreach ($sx->numFmts->numFmt ?? [] as $nf) $custom[(int)$nf['numFmtId']] = (string)$nf['formatCode'];
        $i = 0; foreach ($sx->cellXfs->xf ?? [] as $xf) { $id = (int)$xf['numFmtId']; $fmt = $custom[$id] ?? ''; $isDate = ($id >= 14 && $id <= 22) || ($id >= 45 && $id <= 47) || ($fmt !== '' && preg_match('/[dmy]/i', preg_replace('/\[[^\]]*\]|"[^"]*"/', '', $fmt)) && !preg_match('/[#0]/', $fmt)); if ($isDate) $dateXf[$i] = true; $i++; }
    }
    $wb = simplexml_load_string((string)$read('xl/workbook.xml')); $rels = simplexml_load_string((string)$read('xl/_rels/workbook.xml.rels'));
    $relMap = []; foreach ($rels->Relationship ?? [] as $r) $relMap[(string)$r['Id']] = (string)$r['Target'];
    $out = [];
    foreach ($wb->sheets->sheet ?? [] as $sh) {
        $rid = (string)$sh->attributes('http://schemas.openxmlformats.org/officeDocument/2006/relationships')['id'];
        $target = $relMap[$rid] ?? ''; if ($target === '') continue;
        $path = str_starts_with($target, '/') ? ltrim($target, '/') : 'xl/'.$target;
        $xml = $read($path); if ($xml === null) continue;
        $sx = simplexml_load_string($xml); if (!$sx) continue;
        $rows = [];
        foreach ($sx->sheetData->row ?? [] as $row) {
            $cells = [];
            foreach ($row->c as $c) {
                $ref = (string)$c['r']; preg_match('/^([A-Z]+)/', $ref, $m); $col = 0; foreach (str_split($m[1] ?? 'A') as $ch) $col = $col * 26 + (ord($ch) - 64); $col--;
                $t = (string)$c['t']; $sIdx = (int)$c['s']; $v = null;
                if ($t === 's') $v = $shared[(int)$c->v] ?? '';
                elseif ($t === 'inlineStr') $v = (string)($c->is->t ?? '');
                elseif ($t === 'b') $v = ((string)$c->v) === '1' ? 'TRUE' : 'FALSE';
                elseif (isset($c->v)) { $raw = (string)$c->v; $v = (!empty($dateXf[$sIdx]) && is_numeric($raw)) ? jo_excel_date((float)$raw) : $raw; }
                if ($v !== null) $cells[$col] = $v;
            }
            if ($cells) { $max = max(array_keys($cells)); $line = array_fill(0, $max + 1, ''); foreach ($cells as $k => $v) $line[$k] = $v; $rows[] = $line; }
        }
        $out[(string)$sh['name']] = $rows;
    }
    $zip->close(); @unlink($tmp);
    return $out;
}
function jo_excel_date(float $serial): string {
    $days = (int)floor($serial);                                      // Excel's 1900 system: day 1 = 1900-01-01, with the phantom 1900-02-29 (serial 60)
    return (new DateTimeImmutable('1899-12-30'))->modify('+'.($days - ($days < 60 ? 1 : 0)).' days')->format('Y-m-d');
}
/** Maps the spreadsheet's REMARKS column to status, signature mode and a kept note. */
function jo_import_remark(string $r): array {
    $k = mb_strtolower(trim($r));
    $status = 'signed'; $sign = 'imported'; $note = $r;
    if ($k === '') return ['signed', 'imported', ''];
    if (str_starts_with($k, 'cancel')) $status = 'cancelled';
    elseif (preg_match('/^end\b|^ended|di i-?renew|not renewed|replace/u', $k)) $status = 'ended';
    if (preg_match('/dig(ital)?\.? ?sig|dict e-?sig/u', $k)) $sign = 'digital';
    elseif (preg_match('/e-?sig|for sig/u', $k)) $sign = 'esig';
    elseif (preg_match('/^(ok|okay|k|good|done)\b/u', $k)) { $sign = 'wet'; $note = ''; }
    return [$status, $sign, mb_substr(trim($note), 0, 200)];
}
/** "OG-PROV. GUARD" → office OG + station "PROV. GUARD"; "SP BING" → the office matching SP + station "BING"; unknown → fund office + whole text as station. */
function jo_import_office(string $text, array $offices, int $fundOfficeId): array {
    $t = trim($text);
    if ($t === '') return [$fundOfficeId, ''];
    $byCode = []; foreach ($offices as $o) $byCode[mb_strtoupper($o['Code'])] = (int)$o['Id'];
    $u = mb_strtoupper($t);
    if (isset($byCode[$u])) return [$byCode[$u], ''];
    if (preg_match('/^([A-Z0-9&.]+)\s*[-–\s]\s*(.+)$/u', $u, $m) && isset($byCode[rtrim($m[1], '.')])) return [$byCode[rtrim($m[1], '.')], trim($m[2])];
    foreach ($byCode as $code => $id) if (mb_strlen($code) >= 3 && str_starts_with($u, $code.' ')) return [$id, trim(mb_substr($u, mb_strlen($code)))];
    return [$fundOfficeId, mb_substr($t, 0, 160)];
}
const JO_IMPORT_MONTHS = ['JANUARY'=>1, 'FEBRUARY'=>2, 'MARCH'=>3, 'APRIL'=>4, 'MAY'=>5, 'JUNE'=>6, 'JULY'=>7, 'AUGUST'=>8, 'SEPTEMBER'=>9, 'OCTOBER'=>10, 'NOVEMBER'=>11, 'DECEMBER'=>12];
/** Reads every sheet of the JO Database workbook. $commit=false → preview counts and issues only. */
function jo_import(array $actor, string $uploadId, int $year, bool $commit): array {
    $bytes = jo_blob('SELECT Content FROM dbo.OGJO_Uploads WHERE Id=? AND Kind=?', [$uploadId, 'xlsx']);
    if ($bytes === null) og_fail('Upload the spreadsheet again.', 404);
    $sheets = jo_xlsx_read($bytes);
    $offices = jo_offices(false);
    if (!$offices) og_fail('Sync or add the office list first (Settings → Offices), so funds and offices can be matched.', 422);
    $byCode = []; foreach ($offices as $o) $byCode[mb_strtoupper($o['Code'])] = (int)$o['Id'];
    $ogId = jo_og_office_id();
    $records = []; $issues = []; $seen = []; $unknownFunds = []; $unknownOffices = []; $dtrMarks = 0;
    foreach ($sheets as $sheetName => $rows) {
        $header = null; $hdrIdx = -1;
        foreach ($rows as $i => $r) { $up = array_map(fn($c) => mb_strtoupper(trim((string)$c)), $r); if (in_array('CONTROL NUMBER', $up, true) && in_array('NAME', $up, true)) { $header = $up; $hdrIdx = $i; break; } }
        if ($header === null) continue;
        $col = fn(string $name) => array_search($name, $header, true);
        $cControl = $col('CONTROL NUMBER'); $cIssued = $col('DATE ISSUED'); $cStart = $col('WORK STARTED'); $cUntil = $col('UNTIL'); $cName = $col('NAME'); $cOffice = $col('OFFICE'); $cFund = $col('FUND'); $cRemarks = $col('REMARKS');
        $monthCols = []; foreach ($header as $ci => $h) if (isset(JO_IMPORT_MONTHS[$h])) $monthCols[$ci] = JO_IMPORT_MONTHS[$h];
        foreach (array_slice($rows, $hdrIdx + 1) as $r) {
            $control = trim((string)($r[$cControl] ?? '')); $name = trim((string)($r[$cName] ?? ''));
            if ($control === '' || $name === '') continue;
            if (!preg_match('/^0*(\d{1,5})\s*-\s*(\d{4})$/', $control, $m)) { $issues[] = "$sheetName: control number “{$control}” ($name) not understood — skipped"; continue; }
            $seq = (int)$m[1]; $cy = (int)$m[2];
            if ($cy !== $year) { $issues[] = "$sheetName: “{$control}” ($name) read as year $year (typo in the sheet)"; }
            if (isset($seen[$seq])) { $issues[] = "$sheetName: control number {$seq} appears twice — second row ($name) skipped; please number it by hand"; continue; }
            $seen[$seq] = true;
            $issued = jo_import_date($r[$cIssued] ?? ''); $start = jo_import_date($r[$cStart] ?? ''); $until = jo_import_date($r[$cUntil] ?? '');
            if ($start === null) $start = $issued; if ($issued === null) $issued = $start;
            if ($issued === null) { $issues[] = "$sheetName: {$control} ($name) has no date — skipped"; continue; }
            if ($until === null) { $until = $start; $issues[] = "$sheetName: {$control} ($name) has no UNTIL date — set to the start date; please correct"; }
            $fundText = mb_strtoupper(trim((string)($r[$cFund] ?? ''))); $fundOffice = null; $fundName = '';
            if ($fundText !== '') {
                if (isset($byCode[$fundText])) $fundOffice = $byCode[$fundText];
                elseif (preg_match('/^([A-Z0-9&.]+)[\s-]+(.+)$/', $fundText, $fm) && isset($byCode[$fm[1]])) { $fundOffice = $byCode[$fm[1]]; $fundName = trim($fundText); }
            }
            if ($fundOffice === null) { $unknownFunds[$fundText ?: '(blank)'] = ($unknownFunds[$fundText ?: '(blank)'] ?? 0) + 1; $fundOffice = $ogId ?? (int)$offices[0]['Id']; $fundName = $fundText; }
            [$officeId, $station] = jo_import_office((string)($r[$cOffice] ?? ''), $offices, $fundOffice);
            if ($officeId === $fundOffice && $station === mb_substr(trim((string)($r[$cOffice] ?? '')), 0, 160) && $station !== '') $unknownOffices[$station] = ($unknownOffices[$station] ?? 0) + 1;
            [$status, $sign, $note] = jo_import_remark((string)($r[$cRemarks] ?? ''));
            $marks = []; foreach ($monthCols as $ci => $mo) if (trim((string)($r[$ci] ?? '')) !== '') $marks[] = sprintf('%04d-%02d', $year, $mo);
            $dtrMarks += count($marks);
            $records[] = ['seq'=>$seq, 'name'=>$name, 'issued'=>$issued, 'start'=>$start, 'until'=>$until, 'officeId'=>$officeId, 'station'=>$station, 'fundOfficeId'=>$fundOffice, 'fundName'=>$fundName, 'status'=>$status, 'sign'=>$sign, 'note'=>$note, 'marks'=>$marks, 'og'=>$fundOffice === $ogId];
        }
    }
    if (!$records) og_fail('No job-order rows were found. The sheet needs the columns CONTROL NUMBER, DATE ISSUED, WORK STARTED, UNTIL, NAME, OFFICE, FUND, REMARKS.', 422);
    arsort($unknownFunds); arsort($unknownOffices);
    $summary = ['rows'=>count($records), 'ogCharged'=>count(array_filter($records, fn($x) => $x['og'])), 'maxSeq'=>max(array_column($records, 'seq')), 'year'=>$year, 'dtrMarks'=>$dtrMarks,
        'unknownFunds'=>array_slice($unknownFunds, 0, 30, true), 'stationsAsText'=>array_slice($unknownOffices, 0, 60, true), 'issues'=>array_slice($issues, 0, 200), 'issueCount'=>count($issues)];
    if (!$commit) return $summary;
    $already = (int)og_one('SELECT COUNT(*) AS n FROM dbo.OGJO_Orders WHERE Yr=? AND Seq IS NOT NULL', [$year])['n'];
    if ($already) og_fail("Year $year already has $already numbered orders. The import is for an empty year only.", 409);
    $persons = []; $created = 0; $comp = 0;
    og_tx(function () use ($actor, $records, $year, &$persons, &$created, &$comp, $uploadId) {
        foreach ($records as $x) {
            $key = jo_name_key($x['name']);
            if (!isset($persons[$key])) {
                $ex = og_one('SELECT Id, IsOgCharged FROM dbo.OGJO_Persons WHERE NameKey=?', [$key]);
                if ($ex) { $persons[$key] = (int)$ex['Id']; if ($x['og'] && !(int)$ex['IsOgCharged']) og_exec('UPDATE dbo.OGJO_Persons SET IsOgCharged=1 WHERE Id=?', [$ex['Id']]); }
                else {
                    $p = jo_split_name($x['name']);
                    $persons[$key] = (int)og_one('INSERT dbo.OGJO_Persons(FullName,LastName,FirstName,MiddleName,ExtName,NameKey,IsOgCharged) OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?)', [mb_strtoupper($p['full']), mb_strtoupper($p['last']), mb_strtoupper($p['first']), mb_strtoupper($p['middle']), mb_strtoupper($p['ext']), $key, $x['og'] ? 1 : 0])['id'];
                }
            } elseif ($x['og']) og_exec('UPDATE dbo.OGJO_Persons SET IsOgCharged=1 WHERE Id=? AND IsOgCharged=0', [$persons[$key]]);
            $pid = $persons[$key];
            $fundName = $x['fundName'] !== '' ? $x['fundName'] : (string)og_one('SELECT Name FROM dbo.OGJO_Offices WHERE Id=?', [$x['fundOfficeId']])['Name'];
            $oid = (int)og_one("INSERT dbo.OGJO_Orders(Yr,Seq,ControlNo,TempNo,PersonId,Position,OfficeId,Station,FundOfficeId,FundName,OrderDate,EffectiveFrom,EffectiveTo,Status,SignatureMode,Remarks,ImportRemarks,IsImported,CreatedBy,CreatedByName,ApprovedAt,SignedAt)
                OUTPUT INSERTED.Id AS id VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,1,?,?,?,?)",
                [$year, $x['seq'], jo_control_no($year, $x['seq']), 'IMP-'.$year.'-'.sprintf('%05d', $x['seq']), $pid, 'Support Staff', $x['officeId'], $x['station'], $x['fundOfficeId'], mb_substr($fundName, 0, 200), $x['issued'], $x['start'], $x['until'],
                 $x['status'], $x['sign'], $x['note'] !== '' ? 'Imported remark: '.$x['note'] : '', mb_substr($x['note'], 0, 200), (string)$actor['id'], mb_substr((string)$actor['name'], 0, 160), $x['issued'].' 00:00:00', $x['issued'].' 00:00:00'])['id'];
            $created++;
            if ($x['og']) foreach ($x['marks'] as $period) {
                og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Compliance WHERE PersonId=? AND Period=?) INSERT dbo.OGJO_Compliance(PersonId,OrderId,Period,DtrAt,DtrBy,Note) VALUES(?,?,?,SYSUTCDATETIME(),?,?)', [$pid, $period, $pid, $oid, $period, 'Imported from JO Database', 'DTR mark imported from the spreadsheet']);
                $comp++;
            }
        }
        og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGJO_Sequences WHERE Yr=?) INSERT dbo.OGJO_Sequences(Yr) VALUES(?)', [$year, $year]);
        og_exec('UPDATE dbo.OGJO_Sequences SET LastSeq=CASE WHEN LastSeq<? THEN ? ELSE LastSeq END WHERE Yr=?', [max(array_column($records, 'seq')), max(array_column($records, 'seq')), $year]);
        jo_position_touch('Support Staff');
        og_exec('DELETE dbo.OGJO_Uploads WHERE Id=?', [$uploadId]);
        jo_audit(null, null, $actor, 'import_done', "Imported $created job orders of $year from the JO Database spreadsheet (".count($persons)." persons, $comp DTR marks)");
    });
    return $summary + ['created'=>$created, 'persons'=>count($persons), 'compliance'=>$comp];
}
function jo_import_date(mixed $v): ?string {
    $v = trim((string)$v);
    if ($v === '') return null;
    if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) && checkdate((int)$m[2], (int)$m[3], (int)$m[1])) return "$m[1]-$m[2]-$m[3]";
    if (is_numeric($v)) return jo_excel_date((float)$v);
    $t = strtotime($v); return $t ? date('Y-m-d', $t) : null;
}
function jo_upload_store(array $actor, string $kind, string $name, string $bytes): string {
    if (strlen($bytes) > JO_MAX_UPLOAD) og_fail('The file is larger than 6 MB.', 413);
    $id = bin2hex(random_bytes(16)); $id = substr($id, 0, 8).'-'.substr($id, 8, 4).'-'.substr($id, 12, 4).'-'.substr($id, 16, 4).'-'.substr($id, 20, 12);
    og_exec('DELETE dbo.OGJO_Uploads WHERE CreatedAt < DATEADD(hour, -6, SYSUTCDATETIME())');
    og_exec('INSERT dbo.OGJO_Uploads(Id,Kind,Name,Content,ActorId) VALUES(?,?,?,?,?)', [$id, $kind, mb_substr($name, 0, 200), jo_bin($bytes), (string)$actor['id']]);
    return $id;
}
