<?php
declare(strict_types=1);
/*
 * Directory (v3.73) — offices, officials, hospitals and agencies of the Province of Romblon, with phone numbers and emails.
 * Source: the "Romblon Provincial Directory" workbook (updated August 19, 2025), loaded once from directory/seed.json.
 * Everyone who can sign in may read it; only Super Admins change it.
 * Tables (database/028_og_directory.sql, created by OG itself): dbo.OGD_Entries, dbo.OGD_Committees, dbo.OGD_Seats.
 * v3.74: committees are real records — one OGD_Committees row per committee and one OGD_Seats row per seat (member + role).
 */
require_once __DIR__.'/core.php';
if (!function_exists('ogt_run_sql')) require_once __DIR__.'/projects.php';

const OGD_CATEGORIES = [
    'provincial'=>'Provincial Government', 'council'=>'Sangguniang Panlalawigan', 'hospital'=>'Medical Facilities',
    'national'=>'National Agencies', 'mayor'=>'Municipal Mayors',
];
const OGD_SEAT_ROLES = ['Chairman', 'Vice Chairman', 'Member'];
const OGD_FIELDS = ['Section'=>200, 'Name'=>250, 'Sub'=>200, 'Address'=>300, 'Person'=>200, 'Designation'=>250, 'Landline'=>200, 'Mobile'=>200, 'Email'=>400, 'Notes'=>600];

function ogd_ready(): bool {
    static $ok = null; if ($ok !== null) return $ok;
    $try = function () { try { og_one('SELECT TOP (1) 1 AS x FROM dbo.OGD_Entries'); og_one('SELECT TOP (1) 1 AS x FROM dbo.OGD_Seats'); og_one('SELECT TOP (1) 1 AS x FROM dbo.OGD_Committees'); return true; } catch (Throwable $e) { return false; } };
    if (!$try()) { try { ogt_run_sql('028_og_directory.sql'); } catch (Throwable $e) { error_log('OG directory: '.$e->getMessage()); } }
    if (!$try()) return $ok = false;
    try { ogd_seed(); } catch (Throwable $e) { error_log('OG directory seed: '.$e->getMessage()); }
    return $ok = true;
}
/** Name key for matching one person written differently ("HON. IREEN LOURDES M. ORTIZ" = "Irene Lourdes Morgado-Ortiz"): last name + first 3 letters of the first name. */
function ogd_key(string $n): string {
    $n = strtolower(preg_replace('/,?\s*(m\.d\.|mba)(?![a-z])/i', '', $n)); $n = preg_replace('/\b(hon|atty|dr)\./', '', $n);
    $w = array_values(array_filter(preg_split('/[\s\-,.]+/', (string)$n) ?: [], fn($x) => $x !== '' && !in_array($x, ['ii', 'iii', 'jr'], true)));
    return $w ? end($w).'|'.substr($w[0], 0, 3) : '';
}
function ogd_seed_file(): array {
    $d = json_decode((string)@file_get_contents(dirname(__DIR__).'/directory/seed.json'), true);
    return is_array($d) && isset($d['entries']) ? $d : ['entries'=>[], 'committees'=>[], 'seats'=>[]];
}
/**
 * Fills what is missing, once: the entries (empty table) and the committees with their seats (no committee yet).
 * A database made by v3.73 / v3.73.1 / v3.73.2 (committees as separate rows or as text on the member) is converted here:
 * committee and Odiongan rows are removed and the seats become real records.
 */
