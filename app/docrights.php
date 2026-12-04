<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE v4.0 (phase 2) — delegated document rights of a Super User across ALL offices, locations and stages.
 *
 * Each right is chosen on its own (dbo.PGR_DocRights in the OG database) and checked on its own on the server:
 *   view_all      open any document (details, files, route), the All Offices list, deleted/cancelled records for audit
 *   search_all    search the All Offices list by words                                   (needs view_all)
 *   create_any    create a document for another office (the real creator stays recorded) (needs view_all)
 *   edit_all      correct a document's details — every edit is a numbered revision        (needs view_all)
 *   delete_all    soft-delete with a reason — rows, route and files are kept               (needs view_all)
 *   print_all     print tracking slips of any document, one or a batch                     (needs view_all)
 *   complete_all  mark any open document completed, wherever it is, with a reason          (needs view_all)
 * Rights apply only while the account is active, may sign in AND is a Super User. They never imply each other (edit does
 * not give delete, print or complete), never give Administration, approval authority or DMTS administrator powers,
 * and never replace the normal own-office rules (which keep working for everyone).
 * Missing table (041 not run) = no delegated right (never "granted by default").
 */

const PGR_DOC_RIGHTS = [
    'view_all'     => ['label'=>'View documents across all offices', 'note'=>'Open any document with its files and route, the All Offices list, and deleted or cancelled records (read-only).', 'needs'=>[]],
    'search_all'   => ['label'=>'Search documents across all offices', 'note'=>'Search the All Offices list by words (tracking no., payee, purpose, office, person).', 'needs'=>['view_all']],
    'create_any'   => ['label'=>'Add/Create documents for an authorized selected office', 'note'=>'Create a document for another office. The person stays recorded as the creator; the office chosen is the originating office.', 'needs'=>['view_all']],
    'edit_all'     => ['label'=>'Edit documents across all offices and stages', 'note'=>'Correct details (payee, purpose, amount, references, title…). Every edit is a numbered revision; earlier values, route and files are kept.', 'needs'=>['view_all']],
    'delete_all'   => ['label'=>'Delete documents across all offices and stages', 'note'=>'Soft-delete with a reason. The document leaves every list; its rows, route and files stay for audit.', 'needs'=>['view_all']],
    'print_all'    => ['label'=>'Print documents across all offices and stages', 'note'=>'Print tracking slips of any document, one at a time or in a batch.', 'needs'=>['view_all']],
    'complete_all' => ['label'=>'Mark as Completed across all offices and stages', 'note'=>'Complete any open document — floating, in transit or held by any office — with a reason. No receive or send is faked.', 'needs'=>['view_all']],
];
const PGR_DOC_SETUP_OG = 'Delegated document rights need the PGR-WORKSPACE update database/041_pgr_document_rights.sql on the OG database.';
const PGR_DOC_SETUP_DMTS = 'Super User document actions need database/041_pgr_document_rights_dmts.sql on the Tracking System (DMTS) database. Ask IT to run it in SQL Server Management Studio.';

