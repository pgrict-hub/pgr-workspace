<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__.'/common.php';

function h(mixed $value): string { return og_html((string)$value); }

function ca_field(string $label, string $key, array $data, int $max, string $type = 'text', bool $required = false): void {
    ?><label><?=h($label)?><input type="<?=h($type)?>" name="<?=h($key)?>" value="<?=h($data[$key] ?? '')?>" maxlength="<?=$max?>" <?=$required?'required':''?>></label><?php
}

function ca_checks(int $benefits): void {
    foreach (CA_BENEFITS as $bit => $label) {
        ?><label class="check"><input type="checkbox" name="benefit_<?=$bit?>" value="1" <?=($benefits & $bit)?'checked':''?>> <?=h($label)?></label><?php
    }
}

function ca_range(string $start, string $end): string {
    $a = strtotime($start); $b = strtotime($end);
    if (!$a || !$b) return trim($start.' to '.$end);
    if ($start === $end) return date('M j, Y', $a);
    if (date('Y-m', $a) === date('Y-m', $b)) return date('M j', $a)."\u{2013}".date('j, Y', $b);
    if (date('Y', $a) === date('Y', $b)) return date('M j', $a)." \u{2013} ".date('M j, Y', $b);
    return date('M j, Y', $a)." \u{2013} ".date('M j, Y', $b);
}

/** v4.8.2: whether the person has a digital certificate (P12) on file in My Profile. */
function ca_has_p12(int $uid): bool {
    try { return pgr_cert_installed() && (bool)og_one('SELECT TOP (1) 1 AS x FROM dbo.PGR_UserCertificates WHERE UserId=?', [$uid]); }
    catch (Throwable $e) { return false; }
}

function ca_hidden(string $csrf, ?array $event): void {
    ?><input type="hidden" name="csrf" value="<?=h($csrf)?>">
    <input type="hidden" name="event_id" value="<?=h($event['id'] ?? '')?>">
    <input type="hidden" name="revision" value="<?=h($event['revision'] ?? '')?>"><?php
}

