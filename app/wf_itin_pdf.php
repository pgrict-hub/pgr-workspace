<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.8.2 — the Itinerary of Travel as a PDF digitally signed with the signed-in person's P12 (PNPKI) certificate.
 *   - travel/itinerary_pdf.php (POST: csrf, id, password). Only a person who may read the request, and only for their own place on the
 *     form: Prepared by (the filer), I certify (the head of office) or Approved by (the Governor). Anybody else prints the unsigned page.
 *   - The certificate is the one kept sealed in My Profile (PGR_UserCertificates). The password is used once to open it and is never
 *     stored or logged; tries are counted and throttled as in the Certificate of Attendance (pgr_cert_throttle).
 *   - The person's signature image (My Profile) is placed on their line when they have one; the other lines carry the images applied
 *     in the approval steps, as on the printed page. Same watermark rule: nothing is final until the request is approved.
 */
require_once __DIR__.'/wf_print.php';
require_once __DIR__.'/signatures.php';

/** Which line of the Itinerary the person signs: 'prepared' | 'certify' | 'approve' | '' (none). Fills that line with their own name. */
function wf_itin_sign_role(array $actor, array $r, array &$sg): string {
    $me = (string)$actor['id'];
    if ($me === (string)$r['employee_id']) return 'prepared';
    if ($sg['certify']['action'] ? (string)$sg['certify']['action']['actor_id'] === $me : $sg['certify']['id'] === $me) return 'certify';
    if (!$sg['certify']['action']) {   // v4.14.0: anyone who may act at the Department Head step (the head, the old alternate or an approver of the office)
        $h = wf_resolve_head((string)$r['office_ab'], 'travel', wf_request_people($r));
        if ($h['ok'] && ($p = wf_head_person($h, $me))) { $sg['certify'] = ['id'=>$me, 'name'=>(string)$actor['full_name'], 'designation'=>(string)$p['designation'], 'action'=>null]; return 'certify'; }
    }
    if ($sg['approve']['action'] ? (string)$sg['approve']['action']['actor_id'] === $me : wf_has_role($me, 'governor')) {
        if (!$sg['approve']['action']) $sg['approve'] = ['id'=>$me, 'name'=>(string)$actor['full_name'], 'designation'=>'Provincial Governor', 'action'=>null];
        return 'approve';
    }
    return '';
}

/** The signed-in person's certificate, opened with the password: ['cert','pkey','extra','subject','issuer']. Throttled and audited. */
function wf_itin_open_cert(array $user, string $password): array {
    $uid = (int)$user['id'];
    if (strlen($password) > 256) og_fail('Check the certificate password.');
    if ($password === '') og_fail('Enter the password of your digital certificate.');
    if (!pgr_cert_installed()) og_fail(pgr_cert_setup_message(), 503);
    og_tx(function () use ($uid) {
        try { og_applock('pgr-cert-check', 4000); } catch (OgError $e) { og_fail('The certificate checker is busy. Try again in a moment.', 429); }
        pgr_cert_audit($uid, $uid, 'cert_try', ['doc'=>'itinerary']);
        pgr_cert_throttle($uid);
    });
    $stored = og_one('SELECT Sealed FROM dbo.PGR_UserCertificates WHERE UserId=?', [$uid]);
    $bytes = pgr_cert_unseal($stored['Sealed'] ?? null, $uid);
    if ($bytes === '') og_fail('Upload your digital certificate (P12) in My Profile first.');
    $keys = [];
    if (!@openssl_pkcs12_read($bytes, $keys, $password) || empty($keys['cert']) || empty($keys['pkey']) || !openssl_x509_check_private_key($keys['cert'], $keys['pkey'])) {
        pgr_cert_audit($uid, $uid, 'cert_failed', ['why'=>'password', 'doc'=>'itinerary']);
        og_fail('The digital certificate could not be opened. Check its password.', 422);
    }
    unset($bytes);
    $c = openssl_x509_parse($keys['cert']);
    if (!$c || time() < (int)$c['validFrom_time_t'] || time() > (int)$c['validTo_time_t']) og_fail('Your digital certificate is not valid today. Upload a current one in My Profile.', 422);
    if (!pgr_cert_owner_match((string)$user['full_name'], (string)($c['subject']['CN'] ?? ''))) og_fail('The digital certificate is not issued to your name. Upload your own certificate in My Profile.', 422);
    $issuer = $c['issuer']['CN'] ?? ($c['issuer']['O'] ?? '');
    return ['cert'=>$keys['cert'], 'pkey'=>$keys['pkey'], 'extra'=>array_values((array)($keys['extracerts'] ?? [])), 'subject'=>(string)($c['subject']['CN'] ?? ''), 'issuer'=>is_array($issuer) ? implode(', ', $issuer) : (string)$issuer];
}

