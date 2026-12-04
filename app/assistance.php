<?php
declare(strict_types=1);
/*
 * Assistance Requests — data access and workflow. Called by assistance/api.php.
 *
 * Flow:  received → for_approval → approved → processing → completed
 *        (returned goes back to staff; declined and cancelled are final)
 * Money: approval = pending (not deducted) · issued voucher = deducted · cancelled voucher = returned
 *        released = flag from the Treasurer's list (no change to remaining budget)
 */
require_once __DIR__.'/auth.php';
require_once __DIR__.'/assistance_domain.php';
require_once __DIR__.'/dmts.php';
require_once __DIR__.'/notify.php';

/* ---------------------------------------------------------------- access */

/*
 * Small schema upgrades that later OG versions need. OG applies them itself on first use (one quick check per
 * request), so an update never breaks because a script was not re-run. Each entry: [check SQL returning 1 when
 * already present, upgrade SQL, what it is]. Only additive changes live here — nothing is dropped or rewritten.
 */
const AR_UPGRADES = [
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'Payee')", "ALTER TABLE dbo.OGAR_Requests ADD Payee nvarchar(160) NOT NULL CONSTRAINT DF_OGAR_Requests_Payee DEFAULT (N'')", 'Payee column'],
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'ImportRef')", "ALTER TABLE dbo.OGAR_Requests ADD ImportRef char(40) NULL", 'ImportRef column'],
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'ExternalTrackingNo')", "ALTER TABLE dbo.OGAR_Requests ADD ExternalTrackingNo nvarchar(60) NOT NULL CONSTRAINT DF_OGAR_Requests_Tracking DEFAULT (N'')", 'tracking number column'],
    ["COL_LENGTH(N'dbo.OGAR_Attachments', N'Content')", "ALTER TABLE dbo.OGAR_Attachments ADD Content varbinary(max) NULL", 'file content column'],
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'ParticularsText')", "ALTER TABLE dbo.OGAR_Requests ADD ParticularsText nvarchar(1000) NOT NULL CONSTRAINT DF_OGAR_Requests_Particulars DEFAULT (N'')", 'particulars column'],
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'FormOverrides')", "ALTER TABLE dbo.OGAR_Requests ADD FormOverrides nvarchar(max) NULL", 'form edits column'],
    ["COL_LENGTH(N'dbo.OGAR_Items', N'ItemNo')", "ALTER TABLE dbo.OGAR_Items ADD ItemNo nvarchar(20) NOT NULL CONSTRAINT DF_OGAR_Items_ItemNo DEFAULT (N'')", 'item number column'],
    ["COL_LENGTH(N'dbo.OGAR_Requests', N'DmtsTrackingNo')", "ALTER TABLE dbo.OGAR_Requests ADD DmtsTrackingNo nvarchar(40) NOT NULL CONSTRAINT DF_OGAR_Requests_Dmts DEFAULT (N''), DmtsTicketId int NULL, DmtsOffice nvarchar(120) NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsOffice DEFAULT (N''), DmtsStatus nvarchar(60) NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsStatus DEFAULT (N''), DmtsCheque nvarchar(80) NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsCheque DEFAULT (N''), DmtsError nvarchar(300) NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsError DEFAULT (N''), DmtsIssuedAt datetime2(0) NULL, DmtsIssuedBy nvarchar(160) NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsBy DEFAULT (N''), DmtsCheckedAt datetime2(0) NULL, DmtsNoAuto bit NOT NULL CONSTRAINT DF_OGAR_Requests_DmtsNoAuto DEFAULT (0)", 'DMTS tracking columns'],
    ["OBJECT_ID(N'dbo.OGAR_Uploads', N'U')", "CREATE TABLE dbo.OGAR_Uploads (UploadId char(36) NOT NULL CONSTRAINT PK_OGAR_Uploads PRIMARY KEY, ActorId nvarchar(100) NOT NULL, OriginalName nvarchar(200) NOT NULL, DeclaredSize bigint NOT NULL, TotalChunks int NOT NULL, ReceivedChunks int NOT NULL, Content varbinary(max) NOT NULL, CreatedAt datetime2(3) NOT NULL CONSTRAINT DF_OGAR_Uploads_Created DEFAULT (SYSUTCDATETIME()))", 'upload staging table'],
];
function ar_installed(): void {
    static $done = false;
    if ($done) return;
    if (empty(og_one("SELECT OBJECT_ID(N'dbo.OGAR_Requests', N'U') AS id")['id'])) {
        og_fail('The Donations tables are not installed yet. Run database/002_og_assistance.sql in SQL Server Management Studio.', 503);
    }
    $checks = implode(',', array_map(fn($u, $i) => "CASE WHEN ".$u[0]." IS NULL THEN 0 ELSE 1 END AS c$i", AR_UPGRADES, array_keys(AR_UPGRADES)));
    $have = og_one('SELECT '.$checks);
    $missing = [];
    foreach (AR_UPGRADES as $i => $u) {
        if ((int)$have["c$i"] === 1) continue;
        // Try to add it now; the StorageName column of the first OG_6 build blocks inserts, so it is handled by the script.
        $st = @sqlsrv_query(og_db(), $u[1]);
        if ($st === false) $missing[] = $u[2]; else { sqlsrv_free_stmt($st); error_log('OG schema upgrade applied: '.$u[2]); }
    }
    if ($missing) og_fail('The database needs a small update that OG could not apply itself (missing: '.implode(', ', $missing).'). Run database/002_og_assistance.sql again in SQL Server Management Studio, then reload.', 503);
    $done = true;
}
function ar_actor(array $user): array { return ['id'=>(string)$user['id'], 'name'=>(string)$user['full_name']]; }
function ar_roles(array $user): array {
    $roles = array_column(og_all('SELECT RoleName FROM dbo.OGAR_Access WHERE ActorId=? AND IsActive=1', [(string)$user['id']]), 'RoleName');
    pgr_require_module($user, 'donations');   // v4.0: module turned off for this account
    if (pgr_admin_can($user, 'modules')) $roles[] = 'admin';   // v4.0: Business-module administrator right (was: every Super Admin)
    if (!$roles) og_fail('You do not have access to Donations yet. Ask a PGR-WORKSPACE administrator to give you a role in Users & Access Rights.', 403);
    return array_values(array_unique($roles));
}
function ar_can(array $roles, string ...$allowed): bool { return (bool)array_intersect($roles, $allowed); }
function ar_require(array $roles, string ...$allowed): void {
    if (!ar_can($roles, ...$allowed)) og_fail('Your role does not allow this action.', 403);
}
function ar_stage(array $request, array $allowed): void {
    if (!in_array($request['Status'], $allowed, true)) og_fail('This action is not available while the request is "'.ar_status_label($request['Status']).'".', 409);
}
function ar_status_label(string $status): string {
    return ['received'=>'Received','for_approval'=>'For approval','returned'=>'Returned','approved'=>'Approved','processing'=>'Processing',
        'completed'=>'Completed','declined'=>'Declined','cancelled'=>'Cancelled'][$status] ?? $status;
}

/* ---------------------------------------------------------------- helpers */

function ar_audit(array $actor, ?int $requestId, string $action, string $summary, array $details = []): void {
    og_exec('INSERT dbo.OGAR_Audit(RequestId,ActorId,ActorName,ActionName,Summary,Details) VALUES(?,?,?,?,?,?)',
        [$requestId, $actor['id'], $actor['name'], $action, mb_substr($summary, 0, 500), $details ? og_json($details) : null]);
}
function ar_request(int $id, bool $lock = false): array {
    $row = og_one('SELECT * FROM dbo.OGAR_Requests'.($lock ? ' WITH(UPDLOCK,HOLDLOCK)' : '').' WHERE Id=?', [$id]);
    if (!$row) og_fail('Request not found.', 404);
    return $row;
}
function ar_vouchers(int $requestId): array {
    return og_all('SELECT * FROM dbo.OGAR_Vouchers WHERE RequestId=? ORDER BY Id', [$requestId]);
}
function ar_issued_total(array $vouchers): int {
    return array_sum(array_map(fn($v) => $v['Status'] === 'issued' ? (int)$v['AmountCents'] : 0, $vouchers));
}
function ar_budget(int $year): ?array {
    return og_one('SELECT * FROM dbo.OGAR_BudgetPosition WHERE FiscalYear=?', [$year]);
}
function ar_check_version(array $request, array $data): void {
    if ((string)($data['version'] ?? '') !== (string)$request['VersionNo']) {
        og_fail('Someone else just updated this request. Close it and open it again to see the latest.', 409);
    }
}
function ar_touch(int $id, ?string $status = null, bool $newStage = false): void {
    og_exec('UPDATE dbo.OGAR_Requests SET '.($status ? 'Status=?,' : '').'VersionNo=VersionNo+1,UpdatedAt=SYSUTCDATETIME()'
        .($newStage ? ',StageAt=SYSUTCDATETIME()' : '').' WHERE Id=?', $status ? [$status, $id] : [$id]);
}
function ar_sync_status(int $id): void {
    $r = ar_request($id);
    $next = ar_status_after_vouchers($r['Status'], (int)$r['ApprovedCents'], ar_vouchers($id));
    if ($next !== $r['Status']) og_exec('UPDATE dbo.OGAR_Requests SET Status=?,StageAt=SYSUTCDATETIME() WHERE Id=?', [$next, $id]);
}
function ar_next_reference(int $year): string {
    $row = og_one('SELECT LastNo FROM dbo.OGAR_Sequences WITH(UPDLOCK,HOLDLOCK) WHERE FiscalYear=?', [$year]);
    if ($row) { $next = (int)$row['LastNo'] + 1; og_exec('UPDATE dbo.OGAR_Sequences SET LastNo=? WHERE FiscalYear=?', [$next, $year]); }
    else { $next = 1; og_exec('INSERT dbo.OGAR_Sequences(FiscalYear,LastNo) VALUES(?,1)', [$year]); }
    return ar_reference($year, $next);
}
function ar_settings(): array {
    $out = array_fill_keys(AR_SETTINGS, '');
    foreach (og_all('SELECT KeyName,Value FROM dbo.OGAR_Settings') as $row) if (array_key_exists($row['KeyName'], $out)) $out[$row['KeyName']] = $row['Value'];
    return $out;
}
function ar_repeats(int $year, string $key, int $excludeId = 0): array {
    if ($key === '') return [];
    return og_all("SELECT TOP (10) Id,ReferenceNo,Applicant,Status,RequestedCents,ApprovedCents,ReceivedAt FROM dbo.OGAR_Requests
        WHERE FiscalYear=? AND ApplicantKey=? AND Id<>? AND Status<>'cancelled' ORDER BY ReceivedAt DESC", [$year, $key, $excludeId]);
}
function ar_current_year(): int { return (int)ar_manila_today()->format('Y'); }

/* ------------------------------------------------------ files (stored in SQL Server) */
/*
 * Letters and attachments are stored in the database (varbinary), not on disk, so deployment needs
 * no folders, no permissions and no IIS/php.ini changes. Large files are sent by the browser in parts
 * smaller than the server's upload limit and joined here in dbo.OGAR_Uploads.
 */
const AR_MAX_FILE = 15 * 1024 * 1024;
const AR_FILE_TYPES = ['application/pdf', 'image/jpeg', 'image/png'];

function ar_ini_bytes(string $v): int {
    $n = (int)$v; $u = strtolower(substr(trim($v), -1));
    return $u === 'g' ? $n << 30 : ($u === 'm' ? $n << 20 : ($u === 'k' ? $n << 10 : $n));
}
/** Largest part the browser may send, safely under upload_max_filesize and post_max_size. */
function ar_chunk_bytes(): int {
    $limits = array_filter([ar_ini_bytes((string)ini_get('upload_max_filesize')), ar_ini_bytes((string)ini_get('post_max_size'))], fn($x) => $x > 0);
    $limit = $limits ? min($limits) : 2 << 20;
    // Leave room for the form fields around the file; never exceed the limit, never go below 16 KB.
    return max(16 * 1024, min(4 << 20, $limit - min(128 * 1024, intdiv($limit, 4))));
}
function ar_bin(string $bytes): array {
    return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')];
}
/** Reads one varbinary(max) value as raw bytes. */
function ar_blob(string $sql, array $params): ?string {
    $st = og_query($sql, $params);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) og_sql_error('fetch file');
        if ($has === null) return null;
        $data = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY));
        if ($data === false) og_sql_error('read file');
        return $data ?? '';
    } finally { sqlsrv_free_stmt($st); }
}

