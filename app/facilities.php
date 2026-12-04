<?php
declare(strict_types=1);
/*
 * Facility Scheduler — booking of Provincial Government of Romblon facilities.
 * Public side: "PGR Facilities Booking System" (book/). Staff side: PGR-WORKSPACE → Facility Scheduler.
 *
 * Flow agreed with the Office of the Governor (Sept 30, 2026; payment-first since Oct 5, 2026):
 *   public request → email confirmation link → tracking no. OG-FAC-YYMMDD-NNN ("not yet an approval"), slot "On hold"
 *   → government function (letter):  EA approves → Confirmed (no payment)
 *   → private event (permit form):    staff endorse for payment and type the amount → Awaiting payment
 *                                      (booking slip, pay at the Treasurer within 24 h; unpaid → released)
 *                                      → staff record the payment (OR no., date, amount paid) → Paid · for approval
 *                                      → EA approves the use → Confirmed
 *   Cancellation / reschedule: separate requests from the tracking page, until the day before the event; EA decides.
 * Times are Philippine local time. Money in centavos.
 */
require_once __DIR__.'/core.php';
require_once __DIR__.'/mailer.php';
require_once __DIR__.'/notify.php';

const FB_ACTIVITY = ['civic'=>'General/Civic Organization', 'religious'=>'Religious Activity', 'sports'=>'Sports Activity',
    'lgu'=>'Local Government Function', 'national'=>'National Government Function'];
const FB_GOV_ACTIVITY = ['lgu', 'national'];
const FB_LOCATIONS = ['capitol'=>'PGR Capitol', 'suboffice'=>'PGR Sub-Office'];
const FB_HOLDING = ['new', 'awaiting_payment', 'paid', 'confirmed'];  // statuses that occupy a facility
const FB_PENDING = ['new', 'awaiting_payment', 'paid'];               // not yet approved: shown to the public as "On hold"
const FB_STATUS = ['unverified'=>'Waiting for email confirmation', 'new'=>'New request', 'awaiting_payment'=>'Endorsed · awaiting payment',
    'paid'=>'Paid · for approval', 'confirmed'=>'Approved · confirmed', 'declined'=>'Declined', 'expired'=>'Email not confirmed', 'cancelled'=>'Cancelled', 'lapsed'=>'Not paid on time'];
const FB_PUBLIC_STATUS = ['unverified'=>'Waiting for email confirmation', 'new'=>'Under review', 'awaiting_payment'=>'Endorsed for payment',
    'paid'=>'Paid · waiting for approval', 'confirmed'=>'Approved', 'declined'=>'Not approved', 'expired'=>'Email not confirmed', 'cancelled'=>'Cancelled', 'lapsed'=>'Not paid on time · schedule released'];
/* Small database changes applied automatically on first use (database/005_og_facilities_payment_first.sql does the same by hand). */
const FB_UPGRADES = [
    ["(SELECT TOP (1) 1 FROM sys.check_constraints WHERE name=N'CK_OGFB_Requests_Status' AND definition LIKE N'%''paid''%')",
     "ALTER TABLE dbo.OGFB_Requests DROP CONSTRAINT CK_OGFB_Requests_Status; ALTER TABLE dbo.OGFB_Requests ADD CONSTRAINT CK_OGFB_Requests_Status CHECK (Status IN (N'unverified', N'new', N'awaiting_payment', N'paid', N'confirmed', N'declined', N'expired', N'cancelled', N'lapsed'))",
     '"Paid · for approval" status'],
    ["COL_LENGTH(N'dbo.OGFB_Requests', N'PaidCents')", "ALTER TABLE dbo.OGFB_Requests ADD PaidCents bigint NULL", 'amount paid column'],
    ["COL_LENGTH(N'dbo.OGFB_Requests', N'EndorsedAt')", "ALTER TABLE dbo.OGFB_Requests ADD EndorsedAt datetime2(0) NULL", 'endorsement date column'],
    ["COL_LENGTH(N'dbo.OGFB_Requests', N'PaidRecordedBy')", "ALTER TABLE dbo.OGFB_Requests ADD PaidRecordedBy nvarchar(100) NULL, PaidRecordedByName nvarchar(160) NULL, PaidRecordedAt datetime2(0) NULL", 'payment recorded-by columns'],
    // Oct 6, 2026: who may book each facility online. The three public venues stay public; every other facility becomes
    // "PGR employees only" (HRMIS sign-in on the booking page). Changeable per facility in Facilities.
    ["COL_LENGTH(N'dbo.OGFB_Facilities', N'Audience')", "ALTER TABLE dbo.OGFB_Facilities ADD Audience nvarchar(12) NOT NULL CONSTRAINT DF_OGFB_Facilities_Aud DEFAULT (N'public'); "
        ."EXEC(N'UPDATE dbo.OGFB_Facilities SET Audience=N''employees'' WHERE NOT (Name LIKE N''%Covered Court%'' OR Name LIKE N''%MPB Hall%'' OR Name LIKE N''%Lagoon%'')')", 'facility audience column'],
    ["COL_LENGTH(N'dbo.OGFB_Requests', N'EmployeeHrmisId')", "ALTER TABLE dbo.OGFB_Requests ADD EmployeeHrmisId nvarchar(150) NULL, EmployeeUsername nvarchar(150) NULL", 'employee sign-in columns'],
    // Oct 7, 2026 (v3.22): these five rooms are for PGR employees only (HRMIS sign-in on the booking page). Runs once.
    ["(SELECT TOP 1 Value FROM dbo.OGFB_Settings WHERE KeyName=N'audience_v322')",
        "UPDATE dbo.OGFB_Facilities SET Audience=N'employees' WHERE Name LIKE N'%OG Conference Room%' OR Name LIKE N'%MPB Conference Room%' OR Name LIKE N'%Capitol Lobby%'"
        ." OR Name LIKE N'%Sub-Office Conference Hall%' OR Name LIKE N'%Sub Office Conference Hall%' OR Name LIKE N'%PGR Meeting Room%'; "
        ."INSERT dbo.OGFB_Settings(KeyName,Value,UpdatedBy) VALUES(N'audience_v322',N'1',N'system')", 'PGR-only rooms'],
];
const FB_AUDIENCE = ['public'=>'Open to the public', 'employees'=>'PGR employees only (HRMIS sign-in)'];
const FB_ROLES = ['staff', 'suboffice', 'approver', 'viewer'];
const FB_FILE_TYPES = ['application/pdf', 'image/jpeg', 'image/png'];
const FB_MAX_FILE = 10 * 1024 * 1024;
const FB_MAX_DAYS = 14;                                                // longest single booking
const FB_SETTINGS = ['approver_name', 'approver_title', 'pay_hours', 'pay_where', 'office_contact', 'public_notice', 'public_open'];   // public_open: '1' = the public booking page accepts new requests
const FB_SYSTEM = ['id'=>'system', 'name'=>'PGR Facilities Booking System'];

/* ======================================================================= basics */

function fb_installed(): void {
    static $ok = false;
    if ($ok) return;
    if (empty(og_one("SELECT OBJECT_ID(N'dbo.OGFB_Requests', N'U') AS id")['id']))
        og_fail('Facility Scheduler is not installed yet. Run database/003_og_facilities.sql in SQL Server Management Studio.', 503);
    $have = og_one('SELECT '.implode(',', array_map(fn($u, $i) => 'CASE WHEN '.$u[0].' IS NULL THEN 0 ELSE 1 END AS c'.$i, FB_UPGRADES, array_keys(FB_UPGRADES))));
    $missing = [];
    foreach (FB_UPGRADES as $i => $u) {
        if ((int)$have['c'.$i] === 1) continue;
        $st = @sqlsrv_query(og_db(), $u[1]);
        if ($st === false) $missing[] = $u[2]; else { sqlsrv_free_stmt($st); error_log('OG schema upgrade applied: '.$u[2]); }
    }
    if ($missing) og_fail('The Facility Scheduler needs a small database update that OG could not apply itself (missing: '.implode(', ', $missing).'). Run database/005_og_facilities_payment_first.sql and database/007_og_facilities_employees.sql in SQL Server Management Studio, then reload.', 503);
    $ok = true;
}
function fb_tz(): DateTimeZone { static $tz; return $tz ??= new DateTimeZone('Asia/Manila'); }
function fb_now(): DateTimeImmutable { return new DateTimeImmutable('now', fb_tz()); }
function fb_today(): string { return fb_now()->format('Y-m-d'); }
/** Accepts "2026-10-17T07:00", "2026-10-17 07:00" or "2026-10-17 07:00:00" (local time); returns "Y-m-d H:i:00". */
function fb_dt(mixed $v, string $label): string {
    $s = str_replace('T', ' ', trim((string)$v));
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2})(?::\d{2}(?:\.\d+)?)?$/D', $s, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[4] > 23 || (int)$m[5] > 59)
        og_fail('Enter a valid '.$label.' (date and time).', 422);
    return sprintf('%s-%s-%s %s:%s:00', $m[1], $m[2], $m[3], $m[4], $m[5]);
}
function fb_text(array $d, string $key, int $max, bool $required, string $label): string {
    $v = $d[$key] ?? '';
    if (!is_scalar($v)) og_fail('Check the '.$label.'.', 422);
    $v = trim(preg_replace('/[^\P{C}\n]+/u', '', (string)$v) ?? '');
    if ($required && $v === '') og_fail('Enter the '.$label.'.', 422);
    if (mb_strlen($v) > $max) og_fail('The '.$label.' is too long (maximum '.$max.' characters).', 422);
    return $v;
}
function fb_money(mixed $v): int {
    $s = str_replace([',', ' ', '₱'], '', trim((string)$v));
    if (!preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $s)) og_fail('Enter the amount in pesos, e.g. 12,000.00.', 422);
    [$a, $b] = array_pad(explode('.', $s), 2, '');
    return (int)$a * 100 + (int)str_pad($b, 2, '0');
}
function fb_peso(?int $c): string { return '₱'.number_format(((int)$c) / 100, 2); }
function fb_bin(string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
function fb_blob(string $sql, array $params): ?string {
    $st = og_query($sql, $params);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) og_sql_error('fetch file');
        if ($has === null) return null;
        $data = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        return $data === false ? null : ($data ?? '');
    } finally { sqlsrv_free_stmt($st); }
}
function fb_settings(): array {
    $out = array_fill_keys(FB_SETTINGS, '');
    foreach (og_all('SELECT KeyName, Value FROM dbo.OGFB_Settings') as $r) if (array_key_exists($r['KeyName'], $out)) $out[$r['KeyName']] = $r['Value'];
    if ($out['approver_name'] === '') $out['approver_name'] = 'MA. HAZELLE F. GARCIA-MAGANTE';
    if ($out['approver_title'] === '') $out['approver_title'] = 'Executive Assistant IV';
    if ((int)$out['pay_hours'] < 1) $out['pay_hours'] = '24';
    $out['public_open'] = $out['public_open'] === '1' ? '1' : '0';                         // closed until the Office turns it on
    return $out;
}
/** Is the public booking page (book/) accepting new requests? Tracking, confirmation links and change requests work either way. */
function fb_public_open(): bool { return fb_settings()['public_open'] === '1'; }
/** Message shown to the public while bookings are closed. */
function fb_closed_message(): string {
    $c = trim((string)fb_settings()['office_contact']);
    return 'Online booking is closed at the moment. Please contact the Office of the Governor'.($c !== '' ? ' — '.$c : '').'.';
}
/** Secret for public links (tracking-page keys). Set 'app_secret' in connection.php to control it. */
function fb_secret(): string {
    $c = og_config();
    return (string)($c['app_secret'] ?? '') !== '' ? (string)$c['app_secret'] : hash('sha256', 'OGFB|'.$c['server'].'|'.$c['database'].'|'.$c['password']);
}
function fb_key(string $trackingNo, string $email): string { return substr(hash_hmac('sha256', strtoupper($trackingNo).'|'.mb_strtolower(trim($email)), fb_secret()), 0, 32); }
/** Where the public pages live, for links in emails. 'booking_url' in connection.php overrides it. */
function fb_public_url(): string {
    $c = og_config();
    if (!empty($c['booking_url'])) return rtrim((string)$c['booking_url'], '/').'/';
    $https = !empty($_SERVER['HTTPS']) && strtolower((string)$_SERVER['HTTPS']) !== 'off';
    $root = rtrim(preg_replace('#/(book|facilities)$#', '', str_replace('\\', '/', dirname((string)($_SERVER['SCRIPT_NAME'] ?? '/')))), '/');
    return ($https ? 'https' : 'http').'://'.($_SERVER['HTTP_HOST'] ?? 'localhost').$root.'/book/';
}
function fb_when(string $start, string $end): string {
    $a = new DateTimeImmutable($start, fb_tz()); $b = new DateTimeImmutable($end, fb_tz());
    if ($a->format('Y-m-d') === $b->format('Y-m-d')) return $a->format('D, M j, Y').' · '.$a->format('g:i A').' – '.$b->format('g:i A');
    return $a->format('D, M j, g:i A').' – '.$b->format('D, M j, Y, g:i A');
}

