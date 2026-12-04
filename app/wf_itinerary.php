<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.8.1 — the Itinerary of Travel inside a travel request, one row per entry as on PGR's Itinerary workbook:
 *   Date | Places to be visited | Departure | Arrival | Means of transportation | Transportation | Incidental | Meals | Lodging | Total
 *   - Kept in the request's payload ('itinerary' => ['station', 'people', 'rows', 'per_person', 'travellers', 'warnings']); no table.
 *   - The form fills incidental 440, meals 660, lodging 1,100 on the first row of a date (editable); the server takes what is sent.
 *   - One route for the whole request; each traveller prints their own page (name, position, salary grade, residence).
 *   - Amount requested = one traveller's total x the number of travellers.
 *   - Amounts above the rate are allowed (decision 2026-11-27: warn only) and become filing notes the approvers see.
 *   - v4.8.0 drafts stored 'days' (legs + daily expenses per day); they are read as rows.
 */

const WF_ITIN_MODES = ['Tricycle', 'Jeepney', 'Bus', 'Van', 'Boat / Ship', 'Airplane', 'Taxi / Ride-hailing', 'Porterage', 'Government vehicle', 'Private vehicle', 'Walk', 'Other'];
const WF_ITIN_MAX_ROWS = 150;
/*
 * Daily Travel Expenses (DTE), EO No. 77, s. 2019: lodging 50%, meals 30%, incidental expenses 20% of the daily rate. On the day of
 * return to the official station (when it is not the day of arrival) only meals and incidental expenses (50%) are allowed.
 * The rate below is the one used in PGR's Itinerary workbook (PHP 2,200.00). Accounting confirms it; change it here only.
 */
const WF_DTE = ['daily'=>'2200.00', 'lodging'=>'1100.00', 'meals'=>'660.00', 'incidental'=>'440.00', 'basis'=>'EO No. 77, s. 2019'];
const WF_DTE_PARTS = ['incidental'=>'incidental expenses', 'meals'=>'meal allowance', 'lodging'=>'lodging'];

/** What the travel form needs to build the itinerary. */
function wf_itin_config(): array { return ['modes'=>WF_ITIN_MODES, 'dte'=>WF_DTE, 'max_rows'=>WF_ITIN_MAX_ROWS]; }

/** Centavos from a typed amount ('', '1,250', '1250.5'); $label names the field in the message. */
function wf_itin_cents(mixed $v, string $label): int {
    if ($v === null || $v === '') return 0;
    if (is_int($v) || is_float($v)) $v = (string)$v;
    if (!is_string($v)) og_fail('Check '.$label.'.', 422);
    $v = str_replace([',', ' '], '', trim($v));
    if ($v === '') return 0;
    if (!preg_match('/^\d{1,6}(?:\.\d{1,2})?$/', $v)) og_fail('Enter '.$label.' as an amount in pesos, up to 999,999.99.', 422);
    return wf_units($v, 2);
}
function wf_itin_time(mixed $v, string $label): string {
    if ($v === null || $v === '') return '';
    if (!is_string($v) || !preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $v)) og_fail('Enter '.$label.' as a time.', 422);
    return $v;
}
function wf_itin_str(mixed $v, int $max, string $label): string {
    if ($v === null) return '';
    if (!is_string($v)) og_fail('Check '.$label.'.', 422);
    $v = trim((string)preg_replace('/\s+/u', ' ', $v));
    if (mb_strlen($v) > $max) og_fail(ucfirst($label).' is too long (at most '.$max.' characters).', 422);
    return $v;
}
function wf_itin_day_label(string $ymd): string { return date('M j', (int)strtotime($ymd)); }
function wf_itin_money(int $cents): string { return number_format($cents / 100, 2); }

/** The key of a traveller in itinerary['people']: 'me' for the filer, otherwise the HRMIS id. */
function wf_itin_key(string $employeeId, string $filerId): string {
    if ($employeeId === $filerId) return 'me';
    return str_starts_with($employeeId, 'U:') ? substr($employeeId, 2) : $employeeId;
}

/** v4.8.0 drafts kept days of legs with the daily expenses on the day: the same entries as rows (the expenses on the day's last row). */
function wf_itin_rows_of(array $it): array {
    if (isset($it['rows']) && is_array($it['rows'])) return array_values($it['rows']);
    $rows = [];
    foreach ((array)($it['days'] ?? []) as $day) {
        if (!is_array($day)) continue;
        $legs = array_values(is_array($day['legs'] ?? null) ? $day['legs'] : []) ?: [[]];
        $n = count($legs);
        foreach ($legs as $i => $l) {
            $l = is_array($l) ? $l : [];
            $last = $i === $n - 1; $dte = is_array($day['dte'] ?? null) ? $day['dte'] : [];
            $from = (string)($l['from'] ?? ''); $to = (string)($l['to'] ?? '');
            $rows[] = ['date'=>$day['date'] ?? '', 'place'=>$from !== '' && $to !== '' ? $from.' to '.$to : $from.$to, 'dep'=>$l['dep'] ?? '', 'arr'=>$l['arr'] ?? '', 'mode'=>$l['mode'] ?? '',
                'transport'=>$l['fare'] ?? '', 'incidental'=>$last ? ($dte['incidental'] ?? '') : '', 'meals'=>$last ? ($dte['meals'] ?? '') : '', 'lodging'=>$last ? ($dte['lodging'] ?? '') : ''];
        }
    }
    return $rows;
}