/** One part of a file. The first part creates the upload; parts must arrive in order. */
function ar_receive_chunk(array $actor, array $d, string $bytes): array {
    $id = (string)($d['uploadId'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/D', $id)) og_fail('Invalid upload. Please choose the file again.', 400);
    $index = filter_var($d['index'] ?? null, FILTER_VALIDATE_INT);
    $total = filter_var($d['total'] ?? null, FILTER_VALIDATE_INT);
    $size = filter_var($d['size'] ?? null, FILTER_VALIDATE_INT);
    if ($index === false || $total === false || $size === false || $total < 1 || $total > 2000 || $index < 0 || $index >= $total) og_fail('Invalid upload part. Please try again.', 400);
    if ($size < 1 || $size > AR_MAX_FILE) og_fail('The file is larger than 15 MB. Scan at a lower resolution and try again.', 413);
    if ($bytes === '' || strlen($bytes) > ar_chunk_bytes() + 1024) og_fail('Part of the file did not arrive correctly. Reload the page and try again.', 422);
    $name = mb_substr(basename(ar_text($d, 'name', 255, true, 'file name')), 0, 200);
    return og_tx(function () use ($actor, $id, $index, $total, $size, $bytes, $name) {
        if ($index === 0) {
            og_exec('DELETE FROM dbo.OGAR_Uploads WHERE CreatedAt < DATEADD(hour,-12,SYSUTCDATETIME())');
            if (og_one('SELECT UploadId FROM dbo.OGAR_Uploads WHERE UploadId=?', [$id])) og_fail('This upload already started. Please choose the file again.', 409);
            og_exec('INSERT dbo.OGAR_Uploads(UploadId,ActorId,OriginalName,DeclaredSize,TotalChunks,ReceivedChunks,Content) VALUES(?,?,?,?,?,1,?)',
                [$id, $actor['id'], $name, $size, $total, ar_bin($bytes)]);
        } else {
            $u = og_one('SELECT ActorId,TotalChunks,ReceivedChunks FROM dbo.OGAR_Uploads WITH(UPDLOCK,HOLDLOCK) WHERE UploadId=?', [$id]);
            if (!$u || $u['ActorId'] !== $actor['id'] || (int)$u['TotalChunks'] !== $total || (int)$u['ReceivedChunks'] !== $index) og_fail('The upload was interrupted. Please choose the file again.', 409);
            og_exec('UPDATE dbo.OGAR_Uploads SET Content.WRITE(?,NULL,NULL),ReceivedChunks=ReceivedChunks+1 WHERE UploadId=?', [ar_bin($bytes), $id]);
        }
        $len = (int)og_one('SELECT DATALENGTH(Content) AS n FROM dbo.OGAR_Uploads WHERE UploadId=?', [$id])['n'];
        if ($len > $size) og_fail('The upload is larger than expected. Please choose the file again.', 409);
        return ['uploadId'=>$id, 'received'=>$index + 1, 'total'=>$total];
    });
}

/** Takes a finished upload (inside the caller's transaction): checks it and removes it from the staging table. */
function ar_take_upload(array $actor, string $uploadId): array {
    if (!preg_match('/^[a-f0-9-]{36}$/D', $uploadId)) og_fail('Attach the scanned letter (PDF, JPG or PNG).', 422);
    $u = og_one('SELECT UploadId,ActorId,OriginalName,DeclaredSize,TotalChunks,ReceivedChunks,DATALENGTH(Content) AS Len FROM dbo.OGAR_Uploads WITH(UPDLOCK,HOLDLOCK) WHERE UploadId=?', [$uploadId]);
    if (!$u || $u['ActorId'] !== $actor['id']) og_fail('The uploaded file was not found. Please choose it again.', 409);
    if ((int)$u['ReceivedChunks'] !== (int)$u['TotalChunks'] || (int)$u['Len'] !== (int)$u['DeclaredSize']) og_fail('The file did not finish uploading. Please choose it again.', 409);
    $bytes = ar_blob('SELECT Content FROM dbo.OGAR_Uploads WHERE UploadId=?', [$uploadId]);
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer((string)$bytes);
    if (!in_array($mime, AR_FILE_TYPES, true)) og_fail('Only PDF, JPG and PNG files are accepted.', 422);
    og_exec('DELETE FROM dbo.OGAR_Uploads WHERE UploadId=?', [$uploadId]);
    return ['bytes'=>$bytes, 'mime'=>$mime, 'size'=>strlen((string)$bytes), 'sha'=>hash('sha256', (string)$bytes), 'name'=>$u['OriginalName'] ?: 'file'];
}
function ar_insert_attachment(array $actor, int $requestId, string $category, array $meta): int {
    return (int)og_one('INSERT dbo.OGAR_Attachments(RequestId,Category,OriginalName,MimeType,SizeBytes,Sha256,UploadedBy,UploadedByName,Content)
        OUTPUT INSERTED.Id VALUES(?,?,?,?,?,?,?,?,?)', [$requestId, $category, $meta['name'], $meta['mime'], $meta['size'], $meta['sha'], $actor['id'], $actor['name'], ar_bin($meta['bytes'])])['Id'];
}

/* ----------------------------------------------------------------- writes */

/**
 * Every write: one transaction, one module-wide lock (small office — keeps budget checks exact),
 * and a command id so a double-click or a retried request never saves twice.
 */
function ar_write(array $actor, string $command, callable $work): array {
    if (!preg_match('/^[a-f0-9-]{36}$/D', $command)) og_fail('Invalid request identifier. Reload the page.', 400);
    return og_tx(function () use ($actor, $command, $work) {
        $lock = og_one("SET NOCOUNT ON; DECLARE @r int; EXEC @r=sys.sp_getapplock @Resource=N'OGAR_WRITE',@LockMode='Exclusive',@LockOwner='Transaction',@LockTimeout=10000; SELECT @r AS code;");
        if (!$lock || (int)$lock['code'] < 0) og_fail('Another update is being saved. Please try again.', 409);
        $prior = og_one('SELECT ActorId,ResultJson FROM dbo.OGAR_Commands WHERE CommandId=?', [$command]);
        if ($prior) {
            if ($prior['ActorId'] !== $actor['id']) og_fail('Request conflict. Reload the page.', 409);
            return json_decode($prior['ResultJson'], true);
        }
        $result = $work();
        og_exec('INSERT dbo.OGAR_Commands(CommandId,ActorId,ResultJson) VALUES(?,?,?)', [$command, $actor['id'], og_json($result)]);
        return $result;
    });
}

/** Shared validation for create/update. */
function ar_request_fields(array $d): array {
    $type = ar_choice($d, 'assistanceType', ['financial','in_kind'], 'assistance type');
    $channel = ar_choice($d, 'channel', ['walk_in','email'], 'way the letter was received');
    $email = ar_text($d, 'senderEmail', 254, false, 'sender email');
    if ($channel === 'email' && !filter_var($email, FILTER_VALIDATE_EMAIL)) og_fail('Enter the sender\'s email address.', 422);
    if ($channel === 'walk_in') $email = '';
    $fields = [
        'Applicant' => ar_text($d, 'applicant', 160, true, 'requesting person or organization'),
        'Municipality' => ar_choice($d, 'municipality', AR_MUNICIPALITIES, 'municipality'),
        'BeneficiaryType' => ar_choice($d, 'beneficiaryType', AR_BENEFICIARY_TYPES, 'beneficiary category'),
        'AssistanceType' => $type,
        'Channel' => $channel,
        'SenderEmail' => $email,
        'ContactName' => ar_text($d, 'contactName', 160, false, 'contact person'),
        'ContactNo' => ar_text($d, 'contactNo', 40, false, 'contact number'),
        'Purpose' => ar_text($d, 'purpose', 2000, true, 'purpose'),
        'RequestedCents' => ar_money($d['requested'] ?? '0'),
        'EventDate' => ar_date($d['eventDate'] ?? null, false, 'event date'),
        'ExternalTrackingNo' => ar_text($d, 'trackingNo', 60, false, 'tracking number'),
        // In-kind: the payee (the supplier) is always left blank on the request and on the forms; it is written in by hand later.
        'Payee' => $type === 'in_kind' ? '' : ar_text($d, 'payee', 160, false, 'payee / recipient'),
        'ParticularsText' => ar_text($d, 'particulars', 1000, false, 'particulars'),
    ];
    $fields['ApplicantKey'] = ar_applicant_key($fields['Applicant']);
    $items = [];
    if ($type === 'in_kind') {
        $raw = $d['items'] ?? [];
        if (!is_array($raw) || count($raw) < 1 || count($raw) > 50) og_fail('List 1 to 50 requested items.', 422);
        foreach ($raw as $i => $it) {
            if (!is_array($it)) og_fail('Check the requested items.', 422);
            $qty = filter_var($it['qty'] ?? null, FILTER_VALIDATE_INT);
            if (!$qty || $qty < 1 || $qty > 1000000) og_fail('Enter a whole-number quantity for item '.($i + 1).'.', 422);
            $items[] = ['Description'=>ar_text($it, 'description', 300, true, 'item '.($i + 1).' description'),
                'Unit'=>ar_text($it, 'unit', 40, true, 'item '.($i + 1).' unit'), 'Qty'=>$qty,
                'UnitCostCents'=>ar_money(($it['unitCost'] ?? '') === '' ? '0' : $it['unitCost'])];
        }
    }
    return [$fields, $items];
}
/** A tracking number (typed by staff for now) may be used by only one request. */
function ar_check_tracking(string $no, int $excludeId = 0): void {
    if ($no === '') return;
    $other = og_one("SELECT TOP (1) ReferenceNo FROM dbo.OGAR_Requests WHERE ExternalTrackingNo=? AND Id<>?", [$no, $excludeId]);
    if ($other) og_fail('Tracking no. '.$no.' is already used on '.$other['ReferenceNo'].'. Check the number and try again.', 409);
}
function ar_set_tracking(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    $no = ar_text($d, 'trackingNo', 60, false, 'tracking number');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $no) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        ar_check_version($r, $d);
        if ($no === $r['ExternalTrackingNo']) return ['id'=>(int)$r['Id']];
        ar_check_tracking($no, (int)$r['Id']);
        og_exec('UPDATE dbo.OGAR_Requests SET ExternalTrackingNo=? WHERE Id=?', [$no, (int)$r['Id']]);
        ar_touch((int)$r['Id']);
        ar_audit($actor, (int)$r['Id'], 'tracking_set', $no === '' ? 'Removed the tracking no. of '.$r['ReferenceNo']
            : ($r['ExternalTrackingNo'] === '' ? 'Set tracking no. '.$no.' for '.$r['ReferenceNo'] : 'Changed the tracking no. of '.$r['ReferenceNo'].' from '.$r['ExternalTrackingNo'].' to '.$no));
        return ['id'=>(int)$r['Id']];
    });
}
function ar_save_items(int $id, array $items): void {
    og_exec('DELETE FROM dbo.OGAR_Items WHERE RequestId=?', [$id]);
    foreach ($items as $it) og_exec('INSERT dbo.OGAR_Items(RequestId,Description,Unit,Qty,UnitCostCents) VALUES(?,?,?,?,?)', [$id, $it['Description'], $it['Unit'], $it['Qty'], $it['UnitCostCents']]);
}

function ar_create(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    [$f, $items] = ar_request_fields($d);
    $received = ar_local_datetime_to_utc($d['receivedAt'] ?? '', 'date and time received');
    if (strtotime($received.' UTC') > time() + 300) og_fail('The date received cannot be in the future.', 422);
    $year = (int)(new DateTimeImmutable($received, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y');
    $submitNow = !empty($d['submitNow']);
    $uploadId = (string)($d['uploadId'] ?? '');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $f, $items, $received, $year, $submitNow, $uploadId) {
            ar_check_tracking($f['ExternalTrackingNo']);
            $meta = $uploadId !== '' ? ar_take_upload($actor, $uploadId) : null;   // the scanned letter is optional
            $ref = ar_next_reference($year);
            $cols = array_keys($f);
            $row = og_one('INSERT dbo.OGAR_Requests(ReferenceNo,FiscalYear,ReceivedAt,CreatedBy,CreatedByName,Status,SubmittedAt,'.implode(',', $cols).')
                OUTPUT INSERTED.Id VALUES(?,?,?,?,?,?,'.($submitNow ? 'SYSUTCDATETIME()' : 'NULL').','.implode(',', array_fill(0, count($cols), '?')).')',
                array_merge([$ref, $year, $received, $actor['id'], $actor['name'], $submitNow ? 'for_approval' : 'received'], array_values($f)));
            $id = (int)$row['Id'];
            ar_save_items($id, $items);
            if ($meta) ar_insert_attachment($actor, $id, 'letter', $meta);
            ar_audit($actor, $id, 'received', 'Received '.$ref.' from '.$f['Applicant'].', '.$f['Municipality'].' ('.ar_peso($f['RequestedCents']).' requested)', ['request'=>$f, 'items'=>$items]);
            if ($submitNow) ar_audit($actor, $id, 'submitted', 'Submitted '.$ref.' for approval');
            return ['id'=>$id, 'reference'=>$ref];
    });
}

