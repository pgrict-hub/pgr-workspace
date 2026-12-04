<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.15.0 - Office Memos: official memos (Memorandum, Memorandum Circular, Office Order, Special Order, Executive Order)
 * posted with their signed PDF by the offices that issue them (mainly OPAD and OG), for all employees or for selected offices.
 *
 * READ     A memo is seen by the offices it is addressed to (or by every account when it is for all employees), by the posters of the
 *          issuing office, and by administrators. Anyone else gets "not found" for the memo AND its PDF (no hint that it exists).
 *          An account without an office on record sees only memos for all employees.
 * POST     Needs the module right 'memos_post' (Users & Access Rights, default off) AND an office on record: the memo is issued in the
 *          name of the poster's own office. The PDF is uploaded first (parts of 48 KB, checked by content, at most 10 MB), then the memo.
 *          Type, number, audience and PDF are fixed once posted (a wrong PDF: withdraw the memo and post it again), so every
 *          "I have read this" refers to the file that was read. Posters of the issuing office and administrators may correct the other
 *          details, see the read report and withdraw the memo.
 * READ MARK  "I have read this" is one row per memo and person (dbo.WS_MemoReads). Opening a memo is NOT counted as reading it.
 * IMPERSONATION  While an administrator is signed in as someone else ("Sign in as"), nothing is written.
 * DATA     Four tables in the workspace database (database/076_pgr_office_memos.sql). Before the script is run the module is simply
 *          not shown (memo_ready()). Every post, correction and withdrawal is kept in dbo.og_audit; new memos are notified (memo_new).
 */
require_once __DIR__.'/notify.php';

const MEMO_TYPES = ['memorandum'=>'Memorandum', 'circular'=>'Memorandum Circular', 'office_order'=>'Office Order', 'special_order'=>'Special Order', 'executive_order'=>'Executive Order'];
const MEMO_PART_BYTES = 49152;        // one upload part (a multiple of 3, so the base64 of the parts joins into the base64 of the file)
const MEMO_FILE_LIMIT = 10485760;     // 10 MB
const MEMO_PAGE = 20;
const MEMO_CARD_ROWS = 5;
const MEMO_MAX_OFFICES = 80;

