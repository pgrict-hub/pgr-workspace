<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0.6 — attachments and eSignature images of Leave and Travel requests.
 *
 * UPLOADS arrive in raw parts of at most 48 KB (the web server's request limit is 64 KB and is not changed): one request per
 * part, the details in the address, the CSRF token in a header — the same pattern as Chats and Projects. The kind of file is decided
 * from its CONTENT, never its name or the browser's claim: PDF, PNG or JPEG only. The whole file is checked again when the last
 * part arrives (size, content, image dimensions) and only then becomes visible; a half-sent file is never listed or served.
 * Attachments of a request are locked once it is submitted; an eSignature image belongs to its owner.
 * SERVING re-checks the request on every download (module of the endpoint, ownership or role at the request's step). Files are
 * sent with nosniff and a sandbox policy; a PDF is always a download.
 * SIGNATURE HONESTY: an uploaded signature IMAGE is recorded as "image". It is not a digital (P12) signature and is never labelled one.
 */
require_once __DIR__.'/wf_core.php';

const WF_FILE_KINDS = ['support', 'itinerary', 'travel_order', 'signature'];

/** The id of the person's current eSignature image when they chose to use it on this action; null when they sign by hand. */
function wf_signature_for(array $actor, array $d): ?string {
    if (!wf_flag($d, 'use_esig')) return null;
    $s = wf_one("SELECT TOP (1) id FROM dbo.portal_files WHERE employee_id=? AND kind='signature' AND deleted=0 AND is_complete=1 ORDER BY created_at DESC, id DESC", [(string)$actor['id']]);
    if (!$s) og_fail('Upload your eSignature image first, or untick “Use my eSignature” to sign by hand on the printed form.');
    return (string)$s['id'];
}
function wf_signature_status(array $actor): array {
    $s = wf_one("SELECT TOP (1) id, file_name, byte_size, created_at FROM dbo.portal_files WHERE employee_id=? AND kind='signature' AND deleted=0 AND is_complete=1 ORDER BY created_at DESC, id DESC", [(string)$actor['id']]);
    return ['has'=>(bool)$s, 'id'=>$s['id'] ?? null, 'file_name'=>$s['file_name'] ?? '', 'at'=>$s['created_at'] ?? '', 'note'=>'An eSignature image printed on a form. It is not a digital (P12) signature.'];
}
function wf_signature_delete(array $actor): void {
    wf_tx(function () use ($actor) {
        wf_exec("UPDATE dbo.portal_files SET deleted=1 WHERE employee_id=? AND kind='signature' AND deleted=0", [(string)$actor['id']]);
        wf_audit((string)$actor['id'], 'files', (string)$actor['id'], 'signature_delete');
    });
}

/** May the owner change attachments of this request now? Returns the locked request row. */
function wf_attachment_request(array $actor, string $kindOfRequest, int $id, string $fileKind): array {
    $r = wf_request($id, true);
    if ((string)$r['employee_id'] !== (string)$actor['id'] || (string)$r['kind'] !== $kindOfRequest) og_fail('Request not found.', 404);
    if (!in_array((string)$r['status'], ['draft', 'returned'], true) || wf_stage_of($r) === 'legacy_review') og_fail('Attachments are locked once a request is submitted. Withdraw it to edit it.', 409);
    if (in_array($fileKind, ['itinerary', 'travel_order'], true) && $kindOfRequest !== 'travel') og_fail('Choose a supporting document for a leave request.');
    return $r;
}
function wf_sniff(string $raw, bool $signature): string {
    $mime = (new finfo(FILEINFO_MIME_TYPE))->buffer($raw);
    $allowed = $signature ? ['image/png', 'image/jpeg'] : ['image/png', 'image/jpeg', 'application/pdf'];
    if (!in_array($mime, $allowed, true)) og_fail($signature ? 'Choose a PNG or JPEG image for your signature.' : 'Choose a PDF, PNG or JPEG file.');
    return $mime;
}
/**
 * One part of an upload. $q = ['kind', 'request_id', 'uploadId', 'index', 'total', 'name']; $raw = the part's bytes.
 * Returns ['done'=>false,'next'=>n] while parts are missing, or ['done'=>true,'file'=>{id,kind,file_name,mime,byte_size}] after the last.
 */
function wf_file_part(array $actor, string $requestKind, array $q, string $raw): array {
    $kind = wf_text($q, 'kind', 20, true, 'the file type');
    if (!in_array($kind, WF_FILE_KINDS, true)) og_fail('Invalid file type.');
    $key = (string)($q['uploadId'] ?? ''); if (!preg_match('/^[a-f0-9-]{36}$/i', $key)) og_fail('Invalid upload. Start it again.');
    $index = isset($q['index']) && ctype_digit((string)$q['index']) ? (int)$q['index'] : -1;
    $total = isset($q['total']) && ctype_digit((string)$q['total']) ? (int)$q['total'] : 0;
    $limit = $kind === 'signature' ? WF_SIGNATURE_LIMIT : WF_SUPPORT_LIMIT;
    $maxParts = (int)ceil($limit / WF_PART_BYTES) + 1;
    if ($total < 1 || $total > $maxParts || $index < 0 || $index >= $total) og_fail('Invalid upload. Start it again.');
    if ($raw === '' || strlen($raw) > WF_PART_BYTES) og_fail('The file part is empty or too large. Try again.', 413);
    if ($index < $total - 1 && strlen($raw) !== WF_PART_BYTES) og_fail('The file part has the wrong size. Start the upload again.', 400);
    $name = trim(basename(str_replace('\\', '/', (string)($q['name'] ?? '')))); if ($name === '' || mb_strlen($name) > 200 || preg_match('/[\x00-\x1F]/', $name)) og_fail('Check the file name (maximum 200 characters).');
    return wf_tx(function () use ($actor, $requestKind, $kind, $key, $index, $total, $raw, $name, $limit, $q) {
        $request = null;
        if ($kind !== 'signature') $request = wf_attachment_request($actor, $requestKind, (int)($q['request_id'] ?? 0), $kind);
        $row = wf_one('SELECT * FROM dbo.portal_files WITH (UPDLOCK, HOLDLOCK) WHERE upload_key=? AND employee_id=? AND is_complete=0 AND deleted=0', [$key, (string)$actor['id']]);
        if ($index === 0) {
            if ($row) wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE id=?', [$row['id']]);   // the same upload restarted
            wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE is_complete=0 AND deleted=0 AND created_at<?', [gmdate('Y-m-d H:i:s', time() - 21600)]);   // abandoned half-uploads
            if ($request) {
                $n = (int)(wf_one('SELECT COUNT(*) AS n FROM dbo.portal_files WHERE request_id=? AND deleted=0 AND is_complete=1', [(int)$request['id']])['n'] ?? 0);
                if ($n >= WF_MAX_FILES) og_fail('A request can hold up to '.WF_MAX_FILES.' attachments. Remove one first.', 409);
            }
            $mime = wf_sniff($raw, $kind === 'signature');
            $id = wf_uuid();
            wf_exec('INSERT dbo.portal_files(id, employee_id, request_id, kind, file_name, mime, data, byte_size, is_complete, parts_done, parts_total, upload_key) VALUES (?,?,?,?,?,?,?,?,0,0,?,?)',
                [$id, (string)$actor['id'], $request ? (int)$request['id'] : null, $kind, $name, $mime, '', 0, $total, $key]);
            $row = wf_one('SELECT * FROM dbo.portal_files WHERE id=?', [$id]);
        }
        if (!$row) og_fail('This upload expired. Start it again.', 409);
        if ($kind !== 'signature' && (int)($row['request_id'] ?? 0) !== (int)$request['id']) og_fail('Invalid upload.', 400);
        if ((string)$row['kind'] !== $kind || (int)$row['parts_total'] !== $total) og_fail('Invalid upload. Start it again.', 400);
        if ($index < (int)$row['parts_done']) return ['done'=>false, 'next'=>(int)$row['parts_done']];   // a retried part that already arrived
        if ($index !== (int)$row['parts_done']) og_fail('The file parts arrived out of order. Start the upload again.', 409);
        $size = (int)$row['byte_size'] + strlen($raw);
        if ($size > $limit) { wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE id=?', [$row['id']]); og_fail('The file is larger than '.intdiv($limit, 1048576).' MB.', 413); }
        wf_exec('UPDATE dbo.portal_files SET data=data+?, byte_size=?, parts_done=parts_done+1 WHERE id=?', [base64_encode($raw), $size, $row['id']]);
        if ($index < $total - 1) return ['done'=>false, 'next'=>$index + 1];
        // last part: the whole file is checked before it becomes visible
        $all = wf_one('SELECT data FROM dbo.portal_files WHERE id=?', [$row['id']]);
        $bytes = base64_decode((string)($all['data'] ?? ''), true);
        if ($bytes === false || $bytes === '' || strlen($bytes) !== $size) { wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE id=?', [$row['id']]); og_fail('The file did not arrive intact. Try again.', 400); }
        try {
            $mime = wf_sniff($bytes, $kind === 'signature');
            if (str_starts_with($mime, 'image/')) {
                $dim = @getimagesizefromstring($bytes);
                if (!$dim || $dim[0] > 6000 || $dim[1] > 6000 || $dim[0] * $dim[1] > 16000000) og_fail('The image dimensions are too large.');
            }
        } catch (OgError $e) { wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE id=?', [$row['id']]); throw $e; }
        if ($kind === 'signature') wf_exec("UPDATE dbo.portal_files SET deleted=1 WHERE employee_id=? AND kind='signature' AND deleted=0 AND is_complete=1", [(string)$actor['id']]);
        wf_exec('UPDATE dbo.portal_files SET is_complete=1, mime=?, sha256=? WHERE id=?', [$mime, hash('sha256', $bytes), $row['id']]);
        if ($request) {
            wf_exec('UPDATE dbo.portal_requests SET version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [(int)$request['id']]);
            wf_log($actor, $request, 'attach_file', $name);
        }
        wf_audit((string)$actor['id'], 'files', (string)$row['id'], 'upload', null, ['kind'=>$kind, 'request_id'=>$request ? (int)$request['id'] : null, 'file_name'=>$name, 'bytes'=>$size]);
        return ['done'=>true, 'file'=>['id'=>(string)$row['id'], 'kind'=>$kind, 'file_name'=>$name, 'mime'=>$mime, 'byte_size'=>$size]];
    });
}
function wf_file_delete(array $actor, string $requestKind, string $id): void {
    wf_tx(function () use ($actor, $requestKind, $id) {
        $f = wf_one('SELECT id, employee_id, request_id, kind, file_name FROM dbo.portal_files WITH (UPDLOCK, HOLDLOCK) WHERE id=? AND deleted=0', [$id]);
        if (!$f || (string)$f['employee_id'] !== (string)$actor['id'] || $f['request_id'] === null) og_fail('File not found.', 404);
        $r = wf_attachment_request($actor, $requestKind, (int)$f['request_id'], (string)$f['kind']);
        wf_exec('UPDATE dbo.portal_files SET deleted=1 WHERE id=?', [$id]);
        wf_exec('UPDATE dbo.portal_requests SET version=version+1, updated_at=SYSUTCDATETIME() WHERE id=?', [(int)$r['id']]);
        wf_log($actor, $r, 'remove_file', (string)$f['file_name']);
        wf_audit((string)$actor['id'], 'files', $id, 'delete');
    });
}
/** Bytes and headers of one file the person may see, or a 404 that does not say whether it exists. */
function wf_file_open(array $actor, string $requestKind, string $id, int $requestId = 0): array {
    if (!preg_match('/^[a-f0-9-]{36}$/i', $id)) og_fail('File not found.', 404);
    $f = wf_one('SELECT * FROM dbo.portal_files WHERE id=? AND is_complete=1', [$id]);
    if (!$f) og_fail('File not found.', 404);
    $ok = false;
    if ($f['request_id'] !== null) {
        if (!(int)$f['deleted']) { $r = wf_request((int)$f['request_id']); $ok = (string)$r['kind'] === $requestKind && wf_can_view($actor, $r); }
    } else {
        $own = (string)$f['employee_id'] === (string)$actor['id'];
        if ($own && !(int)$f['deleted']) $ok = true;
        else {
            // A printed form names its request (&r=): look only at that request's actions. Without it (an old link) fall back to the newest few uses of the image.
            $cands = $requestId > 0
                ? wf_all('SELECT TOP (1) request_id FROM dbo.portal_actions WHERE signature_id=? AND request_id=?', [$id, $requestId])
                : wf_all('SELECT DISTINCT TOP (20) request_id FROM dbo.portal_actions WHERE signature_id=? ORDER BY request_id DESC', [$id]);
            foreach ($cands as $a) {
                $r = wf_request((int)$a['request_id']);
                if ((string)$r['kind'] === $requestKind && wf_can_view($actor, $r)) { $ok = true; break; }
            }
        }
    }
    if (!$ok) og_fail('File not found.', 404);
    $raw = base64_decode((string)$f['data'], true);
    if ($raw === false) og_fail('File not found.', 404);
    return ['bytes'=>$raw, 'mime'=>(string)$f['mime'], 'name'=>(string)$f['file_name']];
}
