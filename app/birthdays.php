<?php
declare(strict_types=1);
/*
 * Birthday greeting (v3.76) — "Birthdays today" on the Home screen (desktop and phone), from HRMIS.
 * Privacy rules:
 *   - HRMIS is only read. A birth date is never copied into OG, never shown, and never sent to the browser:
 *     the screen gets names and offices only (no year, no age, no date of birth).
 *   - Only active HRMIS employees. Feb 29 birthdays are greeted on Feb 28 in years that have no Feb 29.
 *   - A celebrant can hide their own greeting (OGB_OptOut) — then nobody sees it and no notification is made.
 *   - The day's names are cached for the day in OGI_Cache (no birth dates in the cache either).
 * Where the birth date sits in HRMIS is found automatically (a column named like "BirthDate" in dbo.UsersProfile or in a table
 * linked by PersonalInfoId). If IT prefers, connection.php can name it:
 *   'hrmis_birth_table' => 'PersonalInfo', 'hrmis_birth_column' => 'BirthDate', 'hrmis_birth_key' => 'PersonalInfoId'
 * Notification 'birthday': one per celebrant per day, sent by the regular notify tick (and when the Home card loads).
 */
require_once __DIR__.'/core.php';
require_once __DIR__.'/photos.php';
if (!function_exists('ogt_run_sql')) require_once __DIR__.'/projects.php';

const OGB_DATE_TYPES = ['date', 'datetime', 'datetime2', 'smalldatetime'];
const OGB_TEXT_TYPES = ['varchar', 'nvarchar', 'char', 'nchar'];

function ogb_ready(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $try = function () { try { og_one('SELECT TOP (1) 1 AS x FROM dbo.OGB_OptOut'); og_one('SELECT TOP (1) 1 AS x FROM dbo.OGI_Cache'); return true; } catch (Throwable $e) { return false; } };
    if (!$try()) { try { ogt_run_sql('030_og_birthdays.sql'); } catch (Throwable $e) { error_log('OG birthdays: '.$e->getMessage()); } }
    return $ok = $try();
}
function ogb_now(): DateTimeImmutable { return new DateTimeImmutable('now', new DateTimeZone('Asia/Manila')); }

/* ----------------------------------------------------------------------- small cache (OGI_Cache) */
function ogb_cache_get(string $key): ?array {
    try { $r = og_one('SELECT Payload FROM dbo.OGI_Cache WHERE CacheKey=? AND ExpiresAt>SYSUTCDATETIME()', [$key]); $c = $r ? json_decode((string)$r['Payload'], true) : null; return is_array($c) ? $c : null; }
    catch (Throwable) { return null; }
}
function ogb_cache_put(string $key, array $data, int $ttl): void {
    try {
        $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
        og_exec('UPDATE dbo.OGI_Cache SET Payload=?, ExpiresAt=DATEADD(second, ?, SYSUTCDATETIME()), CreatedAt=SYSUTCDATETIME() WHERE CacheKey=?', [$json, $ttl, $key]);
        og_exec('INSERT INTO dbo.OGI_Cache (CacheKey, Payload, ExpiresAt) SELECT ?, ?, DATEADD(second, ?, SYSUTCDATETIME()) WHERE NOT EXISTS (SELECT 1 FROM dbo.OGI_Cache WHERE CacheKey=?)', [$key, $json, $ttl, $key]);
    } catch (Throwable $e) { error_log('OG birthdays cache: '.$e->getMessage()); }
}

/* ----------------------------------------------------------------------- where the birth date is in HRMIS */
function ogb_ident(string $v): bool { return (bool)preg_match('/^[A-Za-z][A-Za-z0-9_]{0,63}$/D', $v); }

/**
 * ['table'=>'UsersProfile'|'…', 'column'=>…, 'key'=>…|'' (empty = same table as UsersProfile), 'text'=>bool] or ['error'=>why].
 * Cached 6 hours (10 minutes when nothing was found, so a fix by IT is picked up quickly).
 */