function ogd_seed(): void {
    $seed = ogd_seed_file();
    if ((int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGD_Entries')['n'] ?? 0) === 0) {
        og_tx(function () use ($seed) {
            foreach ($seed['entries'] as $r) {
                if (!isset(OGD_CATEGORIES[$r['cat'] ?? ''])) continue;
                og_exec('INSERT dbo.OGD_Entries(Category,Section,Name,Sub,Address,Person,Designation,Landline,Mobile,Email,Notes,SortOrder) VALUES(?,?,?,?,?,?,?,?,?,?,?,?)',
                    [$r['cat'], (string)$r['section'], (string)$r['name'], (string)$r['sub'], (string)$r['address'], (string)$r['person'], (string)$r['designation'],
                     (string)$r['landline'], (string)$r['mobile'], (string)$r['email'], (string)$r['notes'], (int)$r['sort']]);
            }
        });
    }
    if ((int)(og_one('SELECT COUNT(*) AS n FROM dbo.OGD_Committees')['n'] ?? 0) > 0) return;
    $members = []; foreach (og_all("SELECT Id, Name FROM dbo.OGD_Entries WHERE Category=N'council' AND IsActive=1") as $r) $members[ogd_key((string)$r['Name'])] = (int)$r['Id'];
    og_tx(function () use ($seed, $members) {
        $cid = [];
        foreach ($seed['committees'] as $i => $name) $cid[$name] = (int)og_one('INSERT dbo.OGD_Committees(Name,SortOrder) OUTPUT INSERTED.Id AS id VALUES(?,?)', [(string)$name, $i + 1])['id'];
        foreach ($seed['seats'] as $i => $t) {
            $e = $members[ogd_key((string)$t['e'])] ?? 0; $c = $cid[$t['c']] ?? 0; if (!$e || !$c || !in_array($t['p'], OGD_SEAT_ROLES, true)) continue;
            og_exec('INSERT dbo.OGD_Seats(CommitteeId,EntryId,Role,SortOrder) VALUES(?,?,?,?)', [$c, $e, $t['p'], $i + 1]);
        }
        og_exec("DELETE FROM dbo.OGD_Entries WHERE Category IN (N'committee', N'odiongan')");
        og_exec("DELETE FROM dbo.OGD_Entries WHERE Category=N'council' AND Section=N'Not on the current roster'");   // v3.73.1 only; Mart Silverio holds those seats
    });
}
function ogd_row(array $r): array {
    return ['id'=>(int)$r['Id'], 'cat'=>(string)$r['Category'], 'section'=>(string)$r['Section'], 'name'=>(string)$r['Name'], 'sub'=>(string)$r['Sub'], 'address'=>(string)$r['Address'],
        'person'=>(string)$r['Person'], 'designation'=>(string)$r['Designation'], 'landline'=>(string)$r['Landline'], 'mobile'=>(string)$r['Mobile'], 'email'=>(string)$r['Email'],
        'notes'=>(string)$r['Notes'], 'sort'=>(int)$r['SortOrder']];
}
function ogd_list(): array {
    $rows = og_all('SELECT * FROM dbo.OGD_Entries WHERE IsActive=1 ORDER BY SortOrder, Id');
    $upd = og_one('SELECT MAX(UpdatedAt) AS u FROM dbo.OGD_Entries');
    $com = og_all('SELECT Id, Name FROM dbo.OGD_Committees WHERE IsActive=1 ORDER BY SortOrder, Id');
    $seats = og_all('SELECT s.Id, s.CommitteeId, s.EntryId, s.Role FROM dbo.OGD_Seats s JOIN dbo.OGD_Committees c ON c.Id=s.CommitteeId AND c.IsActive=1
        JOIN dbo.OGD_Entries e ON e.Id=s.EntryId AND e.IsActive=1 ORDER BY c.SortOrder, c.Id, CASE s.Role WHEN N\'Chairman\' THEN 0 WHEN N\'Vice Chairman\' THEN 1 ELSE 2 END, s.SortOrder, s.Id');
    return ['rows'=>array_map('ogd_row', $rows), 'categories'=>OGD_CATEGORIES,
        'committees'=>array_map(fn($c) => ['id'=>(int)$c['Id'], 'name'=>(string)$c['Name']], $com),
        'seats'=>array_map(fn($s) => ['id'=>(int)$s['Id'], 'committee'=>(int)$s['CommitteeId'], 'entry'=>(int)$s['EntryId'], 'role'=>(string)$s['Role']], $seats),
        'updated'=>$upd && $upd['u'] ? substr((string)(is_object($upd['u']) ? $upd['u']->format('Y-m-d H:i:s') : $upd['u']), 0, 10) : ''];
}
function ogd_clean(array $d): array {
    $cat = (string)($d['cat'] ?? ''); if (!isset(OGD_CATEGORIES[$cat])) og_fail('Choose a category.', 422);
    $o = ['Category'=>$cat];
    foreach (OGD_FIELDS as $col => $max) {
        $v = trim((string)preg_replace('/\s+/u', ' ', (string)($d[strtolower($col)] ?? '')));
        if (mb_strlen($v) > $max) og_fail($col.' is too long (up to '.$max.' characters).', 422);
        $o[$col] = $v;
    }
    if ($o['Name'] === '') og_fail('Enter the name of the office or person.', 422);
    if ($o['Email'] !== '' && !preg_match('/^[^\s@\/]+@[^\s@\/]+\.[^\s@\/]+(\s*\/\s*[^\s@\/]+@[^\s@\/]+\.[^\s@\/]+)*$/', $o['Email'])) og_fail('Check the email address.', 422);
    return $o;
}
function ogd_save(array $user, array $d): array {
    og_admin($user, 'settings');
    $o = ogd_clean($d); $id = (int)($d['id'] ?? 0); $cols = array_keys($o);
    if ($id > 0) {
        $before = og_one('SELECT * FROM dbo.OGD_Entries WHERE Id=? AND IsActive=1', [$id]); if (!$before) og_fail('That entry no longer exists.', 404);
        og_exec('UPDATE dbo.OGD_Entries SET '.implode('=?, ', $cols).'=?, UpdatedAt=SYSUTCDATETIME(), UpdatedBy=? WHERE Id=?', array_merge(array_values($o), [$user['id'], $id]));
        og_audit((int)$user['id'], null, 'directory.update', ogd_row($before), $o);
    } else {
        $sort = (int)(og_one('SELECT MAX(SortOrder) AS n FROM dbo.OGD_Entries')['n'] ?? 0) + 1;
        $id = (int)og_one('INSERT dbo.OGD_Entries('.implode(',', $cols).',SortOrder,UpdatedBy) OUTPUT INSERTED.Id AS id VALUES('.implode(',', array_fill(0, count($cols) + 2, '?')).')', array_merge(array_values($o), [$sort, $user['id']]))['id'];
        og_audit((int)$user['id'], null, 'directory.create', null, $o);
    }
    if (isset($d['seats']) && is_array($d['seats'])) ogd_set_member_seats($user, $id, $d['seats'], (string)$o['Category']);
    return ogd_row(og_one('SELECT * FROM dbo.OGD_Entries WHERE Id=?', [$id]));
}
/** Replaces ONE member's committee lines: [{committee: id, role}]. */
function ogd_set_member_seats(array $user, int $entry, array $lines, string $cat): void {
    $want = []; foreach ($lines as $x) {
        $c = (int)($x['committee'] ?? 0); if ($c <= 0 || isset($want[$c])) continue;
        if (!og_one('SELECT 1 AS x FROM dbo.OGD_Committees WHERE Id=? AND IsActive=1', [$c])) og_fail('A committee on the list no longer exists.', 422);
        $want[$c] = in_array($x['role'] ?? '', OGD_SEAT_ROLES, true) ? (string)$x['role'] : 'Member';
    }
    if ($cat !== 'council') $want = [];
    if (count($want) > 40) og_fail('Too many committees for one person.', 422);
    og_tx(function () use ($entry, $want) {
        og_exec('DELETE FROM dbo.OGD_Seats WHERE EntryId=?', [$entry]);
        $n = (int)(og_one('SELECT MAX(SortOrder) AS n FROM dbo.OGD_Seats')['n'] ?? 0);
        foreach ($want as $c => $role) og_exec('INSERT dbo.OGD_Seats(CommitteeId,EntryId,Role,SortOrder) VALUES(?,?,?,?)', [$c, $entry, $role, ++$n]);
    });
    og_audit((int)$user['id'], null, 'directory.member_seats', ['entry'=>$entry], $want);
}
function ogd_delete(array $user, int $id): void {
    og_admin($user, 'settings');
    $before = og_one('SELECT * FROM dbo.OGD_Entries WHERE Id=? AND IsActive=1', [$id]); if (!$before) og_fail('That entry no longer exists.', 404);
    og_exec('UPDATE dbo.OGD_Entries SET IsActive=0, UpdatedAt=SYSUTCDATETIME(), UpdatedBy=? WHERE Id=?', [$user['id'], $id]);
    og_exec('DELETE FROM dbo.OGD_Seats WHERE EntryId=?', [$id]);
    og_audit((int)$user['id'], null, 'directory.delete', ogd_row($before), null);
}
/** Add or change a committee and its roster in one go: {id?, name, members:[{entry, role}]}. */
function ogd_committee_save(array $user, array $d): array {
    og_admin($user, 'settings');
    $name = trim((string)preg_replace('/\s+/u', ' ', (string)($d['name'] ?? ''))); $id = (int)($d['id'] ?? 0);
    if ($name === '') og_fail('Enter the name of the committee.', 422);
    if (mb_strlen($name) > 200) og_fail('The committee name is too long.', 422);
    if (og_one('SELECT 1 AS x FROM dbo.OGD_Committees WHERE IsActive=1 AND Name=? AND Id<>?', [$name, $id])) og_fail('There is already a committee with that name.', 422);
    $want = []; foreach ((array)($d['members'] ?? []) as $x) {
        $e = (int)($x['entry'] ?? 0); if ($e <= 0 || isset($want[$e])) continue;
        if (!og_one("SELECT 1 AS x FROM dbo.OGD_Entries WHERE Id=? AND Category=N'council' AND IsActive=1", [$e])) og_fail('Choose members from the Sangguniang Panlalawigan list.', 422);
        $want[$e] = in_array($x['role'] ?? '', OGD_SEAT_ROLES, true) ? (string)$x['role'] : 'Member';
    }
    if (count(array_filter($want, fn($r) => $r === 'Chairman')) > 1) og_fail('A committee has one Chairman.', 422);
    if (count(array_filter($want, fn($r) => $r === 'Vice Chairman')) > 1) og_fail('A committee has one Vice Chairman.', 422);
    $id = og_tx(function () use ($id, $name, $want) {
        if ($id > 0) {
            if (!og_one('SELECT 1 AS x FROM dbo.OGD_Committees WHERE Id=? AND IsActive=1', [$id])) og_fail('That committee no longer exists.', 404);
            og_exec('UPDATE dbo.OGD_Committees SET Name=?, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$name, $id]);
        } else {
            $id = (int)og_one('INSERT dbo.OGD_Committees(Name,SortOrder) OUTPUT INSERTED.Id AS id VALUES(?,?)', [$name, (int)(og_one('SELECT MAX(SortOrder) AS n FROM dbo.OGD_Committees')['n'] ?? 0) + 1])['id'];
        }
        og_exec('DELETE FROM dbo.OGD_Seats WHERE CommitteeId=?', [$id]);
        $n = (int)(og_one('SELECT MAX(SortOrder) AS n FROM dbo.OGD_Seats')['n'] ?? 0);
        foreach ($want as $e => $role) og_exec('INSERT dbo.OGD_Seats(CommitteeId,EntryId,Role,SortOrder) VALUES(?,?,?,?)', [$id, $e, $role, ++$n]);
        return $id;
    });
    og_audit((int)$user['id'], null, 'directory.committee_save', ['id'=>$id], ['name'=>$name, 'members'=>$want]);
    return ['id'=>$id];
}
function ogd_committee_delete(array $user, int $id): void {
    og_admin($user, 'settings');
    $c = og_one('SELECT Name FROM dbo.OGD_Committees WHERE Id=? AND IsActive=1', [$id]); if (!$c) og_fail('That committee no longer exists.', 404);
    og_tx(function () use ($id) { og_exec('DELETE FROM dbo.OGD_Seats WHERE CommitteeId=?', [$id]); og_exec('UPDATE dbo.OGD_Committees SET IsActive=0, UpdatedAt=SYSUTCDATETIME() WHERE Id=?', [$id]); });
    og_audit((int)$user['id'], null, 'directory.committee_delete', ['id'=>$id, 'name'=>(string)$c['Name']], null);
}

/* ======================================================================= v4.0 phase 3 — Workspace people and the online dot */

/**
 * PGR-WORKSPACE users for the Directory's "Workspace people" list, with their online state (Chats presence: a page open
 * in the last 90 s; only yes / no), and the og_users id matched to each directory entry's head / person by name
 * (ogd_key), so an entry can show the dot. Nothing of this is stored. Empty when the viewer cannot use Chats.
 */
function ogd_people(array $user, array $rows): array {
    $none = ['people'=>[], 'presence'=>false, 'hidden'=>false, 'match'=>(object)[]];
    if (!pgr_module_allowed($user, 'chats')) return $none;
    require_once __DIR__.'/messenger.php';
    try { ogm_install(); $ps = ogm_people_status(ogm_me($user)); } catch (Throwable $e) { return $none; }
    $byKey = [];
    foreach ($ps['people'] as $p) { $k = ogd_key((string)$p['name']); if ($k !== '') $byKey[$k] = isset($byKey[$k]) ? 0 : (int)$p['id']; }   // 0 = two users share the name: no match (the dot would be wrong)
    $match = [];
    foreach ($rows as $r) { $k = ogd_key((string)($r['person'] ?? '')); if ($k !== '' && !empty($byKey[$k])) $match[(string)$r['id']] = $byKey[$k]; }
    return ['people'=>$ps['people'], 'presence'=>$ps['available'] && !$ps['hidden'], 'hidden'=>$ps['hidden'], 'match'=>(object)$match];
}