function ar_update(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    [$f, $items] = ar_request_fields($d);
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $f, $items) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        ar_check_version($r, $d); ar_stage($r, ['received','returned','for_approval']);
        ar_check_tracking($f['ExternalTrackingNo'], (int)$r['Id']);
        $set = implode(',', array_map(fn($c) => $c.'=?', array_keys($f)));
        og_exec('UPDATE dbo.OGAR_Requests SET '.$set.' WHERE Id=?', array_merge(array_values($f), [(int)$r['Id']]));
        ar_save_items((int)$r['Id'], $items);
        ar_touch((int)$r['Id']);
        ar_audit($actor, (int)$r['Id'], 'updated', 'Corrected the details of '.$r['ReferenceNo'], ['before'=>$r, 'after'=>$f, 'items'=>$items]);
        return ['id'=>(int)$r['Id']];
    });
}

function ar_upload(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'approver');
    $category = ar_choice($d, 'category', ['letter','support','signed_copy','other'], 'document category');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $category) {
            $r = ar_request((int)($d['id'] ?? 0), true);
            ar_stage($r, array_merge(AR_OPEN, ['completed']));
            $meta = ar_take_upload($actor, (string)($d['uploadId'] ?? ''));
            $aid = ar_insert_attachment($actor, (int)$r['Id'], $category, $meta);
            ar_touch((int)$r['Id']);
            ar_audit($actor, (int)$r['Id'], 'uploaded', 'Added a file to '.$r['ReferenceNo'].': '.$meta['name']);
            return ['id'=>(int)$r['Id'], 'attachment'=>$aid];
    });
}

/** submit / approve / return / decline / cancel / complete */
/** Phone notifications for a Donations step (generic words only; see app/notify.php). */
function ar_notify(string $action, array $r, array $actor): void {
    $id = (int)$r['Id']; $me = ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null;
    $creator = ctype_digit((string)($r['CreatedBy'] ?? '')) ? [(int)$r['CreatedBy']] : [];
    if ($action === 'submit') notify_event('ar_for_approval', [['OGAR', ['approver']]], $id, 'ar/'.$id, $me);
    elseif ($action === 'return') notify_event('ar_returned', [['OGAR', ['staff']], ['users', $creator]], $id, 'ar/'.$id, $me);
    elseif ($action === 'approve' || $action === 'decline') notify_event('ar_decided', [['OGAR', ['staff']]], $id, 'ar/'.$id, $me);
}
function ar_transition(array $actor, array $roles, string $action, array $d): array {
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $roles, $action, $d) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        ar_check_version($r, $d);
        $id = (int)$r['Id']; $ref = $r['ReferenceNo'];
        switch ($action) {
            case 'submit':
                ar_require($roles, 'staff'); ar_stage($r, ['received','returned']);
                og_exec("UPDATE dbo.OGAR_Requests SET SubmittedAt=SYSUTCDATETIME() WHERE Id=?", [$id]);
                ar_touch($id, 'for_approval', true);
                ar_audit($actor, $id, 'submitted', 'Submitted '.$ref.' for approval');
                break;
            case 'approve':
                ar_require($roles, 'approver'); ar_stage($r, ['for_approval']);
                $amount = ar_money($d['amount'] ?? '', true);
                $onBehalf = !empty($d['onBehalf']);
                $basis = $onBehalf ? ar_choice($d, 'basis', array_keys(AR_DECISION_BASIS), 'way the Governor gave the instruction') : '';
                $note = ar_text($d, 'note', 2000, false, 'note');
                og_exec('UPDATE dbo.OGAR_Requests SET ApprovedCents=?,DecidedAt=SYSUTCDATETIME(),DecidedBy=?,DecidedByName=?,DecisionOnBehalf=?,DecisionBasis=?,DecisionNote=? WHERE Id=?',
                    [$amount, $actor['id'], $actor['name'], $onBehalf ? 1 : 0, $basis, $note, $id]);
                ar_touch($id, 'approved', true);
                ar_audit($actor, $id, 'approved', 'Approved '.ar_peso($amount).' for '.$r['Applicant'].' ('.$ref.')'
                    .($onBehalf ? ' for the Governor, via '.mb_strtolower(AR_DECISION_BASIS[$basis]) : ''), ['requested'=>(int)$r['RequestedCents'], 'approved'=>$amount, 'on_behalf'=>$onBehalf, 'basis'=>$basis, 'note'=>$note]);
                break;
            case 'return': case 'decline':
                ar_require($roles, 'approver'); ar_stage($r, ['for_approval']);
                $note = ar_text($d, 'note', 2000, true, $action === 'return' ? 'what needs to be corrected' : 'reason');
                $onBehalf = !empty($d['onBehalf']);
                og_exec('UPDATE dbo.OGAR_Requests SET DecidedAt=SYSUTCDATETIME(),DecidedBy=?,DecidedByName=?,DecisionOnBehalf=?,DecisionNote=? WHERE Id=?',
                    [$actor['id'], $actor['name'], $onBehalf ? 1 : 0, $note, $id]);
                ar_touch($id, $action === 'return' ? 'returned' : 'declined', true);
                ar_audit($actor, $id, $action === 'return' ? 'returned' : 'declined', ($action === 'return' ? 'Returned ' : 'Declined ').$ref.' — '.mb_substr($note, 0, 200));
                break;
            case 'cancel':
                ar_require($roles, 'staff', 'approver'); ar_stage($r, AR_OPEN);
                $reason = ar_text($d, 'reason', 1000, true, 'reason for cancelling');
                if (ar_issued_total(ar_vouchers($id)) > 0) og_fail('This request has issued vouchers. Cancel the vouchers first so the amounts return to the budget.', 409);
                og_exec('UPDATE dbo.OGAR_Requests SET ClosingNote=? WHERE Id=?', [$reason, $id]);
                ar_touch($id, 'cancelled', true);
                ar_audit($actor, $id, 'cancelled', 'Cancelled '.$ref.' — '.mb_substr($reason, 0, 200));
                break;
            case 'complete':
                ar_require($roles, 'staff'); ar_stage($r, ['processing','approved']);
                $vouchers = array_filter(ar_vouchers($id), fn($v) => $v['Status'] === 'issued');
                if (!$vouchers) og_fail('No voucher has been issued. Cancel the request instead if it will not push through.', 409);
                if (array_filter($vouchers, fn($v) => empty($v['ReleasedOn']))) og_fail('Mark all issued vouchers as released (or cancel them) before closing.', 409);
                $note = ar_text($d, 'note', 1000, true, 'closing note');
                og_exec('UPDATE dbo.OGAR_Requests SET ClosingNote=? WHERE Id=?', [$note, $id]);
                ar_touch($id, 'completed', true);
                ar_audit($actor, $id, 'completed', 'Closed '.$ref.' — '.mb_substr($note, 0, 200));
                break;
            default: og_fail('Unknown action.', 400);
        }
        ar_notify($action, $r, $actor);
        return ['id'=>$id];
    });
}

function ar_issue_voucher(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    $amount = ar_money($d['amount'] ?? '', true);
    $issuedOn = ar_date($d['issuedOn'] ?? null, true, 'date issued');
    if ($issuedOn > ar_manila_today()->format('Y-m-d')) og_fail('The date issued cannot be in the future.', 422);
    $payee = ar_text($d, 'payee', 160, false, 'payee');
    $number = ar_text($d, 'voucherNo', 60, false, 'voucher number');
    $notes = ar_text($d, 'notes', 500, false, 'notes');
    $year = (int)substr($issuedOn, 0, 4);
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $amount, $issuedOn, $payee, $number, $notes, $year) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        if ($r['AssistanceType'] === 'in_kind') $payee = '';                 // in-kind: payee stays blank
        elseif ($payee === '') og_fail('Enter the payee.', 422);
        ar_check_version($r, $d); ar_stage($r, ['approved','processing']);
        $budget = ar_budget($year);
        ar_check_voucher($amount, (int)$r['ApprovedCents'], ar_issued_total(ar_vouchers((int)$r['Id'])), $budget ? (int)$budget['RemainingCents'] : null);
        $vid = (int)og_one('INSERT dbo.OGAR_Vouchers(RequestId,FiscalYear,VoucherNo,AmountCents,Payee,IssuedOn,IssuedBy,IssuedByName,Notes) OUTPUT INSERTED.Id VALUES(?,?,?,?,?,?,?,?,?)',
            [(int)$r['Id'], $year, $number, $amount, $payee, $issuedOn, $actor['id'], $actor['name'], $notes])['Id'];
        ar_touch((int)$r['Id']); ar_sync_status((int)$r['Id']);
        ar_audit($actor, (int)$r['Id'], 'voucher_issued', 'Issued a '.ar_peso($amount).' voucher'.($number ? ' (DV '.$number.')' : '').' for '.$r['ReferenceNo'].' — deducted from the '.$year.' budget',
            ['voucher'=>$vid, 'amount'=>$amount, 'payee'=>$payee, 'issued_on'=>$issuedOn]);
        return ['id'=>(int)$r['Id'], 'voucher'=>$vid];
    });
}

function ar_voucher(int $id): array {
    $v = og_one('SELECT v.*,r.ReferenceNo FROM dbo.OGAR_Vouchers v WITH(UPDLOCK,HOLDLOCK) JOIN dbo.OGAR_Requests r ON r.Id=v.RequestId WHERE v.Id=?', [$id]);
    if (!$v) og_fail('Voucher not found.', 404);
    return $v;
}

function ar_update_voucher(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    $number = ar_text($d, 'voucherNo', 60, false, 'voucher number');
    $notes = ar_text($d, 'notes', 500, false, 'notes');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $number, $notes) {
        $v = ar_voucher((int)($d['voucherId'] ?? 0));
        if ($v['Status'] !== 'issued') og_fail('A cancelled voucher cannot be edited.', 409);
        og_exec('UPDATE dbo.OGAR_Vouchers SET VoucherNo=?,Notes=? WHERE Id=?', [$number, $notes, (int)$v['Id']]);
        ar_touch((int)$v['RequestId']);
        ar_audit($actor, (int)$v['RequestId'], 'voucher_updated', 'Updated voucher details for '.$v['ReferenceNo'].($number ? ' (DV '.$number.')' : ''), ['before'=>$v, 'voucherNo'=>$number, 'notes'=>$notes]);
        return ['id'=>(int)$v['RequestId']];
    });
}

function ar_cancel_voucher(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    $reason = ar_text($d, 'reason', 500, true, 'reason');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $reason) {
        $v = ar_voucher((int)($d['voucherId'] ?? 0));
        if ($v['Status'] !== 'issued') og_fail('This voucher is already cancelled.', 409);
        if (!empty($v['ReleasedOn'])) og_fail('This voucher is marked released. Undo the release first if it was marked by mistake.', 409);
        og_exec("UPDATE dbo.OGAR_Vouchers SET Status='cancelled',CancelledAt=SYSUTCDATETIME(),CancelledBy=?,CancelReason=? WHERE Id=?", [$actor['id'], $reason, (int)$v['Id']]);
        ar_touch((int)$v['RequestId']); ar_sync_status((int)$v['RequestId']);
        ar_audit($actor, (int)$v['RequestId'], 'voucher_cancelled', 'Cancelled a '.ar_peso((int)$v['AmountCents']).' voucher for '.$v['ReferenceNo'].' — amount returned to the '.$v['FiscalYear'].' budget', ['voucher'=>(int)$v['Id'], 'reason'=>$reason]);
        return ['id'=>(int)$v['RequestId']];
    });
}

