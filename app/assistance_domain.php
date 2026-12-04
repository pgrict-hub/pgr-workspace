<?php
declare(strict_types=1);
/*
 * Assistance Requests — pure rules (no database). Covered by tests/assistance_test.php.
 */
require_once __DIR__.'/core.php';

const AR_MUNICIPALITIES = ['Alcantara','Banton','Cajidiocan','Calatrava','Concepcion','Corcuera','Ferrol','Looc','Magdiwang',
    'Odiongan','Romblon','San Agustin','San Andres','San Fernando','San Jose','Santa Fe','Santa Maria','Outside Romblon'];
// The office's own categories (as used in its request log).
const AR_BENEFICIARY_TYPES = ['Barangay','Municipality','Academe','NGAs / Judiciary','Private Org / NGOs','Church','Hospital','Personal','PGR','Other'];
const AR_STATUS_LABELS = ['received'=>'Received','for_approval'=>'For approval','returned'=>'Returned','approved'=>'Approved','processing'=>'Processing',
    'completed'=>'Completed','declined'=>'Declined','cancelled'=>'Cancelled'];
const AR_STATUSES = ['received','for_approval','returned','approved','processing','completed','declined','cancelled'];
const AR_OPEN = ['received','for_approval','returned','approved','processing'];
const AR_ROLES = ['staff','approver','viewer'];
const AR_DOCUMENTS = [
    'OBR'      => 'Obligation Request (ObR)',
    'DV'       => 'Disbursement Voucher (DV)',
    'PR'       => 'Purchase Request (PR)',
    'MARKET'   => 'Market Scoping Checklist',
];
/** Market Scoping Checklist (RA 12009, Sec. 10): activities [label, documentation] and result parameters [letter, title, question]. */
const AR_MARKET_ACTIVITIES = [
    ['Consultations with suppliers / contractors / consultants/ professional associations or industry groups',
     'Highlights of consultations or meetings/ Proof of attendance/ Reports / Summaries/ Screenshots / Brochures / Publications/ Price quotations/ Canvass sheets/ Market Analysis Report or similar document/s'],
    ['Participation in summits, fora, or conferences', 'Highlights of consultations or meetings/ Proof of Attendance/ Reports'],
    ['Review of technical, financial, or market/scientific reports', 'Reports / Summaries/ Screenshots / Brochures / Publications, Market Analysis Report or similar document/ Online Product Reviews'],
    ['Review of product or service brochures, marketing materials, industry journals and publications or related materials', 'Reports / Summaries/ Screenshots / Brochures / Publications/ Online Product Reviews'],
    ['Price sourcing for quotations or cost estimates from suppliers, contractors, or consultants', 'Price quotations/ Canvass sheets/ Online Product Reviews'],
    ['Use of data from PhilGEPS or agency websites', 'Reports / Summaries/ Screenshots, Price quotations/ Canvass sheets/ PhilGEPS Postings/ Online Product Reviews'],
];
const AR_MARKET_PARAMS = [
    ['a.', 'Project Cost Estimate', 'Does the cost estimate align with current market prices?'],
    ['b.', 'Project Design and Specification', 'Does available supplier/s meet technical and financial requirements?'],
    ['c.', 'Technical Criteria', 'Does the market support the proposed technical requirements?'],
    ['d.', 'Delivery Lead Time', 'Are the timelines for delivery feasible?'],
    ['e.', 'Storage and Warehousing Requirements', 'Can the storage/ warehousing needs be met considering specific conditions like temperature, humidity, and handling?'],
    ['f.', 'Identified Risk/s', 'Were there any market risks identified? (e.g., limited suppliers, price volatility)'],
];
const AR_MARKET_CONSIDERED = ['', 'Yes', 'No', 'Not Applicable'];

const AR_DEFAULT_DOCUMENTS = ['financial'=>['OBR','DV'], 'in_kind'=>['OBR','DV','PR','MARKET']];
const AR_DECISION_BASIS = ['in_person'=>'In person','phone_call'=>'Phone call','text_message'=>'Text / chat message','written_note'=>'Written note'];
const AR_SETTINGS = ['governor_name','governor_title','office_head_name','office_head_title','budget_name','budget_title',
    'accountant_name','accountant_title','treasurer_name','treasurer_title','gso_name','gso_title','market_name','market_title','responsibility_center','fund'];

