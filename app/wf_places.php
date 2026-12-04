<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.1.1 — the travel form's places: Province → City/Municipality → Barangay from the `philippines` PSGC tables
 * (refregion, refprovince, refcitymun, refbrgy — the tables address_api.php serves). Read only.
 *   - Names are shown in normal capitalisation ("ODIONGAN" → "Odiongan", "ROMBLON (Capital)" → "Romblon").
 *   - The server checks every code and takes the names from the database, never from the browser.
 *   - A place in the National Capital Region reads "<City>, Metro Manila".
 * When the tables cannot be read, wf_places() returns null and the form falls back to typed places (as in v4.1.0).
 */
require_once __DIR__.'/wf_core.php';
if (!function_exists('wf_psgc_conn')) require_once __DIR__.'/wf_to_bridge.php';

const WF_PLACE_SMALL = ['of', 'de', 'del', 'dela', 'la', 'ng', 'sa', 'y', 'and'];
const WF_PLACE_LEVELS = ['provinces', 'cities', 'barangays'];

/** A PSGC name in display case. */
function wf_place_case(string $name): string {
    $s = trim((string)preg_replace('/\s+/u', ' ', $name));
    $s = trim((string)preg_replace('/\s*\(capital\)\s*/iu', ' ', $s));
    $parts = preg_split('/([\s\-\(\)\.\/,]+)/u', $s, -1, PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY) ?: [];
    $out = ''; $first = true;
    foreach ($parts as $p) {
        if (preg_match('/^[\s\-\(\)\.\/,]+$/u', $p)) { $out .= $p; continue; }
        $upper = mb_strtoupper($p); $lower = mb_strtolower($p);
        if (preg_match('/^(X{0,2})(IX|IV|V?I{0,3})$/', $upper) && $upper !== '' && !$first) $word = $upper;   // Roman numerals: San Jose II
        elseif (preg_match('/^[BCDFGHJKLMNPQRSTVWXZ]{2,4}$/u', $p)) $word = $p;                            // acronyms with no vowel: NCR
        elseif (!$first && in_array($lower, WF_PLACE_SMALL, true)) $word = $lower;                          // City of Manila, San Jose de Buenavista
        else $word = mb_strtoupper(mb_substr($lower, 0, 1)).mb_substr($lower, 1);
        $out .= $word; $first = false;
    }
    return $out;
}
/** The rows of a query on another database, or null when the query fails (so "cannot be read" is never mistaken for "empty"). */
function wf_ext_rows(mixed $conn, string $sql, array $params = []): ?array {
    if (!$conn) return null;
    $st = @sqlsrv_query($conn, $sql, $params);
    if ($st === false) return null;
    $rows = [];
    while ($r = sqlsrv_fetch_array($st, SQLSRV_FETCH_ASSOC)) $rows[] = $r;
    sqlsrv_free_stmt($st);
    return $rows;
}
/** One list: [['code'=>, 'name'=>], …] (provinces with Romblon first), or null when the tables cannot be read. */
function wf_places(string $level, string $code = ''): ?array {
    if (!in_array($level, WF_PLACE_LEVELS, true)) og_fail('Unknown place list.', 400);
    if (strlen($code) > 30) og_fail('Check the place code.', 400);
    $conn = wf_psgc_conn();
    $rows = match ($level) {
        'provinces' => wf_ext_rows($conn, "SELECT provCode AS code, provDesc AS name FROM dbo.refprovince ORDER BY CASE WHEN provDesc = 'ROMBLON' THEN 0 ELSE 1 END, provDesc"),
        'cities'    => wf_ext_rows($conn, 'SELECT citymunCode AS code, citymunDesc AS name FROM dbo.refcitymun WHERE provCode = ? ORDER BY citymunDesc', [$code]),
        'barangays' => wf_ext_rows($conn, 'SELECT brgyCode AS code, brgyDesc AS name FROM dbo.refbrgy WHERE citymunCode = ? ORDER BY brgyDesc', [$code]),
    };
    if ($rows === null) return null;
    return array_map(fn($r) => ['code'=>trim((string)$r['code']), 'name'=>wf_place_case((string)$r['name'])], $rows);
}
/** Whether the place lists can be read right now. */
function wf_places_ok(): bool {
    return wf_ext_rows(wf_psgc_conn(), 'SELECT TOP (1) provCode FROM dbo.refprovince') !== null;
}
/** One row from the PSGC tables, or null; 503 when the tables stopped answering. */
function wf_place_row(string $sql, string $code): ?array {
    $rows = wf_ext_rows(wf_psgc_conn(), $sql, [$code]);
    if ($rows === null) og_fail('The address lists cannot be read right now. Try again in a moment.', 503);
    return $rows[0] ?? null;
}
/**
 * The place of one side ('from' or 'to') of a travel request, checked against the PSGC tables: codes and names from the database,
 * and 'text' as it reads on the Travel Order ("Brgy. Tabing Dagat, Odiongan, Romblon"; "City of Manila, Metro Manila").
 * $required: refuse when the province or the town is missing (submitting); a draft may hold a partial place.
 */