/** The picture of a signature applied in an approval step (portal_files), or ''. */
function wf_itin_action_image(?array $action): string {
    $id = (string)($action['signature_id'] ?? '');
    if (!preg_match('/^[a-f0-9-]{36}$/i', $id)) return '';
    $f = wf_one('SELECT data FROM dbo.portal_files WHERE id=? AND is_complete=1 AND deleted=0', [$id]);
    $raw = $f ? base64_decode((string)$f['data'], true) : false;
    return $raw === false ? '' : $raw;
}

/** The signed PDF: ['bytes', 'name']. */
function wf_itin_pdf(array $actor, array $user, int $id, string $password): array {
    $r = wf_print_load($actor, 'travel', $id);
    $it = $r['payload']['itinerary'] ?? null;
    if (!is_array($it) || !wf_itin_rows_of($it)) og_fail('This travel request has no itinerary.', 404);
    $sg = wf_itin_signers($r);
    $role = wf_itin_sign_role($actor, $r, $sg);
    if ($role === '') og_fail('Only the employee who filed the request, the head of office or the Governor can sign this itinerary. Use Print to print it without a digital signature.', 403);
    $cert = wf_itin_open_cert($user, $password);
    $own = '';
    $state = wf_signature_status($actor);
    if (!empty($state['has'])) { try { $own = pgr_signature_own_open($actor, (string)$state['id'])['bytes']; } catch (OgError $e) { $own = ''; } }
    $images = ['prepared'=>wf_itin_action_image($sg['prepared']['action']), 'certify'=>wf_itin_action_image($sg['certify']['action']), 'approve'=>wf_itin_action_image($sg['approve']['action'])];
    if ($own !== '') $images[$role] = $own;
    $bytes = wf_itin_pdf_bytes($r, $it, $sg, $images, $role, $cert);
    wf_audit((string)$actor['id'], 'request', (string)$r['id'], 'print', null, ['doc'=>'itinerary', 'format'=>'pdf', 'signed'=>true, 'as'=>$role, 'status'=>$r['status'], 'revision'=>(int)$r['revision']]);
    return ['bytes'=>$bytes, 'name'=>'Itinerary of Travel '.wf_ref($r).'.pdf'];
}

