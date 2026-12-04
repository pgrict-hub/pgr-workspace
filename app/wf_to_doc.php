<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.1.1 — the Travel Order document, following the Office of the Governor's own template
 * (TRAVEL ORDER RONNIE.docx): US Letter, the Province letterhead and Capitol footer of Job Orders, "TRAVEL ORDER NO. MM-NNN",
 * "ISSUED: <date>", the NAME/s · OFFICIAL STATION · DATE OF DEPARTURE · DATE OF RETURN · PURPOSE block, the two paragraphs,
 * and the Governor's block. When the Governor's PNPKI certificate is on file in Job Orders → Settings the PDF is signed digitally
 * (visible stamp "Digitally signed by …", as on Job Orders); otherwise it carries the approver's eSignature picture, if one was applied.
 * Everything printed comes from the Travel Order's immutable snapshot, never from the editable request.
 * joborders.php is not loaded here: the drawing reads Job Orders' settings through wf_to_bridge.php only.
 */
require_once __DIR__.'/wf_core.php';
if (!function_exists('wf_psgc_conn')) require_once __DIR__.'/wf_to_bridge.php';

/** Job Orders' letterhead defaults (JO_SETTING_DEFAULTS), used when Job Orders → Settings has none. */
const WF_TO_LETTERHEAD_DEFAULTS = [
    'office_line1'=>'PROVINCIAL GOVERNMENT OF ROMBLON', 'office_line2'=>'OFFICE OF THE GOVERNOR',
    'footer_line1'=>'OFFICE OF THE PROVINCIAL GOVERNOR',
    'footer_line2'=>'Second Floor, Capitol Building, Capaclan, Romblon, Romblon ■ govtrina@gmail.com ■ fb.com/govtrina',
    'governor_name'=>'TRINA ALEJANDRA Q. FIRMALO-FABIC', 'governor_title'=>'Governor',
];
const WF_TO_PARA2 = 'Your travel is official, as such, you are entitled to claim travel expenses which may be incurred, and other allowances subject to existing accounting and auditing rules and regulations. Chargeable against %s.';