function wf_place_resolve(array $d, string $side, bool $required): array {
    $label = $side === 'from' ? 'travelling from' : 'destination';
    $out = array_fill_keys(['region_code', 'region_desc', 'province_code', 'province_desc', 'citymun_code', 'citymun_desc', 'brgy_code', 'brgy_desc', 'text'], '');
    $pc = wf_text($d, $side.'_province_code', 30, false, 'the province'); $cc = wf_text($d, $side.'_citymun_code', 30, false, 'the city or municipality'); $bc = wf_text($d, $side.'_brgy_code', 30, false, 'the barangay');
    if ($pc === '') { if ($required) og_fail("Choose the province ($label)."); return $out; }
    $prov = wf_place_row('SELECT provCode, provDesc, regCode FROM dbo.refprovince WHERE provCode = ?', $pc);
    if (!$prov) og_fail("Choose the province ($label).");
    $out['province_code'] = trim((string)$prov['provCode']); $out['province_desc'] = trim((string)$prov['provDesc']);
    $reg = wf_place_row('SELECT regCode, regDesc FROM dbo.refregion WHERE regCode = ?', trim((string)$prov['regCode']));
    $out['region_code'] = trim((string)($reg['regCode'] ?? $prov['regCode'])); $out['region_desc'] = trim((string)($reg['regDesc'] ?? ''));
    if ($cc === '') { if ($required) og_fail("Choose the city or municipality ($label)."); return $out; }
    $city = wf_place_row('SELECT citymunCode, citymunDesc, provCode FROM dbo.refcitymun WHERE citymunCode = ?', $cc);
    if (!$city) og_fail("Choose the city or municipality ($label).");
    if (trim((string)$city['provCode']) !== $out['province_code']) og_fail('The city or municipality does not belong to the province chosen.');
    $out['citymun_code'] = trim((string)$city['citymunCode']); $out['citymun_desc'] = trim((string)$city['citymunDesc']);
    if ($bc !== '') {
        $b = wf_place_row('SELECT brgyCode, brgyDesc, citymunCode FROM dbo.refbrgy WHERE brgyCode = ?', $bc);
        if (!$b || trim((string)$b['citymunCode']) !== $out['citymun_code']) og_fail('The barangay does not belong to the city or municipality chosen.');
        $out['brgy_code'] = trim((string)$b['brgyCode']); $out['brgy_desc'] = trim((string)$b['brgyDesc']);
    }
    $ncr = $out['region_code'] === '13' || str_starts_with(mb_strtoupper($out['province_desc']), 'NCR');
    $text = wf_place_case($out['citymun_desc']).', '.($ncr ? 'Metro Manila' : wf_place_case($out['province_desc']));
    $out['text'] = ($out['brgy_desc'] !== '' ? 'Brgy. '.wf_place_case($out['brgy_desc']).', ' : '').$text;
    return $out;
}
