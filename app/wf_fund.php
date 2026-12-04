<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.2.0 — the travel request's Source of fund, chosen from a list of offices (read only).
 *
 *   1. MasterList dbo.OfficeMainCat (OfficeSysID, OfficeName, OfficeAb, OfficeCode) — the list the old portal's address_api.php served
 *      for the same field, read the way Job Orders reads it (app/joborders.php: lookup login, OG login, then Windows authentication).
 *   2. When MasterList cannot be read (or holds no usable row): the Tracking System's own office list (dbo.offices, active offices).
 *   3. When neither can be read: the office is typed, as in v4.1.1 ('fund_typed' records it).
 * The browser sends only the chosen office's key ('m:<OfficeSysID>' or 'd:<OfficeAb>'); the name, abbreviation, MasterList id and office
 * code are always taken from the list on the server, never from the browser's text.
 */

const WF_FUND_CHOOSE = 'Choose the source of fund from the list.';
const WF_FUND_DOWN = 'The office list cannot be read right now. Try again in a moment.';

/** Whitespace tidied, cut to $max characters. */
function wf_fund_clean(mixed $v, int $max): string { return mb_substr(trim((string)preg_replace('/\s+/u', ' ', (string)($v ?? ''))), 0, $max); }

/** One list: 'm' = MasterList, 'd' = the Tracking System. null = it cannot be read (or has no usable row). Read once per request; $fresh forgets both lists first. */
function wf_fund_kind(string $kind, bool $fresh = false): ?array {
    static $cache = [];
    if ($fresh) $cache = [];
    if (array_key_exists($kind, $cache)) return $cache[$kind];
    $rows = null;
    try {
        if ($kind === 'm') {
            if (!function_exists('jo_masterlist_db') || !function_exists('jo_ext_all')) require_once __DIR__.'/joborders.php';
            $conn = jo_masterlist_db();
            if ($conn) $rows = jo_ext_all($conn, 'SELECT OfficeSysID, OfficeName, OfficeAb, OfficeCode FROM dbo.OfficeMainCat ORDER BY OfficeName');
        } else {
            $rows = dmts_enabled() ? dmts_all('SELECT OfficeAb, OfficeName FROM dbo.offices WHERE is_active=1 ORDER BY OfficeName') : null;   // v4.6.1: the Tracking System's own list, on its own connection (not the engine's)
        }
    } catch (Throwable $e) { error_log('PGR source of fund ('.($kind === 'm' ? 'MasterList' : 'Tracking System offices').'): '.get_class($e)); $rows = null; }
    $out = [];
    foreach ($rows ?? [] as $r) {
        $ab = mb_strtoupper(wf_fund_clean($r['OfficeAb'] ?? '', 100)); $name = wf_fund_clean($r['OfficeName'] ?? '', 200);
        if ($ab === '' || $name === '') continue;
        if ($kind === 'm') {
            $id = filter_var($r['OfficeSysID'] ?? null, FILTER_VALIDATE_INT);
            if ($id === false || isset($out['m:'.$id])) continue;
            $out['m:'.$id] = ['key'=>'m:'.$id, 'id'=>$id, 'ab'=>$ab, 'name'=>$name, 'code'=>wf_fund_clean($r['OfficeCode'] ?? '', 50)];
        } elseif (!isset($out['d:'.$ab])) {
            $out['d:'.$ab] = ['key'=>'d:'.$ab, 'id'=>null, 'ab'=>$ab, 'name'=>$name, 'code'=>''];
        }
    }
    $out = array_values($out);
    usort($out, fn($a, $b) => strnatcasecmp($a['name'], $b['name']) ?: strcmp($a['key'], $b['key']));
    return $cache[$kind] = $out ?: null;
}

/** The list the form offers: MasterList's, else the Tracking System's, else none (the office is typed). */
function wf_fund_offices(bool $fresh = false): array {
    $m = wf_fund_kind('m', $fresh);
    if ($m !== null) return ['source'=>'masterlist', 'offices'=>$m];   // the Tracking System list is read only when MasterList cannot be
    $d = wf_fund_kind('d');
    if ($d !== null) return ['source'=>'dmts', 'offices'=>$d];
    return ['source'=>'none', 'offices'=>[]];
}