function ar_mark_released(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff');
    $ids = $d['voucherIds'] ?? [];
    if (!is_array($ids) || count($ids) < 1 || count($ids) > 300) og_fail('Select the vouchers to mark as released.', 422);
    $ids = array_values(array_unique(array_map(fn($x) => og_id($x), $ids)));
    $on = ar_date($d['releasedOn'] ?? null, true, 'release date');
    if ($on > ar_manila_today()->format('Y-m-d')) og_fail('The release date cannot be in the future.', 422);
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $ids, $on) {
        $touched = [];
        foreach ($ids as $vid) {
            $v = ar_voucher($vid);
            if ($v['Status'] !== 'issued' || !empty($v['ReleasedOn'])) og_fail('Voucher for '.$v['ReferenceNo'].' is cancelled or already released. Refresh the list.', 409);
            if ($on < $v['IssuedOn']) og_fail('The release date for '.$v['ReferenceNo'].' is earlier than the date the voucher was issued.', 422);
            og_exec('UPDATE dbo.OGAR_Vouchers SET ReleasedOn=?,ReleasedBy=? WHERE Id=?', [$on, $actor['id'], $vid]);
            $touched[(int)$v['RequestId']][] = $v;
        }
        foreach ($touched as $rid => $vs) {
            ar_touch($rid); ar_sync_status($rid);
            $sum = array_sum(array_map(fn($v) => (int)$v['AmountCents'], $vs));
            ar_audit($actor, $rid, 'released', 'Marked '.ar_peso($sum).' as released to the beneficiary for '.$vs[0]['ReferenceNo'].' (Treasurer\'s list, '.$on.')', ['vouchers'=>array_column($vs, 'Id'), 'released_on'=>$on]);
        }
        return ['count'=>count($ids)];
    });
}

/**
 * Corrects a release mark made by mistake (e.g. "Mark released" clicked on the wrong voucher): the voucher goes back to
 * "Issued · not released". JO staff and Super Admins (Oct 2026). One voucher (voucherId) or several from the Budget list
 * (voucherIds, at most 300). The budget does not change — it went down when the voucher was issued. A completed request
 * reopens to Processing. Each correction is in the request's history with the reason and who made it.
 */
function ar_unrelease(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'admin');
    $reason = ar_text($d, 'reason', 500, true, 'reason');
    $ids = $d['voucherIds'] ?? [$d['voucherId'] ?? 0];
    if (!is_array($ids) || count($ids) < 1 || count($ids) > 300) og_fail('Select the vouchers to correct.', 422);
    $ids = array_values(array_unique(array_map(fn($x) => og_id($x), $ids)));
    $by = ar_can($roles, 'staff') ? '' : ' (Super Admin correction)';
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $ids, $reason, $by) {
        $first = 0;
        foreach ($ids as $vid) {
            $v = ar_voucher($vid);
            if (empty($v['ReleasedOn'])) og_fail('The voucher for '.$v['ReferenceNo'].' is not marked as released. Refresh the list.', 409);
            $r = ar_request((int)$v['RequestId'], true);
            if ($r['Status'] === 'completed' && $r['ClosingNote'] !== '') og_exec("UPDATE dbo.OGAR_Requests SET ClosingNote=N'' WHERE Id=?", [(int)$r['Id']]);
            if ($r['Status'] === 'completed') og_exec("UPDATE dbo.OGAR_Requests SET Status='processing' WHERE Id=?", [(int)$r['Id']]);
            // Undoing an automatic (DMTS) release also stops OG from marking this voucher again automatically.
            og_exec('UPDATE dbo.OGAR_Vouchers SET ReleasedOn=NULL,ReleasedBy=NULL WHERE Id=?', [(int)$v['Id']]);
            if (($v['ReleasedBy'] ?? '') === 'dmts') og_exec('UPDATE dbo.OGAR_Requests SET DmtsNoAuto=1 WHERE Id=?', [(int)$v['RequestId']]);
            ar_touch((int)$v['RequestId']); ar_sync_status((int)$v['RequestId']);
            ar_audit($actor, (int)$v['RequestId'], 'release_undone', 'Undid the release mark of '.substr((string)$v['ReleasedOn'], 0, 10).' on a '.ar_peso((int)$v['AmountCents']).' voucher for '.$v['ReferenceNo'].$by.' — '.mb_substr($reason, 0, 200),
                ['voucher'=>(int)$v['Id'], 'was_released_on'=>substr((string)$v['ReleasedOn'], 0, 10), 'was_released_by'=>$v['ReleasedBy'], 'reason'=>$reason]);
            $first = $first ?: (int)$v['RequestId'];
        }
        notify_event('ar_release_corrected', [['OGAR', ['staff']], ['super_admin']], $first, 'ar/'.$first, ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null, null, count($ids));
        return ['id'=>$first, 'count'=>count($ids)];
    });
}
/** Corrects the date of a release mark (wrong day picked). JO staff and Super Admins. */
function ar_release_date(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'admin');
    $reason = ar_text($d, 'reason', 500, true, 'reason');
    $on = ar_date($d['releasedOn'] ?? null, true, 'release date');
    if ($on > ar_manila_today()->format('Y-m-d')) og_fail('The release date cannot be in the future.', 422);
    $by = ar_can($roles, 'staff') ? '' : ' (Super Admin correction)';
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $on, $reason, $by) {
        $v = ar_voucher((int)($d['voucherId'] ?? 0));
        if ($v['Status'] !== 'issued' || empty($v['ReleasedOn'])) og_fail('This voucher is not marked as released.', 409);
        if ($on < substr((string)$v['IssuedOn'], 0, 10)) og_fail('The release date cannot be earlier than the date the voucher was issued ('.substr((string)$v['IssuedOn'], 0, 10).').', 422);
        $was = substr((string)$v['ReleasedOn'], 0, 10);
        if ($was === $on) og_fail('That is already the release date.', 422);
        og_exec('UPDATE dbo.OGAR_Vouchers SET ReleasedOn=? WHERE Id=?', [$on, (int)$v['Id']]);
        ar_touch((int)$v['RequestId']);
        ar_audit($actor, (int)$v['RequestId'], 'release_date_corrected', 'Corrected the release date of a '.ar_peso((int)$v['AmountCents']).' voucher for '.$v['ReferenceNo'].' from '.$was.' to '.$on.$by.' — '.mb_substr($reason, 0, 200),
            ['voucher'=>(int)$v['Id'], 'from'=>$was, 'to'=>$on, 'reason'=>$reason]);
        notify_event('ar_release_corrected', [['OGAR', ['staff']], ['super_admin']], (int)$v['RequestId'], 'ar/'.(int)$v['RequestId'], ctype_digit((string)$actor['id']) ? (int)$actor['id'] : null);
        return ['id'=>(int)$v['RequestId']];
    });
}

function ar_budget_save(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'admin');
    $year = filter_var($d['year'] ?? null, FILTER_VALIDATE_INT);
    if (!$year || $year < 2020 || $year > 2200) og_fail('Enter a valid fiscal year.', 422);
    $mode = ar_choice($d, 'mode', ['set','increase','decrease'], 'budget change');
    $amount = ar_money($d['amount'] ?? '', $mode !== 'set');
    $reference = ar_text($d, 'reference', 500, true, 'reference (e.g., appropriation ordinance or memo)');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $year, $mode, $amount, $reference) {
        $b = og_one('SELECT * FROM dbo.OGAR_Budgets WITH(UPDLOCK,HOLDLOCK) WHERE FiscalYear=?', [$year]);
        $pos = ar_budget($year);
        if ($mode === 'set') {
            if ($b) {
                if ($amount + (int)$pos['AdjustmentCents'] < (int)$pos['IssuedCents']) og_fail('The budget cannot be lower than the vouchers already issued ('.ar_peso((int)$pos['IssuedCents']).').', 409);
                og_exec('UPDATE dbo.OGAR_Budgets SET AppropriationCents=?,Reference=? WHERE Id=?', [$amount, $reference, (int)$b['Id']]);
                ar_audit($actor, null, 'budget_changed', 'Changed the '.$year.' budget from '.ar_peso((int)$b['AppropriationCents']).' to '.ar_peso($amount), ['reference'=>$reference]);
            } else {
                og_exec('INSERT dbo.OGAR_Budgets(FiscalYear,AppropriationCents,Reference,CreatedBy,CreatedByName) VALUES(?,?,?,?,?)', [$year, $amount, $reference, $actor['id'], $actor['name']]);
                ar_audit($actor, null, 'budget_set', 'Set the '.$year.' assistance budget at '.ar_peso($amount), ['reference'=>$reference]);
            }
        } else {
            if (!$b) og_fail('Set the '.$year.' budget first.', 409);
            $delta = $mode === 'increase' ? $amount : -$amount;
            if ($delta < 0 && (int)$pos['RemainingCents'] + $delta < 0) og_fail('The decrease is larger than the remaining budget ('.ar_peso((int)$pos['RemainingCents']).').', 409);
            og_exec('INSERT dbo.OGAR_BudgetAdjustments(BudgetId,DeltaCents,Reason,ActorId,ActorName) VALUES(?,?,?,?,?)', [(int)$b['Id'], $delta, $reference, $actor['id'], $actor['name']]);
            ar_audit($actor, null, 'budget_adjusted', ($delta > 0 ? 'Added ' : 'Reduced ').ar_peso(abs($delta)).($delta > 0 ? ' to' : ' from').' the '.$year.' budget — '.mb_substr($reference, 0, 150));
        }
        return ['year'=>$year];
    });
}

function ar_settings_save(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'admin');
    $values = [];
    foreach (AR_SETTINGS as $key) $values[$key] = ar_text($d['settings'] ?? [], $key, 200, false, str_replace('_', ' ', $key));
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $values) {
        foreach ($values as $key => $value) {
            og_exec('UPDATE dbo.OGAR_Settings SET Value=?,UpdatedBy=?,UpdatedAt=SYSUTCDATETIME() WHERE KeyName=?', [$value, $actor['id'], $key]);
            og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.OGAR_Settings WHERE KeyName=?) INSERT dbo.OGAR_Settings(KeyName,Value,UpdatedBy) VALUES(?,?,?)', [$key, $key, $value, $actor['id']]);
        }
        ar_audit($actor, null, 'settings_saved', 'Updated the signatories printed on generated forms');
        return ['ok'=>true];
    });
}

/**
 * Super Admin only: permanently deletes a request and everything under it (items, vouchers, files),
 * whatever its status. Issued vouchers disappear with it, so their amounts return to the budget.
 * The Activity log keeps a record of what was deleted, by whom, and why. Reference numbers are not reused.
 */
function ar_delete(array $actor, array $roles, array $d): array {
    ar_require($roles, 'admin');
    $reason = ar_text($d, 'reason', 500, true, 'reason for deleting');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $reason) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        if (trim((string)($d['confirm'] ?? '')) !== $r['ReferenceNo']) og_fail('Type the reference number '.$r['ReferenceNo'].' exactly to confirm.', 422);
        $id = (int)$r['Id'];
        $vouchers = ar_vouchers($id);
        $issued = ar_issued_total($vouchers);
        $snapshot = ['request'=>$r, 'items'=>og_all('SELECT * FROM dbo.OGAR_Items WHERE RequestId=?', [$id]), 'vouchers'=>$vouchers,
            'files'=>og_all('SELECT Id,Category,OriginalName,MimeType,SizeBytes,Sha256,UploadedByName,CreatedAt FROM dbo.OGAR_Attachments WHERE RequestId=?', [$id]), 'reason'=>$reason];
        og_exec('DELETE FROM dbo.OGAR_Attachments WHERE RequestId=?', [$id]);
        og_exec('DELETE FROM dbo.OGAR_Vouchers WHERE RequestId=?', [$id]);
        og_exec('DELETE FROM dbo.OGAR_Items WHERE RequestId=?', [$id]);
        og_exec('DELETE FROM dbo.OGAR_Requests WHERE Id=?', [$id]);
        ar_audit($actor, null, 'deleted', 'Deleted '.$r['ReferenceNo'].' ('.$r['Applicant'].', '.ar_status_label($r['Status']).')'
            .($issued ? ' — '.ar_peso($issued).' in vouchers returned to the budget' : '').' — '.mb_substr($reason, 0, 200), $snapshot);
        return ['deleted'=>$r['ReferenceNo']];
    });
}

/* ----------------------------------------------------------------- printed-form values and edits */
/*
 * What the ObR and DV show, per form: defaults from the request, replaced by anything staff saved for that form.
 * Particulars = fixed opening words (by type, not editable) + the text staff typed.
 */