function memo_t(string $name): string {
    if (!ws_enabled()) og_fail('Office Issuances need the PGR-WORKSPACE database (workspace_database in connection.php).', 503);
    return ws_catalog().'dbo.'.$name;
}
/** The tables of script 076 are there (once per request). */
function memo_ready(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    if (!ws_enabled()) return $ok = false;
    $row = og_one("/*pgr-raw*/ SELECT CASE WHEN OBJECT_ID(N'".memo_t('WS_Memos')."', N'U') IS NOT NULL AND OBJECT_ID(N'".memo_t('WS_MemoReads')."', N'U') IS NOT NULL"
        ." AND OBJECT_ID(N'".memo_t('WS_MemoFiles')."', N'U') IS NOT NULL AND OBJECT_ID(N'".memo_t('WS_MemoTargets')."', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    return $ok = !empty($row['ok']);
}
function memo_require_ready(): void { if (!memo_ready()) og_fail('Office Issuances are not set up yet: ask IT to run database/076_pgr_office_memos.sql on the workspace database.', 503); }
function memo_impersonating(): bool { return function_exists('imp_active') ? imp_active() : !empty($_SESSION[og_sk('og_imp_by')] ?? null); }
function memo_write_guard(): void {
    memo_require_ready();
    if (memo_impersonating()) og_fail('You are signed in as another person: Office Issuances are read-only until you return to your own account.', 403);
}
function memo_uid(array $user): int { return (int)($user['id'] ?? 0); }
/** The account's office on record (dbo.og_users.office_ab), upper case; '' when it has none. */
function memo_office(array $user): string {
    static $cache = [];
    $id = memo_uid($user);
    if ($id <= 0) return '';
    if (!array_key_exists($id, $cache)) {
        $r = og_one('SELECT office_ab FROM dbo.og_users WHERE id=?', [$id]);
        $cache[$id] = mb_strtoupper(trim((string)($r['office_ab'] ?? '')));
    }
    return $cache[$id];
}
function memo_can_post(array $user): bool { return pgr_module_allowed($user, 'memos_post') && memo_office($user) !== ''; }
function memo_is_admin(array $user): bool { return pgr_is_admin($user); }
/** May this account manage the memo (correct, withdraw, read report)? Posters of the issuing office, and administrators. */
function memo_can_manage(array $user, array $m): bool {
    return memo_is_admin($user) || (memo_can_post($user) && mb_strtoupper((string)$m['IssuingOffice']) === memo_office($user));
}
/** WHERE fragment (alias m) and its values: published, not withdrawn, and addressed to / issued by / administered by this account. */
function memo_visible_sql(array $user): array {
    if (memo_is_admin($user)) return ['m.IsPublished=1 AND m.IsWithdrawn=0', []];
    $office = memo_office($user);
    $or = ['m.ForAll=1']; $v = [];
    if ($office !== '') {
        $or[] = 'EXISTS (SELECT 1 FROM '.memo_t('WS_MemoTargets').' t WHERE t.MemoId=m.Id AND t.OfficeAb=?)'; $v[] = $office;
        if (memo_can_post($user)) { $or[] = 'm.IssuingOffice=?'; $v[] = $office; }
    }
    return ['m.IsPublished=1 AND m.IsWithdrawn=0 AND ('.implode(' OR ', $or).')', $v];
}
function memo_utc(?string $v): ?string { return $v === null || $v === '' ? null : str_replace(' ', 'T', substr($v, 0, 19)).'Z'; }
function memo_day(?string $v): ?string { return $v === null || $v === '' ? null : substr($v, 0, 10); }
function memo_today(): string { return (new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d'); }
function memo_id(mixed $v): int {
    if ((!is_int($v) && !is_string($v)) || !preg_match('/^[1-9][0-9]{0,9}$/', (string)$v) || (int)$v > 2147483647) og_fail('Choose a valid issuance.', 422);
    return (int)$v;
}
/** Plain text: trimmed, $min..$max characters, no control characters (line breaks only where $lines). */
function memo_text(mixed $v, int $min, int $max, string $what, bool $lines = false): string {
    if ($v === null) $v = '';
    if (!is_string($v)) og_fail('Check the '.$what.'.', 422);
    $v = trim(str_replace(["\r\n", "\r"], "\n", $v));
    if (!$lines) $v = preg_replace('/\s+/u', ' ', $v) ?? '';
    if (!mb_check_encoding($v, 'UTF-8') || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) og_fail('The '.$what.' has characters that cannot be saved.', 422);
    $n = mb_strlen($v);
    if ($n < $min) og_fail($min <= 1 ? 'Enter the '.$what.'.' : 'The '.$what.' needs at least '.$min.' characters.', 422);
    if ($n > $max) og_fail('The '.$what.' can have at most '.$max.' characters.', 422);
    return $v;
}
/** A YYYY-MM-DD date, or null when empty and not required. */
function memo_date(mixed $v, string $what, bool $required = false): ?string {
    if ($v === null || $v === '') { if ($required) og_fail('Enter the '.$what.'.', 422); return null; }
    if (!is_string($v) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $v, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1]) || (int)$m[1] < 2000 || (int)$m[1] > 2100) og_fail('Check the '.$what.'.', 422);
    return $v;
}
function memo_type_label(string $t): string { return MEMO_TYPES[$t] ?? 'Memo'; }

/** Offices a memo can be addressed to: the main offices of the directory plus every office on record of an active account. */
function memo_offices(): array {
    $out = [];
    try { foreach (dir_main_offices() as $o) { $ab = mb_strtoupper(trim((string)($o['ab'] ?? ''))); if ($ab !== '' && $ab !== 'DEFAULT') $out[$ab] = trim((string)($o['name'] ?? '')) ?: $ab; } }
    catch (Throwable $e) { /* the directory list is optional here */ }
    foreach (og_all("SELECT DISTINCT UPPER(LTRIM(RTRIM(office_ab))) AS ab FROM dbo.og_users WHERE status=N'active' AND login_allowed=1 AND office_ab IS NOT NULL AND LTRIM(RTRIM(office_ab))<>N''") as $r) {
        $ab = (string)$r['ab']; if (!isset($out[$ab])) $out[$ab] = $ab;
    }
    ksort($out);
    $list = [];
    foreach ($out as $ab => $name) $list[] = ['ab'=>$ab, 'name'=>$name];
    return $list;
}

/** One memo row as the app sees it (list and card). $read = ReadAt of this account or null. */
function memo_row(array $r): array {
    return ['id'=>(int)$r['Id'], 'type'=>(string)$r['MemoType'], 'typeLabel'=>memo_type_label((string)$r['MemoType']), 'no'=>(string)$r['MemoNo'],
        'subject'=>(string)$r['Subject'], 'office'=>(string)$r['IssuingOffice'], 'issuedOn'=>memo_day($r['IssuedOn'] ?? null),
        'dueOn'=>memo_day($r['DueOn'] ?? null), 'expiresOn'=>memo_day($r['ExpiresOn'] ?? null), 'pinned'=>!empty($r['IsPinned']), 'forAll'=>!empty($r['ForAll']),
        'unread'=>($r['ReadAt'] ?? null) === null, 'expired'=>($r['ExpiresOn'] ?? null) !== null && memo_day($r['ExpiresOn']) < memo_today()];
}
function memo_select(): string {
    return 'SELECT m.Id, m.MemoType, m.MemoNo, m.Subject, m.IssuingOffice, m.IssuedOn, m.DueOn, m.ExpiresOn, m.IsPinned, m.ForAll, r.ReadAt'
        .' FROM '.memo_t('WS_Memos').' m LEFT JOIN '.memo_t('WS_MemoReads').' r ON r.MemoId=m.Id AND r.UserId=?';
}

/** Home card: the newest memos (pinned first, expired ones left out) and how many are unread. */
function memo_card(array $user): array {
    if (!memo_ready()) return ['available'=>false];
    [$w, $v] = memo_visible_sql($user);
    $live = $w.' AND (m.ExpiresOn IS NULL OR m.ExpiresOn>=?)';
    $vals = array_merge([memo_uid($user)], $v, [memo_today()]);
    $rows = og_all(memo_select().' WHERE '.$live.' ORDER BY m.IsPinned DESC, m.IssuedOn DESC, m.Id DESC OFFSET 0 ROWS FETCH NEXT '.MEMO_CARD_ROWS.' ROWS ONLY', $vals);
    $unread = (int)(og_one('SELECT COUNT(*) AS n FROM '.memo_t('WS_Memos').' m LEFT JOIN '.memo_t('WS_MemoReads').' r ON r.MemoId=m.Id AND r.UserId=? WHERE '.$live.' AND r.MemoId IS NULL', $vals)['n'] ?? 0);
    return ['available'=>true, 'canPost'=>memo_can_post($user), 'items'=>array_map('memo_row', $rows), 'unreadCount'=>$unread];
}

/** The Memos page: search, filters (type, year, office, unread) and pages of MEMO_PAGE. Expired memos stay in this list. */
function memo_list(array $user, array $q): array {
    if (!memo_ready()) return ['available'=>false];
    [$w, $v] = memo_visible_sql($user);
    $vals = array_merge([memo_uid($user)], $v);
    $s = is_string($q['q'] ?? null) ? trim($q['q']) : '';
    if ($s !== '') {
        if (mb_strlen($s) > 100) og_fail('Search for at most 100 characters.', 422);
        $like = '%'.str_replace(['[', '%', '_'], ['[[]', '[%]', '[_]'], $s).'%';
        $w .= ' AND (m.MemoNo LIKE ? OR m.Subject LIKE ? OR m.SignedBy LIKE ?)'; array_push($vals, $like, $like, $like);
    }
    $type = is_string($q['type'] ?? null) ? $q['type'] : '';
    if ($type !== '') { if (!isset(MEMO_TYPES[$type])) og_fail('Choose an issuance type.', 422); $w .= ' AND m.MemoType=?'; $vals[] = $type; }
    $year = is_string($q['year'] ?? null) || is_int($q['year'] ?? null) ? (string)$q['year'] : '';
    if ($year !== '') { if (!preg_match('/^20\d\d$/D', $year)) og_fail('Choose a year.', 422); $w .= ' AND YEAR(m.IssuedOn)=?'; $vals[] = (int)$year; }
    $office = is_string($q['office'] ?? null) ? mb_strtoupper(trim($q['office'])) : '';
    if ($office !== '') { if (mb_strlen($office) > 100) og_fail('Choose an office.', 422); $w .= ' AND m.IssuingOffice=?'; $vals[] = $office; }
    if (!empty($q['unread']) && $q['unread'] !== '0' && $q['unread'] !== 'false') $w .= ' AND r.MemoId IS NULL';
    $page = isset($q['page']) && ctype_digit((string)$q['page']) ? max(1, min(10000, (int)$q['page'])) : 1;
    $from = ' FROM '.memo_t('WS_Memos').' m LEFT JOIN '.memo_t('WS_MemoReads').' r ON r.MemoId=m.Id AND r.UserId=? WHERE '.$w;
    $total = (int)(og_one('SELECT COUNT(*) AS n'.$from, $vals)['n'] ?? 0);
    $rows = og_all(memo_select().' WHERE '.$w.' ORDER BY m.IsPinned DESC, m.IssuedOn DESC, m.Id DESC OFFSET '.(($page - 1) * MEMO_PAGE).' ROWS FETCH NEXT '.MEMO_PAGE.' ROWS ONLY', $vals);
    [$w2, $v2] = memo_visible_sql($user);
    $years = array_map(fn($r) => (int)$r['y'], og_all('SELECT DISTINCT YEAR(m.IssuedOn) AS y FROM '.memo_t('WS_Memos').' m WHERE '.$w2.' ORDER BY y DESC', $v2));
    $issuers = array_column(og_all('SELECT DISTINCT m.IssuingOffice AS o FROM '.memo_t('WS_Memos').' m WHERE '.$w2.' ORDER BY o', $v2), 'o');
    return ['available'=>true, 'canPost'=>memo_can_post($user), 'myOffice'=>memo_office($user), 'isAdmin'=>memo_is_admin($user),
        'types'=>array_map(fn($k, $l) => ['key'=>$k, 'label'=>$l], array_keys(MEMO_TYPES), MEMO_TYPES), 'years'=>$years, 'issuers'=>$issuers,
        'items'=>array_map('memo_row', $rows), 'total'=>$total, 'page'=>$page, 'pageSize'=>MEMO_PAGE];
}

/** The memo row when this account may see it; otherwise 404 (the same answer whether or not it exists). */
function memo_visible_row(array $user, int $id, bool $lock = false): array {
    memo_require_ready();
    [$w, $v] = memo_visible_sql($user);
    $r = og_one('SELECT m.* FROM '.memo_t('WS_Memos').' m'.($lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '').' WHERE m.Id=? AND '.$w, array_merge([$id], $v));
    if (!$r) og_fail('Issuance not found.', 404);
    return $r;
}
function memo_name(int $id): string {
    if ($id <= 0) return '';
    $u = og_one('SELECT full_name, username FROM dbo.og_users WHERE id=?', [$id]);
    return $u ? (trim((string)($u['full_name'] ?? '')) ?: (string)$u['username']) : '';
}
function memo_get(array $user, int $id): array {
    $m = memo_visible_row($user, $id);
    $read = og_one('SELECT ReadAt FROM '.memo_t('WS_MemoReads').' WHERE MemoId=? AND UserId=?', [$id, memo_uid($user)]);
    $f = $m['FileId'] ? og_one('SELECT Id, FileName, ByteSize FROM '.memo_t('WS_MemoFiles').' WHERE Id=? AND IsComplete=1 AND Deleted=0', [(string)$m['FileId']]) : null;
    $manage = memo_can_manage($user, $m);
    $out = memo_row($m + ['ReadAt'=>$read['ReadAt'] ?? null]) + [
        'summary'=>(string)($m['Summary'] ?? ''), 'signedBy'=>(string)$m['SignedBy'], 'effectiveOn'=>memo_day($m['EffectiveOn'] ?? null),
        'targets'=>array_column(og_all('SELECT OfficeAb FROM '.memo_t('WS_MemoTargets').' WHERE MemoId=? ORDER BY OfficeAb', [$id]), 'OfficeAb'),
        'file'=>$f ? ['id'=>trim((string)$f['Id']), 'name'=>(string)$f['FileName'], 'size'=>(int)$f['ByteSize']] : null,
        'readAt'=>memo_utc($read['ReadAt'] ?? null), 'postedAt'=>memo_utc($m['PostedAt'] ?? null), 'postedBy'=>memo_name((int)$m['PostedBy']),
        'updatedAt'=>memo_utc($m['UpdatedAt'] ?? null), 'canManage'=>$manage];
    return $out;
}

/* ------------------------------------------------------------------ the PDF */
function memo_sniff_pdf(string $raw): void {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($raw);
    if ($mime !== 'application/pdf' || !str_starts_with($raw, '%PDF-')) og_fail('Choose a PDF file. Scan or save the signed issuance as PDF.', 422);
}
/**
 * One part of the memo's PDF, uploaded before the memo is posted. $q = ['uploadId', 'index', 'total', 'name']; $raw = the part's bytes.
 * Returns ['done'=>false,'next'=>n] while parts are missing, or ['done'=>true,'file'=>{id,name,size}] once the whole file arrived and was checked.
 */
function memo_file_part(array $user, array $q, string $raw): array {
    memo_write_guard();
    if (!memo_can_post($user)) og_fail(pgr_module_allowed($user, 'memos_post') ? 'Your account has no office on record, so it cannot post issuances. Ask HR or IT to set your office.' : 'Posting office issuances is turned off for your account.', 403);
    $key = (string)($q['uploadId'] ?? ''); if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/iD', $key)) og_fail('Invalid upload. Choose the file again.', 422);
    $key = strtolower($key);
    $index = isset($q['index']) && ctype_digit((string)$q['index']) ? (int)$q['index'] : -1;
    $total = isset($q['total']) && ctype_digit((string)$q['total']) ? (int)$q['total'] : 0;
    $maxParts = (int)ceil(MEMO_FILE_LIMIT / MEMO_PART_BYTES);
    if ($total > $maxParts) og_fail('The PDF is larger than '.intdiv(MEMO_FILE_LIMIT, 1048576).' MB. Save it with a smaller size and try again.', 413);
    if ($total < 1 || $index < 0 || $index >= $total) og_fail('Invalid upload. Choose the file again.', 422);
    if ($raw === '' || strlen($raw) > MEMO_PART_BYTES) og_fail('The file part is empty or too large. Try again.', 413);
    if ($index < $total - 1 && strlen($raw) !== MEMO_PART_BYTES) og_fail('The file part has the wrong size. Choose the file again.', 400);
    $name = trim(basename(str_replace('\\', '/', (string)($q['name'] ?? ''))));
    if ($name === '' || mb_strlen($name) > 200 || !mb_check_encoding($name, 'UTF-8') || preg_match('/[\x00-\x1F\x7F]/', $name)) og_fail('Check the file name (at most 200 characters).', 422);
    $uid = memo_uid($user);
    return og_tx(function () use ($uid, $key, $index, $total, $raw, $name) {
        $row = og_one('SELECT * FROM '.memo_t('WS_MemoFiles').' WITH (UPDLOCK, HOLDLOCK) WHERE UploadKey=? AND UploadedBy=? AND IsComplete=0 AND Deleted=0', [$key, $uid]);
        if ($index === 0) {
            if ($row) og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1 WHERE Id=?', [$row['Id']]);   // the same upload restarted
            og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1 WHERE IsComplete=0 AND Deleted=0 AND CreatedAt<DATEADD(hour,-6,SYSUTCDATETIME())');   // abandoned half-uploads
            og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1, Data=N\'\' WHERE IsComplete=1 AND MemoId IS NULL AND Deleted=0 AND CreatedAt<DATEADD(day,-2,SYSUTCDATETIME())');   // uploaded but never posted
            memo_sniff_pdf($raw);
            $id = strtolower(sprintf('%08x-%04x-%04x-%04x-%012x', random_int(0, 0xffffffff), random_int(0, 0xffff), random_int(0, 0x0fff) | 0x4000, random_int(0, 0x3fff) | 0x8000, random_int(0, 0xffffffffffff)));
            og_exec('INSERT '.memo_t('WS_MemoFiles').' (Id, UploadedBy, FileName, Mime, Data, ByteSize, PartsDone, PartsTotal, UploadKey, IsComplete) VALUES (?,?,?,?,N\'\',0,0,?,?,0)',
                [$id, $uid, $name, 'application/pdf', $total, $key]);
            $row = og_one('SELECT * FROM '.memo_t('WS_MemoFiles').' WHERE Id=?', [$id]);
        }
        if (!$row) og_fail('This upload expired. Choose the file again.', 409);
        if ((int)$row['PartsTotal'] !== $total) og_fail('Invalid upload. Choose the file again.', 400);
        if ($index < (int)$row['PartsDone']) return ['done'=>false, 'next'=>(int)$row['PartsDone']];   // a retried part that already arrived
        if ($index !== (int)$row['PartsDone']) og_fail('The file parts arrived out of order. Choose the file again.', 409);
        $size = (int)$row['ByteSize'] + strlen($raw);
        if ($size > MEMO_FILE_LIMIT) { og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1, Data=N\'\' WHERE Id=?', [$row['Id']]); og_fail('The PDF is larger than '.intdiv(MEMO_FILE_LIMIT, 1048576).' MB.', 413); }
        og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Data=Data+?, ByteSize=?, PartsDone=PartsDone+1 WHERE Id=?', [base64_encode($raw), $size, $row['Id']]);
        if ($index < $total - 1) return ['done'=>false, 'next'=>$index + 1];
        $all = og_one('SELECT Data FROM '.memo_t('WS_MemoFiles').' WHERE Id=?', [$row['Id']]);
        $bytes = base64_decode((string)($all['Data'] ?? ''), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) !== $size) { og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1, Data=N\'\' WHERE Id=?', [$row['Id']]); og_fail('The file did not arrive intact. Try again.', 400); }
        try { memo_sniff_pdf($bytes); } catch (OgError $e) { og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET Deleted=1, Data=N\'\' WHERE Id=?', [$row['Id']]); throw $e; }
        og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET IsComplete=1, Sha256=? WHERE Id=?', [hash('sha256', $bytes), $row['Id']]);
        return ['done'=>true, 'file'=>['id'=>trim((string)$row['Id']), 'name'=>$name, 'size'=>$size]];
    });
}
/** Bytes of a memo's PDF this account may see (or of its own upload not yet posted); otherwise 404. */
function memo_file_open(array $user, string $id): array {
    memo_require_ready();
    $id = strtolower($id);
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $id)) og_fail('File not found.', 404);
    $f = og_one('SELECT Id, MemoId, UploadedBy, FileName, Mime, Data FROM '.memo_t('WS_MemoFiles').' WHERE Id=? AND IsComplete=1 AND Deleted=0', [$id]);
    if (!$f) og_fail('File not found.', 404);
    if ($f['MemoId'] === null) { if ((int)$f['UploadedBy'] !== memo_uid($user)) og_fail('File not found.', 404); }
    else {
        try { $m = memo_visible_row($user, (int)$f['MemoId']); } catch (OgError $e) { og_fail('File not found.', 404); }
        if (trim((string)$m['FileId']) !== $id) og_fail('File not found.', 404);
    }
    $raw = base64_decode((string)$f['Data'], true);
    if ($raw === false || $raw === '') og_fail('File not found.', 404);
    return ['bytes'=>$raw, 'mime'=>'application/pdf', 'name'=>(string)$f['FileName']];
}