/**
 * The one office of $list that typed text names: by abbreviation when one was typed (case and spaces ignored), otherwise by name. null when no
 * office or more than one office matches (nothing is guessed). The browser uses the same rule (assets/workflow.js fundMatch).
 */
function wf_fund_typed_match(array $list, array $d): ?array {
    $norm = static fn(mixed $v): string => mb_strtolower(wf_fund_clean(is_string($v) ? $v : '', 200));
    $ab = $norm($d['source_of_fund_office_ab'] ?? ''); $name = $norm($d['source_of_fund_office_name'] ?? '');
    if ($ab === '' && $name === '') return null;
    $hits = array_values(array_filter($list, fn($o) => $ab !== '' ? mb_strtolower($o['ab']) === $ab : mb_strtolower($o['name']) === $name));
    return count($hits) === 1 ? $hits[0] : null;
}

/**
 * The Source of fund of one travel request: ['source_of_fund_key', 'source_of_fund_office_id', '…_name', '…_ab', '…_code', 'fund_typed'] — the key is kept
 * with the request, so a draft submitted from its own page (or reopened) keeps its office.
 * A key is looked up in the list of its own kind (503 when that list cannot be read now, 422 when the office is not in it). Without a key,
 * typed text is taken only when no list can be read. Submitting with an amount and no Source of fund keeps the v4.1.1 message (400).
 */
function wf_fund_resolve(array $d, bool $submit, bool $hasAmount): array {
    $out = ['source_of_fund_key'=>'', 'source_of_fund_office_id'=>null, 'source_of_fund_office_name'=>'', 'source_of_fund_office_ab'=>'', 'source_of_fund_office_code'=>'', 'fund_typed'=>false];
    $raw = $d['source_of_fund_key'] ?? '';
    if (!is_string($raw)) og_fail(WF_FUND_CHOOSE, 422);
    $key = trim($raw);
    if ($key !== '') {
        if (strlen($key) > 120 || !preg_match('/^(?:m:[1-9]\d{0,9}|d:\S.{0,99})$/u', $key)) og_fail(WF_FUND_CHOOSE, 422);
        $list = wf_fund_kind($key[0]);
        if ($list === null) og_fail(WF_FUND_DOWN, 503);
        foreach ($list as $o) if ($o['key'] === $key) return ['source_of_fund_key'=>$o['key'], 'source_of_fund_office_id'=>$o['id'], 'source_of_fund_office_name'=>$o['name'], 'source_of_fund_office_ab'=>$o['ab'], 'source_of_fund_office_code'=>$o['code'], 'fund_typed'=>false];
        og_fail(WF_FUND_CHOOSE, 422);
    }
    $offered = wf_fund_offices();
    if ($offered['source'] === 'none') {
        foreach (['name'=>200, 'ab'=>100, 'code'=>50] as $k => $max) $out['source_of_fund_office_'.$k] = wf_text($d, 'source_of_fund_office_'.$k, $max);
        $out['fund_typed'] = $out['source_of_fund_office_name'] !== '' || $out['source_of_fund_office_ab'] !== '';
    } elseif (($o = wf_fund_typed_match($offered['offices'], $d)) !== null) {
        // a draft typed before the list could be read (v4.1.1, or while MasterList was down), submitted without opening the form: when its typed
        // office is exactly ONE office of the list, that office is used — every value comes from the list, never from the text
        return ['source_of_fund_key'=>$o['key'], 'source_of_fund_office_id'=>$o['id'], 'source_of_fund_office_name'=>$o['name'], 'source_of_fund_office_ab'=>$o['ab'], 'source_of_fund_office_code'=>$o['code'], 'fund_typed'=>false];
    }
    if ($submit && $hasAmount && $out['source_of_fund_office_name'] === '') og_fail('Enter the source of fund (the fund or office that pays) for the requested amount.');
    return $out;
}