/** Checked activity numbers (0-based, sorted, unique) — the same shape whether read from storage or from the browser. */
function ar_market_activities(mixed $list): array {
    $out = [];
    foreach (is_array($list) ? $list : [] as $n) if (is_numeric($n) && (int)$n >= 0 && (int)$n < count(AR_MARKET_ACTIVITIES)) $out[(int)$n] = (int)$n;
    ksort($out); return array_values($out);
}
/** One {considered, recommendation} per parameter a–f. */
function ar_market_results(mixed $list, bool $strict = false): array {
    $out = [];
    foreach (array_keys(AR_MARKET_PARAMS) as $i) {
        $row = is_array($list) && is_array($list[$i] ?? null) ? $list[$i] : [];
        $c = trim((string)($row['considered'] ?? ''));
        if (!in_array($c, AR_MARKET_CONSIDERED, true)) { if ($strict) og_fail('Choose Yes, No or Not Applicable for '.AR_MARKET_PARAMS[$i][1].'.', 422); $c = ''; }
        $rec = trim(preg_replace('/[^\P{C}\n]+/u', '', (string)($row['recommendation'] ?? '')));
        if (mb_strlen($rec) > 600) og_fail('Keep the recommendation for '.AR_MARKET_PARAMS[$i][1].' within 600 characters.', 422);
        $out[] = ['considered'=>$c, 'recommendation'=>$rec];
    }
    return $out;
}
/** mm/yyyy of a date or UTC date-time (Manila time), '' if empty. */
function ar_month_label(?string $value): string {
    if (!$value) return '';
    $d = strlen($value) > 10 ? (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila')) : new DateTimeImmutable($value);
    return $d->format('m/Y');
}
function ar_form_values(array $r, ?array $voucher = null, ?array $settings = null): array {
    $s = $settings ?? ar_settings();
    $over = json_decode((string)($r['FormOverrides'] ?? ''), true) ?: [];
    $address = $r['Municipality'].($r['Municipality'] === 'Outside Romblon' ? '' : ', Romblon');
    $inKind = $r['AssistanceType'] === 'in_kind';
    $payee = $inKind ? '' : ($voucher ? $voucher['Payee'] : ((($r['Payee'] ?? '') !== '') ? $r['Payee'] : $r['Applicant']));
    $text = trim((string)($r['ParticularsText'] ?? '')) !== '' ? trim($r['ParticularsText'])
        : ar_auto_particulars($inKind ? '' : (string)($r['Payee'] ?? ''), (string)$r['Applicant'], mb_strimwidth((string)$r['Purpose'], 0, 380, '…'));
    $pick = fn(string $form, string $key, string $default) => (isset($over[$form][$key]) && trim((string)$over[$form][$key]) !== '') ? trim((string)$over[$form][$key]) : $default;
    return [
        'OBR' => ['payee'=>$inKind ? '' : $pick('OBR', 'payee', $payee), 'office'=>$pick('OBR', 'office', $s['responsibility_center']), 'address'=>$pick('OBR', 'address', $address),
                  'prefix'=>ar_particulars_prefix($r['AssistanceType'], 'OBR'), 'particulars'=>$pick('OBR', 'particulars', $text)],
        'DV'  => ['payee'=>$inKind ? '' : $pick('DV', 'payee', $payee), 'address'=>$pick('DV', 'address', $address),
                  'prefix'=>ar_particulars_prefix($r['AssistanceType'], 'DV'), 'particulars'=>$pick('DV', 'particulars', $text)],
        // Market Scoping Checklist: project name = the purpose/event; period = month received to this month; delivery = event month.
        'MARKET' => ['project'=>$pick('MARKET', 'project', mb_strimwidth(preg_replace('/\s+/u', ' ', trim($r['Purpose'])), 0, 500, '…')),
                     'period'=>$pick('MARKET', 'period', ar_month_label($r['ReceivedAt'] ?? null).' to '.ar_manila_today()->format('m/Y')),
                     'delivery'=>$pick('MARKET', 'delivery', !empty($r['EventDate']) ? ar_month_label($r['EventDate']) : ''),
                     // checklist and results (blank until staff fill them in)
                     'activities'=>ar_market_activities($over['MARKET']['activities'] ?? []),
                     'other'=>(string)($over['MARKET']['other'] ?? ''),
                     'results'=>ar_market_results($over['MARKET']['results'] ?? [])],
        'edited' => array_map(fn($f) => array_keys(array_filter($over[$f] ?? [], fn($v) => is_array($v) ? (bool)array_filter($v, fn($x) => is_array($x) ? implode('', $x) !== '' : (bool)$x) : trim((string)$v) !== '')), ['OBR'=>'OBR', 'DV'=>'DV', 'MARKET'=>'MARKET']),
    ];
}

/**
 * Saves edits made on a printed form (before or after printing).
 *  - Staff: ObR payee/office/address/particulars · DV payee/address/particulars · Market Scoping project/period/delivery · PR item no./unit/description.
 *  - Approver only: the amount (the approved amount) · PR quantity and unit cost (and adding/removing priced rows).
 */
function ar_save_form(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'approver');
    $kind = ar_choice($d, 'form', ['OBR','DV','PR','MARKET'], 'form');
    $isStaff = ar_can($roles, 'staff'); $isApprover = ar_can($roles, 'approver');
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $d, $kind, $isStaff, $isApprover) {
        $r = ar_request((int)($d['id'] ?? 0), true);
        ar_check_version($r, $d); ar_stage($r, ['approved','processing','completed']);
        $id = (int)$r['Id']; $changes = [];
        if ($kind !== 'PR') {
            $fields = ['OBR'=>['payee'=>160, 'office'=>160, 'address'=>200, 'particulars'=>1000], 'DV'=>['payee'=>160, 'address'=>200, 'particulars'=>1000],
                       'MARKET'=>['project'=>500, 'period'=>40, 'delivery'=>20]][$kind];
            $over = json_decode((string)($r['FormOverrides'] ?? ''), true) ?: [];
            $before = $over[$kind] ?? [];
            $cur = ar_form_values($r)[$kind];
            foreach ($fields as $f => $max) {
                if (!array_key_exists($f, $d['fields'] ?? [])) continue;
                if ($f === 'payee' && $r['AssistanceType'] === 'in_kind') continue;   // in-kind: payee stays blank
                $val = ar_text($d['fields'], $f, $max, false, $f);
                if ($val === $cur[$f]) continue;                       // unchanged
                if (!$isStaff) og_fail('Only staff can edit the '.$f.' on the form.', 403);
                $over[$kind][$f] = $val; $changes[] = $f;
            }
            if ($kind === 'MARKET') {   // checklist ticks, "other" activity and results a–f (staff)
                $in = $d['fields'] ?? [];
                $next = [];
                if (array_key_exists('activities', $in)) $next['activities'] = ar_market_activities($in['activities']);
                if (array_key_exists('other', $in)) $next['other'] = ar_text($in, 'other', 300, false, 'other activity');
                if (array_key_exists('results', $in)) $next['results'] = ar_market_results($in['results'], true);
                foreach ($next as $f => $val) {
                    if ($val === $cur[$f]) continue;
                    if (!$isStaff) og_fail('Only staff can edit the market scoping '.$f.'.', 403);
                    $over['MARKET'][$f] = $val; $changes[] = $f === 'activities' ? 'checklist' : $f;
                }
            }
            if ($changes) og_exec('UPDATE dbo.OGAR_Requests SET FormOverrides=? WHERE Id=?', [og_json($over), $id]);
            if (array_key_exists('amount', $d) && $d['amount'] !== '' && $d['amount'] !== null) {
                $amount = ar_money($d['amount'], true);
                if ($amount !== (int)$r['ApprovedCents']) {
                    if (!$isApprover) og_fail('Only the approver can change the amount.', 403);
                    $issued = ar_issued_total(ar_vouchers($id));
                    if ($amount < $issued) og_fail('The amount cannot be lower than the vouchers already issued ('.ar_peso($issued).'). Cancel a voucher first.', 409);
                    og_exec('UPDATE dbo.OGAR_Requests SET ApprovedCents=? WHERE Id=?', [$amount, $id]);
                    ar_sync_status($id);   // e.g. a completed request whose amount was raised goes back to Processing
                    ar_audit($actor, $id, 'amount_corrected', 'Corrected the approved amount of '.$r['ReferenceNo'].' from '.ar_peso((int)$r['ApprovedCents']).' to '.ar_peso($amount).' ('.$kind.')',
                        ['from'=>(int)$r['ApprovedCents'], 'to'=>$amount, 'form'=>$kind]);
                    $changes[] = 'amount';
                }
            }
            if ($changes && $changes !== ['amount']) ar_audit($actor, $id, 'form_edited', 'Edited the '.['OBR'=>'Obligation Request', 'DV'=>'Disbursement Voucher', 'MARKET'=>'Market Scoping Checklist'][$kind].' of '.$r['ReferenceNo'].' ('.implode(', ', array_diff($changes, ['amount'])).')', ['before'=>$before, 'after'=>$over[$kind] ?? []]);
        } else {
            $rows = $d['items'] ?? null;
            if (!is_array($rows) || count($rows) < 1 || count($rows) > 50) og_fail('Keep 1 to 50 rows on the Purchase Request.', 422);
            $existing = []; foreach (og_all('SELECT * FROM dbo.OGAR_Items WHERE RequestId=?', [$id]) as $it) $existing[(int)$it['Id']] = $it;
            $kept = [];
            foreach ($rows as $n => $row) {
                if (!is_array($row)) og_fail('Check the Purchase Request rows.', 422);
                $label = 'row '.($n + 1);
                $itemNo = ar_text($row, 'itemNo', 20, false, $label.' item no.');
                $unit = ar_text($row, 'unit', 40, true, $label.' unit');
                $desc = ar_text($row, 'description', 300, true, $label.' description');
                $qty = filter_var($row['qty'] ?? null, FILTER_VALIDATE_INT);
                $cost = ($row['unitCost'] ?? '') === '' || $row['unitCost'] === null ? 0 : ar_money($row['unitCost']);
                $rid = (int)($row['id'] ?? 0);
                if ($rid && isset($existing[$rid])) {
                    $old = $existing[$rid]; $kept[$rid] = true;
                    $textChanged = $itemNo !== $old['ItemNo'] || $unit !== $old['Unit'] || $desc !== $old['Description'];
                    $priceChanged = ($qty !== false && $qty !== null && $qty !== (int)$old['Qty']) || $cost !== (int)$old['UnitCostCents'];
                    if ($textChanged && !$isStaff) og_fail('Only staff can edit the item no., unit or description.', 403);
                    if ($priceChanged && !$isApprover) og_fail('Only the approver can change the quantity or unit cost.', 403);
                    if ($priceChanged && (!$qty || $qty < 1 || $qty > 1000000)) og_fail('Enter a whole-number quantity for '.$label.'.', 422);
                    if ($textChanged || $priceChanged) {
                        og_exec('UPDATE dbo.OGAR_Items SET ItemNo=?,Unit=?,Description=?,Qty=?,UnitCostCents=? WHERE Id=?', [$itemNo, $unit, $desc, $priceChanged ? $qty : (int)$old['Qty'], $priceChanged ? $cost : (int)$old['UnitCostCents'], $rid]);
                        $changes[] = $label;
                    }
                } else {
                    // New row: staff may add the words; quantity and cost are the approver's (staff rows start at 1 × ₱0).
                    if (!$isStaff && !$isApprover) og_fail('Your role cannot add rows.', 403);
                    $q = $isApprover && $qty && $qty >= 1 && $qty <= 1000000 ? $qty : 1;
                    $c = $isApprover ? $cost : (!$existing && count($rows) === 1 ? (int)$r['ApprovedCents'] : 0);
                    og_exec('INSERT dbo.OGAR_Items(RequestId,ItemNo,Description,Unit,Qty,UnitCostCents) VALUES(?,?,?,?,?,?)', [$id, $itemNo, $desc, $unit, $q, $c]);
                    $changes[] = $label.' added';
                }
            }
            foreach ($existing as $eid => $old) {
                if (isset($kept[$eid])) continue;
                if (!$isApprover) og_fail('Only the approver can remove a priced row from the Purchase Request.', 403);
                og_exec('DELETE FROM dbo.OGAR_Items WHERE Id=?', [$eid]); $changes[] = 'row removed';
            }
            if ($changes) ar_audit($actor, $id, 'form_edited', 'Edited the Purchase Request of '.$r['ReferenceNo'].' ('.count($changes).' change'.(count($changes) === 1 ? '' : 's').')');
        }
        if ($changes) ar_touch($id);
        return ['id'=>$id, 'changed'=>count($changes)];
    });
}