/* ======================================================================= access */

function fb_roles(array $user): array {
    $roles = array_column(og_all('SELECT RoleName FROM dbo.OGFB_Access WHERE ActorId=? AND IsActive=1', [(string)$user['id']]), 'RoleName');
    pgr_require_module($user, 'facilities');   // v4.0: module turned off for this account
    if (pgr_admin_can($user, 'modules')) $roles[] = 'admin';   // v4.0: Business-module administrator right (was: every Super Admin)
    if (!$roles) og_fail('You do not have access to Facility Scheduler yet. Ask a PGR-WORKSPACE administrator to give you a role in Users & Access Rights.', 403);
    return array_values(array_unique($roles));
}
function fb_can(array $roles, string ...$allowed): bool { return (bool)array_intersect($roles, $allowed); }
/** Locations a person may see and work on. A Sub-Office manager sees only PGR Sub-Office facilities. */
function fb_locations(array $roles): array {
    return fb_can($roles, 'staff', 'approver', 'viewer', 'admin') ? array_keys(FB_LOCATIONS) : ['suboffice'];
}
function fb_facility(int $id): array {
    $f = og_one('SELECT Id, Name, Location, Capacity, Description, Amenities, RateNote, BufferMinutes, IsActive, SortOrder, Audience, CASE WHEN Photo IS NULL THEN 0 ELSE 1 END AS HasPhoto FROM dbo.OGFB_Facilities WHERE Id=?', [$id]);
    if (!$f) og_fail('Facility not found.', 404);
    return $f;
}
/** Staff actions on one facility: Capitol staff everywhere, Sub-Office manager only at the Sub-Office. */
function fb_require_manage(array $roles, array $facility): void {
    if (fb_can($roles, 'staff', 'admin')) return;
    if (fb_can($roles, 'suboffice') && $facility['Location'] === 'suboffice') return;
    og_fail('Your role does not allow this action for '.$facility['Name'].'.', 403);
}
function fb_require_see(array $roles, array $facility): void {
    if (!in_array($facility['Location'], fb_locations($roles), true)) og_fail('This booking is not in your area.', 403);
}

/* ======================================================================= writes, audit, mail queue */