function pgr_doc_installed(): bool {
    static $ok = null;
    return $ok ??= !empty(og_one("SELECT CASE WHEN OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok']);
}
/** Effective document rights: ['rights'=>[keys], 'offices'=>null (any office) | [AB, …] for create_any]. */
function pgr_doc_rights(array $user, bool $fresh = false): array {
    static $cache = [];
    $id = (int)($user['id'] ?? 0);
    $none = ['rights'=>[], 'offices'=>null];
    if ($id <= 0 || !pgr_account_open($user) || empty($user['is_super_user']) || !pgr_installed() || !pgr_doc_installed()) return $none;
    $key = $id.'|'.(int)($user['rights_version'] ?? 0);
    if (!$fresh && isset($cache[$key])) return $cache[$key];
    $rights = []; $offices = null;
    foreach (og_all('SELECT RightKey, OfficeScope FROM dbo.PGR_DocRights WHERE UserId=?', [$id]) as $r) {
        $k = (string)$r['RightKey'];
        if (!isset(PGR_DOC_RIGHTS[$k])) continue;
        $rights[] = $k;
        if ($k === 'create_any' && $r['OfficeScope'] !== null && trim((string)$r['OfficeScope']) !== '') $offices = pgr_doc_office_list((string)$r['OfficeScope']);
    }
    // a right whose prerequisite is missing does not apply (the editor and the server keep them consistent anyway)
    $rights = array_values(array_filter(array_keys(PGR_DOC_RIGHTS), fn($k) => in_array($k, $rights, true) && !array_diff(PGR_DOC_RIGHTS[$k]['needs'], $rights)));
    return $cache[$key] = ['rights'=>$rights, 'offices'=>in_array('create_any', $rights, true) ? $offices : null];
}
function pgr_doc_can(array $user, string $right): bool { return in_array($right, pgr_doc_rights($user)['rights'], true); }
function pgr_doc_office_list(string $csv): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', strtoupper($csv)) ?: [] as $ab) if ($ab !== '' && preg_match('/^[A-Z0-9_&().\-]{1,60}$/', $ab)) $out[$ab] = true;
    return array_keys($out);
}

/* ======================================================================= editor (Users & Access Rights) */

/** Validated doc_rights / create_offices from a save_user request; null = not sent (keep). */
function pgr_doc_input(array $data): array {
    $out = ['rights'=>null, 'offices'=>null, 'officesSent'=>array_key_exists('create_offices', $data)];
    if (array_key_exists('doc_rights', $data)) {
        $list = $data['doc_rights'];
        if (!is_array($list) || count($list) > count(PGR_DOC_RIGHTS)) og_fail('Choose valid document rights.', 422);
        foreach ($list as $v) if (!is_string($v) || !isset(PGR_DOC_RIGHTS[$v])) og_fail('Choose valid document rights.', 422);
        $rights = array_values(array_filter(array_keys(PGR_DOC_RIGHTS), fn($k) => in_array($k, $list, true)));
        foreach ($rights as $k) if ($miss = array_diff(PGR_DOC_RIGHTS[$k]['needs'], $rights))
            og_fail('"'.PGR_DOC_RIGHTS[$k]['label'].'" needs "'.PGR_DOC_RIGHTS[reset($miss)]['label'].'". Tick it too.', 422);
        $out['rights'] = $rights;
    }
    if ($out['officesSent']) {
        $v = $data['create_offices'];
        if ($v === null || $v === '' || $v === []) $out['offices'] = null;
        elseif (is_array($v) || is_string($v)) {
            $csv = is_array($v) ? implode(',', array_map(fn($x) => is_scalar($x) ? (string)$x : '', $v)) : $v;
            if (mb_strlen($csv) > 1000) og_fail('The office list is too long.', 422);
            // fail closed: a code that is not an office code is refused, never dropped (dropping every code would mean "any office")
            $bad = array_values(array_filter(preg_split('/[\s,;]+/', strtoupper(trim($csv))) ?: [], fn($ab) => $ab !== '' && !preg_match('/^[A-Z0-9_&().\-]{1,60}$/', $ab)));
            if ($bad) og_fail('Write office codes separated by commas (for example PTO, PBO). Not an office code: '.mb_substr(implode(' ', $bad), 0, 80).'.', 422);
            $out['offices'] = pgr_doc_office_list($csv) ?: null;   // empty after trimming = any office
        } else og_fail('Choose valid offices.', 422);
    }
    return $out;
}
/** Stored rows (inside the save transaction). */
function pgr_doc_stored(int $id): array {
    if (!pgr_doc_installed()) return ['rights'=>[], 'offices'=>null];
    $rights = []; $offices = null;
    foreach (og_all('SELECT RightKey, OfficeScope FROM dbo.PGR_DocRights WITH (UPDLOCK, HOLDLOCK) WHERE UserId=? ORDER BY RightKey', [$id]) as $r) {
        $rights[] = (string)$r['RightKey'];
        if ($r['RightKey'] === 'create_any' && $r['OfficeScope'] !== null && trim((string)$r['OfficeScope']) !== '') $offices = pgr_doc_office_list((string)$r['OfficeScope']);
    }
    return ['rights'=>array_values(array_filter(array_keys(PGR_DOC_RIGHTS), fn($k) => in_array($k, $rights, true))), 'offices'=>$offices];
}
function pgr_doc_write(int $id, int $actorId, array $rights, ?array $offices): array {
    if (!pgr_doc_installed()) { if ($rights) og_fail(PGR_DOC_SETUP_OG, 503); return ['rights'=>[], 'offices'=>null]; }
    $have = pgr_doc_stored($id)['rights'];
    foreach (array_diff($have, $rights) as $k) og_exec('DELETE FROM dbo.PGR_DocRights WHERE UserId=? AND RightKey=?', [$id, $k]);
    foreach (array_diff($rights, $have) as $k) og_exec('INSERT dbo.PGR_DocRights(UserId, RightKey, GrantedBy) VALUES (?,?,?)', [$id, $k, $actorId]);
    if (in_array('create_any', $rights, true)) og_exec('UPDATE dbo.PGR_DocRights SET OfficeScope=? WHERE UserId=? AND RightKey=?', [$offices ? implode(',', $offices) : null, $id, 'create_any']);
    return pgr_doc_stored($id);
}
/** For the editor: the catalogue with what is stored and what applies now. */
function pgr_doc_detail(array $row): array {
    $stored = pgr_installed() && pgr_doc_installed() ? pgr_doc_stored_read((int)$row['id']) : ['rights'=>[], 'offices'=>null];
    $eff = pgr_doc_rights($row, true)['rights'];
    $list = [];
    foreach (PGR_DOC_RIGHTS as $k => $x) $list[] = ['key'=>$k, 'label'=>$x['label'], 'note'=>$x['note'], 'needs'=>$x['needs'], 'granted'=>in_array($k, $stored['rights'], true), 'effective'=>in_array($k, $eff, true)];
    return ['installed'=>pgr_installed() && pgr_doc_installed(), 'setup'=>pgr_doc_installed() ? '' : PGR_DOC_SETUP_OG, 'rights'=>$list, 'offices'=>$stored['offices']];
}
function pgr_doc_stored_read(int $id): array {
    $rights = []; $offices = null;
    foreach (og_all('SELECT RightKey, OfficeScope FROM dbo.PGR_DocRights WHERE UserId=?', [$id]) as $r) {
        $rights[] = (string)$r['RightKey'];
        if ($r['RightKey'] === 'create_any' && $r['OfficeScope'] !== null && trim((string)$r['OfficeScope']) !== '') $offices = pgr_doc_office_list((string)$r['OfficeScope']);
    }
    return ['rights'=>$rights, 'offices'=>$offices];
}