/* ----------------------------------------------------------------- import (existing records) */
/*
 * Rows come from the browser, which reads the .xlsx/.csv (sheet "Import" of the converted file).
 * Each row is checked with the same rules as the forms. Good rows are saved; bad rows are returned with the reason.
 * A fingerprint of each row (ImportRef) makes a second import of the same file skip what is already in.
 * Completed rows with an approved amount get one voucher marked released on the date received,
 * so the budget of that year shows the money already spent.
 */
/** Saves one prepared import row (called inside the batch transaction). */
function ar_import_row(array $actor, array $p, string $file, array &$results): void {
        if ($dup = og_one('SELECT ReferenceNo FROM dbo.OGAR_Requests WHERE ImportRef=?', [$p['ref']])) { $results[] = ['row'=>$p['src'], 'result'=>'skipped', 'message'=>'Already imported as '.$dup['ReferenceNo'].'.']; return; }
        $year = (int)substr($p['date'], 0, 4);
        $voucher = $p['status'] === 'completed' && $p['approved'] > 0;
        if ($voucher) {
            $b = ar_budget($year);
            if (!$b) { $results[] = ['row'=>$p['src'], 'result'=>'error', 'message'=>'Completed with an approved amount, but no '.$year.' budget is entered yet. Enter the '.$year.' budget first, then import again.']; return; }
            if ((int)$b['RemainingCents'] < $p['approved']) { $results[] = ['row'=>$p['src'], 'result'=>'error', 'message'=>'Not enough '.$year.' budget left for '.ar_peso($p['approved']).'.']; return; }
        }
        $received = ar_local_datetime_to_utc($p['date'].'T08:00');
        $decided = in_array($p['status'], ['approved','completed','declined','returned'], true);
        $refNo = ar_next_reference($year);
        $id = (int)og_one('INSERT dbo.OGAR_Requests(ReferenceNo,FiscalYear,Applicant,ApplicantKey,Municipality,BeneficiaryType,AssistanceType,Channel,ContactName,ContactNo,Purpose,
            RequestedCents,ApprovedCents,Status,ReceivedAt,SubmittedAt,DecidedAt,DecidedByName,DecisionNote,CreatedBy,CreatedByName,ImportRef,Payee)
            OUTPUT INSERTED.Id VALUES(?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)', [
            $refNo, $year, $p['party'], ar_applicant_key($p['party']), $p['town'], $p['cat'], $p['type'], $p['channel'], $p['contactName'], $p['contactNo'], $p['purpose'],
            $p['requested'], $p['approved'], $p['status'], $received, $p['status'] === 'received' ? null : $received, $decided ? $received : null,
            $decided ? 'Recorded before OG' : null, $decided ? 'Imported from the office request log.' : '', $actor['id'], $actor['name'].' (import)', $p['ref'], $p['type'] === 'in_kind' ? '' : $p['payee']])['Id'];
        if ($voucher) {
            og_exec('INSERT dbo.OGAR_Vouchers(RequestId,FiscalYear,VoucherNo,AmountCents,Payee,IssuedOn,IssuedBy,IssuedByName,ReleasedOn,ReleasedBy,Notes) VALUES(?,?,?,?,?,?,?,?,?,?,?)',
                [$id, $year, '', $p['approved'], $p['type'] === 'in_kind' ? '' : $p['party'], $p['date'], $actor['id'], $actor['name'], $p['date'], $actor['id'], 'Imported: released before OG (no DV no. recorded).']);
        }
        ar_audit($actor, $id, 'imported', 'Imported '.$refNo.' from '.$file.' (row '.$p['src'].')'.($voucher ? ' — '.ar_peso($p['approved']).' released, deducted from the '.$year.' budget' : ''));
        $results[] = ['row'=>$p['src'], 'result'=>'imported', 'message'=>$refNo.($p['note'] ? ' — '.$p['note'] : ''), 'reference'=>$refNo];
}

function ar_import_batch(array $actor, array $roles, array $d): array {
    ar_require($roles, 'staff', 'admin');
    if (og_one("SELECT COL_LENGTH(N'dbo.OGAR_Requests', N'ImportRef') AS n")['n'] === null) {
        og_fail('The database is not ready for importing yet: run database/002_og_assistance.sql again in SQL Server Management Studio (it adds the ImportRef column), then import the file again.', 409);
    }
    $rows = $d['rows'] ?? null;
    if (!is_array($rows) || count($rows) < 1 || count($rows) > 60) og_fail('Send 1 to 60 rows at a time.', 400);
    $file = mb_substr(ar_text($d, 'fileName', 200, false, 'file name'), 0, 200) ?: 'spreadsheet';
    $labels = array_flip(AR_STATUS_LABELS);
    $prepared = []; $results = [];
    foreach ($rows as $n => $row) {
        $src = is_array($row) ? (string)($row['sourceRow'] ?? ($n + 1)) : (string)($n + 1);
        try {
            if (!is_array($row)) og_fail('Unreadable row.');
            $date = ar_date($row['date'] ?? null, true, 'date received');
            if ($date > ar_manila_today()->format('Y-m-d')) og_fail('Date received is in the future.');
            $status = $labels[trim((string)($row['status'] ?? ''))] ?? null;
            if (!$status || $status === 'processing') og_fail('Status must be one of: Received, For approval, Returned, Approved, Completed, Declined, Cancelled.');
            $channel = strtolower(trim((string)($row['channel'] ?? ''))) === 'email' ? 'email' : 'walk_in';
            $type = strtolower(trim((string)($row['type'] ?? ''))) === 'in-kind' ? 'in_kind' : 'financial';
            $party = ar_text($row, 'party', 160, true, 'requesting party');
            $purposeMain = ar_text($row, 'purpose', 1200, false, 'purpose');
            $extra = array_filter([
                ($t = trim((string)($row['requestedText'] ?? ''))) !== '' ? 'What is requested: '.$t : '',
                ($t = trim((string)($row['remarks'] ?? ''))) !== '' ? 'Original remarks: '.$t : '',
                ($t = trim((string)($row['encodedBy'] ?? ''))) !== '' ? 'Encoded by: '.$t : '',
                ($t = trim((string)($row['notes'] ?? ''))) !== '' ? 'Notes: '.$t : '',
            ]);
            $purpose = mb_substr(trim(($purposeMain !== '' ? $purposeMain : $party).($extra ? "\n\n[Imported from ".$file.', row '.$src."]\n".implode("\n", $extra) : '')), 0, 2000);
            $town = ar_choice($row, 'town', AR_MUNICIPALITIES, 'town (one of the 17 towns, or Outside Romblon)');
            $cat = ar_choice($row, 'category', AR_BENEFICIARY_TYPES, 'beneficiary category');
            $requested = ($row['requested'] ?? '') === '' || $row['requested'] === null ? 0 : ar_money($row['requested']);
            $approved = ($row['approved'] ?? '') === '' || $row['approved'] === null ? 0 : ar_money($row['approved']);
            $note = '';
            if ($status === 'approved' && $approved <= 0) { $status = 'for_approval'; $note = 'No approved amount was recorded, so it was imported as "For approval".'; }
            $ref = sha1(mb_strtolower(implode('|', [$date, $party, $purposeMain, $town, trim((string)($row['contactName'] ?? '')), $requested, $approved])));
            $prepared[] = ['src'=>$src, 'date'=>$date, 'status'=>$status, 'channel'=>$channel, 'type'=>$type, 'party'=>$party, 'purpose'=>$purpose, 'town'=>$town, 'cat'=>$cat,
                'requested'=>$requested, 'approved'=>$approved, 'contactName'=>ar_text($row, 'contactName', 160, false, 'contact person'),
                'contactNo'=>mb_substr(trim((string)($row['contactNo'] ?? '')), 0, 40), 'ref'=>$ref, 'note'=>$note,
                'payee'=>ar_text($row, 'payee', 160, false, 'payee / recipient')];
        } catch (OgError $e) { $results[] = ['row'=>$src, 'result'=>'error', 'message'=>$e->getMessage()]; }
    }
    return ar_write($actor, (string)($d['command'] ?? ''), function () use ($actor, $prepared, $results, $file) {
        foreach ($prepared as $p) {
            // Each row inside its own savepoint: if the database rejects one row, only that row is skipped (with the reason).
            og_exec('SAVE TRANSACTION og_import_row');
            try {
                ar_import_row($actor, $p, $file, $results);
            } catch (OgError $e) {
                $state = (int)(og_one('SELECT XACT_STATE() AS s')['s'] ?? 0);
                if ($state !== 1) throw $e;   // the transaction can no longer continue: stop this batch
                og_exec('ROLLBACK TRANSACTION og_import_row');
                $why = $e->status === 503 && !empty($GLOBALS['og_last_sql_error']) ? 'Database refused this row: '.$GLOBALS['og_last_sql_error'] : $e->getMessage();
                $results[] = ['row'=>$p['src'], 'result'=>'error', 'message'=>$why];
            }
        }
        usort($results, fn($a, $b) => (int)$a['row'] <=> (int)$b['row']);
        return ['results'=>$results];
    });
}

/* ----------------------------------------------------------------- export (CSV for Excel) */

