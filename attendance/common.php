<?php
declare(strict_types=1);
require_once dirname(__DIR__).'/app/signatures.php';

const CA_UPLOAD_MAX_BYTES = 5 * 1024 * 1024;

const CA_BENEFITS = [1=>'Hotel/Lodging Accommodation', 2=>'Breakfast', 4=>'Lunch', 8=>'Dinner'];
const CA_SEX = ['Female', 'Male', 'Intersex', 'Prefer not to say'];

function ca_date(array $data, string $key, bool $optional = false): ?string {
    $value = og_text($data, $key, 10, !$optional);
    if ($optional && $value === '') return null;
    if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $value, $parts)
        || !checkdate((int)$parts[2], (int)$parts[3], (int)$parts[1]) || (int)$parts[1] < 1900) {
        og_fail('Enter a valid date for '.str_replace('_', ' ', $key).'.');
    }
    return $value;
}

function ca_account(): array {
    og_headers();
    header('X-Robots-Tag: noindex, nofollow');
    $user = og_user();
    pgr_require_module($user, 'attendance');
    if (!ws_enabled()) og_fail('Set workspace_database in connection.php before opening Certificate of Attendance.', 503);
    if (empty(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.CA_Events', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.CA_Attendees', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ready")['ready'])) {
        og_fail('Ask IT to install database migration 063 for Certificate of Attendance.', 503);
    }
    if (empty(og_one("SELECT COL_LENGTH(N'dbo.CA_Events', N'manual_name') AS n")['n'])) og_fail('Run database/064_ca_manual_signatory.sql in PGR-WORKSPACE.', 503);
    return $user;
}

function ca_event(int $id, int $uid, bool $lock = false): array {
    $hint = $lock ? ' WITH (UPDLOCK, HOLDLOCK)' : '';
    $event = og_one("SELECT * FROM dbo.CA_Events".$hint." WHERE id=? AND (owner_id=? OR signer_id=?)", [$id, $uid, $uid]);
    if (!$event) og_fail('Event was not found or is unavailable to your account.', 404);
    return $event;
}

function ca_benefits(array $data): int {
    $mask = 0;
    foreach (CA_BENEFITS as $bit => $label) {
        if (($data['benefit_'.$bit] ?? '') === '1') $mask |= $bit;
    }
    return $mask;
}

function ca_signer(int $id): array {
    $signer = og_one("SELECT id, full_name, position FROM dbo.og_users WHERE id=? AND status='active' AND login_allowed=1", [$id]);
    if (!$signer || trim((string)$signer['position']) === '') {
        og_fail('Choose an active signatory whose Workspace profile has a position.');
    }
    return $signer;
}

function ca_save(array $data, int $uid): int {
    $id = ($data['event_id'] ?? '') === '' ? 0 : og_id($data['event_id']);
    return og_tx(function () use ($data, $uid, $id) {
        $event = $id ? ca_event($id, $uid, true) : null;
        if ($event && (int)$event['owner_id'] !== $uid) og_fail('Only the event creator can edit this event.', 403);
        if ($event && (int)$event['revision'] !== og_id($data['revision'] ?? null)) {
            og_fail('This event changed. Reload it before saving.', 409);
        }
        if (($data['action'] ?? '') === 'save-event') {
            $start = ca_date($data, 'start_date');
            $end = ca_date($data, 'end_date');
            $issue = ca_date($data, 'issue_date');
            if ($end < $start || $issue < $start) og_fail('Check the event dates and issuance date.');
            $manual = ($data['manual'] ?? '') === '1';
            $signers = $manual ? [$uid] : ($data['signer_id'] ?? []);
            if (!is_array($signers) || count($signers) !== 1) og_fail('Select one signatory.');
            $signer = $manual ? ['id'=>$uid] : ca_signer(og_id(reset($signers)));
            $values = [(int)$signer['id'], og_text($data, 'title', 240, true), og_text($data, 'office', 180, true),
                og_text($data, 'venue', 250, true), $start, $end, $issue,
                og_text($data, 'issue_place', 150, true), ca_benefits($data)];
            if (!$event) {
                $newId = (int)og_one('INSERT dbo.CA_Events(owner_id,signer_id,title,office,venue,start_date,end_date,issue_date,issue_place,benefits)
                    OUTPUT INSERTED.id VALUES(?,?,?,?,?,?,?,?,?,?)', [$uid, ...$values])['id'];
                ca_manual_save($newId, $uid, $data, null);
                return $newId;
            }
            if (og_one('SELECT TOP 1 id FROM dbo.CA_Attendees WHERE event_id=? AND (start_date < ? OR end_date > ?)', [$id, $start, $end])) {
                og_fail('Adjust attendee date overrides before narrowing the event dates.');
            }
            og_exec('UPDATE dbo.CA_Events SET signer_id=?,title=?,office=?,venue=?,start_date=?,end_date=?,issue_date=?,issue_place=?,benefits=?,revision=revision+1 WHERE id=?', [...$values, $id]);
            ca_manual_save($id, $uid, $data, $event);
            return $id;
        }
        if (!$event || !in_array($data['action'] ?? '', ['save-attendee', 'remove-attendee'], true)) {
            og_fail('Choose a valid event action.');
        }
        $attendee = ($data['attendee_id'] ?? '') === '' ? 0 : og_id($data['attendee_id']);
        if ($attendee && !og_one('SELECT id FROM dbo.CA_Attendees WHERE event_id=? AND id=?', [$id, $attendee])) {
            og_fail('Attendee was not found.', 404);
        }
        if ($data['action'] === 'remove-attendee') {
            if (!$attendee) og_fail('Choose an attendee to remove.');
            og_exec('DELETE FROM dbo.CA_Attendees WHERE event_id=? AND id=?', [$id, $attendee]);
        } else {
            $start = ca_date($data, 'start_date', true);
            $end = ca_date($data, 'end_date', true);
            if (($start === null) !== ($end === null) || ($start !== null && ($start < $event['start_date'] || $end > $event['end_date'] || $end < $start))) {
                og_fail('Enter both attendee dates within the event dates, or leave both blank.');
            }
            $email = og_text($data, 'email', 254);
            if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) og_fail('Enter a valid email address.');
            $sex = og_text($data, 'sex', 30);
            if ($sex !== '' && !in_array($sex, CA_SEX, true)) og_fail('Choose a valid sex option.');
            $values = [og_text($data, 'full_name', 180, true), og_text($data, 'organization', 180, true),
                og_text($data, 'mobile', 40), $email, $sex, $start, $end,
                ($data['override_benefits'] ?? '') === '1' ? ca_benefits($data) : null];
            if ($attendee) {
                og_exec('UPDATE dbo.CA_Attendees SET full_name=?,organization=?,mobile=?,email=?,sex=?,start_date=?,end_date=?,benefits=? WHERE event_id=? AND id=?', [...$values, $id, $attendee]);
            } else {
                og_exec('INSERT dbo.CA_Attendees(full_name,organization,mobile,email,sex,start_date,end_date,benefits,event_id) VALUES(?,?,?,?,?,?,?,?,?)', [...$values, $id]);
            }
        }
        og_exec('UPDATE dbo.CA_Events SET revision=revision+1 WHERE id=?', [$id]);
        return $id;
    });
}

function ca_manual_save(int $id, int $uid, array $data, ?array $event): void {
    if (($data['manual'] ?? '') !== '1') {
        og_exec('UPDATE dbo.CA_Events SET manual_name=NULL,manual_position=NULL,manual_p12=NULL,manual_image=NULL WHERE id=?', [$id]);
        return;
    }
    $name = og_text($data, 'manual_name', 180, true);
    $position = og_text($data, 'manual_position', 180, true);
    $same = $name === ($event['manual_name'] ?? '');
    $p12 = $same ? ($event['manual_p12'] ?? null) : null;
    $image = $same ? ($event['manual_image'] ?? null) : null;
    $totalBytes = 0;
    foreach (['manual_p12', 'manual_image'] as $field) {
        $upload = $_FILES[$field] ?? null;
        if ($upload && $upload['error'] !== UPLOAD_ERR_NO_FILE) {
            if ($upload['error'] !== UPLOAD_ERR_OK) og_fail('The upload was rejected or interrupted. Check the PHP upload limit and try again.', 413);
            $totalBytes += (int)$upload['size'];
        }
    }
    if ($totalBytes > CA_UPLOAD_MAX_BYTES) og_fail('The signature and P12 files exceed the combined 5 MB limit.', 413);
    foreach (['manual_p12', 'manual_image'] as $field) {
        $file = $_FILES[$field] ?? null;
        if (!$file || $file['error'] === UPLOAD_ERR_NO_FILE) continue;
        if ($file['error'] !== UPLOAD_ERR_OK || $file['size'] > CA_UPLOAD_MAX_BYTES || !is_uploaded_file($file['tmp_name'])) og_fail('Upload failed. The combined signature and P12 limit is 5 MB.');
        $bytes = file_get_contents($file['tmp_name']);
        if ($field === 'manual_p12') {
            pgr_cert_throttle($uid);
            pgr_cert_audit($uid, $uid, 'cert_try', []);
            pgr_cert_inspect($bytes, og_text($data, 'upload_password', 256), $name);
            $p12 = pgr_cert_seal($bytes, $uid);
        } else {
            $info = @getimagesizefromstring($bytes);
            if (!$info || !in_array($info['mime'], ['image/png','image/jpeg'], true) || $info[0] > 4000 || $info[1] > 4000) og_fail('Upload a PNG or JPEG signature up to 4000 pixels per side.');
            $image = base64_encode($bytes);
        }
    }
    og_exec('UPDATE dbo.CA_Events SET manual_name=?,manual_position=?,manual_p12=?,manual_image=? WHERE id=?', [$name,$position,$p12,$image,$id]);
}