/* ------------------------------------------------------------------------------------------------ text rules */
/** The purpose as the phrase after "…, to ": "To be a liaison officer." → "be a liaison officer" (an acronym keeps its capitals). */
function wf_to_purpose(string $p): string {
    $p = trim((string)preg_replace('/\s+/u', ' ', $p));
    $p = (string)preg_replace('/^to\s+/iu', '', $p);
    $p = rtrim($p, " .;,");
    if ($p === '') return '';
    $firstWord = (string)preg_split('/\s/u', $p)[0];
    if (mb_strlen($firstWord) >= 2 && $firstWord === mb_strtoupper($firstWord) && preg_match('/\p{Lu}/u', $firstWord)) return $p;
    return mb_strtolower(mb_substr($p, 0, 1)).mb_substr($p, 1);
}
/** The travel dates as the template writes them: "July 7, 2026" · "July 7-11, 2026" · "June 30 to July 3, 2026" · "December 30, 2026 to January 2, 2027". */
function wf_to_dates(string $from, string $to): string {
    $a = DateTimeImmutable::createFromFormat('!Y-m-d', substr($from, 0, 10)); $b = DateTimeImmutable::createFromFormat('!Y-m-d', substr($to, 0, 10));
    if (!$a || !$b) return trim($from.' to '.$to);
    if ($a == $b) return $a->format('F j, Y');
    if ($a->format('Y-m') === $b->format('Y-m')) return $a->format('F j').'-'.$b->format('j, Y');
    if ($a->format('Y') === $b->format('Y')) return $a->format('F j').' to '.$b->format('F j, Y');
    return $a->format('F j, Y').' to '.$b->format('F j, Y');
}
/** "Chargeable against …": the fund the Budget Officer confirmed, else the request's source of fund, else the applicant's office. */
function wf_to_fund(array $s): string {
    $f = '';
    // v4.3.0: an order of several requests prints its own fund text first (spec D3)
    foreach ([$s['fund_text'] ?? '', $s['budget']['fund_source'] ?? '', $s['source_of_fund'] ?? '', $s['applicant']['department'] ?? '', 'Office of the Governor'] as $v) if (trim((string)$v) !== '') { $f = trim((string)$v); break; }
    return preg_match('/^the\s/iu', $f) ? $f : 'the '.$f;
}
/** "RONNIE F. PEREZ": first name, middle initials, last name in capitals (the full name when the parts are missing). */
function wf_to_person(array $a): string {
    $first = trim((string)($a['first_name'] ?? '')); $last = trim((string)($a['last_name'] ?? ''));
    if ($first === '' || $last === '') return mb_strtoupper(trim((string)preg_replace('/\s+/u', ' ', (string)($a['full_name'] ?? ''))));
    $mid = array_filter(preg_split('/\s+/u', trim((string)($a['middle_name'] ?? ''))) ?: [], fn($w) => $w !== '');
    $ini = implode(' ', array_map(fn($w) => mb_substr($w, 0, 1).'.', $mid));
    return mb_strtoupper(trim(preg_replace('/\s+/u', ' ', $first.' '.$ini.' '.$last)));
}
function wf_to_station(array $a): string {
    $d = trim((string)($a['department'] ?? ''));
    return mb_strtoupper($d !== '' ? $d : trim((string)($a['office_ab'] ?? '')));
}
function wf_to_long(?string $ymd): string { $d = $ymd ? DateTimeImmutable::createFromFormat('!Y-m-d', substr($ymd, 0, 10)) : false; return $d ? $d->format('F j, Y') : ''; }
/** The Manila calendar date of a UTC timestamp from the database, as "F j, Y". */
function wf_to_long_pht(?string $utc): string {
    if (!$utc) return '';
    try { return (new DateTimeImmutable(substr($utc, 0, 19), new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('Asia/Manila'))->format('F j, Y'); }
    catch (Throwable) { return wf_to_long($utc); }
}

/** v4.3.0: the order's first sentence ("You are hereby authorized to travel to … on …, to …."), from a request's payload (the Governor's queue shows it). */
function wf_to_first_sentence(array $p): string {
    $purpose = wf_to_purpose((string)($p['purpose'] ?? '')); if ($purpose === '') $purpose = wf_to_purpose((string)($p['reason_for_travel'] ?? ''));
    return 'You are hereby authorized to travel to '.trim((string)($p['travel_to'] ?? '')).' on '.wf_to_dates((string)($p['date_from'] ?? ''), (string)($p['date_to'] ?? '')).($purpose !== '' ? ', to '.$purpose : '').'.';
}
/** Everything the document prints, from the Travel Order row and its snapshot only. */
function wf_to_model(array $order): array {
    $s = wf_decode((string)$order['snapshot']); $a = $s['applicant'] ?? [];
    // v4.3.0: everyone the order covers (the snapshot's travellers; orders made before v4.3.0: the applicant)
    $list = is_array($s['travellers'] ?? null) && $s['travellers'] ? array_values($s['travellers']) : [$a];
    $people = array_map(fn($t) => ['name'=>wf_to_person((array)$t), 'position'=>trim((string)($t['position'] ?? '')), 'office'=>wf_to_station((array)$t)], $list);
    // offices are told apart by their code (every traveller of one request shares it), the printed name only when there is no code (final review I4)
    $offices = count(array_unique(array_map(fn($t, $p) => strtoupper(trim((string)($t['office_ab'] ?? ''))) ?: $p['office'], $list, $people)));
    $one = $list[0];
    $purpose = wf_to_purpose((string)($s['purpose'] ?? '')); if ($purpose === '') $purpose = wf_to_purpose((string)($s['reason_for_travel'] ?? ''));
    $dates = wf_to_dates((string)($s['date_from'] ?? ''), (string)($s['date_to'] ?? ''));
    $voided = (string)$order['status'] === 'voided';
    return [
        'printed_no'=>wf_to_show_no($order, (string)(($order['printed_no'] ?? '') ?: $order['order_no'])),
        'issued'=>isset($s['issued_on']) ? wf_to_long((string)$s['issued_on']) : wf_to_long_pht((string)$order['issued_at']),
        'person'=>wf_to_person((array)$one), 'position'=>trim((string)($one['position'] ?? '')),
        'station'=>count($people) > 1 && $offices > 1 ? 'As stated after each name' : wf_to_station((array)$one),   // spec D3
        'people'=>$people, 'multi'=>count($people) > 1, 'offices'=>$offices,
        'departure'=>wf_to_long((string)($s['date_from'] ?? '')), 'return'=>wf_to_long((string)($s['date_to'] ?? '')),
        'purpose_line'=>$purpose === '' ? '' : 'To '.$purpose.'.',
        'para1'=>'You are hereby authorized to travel to '.trim((string)($s['travel_to'] ?? '')).' on '.$dates.($purpose !== '' ? ', to '.$purpose : '').'.',
        'para2'=>sprintf(WF_TO_PARA2, wf_to_fund($s)),
        'reference'=>(string)($s['reference'] ?? ''), 'sha16'=>strtoupper(substr((string)$order['snapshot_sha256'], 0, 16)),
        'approver_name'=>(string)($s['approved_by']['name'] ?? $order['approved_by_name']), 'approver_designation'=>(string)($s['approved_by']['designation'] ?? $order['approved_designation']),
        'signature_id'=>(string)$order['signature_state'] === 'image' ? (string)($order['signature_id'] ?? '') : '',
        'void'=>$voided ? ['date'=>wf_to_long_pht((string)$order['voided_at']), 'reason'=>(string)($order['void_reason'] ?? '')] : null,
    ];
}

/* ------------------------------------------------------------------------------------------------ the PDF */
/** Loads the bundled TCPDF (the same settings as Job Orders; the page size is given to each document). */
function wf_to_tcpdf(): void {
    if (class_exists('TCPDF')) return;
    $root = dirname(__DIR__).'/lib/tcpdf/';
    if (!defined('K_TCPDF_EXTERNAL_CONFIG')) {
        define('K_TCPDF_EXTERNAL_CONFIG', true);
        define('K_PATH_MAIN', $root); define('K_PATH_URL', ''); define('K_PATH_FONTS', $root.'fonts/'); define('K_PATH_CACHE', sys_get_temp_dir().'/');
        define('K_PATH_IMAGES', dirname(__DIR__).'/assets/'); define('K_BLANK_IMAGE', $root.'blank.png'); define('PDF_PAGE_FORMAT', 'LETTER'); define('PDF_PAGE_ORIENTATION', 'P');
        define('PDF_CREATOR', 'PGR-WORKSPACE'); define('PDF_AUTHOR', 'Office of the Governor, Province of Romblon'); define('PDF_UNIT', 'mm');
        define('PDF_MARGIN_HEADER', 5); define('PDF_MARGIN_FOOTER', 10); define('PDF_MARGIN_TOP', 27); define('PDF_MARGIN_BOTTOM', 25); define('PDF_MARGIN_LEFT', 25.4); define('PDF_MARGIN_RIGHT', 25.4);
        define('PDF_FONT_NAME_MAIN', 'helvetica'); define('PDF_FONT_SIZE_MAIN', 10.5); define('PDF_FONT_NAME_DATA', 'helvetica'); define('PDF_FONT_SIZE_DATA', 8); define('PDF_FONT_MONOSPACED', 'courier');
        define('PDF_IMAGE_SCALE_RATIO', 1.25); define('HEAD_MAGNIFICATION', 1.1); define('K_CELL_HEIGHT_RATIO', 1.25); define('K_TITLE_MAGNIFICATION', 1.3); define('K_SMALL_RATIO', 2/3);
        define('K_THAI_TOPCHARS', false); define('K_TCPDF_CALLS_IN_HTML', false); define('K_TCPDF_THROW_EXCEPTION_ERROR', true); define('K_TIMEZONE', 'Asia/Manila');
    }
    require_once $root.'tcpdf.php';
}
/** A blank Letter-size (v4.3.0: or $format, e.g. 'FOLIO' 8.5″ × 13″) document (no automatic header/footer, room for a large PNPKI signature, no "Powered by TCPDF" link). */
function wf_to_pdf_new(string $title, array $lh, string $format = 'LETTER'): TCPDF {
    wf_to_tcpdf();
    $pdf = new class('P', 'mm', $format, true, 'UTF-8', false) extends TCPDF {
        public function reserveSignatureSpace(int $hexChars): void { $this->signature_max_length = max($this->signature_max_length, $hexChars); }
        public function hideTcpdfLink(): void { $this->tcpdflink = false; }
    };
    $pdf->hideTcpdfLink();
    $pdf->SetCreator('PGR-WORKSPACE'); $pdf->SetAuthor($lh['office_line2'].', '.$lh['office_line1']); $pdf->SetTitle($title);
    $pdf->setPrintHeader(false); $pdf->setPrintFooter(false);
    $pdf->SetMargins(25.4, 25.4, 25.4); $pdf->SetAutoPageBreak(false); $pdf->setCellPaddings(0, 0, 0, 0);
    return $pdf;
}
/** The text face: Caladea (bundled with v4.1.1, OFL) — metric-compatible with Cambria, the font of the Office's template, so lines break where
 *  they break on the template — then Charter (bundled with v3.11, as Job Orders), then Times. */
function wf_to_serif(): string {
    static $f = null;
    if ($f !== null) return $f;
    $dir = dirname(__DIR__).'/lib/tcpdf/fonts/';
    foreach (['caladea', 'charter'] as $n) if (is_file($dir.$n.'.php') && is_file($dir.$n.'b.php')) return $f = $n;
    return $f = 'times';
}
/** Room for the signature (hex characters): every certificate it carries, twice, plus the signature and headroom (as Job Orders). */
function wf_to_signature_space(array $cert): int {
    $der = fn(string $pem) => strlen((string)base64_decode((string)preg_replace('/-----[^-]+-----|\s+/', '', $pem)));
    $bytes = $der((string)$cert['cert']);
    foreach ((array)($cert['extra'] ?? []) as $pem) $bytes += $der((string)$pem);
    return max(11742, ($bytes + 4096) * 2);
}
/** A signed PDF's byte ranges must enclose exactly the signature (a damaged signature reads "Signature is invalid"). */
function wf_to_signature_fits(string $pdf): bool {
    if (!preg_match_all('/\/ByteRange\s*\[\s*(\d+)\s+(\d+)\s+(\d+)\s+(\d+)\s*\]/', $pdf, $m, PREG_SET_ORDER)) return false;
    [, $a, $b, $c, $d] = array_map('intval', end($m));
    $len = strlen($pdf);
    return $a === 0 && $c + $d === $len && $b < $c && ($pdf[$b] ?? '') === '<' && ($pdf[$c - 1] ?? '') === '>';
}
function wf_to_sniff_png(string $b): bool { return str_starts_with($b, "\x89PNG"); }

/**
 * The PDF of one Travel Order: [bytes, signed]. Signed digitally only with a certificate and never for a voided order.
 * $sigImage: the approver's eSignature picture (bytes) for an order with no certificate on file.
 */
function wf_to_pdf_bytes(array $model, array $letterhead, ?array $cert, string $sigImage = ''): array {
    $level = error_reporting(error_reporting() & ~E_DEPRECATED & ~E_USER_DEPRECATED);   // TCPDF 6 announces its own deprecation on every use
    try {
        $lh = $letterhead + WF_TO_LETTERHEAD_DEFAULTS;
        $sign = $cert !== null && $model['void'] === null;
        $title = 'Travel Order No. '.$model['printed_no'];
        if (empty($model['multi'])) {
            foreach ([4.9, 4.5] as $pitch) {   // the template's 4.9 mm line pitch; a tighter one only when long entries would reach the footer
                $pdf = wf_to_pdf_new($title, $lh);
                $box = wf_to_draw($pdf, $model, $lh, $sign ? $cert : null, $sigImage, $pitch);
                if ($box['bottom'] <= 250.0) break;
            }
        } else {   // v4.3.0 (spec G2): every name — Letter when it fits, else 8.5″ × 13″, else more 8.5″ × 13″ pages
            $box = null;
            foreach ([['LETTER', 279.4, 4.9], ['LETTER', 279.4, 4.5], ['FOLIO', WF_TO_FOLIO_H, 4.9], ['FOLIO', WF_TO_FOLIO_H, 4.5]] as [$fmt, $h, $pitch]) {
                $pdf = wf_to_pdf_new($title, $lh, $fmt);
                $box = wf_to_draw_multi($pdf, $model, $lh, $sign ? $cert : null, $sigImage, $pitch, $h, 0);
                if ($box['bottom'] <= 250.0 + ($h - 279.4)) break;
                $box = null;
            }
            if ($box === null) {
                $n = wf_to_draw_multi(wf_to_pdf_new($title, $lh, 'FOLIO'), $model, $lh, $sign ? $cert : null, $sigImage, 4.9, WF_TO_FOLIO_H, 1)['pages'];   // a first pass counts the pages
                $pdf = wf_to_pdf_new($title, $lh, 'FOLIO');
                $box = wf_to_draw_multi($pdf, $model, $lh, $sign ? $cert : null, $sigImage, 4.9, WF_TO_FOLIO_H, $n);
            }
        }
        $extra = '';
        if ($sign) {
            $info = ['Name'=>$lh['governor_name'], 'Location'=>'Romblon, Romblon, Philippines', 'Reason'=>'Travel Order No. '.$model['printed_no'], 'ContactInfo'=>''];
            if (!empty($cert['extra'])) { $extra = (string)tempnam(sys_get_temp_dir(), 'pgrto'); file_put_contents($extra, implode("\n", (array)$cert['extra'])); }
            $pdf->setSignature($cert['cert'], $cert['pkey'], '', $extra, 2, $info, 'A');
            $pdf->reserveSignatureSpace(wf_to_signature_space($cert));
            $pdf->setSignatureAppearance($box['sig'][0], $box['sig'][1], $box['sig'][2], $box['sig'][3], (int)($box['sig_page'] ?? 1), 'Governor');
        }
        try { $bytes = $pdf->Output('travel-order.pdf', 'S'); }
        finally { if ($extra !== '' && is_file($extra)) @unlink($extra); }
        if ($sign && !wf_to_signature_fits($bytes)) og_fail('The digital signature did not fit in the Travel Order, so it was not saved. Please send this message to IT.', 500);
        return [$bytes, $sign];
    } finally { error_reporting($level); }
}
const WF_TO_FOLIO_H = 330.2;   // v4.3.0: 8.5″ × 13″ (TCPDF 'FOLIO', 612 × 936 pt)
/** The one-line text writer of the Travel Order: font, place, text (no wrapping). */
function wf_to_put(TCPDF $pdf): Closure {
    return function (float $x, float $y, string $font, string $style, float $size, string $text, float $w = 0, string $align = 'L') use ($pdf): void {
        $pdf->SetFont($font, $style, $size); $pdf->SetXY($x, $y); $pdf->Cell($w, $size * 0.3528 * 1.2, $text, 0, 0, $align, false, '', 0, false, 'T', 'T');
    };
}
/** The wrapping writer (HTML markup, given pitch): returns the y below what it wrote. */
function wf_to_html(TCPDF $pdf, string $serif): Closure {
    return function (float $x, float $y, float $w, string $markup, float $pitch, string $align = 'L') use ($pdf, $serif): float {
        $pdf->SetFont($serif, '', 10.5); $pdf->setCellHeightRatio($pitch / (10.5 * 0.3528));
        $pdf->setHtmlVSpace(['p'=>[['h'=>0, 'n'=>0], ['h'=>0, 'n'=>0]], 'div'=>[['h'=>0, 'n'=>0], ['h'=>0, 'n'=>0]]]);   // no paragraph spacing of its own: the layout sets it
        $pdf->writeHTMLCell($w, 0, $x, $y, $markup, 0, 1, false, true, $align);
        $pdf->setCellHeightRatio(1.25);
        return $pdf->GetY();
    };
}
/** Letterhead, title, ISSUED, rule and the VOID line of page 1. */
function wf_to_draw_top(TCPDF $pdf, array $m, array $lh, Closure $put, string $serif): void {
    $L = 25.4; $W = 215.9 - 2 * $L; $R = $L + $W;
    // letterhead: seal, then Helvetica 8 / Helvetica bold 10 / Charter bold 14 (Job Orders' layout)
    $seal = dirname(__DIR__).'/assets/logo.png';
    if (is_file($seal)) $pdf->Image($seal, 26.3, 10.4, 20.7, 20.7, 'PNG', '', '', true, 300);
    $put(50.8, 12.6, 'helvetica', '', 8, 'Republic of the Philippines');
    $put(50.8, 15.7, 'helvetica', 'B', 10, (string)$lh['office_line1']);
    $put(50.8, 20.0, $serif, 'B', 14, (string)$lh['office_line2']);
    // title, issued, rule
    // positions measured on the Office's template (to_layout_check.py compares them)
    $put($L, 35.0, $serif, 'B', 14, 'TRAVEL ORDER NO. '.$m['printed_no']);
    $put($L, 41.8, $serif, 'B', 10.5, 'ISSUED: '.$m['issued']);
    $pdf->SetLineStyle(['width'=>0.53, 'cap'=>'butt', 'join'=>'miter', 'dash'=>0, 'color'=>[0, 0, 0]]);
    $pdf->Line($L, 47.8, $R, 47.8);
    if ($m['void'] !== null) {
        $pdf->SetTextColor(160, 0, 0);
        $put($L, 49.0, 'helvetica', 'B', 8, mb_substr('VOIDED '.$m['void']['date'].' — '.$m['void']['reason'], 0, 150).'. This Travel Order is no longer valid.', $W);
        $pdf->SetTextColor(0, 0, 0);
    }
}
/** The signature (the visible PNPKI stamp or the approver's eSignature picture) and the name block from $y. Returns ['bottom'=>, 'sig'=>[x, y, w, h]]. */
function wf_to_draw_signature(TCPDF $pdf, array $m, array $lh, ?array $cert, string $sigImage, Closure $put, string $serif, float $y): array {
    $L = 25.4; $W = 215.9 - 2 * $L; $row = 4.9;
    $sigH = 10; $sigW = 110; $sigX = $L; $sigY = $y + 2.1; $nameY = $sigY + $sigH + 1.4;
    $picture = $cert !== null ? (string)($cert['image'] ?? '') : $sigImage;
    $textX = $sigX;
    if ($picture !== '') {
        try { $pdf->Image('@'.$picture, $sigX, $sigY, 24, $sigH, wf_to_sniff_png($picture) ? 'PNG' : 'JPEG', '', '', false, 300, '', false, false, 0, 'LM'); $textX = $sigX + 26; }
        catch (Throwable $e) { error_log('PGR Travel Order signature picture skipped: '.get_class($e)); }
    }
    if ($cert !== null) {
        $pdf->SetTextColor(40, 40, 40);
        $put($textX, $sigY + 0.9, 'helvetica', '', 6.5, 'Digitally signed by');
        $put($textX, $sigY + 3.5, 'helvetica', 'B', 8, mb_substr(trim((string)($cert['name'] ?? '')) ?: 'Governor', 0, 70));
        $put($textX, $sigY + 7.0, 'helvetica', '', 6.5, 'PNPKI · '.mb_substr((string)($cert['issuer'] ?? 'DICT'), 0, 60));
        $pdf->SetTextColor(0, 0, 0);
        $name = (string)$lh['governor_name']; $title = (string)$lh['governor_title'];
    } else { $name = $m['approver_name']; $title = $m['approver_designation']; }
    $put($L, $nameY, $serif, 'B', 10.5, mb_strtoupper($name), $W);
    $put($L, $nameY + $row, $serif, '', 10.5, $title, $W);
    return ['bottom'=>$nameY + 2 * $row, 'sig'=>[$sigX, $sigY, $sigW, $sigH]];
}
/** The footer (rule, the Office's lines, the reference line), $dy below its Letter-size place (8.5″ × 13″: 50.8 mm). */
function wf_to_draw_footer(TCPDF $pdf, array $m, array $lh, Closure $put, float $dy): void {
    $L = 25.4; $W = 215.9 - 2 * $L; $R = $L + $W;
    // footer: rule, then Helvetica 8 bold / regular; "■" separators drawn as small squares, e-mail addresses in blue (Job Orders' footer)
    $pdf->SetLineStyle(['width'=>0.53, 'cap'=>'butt', 'join'=>'miter', 'dash'=>0, 'color'=>[0, 0, 0]]);
    $pdf->Line($L, 256.5 + $dy, $R, 256.5 + $dy);
    $put($L, 259.6 + $dy, 'helvetica', 'B', 8, (string)$lh['footer_line1']);
    $x = $L; $fy = 263.3 + $dy;
    foreach (preg_split('/\s*[■▪●•|]\s*/u', (string)$lh['footer_line2']) ?: [] as $i => $part) {
        if ($i > 0) { $pdf->SetFillColor(0, 0, 0); $pdf->Rect($x + 1.0, $fy + 0.95, 1.25, 1.25, 'F'); $x += 3.3; }
        $part = trim($part); if ($part === '') continue;
        $mail = (bool)preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $part);
        $pdf->SetFont('helvetica', $mail ? 'U' : '', 8); if ($mail) $pdf->SetTextColor(5, 99, 193);
        $w = $pdf->GetStringWidth($part);
        $pdf->SetXY($x, $fy); $pdf->Cell($w, 8 * 0.3528 * 1.2, $part, 0, 0, 'L', false, $mail ? 'mailto:'.$part : '', 0, false, 'T', 'T');
        $pdf->SetTextColor(0, 0, 0); $x += $w;
    }
    // a small reference line under the footer: where the order comes from and its check code
    $pdf->SetTextColor(130, 130, 130);
    $put($L, 271.0 + $dy, 'helvetica', '', 6, 'PGR-WORKSPACE · '.$m['reference'].' · '.$m['printed_no'].' · check code '.$m['sha16'], $W);
    $pdf->SetTextColor(0, 0, 0);
}
/** A large grey VOID across the current page. */
function wf_to_draw_void(TCPDF $pdf, float $pageH): void {
    $pdf->StartTransform(); $pdf->Rotate(40, 107.95, $pageH / 2);
    $pdf->SetTextColor(200, 200, 200); $pdf->SetFont('helvetica', 'B', 110);
    $pdf->SetXY(20, $pageH / 2 - 19.7); $pdf->Cell(175.9, 40, 'VOID', 0, 0, 'C', false, '', 0, false, 'T', 'M');
    $pdf->StopTransform(); $pdf->SetTextColor(0, 0, 0);
}
/** Draws the one page of a one-traveller order (the v4.1.1 layout). Returns ['bottom'=>mm below the signature block, 'sig'=>[x, y, w, h] of the visible signature]. */
function wf_to_draw(TCPDF $pdf, array $m, array $lh, ?array $cert, string $sigImage, float $lh_mm): array {
    $serif = wf_to_serif(); $L = 25.4; $W = 215.9 - 2 * $L; $R = $L + $W; $vx = 76.2; $vw = $R - $vx; $row = 4.9;
    $pdf->AddPage();
    $pdf->SetTextColor(0, 0, 0); $pdf->SetDrawColor(0, 0, 0);
    $put = wf_to_put($pdf); $html = wf_to_html($pdf, $serif);
    wf_to_draw_top($pdf, $m, $lh, $put, $serif);
    // the details block: label, colon, value (values wrap within their column)
    $rows = [['NAME/s', '<b>'.og_html($m['person']).',</b> '.og_html($m['position'])], ['OFFICIAL STATION', '<b>'.og_html($m['station']).'</b>'],
             ['DATE OF DEPARTURE', og_html($m['departure'])], ['DATE OF RETURN', og_html($m['return'])], ['PURPOSE', og_html($m['purpose_line'])]];
    $y = 52.5;
    foreach ($rows as [$label, $value]) {
        $put($L, $y, $serif, 'B', 10.5, $label); $put(67.3, $y, $serif, 'B', 10.5, ':');   // the template's colon column, moved right so "DATE OF DEPARTURE" (spelled in full) fits
        $end = $html($vx, $y, $vw, $value, $row);
        $y = max($y + $row, $end);
    }
    // the two paragraphs, justified
    $y = max(87.0, $y + 10.0);
    $y = $html($L, $y, $W, og_html($m['para1']), $lh_mm, 'J') + $lh_mm;
    $y = $html($L, $y, $W, og_html($m['para2']), $lh_mm, 'J');
    $box = wf_to_draw_signature($pdf, $m, $lh, $cert, $sigImage, $put, $serif, $y);
    wf_to_draw_footer($pdf, $m, $lh, $put, 0.0);
    if ($m['void'] !== null) wf_to_draw_void($pdf, 279.4);
    return $box + ['sig_page'=>1, 'pages'=>1];
}
/**
 * v4.3.0 — an order of several travellers. NAME/s is a list: one line per traveller ("NAME, Position", plus " — OFFICE" when the
 * order covers several offices), a small gap where the office changes. $pages = 0: one page of height $pageH (the caller tries
 * Letter, then 8.5″ × 13″, by 'bottom'). $pages ≥ 1: as many 8.5″ × 13″ pages as the names need — page 1 carries the letterhead,
 * every page shows "TRAVEL ORDER NO. … · page k of n" ($pages = n), and OFFICIAL STATION, the dates, the purpose, the paragraphs,
 * the signature, the footer and the reference line follow the last name (footer and reference on the last page only).
 * Returns ['bottom'=>, 'sig'=>[x, y, w, h], 'sig_page'=>int, 'pages'=>int].
 */