/** Draws every traveller's page and signs the document. */
function wf_itin_pdf_bytes(array $r, array $it, array $sg, array $images, string $role, array $cert): string {
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);
    try {
        $pdf = wf_to_pdf_new('Itinerary of Travel '.wf_ref($r), wf_to_letterhead(), 'A4');
        $pdf->SetMargins(14, 12, 14); $pdf->SetAutoPageBreak(true, 12);
        $p = $r['payload']; $wm = wf_watermark($r);
        $purpose = trim((string)preg_replace('/^to\s+/i', '', trim((string)($p['purpose'] ?? ''))));
        $purpose = $purpose !== '' ? 'To '.$purpose : (string)($p['title_activity'] ?? '');
        $h = fn($v) => htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8');
        $box = null; $boxPage = 0;
        foreach (wf_itin_people($r) as $person) {
            $info = $it['people'][$person['key']] ?? ['sg'=>'', 'residence'=>''];
            $station = (string)($it['station'] ?? '');
            $pdf->AddPage();
            $first = $pdf->getPage();
            $rowsHtml = ''; $grand = 0; $prev = null;
            foreach (wf_itin_rows_of($it) as $x) {
                $date = (string)($x['date'] ?? ''); $new = $date !== $prev; $prev = $date;
                $fare = wf_itin_cents_of($x['transport'] ?? 0); $inc = wf_itin_cents_of($x['incidental'] ?? 0); $meal = wf_itin_cents_of($x['meals'] ?? 0); $lod = wf_itin_cents_of($x['lodging'] ?? 0);
                $sum = $fare + $inc + $meal + $lod; $grand += $sum;
                $rowsHtml .= '<tr nobr="true"><td align="center"><b>'.($new && $date !== '' ? $h(date('M j', (int)strtotime($date))) : '').'</b></td><td>'.$h($x['place'] ?? '').'</td>'
                    .'<td align="center">'.$h(wf_itin_ptime((string)($x['dep'] ?? ''))).'</td><td align="center">'.$h(wf_itin_ptime((string)($x['arr'] ?? ''))).'</td><td align="center">'.$h($x['mode'] ?? '').'</td>'
                    .'<td align="right">'.wf_itin_pmoney($fare).'</td><td align="right">'.wf_itin_pmoney($inc).'</td><td align="right">'.wf_itin_pmoney($meal).'</td><td align="right">'.wf_itin_pmoney($lod).'</td><td align="right"><b>'.wf_itin_pmoney($sum).'</b></td></tr>';
            }
            $html = '<style>td,th{font-size:7.6pt;} th{background-color:#eeeeee;font-weight:bold;text-align:center;font-size:6.6pt;} .lbl{font-size:6.8pt;color:#333333;}</style>'
                .'<p align="center" style="font-size:9pt;line-height:1.3">Republic of the Philippines<br><b style="font-size:10pt">PROVINCE OF ROMBLON</b><br>Romblon, Romblon</p>'
                .'<table border="0.5" cellpadding="3"><tr><td width="46%"><b style="font-size:12pt">ITINERARY OF TRAVEL</b></td><td width="30%"><span class="lbl">No.</span><br><b>'.$h(wf_ref($r)).'</b></td><td width="24%"><span class="lbl">Date:</span><br><b>'.$h(wf_pdate((string)($p['filing_date'] ?? ''))).'</b></td></tr>'
                .'<tr><td><span class="lbl">Name:</span><br><b>'.$h(mb_strtoupper($person['name'])).'</b></td><td><span class="lbl">Position:</span><br><b>'.$h(mb_strtoupper($person['position'])).'</b></td><td><span class="lbl">Monthly Salary:</span><br><b>'.$h($info['sg'] ?? '').'</b></td></tr>'
                .'<tr><td><span class="lbl">Official Station:</span><br><b>'.$h(mb_strtoupper($station)).'</b></td><td colspan="2"><span class="lbl">Residence:</span><br><b>'.$h(mb_strtoupper((string)(($info['residence'] ?? '') ?: $station))).'</b></td></tr>'
                .'<tr><td colspan="3"><span class="lbl">Purpose of Travel:</span><br><b>'.$h(mb_strtoupper($purpose)).'</b></td></tr></table>'
                .'<table border="0.5" cellpadding="2.5"><thead><tr><th width="7%">Date</th><th width="23%">Places to be visited</th><th colspan="2" width="16%">Time</th><th width="10%">Means of</th><th colspan="5" width="44%">Allowable Expenses</th></tr>'
                .'<tr><th width="7%"></th><th width="23%">(Destination)</th><th width="8%">Departure</th><th width="8%">Arrival</th><th width="10%">Transport</th><th width="8.5%">Transpor-tation</th><th width="8.5%">Incidental Expenses</th><th width="8.5%">Meal Allowance</th><th width="8.5%">Lodging</th><th width="10%">Total Amount</th></tr></thead>'
                .'<tbody>'.$rowsHtml.'</tbody></table>'
                .'<table border="0.5" cellpadding="3"><tr><td width="90%" align="right"><b>Total</b></td><td width="10%" align="right"><b>'.$h(number_format($grand / 100, 2)).'</b></td></tr></table>';
            $pdf->SetFont('helvetica', '', 8);
            $pdf->writeHTML(wf_itin_pdf_widths($html), true, false, true, false, '');
            // signature block: kept whole on one page
            $top = $pdf->GetY();
            if ($top + 66 > $pdf->getPageHeight() - 12) { $pdf->AddPage(); $top = 14; }
            $slots = wf_itin_pdf_signs($pdf, $top, $sg, $images, $role, $cert);
            if ($box === null) { $box = $slots; $boxPage = $pdf->getPage(); }
            if ($wm !== '') for ($pg = $first; $pg <= $pdf->getPage(); $pg++) { $pdf->setPage($pg); wf_itin_pdf_watermark($pdf, $wm); }
            $pdf->lastPage();
        }
        $info = ['Name'=>$cert['subject'], 'Location'=>'Romblon, Romblon, Philippines', 'Reason'=>'Itinerary of Travel '.wf_ref($r).' ('.['prepared'=>'prepared by', 'certify'=>'certified by', 'approve'=>'approved by'][$role].')', 'ContactInfo'=>''];
        $extra = '';
        if ($cert['extra']) { $extra = (string)tempnam(sys_get_temp_dir(), 'pgrit'); file_put_contents($extra, implode("\n", $cert['extra'])); }
        try {
            $pdf->setSignature($cert['cert'], $cert['pkey'], '', $extra, 2, $info, 'A');
            $pdf->reserveSignatureSpace(wf_to_signature_space($cert));
            $pdf->setSignatureAppearance($box[0], $box[1], $box[2], $box[3], $boxPage, 'Itinerary');
            $bytes = $pdf->Output('itinerary.pdf', 'S');
        } finally { if ($extra !== '' && is_file($extra)) @unlink($extra); }
        if (!wf_to_signature_fits($bytes)) og_fail('The digital signature did not fit in the itinerary. Please send this message to IT.', 500);
        return $bytes;
    } finally { error_reporting($level); }
}