function fb_write(callable $work): mixed {
    $GLOBALS['fb_mail_queue'] = [];
    try {
        $out = og_tx(function () use ($work) {
            $lock = og_one("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=N'OGFB_WRITE',@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=10000; SELECT @r AS code;");
            if (!$lock || (int)$lock['code'] < 0) og_fail('Another booking is being saved. Please try again.', 409);
            return $work();
        });
    } catch (Throwable $e) { $GLOBALS['fb_mail_queue'] = []; throw $e; }
    fb_send_queued();
    return $out;
}
function fb_audit(?int $requestId, array $actor, string $action, string $summary, bool $public = false): void {
    og_exec('INSERT dbo.OGFB_Audit(RequestId,ActorId,ActorName,ActionName,Summary,IsPublic) VALUES(?,?,?,?,?,?)',
        [$requestId, (string)$actor['id'], mb_substr((string)$actor['name'], 0, 160), $action, mb_substr($summary, 0, 500), $public ? 1 : 0]);
}
function fb_request(int $id, bool $lock = false): array {
    $r = og_one('SELECT r.*, f.Name AS FacilityName, f.Location, f.Capacity, f.BufferMinutes FROM dbo.OGFB_Requests r'.($lock ? ' WITH(UPDLOCK,HOLDLOCK)' : '').'
        JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId WHERE r.Id=?', [$id]);
    if (!$r) og_fail('Booking not found.', 404);
    return $r;
}
function fb_touch(int $id, ?string $status = null): void {
    og_exec('UPDATE dbo.OGFB_Requests SET '.($status ? 'Status=?,' : '').'VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', $status ? [$status, $id] : [$id]);
}
function fb_check_version(array $r, array $d): void {
    if (isset($d['version']) && (int)$d['version'] !== (int)$r['VersionNo']) og_fail('Someone else just updated this booking. Close it and open it again.', 409);
}
function fb_next_tracking(): string {
    $key = fb_now()->format('ymd');
    $row = og_one('SELECT LastNo FROM dbo.OGFB_Sequences WITH(UPDLOCK,HOLDLOCK) WHERE DateKey=?', [$key]);
    if ($row) { $n = (int)$row['LastNo'] + 1; og_exec('UPDATE dbo.OGFB_Sequences SET LastNo=? WHERE DateKey=?', [$n, $key]); }
    else { $n = 1; og_exec('INSERT dbo.OGFB_Sequences(DateKey,LastNo) VALUES(?,1)', [$key]); }
    return 'OG-FAC-'.$key.'-'.str_pad((string)$n, 3, '0', STR_PAD_LEFT);
}

/** Other bookings that overlap [start, end) at a facility, including the facility's set-up / clean-up time. */
function fb_clashes(int $facilityId, string $start, string $end, int $excludeId = 0, array $statuses = FB_HOLDING): array {
    $buf = (int)(og_one('SELECT BufferMinutes FROM dbo.OGFB_Facilities WHERE Id=?', [$facilityId])['BufferMinutes'] ?? 0);
    $marks = implode(',', array_fill(0, count($statuses), '?'));
    return og_all("SELECT Id, TrackingNo, Kind, Status, EventName, Organization, StartAt, EndAt FROM dbo.OGFB_Requests
        WHERE FacilityId=? AND Id<>? AND Status IN ($marks) AND StartAt < DATEADD(minute, ?, ?) AND EndAt > DATEADD(minute, ?, ?) ORDER BY StartAt",
        array_merge([$facilityId, $excludeId], $statuses, [$buf, $end, -$buf, $start]));
}

/** Releases unpaid approved bookings after the payment deadline and drops unconfirmed emails after 24 hours. */
function fb_sweep(): void {
    static $done = false;
    if ($done) return; $done = true;
    try {
        $now = fb_now()->format('Y-m-d H:i:s');
        $late = og_all("SELECT Id FROM dbo.OGFB_Requests WHERE Status='awaiting_payment' AND PayDueAt IS NOT NULL AND PayDueAt < ?", [$now]);
        foreach ($late as $row) {
            fb_write(function () use ($row, $now) {
                $r = fb_request((int)$row['Id'], true);
                if ($r['Status'] !== 'awaiting_payment' || $r['PayDueAt'] >= $now) return null;
                fb_touch((int)$r['Id'], 'lapsed');
                fb_audit((int)$r['Id'], FB_SYSTEM, 'lapsed', 'Not paid by '.fb_fmt_local($r['PayDueAt']).' — the schedule was released.', true);
                fb_queue_mail('lapsed', $r);
                return null;
            });
        }
        og_exec("UPDATE dbo.OGFB_Requests SET Status='expired', UpdatedAt=SYSUTCDATETIME() WHERE Status='unverified' AND VerifyExpires < SYSUTCDATETIME()");
        og_exec('DELETE FROM dbo.OGFB_Uploads WHERE CreatedAt < DATEADD(hour,-12,SYSUTCDATETIME())');
    } catch (Throwable $e) { error_log('OG facilities sweep: '.$e->getMessage()); }
}
function fb_fmt_local(?string $v): string { return $v ? (new DateTimeImmutable($v, fb_tz()))->format('M j, Y, g:i A') : ''; }

/* ======================================================================= uploads (letters, photos) */

function fb_chunk_bytes(): int {
    $toBytes = function (string $v): int { $n = (int)$v; $u = strtolower(substr(trim($v), -1)); return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n)); };
    $limits = array_filter([$toBytes((string)ini_get('upload_max_filesize')), $toBytes((string)ini_get('post_max_size'))], fn($x) => $x > 0);
    $limit = $limits ? min($limits) : 2 << 20;
    return max(16 * 1024, min(4 << 20, $limit - min(128 * 1024, intdiv($limit, 4))));
}
function fb_receive_chunk(string $owner, array $d, string $bytes): array {
    $id = (string)($d['uploadId'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) og_fail('Invalid upload. Please choose the file again.', 400);
    $index = filter_var($d['index'] ?? null, FILTER_VALIDATE_INT); $total = filter_var($d['total'] ?? null, FILTER_VALIDATE_INT); $size = filter_var($d['size'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || $total === false || $size === false || $total < 1 || $total > 1000 || $index < 0 || $index >= $total) og_fail('Invalid upload part. Please try again.', 400);
    if ($size < 1 || $size > FB_MAX_FILE) og_fail('The file is larger than 10 MB. Scan at a lower resolution and try again.', 413);
    if ($bytes === '' || strlen($bytes) > fb_chunk_bytes() + 1024) og_fail('Part of the file did not arrive correctly. Please try again.', 422);
    $name = mb_substr(basename(fb_text($d, 'name', 255, true, 'file name')), 0, 200);
    return og_tx(function () use ($owner, $id, $index, $total, $size, $bytes, $name) {
        if ($index === 0) {
            if (og_one('SELECT UploadId FROM dbo.OGFB_Uploads WHERE UploadId=?', [$id])) og_fail('This upload already started. Please choose the file again.', 409);
            og_exec('INSERT dbo.OGFB_Uploads(UploadId,OwnerKey,OriginalName,DeclaredSize,TotalChunks,ReceivedChunks,Content) VALUES(?,?,?,?,?,1,?)', [$id, $owner, $name, $size, $total, fb_bin($bytes)]);
        } else {
            $u = og_one('SELECT OwnerKey,TotalChunks,ReceivedChunks FROM dbo.OGFB_Uploads WITH(UPDLOCK,HOLDLOCK) WHERE UploadId=?', [$id]);
            if (!$u || $u['OwnerKey'] !== $owner || (int)$u['TotalChunks'] !== $total || (int)$u['ReceivedChunks'] !== $index) og_fail('The upload was interrupted. Please choose the file again.', 409);
            og_exec('UPDATE dbo.OGFB_Uploads SET Content.WRITE(?,NULL,NULL),ReceivedChunks=ReceivedChunks+1 WHERE UploadId=?', [fb_bin($bytes), $id]);
        }
        $len = (int)og_one('SELECT DATALENGTH(Content) AS n FROM dbo.OGFB_Uploads WHERE UploadId=?', [$id])['n'];
        if ($len > $size) og_fail('The upload is larger than expected. Please choose the file again.', 409);
        return ['uploadId'=>$id, 'received'=>$index + 1, 'total'=>$total];
    });
}
function fb_take_upload(string $owner, string $uploadId, array $types = FB_FILE_TYPES): array {
    if (!preg_match('/^[a-f0-9-]{36}$/D', $uploadId)) og_fail('Attach the file again.', 422);
    $u = og_one('SELECT OwnerKey,OriginalName,DeclaredSize,TotalChunks,ReceivedChunks,DATALENGTH(Content) AS Len FROM dbo.OGFB_Uploads WITH(UPDLOCK,HOLDLOCK) WHERE UploadId=?', [$uploadId]);
    if (!$u || $u['OwnerKey'] !== $owner) og_fail('The uploaded file was not found. Please attach it again.', 409);
    if ((int)$u['ReceivedChunks'] !== (int)$u['TotalChunks'] || (int)$u['Len'] !== (int)$u['DeclaredSize']) og_fail('The file did not finish uploading. Please attach it again.', 409);
    $bytes = (string)fb_blob('SELECT Content FROM dbo.OGFB_Uploads WHERE UploadId=?', [$uploadId]);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($bytes);
    if (!in_array($mime, $types, true)) og_fail($types === FB_FILE_TYPES ? 'Only PDF, JPG and PNG files are accepted.' : 'Use a JPG or PNG photo.', 422);
    og_exec('DELETE FROM dbo.OGFB_Uploads WHERE UploadId=?', [$uploadId]);
    return ['bytes'=>$bytes, 'mime'=>$mime, 'size'=>strlen($bytes), 'name'=>$u['OriginalName'] ?: 'file'];
}

/* ======================================================================= booking input */

/** Validates what the public (or staff) typed. Public bookings may start the same day, as long as the start time has not passed. */
function fb_booking_input(array $d, bool $public, ?array $employee = null): array {
    $fid = filter_var($d['facilityId'] ?? null, FILTER_VALIDATE_INT);
    if (!$fid) og_fail('Choose a facility.', 422);
    $f = fb_facility((int)$fid);
    if (!(int)$f['IsActive']) og_fail($f['Name'].' is not open for booking.', 409);
    if ($public && ($f['Audience'] ?? 'public') === 'employees' && !$employee) og_fail('This facility is for employees of the Provincial Government. Sign in with your HRMIS account first.', 401);
    $start = fb_dt($d['start'] ?? '', 'start'); $end = fb_dt($d['end'] ?? '', 'end');
    if ($end <= $start) og_fail('The end must be later than the start.', 422);
    if ((strtotime($end) - strtotime($start)) > FB_MAX_DAYS * 86400) og_fail('One booking can cover at most '.FB_MAX_DAYS.' days. Send separate requests for longer events.', 422);
    if ($public && $start <= fb_now()->format('Y-m-d H:i:00')) og_fail('The start must be later than now. Same-day bookings are allowed as long as the time has not passed.', 422);
    $activity = (string)($d['activityType'] ?? '');
    if (!array_key_exists($activity, FB_ACTIVITY)) og_fail('Choose the type of activity.', 422);
    $att = trim((string)($d['attendees'] ?? ''));
    if ($att !== '' && (!ctype_digit($att) || (int)$att < 1 || (int)$att > 100000)) og_fail('Enter the size of the gathering as a number.', 422);
    $email = mb_strtolower(fb_text($d, 'email', 254, $public, 'email address'));
    if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) og_fail('Enter a valid email address.', 422);
    return ['facility'=>$f, 'FacilityId'=>(int)$f['Id'], 'StartAt'=>$start, 'EndAt'=>$end,
        'EventName'=>fb_text($d, 'eventName', 200, true, 'name of the event'), 'Organization'=>fb_text($d, 'organization', 200, true, 'name of the organization'),
        'ActivityType'=>$activity, 'IsGovernment'=>in_array($activity, FB_GOV_ACTIVITY, true) ? 1 : 0, 'Attendees'=>$att === '' ? null : (int)$att,
        'RequestedBy'=>fb_text($d, 'requestedBy', 160, true, 'name of the person requesting'), 'ContactNo'=>fb_text($d, 'contactNo', 40, true, 'contact number'),
        'Email'=>$email, 'Notes'=>fb_text($d, 'notes', 1000, false, 'notes')];
}
function fb_rate_limit(string $bucket, int $max, int $minutes): void {
    $row = og_one('SELECT Hits, ResetAt FROM dbo.OGFB_RateLimits WITH(UPDLOCK,HOLDLOCK) WHERE Bucket=?', [$bucket]);
    if (!$row || $row['ResetAt'] < gmdate('Y-m-d H:i:s')) {
        og_exec('DELETE FROM dbo.OGFB_RateLimits WHERE Bucket=?', [$bucket]);
        og_exec('INSERT dbo.OGFB_RateLimits(Bucket,Hits,ResetAt) VALUES(?,1,DATEADD(minute,?,SYSUTCDATETIME()))', [$bucket, $minutes]);
        return;
    }
    if ((int)$row['Hits'] >= $max) og_fail('Too many requests from this device or email. Please try again later.', 429);
    og_exec('UPDATE dbo.OGFB_RateLimits SET Hits=Hits+1 WHERE Bucket=?', [$bucket]);
}

/* ======================================================================= public actions */

function fb_public_facilities(): array {
    return og_all('SELECT Id, Name, Location, Capacity, Description, Amenities, RateNote, Audience, CASE WHEN Photo IS NULL THEN 0 ELSE 1 END AS HasPhoto, UpdatedAt
        FROM dbo.OGFB_Facilities WHERE IsActive=1 ORDER BY CASE WHEN Audience=N\'public\' THEN 0 ELSE 1 END, SortOrder, Name');
}

/* ======================================================================= PGR employees on the booking page (HRMIS sign-in) */

/** The signed-in employee on the public page, or null. Any HRMIS employee may sign in (no OG account needed); a portal
 *  (DMTS / ESS) sign-in in the same browser is reused. Kept 8 hours. Needs app/auth.php. */
function fb_employee(): ?array {
    og_session_start();
    $e = $_SESSION[og_sk('fb_employee')] ?? null;
    if (is_array($e) && (int)($e['at'] ?? 0) > time() - 8 * 3600) return $e;
    unset($_SESSION[og_sk('fb_employee')]);
    if (!empty($_SESSION[og_sk('og_user_id')]) && !empty($_SESSION[og_sk('og_hrmis_id')]) && function_exists('og_hrmis_profile') ) {   // v3.29: no phone PIN any more — signed in to PGR-WORKSPACE in this browser
        try { return $_SESSION[og_sk('fb_employee')] = og_hrmis_profile((string)$_SESSION[og_sk('og_hrmis_id')], true) + ['at'=>time(), 'via'=>'og']; } catch (Throwable $e) {}
    }
    if (function_exists('og_portal_identity') && ($p = og_portal_identity(false))) {
        try { $prof = og_hrmis_profile($p['hrmis_id'], true); } catch (Throwable $e) { return null; }
        if (strcasecmp($prof['username'], $p['username']) !== 0) return null;
        return $_SESSION[og_sk('fb_employee')] = $prof + ['at'=>time(), 'via'=>'portal'];
    }
    return null;
}
function fb_employee_public(?array $e): ?array {
    return $e ? ['name'=>$e['full_name'], 'username'=>$e['username'], 'department'=>$e['department'], 'position'=>$e['position']] : null;
}
function fb_employee_login(array $d): array {
    $username = trim((string)($d['username'] ?? ''));
    $password = $d['password'] ?? '';
    if ($username === '' || !is_string($password) || $password === '') og_fail('Enter your HRMIS username and password.', 422);
    og_session_start();
    og_login_limit($username);
    $prof = og_hrmis_authenticate($username, $password);                 // same check as the OG and portal sign-in
    og_exec('DELETE FROM dbo.og_login_limits WHERE bucket=?', [hash('sha256', 'user:'.strtolower($username))]);
    session_regenerate_id(true);
    $_SESSION[og_sk('fb_employee')] = $prof + ['at'=>time(), 'via'=>'hrmis'];
    return fb_employee_public($_SESSION[og_sk('fb_employee')]);
}
function fb_employee_logout(): void { og_session_start(); unset($_SESSION[og_sk('fb_employee')]); }
/** Public availability: only times and "busy" / "hold" — never names or events. */
function fb_public_availability(int $facilityId, string $from, string $to): array {   // employees-only facilities: checked by the caller
    $from = fb_dt($from.' 00:00', 'date'); $to = fb_dt($to.' 00:00', 'date');
    if ($to <= $from || (strtotime($to) - strtotime($from)) > 70 * 86400) og_fail('Choose a shorter period.', 422);
    fb_sweep();
    $rows = og_all("SELECT StartAt, EndAt, Status FROM dbo.OGFB_Requests WHERE FacilityId=? AND Status IN ('new','awaiting_payment','paid','confirmed')
        AND StartAt < ? AND EndAt > ? ORDER BY StartAt", [$facilityId, $to, $from]);
    return array_map(fn($r) => ['start'=>substr((string)$r['StartAt'], 0, 16), 'end'=>substr((string)$r['EndAt'], 0, 16), 'state'=>in_array($r['Status'], FB_PENDING, true) ? 'hold' : 'busy'], $rows);
}
function fb_public_submit(array $d, string $clientKey, string $ip, ?array $employee = null): array {
    if (trim((string)($d['website'] ?? '')) !== '') og_fail('Your request could not be sent.', 400);            // spam trap
    $elapsed = (int)($d['elapsed'] ?? 0);
    if ($elapsed > 0 && $elapsed < 4000) og_fail('Please take a moment to check your request, then send it again.', 429);
    $in = fb_booking_input($d, true, $employee);
    $f = $in['facility'];
    return fb_write(function () use ($in, $f, $d, $clientKey, $ip, $employee) {
        fb_rate_limit('ip:'.$ip, 6, 60);
        fb_rate_limit('email:'.$in['Email'], 4, 24 * 60);
        if ($cl = fb_clashes($in['FacilityId'], $in['StartAt'], $in['EndAt']))
            og_fail('This schedule can’t be accepted. Please choose another time.', 409);   // v3.77: the public is never told what is taken, held or blocked
        $letter = null;
        if ($in['IsGovernment']) {
            if (empty($d['letterUploadId'])) og_fail('Attach your request letter (PDF, JPG or PNG). Government functions need a letter request.', 422);
            $letter = fb_take_upload($clientKey, (string)$d['letterUploadId']);
        }
        $token = bin2hex(random_bytes(24));
        $id = (int)og_one('INSERT dbo.OGFB_Requests(Kind,FacilityId,StartAt,EndAt,EventName,Organization,ActivityType,IsGovernment,Attendees,RequestedBy,ContactNo,Email,Notes,
            Status,VerifyHash,VerifyExpires,Source,ClientIp,EmployeeHrmisId,EmployeeUsername) OUTPUT INSERTED.Id
            VALUES(N\'request\',?,?,?,?,?,?,?,?,?,?,?,?,N\'unverified\',?,DATEADD(hour,24,SYSUTCDATETIME()),?,?,?,?)',
            [$in['FacilityId'], $in['StartAt'], $in['EndAt'], $in['EventName'], $in['Organization'], $in['ActivityType'], $in['IsGovernment'], $in['Attendees'],
             $in['RequestedBy'], $in['ContactNo'], $in['Email'], $in['Notes'], hash('sha256', $token), $employee ? 'employee' : 'public', mb_substr($ip, 0, 64),
             $employee['hrmis_id'] ?? null, $employee['username'] ?? null])['Id'];
        if ($letter) og_exec('INSERT dbo.OGFB_Attachments(RequestId,OriginalName,MimeType,SizeBytes,Content,UploadedBy) VALUES(?,?,?,?,?,?)',
            [$id, $letter['name'], $letter['mime'], $letter['size'], fb_bin($letter['bytes']), $in['RequestedBy']]);
        fb_audit($id, ['id'=>'public', 'name'=>$in['RequestedBy']], 'submitted', $employee ? 'Request submitted by a PGR employee signed in with HRMIS ('.$employee['full_name'].', '.$employee['username'].')' : 'Request submitted', true);
        $r = fb_request($id);
        fb_queue_mail('verify', $r, ['token'=>$token]);
        // Email not set up yet (connection.php): nothing can reach the requester, so the confirmation step is skipped (token returned to book/api.php).
        return ['email'=>$in['Email'], 'mailOn'=>og_mail_enabled(), 'token'=>og_mail_enabled() ? null : $token];
    });
}
function fb_public_verify(string $token): array {
    if (!preg_match('/^[a-f0-9]{48}$/D', $token)) og_fail('This confirmation link is not valid. Copy the whole link from the email.', 400);
    fb_sweep();
    return fb_write(function () use ($token) {
        $row = og_one('SELECT Id FROM dbo.OGFB_Requests WHERE VerifyHash=?', [hash('sha256', $token)]);
        if (!$row) og_fail('This confirmation link is not valid or was already used.', 404);
        $r = fb_request((int)$row['Id'], true);
        if ($r['Status'] !== 'unverified') {
            if ($r['TrackingNo']) return ['trackingNo'=>$r['TrackingNo'], 'key'=>fb_key($r['TrackingNo'], $r['Email']), 'already'=>true];
            og_fail('This confirmation link has expired. Please send your request again.', 410);
        }
        if ($r['VerifyExpires'] < gmdate('Y-m-d H:i:s')) { fb_touch((int)$r['Id'], 'expired'); og_fail('This confirmation link has expired (24 hours). Please send your request again.', 410); }
        if ($cl = fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], (int)$r['Id'])) {
            fb_touch((int)$r['Id'], 'expired');
            fb_audit((int)$r['Id'], FB_SYSTEM, 'taken', 'The time was taken by another request before the email was confirmed.', true);
            og_fail('This schedule can’t be accepted. Please choose another time. Send your request again.', 409);
        }
        $no = fb_next_tracking();
        og_exec("UPDATE dbo.OGFB_Requests SET TrackingNo=?, Status='new', VerifiedAt=SYSUTCDATETIME(), VerifyHash=NULL, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?", [$no, (int)$r['Id']]);
        fb_audit((int)$r['Id'], FB_SYSTEM, 'verified', 'Email confirmed · request sent to the Office of the Governor for review', true);
        notify_event('fb_new', notify_fb_staff((string)$r['Location']), (int)$r['Id'], 'fb/'.(int)$r['Id']);
        $r = fb_request((int)$r['Id']);
        fb_queue_mail('received', $r);
        return ['trackingNo'=>$no, 'key'=>fb_key($no, $r['Email'])];
    });
}
/** Finds a request by tracking number + email (or tracking number + key from an email link). */
function fb_public_find(array $d): array {
    $no = strtoupper(trim((string)($d['trackingNo'] ?? '')));
    if (!preg_match('/^OG-FAC-\d{6}-\d{3,5}$/D', $no)) og_fail('Enter the tracking number as it appears in your email, e.g. OG-FAC-261001-004.', 422);
    $row = og_one('SELECT Id, Email FROM dbo.OGFB_Requests WHERE TrackingNo=?', [$no]);
    $key = (string)($d['key'] ?? '');
    $email = mb_strtolower(trim((string)($d['email'] ?? '')));
    $ok = $row && (($key !== '' && hash_equals(fb_key($no, $row['Email']), $key)) || ($email !== '' && hash_equals(mb_strtolower($row['Email']), $email)));
    if (!$ok) og_fail('No request matches that tracking number and email. Check both and try again.', 404);
    return fb_request((int)$row['Id']);
}
function fb_public_view(array $r): array {
    $settings = fb_settings();
    $changes = og_all('SELECT Id, Kind, NewStartAt, NewEndAt, Reason, Status, DecisionNote, CreatedAt, DecidedAt FROM dbo.OGFB_Changes WHERE RequestId=? ORDER BY Id DESC', [(int)$r['Id']]);
    $history = og_all('SELECT Summary, CreatedAt FROM dbo.OGFB_Audit WHERE RequestId=? AND IsPublic=1 ORDER BY Id DESC', [(int)$r['Id']]);
    $canChange = in_array($r['Status'], FB_HOLDING, true) && substr((string)$r['StartAt'], 0, 10) > fb_today() && !array_filter($changes, fn($c) => $c['Status'] === 'pending');
    return ['trackingNo'=>$r['TrackingNo'], 'key'=>fb_key((string)$r['TrackingNo'], $r['Email']), 'status'=>$r['Status'], 'statusLabel'=>FB_PUBLIC_STATUS[$r['Status']] ?? $r['Status'],
        'facility'=>$r['FacilityName'], 'location'=>FB_LOCATIONS[$r['Location']] ?? '', 'start'=>substr((string)$r['StartAt'], 0, 16), 'end'=>substr((string)$r['EndAt'], 0, 16),
        'when'=>fb_when($r['StartAt'], $r['EndAt']), 'eventName'=>$r['EventName'], 'organization'=>$r['Organization'], 'activity'=>FB_ACTIVITY[$r['ActivityType']] ?? '',
        'isGovernment'=>(bool)$r['IsGovernment'], 'attendees'=>$r['Attendees'], 'requestedBy'=>$r['RequestedBy'],
        'amount'=>$r['AmountCents'] !== null ? fb_peso((int)$r['AmountCents']) : null, 'payDue'=>$r['PayDueAt'] ? fb_fmt_local($r['PayDueAt']) : null,
        'paid'=>(int)($r['PaidCents'] ?? 0) > 0 ? fb_peso((int)$r['PaidCents']) : null, 'orNo'=>$r['OrNo'],
        'payWhere'=>$settings['pay_where'], 'decisionNote'=>in_array($r['Status'], ['declined','cancelled'], true) ? $r['DecisionNote'] : '',
        'canChange'=>$canChange,
        'changes'=>array_map(fn($c) => ['kind'=>$c['Kind'], 'status'=>$c['Status'], 'reason'=>$c['Reason'], 'note'=>$c['DecisionNote'],
            'when'=>$c['NewStartAt'] ? fb_when($c['NewStartAt'], $c['NewEndAt']) : '', 'created'=>$c['CreatedAt']], $changes),
        'history'=>array_map(fn($h) => ['text'=>$h['Summary'], 'at'=>$h['CreatedAt']], $history)];
}
function fb_public_change(array $d, string $ip): array {
    $r = fb_public_find($d);
    $kind = (string)($d['kind'] ?? '');
    if (!in_array($kind, ['cancel', 'reschedule'], true)) og_fail('Choose cancellation or rescheduling.', 422);
    $reason = fb_text($d, 'reason', 1000, true, 'reason');
    $new = null;
    if ($kind === 'reschedule') {
        $new = ['start'=>fb_dt($d['newStart'] ?? '', 'new start'), 'end'=>fb_dt($d['newEnd'] ?? '', 'new end')];
        if ($new['end'] <= $new['start']) og_fail('The new end must be later than the new start.', 422);
        if ((strtotime($new['end']) - strtotime($new['start'])) > FB_MAX_DAYS * 86400) og_fail('One booking can cover at most '.FB_MAX_DAYS.' days.', 422);
        if ($new['start'] <= fb_now()->format('Y-m-d H:i:00')) og_fail('The new schedule must start later than now.', 422);
    }
    return fb_write(function () use ($r, $kind, $reason, $new, $ip) {
        fb_rate_limit('chg:'.$ip, 6, 60);
        $r = fb_request((int)$r['Id'], true);
        if (!in_array($r['Status'], FB_HOLDING, true)) og_fail('This request can no longer be changed.', 409);
        if (substr((string)$r['StartAt'], 0, 10) <= fb_today()) og_fail('Changes must be requested at least a day before the event. Please contact the Office of the Governor.', 409);
        if (og_one("SELECT Id FROM dbo.OGFB_Changes WHERE RequestId=? AND Status='pending'", [(int)$r['Id']])) og_fail('You already have a change request waiting for a decision.', 409);
        if ($new && ($cl = fb_clashes((int)$r['FacilityId'], $new['start'], $new['end'], (int)$r['Id'])))
            og_fail('This schedule can’t be accepted. Please choose another time.', 409);
        og_exec('INSERT dbo.OGFB_Changes(RequestId,Kind,NewStartAt,NewEndAt,Reason) VALUES(?,?,?,?,?)', [(int)$r['Id'], $kind, $new['start'] ?? null, $new['end'] ?? null, $reason]);
        fb_touch((int)$r['Id']);
        fb_audit((int)$r['Id'], ['id'=>'public', 'name'=>$r['RequestedBy']], 'change_requested',
            $kind === 'cancel' ? 'Cancellation requested' : 'Reschedule requested to '.fb_when($new['start'], $new['end']), true);
        fb_queue_mail('change_received', $r, ['kind'=>$kind, 'new'=>$new]);
        notify_event('fb_change', [['OGFB', ['approver']]], (int)$r['Id'], 'fb/'.(int)$r['Id']);
        return fb_public_view(fb_request((int)$r['Id']));
    });
}