function wf_to_draw_multi(TCPDF $pdf, array $m, array $lh, ?array $cert, string $sigImage, float $pitch, float $pageH, int $pages): array {
    $serif = wf_to_serif(); $L = 25.4; $W = 215.9 - 2 * $L; $R = $L + $W; $vx = 76.2; $vw = $R - $vx; $row = 4.9;
    $dy = $pageH - 279.4; $limit = 250.0 + $dy; $paged = $pages > 0;
    $put = wf_to_put($pdf); $html = wf_to_html($pdf, $serif);
    $newPage = function () use ($pdf, $put, $m, $L, $W, $pages, $pageH): float {
        if ($m['void'] !== null && $pdf->getNumPages() > 0) wf_to_draw_void($pdf, $pageH);
        $pdf->AddPage(); $pdf->SetTextColor(0, 0, 0); $pdf->SetDrawColor(0, 0, 0);
        $put($L, 25.4, 'helvetica', 'B', 8, 'TRAVEL ORDER NO. '.$m['printed_no'].' · page '.$pdf->getPage().' of '.max($pages, $pdf->getPage()), $W);
        return 25.4 + 7.0;
    };
    $pdf->AddPage(); $pdf->SetTextColor(0, 0, 0); $pdf->SetDrawColor(0, 0, 0);
    wf_to_draw_top($pdf, $m, $lh, $put, $serif);
    if ($paged) $put($L, 36.6, 'helvetica', 'B', 8, 'page 1 of '.$pages, $W, 'R');
    // a block that must not pass the page's limit: drawn on trial, and moved to a new page when it would (several pages only)
    $fits = function (callable $draw, float $y) use ($pdf, $paged, $limit, $newPage): float {
        if (!$paged) return $draw($y);
        $pdf->startTransaction(); $page = $pdf->getPage();
        $end = $draw($y);
        if ($end <= $limit && $pdf->getPage() === $page) { $pdf->commitTransaction(); return $end; }
        $pdf->rollbackTransaction(true);
        return $draw($newPage());
    };
    $y = 52.5; $prev = null; $first = true;
    $put($L, $y, $serif, 'B', 10.5, 'NAME/s'); $put(67.3, $y, $serif, 'B', 10.5, ':');
    foreach ($m['people'] as $p) {
        if ($prev !== null && $m['offices'] > 1 && $p['office'] !== $prev) $y += 1.5;
        $prev = $p['office'];
        $markup = '<b>'.og_html($p['name']).',</b> '.og_html($p['position']).($m['offices'] > 1 ? ' — '.og_html($p['office']) : '');
        $y = $fits(fn(float $at) => max($at + $row, $html($vx, $at, $vw, $markup, $row)), $y);
        $first = false;
    }
    // the rest of the details, the paragraphs, the signature: kept together after the last name
    $tail = function (float $at) use ($pdf, $m, $lh, $cert, $sigImage, $put, $html, $serif, $L, $W, $vx, $vw, $row, $pitch, &$box): float {
        foreach ([['OFFICIAL STATION', '<b>'.og_html($m['station']).'</b>'], ['DATE OF DEPARTURE', og_html($m['departure'])], ['DATE OF RETURN', og_html($m['return'])], ['PURPOSE', og_html($m['purpose_line'])]] as [$label, $value]) {
            $put($L, $at, $serif, 'B', 10.5, $label); $put(67.3, $at, $serif, 'B', 10.5, ':');
            $at = max($at + $row, $html($vx, $at, $vw, $value, $row));
        }
        $at += 10.0;
        $at = $html($L, $at, $W, og_html($m['para1']), $pitch, 'J') + $pitch;
        $at = $html($L, $at, $W, og_html($m['para2']), $pitch, 'J');
        $box = wf_to_draw_signature($pdf, $m, $lh, $cert, $sigImage, $put, $serif, $at);
        return $box['bottom'];
    };
    $box = null;
    $bottom = $fits($tail, $y);
    wf_to_draw_footer($pdf, $m, $lh, $put, $dy);
    if ($m['void'] !== null) wf_to_draw_void($pdf, $pageH);
    return ['bottom'=>$bottom, 'sig'=>$box['sig'], 'sig_page'=>$pdf->getPage(), 'pages'=>$pdf->getNumPages()];
}