/** TCPDF needs the column widths on every body cell. */
function wf_itin_pdf_widths(string $html): string {
    $w = ['7%', '23%', '8%', '8%', '10%', '8.5%', '8.5%', '8.5%', '8.5%', '10%'];
    return (string)preg_replace_callback('/<tr nobr="true">(.*?)<\/tr>/s', function ($m) use ($w) {
        $i = 0;
        return '<tr nobr="true">'.preg_replace_callback('/<td(?: width="[^"]*")?/', function () use (&$i, $w) { return '<td width="'.($w[$i++] ?? '10%').'"'; }, $m[1]).'</tr>';
    }, $html);
}

/** The certification and the three signature lines. Returns the signer's appearance box [x, y, w, h]. */
function wf_itin_pdf_signs(TCPDF $pdf, float $top, array $sg, array $images, string $role, array $cert): array {
    $L = 14; $W = 182; $half = $W / 2; $H = 60;
    $pdf->SetLineWidth(0.2); $pdf->Rect($L, $top, $W, $H); $pdf->Line($L + $half, $top, $L + $half, $top + $H);
    $pdf->SetFont('helvetica', '', 8);
    $pdf->SetXY($L + 3, $top + 3);
    $pdf->MultiCell($half - 6, 3.8, '        I CERTIFY THAT: (1) I have reviewed the foregoing itinerary, (2) the travel is necessary to the service, (3) the period covered is reasonable and (4) the expenses claimed are proper.', 0, 'L');
    $pdf->SetXY($L + $half + 3, $top + 3); $pdf->Cell(40, 4, 'PREPARED BY:');
    $pdf->SetXY($L + $half + 3, $top + 31); $pdf->Cell(40, 4, 'APPROVED BY:');
    $at = ['certify'=>[$L, $top + 34], 'prepared'=>[$L + $half, $top + 6], 'approve'=>[$L + $half, $top + 34]];
    $mine = [0, 0, 0, 0];
    foreach ($at as $k => [$x, $y]) {
        $s = $sg[$k]; $img = $images[$k] ?? '';
        $lineY = $y + 13;
        if ($img !== '') { try { $pdf->Image('@'.$img, $x + 20, $y, $half - 40, 12.5, '', '', '', false, 300, '', false, false, 0, 'CB'); } catch (Throwable $e) { error_log('PGR itinerary image: '.$e->getMessage()); } }
        $pdf->Line($x + 8, $lineY, $x + $half - 8, $lineY);
        $pdf->SetFont('helvetica', 'B', 8.5); $pdf->SetXY($x + 4, $lineY + 0.8); $pdf->Cell($half - 8, 4, mb_strtoupper((string)$s['name']), 0, 0, 'C');
        $pdf->SetFont('helvetica', '', 7.8); $pdf->SetXY($x + 4, $lineY + 4.6); $pdf->Cell($half - 8, 3.6, (string)($s['designation'] ?: ($k === 'certify' ? 'Immediate Supervisor' : '')), 0, 0, 'C');
        if ($k === $role) {
            $mine = [$x + 8, $y, $half - 16, 13];
            $pdf->SetFont('helvetica', '', 5.8); $pdf->SetTextColor(40, 40, 40);
            $pdf->SetXY($x + 4, $lineY + 8.4);
            $pdf->Cell($half - 8, 2.6, 'Digitally signed by '.$cert['subject'].' · '.date('M j, Y g:i A').' (Philippine time) · Issuer: '.$cert['issuer'], 0, 0, 'C', false, '', 1);
            $pdf->SetTextColor(0, 0, 0);
        }
    }
    $pdf->SetFont('helvetica', '', 6.5); $pdf->SetTextColor(70, 70, 70);
    $pdf->SetXY($L, $top + $H + 1.5);
    $pdf->MultiCell($W, 3, 'Daily travel expenses: '.WF_DTE['basis'].', PHP '.number_format((float)WF_DTE['daily'], 2).' a day (lodging 50%, meals 30%, incidental expenses 20%). Prepared in PGR-WORKSPACE. This PDF carries a digital signature: open it in a PDF reader to verify it.', 0, 'L');
    $pdf->SetTextColor(0, 0, 0);
    return $mine;
}