/** Automatic particulars: "<payee> for the <purpose / event>" (payee blank = requesting party). Same rule as autoParticulars() in og.js. */
function ar_auto_particulars(string $payee, string $applicant, string $purpose): string {
    $who = trim($payee) !== '' ? trim($payee) : trim($applicant);
    $what = preg_replace('/^for\s+/i', '', trim((string)preg_replace('/\s+/u', ' ', $purpose)));
    if (preg_match('/^(the|a|an|his|her|their|its|our|my|this|these|those)(\s.*)$/is', $what, $m)) $what = strtolower($m[1]).$m[2];
    elseif ($what !== '') $what = 'the '.$what;
    return $who !== '' && $what !== '' ? $who.' for '.$what : $who;
}

/** Fixed opening words of the Particulars on the ObR and DV (staff type only what follows). */
function ar_particulars_prefix(string $type, string $form): string {
    $inKind = $type === 'in_kind';
    if ($form === 'DV') return $inKind ? 'Payment for the purchase of in-kind assistance for' : 'Payment of financial assistance to';
    return $inKind ? 'To obligate the amount for the purchase of in-kind assistance for' : 'To obligate the amount for financial assistance to';
}

/** Pesos as typed ("12,500.50") → centavos. */
function ar_money(mixed $value, bool $positive = false): int {
    $value = str_replace([',', ' ', '₱'], '', trim((string)$value));
    if (!preg_match('/^\d{1,10}(?:\.\d{1,2})?$/D', $value)) og_fail('Enter an amount in pesos with at most two decimal places.', 422);
    $parts = explode('.', $value);
    $cents = ((int)$parts[0]) * 100 + (int)str_pad($parts[1] ?? '', 2, '0');
    if ($cents > 99_999_999_999) og_fail('The amount is larger than the system supports.', 422);
    if ($positive && $cents <= 0) og_fail('The amount must be greater than zero.', 422);
    return $cents;
}

function ar_peso(int|string|null $cents): string {
    return '₱'.number_format(((int)$cents) / 100, 2);
}

/** Short peso for summaries: ₱1.2M, ₱350K, ₱9,500. */
function ar_peso_short(int $cents): string {
    $p = $cents / 100;
    if ($p >= 1_000_000) return '₱'.rtrim(rtrim(number_format($p / 1_000_000, 2), '0'), '.').'M';
    if ($p >= 100_000) return '₱'.number_format($p / 1000).'K';
    if ($p >= 10_000) return '₱'.rtrim(rtrim(number_format($p / 1000, 1), '0'), '.').'K';
    return '₱'.number_format($p);
}

/** Required/optional text with length limit. */
function ar_text(array $data, string $key, int $max, bool $required = true, string $label = ''): string {
    $value = $data[$key] ?? '';
    if (!is_scalar($value)) og_fail('Check the '.($label ?: $key).' field.', 422);
    $value = trim(preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F]/', '', (string)$value));
    if ($required && $value === '') og_fail('Enter the '.($label ?: $key).'.', 422);
    if (mb_strlen($value) > $max) og_fail('The '.($label ?: $key).' is too long (maximum '.$max.' characters).', 422);
    return $value;
}

function ar_choice(array $data, string $key, array $allowed, string $label): string {
    $value = (string)($data[$key] ?? '');
    if (!in_array($value, $allowed, true)) og_fail('Choose a valid '.$label.'.', 422);
    return $value;
}

/** yyyy-mm-dd (Philippine calendar date) or null. */
function ar_date(mixed $value, bool $required = false, string $label = 'date'): ?string {
    $value = trim((string)($value ?? ''));
    if ($value === '') { if ($required) og_fail('Enter the '.$label.'.', 422); return null; }
    $d = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('Asia/Manila'));
    if (!$d || $d->format('Y-m-d') !== $value) og_fail('Enter a valid '.$label.'.', 422);
    return $value;
}

/** Local "2026-09-28T14:30" (Asia/Manila) → UTC "2026-09-28 06:30:00". */
function ar_local_datetime_to_utc(mixed $value, string $label = 'date and time'): string {
    $value = trim((string)($value ?? ''));
    $d = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i', $value, new DateTimeZone('Asia/Manila'));
    if (!$d || $d->format('Y-m-d\TH:i') !== $value) og_fail('Enter a valid '.$label.'.', 422);
    return $d->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');
}