function ar_export_rows(string $kind, array $q): array {
    if ($kind === 'vouchers') {
        $where = ['1=1']; $p = [];
        if (($q['year'] ?? '') !== '') { $where[] = 'v.FiscalYear=?'; $p[] = (int)$q['year']; }
        $f = (string)($q['voucherStatus'] ?? 'all');
        if ($f === 'unreleased') $where[] = "v.Status='issued' AND v.ReleasedOn IS NULL";
        elseif ($f === 'released') $where[] = "v.Status='issued' AND v.ReleasedOn IS NOT NULL";
        elseif ($f === 'cancelled') $where[] = "v.Status='cancelled'";
        $text = mb_substr(trim((string)($q['q'] ?? '')), 0, 100);
        if ($text !== '') { $where[] = '(r.Applicant LIKE ? OR r.ReferenceNo LIKE ? OR v.VoucherNo LIKE ? OR v.Payee LIKE ? OR r.ExternalTrackingNo LIKE ? OR r.DmtsTrackingNo LIKE ?)'; array_push($p, ...array_fill(0, 6, og_like($text))); }
        $rows = og_all('SELECT v.*,r.ReferenceNo,r.ExternalTrackingNo,r.Applicant,r.Municipality,r.AssistanceType,r.DmtsTrackingNo,r.DmtsOffice,r.DmtsCheque FROM dbo.OGAR_Vouchers v JOIN dbo.OGAR_Requests r ON r.Id=v.RequestId WHERE '
            .implode(' AND ', $where).' ORDER BY v.IssuedOn,v.Id', $p);
        $out = [['Reference No.','Tracking No.','Requesting party','Municipality','Type','DV No.','Payee','Amount (PHP)','Date issued','Budget year','Voucher status','Date released','Cancel reason','Notes','Issued by','DMTS tracking no.','DMTS office','Cheque (PTO)']];
        foreach ($rows as $v) $out[] = [$v['ReferenceNo'], $v['ExternalTrackingNo'], $v['Applicant'], $v['Municipality'], $v['AssistanceType'] === 'in_kind' ? 'In-kind' : 'Financial',
            $v['VoucherNo'], $v['Payee'], ar_csv_money((int)$v['AmountCents']), $v['IssuedOn'], $v['FiscalYear'], $v['Status'] === 'cancelled' ? 'Cancelled' : ($v['ReleasedOn'] ? 'Released' : 'Issued, not released'),
            $v['ReleasedOn'] ?? '', $v['CancelReason'], $v['Notes'], $v['IssuedByName'], $v['DmtsTrackingNo'] ?? '', $v['DmtsOffice'] ?? '', $v['DmtsCheque'] ?? ''];
        return $out;
    }
    $list = ar_list(array_merge($q, ['page'=>1, 'pageSize'=>300]));   // same filters as the screen
    $total = $list['total']; $rows = $list['rows'];
    for ($page = 2; count($rows) < $total && $page <= 200; $page++) $rows = array_merge($rows, ar_list(array_merge($q, ['page'=>$page, 'pageSize'=>300]))['rows']);
    $ids = array_column($rows, 'Id');
    $full = []; $items = [];
    foreach (array_chunk($ids, 500) as $chunk) {
        $marks = implode(',', array_fill(0, count($chunk), '?'));
        foreach (og_all('SELECT Id,Purpose,ParticularsText,ContactName,ContactNo,SenderEmail,DecisionNote,DecisionBasis,ClosingNote FROM dbo.OGAR_Requests WHERE Id IN ('.$marks.')', $chunk) as $r) $full[(int)$r['Id']] = $r;
        foreach (og_all('SELECT RequestId,Description,Unit,Qty,UnitCostCents FROM dbo.OGAR_Items WHERE RequestId IN ('.$marks.') ORDER BY Id', $chunk) as $i)
            $items[(int)$i['RequestId']][] = $i['Qty'].' '.$i['Unit'].' '.$i['Description'].((int)$i['UnitCostCents'] ? ' @ '.ar_csv_money((int)$i['UnitCostCents']) : '');
    }
    $local = fn($utc) => $utc ? (new DateTimeImmutable($utc, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('Y-m-d H:i') : '';
    $out = [['Reference No.','Tracking No.','Date received','Received via','Sender email','Requesting party','Payee / recipient','Municipality','Beneficiary category','Type','Purpose','Particulars (ObR/DV)','Items (in-kind)',
        'Contact person','Contact no.','Amount requested (PHP)','Status','Amount approved (PHP)','Decided by','For the Governor','How instructed','Date decided','Decision note',
        'Vouchered (PHP)','Released (PHP)','No. of vouchers','DV No(s).','DMTS tracking no.','First voucher issued','Last released','Event date','Closing / cancel note']];
    foreach ($rows as $r) {
        $x = $full[(int)$r['Id']] ?? [];
        $out[] = [$r['ReferenceNo'], $r['ExternalTrackingNo'], $local($r['ReceivedAt']), $r['Channel'] === 'email' ? 'Email' : 'Walk-in', $x['SenderEmail'] ?? '',
            $r['Applicant'], $r['Payee'] ?? '', $r['Municipality'], $r['BeneficiaryType'], $r['AssistanceType'] === 'in_kind' ? 'In-kind' : 'Financial', $x['Purpose'] ?? $r['Purpose'], $x['ParticularsText'] ?? '',
            implode('; ', $items[(int)$r['Id']] ?? []), $x['ContactName'] ?? '', $x['ContactNo'] ?? '', ar_csv_money((int)$r['RequestedCents']), ar_status_label($r['Status']),
            (int)$r['ApprovedCents'] ? ar_csv_money((int)$r['ApprovedCents']) : '', $r['DecidedByName'] ?? '', $r['DecidedAt'] ? ((int)$r['DecisionOnBehalf'] ? 'Yes' : 'No') : '',
            AR_DECISION_BASIS[$x['DecisionBasis'] ?? ''] ?? '', $local($r['DecidedAt']), $x['DecisionNote'] ?? '',
            ar_csv_money((int)$r['IssuedCents']), ar_csv_money((int)$r['ReleasedCents']), (int)$r['VoucherCount'], $r['VoucherNos'] ?? '', $r['DmtsCodes'] ?? '', $r['FirstIssuedOn'] ? substr((string)$r['FirstIssuedOn'], 0, 10) : '', $r['LastReleasedOn'] ? substr((string)$r['LastReleasedOn'], 0, 10) : '', $r['EventDate'] ? substr((string)$r['EventDate'], 0, 10) : '', $x['ClosingNote'] ?? ''];
    }
    return $out;
}
function ar_csv_money(int $cents): string { return number_format($cents / 100, 2, '.', ''); }

/* ------------------------------------------------------------------ reads */

const AR_LIST_COLUMNS = "r.Id,r.ReferenceNo,r.FiscalYear,r.Applicant,r.Municipality,r.BeneficiaryType,r.AssistanceType,r.Channel,r.Status,
    r.RequestedCents,r.ApprovedCents,r.ReceivedAt,r.EventDate,r.SubmittedAt,r.DecidedAt,r.DecidedByName,r.DecisionOnBehalf,r.StageAt,
    LEFT(r.Purpose,220) AS Purpose,LEFT(r.DecisionNote,300) AS DecisionNote,r.VersionNo,r.ExternalTrackingNo,r.Payee,
    ISNULL(v.IssuedCents,0) AS IssuedCents,ISNULL(v.ReleasedCents,0) AS ReleasedCents,ISNULL(v.VoucherCount,0) AS VoucherCount,
    ISNULL(v.UnreleasedCount,0) AS UnreleasedCount, ISNULL(v.UnreleasedCents,0) AS UnreleasedCents, v.FirstIssuedOn, v.LastReleasedOn,
    STUFF((SELECT ', '+x.VoucherNo FROM dbo.OGAR_Vouchers x WHERE x.RequestId=r.Id AND x.Status='issued' AND x.VoucherNo<>'' ORDER BY x.Id FOR XML PATH(''), TYPE).value('.','nvarchar(max)'),1,2,'') AS VoucherNos,
    STUFF((SELECT ','+CAST(x.Id AS varchar(12)) FROM dbo.OGAR_Vouchers x WHERE x.RequestId=r.Id AND x.Status='issued' AND x.ReleasedOn IS NULL ORDER BY x.Id FOR XML PATH('')),1,1,'') AS UnreleasedIds,
    r.DmtsOffice, r.DmtsStatus, r.DmtsCheque,
    NULLIF(r.DmtsTrackingNo,N'') AS DmtsCodes, NULLIF(r.DmtsOffice+CASE WHEN r.DmtsCheque<>N'' THEN N' · '+r.DmtsCheque ELSE N'' END,N'') AS DmtsWhere,
    CASE WHEN r.DmtsTrackingNo=N'' AND r.DmtsError<>N'' THEN 1 ELSE 0 END AS DmtsMissing,
    (SELECT COUNT(*) FROM dbo.OGAR_Requests x WHERE x.FiscalYear=r.FiscalYear AND x.ApplicantKey=r.ApplicantKey AND x.Id<>r.Id AND x.Status<>'cancelled') AS RepeatCount";
const AR_VOUCHER_APPLY = "OUTER APPLY (SELECT SUM(AmountCents) AS IssuedCents, SUM(CASE WHEN ReleasedOn IS NOT NULL THEN AmountCents ELSE 0 END) AS ReleasedCents,
    COUNT(*) AS VoucherCount, SUM(CASE WHEN ReleasedOn IS NULL THEN 1 ELSE 0 END) AS UnreleasedCount,
    SUM(CASE WHEN ReleasedOn IS NULL THEN AmountCents ELSE 0 END) AS UnreleasedCents, MIN(IssuedOn) AS FirstIssuedOn, MAX(ReleasedOn) AS LastReleasedOn
    FROM dbo.OGAR_Vouchers WHERE RequestId=r.Id AND Status='issued') v";

function ar_list(array $q): array {
    $where = ['1=1']; $p = [];
    $text = mb_substr(trim((string)($q['q'] ?? '')), 0, 100);
    if ($text !== '') { $where[] = '(r.Applicant LIKE ? OR r.ReferenceNo LIKE ? OR r.Municipality LIKE ? OR r.Purpose LIKE ? OR r.ExternalTrackingNo LIKE ? OR r.Payee LIKE ? OR r.DmtsTrackingNo LIKE ?
        OR EXISTS (SELECT 1 FROM dbo.OGAR_Vouchers sv WHERE sv.RequestId=r.Id AND sv.VoucherNo LIKE ?))'; array_push($p, ...array_fill(0, 8, og_like($text))); }
    $status = (string)($q['status'] ?? '');
    if ($status === 'open') $where[] = "r.Status IN ('received','for_approval','returned','approved','processing')";
    elseif ($status !== '') { if (!in_array($status, AR_STATUSES, true)) og_fail('Unknown status filter.'); $where[] = 'r.Status=?'; $p[] = $status; }
    $type = (string)($q['type'] ?? '');
    if ($type !== '') { if (!in_array($type, ['financial','in_kind'], true)) og_fail('Unknown type filter.'); $where[] = 'r.AssistanceType=?'; $p[] = $type; }
    $muni = (string)($q['municipality'] ?? '');
    if ($muni !== '') { if (!in_array($muni, AR_MUNICIPALITIES, true)) og_fail('Unknown municipality.'); $where[] = 'r.Municipality=?'; $p[] = $muni; }
    $year = (string)($q['year'] ?? '');
    if ($year !== '') { $where[] = 'r.FiscalYear=?'; $p[] = (int)$year; }
    if (!empty($q['eventFrom']) && !empty($q['eventTo'])) { $where[] = 'r.EventDate BETWEEN ? AND ?'; array_push($p, ar_date($q['eventFrom']), ar_date($q['eventTo'])); }
    // Sort: any column the tabs offer, in either direction (the export follows the same sort).
    $sortCols = ['recent'=>'r.StageAt', 'received'=>'r.ReceivedAt', 'event'=>'r.EventDate', 'amount'=>'r.RequestedCents', 'approved'=>'r.ApprovedCents',
        'decided'=>'r.DecidedAt', 'applicant'=>'r.Applicant', 'town'=>'r.Municipality', 'reference'=>'r.ReferenceNo', 'issued'=>'v.FirstIssuedOn',
        'released'=>'v.LastReleasedOn', 'vouchered'=>'v.IssuedCents', 'status'=>'r.Status', 'type'=>'r.AssistanceType'];
    $sortKey = (string)($q['sort'] ?? 'recent');
    if ($sortKey === 'oldest') { $sortKey = 'recent'; $q['dir'] = 'asc'; }
    $col = $sortCols[$sortKey] ?? 'r.StageAt';
    $dir = strtolower((string)($q['dir'] ?? '')) === 'asc' ? 'ASC' : (strtolower((string)($q['dir'] ?? '')) === 'desc' ? 'DESC' : (in_array($sortKey, ['applicant','town','reference','event'], true) ? 'ASC' : 'DESC'));
    $order = 'CASE WHEN '.$col.' IS NULL THEN 1 ELSE 0 END, '.$col.' '.$dir.', r.Id '.$dir;
    $size = max(10, min(300, (int)($q['pageSize'] ?? 50)));
    $page = max(1, (int)($q['page'] ?? 1));
    $sqlWhere = implode(' AND ', $where);
    $total = (int)og_one('SELECT COUNT(*) n FROM dbo.OGAR_Requests r WHERE '.$sqlWhere, $p)['n'];
    $rows = og_all('SELECT '.AR_LIST_COLUMNS.' FROM dbo.OGAR_Requests r '.AR_VOUCHER_APPLY.' WHERE '.$sqlWhere.' ORDER BY '.$order.' OFFSET ? ROWS FETCH NEXT ? ROWS ONLY',
        array_merge($p, [($page - 1) * $size, $size]));
    return ['rows'=>$rows, 'total'=>$total, 'page'=>$page, 'pageSize'=>$size];
}

function ar_detail(int $id): array {
    $dmts = ar_dmts_for_request($id);   // first: it may mark vouchers released (PTO released the cheque)
    $r = ar_request($id);
    return [
        'request'=>$r,
        'items'=>og_all('SELECT * FROM dbo.OGAR_Items WHERE RequestId=? ORDER BY Id', [$id]),
        'vouchers'=>ar_vouchers($id),
        'dmts'=>$dmts,
        'attachments'=>og_all('SELECT Id,Category,OriginalName,MimeType,SizeBytes,UploadedByName,CreatedAt FROM dbo.OGAR_Attachments WHERE RequestId=? ORDER BY CASE WHEN Category=\'letter\' THEN 0 ELSE 1 END,Id', [$id]),
        'activity'=>og_all('SELECT TOP (100) Id,ActorName,ActionName,Summary,CreatedAt FROM dbo.OGAR_Audit WHERE RequestId=? ORDER BY Id DESC', [$id]),
        'repeats'=>ar_repeats((int)$r['FiscalYear'], $r['ApplicantKey'], $id),
        'budget'=>ar_budget(ar_current_year()),
        'forms'=>ar_form_values($r),
    ];
}

/**
 * What this person may do on this request now — used by the phone screens so they never offer a button the server
 * would refuse. The server still checks every action itself (ar_require / ar_stage).
 */
function ar_allowed_actions(array $roles, array $detail): array {
    $r = $detail['request']; $s = (string)$r['Status'];
    $staff = ar_can($roles, 'staff'); $approver = ar_can($roles, 'approver'); $fixer = ar_can($roles, 'staff', 'admin');
    $active = array_values(array_filter($detail['vouchers'], fn($v) => $v['Status'] === 'issued'));
    $issued = array_sum(array_map(fn($v) => (int)$v['AmountCents'], $active));
    $a = [];
    if ($staff && in_array($s, ['received', 'returned'], true)) $a[] = 'submit';
    if ($approver && $s === 'for_approval') array_push($a, 'approve', 'return', 'decline');
    if ($staff && in_array($s, ['approved', 'processing'], true) && $issued < (int)$r['ApprovedCents']) $a[] = 'issue';
    if ($staff && array_filter($active, fn($v) => empty($v['ReleasedOn']))) $a[] = 'release';
    if ($staff && $s === 'processing' && $active && !array_filter($active, fn($v) => empty($v['ReleasedOn']))) $a[] = 'complete';
    if ($fixer && array_filter($active, fn($v) => !empty($v['ReleasedOn']))) $a[] = 'fix_release';
    if ($fixer && $s === 'completed' && array_filter($active, fn($v) => !empty($v['ReleasedOn']))) $a[] = 'retract';
    if (($staff || $approver) && in_array($s, AR_OPEN, true) && !$active) $a[] = 'cancel';
    return $a;
}
function ar_search(string $q): array {
    $q = mb_substr(trim($q), 0, 100);
    if ($q === '') return [];
    return og_all('SELECT TOP (8) r.Id,r.ReferenceNo,r.Applicant,r.Municipality,r.Status,r.ExternalTrackingNo,r.DmtsTrackingNo FROM dbo.OGAR_Requests r WHERE r.Applicant LIKE ? OR r.ReferenceNo LIKE ? OR r.Municipality LIKE ? OR r.ExternalTrackingNo LIKE ?
        OR r.DmtsTrackingNo LIKE ? OR EXISTS (SELECT 1 FROM dbo.OGAR_Vouchers v WHERE v.RequestId=r.Id AND v.VoucherNo LIKE ?) ORDER BY r.StageAt DESC', array_fill(0, 6, og_like($q)));
}

function ar_pending_cents(): int {
    return (int)(og_one("SELECT SUM(CASE WHEN r.ApprovedCents-ISNULL(v.s,0)>0 THEN r.ApprovedCents-ISNULL(v.s,0) ELSE 0 END) AS n
        FROM dbo.OGAR_Requests r OUTER APPLY (SELECT SUM(AmountCents) s FROM dbo.OGAR_Vouchers WHERE RequestId=r.Id AND Status='issued') v
        WHERE r.Status IN ('approved','processing')")['n'] ?? 0);
}

function ar_budget_page(int $year, array $q): array {
    $filter = (string)($q['voucherStatus'] ?? 'all');
    $where = 'v.FiscalYear=?'; $p = [$year];
    if ($filter === 'unreleased') $where .= " AND v.Status='issued' AND v.ReleasedOn IS NULL";
    elseif ($filter === 'released') $where .= " AND v.Status='issued' AND v.ReleasedOn IS NOT NULL";
    elseif ($filter === 'cancelled') $where .= " AND v.Status='cancelled'";
    $text = mb_substr(trim((string)($q['q'] ?? '')), 0, 100);
    if ($text !== '') { $where .= ' AND (r.Applicant LIKE ? OR r.ReferenceNo LIKE ? OR v.VoucherNo LIKE ? OR v.Payee LIKE ? OR r.ExternalTrackingNo LIKE ? OR r.DmtsTrackingNo LIKE ?)'; array_push($p, ...array_fill(0, 6, og_like($text))); }
    return [
        'year'=>$year,
        'position'=>ar_budget($year),
        'pending'=>ar_pending_cents(),
        'years'=>array_map('intval', array_column(og_all('SELECT FiscalYear FROM dbo.OGAR_Budgets UNION SELECT DISTINCT FiscalYear FROM dbo.OGAR_Requests ORDER BY FiscalYear DESC'), 'FiscalYear')),
        'adjustments'=>og_all('SELECT a.* FROM dbo.OGAR_BudgetAdjustments a JOIN dbo.OGAR_Budgets b ON b.Id=a.BudgetId WHERE b.FiscalYear=? ORDER BY a.Id DESC', [$year]),
        'vouchers'=>og_all('SELECT TOP (500) v.*,r.ReferenceNo,r.Applicant,r.Municipality,r.AssistanceType FROM dbo.OGAR_Vouchers v JOIN dbo.OGAR_Requests r ON r.Id=v.RequestId WHERE '.$where.' ORDER BY v.IssuedOn DESC,v.Id DESC', $p),
        'monthly'=>og_all("SELECT MONTH(IssuedOn) AS m, SUM(AmountCents) AS cents, COUNT(*) AS n FROM dbo.OGAR_Vouchers WHERE FiscalYear=? AND Status='issued' GROUP BY MONTH(IssuedOn) ORDER BY m", [$year]),
    ];
}

function ar_activity(int $page): array {
    $page = max(1, min(10000, $page));
    return ['rows'=>og_all('SELECT a.Id,a.RequestId,a.ActorName,a.ActionName,a.Summary,a.CreatedAt,r.ReferenceNo FROM dbo.OGAR_Audit a LEFT JOIN dbo.OGAR_Requests r ON r.Id=a.RequestId ORDER BY a.Id DESC OFFSET ? ROWS FETCH NEXT 50 ROWS ONLY', [($page - 1) * 50]), 'page'=>$page];
}

/** Home page: everything the "intelligent overview" needs in one call. */
function ar_overview(array $roles): array {
    $today = ar_manila_today();
    $year = (int)$today->format('Y');
    $position = ar_budget($year);
    $pending = ar_pending_cents();
    $counts = [];
    foreach (og_all("SELECT Status, COUNT(*) n FROM dbo.OGAR_Requests WHERE FiscalYear=? OR Status IN ('received','for_approval','returned','approved','processing') GROUP BY Status", [$year]) as $row) $counts[$row['Status']] = (int)$row['n'];
    $list = fn(string $where, string $order, int $n = 8, array $p = []) => og_all('SELECT TOP ('.$n.') '.AR_LIST_COLUMNS.' FROM dbo.OGAR_Requests r '.AR_VOUCHER_APPLY.' WHERE '.$where.' ORDER BY '.$order, $p);
    $waiting = $list("r.Status='for_approval'", 'r.SubmittedAt ASC,r.Id', 12);
    $unreleased = og_one("SELECT COUNT(*) n, SUM(AmountCents) cents, MIN(IssuedOn) oldest FROM dbo.OGAR_Vouchers WHERE Status='issued' AND ReleasedOn IS NULL");
    $weekStart = $today->modify('monday this week');
    $weeks = og_one("SELECT
        SUM(CASE WHEN ReceivedAt >= ? THEN 1 ELSE 0 END) AS receivedThis,
        SUM(CASE WHEN ReceivedAt >= ? AND ReceivedAt < ? THEN 1 ELSE 0 END) AS receivedLast,
        SUM(CASE WHEN DecidedAt >= ? AND Status NOT IN ('returned','declined') AND ApprovedCents>0 THEN 1 ELSE 0 END) AS approvedThis,
        SUM(CASE WHEN DecidedAt >= ? AND DecidedAt < ? AND ApprovedCents>0 THEN 1 ELSE 0 END) AS approvedLast
        FROM dbo.OGAR_Requests", [
            ar_utc($weekStart), ar_utc($weekStart->modify('-7 days')), ar_utc($weekStart),
            ar_utc($weekStart), ar_utc($weekStart->modify('-7 days')), ar_utc($weekStart)]);
    $issuedWeek = og_one("SELECT SUM(CASE WHEN IssuedOn >= ? THEN AmountCents ELSE 0 END) AS thisWeek, SUM(CASE WHEN IssuedOn >= ? AND IssuedOn < ? THEN AmountCents ELSE 0 END) AS lastWeek FROM dbo.OGAR_Vouchers WHERE Status='issued'",
        [$weekStart->format('Y-m-d'), $weekStart->modify('-7 days')->format('Y-m-d'), $weekStart->format('Y-m-d')]);
    $monthly = og_all("SELECT MONTH(IssuedOn) AS m, SUM(AmountCents) AS cents, COUNT(*) AS n FROM dbo.OGAR_Vouchers WHERE FiscalYear=? AND Status='issued' GROUP BY MONTH(IssuedOn)", [$year]);
    $municipalities = og_all("SELECT r.Municipality, COUNT(*) AS requests, SUM(ISNULL(v.IssuedCents,0)) AS issuedCents
        FROM dbo.OGAR_Requests r OUTER APPLY (SELECT SUM(AmountCents) IssuedCents FROM dbo.OGAR_Vouchers WHERE RequestId=r.Id AND Status='issued' AND FiscalYear=?) v
        WHERE r.FiscalYear=? AND r.Status<>'cancelled' GROUP BY r.Municipality ORDER BY SUM(ISNULL(v.IssuedCents,0)) DESC, COUNT(*) DESC", [$year, $year]);
    $types = og_all("SELECT r.AssistanceType, SUM(v.AmountCents) cents, COUNT(DISTINCT r.Id) requests FROM dbo.OGAR_Vouchers v JOIN dbo.OGAR_Requests r ON r.Id=v.RequestId WHERE v.FiscalYear=? AND v.Status='issued' GROUP BY r.AssistanceType", [$year]);
    $upcoming = $list("r.EventDate BETWEEN ? AND ? AND r.Status IN ('received','for_approval','returned','approved','processing')", 'r.EventDate,r.Id', 8,
        [$today->format('Y-m-d'), $today->modify('+14 days')->format('Y-m-d')]);
    $queue = [
        'received'=>$list("r.Status='received'", 'r.ReceivedAt ASC'),
        'returned'=>$list("r.Status='returned'", 'r.StageAt ASC'),
        'approved'=>$list("r.Status='approved'", 'r.DecidedAt ASC'),
        'processing'=>$list("r.Status='processing'", 'r.StageAt ASC'),       // vouchers issued, waiting for the Treasurer (home feed)
    ];
    $activity = og_all('SELECT TOP (12) a.Id,a.RequestId,a.ActorName,a.ActionName,a.Summary,a.CreatedAt FROM dbo.OGAR_Audit a ORDER BY a.Id DESC');

    $issuedYear = (int)($position['IssuedCents'] ?? 0);
    $remaining = (int)($position['RemainingCents'] ?? 0);
    $oldestWait = $waiting ? max(0, (int)floor((time() - strtotime(($waiting[0]['SubmittedAt'] ?: $waiting[0]['StageAt']).' UTC')) / 86400)) : 0;
    $oldestUnreleased = !empty($unreleased['oldest']) ? (int)$today->diff(new DateTimeImmutable($unreleased['oldest'], new DateTimeZone('Asia/Manila')))->days : 0;
    $monthsElapsed = max(1, (int)$today->format('n'));
    $facts = [
        'waiting'=>count($waiting) < 12 ? count($waiting) : ($counts['for_approval'] ?? 0), 'oldestWaitingDays'=>$oldestWait,
        'received'=>$counts['received'] ?? 0, 'returned'=>$counts['returned'] ?? 0, 'approvedNoVoucher'=>$counts['approved'] ?? 0,
        'unreleasedCount'=>(int)($unreleased['n'] ?? 0), 'unreleasedOldestDays'=>$oldestUnreleased,
        'total'=>(int)($position['TotalCents'] ?? 0), 'issued'=>$issuedYear, 'remaining'=>$remaining, 'pending'=>$pending,
        'monthlyAvg'=>$issuedYear ? intdiv($issuedYear, $monthsElapsed) : 0,
        'runOutDate'=>$position ? ar_run_out_date($remaining, $issuedYear, $today) : null, 'year'=>$year,
    ];
    return [
        'year'=>$year, 'today'=>$today->format('Y-m-d'),
        'summary'=>['approver'=>ar_summary($facts, 'approver'), 'staff'=>ar_summary($facts, 'staff')],
        'budget'=>$position, 'pending'=>$pending, 'counts'=>$counts, 'waiting'=>$waiting, 'queue'=>$queue,
        'unreleased'=>['count'=>(int)($unreleased['n'] ?? 0), 'cents'=>(int)($unreleased['cents'] ?? 0), 'oldestDays'=>$oldestUnreleased],
        'week'=>['received'=>[(int)($weeks['receivedThis'] ?? 0), (int)($weeks['receivedLast'] ?? 0)], 'approved'=>[(int)($weeks['approvedThis'] ?? 0), (int)($weeks['approvedLast'] ?? 0)],
            'issued'=>[(int)($issuedWeek['thisWeek'] ?? 0), (int)($issuedWeek['lastWeek'] ?? 0)]],
        'monthly'=>$monthly, 'municipalities'=>$municipalities, 'types'=>$types, 'upcoming'=>$upcoming, 'activity'=>$activity,
        'runOutDate'=>$facts['runOutDate'],
    ];
}
function ar_utc(DateTimeImmutable $local): string { return $local->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s'); }
