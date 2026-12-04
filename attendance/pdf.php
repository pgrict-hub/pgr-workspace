<?php
declare(strict_types=1);
ini_set('display_errors', '0');
require_once __DIR__.'/common.php';
require_once dirname(__DIR__).'/app/signatures.php';

function ca_range(string $start, string $end): string {
    $a = new DateTimeImmutable($start);
    $b = new DateTimeImmutable($end);
    if ($start === $end) return $a->format('F j, Y');
    if ($a->format('Y-m') === $b->format('Y-m')) return $a->format('F j').'–'.$b->format('j, Y');
    return $a->format($a->format('Y') === $b->format('Y') ? 'F j' : 'F j, Y').' – '.$b->format('F j, Y');
}

try {
    if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') og_fail('Select attendees in the event first.', 405);
    $user = ca_account();
    og_csrf($_POST);
    og_release_session();

    $uid = (int)$user['id'];
    $eventId = og_id($_POST['event_id'] ?? null);
    $revision = og_id($_POST['revision'] ?? null);
    $selected = $_POST['attendees'] ?? [];
    if (!is_array($selected) || !$selected || count($selected) > 250) {
        og_fail('Select between 1 and 250 attendees per PDF.');
    }
    $ids = array_values(array_unique(array_map('og_id', $selected)));
    $marks = implode(',', array_fill(0, count($ids), '?'));
    [$event, $attendees] = og_tx(function () use ($eventId, $uid, $revision, $marks, $ids) {
        $event = ca_event($eventId, $uid, true);
        if ((int)$event['revision'] !== $revision) {
            og_fail('The event changed. Reload it and select the attendees again.', 409);
        }
        $attendees = og_all("SELECT * FROM dbo.CA_Attendees WHERE event_id=? AND id IN ($marks) ORDER BY full_name, id", [$eventId, ...$ids]);
        return [$event, $attendees];
    });
    if (count($attendees) !== count($ids)) og_fail('An attendee is no longer available. Reload the event.', 409);
    $manual = !empty($event['manual_name']);
    $signer = $manual ? ['id'=>$event['owner_id'], 'full_name'=>$event['manual_name'], 'position'=>$event['manual_position']] : ca_signer((int)$event['signer_id']);
    $mode = $_POST['mode'] ?? 'preview';
    if (!in_array($mode, ['preview', 'download', 'sign', 'sign-preview'], true)) og_fail('Choose a valid PDF action.');
    $signPdf = in_array($mode, ['sign', 'sign-preview'], true);
    $image = null;
    $keys = [];
    if ($signPdf || isset($_POST['use_image'])) {
        if ($uid !== (int)$signer['id']) og_fail('Only the selected signatory can apply their signature.', 403);
        if (isset($_POST['use_image'])) {
            if ($manual) {
                $bytes = base64_decode($event['manual_image'] ?? '', true);
                if (!$bytes) og_fail('Upload a signature image in the event first.');
                $image = ['bytes'=>$bytes, 'mime'=>getimagesizefromstring($bytes)['mime']];
            } else {
            $actor = wf_actor($user);
            $signature = wf_signature_status($actor);
            if (!$signature['has']) og_fail('Upload your signature image in My Profile first.');
            $image = pgr_signature_own_open($actor, (string)$signature['id']);
            }
        }
        if ($signPdf) {
            $password = $_POST['password'] ?? '';
            if (!is_string($password) || strlen($password) > 256) og_fail('Check the certificate password.');
            if (!$manual && !pgr_cert_installed()) og_fail(pgr_cert_setup_message(), 503);
            og_tx(function () use ($uid) {
                og_applock('pgr-cert-check', 4000);
                pgr_cert_audit($uid, $uid, 'cert_try', []);
                pgr_cert_throttle($uid);
            });
            $stored = $manual ? ['Sealed'=>$event['manual_p12']] : og_one('SELECT Sealed FROM dbo.PGR_UserCertificates WHERE UserId=?', [$uid]);
            $bytes = pgr_cert_unseal($stored['Sealed'] ?? null, $uid);
            if ($bytes === '') og_fail('Upload your digital certificate in My Profile first.');
            if (!@openssl_pkcs12_read($bytes, $keys, $password)
                || empty($keys['cert']) || empty($keys['pkey'])
                || !openssl_x509_check_private_key($keys['cert'], $keys['pkey'])) {
                pgr_cert_audit($uid, $uid, 'cert_failed', ['why'=>'password']);
                og_fail('The digital certificate could not be opened. Check its password.');
            }
            $cert = openssl_x509_parse($keys['cert']);
            if (!$cert || time() < $cert['validFrom_time_t'] || time() > $cert['validTo_time_t']
                || !pgr_cert_owner_match((string)$signer['full_name'], (string)($cert['subject']['CN'] ?? ''))) {
                og_fail('Upload a current digital certificate issued to your account.');
            }
            unset($bytes, $password, $_POST['password']);
        }
    }
    require_once dirname(__DIR__).'/lib/tcpdf/tcpdf.php';
    $pdf = new TCPDF('P', 'mm', 'A4', true, 'UTF-8', false);
    $pdf->setTitle('Certificate of Appearance');
    $pdf->setPrintHeader(false);
    $pdf->setPrintFooter(false);
    $pdf->SetMargins(25.4, 25.4, 25.4);
    $pdf->setCellPaddings(0, 0, 0, 0);
    $pdf->SetAutoPageBreak(false);
    if ($keys) $pdf->setSignature($keys['cert'], $keys['pkey'], '', '', 2, ['Name'=>$signer['full_name'], 'Reason'=>'Certificate of Appearance']);

    $audit = 'This certification is issued upon the request of the aforementioned individual in compliance with the standing auditing regulations as provided for under Republic Act No. 3847 duly implemented by COA No. 88-A for the purpose of establishing the evidence and duration of their appearance whereat, the truth of which is hereby vouchsafed and guaranteed by the undersigned.';
    foreach ($attendees as $person) {
        $pdf->AddPage();
        $pdf->setFontStretching(100);
        $pdf->setCellHeightRatio(1.15);
        $pdf->Image(__DIR__.'/seal.png', 28.31, 19.4, 26.46, 26.46, 'PNG');
        $pdf->SetXY(63.5, 26);
        $pdf->SetFont('charter', '', 11);
        $pdf->MultiCell(121, 4.8, "Republic of the Philippines\nProvincial Government of Romblon", 0, 'L');
        $pdf->SetXY(63.5, 36);
        $pdf->SetFont('charter', 'B', 14);
        $pdf->MultiCell(121, 5.6, mb_strtoupper($event['office'], 'UTF-8'), 0, 'L');
        $headerBottom = max(47, $pdf->GetY()+2);
        $pdf->SetLineWidth(0.265);
        $pdf->Line(25.4, $headerBottom, 184.6, $headerBottom);
        $pdf->SetY($headerBottom+10);
        $pdf->setFontStretching(100);
        $pdf->SetFont('charter', 'B', 20);
        $pdf->MultiCell(0, 8.1, 'CERTIFICATE OF APPEARANCE', 0, 'C');
        $pdf->Ln(6);
        $pdf->SetFont('charter', '', 12);
        $pdf->setCellHeightRatio(1.5);
        $range = ca_range($person['start_date'] ?? $event['start_date'], $person['end_date'] ?? $event['end_date']);
        $pdf->MultiCell(0, 6.35, "This is to certify that Mr./Ms. {$person['full_name']} of the {$person['organization']} has attended the {$event['title']} held at {$event['venue']} on $range.", 0, 'L');
        $pdf->Ln(2.82);
        $pdf->setCellHeightRatio(1.15);
        $pdf->MultiCell(0, 5.5, 'It is further certified that during the stay of the above-mentioned name, this office:', 0, 'L');
        $pdf->Ln(3);
        $pdf->SetFont('charter', 'B', 12);
        $pdf->setCellHeightRatio(1.067);
        $pdf->SetX(19.45);
        $pdf->Cell(114.65, 6, 'Particulars', 1, 0, 'C');
        $pdf->Cell(56.45, 6, 'Inclusive Dates', 1, 1, 'C');
        $benefits = (int)($person['benefits'] ?? $event['benefits']);
        $rows = [[0, 'Provided the following:'], [1, '   a. Hotel/Lodging Accommodation'], [0, '   b. Meals'],
            [2, '       • Breakfast'], [4, '       • Lunch'], [8, '       • Dinner']];
        foreach ($rows as [$bit, $label]) {
            $pdf->SetX(19.45);
            $pdf->SetFont('charter', $label === 'Provided the following:' ? 'B' : '', 12);
            $pdf->setCellPaddings(1.76, 0, 1.76, 0);
            $pdf->Cell(114.65, 6, $label, 1);
            $pdf->SetFont('zapfdingbats', '', 10);
            $pdf->Cell(56.45, 6, ($benefits & $bit) ? '4' : '', 1, 1, 'C');
        }
        $pdf->Ln(6);
        $pdf->setCellPaddings(0, 0, 0, 0);
        $pdf->setCellHeightRatio(1.5);
        $pdf->SetFont('charter', '', 12);
        $pdf->MultiCell(0, 5.5, $audit, 0, 'L');
        $pdf->Ln(5);
        $issue = new DateTimeImmutable($event['issue_date']);
        $pdf->setCellHeightRatio(1.15);
        $pdf->MultiCell(0, 5.5, 'Given this '.$issue->format('jS').' day of '.$issue->format('F Y').' at '.$event['issue_place'].'.', 0, 'L');
        $y = $pdf->GetY()+9;
        if ($image) {
            $pdf->Image('@'.$image['bytes'], 25.4, $y, 48, 18, $image['mime'] === 'image/png' ? 'PNG' : 'JPG', '', '', false, 300, '', false, false, 0, 'CM');
        }
        $pdf->SetY($y+20);
        $pdf->setCellHeightRatio(1.15);
        $pdf->SetFont('charter', 'B', 12);
        $pdf->MultiCell(0, 5.5, mb_strtoupper((string)$signer['full_name'], 'UTF-8'), 0, 'L');
        $pdf->SetFont('charter', '', 12);
        $pdf->MultiCell(0, 5.5, $signer['position'], 0, 'L');
        if ($keys) {
            $issuer = $cert['issuer']['CN'] ?? ($cert['issuer']['O'] ?? '');
            if (is_array($issuer)) $issuer = implode(', ', $issuer);
            $pdf->Ln(1);
            $pdf->SetFont('charter', '', 8);
            $pdf->MultiCell(0, 3.6, 'Digitally signed by '.(string)$cert['subject']['CN']
                ."\nCertificate issuer: ".(string)$issuer
                ."\nSigned: ".date('F j, Y g:i A').' (Philippine time)', 0, 'L');
        }
        if ($pdf->GetY() > 282) og_fail('The certificate text is too long for A4. Shorten the event or attendee details.');
        if ($keys && $pdf->getPage() === 1) $pdf->setSignatureAppearance(25.4, $y, 60, 30, 1);
    }
    $output = $pdf->Output('', 'S');
    if ($keys && !preg_match('/\/ByteRange\[0 \d+ \d+ \d+\].*?\/Contents\s*<30[0-9a-f]+>/si', $output)) {
        og_fail('The PDF signature could not be written.', 500);
    }
    og_audit($uid, (int)$signer['id'], $keys ? 'ca_pdf_signed' : 'ca_pdf_generated', null,
        ['event'=>(int)$event['id'], 'attendees'=>$ids, 'image'=>(bool)$image]);
    header('Content-Type: application/pdf');
    header('Content-Disposition: '.(in_array($mode, ['preview', 'sign-preview'], true) ? 'inline' : 'attachment').'; filename="Certificate-of-Appearance-'.(int)$event['id'].'.pdf"');
    echo $output;
} catch (Throwable $error) {
    og_release_session();
    http_response_code($error instanceof OgError ? $error->status : 500);
    header('Content-Type: text/plain; charset=utf-8');
    if (!($error instanceof OgError)) error_log('CA PDF failure: '.get_class($error));
    echo $error instanceof OgError ? $error->getMessage() : 'The certificate PDF could not be generated.';
}