/**
 * The itinerary of a travel request, checked: [] when nothing was entered. $keys: the travellers' keys (wf_itin_key) — people outside
 * them are dropped. Amounts are returned in centavos. Returns ['station','people','rows','per_person','warnings'].
 */
function wf_itin_parse(mixed $raw, string $from, string $to, array $keys, bool $submit): array {
    if ($raw === null || $raw === '' || $raw === []) return [];
    if (!is_array($raw)) og_fail('Check the itinerary.', 422);
    $out = ['station'=>wf_itin_str($raw['station'] ?? '', 150, 'the official station'), 'people'=>[], 'rows'=>[]];
    $people = is_array($raw['people'] ?? null) ? $raw['people'] : [];
    foreach ($keys as $k) {
        $p = is_array($people[$k] ?? null) ? $people[$k] : [];
        $out['people'][$k] = ['sg'=>wf_itin_str($p['sg'] ?? '', 20, 'the salary grade'), 'residence'=>wf_itin_str($p['residence'] ?? '', 150, 'the residence')];
    }
    $rows = wf_itin_rows_of($raw);
    if (count($rows) > WF_ITIN_MAX_ROWS) og_fail('The itinerary has more than '.WF_ITIN_MAX_ROWS.' rows.', 422);
    $total = 0; $perDate = [];
    foreach ($rows as $i => $row) {
        if (!is_array($row)) og_fail('Check the itinerary rows.', 422);
        $n = 'row '.($i + 1);
        $x = ['date'=>trim((string)($row['date'] ?? '')), 'place'=>wf_itin_str($row['place'] ?? '', 160, 'the place to be visited ('.$n.')'),
            'dep'=>wf_itin_time($row['dep'] ?? '', 'the departure time ('.$n.')'), 'arr'=>wf_itin_time($row['arr'] ?? '', 'the arrival time ('.$n.')'),
            'mode'=>wf_itin_str($row['mode'] ?? '', 40, 'the means of transportation ('.$n.')')];
        foreach (['transport'=>'the transportation', 'incidental'=>'the incidental expenses', 'meals'=>'the meal allowance', 'lodging'=>'the lodging'] as $k => $label) $x[$k] = wf_itin_cents($row[$k] ?? '', $label.' ('.$n.')');
        $sum = $x['transport'] + $x['incidental'] + $x['meals'] + $x['lodging'];
        if ($x['place'] === '' && $x['dep'] === '' && $x['arr'] === '' && $x['mode'] === '' && $sum === 0) continue;   // an empty row
        if ($x['date'] === '') { if ($submit) og_fail('Itinerary '.$n.': choose the date.', 422); }
        else {
            $x['date'] = wf_date($x['date'], 'itinerary date ('.$n.')');
            if ($x['date'] < $from || $x['date'] > $to) og_fail('Itinerary '.$n.' ('.wf_itin_day_label($x['date']).') is outside the travel dates.', 422);
        }
        if ($submit && $x['transport'] > 0 && $x['mode'] === '') og_fail('Itinerary '.$n.': choose the means of transportation.', 422);
        if ($submit && $x['place'] === '' && $x['mode'] !== '' && $x['mode'] !== 'Porterage') og_fail('Itinerary '.$n.': enter the place to be visited.', 422);
        $total += $sum;
        if ($x['date'] !== '') foreach (array_keys(WF_DTE_PARTS) as $k) $perDate[$x['date']][$k] = ($perDate[$x['date']][$k] ?? 0) + $x[$k];
        $x['seq'] = count($out['rows']);
        $out['rows'][] = $x;
    }
    if (!$out['rows']) return [];
    usort($out['rows'], fn($a, $b) => [$a['date'] === '' ? '9999-99-99' : $a['date'], $a['seq']] <=> [$b['date'] === '' ? '9999-99-99' : $b['date'], $b['seq']]);   // by date, keeping the order typed within a date
    foreach ($out['rows'] as &$r) unset($r['seq']);
    unset($r);
    ksort($perDate);
    $warn = [];
    foreach ($perDate as $date => $dte) $warn = array_merge($warn, wf_itin_day_warnings((string)$date, $from, $to, $dte));
    $out['per_person'] = $total;
    $out['warnings'] = $warn;
    return $out;
}