function ar_manila_today(): DateTimeImmutable {
    return new DateTimeImmutable('today', new DateTimeZone('Asia/Manila'));
}

/** Name normalised for repeat-requester matching: "Brgy. San José, Odiongan" → "brgy san jose odiongan". */
function ar_applicant_key(string $name): string {
    $name = mb_strtolower(trim($name));
    $name = strtr($name, ['á'=>'a','à'=>'a','é'=>'e','è'=>'e','í'=>'i','ì'=>'i','ó'=>'o','ò'=>'o','ú'=>'u','ù'=>'u','ñ'=>'n']);
    $name = preg_replace('/\bbarangay\b/u', 'brgy', $name);
    $name = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $name);
    return mb_substr(trim(preg_replace('/\s+/u', ' ', $name)), 0, 160);
}

function ar_reference(int $year, int $number): string {
    return sprintf('OG-AR-%04d-%04d', $year, $number);
}

/**
 * Voucher rule: total issued (not cancelled) for a request may not exceed the approved amount,
 * and may not exceed what is left of that year's budget.
 */
function ar_check_voucher(int $amount, int $approved, int $alreadyIssued, ?int $budgetRemaining): void {
    if ($amount <= 0) og_fail('The voucher amount must be greater than zero.', 422);
    $left = $approved - $alreadyIssued;
    if ($amount > $left) og_fail('This voucher is more than what is left of the approved amount ('.ar_peso(max(0, $left)).').', 422);
    if ($budgetRemaining === null) og_fail('No budget has been entered for this fiscal year yet. Set it on the Budget page first.', 409);
    if ($amount > $budgetRemaining) og_fail('Not enough budget left for this voucher. Remaining budget: '.ar_peso($budgetRemaining).'.', 409);
}

/** After release/cancel changes: which status should an approved request be in? */
function ar_status_after_vouchers(string $status, int $approved, array $vouchers): string {
    if (!in_array($status, ['approved','processing','completed'], true)) return $status;
    $issued = 0; $released = 0; $active = 0; $unreleased = 0;
    foreach ($vouchers as $v) {
        if (($v['Status'] ?? '') !== 'issued') continue;
        $active++; $issued += (int)$v['AmountCents'];
        if (!empty($v['ReleasedOn'])) $released += (int)$v['AmountCents']; else $unreleased++;
    }
    if ($active === 0) return 'approved';
    if ($unreleased === 0 && $issued >= $approved) return 'completed';
    return 'processing';
}

/** Pesos in words for OBR/DV: 12500.50 → "Twelve Thousand Five Hundred Pesos and 50/100". */
function ar_peso_words(int $cents): string {
    $ones = ['','One','Two','Three','Four','Five','Six','Seven','Eight','Nine','Ten','Eleven','Twelve','Thirteen','Fourteen',
        'Fifteen','Sixteen','Seventeen','Eighteen','Nineteen'];
    $tens = ['','','Twenty','Thirty','Forty','Fifty','Sixty','Seventy','Eighty','Ninety'];
    $three = function (int $n) use ($ones, $tens): string {
        $out = [];
        if ($n >= 100) { $out[] = $ones[intdiv($n, 100)].' Hundred'; $n %= 100; }
        if ($n >= 20) { $out[] = $tens[intdiv($n, 10)].($n % 10 ? '-'.$ones[$n % 10] : ''); }
        elseif ($n > 0) { $out[] = $ones[$n]; }
        return implode(' ', $out);
    };
    $pesos = intdiv($cents, 100); $centavos = $cents % 100;
    if ($pesos === 0) $words = 'Zero';
    else {
        $parts = []; $scales = ['', 'Thousand', 'Million', 'Billion'];
        for ($i = 0; $pesos > 0; $i++, $pesos = intdiv($pesos, 1000)) {
            $chunk = $pesos % 1000;
            if ($chunk) array_unshift($parts, trim($three($chunk).' '.$scales[$i]));
        }
        $words = implode(' ', $parts);
    }
    return $words.(intdiv($cents, 100) === 1 ? ' Peso' : ' Pesos').' and '.str_pad((string)$centavos, 2, '0', STR_PAD_LEFT).'/100';
}