/* ------------------------------------------------------------------------------------------------ the saved PDF (dbo.portal_travel_order_files) */
function wf_to_bin(string $bytes): array { return [$bytes, SQLSRV_PARAM_IN, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY), SQLSRV_SQLTYPE_VARBINARY('max')]; }
/** The saved PDF of an order: ['bytes'=>, 'signed'=>bool], or null when it has not been made yet. */
function wf_to_pdf_saved(int $orderId): ?array {
    $st = wf_query('SELECT pdf, signed FROM dbo.portal_travel_order_files WHERE order_id=?', [$orderId]);
    try {
        $has = sqlsrv_fetch($st);
        if ($has === false) wf_sql_error('fetch the Travel Order PDF');
        if ($has === null) return null;
        $bytes = sqlsrv_get_field($st, 0, SQLSRV_PHPTYPE_STRING(SQLSRV_ENC_BINARY)); $signed = (int)sqlsrv_get_field($st, 1);
        return ['bytes'=>(string)$bytes, 'signed'=>$signed === 1];
    } finally { sqlsrv_free_stmt($st); }
}
/**
 * The Travel Order PDF: the saved file, or made now (signed when the Governor's certificate is on file) and saved. A saved file is never
 * replaced, so the emailed copy, the printed copy and any later download are the same file. A voided order has no valid copy (409).
 */