/* ======================================================================= staff reads */

function fb_row_out(array $r): array {
    $r['StatusLabel'] = FB_STATUS[$r['Status']] ?? $r['Status'];
    $r['ActivityLabel'] = FB_ACTIVITY[$r['ActivityType']] ?? ($r['Kind'] === 'block' ? 'Blocked by OG' : '');
    $r['LocationLabel'] = FB_LOCATIONS[$r['Location']] ?? '';
    $r['When'] = fb_when($r['StartAt'], $r['EndAt']);
    return $r;
}
const FB_LIST_COLS = "r.Id, r.TrackingNo, r.Kind, r.FacilityId, f.Name AS FacilityName, f.Location, f.Capacity, r.StartAt, r.EndAt, r.EventName, r.Organization, r.ActivityType, r.IsGovernment,
    r.Attendees, r.RequestedBy, r.ContactNo, r.Email, r.Status, r.AmountCents, r.PayDueAt, r.OrNo, r.OrDate, r.PaidCents, r.EndorsedAt, r.CheckedByName, r.DecidedByName, r.DecidedAt, r.CreatedAt, r.VersionNo, r.CancelledAfterPayment,
    (SELECT COUNT(*) FROM dbo.OGFB_Changes c WHERE c.RequestId=r.Id AND c.Status='pending') AS PendingChanges";