function ogb_source(): array {
    $c = ogb_cache_get('bday|src'); if ($c) return $c;
    $cfg = []; try { $cfg = og_config(); } catch (Throwable) {}
    $t = trim((string)($cfg['hrmis_birth_table'] ?? '')); $col = trim((string)($cfg['hrmis_birth_column'] ?? '')); $key = trim((string)($cfg['hrmis_birth_key'] ?? 'PersonalInfoId'));
    if ($t !== '' && $col !== '') {
        $src = ogb_ident($t) && ogb_ident($col) && ogb_ident($key)
            ? ['table'=>$t, 'column'=>$col, 'key'=>strcasecmp($t, 'UsersProfile') === 0 ? '' : $key, 'text'=>false, 'how'=>'connection.php']
            : ['error'=>'The birth-date names in connection.php (hrmis_birth_table / hrmis_birth_column / hrmis_birth_key) may only contain letters, digits and underscore.'];
        ogb_cache_put('bday|src', $src, isset($src['error']) ? 600 : 21600);
        return $src;
    }
    try {
        $rows = og_all("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS d FROM INFORMATION_SCHEMA.COLUMNS WHERE TABLE_SCHEMA='dbo'
            AND (COLUMN_NAME LIKE '%birth%' OR COLUMN_NAME LIKE '%bday%' OR COLUMN_NAME LIKE 'dob' OR COLUMN_NAME='PersonalInfoId')", [], 'hrmis');
    } catch (Throwable $e) { error_log('OG birthdays discovery: '.$e->getMessage()); return ['error'=>'OG could not read the HRMIS column list.']; }
    $keyed = []; $cands = [];
    foreach ($rows as $r) {
        $tn = (string)$r['t']; $cn = (string)$r['c']; $dt = strtolower((string)$r['d']);
        if (strcasecmp($cn, 'PersonalInfoId') === 0) { $keyed[strtolower($tn)] = true; continue; }
        if (!ogb_ident($tn) || !ogb_ident($cn)) continue;
        if (preg_match('/place|city|province|country|order|cert|time|plac|town|barangay/i', $cn)) continue;
        $isDate = in_array($dt, OGB_DATE_TYPES, true); $isText = in_array($dt, OGB_TEXT_TYPES, true);
        if (!$isDate && !$isText) continue;
        $score = ($isDate ? 20 : 0) + (preg_match('/^(birth_?date|date_?of_?birth|birthday|dob)$/i', $cn) ? 10 : 0) + (strcasecmp($tn, 'UsersProfile') === 0 ? 5 : 0)
               + (preg_match('/^(user|person|personal|employee|profile)/i', $tn) ? 2 : 0);
        $cands[] = ['table'=>$tn, 'column'=>$cn, 'text'=>$isText, 'score'=>$score];
    }
    usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
    foreach ($cands as $cand) {
        $own = strcasecmp($cand['table'], 'UsersProfile') === 0;
        if ($own || isset($keyed[strtolower($cand['table'])])) {
            $src = ['table'=>$cand['table'], 'column'=>$cand['column'], 'key'=>$own ? '' : 'PersonalInfoId', 'text'=>$cand['text'], 'how'=>'auto'];
            ogb_cache_put('bday|src', $src, 21600);
            return $src;
        }
    }
    $src = ['error'=>$cands
        ? 'OG found a birth-date column ('.$cands[0]['table'].'.'.$cands[0]['column'].') but could not link it to dbo.UsersProfile. Add hrmis_birth_table, hrmis_birth_column and hrmis_birth_key to connection.php.'
        : 'OG could not find a birth-date column in HRMIS. Add hrmis_birth_table and hrmis_birth_column to connection.php.'];
    ogb_cache_put('bday|src', $src, 600);
    return $src;
}

/* ----------------------------------------------------------------------- who has a birthday */
/** The month/day pairs greeted on this date (Feb 29 joins Feb 28 in years without a Feb 29). */
function ogb_month_days(DateTimeImmutable $day): array {
    $md = [[(int)$day->format('n'), (int)$day->format('j')]];
    if ($day->format('m-d') === '02-28' && $day->format('L') === '0') $md[] = [2, 29];
    return $md;
}
/** Active HRMIS employees with a birthday on $day: [{hrmis, first, name, dept}] — null when the birth-date field is not available. */
function ogb_celebrants(DateTimeImmutable $day): ?array {
    $key = 'bday|'.$day->format('Y-m-d');
    $c = ogb_cache_get($key); if ($c && isset($c['people'])) return $c['people'];
    $src = ogb_source(); if (isset($src['error'])) return null;
    $col = '['.$src['column'].']';
    $alias = $src['key'] === '' ? 'u' : 'b';   // the birth date sits in UsersProfile itself, or in a table linked by PersonalInfoId
    $expr = "TRY_CONVERT(date, $alias.$col)";
    $join = $src['key'] === '' ? '' : "JOIN dbo.[{$src['table']}] b ON b.[{$src['key']}]=u.PersonalInfoId";
    $where = []; $p = [];
    foreach (ogb_month_days($day) as [$m, $d]) { $where[] = "(MONTH($expr)=? AND DAY($expr)=?)"; array_push($p, $m, $d); }
    try {
        $rows = og_all("SELECT TOP (80) u.UsersProfileId, u.FirstName, u.MiddleName, u.Surname, u.FullName, u.Department FROM dbo.UsersProfile u $join
            WHERE ISNULL(u.is_active, 1)=1 AND YEAR($expr)>1900 AND (".implode(' OR ', $where).') ORDER BY u.Surname, u.FirstName', $p, 'hrmis');
    } catch (Throwable $e) { error_log('OG birthdays query: '.$e->getMessage()); return null; }
    $people = []; $seen = [];
    foreach ($rows as $r) {
        $id = trim((string)$r['UsersProfileId']); if ($id === '' || isset($seen[$id])) continue; $seen[$id] = 1;
        $first = trim(preg_replace('/\s+/u', ' ', (string)($r['FirstName'] ?? '')));
        $name = trim(preg_replace('/\s+/u', ' ', $first.' '.(string)($r['Surname'] ?? ''))); if ($name === '') $name = trim((string)($r['FullName'] ?? ''));
        if ($name === '') continue;
        $people[] = ['hrmis'=>$id, 'first'=>$first !== '' ? $first : $name, 'name'=>mb_substr($name, 0, 120), 'dept'=>mb_substr(trim((string)($r['Department'] ?? '')), 0, 120)];
    }
    $secs = max(600, (int)$day->setTime(23, 59, 59)->format('U') - (int)ogb_now()->format('U') + 60);
    ogb_cache_put($key, ['people'=>$people], min($secs, 86400));
    return $people;
}

/* ----------------------------------------------------------------------- what the screens get */
/**
 * {available, date, people:[{id (OG user id or 0), name, first, dept, photo}], me:{celebrant, hidden}, setup?}
 * 'setup' (only for Super Admins) says why the greeting is not working yet.
 */
function ogb_today(array $user): array {
    $out = ['available'=>false, 'date'=>ogb_now()->format('Y-m-d'), 'people'=>[], 'me'=>['celebrant'=>false, 'hidden'=>false]];
    if (!ogb_ready()) { if (($user['role'] ?? '') === 'super_admin') $out['setup'] = 'The birthday tables could not be created. Run database/030_og_birthdays.sql on the OG database.'; return $out; }
    $list = ogb_celebrants(ogb_now());
    if ($list === null) { if (($user['role'] ?? '') === 'super_admin') { $s = ogb_source(); $out['setup'] = (string)($s['error'] ?? 'The birthday list could not be read from HRMIS.'); } return $out; }
    $out['available'] = true;
    $links = ogb_links($list);
    $hidden = ogb_hidden_ids();
    $photos = $links ? ogp_versions() : [];
    foreach ($list as $p) {
        $uid = $links[$p['hrmis']] ?? 0;
        $isMe = $uid > 0 && $uid === (int)$user['id'];
        $off = $uid > 0 && isset($hidden[$uid]);
        if ($isMe) $out['me'] = ['celebrant'=>true, 'hidden'=>$off, 'first'=>$p['first']];
        if ($off) continue;
        $out['people'][] = ['id'=>$uid, 'name'=>$p['name'], 'first'=>$p['first'], 'dept'=>$p['dept'], 'photo'=>$uid > 0 ? (int)($photos[$uid] ?? 0) : 0, 'me'=>$isMe];
    }
    return $out;
}
/** [HRMIS id => OG user id] for the people in the list who can use OG. */
function ogb_links(array $list): array {
    $ids = array_values(array_unique(array_column($list, 'hrmis'))); if (!$ids) return [];
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $out = [];
    foreach (og_all("SELECT id, hrmis_id FROM dbo.og_users WHERE status=N'active' AND login_allowed=1 AND hrmis_id IN ($marks)", $ids) as $r) $out[(string)$r['hrmis_id']] = (int)$r['id'];
    return $out;
}
function ogb_hidden_ids(): array {
    $out = []; foreach (og_all('SELECT UserId FROM dbo.OGB_OptOut') as $r) $out[(int)$r['UserId']] = true; return $out;
}
function ogb_set_hidden(array $user, bool $hidden): array {
    if (!ogb_ready()) og_fail('The birthday tables are not installed yet. Run database/030_og_birthdays.sql on the OG database.', 503);
    $uid = (int)$user['id'];
    if ($hidden) og_exec('INSERT INTO dbo.OGB_OptOut (UserId) SELECT ? WHERE NOT EXISTS (SELECT 1 FROM dbo.OGB_OptOut WHERE UserId=?)', [$uid, $uid]);
    else og_exec('DELETE FROM dbo.OGB_OptOut WHERE UserId=?', [$uid]);
    return ogb_today($user);
}

/* ----------------------------------------------------------------------- notification to the celebrant */
/** Once a day from 6:00 (Manila): one "Happy birthday" notification per celebrant who has an OG account and has not hidden the greeting. */
function ogb_tick(): void {
    $now = ogb_now(); if ((int)$now->format('G') < 6) return;
    $flag = 'bday|sent|'.$now->format('Y-m-d');
    if (ogb_cache_get($flag)) return;
    if (!ogb_ready()) return;
    require_once __DIR__.'/notify.php';
    $list = ogb_celebrants($now);
    if ($list === null) { ogb_cache_put($flag, ['n'=>0, 'skipped'=>1], 1800); return; }   // try again in 30 minutes (IT may fix the field)
    $hidden = ogb_hidden_ids(); $n = 0;
    foreach (ogb_links($list) as $uid) {
        if (isset($hidden[$uid])) continue;
        $n += notify_event('birthday', [['users', [$uid]]], $uid, 'home', null, 'birthday:'.$uid.':'.$now->format('Y-m-d'));
    }
    ogb_cache_put($flag, ['n'=>$n], 72000);
}