$shellRequest = ($_SERVER['HTTP_X_CA_SHELL'] ?? '') === '1';
$error = '';
$events = $people = $offices = $signers = [];
$event = $edit = null;
$ready = $owner = $isNew = false;
$id = 0;
try {
    $user = ca_account();
    $uid = (int)$user['id'];
    $csrf = $_SESSION[og_sk('og_csrf')];
    $post = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';
    if ($post && empty($_POST) && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) {
        og_fail('PHP rejected the upload before the form could be read. Apply the attendance upload settings and retry.', 413);
    }
    if ($post) og_csrf($_POST);
    og_release_session();
    $id = isset($_GET['event']) ? og_id($_GET['event']) : 0;
    if ($id) $event = ca_event($id, $uid);
    $isNew = !$id && (isset($_GET['new']) || ($post && ($_POST['action'] ?? '') === 'save-event'));
    if ($post) {
        try {
            $saved = ca_save($_POST, $uid);
            if ($shellRequest) {
                header('Content-Type: application/json; charset=utf-8');
                echo og_json(['saved_event'=>$saved]);
                exit;
            }
            header('Location: index.php?event='.$saved, true, 303);
            exit;
        } catch (OgError $e) {
            $error = $e->getMessage();
        }
    }
    $events = og_all('SELECT e.id,e.title,e.office,e.venue,e.start_date,e.end_date,e.owner_id,e.signer_id,(SELECT COUNT(*) FROM dbo.CA_Attendees a WHERE a.event_id=e.id) AS attendees FROM dbo.CA_Events e WHERE e.owner_id=? OR e.signer_id=? ORDER BY e.start_date DESC, e.id DESC', [$uid, $uid]);
    $owner = !$event || (int)$event['owner_id'] === $uid;
    if ($owner) {
        $signers = og_all("SELECT id,full_name,position FROM dbo.og_users WHERE status='active' AND login_allowed=1 AND NULLIF(LTRIM(RTRIM(position)), '') IS NOT NULL ORDER BY full_name,id");
        $offices = og_all("SELECT DISTINCT department FROM dbo.og_users WHERE status='active' AND NULLIF(LTRIM(RTRIM(department)), '') IS NOT NULL ORDER BY department");
    }
    if ($event) {
        $people = og_all('SELECT * FROM dbo.CA_Attendees WHERE event_id=? ORDER BY full_name,id', [$id]);
        if ($owner && isset($_GET['attendee'])) {
            $personId = og_id($_GET['attendee']);
            foreach ($people as $person) {
                if ((int)$person['id'] === $personId) $edit = $person;
            }
            if (!$edit) og_fail('Attendee was not found.', 404);
        }
    }
    $ready = true;
} catch (Throwable $e) {
    og_release_session();
    if (!$shellRequest && $e instanceof OgError && $e->status === 401) {
        header('Location: ../index.php');
        exit;
    }
    http_response_code($e instanceof OgError ? $e->status : 500);
    $error = $e instanceof OgError ? $e->getMessage() : 'Certificate of Attendance could not be opened.';
    if (!($e instanceof OgError)) error_log('CA index failure: '.get_class($e).' '.$e->getMessage());
}
$form = $event ?? ['office'=>$user['department'] ?? '', 'issue_date'=>date('Y-m-d'), 'issue_place'=>'Romblon, Romblon'];
$personForm = $edit ?? [];
if ($ready && $error !== '') {
    if (($_POST['action'] ?? '') === 'save-event') {
        $form = $_POST;
        $form['benefits'] = ca_benefits($_POST);
    } elseif (($_POST['action'] ?? '') === 'save-attendee') {
        $personForm = $_POST;
        $personForm['benefits'] = isset($_POST['override_benefits']) ? ca_benefits($_POST) : null;
    }
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Certificate of Attendance · PGR-WORKSPACE</title>
<link rel="icon" href="../assets/logo.png">
<link rel="stylesheet" href="../assets/tokens.css"><link rel="stylesheet" href="attendance.css">
<script defer src="attendance.js?v=8"></script>
</head>
<body>
<header class="top"><a href="../dashboard.php">PGR-WORKSPACE</a><a href="../dashboard.php#profile">My Profile · Signature &amp; Certificate</a></header>
<main data-ca-module>
<div class="heading"><div><?php if ($id || $isNew): ?><a class="ca-back" href="index.php">&larr; All events</a><?php endif; ?><h1>Certificate of Attendance</h1></div>
<?php if (!$isNew): ?><a class="button primary ca-new" href="index.php?new=1">New event</a><?php endif; ?></div>
<?php if ($error !== ''): ?><p class="error" role="alert"><?=h($error)?></p><?php endif; ?>
<?php if ($ready && !$id && !$isNew):
$today = date('Y-m-d');
$stat = ['events'=>count($events), 'active'=>0, 'people'=>0, 'sign'=>0];
foreach ($events as $item) {
    $stat['people'] += (int)$item['attendees'];
    if (substr((string)$item['end_date'], 0, 10) >= $today) $stat['active']++;
    if ((int)$item['signer_id'] === $uid) $stat['sign']++;
}
?>
<div class="ca-stats">
<div class="ca-stat"><span>Events</span><strong><?=$stat['events']?></strong></div>
<div class="ca-stat"><span>Ongoing and upcoming</span><strong><?=$stat['active']?></strong></div>
<div class="ca-stat"><span>Attendees recorded</span><strong><?=$stat['people']?></strong></div>
<div class="ca-stat"><span>Assigned to you to sign</span><strong><?=$stat['sign']?></strong></div>
</div>
<section class="panel">
<div class="ca-list-head"><h2>Events</h2>
<?php if ($events): ?><input type="search" id="ca-search" placeholder="Search title, office or venue" aria-label="Search events"><?php endif; ?>
</div>
<?php if (!$events): ?>
<div class="ca-empty"><p>No events yet. Create an event, add its attendees, then generate their certificates.</p><a class="button primary" href="index.php?new=1">New event</a></div>
<?php else: ?>
<div class="table-wrap"><table class="ca-events">
<thead><tr><th>Event</th><th>Dates</th><th>Status</th><th class="num">Attendees</th><th>Your role</th></tr></thead>
<tbody>
<?php foreach ($events as $item):
$s = substr((string)$item['start_date'], 0, 10); $e = substr((string)$item['end_date'], 0, 10);
$status = $e < $today ? 'Completed' : ($s > $today ? 'Upcoming' : 'Ongoing');
$role = (int)$item['owner_id'] === $uid ? ((int)$item['signer_id'] === $uid ? 'Organizer and signatory' : 'Organizer') : 'Signatory';
?>
<tr data-search="<?=h(strtolower($item['title'].' '.$item['office'].' '.$item['venue']))?>">
<td><a class="ca-title" href="?event=<?=(int)$item['id']?>"><?=h($item['title'])?></a><small><?=h($item['office'])?><?=$item['venue'] ? " \u{2014} ".h($item['venue']) : ''?></small></td>
<td class="nowrap"><?=h(ca_range($s, $e))?></td>
<td><span class="ca-badge ca-<?=strtolower($status)?>"><?=$status?></span></td>
<td class="num"><?=(int)$item['attendees']?></td>
<td><?=$role?></td>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<p class="muted" id="ca-noresult" hidden>No events match your search.</p>
<?php endif; ?>
</section>
<?php elseif ($ready): ?>
<div class="layout">
<aside class="panel">
<h2><a href="index.php">Events</a></h2>
<?php if (!$events): ?><p>No events yet.</p><?php endif; ?>
<?php foreach ($events as $item): ?>
<a class="event" href="?event=<?=(int)$item['id']?>" <?=((int)$item['id']===$id)?'aria-current="page"':''?>>
<strong><?=h($item['title'])?></strong><small><?=h($item['office'])?> · <?=h($item['start_date'])?></small>
</a>
<?php endforeach; ?>
</aside>
<div class="sections">
<section class="panel">
<h2><?=h($event['title'] ?? 'New event')?></h2>
<?php if ($owner): ?>
<form method="post" enctype="multipart/form-data">
<?php ca_hidden($csrf, $event); ?>
<input type="hidden" name="action" value="save-event">
<div class="grid">
<?php ca_field('Event title', 'title', $form, 240, 'text', true); ?>
<label>Issuing office<input name="office" list="offices" required maxlength="180" value="<?=h($form['office'] ?? '')?>"></label>
<datalist id="offices"><?php foreach ($offices as $office): ?><option value="<?=h($office['department'])?>"></option><?php endforeach; ?></datalist>
<div class="wide"><?php ca_field('Venue and full address', 'venue', $form, 250, 'text', true); ?></div>
<?php ca_field('Event start date', 'start_date', $form, 10, 'date', true);
ca_field('Event end date', 'end_date', $form, 10, 'date', true);
ca_field('Issuance date', 'issue_date', $form, 10, 'date', true);
ca_field('Issuance place', 'issue_place', $form, 150, 'text', true); ?>
</div>
<fieldset><legend>Accommodation and meals</legend><div class="checks"><?php ca_checks((int)($form['benefits'] ?? 0)); ?></div></fieldset>
<fieldset><legend>Manual signatory</legend>
<label class="check"><input type="checkbox" name="manual" value="1" <?=!empty($event['manual_name'])?'checked':''?>> Use manual signatory</label>
<?php ca_field('Signatory name', 'manual_name', $event ?? [], 180); ca_field('Position', 'manual_position', $event ?? [], 180); ?>
<label>P12/PFX certificate<input type="file" name="manual_p12" accept=".p12,.pfx"></label>
<label>Certificate password for upload<input type="password" name="upload_password" autocomplete="off"></label>
<label>Signature image (PNG or JPEG)<input type="file" name="manual_image" accept=".png,.jpg,.jpeg"></label>
<p class="muted">Saved uploads are retained when these fields are left empty. Maximum combined upload size is 5 MB.</p>
</fieldset><fieldset><legend>Workspace signatory</legend>
<p class="muted">Choose one signatory. Click the box, then type a name or position.</p>
<div class="signers" id="signers">
<?php $selectedSigner = $event ? [(string)$event['signer_id']] : [];
if (isset($form['signer_id']) && is_array($form['signer_id'])) $selectedSigner = $form['signer_id']; ?>
<?php foreach ($signers as $signer): ?>
<label class="check"><input type="checkbox" name="signer_id[]" value="<?=(int)$signer['id']?>"
<?=in_array((string)$signer['id'], $selectedSigner, true)?'checked':''?>>
<span><?=h($signer['full_name'])?> <small><?=h($signer['position'])?></small></span></label>
<?php endforeach; ?>
</div></fieldset>
<p class="muted">The selected signatory can open this event and apply their own signature.</p>
<button class="primary">Save event</button>
</form>
<?php else: ?>
<p><?=h($event['office'])?> · <?=h($event['venue'])?></p>
<p><?=h($event['start_date'])?> to <?=h($event['end_date'])?></p>
<?php endif; ?>
</section>
<?php if ($event): ?>
<section class="panel">
<h2>Attendees</h2>
<?php if ($owner): ?>
<details <?=($edit || ($error && ($_POST['action'] ?? '') === 'save-attendee') || !$people)?'open':''?>>
<summary><?= $edit ? 'Edit attendee' : 'Add attendee' ?></summary>
<form method="post" enctype="multipart/form-data">
<?php ca_hidden($csrf, $event); ?>
<input type="hidden" name="attendee_id" value="<?=h($edit['id'] ?? '')?>">
<div class="grid">
<?php ca_field('Full name', 'full_name', $personForm, 180, 'text', true);
ca_field('Office, agency, company, or organization', 'organization', $personForm, 180, 'text', true);
ca_field('Mobile No.', 'mobile', $personForm, 40, 'tel');
ca_field('Email', 'email', $personForm, 254, 'email'); ?>
<label>Sex<select name="sex"><option value="">Choose an option</option>
<?php foreach (CA_SEX as $sex): ?><option <?=($sex===($personForm['sex'] ?? ''))?'selected':''?>><?=h($sex)?></option><?php endforeach; ?>
</select></label>
</div>
<fieldset><legend>Attendance dates</legend>
<p class="muted">Leave both dates blank to use the event dates.</p>
<div class="grid"><?php ca_field('Attendee start date', 'start_date', $personForm, 10, 'date'); ca_field('Attendee end date', 'end_date', $personForm, 10, 'date'); ?></div>
</fieldset>
<fieldset><legend>Accommodation and meals</legend>
<label class="check"><input type="checkbox" name="override_benefits" value="1" <?=isset($personForm['benefits'])?'checked':''?>> Override event defaults for this attendee</label>
<div class="checks"><?php ca_checks((int)($personForm['benefits'] ?? $event['benefits'])); ?></div>
</fieldset>
<div class="actions">
<button class="primary" name="action" value="save-attendee">Save attendee</button>
<?php if ($edit): ?>
<button type="submit" name="action" value="remove-attendee" formnovalidate data-confirm="Remove this attendee?">Remove attendee</button>
<a href="?event=<?=$id?>">Cancel</a>
<?php endif; ?>
</div>
</form>
</details>
<?php endif; ?>
<?php if ($people): ?>
<?php
$isSigner = (int)$event['signer_id'] === $uid;
$manualSigner = !empty($event['manual_name']);
$hasP12 = $isSigner && ($manualSigner ? !empty($event['manual_p12']) : ca_has_p12($uid));
?>
<form method="post" action="pdf.php" target="_blank" id="certificate-form"<?=$hasP12?' data-p12="1"':''?>>
<?php ca_hidden($csrf, $event); ?>
<div class="table-wrap"><table>
<thead><tr><th><input type="checkbox" id="select-all" aria-label="Select all attendees"></th><th>Name and organization</th><th>Attendance dates</th><?php if ($owner): ?><th>Contact and sex</th><th>Actions</th><?php endif; ?></tr></thead>
<tbody>
<?php foreach ($people as $person): ?>
<tr>
<td><input type="checkbox" name="attendees[]" value="<?=(int)$person['id']?>" aria-label="<?=h('Select '.$person['full_name'])?>"></td>
<td><strong><?=h($person['full_name'])?></strong><small><?=h($person['organization'])?></small></td>
<td><?=h($person['start_date'] ?? $event['start_date'])?> to <?=h($person['end_date'] ?? $event['end_date'])?></td>
<?php if ($owner): ?><td><?=h($person['mobile'])?><small><?=h($person['email'])?></small><small><?=h($person['sex'])?></small></td><td><a href="?event=<?=$id?>&amp;attendee=<?=(int)$person['id']?>">Edit</a></td><?php endif; ?>
</tr>
<?php endforeach; ?>
</tbody></table></div>
<p class="muted" id="selection-message" aria-live="polite">Select the attendees whose certificates you want to generate.</p>
<?php if ($isSigner): ?>
<?php
$hasImage = $manualSigner ? !empty($event['manual_image']) : !empty(pgr_signature_state($user)['has']);
?>
<fieldset><legend>Your signature</legend>
<label class="check"><input type="checkbox" name="use_image" value="1" <?=$hasImage?'checked':''?>> Include the signature image in the preview and PDF</label>
<?php if ($hasP12): ?>
<p class="muted">Your digital certificate (P12) is on file. Printing or downloading asks for its password, then signs the PDF digitally and shows the certificate issuer below your name.</p>
<?php else: ?>
<p class="muted">No digital certificate (P12) is on file<?=$manualSigner?' for the manual signatory of this event':''?>, so the PDF is not signed digitally. <?=$manualSigner?'Upload the P12 in the event above.':'Upload it in My Profile, under Signature &amp; Certificate.'?></p>
<?php endif; ?>
</fieldset>
<?php endif; ?>
<div class="actions">
<button class="primary" name="mode" value="preview">Preview &amp; print A4</button>
<button name="mode" value="download">Download PDF</button>
</div>
</form>
<?php if ($hasP12): ?>
<dialog id="ca-sign-dialog" class="ca-dialog" aria-labelledby="ca-sign-title">
<h2 id="ca-sign-title">Sign the certificates</h2>
<p>Enter the password of your digital certificate (P12). It is used once to sign the PDF and is not stored.</p>
<label>Certificate password<input type="password" id="ca-sign-password" maxlength="256" autocomplete="off"></label>
<p class="error" id="ca-sign-error" role="alert" hidden></p>
<div class="actions"><button type="button" class="primary" id="ca-sign-go">Sign and continue</button><button type="button" id="ca-sign-cancel">Cancel</button><button type="button" id="ca-sign-plain">Continue without digital signature</button></div>
</dialog>
<?php endif; ?>
<?php endif; ?>
</section>
<?php endif; ?>
</div></div>
<?php endif; ?>
</main>
</body>
</html>
