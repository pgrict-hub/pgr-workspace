<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.3.1 — what the installation check (setup_check.php) reads from connection.php's own text:
 *   - a setting written twice in the same list. PHP silently keeps only the LAST one (field report: an IT Support address added as a second
 *     'service_urls' line was never used, and the card kept opening support.romblon.com.ph);
 *   - names PGR-WORKSPACE does not use inside 'service_urls', 'sso_secrets' and 'sso_urls', and top-level names one letter or two away from
 *     those settings (a misspelled name is ignored just as silently).
 * Only key NAMES and line numbers are returned: no value of connection.php ever leaves these functions.
 */

const PGR_CONFIG_GROUPS = [
    'service_urls' => ['id', 'dmts', 'pto_cheque', 'it_support', 'pto_sms'],
    'sso_secrets'  => ['dmts', 'og', 'it_support'],
    'sso_urls'     => ['dmts', 'og', 'it_support'],
];
const PGR_CONFIG_NEAR = ['service_urls', 'sso_secrets', 'sso_urls', 'sso_issuer'];

/**
 * A key as it may be shown: a short name (a letter, then letters, digits or _, at most 24 characters — every setting name is), or null. A key that
 * looks like a value (a secret or an address written where the name belongs, a number) is never shown (final review I1).
 */
function pgr_config_name(mixed $k): ?string { return is_string($k) && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,23}$/D', $k) ? $k : null; }

/**
 * Keys written more than once in one array literal of $php (the text of connection.php): [['key'=>…, 'in'=>the key that holds that list ('' = the
 * top level or a list not held by a key), 'lines'=>[…]]], inner lists first. 'key' / 'in' are null when that key looks like a value (pgr_config_name). Comments, indexes like $c['x'] and values are never counted. Text that is
 * not PHP gives [].
 */
function pgr_config_duplicates(string $php): array {
    try { $tokens = token_get_all($php, TOKEN_PARSE); } catch (Throwable $e) { return []; }
    $sig = [];   // the significant tokens: [id or the character itself, text, line]
    $line = 1;
    foreach ($tokens as $t) {
        if (is_array($t)) { $line = $t[2]; if (!in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_OPEN_TAG], true)) $sig[] = [$t[0], $t[1], $t[2]]; $line += substr_count($t[1], "\n"); }
        else $sig[] = [$t, $t, $line];
    }
    $stack = []; $out = [];
    $unquote = static function (string $s): string {
        $q = $s[0]; $body = substr($s, 1, -1);
        return $q === "'" ? str_replace(["\\'", '\\\\'], ["'", '\\'], $body) : stripcslashes($body);
    };
    $n = count($sig);
    for ($i = 0; $i < $n; $i++) {
        [$id, $text, $ln] = $sig[$i];
        $prev = $sig[$i - 1][0] ?? null;
        if ($id === '[' || ($id === '(' && $prev === T_ARRAY)) {
            $isIndex = $id === '[' && in_array($prev, [T_VARIABLE, ']', ')', '}', T_STRING, T_CONSTANT_ENCAPSED_STRING], true);
            $holder = '';
            $at = $id === '(' ? $i - 2 : $i - 1;   // array( … ): the token before "array"
            if (($sig[$at][0] ?? null) === T_DOUBLE_ARROW && ($sig[$at - 1][0] ?? null) === T_CONSTANT_ENCAPSED_STRING) $holder = $unquote((string)$sig[$at - 1][1]);
            $stack[] = ['array'=>!$isIndex, 'close'=>$id === '[' ? ']' : ')', 'in'=>$holder === '' ? '' : pgr_config_name($holder), 'keys'=>[]];
            continue;
        }
        if ($id === '(') { $stack[] = ['array'=>false, 'close'=>')', 'in'=>'', 'keys'=>[]]; continue; }
        if ($id === ']' || $id === ')') {
            while ($stack) {
                $f = array_pop($stack);
                if ($f['array']) foreach ($f['keys'] as $k => $lines) if (count($lines) > 1) $out[] = ['key'=>pgr_config_name((string)$k), 'in'=>$f['in'], 'lines'=>$lines];
                if ($f['close'] === $id) break;
            }
            continue;
        }
        if ($id === T_DOUBLE_ARROW && $stack && end($stack)['array'] && ($sig[$i - 1][0] ?? null) === T_CONSTANT_ENCAPSED_STRING) {
            $k = $unquote((string)$sig[$i - 1][1]);
            $stack[count($stack) - 1]['keys'][$k][] = (int)$sig[$i - 1][2];
        }
    }
    return $out;
}

/**
 * Names in the loaded settings that PGR-WORKSPACE does not use: [['key'=>…, 'in'=>'' (top level) or the group, 'hint'=>the name most likely meant, or '']].
 * 'key' is null (and 'hint' '') for an entry with no name or a name that looks like a value: it is never shown, and no name is guessed for it.
 * Top level: only names one or two letters away from the hand-over settings (other top-level names belong to other modules and are not judged).
 */
function pgr_config_unknown(array $cfg): array {
    $out = [];
    $closest = static function (string $k, array $known, int $max): string {
        $best = ''; $bd = $max + 1;
        foreach ($known as $w) { $dist = levenshtein(strtolower($k), $w); if ($dist < $bd) { $bd = $dist; $best = $w; } }
        return $bd <= $max ? $best : '';
    };
    foreach (array_keys($cfg) as $k) {
        if (($k = pgr_config_name($k)) === null || in_array($k, PGR_CONFIG_NEAR, true)) continue;
        if (($h = $closest($k, PGR_CONFIG_NEAR, 2)) !== '') $out[] = ['key'=>$k, 'in'=>'', 'hint'=>$h];
    }
    foreach (PGR_CONFIG_GROUPS as $g => $known) {
        if (!is_array($cfg[$g] ?? null)) continue;
        foreach (array_keys($cfg[$g]) as $raw) {
            if (($k = pgr_config_name($raw)) === null) { $out[] = ['key'=>null, 'in'=>$g, 'hint'=>'']; continue; }
            if (in_array($k, $known, true)) continue;
            $out[] = ['key'=>$k, 'in'=>$g, 'hint'=>$g === 'service_urls' && strtolower($k) === 'og' ? 'og_workspace_url' : $closest($k, $known, 3)];
        }
    }
    return $out;
}

/** "lines 4 and 8", "lines 3, 9 and 12". */
function pgr_config_lines(array $lines): string {
    $l = array_map('strval', $lines); $last = array_pop($l);
    return 'lines '.($l ? implode(', ', $l).' and ' : '').$last;
}