/* ------------------------------------------------------------------ posting */
/** The audience from the form: [forAll, offices[]]. */
function memo_audience(array $d): array {
    $all = !empty($d['forAll']) && $d['forAll'] !== 'false';
    if ($all) return [true, []];
    $list = $d['offices'] ?? null;
    if (!is_array($list) || !$list) og_fail('Choose who the issuance is for: all employees, or at least one office.', 422);
    if (count($list) > MEMO_MAX_OFFICES) og_fail('Choose at most '.MEMO_MAX_OFFICES.' offices, or address the issuance to all employees.', 422);
    $known = array_column(memo_offices(), 'ab');
    $out = [];
    foreach ($list as $o) {
        if (!is_string($o)) og_fail('Choose the offices from the list.', 422);
        $o = mb_strtoupper(trim($o));
        if (!in_array($o, $known, true)) og_fail('Choose the offices from the list ('.mb_substr($o, 0, 20).' is not an office).', 422);
        $out[$o] = true;
    }
    return [false, array_keys($out)];
}
/** Details that may be set when posting and corrected later (not type, number, audience or PDF). */
function memo_details(array $d): array {
    $issued = memo_date($d['issuedOn'] ?? null, 'date issued', true);
    if ($issued > memo_today()) og_fail('The date issued cannot be later than today.', 422);
    $eff = memo_date($d['effectiveOn'] ?? null, 'effective date');
    $due = memo_date($d['dueOn'] ?? null, 'deadline');
    $exp = memo_date($d['expiresOn'] ?? null, 'date to take it off Home');
    if ($exp !== null && $exp < $issued) og_fail('The date to take it off Home cannot be before the date issued.', 422);
    return ['Subject'=>memo_text($d['subject'] ?? null, 3, 300, 'subject'), 'Summary'=>memo_text($d['summary'] ?? null, 0, 1000, 'summary', true) ?: null,
        'SignedBy'=>memo_text($d['signedBy'] ?? null, 2, 150, 'name of who signed it'), 'IssuedOn'=>$issued, 'EffectiveOn'=>$eff, 'DueOn'=>$due, 'ExpiresOn'=>$exp,
        'IsPinned'=>!empty($d['pinned']) && $d['pinned'] !== 'false' ? 1 : 0];
}
/** Active accounts the memo is addressed to (for the notification and the read report). */
function memo_audience_users(bool $forAll, array $offices): array {
    if ($forAll) return og_all("SELECT id, username, full_name, UPPER(LTRIM(RTRIM(ISNULL(office_ab,N'')))) AS office FROM dbo.og_users WHERE status=N'active' AND login_allowed=1");
    if (!$offices) return [];
    $marks = implode(',', array_fill(0, count($offices), '?'));
    return og_all("SELECT id, username, full_name, UPPER(LTRIM(RTRIM(office_ab))) AS office FROM dbo.og_users WHERE status=N'active' AND login_allowed=1 AND UPPER(LTRIM(RTRIM(office_ab))) IN ($marks)", $offices);
}
function memo_create(array $user, array $d): array {
    memo_write_guard();
    if (!pgr_module_allowed($user, 'memos_post')) og_fail('Posting office issuances is turned off for your account. Ask an administrator if you need it.', 403);
    $office = memo_office($user);
    if ($office === '') og_fail('Your account has no office on record, so it cannot post issuances. Ask HR or IT to set your office.', 403);
    $type = is_string($d['type'] ?? null) ? $d['type'] : '';
    if (!isset(MEMO_TYPES[$type])) og_fail('Choose the type of issuance.', 422);
    $no = memo_text($d['no'] ?? null, 1, 60, 'issuance number');
    $det = memo_details($d);
    [$forAll, $offices] = memo_audience($d);
    $fileId = is_string($d['fileId'] ?? null) ? strtolower($d['fileId']) : '';
    if (!preg_match('/^[a-f0-9]{8}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{4}-[a-f0-9]{12}$/D', $fileId)) og_fail('Upload the signed issuance as PDF first.', 422);
    $uid = memo_uid($user);
    $id = og_tx(function () use ($uid, $office, $type, $no, $det, $forAll, $offices, $fileId) {
        $f = og_one('SELECT Id FROM '.memo_t('WS_MemoFiles').' WITH (UPDLOCK, HOLDLOCK) WHERE Id=? AND UploadedBy=? AND IsComplete=1 AND Deleted=0 AND MemoId IS NULL', [$fileId, $uid]);
        if (!$f) og_fail('The PDF was not found or is still uploading. Choose the file again.', 409);
        if (og_one('SELECT TOP (1) Id FROM '.memo_t('WS_Memos').' WITH (UPDLOCK, HOLDLOCK) WHERE IssuingOffice=? AND MemoType=? AND MemoNo=? AND IsWithdrawn=0', [$office, $type, $no]))
            og_fail(memo_type_label($type).' No. '.$no.' of '.$office.' was already posted. Check the number, or withdraw the old one first.', 409);
        try {
            $id = (int)og_one('INSERT '.memo_t('WS_Memos').' (MemoType, MemoNo, Subject, Summary, IssuingOffice, SignedBy, IssuedOn, EffectiveOn, DueOn, ExpiresOn, IsPinned, ForAll, FileId, IsPublished, PostedBy)'
                .' OUTPUT INSERTED.Id AS id VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,1,?)',
                [$type, $no, $det['Subject'], $det['Summary'], $office, $det['SignedBy'], $det['IssuedOn'], $det['EffectiveOn'], $det['DueOn'], $det['ExpiresOn'], $det['IsPinned'], $forAll ? 1 : 0, $fileId, $uid])['id'];
        } catch (OgError $e) { throw $e; }
        catch (Throwable $e) {
            if (str_contains($e->getMessage(), 'UX_WS_Memos_No')) og_fail(memo_type_label($type).' No. '.$no.' of '.$office.' was already posted.', 409);
            throw $e;
        }
        foreach ($offices as $o) og_exec('INSERT '.memo_t('WS_MemoTargets').' (MemoId, OfficeAb) VALUES (?,?)', [$id, $o]);
        og_exec('UPDATE '.memo_t('WS_MemoFiles').' SET MemoId=? WHERE Id=?', [$id, $fileId]);
        og_audit($uid, null, 'memo_post', null, ['memo'=>$id, 'type'=>$type, 'no'=>$no, 'office'=>$office, 'forAll'=>$forAll, 'offices'=>$offices, 'file'=>$fileId] + $det);
        $who = array_map(fn($r) => (int)$r['id'], memo_audience_users($forAll, $offices));
        if ($who) notify_event('memo_new', [['users', $who]], $id, 'memos/'.$id, $uid);
        return $id;
    });
    return memo_get($user, $id);
}
/** Correct the details (subject, summary, signed by, dates, pin, expiry). Type, number, audience and PDF never change here. */
function memo_update(array $user, int $id, array $d): array {
    memo_write_guard();
    $det = memo_details($d);
    og_tx(function () use ($user, $id, $det) {
        $m = memo_visible_row($user, $id, true);
        if (!memo_can_manage($user, $m)) og_fail('Only the issuing office ('.$m['IssuingOffice'].') can correct this issuance.', 403);
        $before = array_intersect_key($m, $det);
        og_exec('UPDATE '.memo_t('WS_Memos').' SET Subject=?, Summary=?, SignedBy=?, IssuedOn=?, EffectiveOn=?, DueOn=?, ExpiresOn=?, IsPinned=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?',
            [$det['Subject'], $det['Summary'], $det['SignedBy'], $det['IssuedOn'], $det['EffectiveOn'], $det['DueOn'], $det['ExpiresOn'], $det['IsPinned'], memo_uid($user), $id]);
        og_audit(memo_uid($user), null, 'memo_update', ['memo'=>$id] + $before, ['memo'=>$id] + $det);
    });
    return memo_get($user, $id);
}
function memo_withdraw(array $user, int $id): void {
    memo_write_guard();
    og_tx(function () use ($user, $id) {
        $m = memo_visible_row($user, $id, true);
        if (!memo_can_manage($user, $m)) og_fail('Only the issuing office ('.$m['IssuingOffice'].') can withdraw this issuance.', 403);
        og_exec('UPDATE '.memo_t('WS_Memos').' SET IsWithdrawn=1, WithdrawnBy=?, WithdrawnAt=SYSUTCDATETIME() WHERE Id=?', [memo_uid($user), $id]);
        og_audit(memo_uid($user), null, 'memo_withdraw', null, ['memo'=>$id, 'type'=>$m['MemoType'], 'no'=>$m['MemoNo'], 'office'=>$m['IssuingOffice']]);
    });
}
/** "I have read this": one row per memo and person; pressing it again keeps the first time. */
function memo_read(array $user, int $id): array {
    memo_write_guard();
    $uid = memo_uid($user);
    og_tx(function () use ($user, $id, $uid) {
        memo_visible_row($user, $id);
        og_exec('IF NOT EXISTS (SELECT 1 FROM '.memo_t('WS_MemoReads').' WITH (UPDLOCK, HOLDLOCK) WHERE MemoId=? AND UserId=?) INSERT '.memo_t('WS_MemoReads').' (MemoId, UserId) VALUES (?,?)', [$id, $uid, $id, $uid]);
    });
    $r = og_one('SELECT ReadAt FROM '.memo_t('WS_MemoReads').' WHERE MemoId=? AND UserId=?', [$id, $uid]);
    return ['readAt'=>memo_utc($r['ReadAt'] ?? null)];
}
/** Who it is addressed to and who has read it, per office (issuing office's posters and administrators only). */
function memo_report(array $user, int $id): array {
    $m = memo_visible_row($user, $id);
    if (!memo_can_manage($user, $m)) og_fail('Only the issuing office ('.$m['IssuingOffice'].') can see who has read this issuance.', 403);
    $offices = array_column(og_all('SELECT OfficeAb FROM '.memo_t('WS_MemoTargets').' WHERE MemoId=?', [$id]), 'OfficeAb');
    $people = memo_audience_users(!empty($m['ForAll']), $offices);
    $reads = [];
    foreach (og_all('SELECT UserId, ReadAt FROM '.memo_t('WS_MemoReads').' WHERE MemoId=?', [$id]) as $r) $reads[(int)$r['UserId']] = memo_utc($r['ReadAt']);
    $groups = [];
    foreach ($people as $p) {
        $o = (string)$p['office'] !== '' ? (string)$p['office'] : 'No office on record';
        $groups[$o][] = ['id'=>(int)$p['id'], 'name'=>trim((string)($p['full_name'] ?? '')) ?: (string)$p['username'], 'readAt'=>$reads[(int)$p['id']] ?? null];
    }
    ksort($groups);
    $out = []; $read = 0;
    foreach ($groups as $o => $list) {
        usort($list, fn($a, $b) => [$a['readAt'] === null ? 0 : 1, $a['name']] <=> [$b['readAt'] === null ? 0 : 1, $b['name']]);
        $n = count(array_filter($list, fn($x) => $x['readAt'] !== null)); $read += $n;
        $out[] = ['office'=>$o, 'addressed'=>count($list), 'read'=>$n, 'people'=>$list];
    }
    $outside = count(array_diff_key($reads, array_flip(array_map(fn($p) => (int)$p['id'], $people))));   // e.g. the issuing office's own staff, or people since moved
    return ['memo'=>['id'=>$id, 'typeLabel'=>memo_type_label((string)$m['MemoType']), 'no'=>(string)$m['MemoNo'], 'subject'=>(string)$m['Subject'], 'office'=>(string)$m['IssuingOffice']],
        'addressed'=>count($people), 'read'=>$read, 'readOutside'=>$outside, 'offices'=>$out];
}