function fb_calendar(array $roles, array $q): array {
    fb_sweep();
    $from = fb_dt(($q['from'] ?? fb_today()).' 00:00', 'start date'); $to = fb_dt(($q['to'] ?? fb_today()).' 00:00', 'end date');
    if ($to <= $from || (strtotime($to) - strtotime($from)) > 45 * 86400) og_fail('Choose a shorter period.', 422);
    $locs = fb_locations($roles); $lm = implode(',', array_fill(0, count($locs), '?'));
    $rows = og_all('SELECT '.FB_LIST_COLS." FROM dbo.OGFB_Requests r JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId
        WHERE r.Status IN ('new','awaiting_payment','paid','confirmed') AND r.StartAt < ? AND r.EndAt > ? AND f.Location IN ($lm) ORDER BY r.StartAt", array_merge([$to, $from], $locs));
    $facilities = og_all("SELECT Id, Name, Location, Capacity FROM dbo.OGFB_Facilities WHERE IsActive=1 AND Location IN ($lm) ORDER BY SortOrder, Name", $locs);
    return ['facilities'=>$facilities, 'events'=>array_map('fb_row_out', $rows)];
}
function fb_list(array $roles, array $q): array {
    fb_sweep();
    $tab = (string)($q['tab'] ?? 'new');
    $today = fb_today().' 00:00:00';
    $where = ["r.Kind='request'"]; $p = [];
    switch ($tab) {
        case 'new':      $where[] = "r.Status='new'"; break;
        case 'payment':  $where[] = "r.Status='awaiting_payment'"; break;
        case 'approval': $where[] = "(r.Status='paid' OR (r.Status='new' AND r.IsGovernment=1))"; break;   // the EA's queue
        case 'paid':     $where[] = "r.Status='paid'"; break;
        case 'confirmed':$where[] = "r.Status='confirmed' AND r.EndAt >= ?"; $p[] = $today; break;
        case 'changes':  $where[] = "EXISTS (SELECT 1 FROM dbo.OGFB_Changes c WHERE c.RequestId=r.Id AND c.Status='pending')"; break;
        case 'past':     $where[] = "r.Status='confirmed' AND r.EndAt < ?"; $p[] = $today; break;
        case 'closed':   $where[] = "r.Status IN ('declined','cancelled','lapsed','expired')"; break;
        case 'blocks':   $where = ["r.Kind='block'", "r.Status='confirmed'", 'r.EndAt >= ?']; $p[] = $today; break;
        case 'unverified': $where[] = "r.Status='unverified'"; break;
        default: og_fail('Unknown list.', 400);
    }
    $locs = fb_locations($roles); $where[] = 'f.Location IN ('.implode(',', array_fill(0, count($locs), '?')).')'; array_push($p, ...$locs);
    if (!empty($q['facilityId'])) { $where[] = 'r.FacilityId=?'; $p[] = (int)$q['facilityId']; }
    $text = mb_substr(trim((string)($q['q'] ?? '')), 0, 100);
    if ($text !== '') { $where[] = '(r.TrackingNo LIKE ? OR r.EventName LIKE ? OR r.Organization LIKE ? OR r.RequestedBy LIKE ? OR r.Email LIKE ? OR f.Name LIKE ?)'; array_push($p, ...array_fill(0, 6, og_like($text))); }
    $sorts = ['start'=>'r.StartAt', 'received'=>'r.CreatedAt', 'facility'=>'f.Name', 'event'=>'r.EventName', 'due'=>'r.PayDueAt', 'amount'=>'r.AmountCents'];
    $col = $sorts[(string)($q['sort'] ?? '')] ?? ($tab === 'past' || $tab === 'closed' ? 'r.StartAt' : 'r.StartAt');
    $dir = strtolower((string)($q['dir'] ?? '')) === 'desc' || (!isset($q['dir']) && in_array($tab, ['past','closed'], true)) ? 'DESC' : 'ASC';
    $size = max(10, min(200, (int)($q['pageSize'] ?? 50))); $page = max(1, (int)($q['page'] ?? 1));
    $sw = implode(' AND ', $where);
    $total = (int)og_one("SELECT COUNT(*) n FROM dbo.OGFB_Requests r JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId WHERE $sw", $p)['n'];
    $rows = og_all('SELECT '.FB_LIST_COLS." FROM dbo.OGFB_Requests r JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId WHERE $sw
        ORDER BY CASE WHEN $col IS NULL THEN 1 ELSE 0 END, $col $dir, r.Id $dir OFFSET ? ROWS FETCH NEXT ? ROWS ONLY", array_merge($p, [($page - 1) * $size, $size]));
    $rows = array_map(function ($r) { $r = fb_row_out($r);
        $r['Clashes'] = in_array($r['Status'], FB_PENDING, true) ? count(fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], (int)$r['Id'])) : 0; return $r; }, $rows);
    return ['rows'=>$rows, 'total'=>$total, 'page'=>$page, 'pageSize'=>$size];
}
function fb_counts(array $roles): array {
    $locs = fb_locations($roles); $lm = implode(',', array_fill(0, count($locs), '?'));
    $row = og_one("SELECT SUM(CASE WHEN r.Status='new' AND r.Kind='request' THEN 1 ELSE 0 END) AS new_,
        SUM(CASE WHEN r.Status='new' AND r.Kind='request' AND r.IsGovernment=0 THEN 1 ELSE 0 END) AS endorse,
        SUM(CASE WHEN r.Status='awaiting_payment' THEN 1 ELSE 0 END) AS payment,
        SUM(CASE WHEN r.Kind='request' AND (r.Status='paid' OR (r.Status='new' AND r.IsGovernment=1)) THEN 1 ELSE 0 END) AS approval,
        (SELECT COUNT(DISTINCT c.RequestId) FROM dbo.OGFB_Changes c JOIN dbo.OGFB_Requests x ON x.Id=c.RequestId JOIN dbo.OGFB_Facilities y ON y.Id=x.FacilityId WHERE c.Status='pending' AND y.Location IN ($lm)) AS changes
        FROM dbo.OGFB_Requests r JOIN dbo.OGFB_Facilities f ON f.Id=r.FacilityId WHERE f.Location IN ($lm)", array_merge($locs, $locs));
    // new = all new requests · endorse = private ones the staff must endorse for payment · approval = the EA's queue (paid, or government)
    return ['new'=>(int)($row['new_'] ?? 0), 'endorse'=>(int)($row['endorse'] ?? 0), 'payment'=>(int)($row['payment'] ?? 0),
        'approval'=>(int)($row['approval'] ?? 0), 'changes'=>(int)($row['changes'] ?? 0)];
}
function fb_detail(array $roles, int $id): array {
    fb_sweep();
    $r = fb_request($id);
    fb_require_see($roles, ['Location'=>$r['Location']]);
    $r = fb_row_out($r);
    unset($r['VerifyHash']);
    return ['request'=>$r,
        'clashes'=>in_array($r['Status'], ['new','awaiting_payment','paid','unverified'], true) ? array_map('fb_row_out', array_map(fn($c) => $c + ['Location'=>$r['Location'], 'ActivityType'=>'', 'Kind'=>$c['Kind']], fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], $id))) : [],
        'attachments'=>og_all('SELECT Id, OriginalName, MimeType, SizeBytes, UploadedBy, CreatedAt FROM dbo.OGFB_Attachments WHERE RequestId=? ORDER BY Id', [$id]),
        'changes'=>og_all('SELECT * FROM dbo.OGFB_Changes WHERE RequestId=? ORDER BY Id DESC', [$id]),
        'activity'=>og_all('SELECT TOP (100) ActorName, ActionName, Summary, IsPublic, CreatedAt FROM dbo.OGFB_Audit WHERE RequestId=? ORDER BY Id DESC', [$id]),
        'mail'=>og_all('SELECT TOP (30) ToAddress, Subject, Status, Error, CreatedAt FROM dbo.OGFB_Mail WHERE RequestId=? ORDER BY Id DESC', [$id]),
        'trackKey'=>$r['TrackingNo'] ? fb_key($r['TrackingNo'], $r['Email']) : null,
        'allowed'=>fb_allowed_actions($roles, $r)];
}
/** What this person may do on this booking now (same rules as the desktop buttons) — the phone never offers more.
 *  The server still checks each action itself. */
function fb_allowed_actions(array $roles, array $r): array {
    $st = (string)$r['Status']; $gov = (int)$r['IsGovernment'] === 1;
    $manage = fb_can($roles, 'staff', 'admin') || (fb_can($roles, 'suboffice') && $r['Location'] === 'suboffice');
    $approver = fb_can($roles, 'approver'); $a = [];
    if ($st === 'new' && !$gov && $manage) $a[] = 'endorse';
    if ($approver && (($st === 'new' && $gov) || $st === 'paid')) $a[] = 'approve';
    if ($approver && in_array($st, ['new', 'awaiting_payment', 'paid'], true)) $a[] = 'decline';
    if (in_array($st, ['awaiting_payment', 'lapsed'], true) && $manage) $a[] = 'payment';
    if ($st === 'awaiting_payment' && $manage) $a[] = 'extend';
    if (in_array($st, ['new', 'awaiting_payment', 'paid', 'confirmed'], true) && ($manage || $approver)) $a[] = 'cancel';
    if ($approver) $a[] = 'decide_change';
    return $a;
}

/* ======================================================================= staff writes */

/** EA approves the use: a government function (straight from "new"), or a private event once it is paid. */
function fb_approve(array $actor, array $roles, array $d): array {
    if (!fb_can($roles, 'approver')) og_fail('Only the approver (EA) can approve bookings.', 403);
    $note = fb_text($d, 'note', 1000, false, 'note');
    return fb_write(function () use ($actor, $d, $note) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        $gov = (int)$r['IsGovernment'] === 1;
        if (!$gov && in_array($r['Status'], ['new', 'awaiting_payment'], true))
            og_fail('Private events are approved after payment. The staff first endorse it for payment, then record the Official Receipt.', 409);
        if (!(($gov && $r['Status'] === 'new') || $r['Status'] === 'paid')) og_fail('This booking is not waiting for approval.', 409);
        if ($cl = fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], (int)$r['Id'], ['confirmed']))
            og_fail('This time overlaps '.($cl[0]['Kind'] === 'block' ? 'an OG block' : ($cl[0]['TrackingNo'] ?: 'another booking')).' ('.fb_when($cl[0]['StartAt'], $cl[0]['EndAt']).'). Decline it or ask the requester to reschedule.', 409);
        if ($gov) og_exec("UPDATE dbo.OGFB_Requests SET Status='confirmed', DecidedBy=?, DecidedByName=?, DecidedAt=SYSUTCDATETIME(), DecisionNote=?, CheckedBy=?, CheckedByName=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?",
            [$actor['id'], $actor['name'], $note, $actor['id'], $actor['name'], (int)$r['Id']]);
        else og_exec("UPDATE dbo.OGFB_Requests SET Status='confirmed', DecidedBy=?, DecidedByName=?, DecidedAt=SYSUTCDATETIME(), DecisionNote=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?",
            [$actor['id'], $actor['name'], $note, (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'approved', $gov ? 'Approved by the Office of the Governor · schedule confirmed (government function, no payment)'
            : 'Approved by the Office of the Governor · use of the facility confirmed (paid, OR No. '.$r['OrNo'].')', true);
        fb_queue_mail('approved_confirmed', fb_request((int)$r['Id']));
        return ['id'=>(int)$r['Id']];
    });
}
/**
 * Corrects the type of activity after filing (Oct 6, 2026) — OG staff of the location, or the approver (EA).
 * Government ↔ private changes the route: a government function needs no payment, so an endorsement waiting for
 * payment goes back to "New request" (the EA approves it directly); a private event that is still new is endorsed for
 * payment by the staff as usual. Paid or approved bookings keep their status and payment — only the type is corrected.
 */