function wf_itin_pdf_watermark(TCPDF $pdf, string $text): void {
    $pdf->StartTransform();
    $pdf->setAlpha(0.16);
    $pdf->SetFont('helvetica', 'B', 34); $pdf->SetTextColor(190, 30, 30);
    $pdf->Rotate(32, 105, 160);
    $pdf->SetXY(10, 150); $pdf->Cell(190, 20, $text, 0, 0, 'C');
    $pdf->StopTransform();
    $pdf->setAlpha(1); $pdf->SetTextColor(0, 0, 0);
}

/** travel/itinerary_pdf.php */
function wf_itin_pdf_handle(): never {
    og_headers();
    header('X-Robots-Tag: noindex, nofollow, noarchive');
    try {
        og_session_start();
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') { header('Allow: POST'); og_fail('Open the travel request and choose Sign and print.', 405); }
        og_csrf($_POST);
        $user = og_user();
        og_release_session();
        $actor = wf_actor($user);
        wf_to_ready(); wf_group_ready();
        $password = $_POST['password'] ?? '';
        unset($_POST['password']);
        $pdf = wf_itin_pdf($actor, $user, (int)($_POST['id'] ?? 0), is_string($password) ? $password : '');
        unset($password);
        $ascii = preg_replace('/[^A-Za-z0-9.\- _]+/', '_', $pdf['name']) ?: 'Itinerary.pdf';
        header('Content-Type: application/pdf');
        header('X-Content-Type-Options: nosniff');
        header('Content-Disposition: inline; filename="'.$ascii.'"; filename*=UTF-8\'\''.rawurlencode($pdf['name']));
        header('Content-Length: '.strlen($pdf['bytes']));
        header('Cache-Control: private, no-store');
        header('Cross-Origin-Resource-Policy: same-origin');
        echo $pdf['bytes'];
    } catch (Throwable $e) {
        http_response_code($e instanceof OgError ? $e->status : 500);
        header('Content-Type: text/html; charset=utf-8'); header('Cache-Control: no-store');
        if (!($e instanceof OgError)) error_log('PGR itinerary PDF: '.get_class($e).' '.$e->getMessage().' @ '.basename($e->getFile()).':'.$e->getLine());
        echo '<!doctype html><meta charset="utf-8"><meta name="robots" content="noindex"><title>Itinerary of Travel</title><body style="font:15px system-ui,sans-serif;padding:32px;color:#37352f"><h2 style="font-weight:600">The signed itinerary was not made</h2><p>'
            .htmlspecialchars($e instanceof OgError ? $e->getMessage() : 'The PDF could not be prepared. Tell IT.', ENT_QUOTES).'</p><p>Close this tab and try again from the travel request.</p>';
    }
    exit;
}