/** The notes for one date's daily travel expenses above the rate (never blocking). */
function wf_itin_day_warnings(string $date, string $from, string $to, array $dte): array {
    $dl = wf_itin_day_label($date); $w = [];
    $returnDay = $date === $to && $to !== $from;
    foreach (WF_DTE_PARTS as $part => $label) {
        $v = (int)($dte[$part] ?? 0);
        $cap = ($returnDay && $part === 'lodging') ? 0 : wf_units(WF_DTE[$part], 2);
        if ($v > $cap) $w[] = $cap === 0
            ? 'Itinerary '.$dl.': lodging PHP '.wf_itin_money($v).' is claimed on the day of return. '.WF_DTE['basis'].' allows only meals and incidental expenses on that day.'
            : 'Itinerary '.$dl.': '.$label.' PHP '.wf_itin_money($v).' is above the rate of PHP '.wf_itin_money($cap).' a day ('.WF_DTE['basis'].').';
    }
    return $w;
}

/**
 * Adds the itinerary to a travel payload whose travellers are known, and sets the amount requested from it:
 * one traveller's total x the number of travellers. No itinerary = no amount requested.
 */
function wf_itin_apply(array &$p, array $applicant, array $d, bool $submit): void {
    $filer = (string)$applicant['id'];
    if (($p['travel_mode'] ?? 'self') === 'group') {
        $keys = [];
        foreach ((array)($p['travellers'] ?? []) as $t) $keys[] = isset($t['employee_id']) && (string)$t['employee_id'] === $filer ? 'me' : (string)($t['hrmis_id'] ?? '');
        $keys = array_values(array_filter($keys, fn($k) => $k !== ''));
    } else $keys = ['me'];
    $it = wf_itin_parse($d['itinerary'] ?? null, $p['date_from'], $p['date_to'], $keys, $submit);
    if (!$it) {   // no itinerary, no amount. A draft saved before v4.8.0 keeps its typed amount until it is submitted.
        $raw = str_replace(',', '', trim((string)($d['amount'] ?? '0')));
        $typed = $raw === '' ? 0 : wf_units($raw, 2);
        if ($typed > 0 && $submit) og_fail('Enter the itinerary of travel: the amount requested now comes from its total.', 422);
        $p['amount'] = wf_decimal($submit ? 0 : $typed, 2);
        return;
    }
    $count = max(1, count($keys));
    $cents = $it['per_person'] * $count;
    if ($cents > 999999999) og_fail('The amount requested is too large. Split the travellers into more than one request.', 422);
    foreach ($it['rows'] as &$row) foreach (['transport', 'incidental', 'meals', 'lodging'] as $k) $row[$k] = wf_decimal($row[$k], 2);   // stored in pesos ("1100.00")
    unset($row);
    $it['per_person'] = wf_decimal($it['per_person'], 2); $it['travellers'] = $count;
    $p['itinerary'] = $it;
    $p['amount'] = wf_decimal($cents, 2);
}

/**
 * v4.8.4 - the person's own earlier travel requests that carry an itinerary (newest first, at most 30), to start a new itinerary from one.
 * Read only. Returns the rows as stored (pesos), the official station and the filer's own salary grade / residence.
 */
function wf_itin_previous(array $actor): array {
    $rows = wf_all("SELECT TOP (30) id, kind, created_at, status, date_from, date_to, payload FROM dbo.portal_requests
        WHERE employee_id=? AND kind='travel' AND payload LIKE N'%\"itinerary\"%' ORDER BY date_from DESC, id DESC", [(string)$actor['id']]);
    $out = [];
    foreach ($rows as $r) {
        $p = wf_decode((string)$r['payload']); $it = $p['itinerary'] ?? null;
        $list = is_array($it) ? wf_itin_rows_of($it) : [];
        if (!$list) continue;
        $clean = [];
        foreach ($list as $x) $clean[] = ['date'=>(string)($x['date'] ?? ''), 'place'=>(string)($x['place'] ?? ''), 'dep'=>(string)($x['dep'] ?? ''), 'arr'=>(string)($x['arr'] ?? ''), 'mode'=>(string)($x['mode'] ?? ''),
            'transport'=>(string)($x['transport'] ?? ''), 'incidental'=>(string)($x['incidental'] ?? ''), 'meals'=>(string)($x['meals'] ?? ''), 'lodging'=>(string)($x['lodging'] ?? '')];
        $me = is_array($it['people']['me'] ?? null) ? $it['people']['me'] : [];
        $out[] = ['id'=>(int)$r['id'], 'ref'=>wf_ref($r), 'status'=>(string)$r['status'], 'title'=>(string)($p['title_activity'] ?? ''), 'to'=>(string)($p['travel_to'] ?? ''),
            'date_from'=>substr((string)$r['date_from'], 0, 10), 'date_to'=>substr((string)$r['date_to'], 0, 10), 'per_person'=>(string)($it['per_person'] ?? ''),
            'station'=>(string)($it['station'] ?? ''), 'me'=>['sg'=>(string)($me['sg'] ?? ''), 'residence'=>(string)($me['residence'] ?? '')], 'rows'=>$clean];
    }
    return $out;
}