function wf_to_pdf(array $order, string $madeBy = ''): array {
    if ((string)$order['status'] === 'voided') og_fail('A voided Travel Order has no valid copy.', 409);
    $saved = wf_to_pdf_saved((int)$order['id']);
    if ($saved) return $saved + ['made_now'=>false];
    $cert = wf_to_cert();
    [$bytes, $signed] = wf_to_pdf_bytes(wf_to_model($order), wf_to_letterhead(), $cert, $cert ? '' : wf_to_signature_image($order));
    try {
        wf_exec('INSERT dbo.portal_travel_order_files(order_id, pdf, byte_size, sha256, signed, signer, cert_serial, made_by) VALUES (?,?,?,?,?,?,?,?)',
            [(int)$order['id'], wf_to_bin($bytes), strlen($bytes), hash('sha256', $bytes), $signed ? 1 : 0, $signed ? mb_substr((string)($cert['name'] ?? ''), 0, 200) : '', $signed ? mb_substr((string)($cert['serial'] ?? ''), 0, 100) : '', mb_substr($madeBy, 0, 150)]);
    } catch (OgError $e) {
        if (!wf_is_duplicate()) throw $e;
        $again = wf_to_pdf_saved((int)$order['id']);   // made by another session at the same moment: that one is the original
        if ($again) return $again + ['made_now'=>false];
        throw $e;
    }
    return ['bytes'=>$bytes, 'signed'=>$signed, 'made_now'=>true];
}
/** The copy of a voided Travel Order: drawn now, marked VOID, never signed and never saved. */
function wf_to_void_pdf(array $order): string {
    return wf_to_pdf_bytes(wf_to_model($order), wf_to_letterhead(), null)[0];
}
/** The eSignature picture the approver applied at approval (portal_files, base64), or ''. */
function wf_to_signature_image(array $order): string {
    $id = (string)$order['signature_state'] === 'image' ? (string)($order['signature_id'] ?? '') : '';
    if (!preg_match('/^[a-f0-9-]{36}$/i', $id)) return '';
    $f = wf_one('SELECT data FROM dbo.portal_files WHERE id=? AND is_complete=1', [$id]);
    $raw = $f ? base64_decode((string)$f['data'], true) : false;
    return $raw === false ? '' : $raw;
}