function fb_change_activity(array $actor, array $roles, array $d): array {
    $type = (string)($d['activityType'] ?? '');
    if (!array_key_exists($type, FB_ACTIVITY)) og_fail('Choose the type of activity.', 422);
    $note = fb_text($d, 'note', 500, false, 'reason');
    return fb_write(function () use ($actor, $roles, $d, $type, $note) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        if (!fb_can($roles, 'approver')) fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        if ($r['Kind'] !== 'request') og_fail('Blocked schedules have no type of activity.', 409);
        if (!in_array($r['Status'], ['unverified', 'new', 'awaiting_payment', 'paid', 'confirmed'], true)) og_fail('This request is closed ('.(FB_STATUS[$r['Status']] ?? $r['Status']).'). Its type of activity can no longer be changed.', 409);
        if ($r['ActivityType'] === $type) og_fail('That is already the type of activity.', 422);
        $gov = in_array($type, FB_GOV_ACTIVITY, true) ? 1 : 0;
        $was = FB_ACTIVITY[$r['ActivityType']] ?? $r['ActivityType'];
        $extra = '';
        if ($gov && $r['Status'] === 'awaiting_payment') {
            og_exec("UPDATE dbo.OGFB_Requests SET ActivityType=?, IsGovernment=1, Status='new', AmountCents=NULL, PayDueAt=NULL, EndorsedAt=NULL, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?", [$type, (int)$r['Id']]);
            $extra = ' · no payment needed: back with the Office for approval';
        } else {
            og_exec('UPDATE dbo.OGFB_Requests SET ActivityType=?, IsGovernment=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$type, $gov, (int)$r['Id']]);
            if (!$gov && $r['Status'] === 'new' && (int)$r['IsGovernment']) $extra = ' · private event: it will be endorsed for payment';
        }
        fb_audit((int)$r['Id'], $actor, 'activity_changed', 'Type of activity changed from '.$was.' to '.FB_ACTIVITY[$type].$extra.($note !== '' ? ' — '.$note : ''), true);
        return ['id'=>(int)$r['Id']];
    });
}
/** Staff check the schedule and endorse a private event for payment, typing the amount. Not yet the approval. */
function fb_endorse(array $actor, array $roles, array $d): array {
    $amount = fb_money($d['amount'] ?? '');
    if ($amount <= 0) og_fail('Enter the amount to pay at the Treasurer\'s Office.', 422);
    $note = fb_text($d, 'note', 1000, false, 'note');
    return fb_write(function () use ($actor, $roles, $d, $amount, $note) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        if ($r['Status'] !== 'new') og_fail('Only new requests can be endorsed for payment.', 409);
        if ((int)$r['IsGovernment']) og_fail('Government functions do not pay. The approver (EA) approves them directly.', 409);
        if ($cl = fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], (int)$r['Id'], ['awaiting_payment','paid','confirmed']))
            og_fail('This time overlaps '.($cl[0]['Kind'] === 'block' ? 'an OG block' : ($cl[0]['TrackingNo'] ?: 'another booking')).' ('.fb_when($cl[0]['StartAt'], $cl[0]['EndAt']).'). Ask the requester to reschedule, or let the EA decline it.', 409);
        $due = fb_now()->modify('+'.(int)fb_settings()['pay_hours'].' hours')->format('Y-m-d H:i:s');
        og_exec("UPDATE dbo.OGFB_Requests SET Status='awaiting_payment', AmountCents=?, PayDueAt=?, CheckedBy=?, CheckedByName=?, EndorsedAt=SYSUTCDATETIME(), PaymentNote=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?",
            [$amount, $due, $actor['id'], $actor['name'], $note, (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'endorsed', 'Schedule available · endorsed for payment: pay '.fb_peso($amount).' at the Provincial Treasurer\'s Office by '.fb_fmt_local($due).' (not yet the approval)', true);
        fb_queue_mail('endorsed_pay', fb_request((int)$r['Id']));
        return ['id'=>(int)$r['Id']];
    });
}
/** EA declines before the booking is approved (new, endorsed or paid). A paid booking is flagged for refund. */
function fb_decline(array $actor, array $roles, array $d): array {
    if (!fb_can($roles, 'approver')) og_fail('Only the approver (EA) can decline requests.', 403);
    $note = fb_text($d, 'note', 1000, true, 'reason');
    return fb_write(function () use ($actor, $d, $note) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        if (!in_array($r['Status'], FB_PENDING, true)) og_fail('Only bookings not yet approved can be declined. Cancel it instead.', 409);
        $paid = $r['OrNo'] !== '';
        og_exec("UPDATE dbo.OGFB_Requests SET Status='declined', CancelledAfterPayment=?, DecidedBy=?, DecidedByName=?, DecidedAt=SYSUTCDATETIME(), DecisionNote=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?",
            [$paid ? 1 : 0, $actor['id'], $actor['name'], $note, (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'declined', 'Not approved'.($paid ? ' after payment (OR No. '.$r['OrNo'].') — any refund is handled by the Treasurer\'s Office' : '').': '.$note, true);
        fb_queue_mail('declined', fb_request((int)$r['Id']));
        return ['id'=>(int)$r['Id']];
    });
}
/** Staff record the payment (OR no., date and the amount paid). The booking then waits for the EA's approval. */
function fb_record_payment(array $actor, array $roles, array $d): array {
    $or = fb_text($d, 'orNo', 40, true, 'Official Receipt no.');
    $orDate = trim((string)($d['orDate'] ?? ''));
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $orDate) || $orDate > fb_today()) og_fail('Enter the OR date (not in the future).', 422);
    $paidCents = fb_money($d['amountPaid'] ?? '');
    if ($paidCents <= 0) og_fail('Enter the amount paid, as shown on the Official Receipt.', 422);
    $note = fb_text($d, 'note', 300, false, 'note');
    return fb_write(function () use ($actor, $roles, $d, $or, $orDate, $paidCents, $note) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        if (!in_array($r['Status'], ['awaiting_payment', 'lapsed'], true)) og_fail('This booking is not waiting for payment.', 409);
        if ($r['Status'] === 'lapsed' && ($cl = fb_clashes((int)$r['FacilityId'], $r['StartAt'], $r['EndAt'], (int)$r['Id'])))
            og_fail('The payment deadline passed and the time was since taken ('.fb_when($cl[0]['StartAt'], $cl[0]['EndAt']).').', 409);
        if ($paidCents < (int)$r['AmountCents'] && empty($d['acceptShort']))
            og_fail('The amount paid ('.fb_peso($paidCents).') is less than the endorsed amount ('.fb_peso((int)$r['AmountCents']).'). Check the receipt, or tick "Accept a different amount".', 422);
        // Bookings the EA already approved under the old flow (approval before payment) are confirmed at once.
        $preApproved = (string)($r['DecidedBy'] ?? '') !== '';
        og_exec("UPDATE dbo.OGFB_Requests SET Status=?, OrNo=?, OrDate=?, PaidCents=?, PaymentNote=?, PaidRecordedBy=?, PaidRecordedByName=?, PaidRecordedAt=SYSUTCDATETIME(), VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?",
            [$preApproved ? 'confirmed' : 'paid', $or, $orDate, $paidCents, $note, $actor['id'], $actor['name'], (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'paid', 'Payment of '.fb_peso($paidCents).' received at the Provincial Treasurer\'s Office (OR No. '.$or.')'
            .($preApproved ? ' · schedule confirmed (approved before payment)' : ' · waiting for the approval of the Office of the Governor'), true);
        fb_queue_mail($preApproved ? 'approved_confirmed' : 'paid_received', fb_request((int)$r['Id']));
        if (!$preApproved) notify_event('fb_for_approval', [['OGFB', ['approver']]], (int)$r['Id'], 'fb/'.(int)$r['Id'], ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null);
        return ['id'=>(int)$r['Id']];
    });
}
function fb_extend_payment(array $actor, array $roles, array $d): array {
    $due = fb_dt($d['due'] ?? '', 'new payment deadline');
    if ($due <= fb_now()->format('Y-m-d H:i:s')) og_fail('The new deadline must be later than now.', 422);
    return fb_write(function () use ($actor, $roles, $d, $due) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        if ($r['Status'] !== 'awaiting_payment') og_fail('This booking is not waiting for payment.', 409);
        og_exec('UPDATE dbo.OGFB_Requests SET PayDueAt=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$due, (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'deadline', 'Payment deadline moved to '.fb_fmt_local($due), true);
        return ['id'=>(int)$r['Id']];
    });
}
function fb_cancel(array $actor, array $roles, array $d): array {
    $reason = fb_text($d, 'reason', 1000, true, 'reason');
    return fb_write(function () use ($actor, $roles, $d, $reason) {
        $r = fb_request((int)($d['id'] ?? 0), true); fb_check_version($r, $d);
        if (!fb_can($roles, 'approver', 'admin')) fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        if (!in_array($r['Status'], FB_HOLDING, true)) og_fail('This booking is already closed.', 409);
        fb_do_cancel($actor, $r, $reason);
        return ['id'=>(int)$r['Id']];
    });
}
function fb_do_cancel(array $actor, array $r, string $reason): void {
    $paid = $r['OrNo'] !== '';
    og_exec("UPDATE dbo.OGFB_Requests SET Status='cancelled', CancelledAfterPayment=?, DecisionNote=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?", [$paid ? 1 : 0, $reason, (int)$r['Id']]);
    og_exec("UPDATE dbo.OGFB_Changes SET Status='withdrawn' WHERE RequestId=? AND Status='pending' AND Kind='reschedule'", [(int)$r['Id']]);
    if ($r['Kind'] === 'block') { fb_audit((int)$r['Id'], $actor, 'block_removed', 'Removed the block "'.$r['EventName'].'" — '.$reason); return; }
    fb_audit((int)$r['Id'], $actor, 'cancelled', 'Cancelled'.($paid ? ' after payment (OR No. '.$r['OrNo'].') — any refund is handled by the Treasurer\'s Office' : '').': '.$reason, true);
    fb_queue_mail('cancelled', fb_request((int)$r['Id']));
}
function fb_decide_change(array $actor, array $roles, array $d): array {
    if (!fb_can($roles, 'approver')) og_fail('Only the approver (EA) can decide cancellations and reschedules.', 403);
    $decision = (string)($d['decision'] ?? '');
    if (!in_array($decision, ['approve', 'decline'], true)) og_fail('Choose approve or decline.', 422);
    $note = fb_text($d, 'note', 1000, $decision === 'decline', 'note');
    return fb_write(function () use ($actor, $d, $decision, $note) {
        $c = og_one('SELECT * FROM dbo.OGFB_Changes WITH(UPDLOCK,HOLDLOCK) WHERE Id=?', [(int)($d['changeId'] ?? 0)]);
        if (!$c || $c['Status'] !== 'pending') og_fail('This change request was already decided.', 409);
        $r = fb_request((int)$c['RequestId'], true);
        if ($decision === 'decline') {
            og_exec("UPDATE dbo.OGFB_Changes SET Status='declined', DecidedBy=?, DecidedByName=?, DecidedAt=SYSUTCDATETIME(), DecisionNote=? WHERE Id=?", [$actor['id'], $actor['name'], $note, (int)$c['Id']]);
            fb_touch((int)$r['Id']);
            fb_audit((int)$r['Id'], $actor, 'change_declined', ($c['Kind'] === 'cancel' ? 'Cancellation' : 'Reschedule').' request not approved: '.$note, true);
            fb_queue_mail('change_declined', fb_request((int)$r['Id']), ['kind'=>$c['Kind'], 'note'=>$note]);
            return ['id'=>(int)$r['Id']];
        }
        if (!in_array($r['Status'], FB_HOLDING, true)) og_fail('This booking is already closed.', 409);
        og_exec("UPDATE dbo.OGFB_Changes SET Status='approved', DecidedBy=?, DecidedByName=?, DecidedAt=SYSUTCDATETIME(), DecisionNote=? WHERE Id=?", [$actor['id'], $actor['name'], $note, (int)$c['Id']]);
        if ($c['Kind'] === 'cancel') { fb_do_cancel($actor, $r, 'Cancelled at the requester\'s request: '.$c['Reason']); return ['id'=>(int)$r['Id']]; }
        if ($cl = fb_clashes((int)$r['FacilityId'], $c['NewStartAt'], $c['NewEndAt'], (int)$r['Id'], ['awaiting_payment','paid','confirmed']))
            og_fail('The new time overlaps '.($cl[0]['TrackingNo'] ?: 'an OG block').' ('.fb_when($cl[0]['StartAt'], $cl[0]['EndAt']).'). Decline the reschedule instead.', 409);
        og_exec('UPDATE dbo.OGFB_Requests SET StartAt=?, EndAt=?, VersionNo=VersionNo+1, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$c['NewStartAt'], $c['NewEndAt'], (int)$r['Id']]);
        fb_audit((int)$r['Id'], $actor, 'rescheduled', 'Rescheduled from '.fb_when($r['StartAt'], $r['EndAt']).' to '.fb_when($c['NewStartAt'], $c['NewEndAt']), true);
        fb_queue_mail('change_approved', fb_request((int)$r['Id']), ['kind'=>'reschedule']);
        return ['id'=>(int)$r['Id']];
    });
}
/** A request received at the office on paper (walk-in letter or permit form): no email confirmation, tracking no. at once. */
function fb_staff_create(array $actor, array $roles, array $d): array {
    $in = fb_booking_input($d, false);
    fb_require_manage($roles, $in['facility']);
    // Staff may record a booking that has already started (walk-ins, events confirmed at the last minute) — it is noted in its history.
    $late = $in['StartAt'] < fb_now()->format('Y-m-d H:i:s');
    if ($late && $in['EndAt'] < fb_now()->modify('-30 days')->format('Y-m-d H:i:s')) og_fail('That schedule ended more than 30 days ago. Check the date.', 422);
    return fb_write(function () use ($actor, $in, $d, $late) {
        if ($cl = fb_clashes($in['FacilityId'], $in['StartAt'], $in['EndAt']))
            og_fail($in['facility']['Name'].' is not available from '.fb_fmt_local($cl[0]['StartAt']).' to '.fb_fmt_local($cl[0]['EndAt']).' ('.($cl[0]['TrackingNo'] ?: $cl[0]['EventName']).').', 409);
        $file = !empty($d['uploadId']) ? fb_take_upload('staff:'.$actor['id'], (string)$d['uploadId']) : null;
        $no = fb_next_tracking();
        $id = (int)og_one("INSERT dbo.OGFB_Requests(TrackingNo,Kind,FacilityId,StartAt,EndAt,EventName,Organization,ActivityType,IsGovernment,Attendees,RequestedBy,ContactNo,Email,Notes,
            Status,VerifiedAt,Source,CreatedBy,CreatedByName) OUTPUT INSERTED.Id
            VALUES(?,N'request',?,?,?,?,?,?,?,?,?,?,?,?,N'new',SYSUTCDATETIME(),N'staff',?,?)",
            [$no, $in['FacilityId'], $in['StartAt'], $in['EndAt'], $in['EventName'], $in['Organization'], $in['ActivityType'], $in['IsGovernment'], $in['Attendees'],
             $in['RequestedBy'], $in['ContactNo'], $in['Email'], $in['Notes'], $actor['id'], $actor['name']])['Id'];
        if ($file) og_exec('INSERT dbo.OGFB_Attachments(RequestId,OriginalName,MimeType,SizeBytes,Content,UploadedBy) VALUES(?,?,?,?,?,?)',
            [$id, $file['name'], $file['mime'], $file['size'], fb_bin($file['bytes']), $actor['name']]);
        fb_audit($id, $actor, 'recorded', 'Request received at the Office of the Governor and recorded by '.$actor['name'].($late ? ' (recorded after the schedule had started)' : ''), true);
        fb_queue_mail('received', fb_request($id));
        return ['id'=>$id, 'trackingNo'=>$no];
    });
}
/** Adds a file (letter, signed permit, OR scan) to a booking. */
function fb_attach(array $actor, array $roles, array $d): array {
    return fb_write(function () use ($actor, $roles, $d) {
        $r = fb_request((int)($d['id'] ?? 0), true);
        fb_require_manage($roles, ['Location'=>$r['Location'], 'Name'=>$r['FacilityName']]);
        $file = fb_take_upload('staff:'.$actor['id'], (string)($d['uploadId'] ?? ''));
        og_exec('INSERT dbo.OGFB_Attachments(RequestId,OriginalName,MimeType,SizeBytes,Content,UploadedBy) VALUES(?,?,?,?,?,?)',
            [(int)$r['Id'], $file['name'], $file['mime'], $file['size'], fb_bin($file['bytes']), $actor['name']]);
        fb_touch((int)$r['Id']);
        fb_audit((int)$r['Id'], $actor, 'file_added', 'Added the file '.$file['name']);
        return ['id'=>(int)$r['Id']];
    });
}
/** All facilities a staff member can see, including closed ones. */
function fb_staff_facilities(array $roles): array {
    $locs = fb_locations($roles);
    return og_all('SELECT Id, Name, Location, Capacity, Description, Amenities, RateNote, BufferMinutes, IsActive, SortOrder, Audience, CASE WHEN Photo IS NULL THEN 0 ELSE 1 END AS HasPhoto, UpdatedAt
        FROM dbo.OGFB_Facilities WHERE Location IN ('.implode(',', array_fill(0, count($locs), '?')).') ORDER BY SortOrder, Name', $locs);
}
function fb_block(array $actor, array $roles, array $d): array {
    $fid = (int)($d['facilityId'] ?? 0); $f = fb_facility($fid);
    fb_require_manage($roles, $f);
    $start = fb_dt($d['start'] ?? '', 'start'); $end = fb_dt($d['end'] ?? '', 'end');
    if ($end <= $start) og_fail('The end must be later than the start.', 422);
    $title = fb_text($d, 'title', 200, true, 'title');
    $note = fb_text($d, 'note', 1000, false, 'note');
    return fb_write(function () use ($actor, $f, $start, $end, $title, $note) {
        if ($cl = fb_clashes((int)$f['Id'], $start, $end))
            og_fail('This overlaps '.($cl[0]['Kind'] === 'block' ? 'the block "'.$cl[0]['EventName'].'"' : ($cl[0]['TrackingNo'] ?: 'a request').' · '.$cl[0]['EventName']).' ('.fb_when($cl[0]['StartAt'], $cl[0]['EndAt']).').', 409);
        $id = (int)og_one("INSERT dbo.OGFB_Requests(Kind,FacilityId,StartAt,EndAt,EventName,Organization,ActivityType,IsGovernment,Status,Notes,Source,CreatedBy,CreatedByName,DecidedBy,DecidedByName,DecidedAt)
            OUTPUT INSERTED.Id VALUES(N'block',?,?,?,?,N'Office of the Governor',N'block',1,N'confirmed',?,N'staff',?,?,?,?,SYSUTCDATETIME())",
            [(int)$f['Id'], $start, $end, $title, $note, $actor['id'], $actor['name'], $actor['id'], $actor['name']])['Id'];
        fb_audit($id, $actor, 'blocked', 'Blocked '.$f['Name'].' · '.fb_when($start, $end).' · '.$title);
        return ['id'=>$id];
    });
}
function fb_facility_save(array $actor, array $roles, array $d, string $owner): array {
    $id = (int)($d['id'] ?? 0);
    $loc = (string)($d['location'] ?? '');
    if (!array_key_exists($loc, FB_LOCATIONS)) og_fail('Choose PGR Capitol or PGR Sub-Office.', 422);
    fb_require_manage($roles, ['Location'=>$loc, 'Name'=>'this location']);
    $cap = trim((string)($d['capacity'] ?? ''));
    if ($cap !== '' && (!ctype_digit($cap) || (int)$cap > 100000)) og_fail('Enter the capacity as a number, or leave it blank.', 422);
    $buf = (int)($d['bufferMinutes'] ?? 0);
    if ($buf < 0 || $buf > 720) og_fail('Set-up / clean-up time must be 0 to 720 minutes.', 422);
    $v = ['name'=>fb_text($d, 'name', 120, true, 'facility name'), 'desc'=>fb_text($d, 'description', 500, false, 'description'),
        'amen'=>fb_text($d, 'amenities', 300, false, 'amenities'), 'rate'=>fb_text($d, 'rateNote', 300, false, 'rate note'),
        'active'=>!empty($d['isActive']) ? 1 : 0, 'sort'=>max(0, min(9999, (int)($d['sortOrder'] ?? 100))),
        'aud'=>array_key_exists((string)($d['audience'] ?? ''), FB_AUDIENCE) ? (string)$d['audience'] : 'public'];
    return fb_write(function () use ($actor, $roles, $id, $loc, $cap, $buf, $v, $d, $owner) {
        if ($id) {
            $f = fb_facility($id); fb_require_manage($roles, $f);
            og_exec('UPDATE dbo.OGFB_Facilities SET Name=?,Location=?,Capacity=?,Description=?,Amenities=?,RateNote=?,BufferMinutes=?,IsActive=?,SortOrder=?,Audience=?,UpdatedAt=SYSUTCDATETIME() WHERE Id=?',
                [$v['name'], $loc, $cap === '' ? null : (int)$cap, $v['desc'], $v['amen'], $v['rate'], $buf, $v['active'], $v['sort'], $v['aud'], $id]);
        } else {
            if (og_one('SELECT Id FROM dbo.OGFB_Facilities WHERE Name=?', [$v['name']])) og_fail('A facility with this name already exists.', 409);
            $id = (int)og_one('INSERT dbo.OGFB_Facilities(Name,Location,Capacity,Description,Amenities,RateNote,BufferMinutes,IsActive,SortOrder,Audience) OUTPUT INSERTED.Id VALUES(?,?,?,?,?,?,?,?,?,?)',
                [$v['name'], $loc, $cap === '' ? null : (int)$cap, $v['desc'], $v['amen'], $v['rate'], $buf, $v['active'], $v['sort'], $v['aud']])['Id'];
        }
        if (!empty($d['photoUploadId'])) {
            $p = fb_take_upload($owner, (string)$d['photoUploadId'], ['image/jpeg', 'image/png']);
            og_exec('UPDATE dbo.OGFB_Facilities SET Photo=?, PhotoMime=? WHERE Id=?', [fb_bin($p['bytes']), $p['mime'], $id]);
        }
        if (!empty($d['removePhoto'])) og_exec('UPDATE dbo.OGFB_Facilities SET Photo=NULL, PhotoMime=NULL WHERE Id=?', [$id]);
        fb_audit(null, $actor, 'facility_saved', 'Saved facility '.$v['name']);
        return ['id'=>$id];
    });
}
function fb_settings_save(array $actor, array $roles, array $d): array {
    if (!fb_can($roles, 'staff', 'approver', 'admin')) og_fail('Your role does not allow this action.', 403);
    $vals = [];
    foreach (FB_SETTINGS as $k) $vals[$k] = fb_text($d['settings'] ?? [], $k, 1000, false, str_replace('_', ' ', $k));
    if ((int)$vals['pay_hours'] < 1 || (int)$vals['pay_hours'] > 720) og_fail('Payment time must be 1 to 720 hours.', 422);
    $open = $d['settings']['public_open'] ?? '0';
    $vals['public_open'] = ($open === '1' || $open === 1 || $open === true || $open === 'true') ? '1' : '0';
    $before = fb_settings();
    return fb_write(function () use ($actor, $vals, $before) {
        foreach ($vals as $k => $v) {
            og_exec('UPDATE dbo.OGFB_Settings SET Value=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [$v, $actor['id'], $k]);
            og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGFB_Settings WHERE KeyName=?) INSERT dbo.OGFB_Settings(KeyName,Value,UpdatedBy) VALUES(?,?,?)', [$k, $k, $v, $actor['id']]);
        }
        if ($before['public_open'] !== $vals['public_open'])
            fb_audit(null, $actor, $vals['public_open'] === '1' ? 'public_opened' : 'public_closed',
                $vals['public_open'] === '1' ? 'Opened the public booking page — the public can now send requests' : 'Closed the public booking page — tracking and emailed links still work');
        fb_audit(null, $actor, 'settings_saved', 'Updated Facility Scheduler settings');
        return fb_settings();
    });
}
function fb_resend(array $actor, array $roles, array $d): array {
    $r = fb_request((int)($d['id'] ?? 0));
    fb_require_see($roles, ['Location'=>$r['Location']]);
    $kind = ['new'=>'received', 'awaiting_payment'=>'endorsed_pay', 'paid'=>'paid_received', 'confirmed'=>'approved_confirmed', 'declined'=>'declined', 'cancelled'=>'cancelled', 'lapsed'=>'lapsed'][$r['Status']] ?? null;
    if (!$kind || $r['Email'] === '') og_fail('There is no email to resend for this booking.', 409);
    $GLOBALS['fb_mail_queue'] = [];
    fb_queue_mail($kind, $r);
    $res = fb_send_queued();
    fb_audit((int)$r['Id'], $actor, 'mail_resent', 'Resent the latest email to '.$r['Email'].' ('.($res[0]['status'] ?? '').')');
    return ['status'=>$res[0]['status'] ?? 'off'];
}

/* ======================================================================= email */

function fb_queue_mail(string $kind, array $r, array $extra = []): void {
    if ((string)$r['Email'] === '') return;
    $GLOBALS['fb_mail_queue'][] = [$kind, $r, $extra];
}
function fb_send_queued(): array {
    $out = [];
    foreach ($GLOBALS['fb_mail_queue'] ?? [] as [$kind, $r, $extra]) {
        [$subject, $html, $text] = fb_mail_content($kind, $r, $extra);
        $res = og_send_mail($r['Email'], $subject, $html, $text);
        $why = ($res['hint'] ?? '') !== '' ? $res['hint'] : $res['error'];
        try { og_exec('INSERT dbo.OGFB_Mail(RequestId,ToAddress,Subject,Status,Error) VALUES(?,?,?,?,?)', [(int)$r['Id'], $r['Email'], mb_substr($subject, 0, 250), $res['status'], mb_substr($why, 0, 500)]); }
        catch (Throwable $e) { error_log('OG mail log: '.$e->getMessage()); }
        $out[] = $res;
    }
    $GLOBALS['fb_mail_queue'] = [];
    return $out;
}
/* ---------------------------------------------------------------- email settings, test, outbox (Super Admin) */
function fb_mail_save(array $actor, array $d): array {
    $before = og_mail_public();
    $after = og_mail_save($actor, $d);
    $what = [];
    if ($before['on'] !== $after['on']) $what[] = $after['on'] ? 'email switched ON' : 'email switched OFF';
    if (($d['password'] ?? '') !== '') $what[] = 'app password replaced';
    fb_audit(null, $actor, 'mail_settings', 'Email settings saved ('.$after['host'].', from '.$after['from'].')'.($what ? ' — '.implode(', ', $what) : ''));
    return $after;
}
/** Sends a test message with the settings as saved (even while email is switched off). */
function fb_mail_test(array $actor, string $to): array {
    if (!filter_var($to, FILTER_VALIDATE_EMAIL)) og_fail('Enter the address that should receive the test email.', 422);
    $c = og_mail_config();
    if ($c['source'] === 'none') og_fail('Save the email settings first.', 422);
    $when = fb_now()->format('F j, Y g:i A');
    $html = '<div style="font-family:Arial,sans-serif;font-size:15px;color:#22302e"><p>This is a test from <strong>PGR-WORKSPACE</strong>, Office of the Governor, Province of Romblon.</p>'
        .'<p>If you are reading this, booking emails from <strong>'.og_html($c['from']).'</strong> will reach requesters.</p><p style="color:#5f6f6d;font-size:13px">Sent '.og_html($when).' by '.og_html($actor['name']).' through '.og_html($c['host'].':'.$c['port']).'.</p></div>';
    $text = "This is a test from PGR-WORKSPACE, Office of the Governor, Province of Romblon.\nIf you are reading this, booking emails from {$c['from']} will reach requesters.\nSent $when by {$actor['name']}.";
    $res = og_send_mail($to, 'Test email — PGR-WORKSPACE', $html, $text, [], $c);
    fb_audit(null, $actor, 'mail_test', 'Test email to '.$to.' — '.$res['status'].($res['status'] !== 'sent' ? ': '.mb_substr($res['hint'] ?: $res['error'], 0, 300) : ''));
    return $res + ['to'=>$to];
}
function fb_outbox(): array {
    $rows = og_all('SELECT TOP (60) m.RequestId, m.ToAddress, m.Subject, m.Status, m.Error, m.CreatedAt, r.TrackingNo FROM dbo.OGFB_Mail m LEFT JOIN dbo.OGFB_Requests r ON r.Id=m.RequestId ORDER BY m.CreatedAt DESC');
    $t = og_one("SELECT SUM(CASE WHEN Status='sent' THEN 1 ELSE 0 END) AS sent, SUM(CASE WHEN Status='failed' THEN 1 ELSE 0 END) AS failed, SUM(CASE WHEN Status='off' THEN 1 ELSE 0 END) AS logged_off FROM dbo.OGFB_Mail WHERE CreatedAt > DATEADD(day, -7, SYSUTCDATETIME())");   // OFF is a reserved word in SQL Server
    return ['rows'=>$rows, 'week'=>['sent'=>(int)$t['sent'], 'failed'=>(int)$t['failed'], 'off'=>(int)$t['logged_off']], 'retryable'=>count(fb_mail_retryable())];
}
/** Bookings whose latest email in the last 7 days failed (and nothing was sent after it). */
function fb_mail_retryable(): array {
    return array_map('intval', array_column(og_all("SELECT DISTINCT m.RequestId FROM dbo.OGFB_Mail m WHERE m.Status='failed' AND m.RequestId IS NOT NULL AND m.CreatedAt > DATEADD(day, -7, SYSUTCDATETIME())
        AND NOT EXISTS (SELECT 1 FROM dbo.OGFB_Mail x WHERE x.RequestId=m.RequestId AND x.Status='sent' AND x.CreatedAt >= m.CreatedAt)"), 'RequestId'));
}
function fb_mail_retry(array $actor, array $roles): array {
    if (!og_mail_enabled()) og_fail('Switch email on first (Settings → Email).', 409);
    $sent = 0; $failed = 0;
    foreach (fb_mail_retryable() as $id) {
        try { $r = fb_resend($actor, $roles, ['id'=>$id]); if ($r['status'] === 'sent') $sent++; else $failed++; }
        catch (Throwable $e) { $failed++; }
    }
    return ['sent'=>$sent, 'failed'=>$failed];
}
function fb_mail_content(string $kind, array $r, array $extra): array {
    $e = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    $s = fb_settings();
    $base = fb_public_url();
    $no = (string)($r['TrackingNo'] ?? '');
    $track = $no !== '' ? $base.'#track/'.rawurlencode($no).'/'.fb_key($no, $r['Email']) : $base;
    $what = $r['FacilityName'].' · '.fb_when($r['StartAt'], $r['EndAt']);
    $lines = []; $button = null; $subject = '';
    $name = trim((string)$r['RequestedBy']) ?: 'there';
    switch ($kind) {
        case 'verify':
            $subject = 'Confirm your email · PGR Facilities Booking System';
            $lines = ['Please confirm your email so the Office of the Governor can review your request for <b>'.$e($what).'</b> ('.$e($r['EventName']).').',
                'The link expires in 24 hours. If you did not make this request, ignore this email.'];
            $button = ['Confirm my email', $base.'#verify/'.$extra['token']];
            break;
        case 'received':
            $subject = 'Request received · '.$no;
            $lines = ['Your request for <b>'.$e($what).'</b> is now with the Office of the Governor.', '<span style="font:700 20px monospace;color:#1a5fb4">'.$e($no).'</span>',
                '<b>This is not yet an approval.</b> The schedule is on hold until the Office decides. We will email you again.',
                'Keep this tracking number. You can check your request anytime.'];
            $button = ['Track my request', $track];
            break;
        case 'approved_confirmed':
            $subject = 'Approved · '.$no;
            $lines = ['Good news — your request for <b>'.$e($what).'</b> ('.$e($r['EventName']).') is <b>approved and confirmed</b>.', 'The Office of the Governor will give you the permit. Please keep your tracking number and bring a valid ID.'];
            $button = ['View my request', $track];
            break;
        case 'endorsed_pay':
            $subject = 'Schedule available · pay within '.$s['pay_hours'].' hours · '.$no;
            $lines = ['The schedule you asked for — <b>'.$e($what).'</b> ('.$e($r['EventName']).') — is available and your request is <b>endorsed for payment</b>.',
                'Pay <b>'.$e(fb_peso((int)$r['AmountCents'])).'</b> at the '.$e($s['pay_where']).' by <b>'.$e(fb_fmt_local($r['PayDueAt'])).'</b> and show your tracking number <b>'.$e($no).'</b>.',
                '<b>This is not yet the approval.</b> After payment, the Office of the Governor approves the use of the facility and we email you the result.',
                'If it is not paid by then, the schedule is released to others.'];
            $button = ['View my request', $track];
            break;
        case 'paid_received':
            $subject = 'Payment received · for approval · '.$no;
            $lines = ['We received your payment of <b>'.$e(fb_peso((int)($r['PaidCents'] ?? $r['AmountCents']))).'</b> (OR No. '.$e($r['OrNo']).') for <b>'.$e($what).'</b>.',
                'Your request is now with the Office of the Governor for <b>approval of the use</b>. We will email you the result.'];
            $button = ['Track my request', $track];
            break;
        case 'declined':
            $subject = 'Not approved · '.$no;
            $lines = ['We are sorry — your request for <b>'.$e($what).'</b> was not approved.', 'Reason: '.$e($r['DecisionNote'])];
            if ((int)$r['CancelledAfterPayment']) $lines[] = 'For the refund of your payment (OR No. '.$e($r['OrNo']).'), please coordinate with the Provincial Treasurer\'s Office.';
            $button = ['View my request', $track];
            break;
        case 'lapsed':
            $subject = 'Schedule released (not paid) · '.$no;
            $lines = ['Your booking of <b>'.$e($what).'</b> was not paid by '.$e(fb_fmt_local($r['PayDueAt'])).', so the schedule was released.', 'You may send a new request.'];
            $button = ['Book again', $base];
            break;
        case 'cancelled':
            $subject = 'Cancelled · '.$no;
            $lines = ['Your booking of <b>'.$e($what).'</b> is cancelled.', 'Note: '.$e($r['DecisionNote'])];
            if ((int)$r['CancelledAfterPayment']) $lines[] = 'For any refund of your payment (OR No. '.$e($r['OrNo']).'), please coordinate with the Provincial Treasurer\'s Office.';
            $button = ['View my request', $track];
            break;
        case 'change_received':
            $subject = ($extra['kind'] === 'cancel' ? 'Cancellation' : 'Reschedule').' request received · '.$no;
            $lines = ['We received your '.($extra['kind'] === 'cancel' ? 'cancellation' : 'reschedule').' request for <b>'.$e($what).'</b>.'.($extra['new'] ? ' Requested new schedule: <b>'.$e(fb_when($extra['new']['start'], $extra['new']['end'])).'</b>.' : ''),
                'Your current booking stays as it is until the Office of the Governor decides.'];
            $button = ['Track my request', $track];
            break;
        case 'change_approved':
            $subject = 'Reschedule approved · '.$no;
            $lines = ['Your booking is now <b>'.$e($what).'</b>.'];
            $button = ['View my request', $track];
            break;
        case 'change_declined':
            $subject = ($extra['kind'] === 'cancel' ? 'Cancellation' : 'Reschedule').' request not approved · '.$no;
            $lines = ['Your booking stays as <b>'.$e($what).'</b>.', 'Note: '.$e($extra['note'] ?? '')];
            $button = ['View my request', $track];
            break;
    }
    $html = '<div style="background:#f6f6f4;padding:24px 12px;font:15px/1.55 Arial,Helvetica,sans-serif;color:#37352f">'
        .'<div style="max-width:560px;margin:0 auto;background:#ffffff;border:1px solid #e9e9e7;border-radius:10px;overflow:hidden">'
        .'<div style="background:#1a5fb4;color:#ffffff;padding:14px 20px;font-weight:bold">PGR Facilities Booking System<div style="font-weight:normal;font-size:12px;opacity:.85">Provincial Government of Romblon · Office of the Governor</div></div>'
        .'<div style="padding:20px">'.'<p style="margin:0 0 12px">Hi '.$e($name).',</p>'.implode('', array_map(fn($l) => '<p style="margin:0 0 12px">'.$l.'</p>', $lines))
        .($button && $button[1] ? '<p style="margin:18px 0"><a href="'.$e($button[1]).'" style="background:#1a5fb4;color:#ffffff;text-decoration:none;padding:10px 18px;border-radius:6px;display:inline-block;font-weight:bold">'.$e($button[0]).'</a></p>'
            .'<p style="margin:0 0 12px;font-size:12px;color:#6b6a66">If the button does not work, copy this link: '.$e($button[1]).'</p>' : '')
        .'</div><div style="padding:12px 20px;border-top:1px solid #e9e9e7;font-size:12px;color:#9b9a97">'.$e($s['office_contact']).'<br>This is an automatic message. Please do not reply.</div></div></div>';
    $text = 'PGR Facilities Booking System'."\n\nHi $name,\n\n".implode("\n\n", array_map(fn($l) => html_entity_decode(strip_tags($l), ENT_QUOTES, 'UTF-8'), $lines))
        .($button && $button[1] ? "\n\n".$button[0].': '.$button[1] : '')."\n\n".$s['office_contact'];
    return [$subject, $html, $text];
}