/**
 * Plain-language summary for the home page — rules, not AI, so it costs nothing to run.
 * $f keys: waiting, oldestWaitingDays, received, returned, approvedNoVoucher, unreleasedCount, unreleasedOldestDays,
 *          total, issued, remaining, pending, monthlyAvg, runOutDate (Y-m-d|null), year, onBehalfWeek
 */
function ar_summary(array $f, string $audience): array {
    $lines = [];
    $plural = fn(int $n, string $one, string $many = '') => $n.' '.($n === 1 ? $one : ($many ?: $one.'s'));
    $waiting = (int)($f['waiting'] ?? 0);
    if ($audience === 'approver') {
        if ($waiting) $lines[] = $plural($waiting, 'request is', 'requests are').' waiting for approval'
            .(($f['oldestWaitingDays'] ?? 0) > 0 ? '; the oldest has waited '.$plural((int)$f['oldestWaitingDays'], 'day').'.' : '.');
        else $lines[] = 'Nothing is waiting for approval right now.';
    } else {
        $todo = [];
        if (!empty($f['received'])) $todo[] = $plural((int)$f['received'], 'new request').' to submit';
        if (!empty($f['returned'])) $todo[] = $plural((int)$f['returned'], 'returned request').' to correct';
        if (!empty($f['approvedNoVoucher'])) $todo[] = $plural((int)$f['approvedNoVoucher'], 'approved request').' without a voucher';
        if ($todo) $lines[] = 'You have '.ar_join($todo).'.';
        else $lines[] = 'Your queue is clear.';
        if ($waiting) $lines[] = $plural($waiting, 'request is', 'requests are').' with the Governor for approval.';
        if (!empty($f['unreleasedCount'])) $lines[] = $plural((int)$f['unreleasedCount'], 'voucher').' not yet marked released'
            .(($f['unreleasedOldestDays'] ?? 0) >= 7 ? ' — the oldest was issued '.$plural((int)$f['unreleasedOldestDays'], 'day').' ago.' : '.');
    }
    $total = (int)($f['total'] ?? 0);
    if ($total > 0) {
        $remaining = (int)$f['remaining'];
        $pct = (int)round(max(0, $remaining) * 100 / $total);
        $line = ar_peso_short(max(0, $remaining)).' of the '.$f['year'].' budget remains ('.$pct.'%)';
        if (!empty($f['pending'])) $line .= ', with '.ar_peso_short((int)$f['pending']).' approved but not yet vouchered';
        $lines[] = $line.'.';
        if (!empty($f['runOutDate'])) {
            $d = DateTimeImmutable::createFromFormat('!Y-m-d', $f['runOutDate']);
            $lines[] = 'At the current pace, the budget runs out around '.$d->format('F j').'.';
        } elseif (!empty($f['monthlyAvg'])) {
            $lines[] = 'At the current pace of '.ar_peso_short((int)$f['monthlyAvg']).' a month, the budget lasts the year.';
        }
        if (!empty($f['pending']) && (int)$f['pending'] > $remaining) $lines[] = 'Approved amounts are now larger than the remaining budget.';
    } elseif (isset($f['year'])) {
        $lines[] = 'No budget has been entered for '.$f['year'].' yet.';
    }
    return $lines;
}

function ar_join(array $items): string {
    if (count($items) <= 1) return implode('', $items);
    return implode(', ', array_slice($items, 0, -1)).' and '.end($items);
}

/** When will the budget run out? Returns Y-m-d if before year end, else null. */
function ar_run_out_date(int $remaining, int $issuedThisYear, DateTimeImmutable $today): ?string {
    $dayOfYear = (int)$today->format('z') + 1;
    if ($issuedThisYear <= 0 || $dayOfYear < 14 || $remaining <= 0) return $remaining <= 0 && $issuedThisYear > 0 ? $today->format('Y-m-d') : null;
    $perDay = $issuedThisYear / $dayOfYear;
    $days = (int)floor($remaining / $perDay);
    $date = $today->modify('+'.$days.' days');
    return $date->format('Y') === $today->format('Y') ? $date->format('Y-m-d') : null;
}
