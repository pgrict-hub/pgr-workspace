<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — linked accounts (v4.0). One person can have up to four keys; they are never joined because two numbers
 * happen to be equal or two names look alike:
 *   PGR-WORKSPACE account   dbo.og_users.id (numeric, this database)
 *   HRMIS employee          dbo.og_users.hrmis_id = HRMIS UsersProfile.UsersProfileId (verified at every sign-in)
 *   Employee portal         'U:' + UsersProfileId (portal_employees.id in PGR-DMTS); 'D:' ids are DMTS-local accounts
 *   Tracking System (DMTS)  PGR-DMTS dbo.users.id, found by the unique HRMIS username, or pinned here by an administrator
 * dbo.PGR_IdentityMap keeps the result of the last check and any administrator pin (the remediation path for renamed,
 * duplicated or legacy accounts). A DMTS account is never linked to two Workspace accounts (unique index).
 * A DMTS-local (D:) account is never turned into an HRMIS identity automatically.
 */
require_once __DIR__.'/dmts.php';

/** The DMTS account id an administrator pinned to this Workspace account, or null. */
function pgr_dmts_pinned(int $ogUserId): ?int {
    if ($ogUserId <= 0 || !pgr_installed()) return null;
    $r = og_one("SELECT DmtsUserId FROM dbo.PGR_IdentityMap WHERE OgUserId=? AND DmtsStatus=N'pinned' AND DmtsUserId IS NOT NULL", [$ogUserId]);
    return $r ? (int)$r['DmtsUserId'] : null;
}
/** The Workspace account a DMTS account is pinned to (another person may not use it through a matching username). */
function pgr_dmts_pinned_owner(int $dmtsUserId): ?int {
    if (!pgr_installed()) return null;
    $r = og_one("SELECT OgUserId FROM dbo.PGR_IdentityMap WHERE DmtsUserId=? AND DmtsStatus=N'pinned'", [$dmtsUserId]);
    return $r ? (int)$r['OgUserId'] : null;
}
/**
 * Candidate DMTS account for a Workspace account: [status, row|null]. status: pinned | linked | unmapped | ambiguous | unavailable.
 * The username must match exactly one DMTS account; two or more are refused (no guessing).
 */
function pgr_dmts_candidate(array $user): array {
    if (!dmts_enabled()) return ['unavailable', null, 'The Tracking System link is switched off in connection.php.'];
    $cols = 'id, username, full_name, office_ab, is_active, ISNULL(is_admin, 0) AS is_admin';
    try { if (dmts_one("SELECT COL_LENGTH('users', 'is_super_user') AS n")['n'] ?? null) $cols .= ', ISNULL(is_super_user, 0) AS legacy_super'; } catch (DmtsError) {}
    try {
        $pin = pgr_dmts_pinned((int)($user['id'] ?? 0));
        if ($pin !== null) {
            $row = dmts_one("SELECT $cols FROM users WHERE id=?", [$pin]);
            return ['pinned', $row, $row ? 'Linked by an administrator.' : 'The Tracking System account linked by an administrator no longer exists. Link another one or remove the link.'];
        }
        $rows = dmts_all("SELECT TOP (2) $cols FROM users WHERE username=?", [(string)($user['username'] ?? '')]);
        if (count($rows) > 1) return ['ambiguous', null, 'More than one Tracking System account uses this username.'];
        if (!$rows) return ['unmapped', null, 'No Tracking System account uses this username yet.'];
        $owner = pgr_dmts_pinned_owner((int)$rows[0]['id']);
        if ($owner !== null && $owner !== (int)($user['id'] ?? 0)) return ['ambiguous', null, 'The Tracking System account with this username is linked to another person.'];
        return ['linked', $rows[0], 'Same HRMIS username.'];
    } catch (DmtsError $e) { return ['unavailable', null, $e->getMessage()]; }
}
/**
 * Has this person a Leave and Travel record (portal_employees, id 'U:' + HRMIS id)? true / false; null when it cannot be told (the table is not there, or it cannot be read).
 * v4.6.1: asked where the engine keeps the records (wf_one: PGR-WORKSPACE with the switch on, the Tracking System with it off).
 */
function pgr_portal_record_exists(string $portalId): ?bool {
    require_once __DIR__.'/wf_core.php';
    try {
        // two statements: a statement naming a table that does not exist fails as a whole in SQL Server, even inside CASE
        if (empty(wf_one("SELECT CASE WHEN OBJECT_ID(N'dbo.portal_employees', N'U') IS NULL THEN 0 ELSE 1 END AS ok")['ok'])) return null;
        return (bool)wf_one('SELECT TOP (1) 1 AS ok FROM dbo.portal_employees WHERE id=?', [$portalId]);
    } catch (OgError | DmtsError) { return null; }
}
/** Rechecks and stores the linked accounts of one Workspace account. Returns the public summary. */
function pgr_identity_check(array $user): array {
    $id = (int)$user['id'];
    $portalId = 'U:'.(string)$user['hrmis_id'];
    $portal = pgr_portal_record_exists($portalId);
    [$status, $row, $why] = pgr_dmts_candidate($user);
    // phase 2: the old DMTS2 Super User flag of the LINKED account is shown to administrators only (never turned into a right).
    // It is stored inside the same transaction, from the account that is actually kept (never from one dropped as ambiguous).
    $legacyCol = pgr_installed() && !empty(og_one("SELECT COL_LENGTH(N'dbo.PGR_IdentityMap', N'DmtsLegacySuper') AS n")['n']);
    $legacyOf = static fn(?array $r): ?int => $r && array_key_exists('legacy_super', $r) ? ((int)$r['legacy_super'] === 1 ? 1 : 0) : null;
    if (pgr_installed()) og_tx(function () use ($id, $user, $portalId, $portal, $status, $row, $why, $legacyCol, $legacyOf) {
        $old = og_one('SELECT * FROM dbo.PGR_IdentityMap WITH (UPDLOCK, HOLDLOCK) WHERE OgUserId=?', [$id]);
        // An administrator's link is never replaced by a check: when DMTS cannot be read (or the linked account is gone)
        // only the note and the time change, so the person keeps the account they were linked to (or is refused).
        if ($old && $old['DmtsStatus'] === 'pinned') {
            $note = $status === 'pinned' && $row ? 'Linked by an administrator.' : $why;
            og_exec('UPDATE dbo.PGR_IdentityMap SET HrmisId=?, PortalEmployeeId=?, DmtsUsername=COALESCE(?, DmtsUsername), DmtsActive=COALESCE(?, DmtsActive), DmtsOffice=COALESCE(?, DmtsOffice), DmtsAdmin=COALESCE(?, DmtsAdmin), Notes=?, CheckedAt=SYSUTCDATETIME() WHERE OgUserId=?',
                [(string)$user['hrmis_id'], $portal === true ? $portalId : $old['PortalEmployeeId'], $row ? (string)$row['username'] : null, $row ? ((int)$row['is_active'] === 1 ? 1 : 0) : null,
                 $row ? mb_substr(strtoupper(trim((string)$row['office_ab'])), 0, 100) : null, $row ? ((int)$row['is_admin'] === 1 ? 1 : 0) : null, mb_substr($note, 0, 500), $id]);
            if ($legacyCol) og_exec('UPDATE dbo.PGR_IdentityMap SET DmtsLegacySuper=COALESCE(?, DmtsLegacySuper) WHERE OgUserId=?', [$status === 'pinned' ? $legacyOf($row) : null, $id]);
            return;
        }
        if ($status === 'pinned') $status = 'unmapped';   // no administrator row (should not happen): treat as not linked
        $dmtsId = $row ? (int)$row['id'] : null;
        if ($dmtsId !== null && og_one('SELECT OgUserId FROM dbo.PGR_IdentityMap WHERE DmtsUserId=? AND OgUserId<>?', [$dmtsId, $id])) {
            $status = 'ambiguous'; $why = 'The Tracking System account is already linked to another person.'; $dmtsId = null; $row = null;
        }
        $vals = [(string)$user['hrmis_id'], $portal === true ? $portalId : null, $dmtsId, $row ? (string)$row['username'] : null,
            $row ? ((int)$row['is_active'] === 1 ? 1 : 0) : null, $row ? mb_substr(strtoupper(trim((string)$row['office_ab'])), 0, 100) : null,
            $row ? ((int)$row['is_admin'] === 1 ? 1 : 0) : null, $status, mb_substr($why, 0, 500)];
        if ($old) og_exec('UPDATE dbo.PGR_IdentityMap SET HrmisId=?, PortalEmployeeId=?, DmtsUserId=?, DmtsUsername=?, DmtsActive=?, DmtsOffice=?, DmtsAdmin=?, DmtsStatus=?, Notes=?, CheckedAt=SYSUTCDATETIME() WHERE OgUserId=?', array_merge($vals, [$id]));
        else og_exec('INSERT dbo.PGR_IdentityMap(HrmisId, PortalEmployeeId, DmtsUserId, DmtsUsername, DmtsActive, DmtsOffice, DmtsAdmin, DmtsStatus, Notes, OgUserId) VALUES (?,?,?,?,?,?,?,?,?,?)', array_merge($vals, [$id]));
        if ($legacyCol) og_exec('UPDATE dbo.PGR_IdentityMap SET DmtsLegacySuper=? WHERE OgUserId=?', [$legacyOf($row), $id]);   // null when no account is kept
    });
    return pgr_identity_summary($user);
}
/** What the administrator sees for one account (from the stored map; "not checked" when it was never checked). */
function pgr_identity_summary(array $user): array {
    $row = pgr_installed() ? og_one('SELECT * FROM dbo.PGR_IdentityMap WHERE OgUserId=?', [(int)$user['id']]) : null;
    return ['workplaceId'=>(int)$user['id'], 'hrmisId'=>(string)$user['hrmis_id'], 'portalId'=>'U:'.(string)$user['hrmis_id'],
        'portalFound'=>$row ? $row['PortalEmployeeId'] !== null : null,
        'tracking'=>$row ? ['status'=>(string)$row['DmtsStatus'], 'id'=>$row['DmtsUserId'] === null ? null : (int)$row['DmtsUserId'], 'username'=>(string)($row['DmtsUsername'] ?? ''),
            'active'=>$row['DmtsActive'] === null ? null : (bool)(int)$row['DmtsActive'], 'office'=>(string)($row['DmtsOffice'] ?? ''), 'admin'=>$row['DmtsAdmin'] === null ? null : (bool)(int)$row['DmtsAdmin'],
            'note'=>(string)($row['Notes'] ?? ''), 'checkedAt'=>(string)($row['CheckedAt'] ?? ''), 'pinnedAt'=>(string)($row['PinnedAt'] ?? ''),
            'legacySuper'=>array_key_exists('DmtsLegacySuper', $row) && $row['DmtsLegacySuper'] !== null ? (bool)(int)$row['DmtsLegacySuper'] : null] : null];
}
/** Tracking System accounts an administrator can choose from when pinning (by username or name; at most 20). */
function pgr_dmts_search(string $q): array {
    $q = trim($q);
    if (mb_strlen($q) < 2) return [];
    try { $rows = dmts_all('SELECT TOP (20) id, username, full_name, office_ab, is_active FROM users WHERE username LIKE ? OR full_name LIKE ? ORDER BY full_name, id', [og_like($q), og_like($q)]); }
    catch (DmtsError $e) { og_fail($e->getMessage(), 503); }
    $owners = [];
    if ($rows && pgr_installed()) {
        $ids = array_map(fn($r) => (int)$r['id'], $rows);
        foreach (og_all('SELECT m.DmtsUserId, u.full_name FROM dbo.PGR_IdentityMap m JOIN dbo.og_users u ON u.id=m.OgUserId WHERE m.DmtsUserId IN ('.implode(',', array_fill(0, count($ids), '?')).')', $ids) as $o) $owners[(int)$o['DmtsUserId']] = (string)$o['full_name'];
    }
    return array_map(fn($r) => ['id'=>(int)$r['id'], 'username'=>(string)$r['username'], 'name'=>(string)$r['full_name'], 'office'=>strtoupper(trim((string)$r['office_ab'])),
        'active'=>(int)$r['is_active'] === 1, 'linkedTo'=>$owners[(int)$r['id']] ?? ''], $rows);
}
/** Pins (or, with $dmtsUserId null, removes the pin of) a Tracking System account for a Workspace account. Audited. */
function pgr_identity_pin(array $actor, array $target, ?int $dmtsUserId, string $reason): array {
    if (!pgr_installed()) og_fail(pgr_setup_message(), 503);
    if ((int)$target['id'] === (int)$actor['id']) og_fail('You cannot link a Tracking System account to your own account. Ask another administrator.', 409);
    if (($target['status'] ?? '') === 'archived') og_fail('Restore this account before changing its linked accounts.', 409);
    if ($dmtsUserId !== null) {
        try { $row = dmts_one('SELECT id, username, full_name, office_ab, is_active FROM users WHERE id=?', [$dmtsUserId]); }
        catch (DmtsError $e) { og_fail($e->getMessage(), 503); }
        if (!$row) og_fail('That Tracking System account was not found.', 404);
    }
    og_tx(function () use ($actor, $target, $dmtsUserId, $reason) {
        $id = (int)$target['id'];
        $old = og_one('SELECT * FROM dbo.PGR_IdentityMap WITH (UPDLOCK, HOLDLOCK) WHERE OgUserId=?', [$id]);
        if ($dmtsUserId !== null) {
            $other = og_one('SELECT m.OgUserId, u.full_name FROM dbo.PGR_IdentityMap m WITH (UPDLOCK, HOLDLOCK) JOIN dbo.og_users u ON u.id=m.OgUserId WHERE m.DmtsUserId=? AND m.OgUserId<>?', [$dmtsUserId, $id]);
            if ($other && og_one("SELECT 1 AS x FROM dbo.PGR_IdentityMap WHERE OgUserId=? AND DmtsStatus=N'pinned'", [(int)$other['OgUserId']]))
                og_fail('That Tracking System account is already linked to '.$other['full_name'].' by an administrator. Remove that link first.', 409);
            if ($other) og_exec("UPDATE dbo.PGR_IdentityMap SET DmtsUserId=NULL, DmtsStatus=N'ambiguous', Notes=N'Another person was linked to this Tracking System account by an administrator.', CheckedAt=SYSUTCDATETIME() WHERE OgUserId=?", [(int)$other['OgUserId']]);
        }
        $status = $dmtsUserId !== null ? 'pinned' : 'unmapped';
        $note = $dmtsUserId !== null ? 'Linked by an administrator.' : 'Administrator link removed; the next check uses the username again.';
        $pinnedAt = $dmtsUserId !== null ? 'SYSUTCDATETIME()' : 'NULL';
        if ($old) og_exec("UPDATE dbo.PGR_IdentityMap SET DmtsUserId=?, DmtsStatus=?, Notes=?, PinnedBy=?, PinnedAt=$pinnedAt, CheckedAt=SYSUTCDATETIME() WHERE OgUserId=?",
            [$dmtsUserId, $status, $note, (int)$actor['id'], $id]);
        else og_exec("INSERT dbo.PGR_IdentityMap(OgUserId, HrmisId, DmtsUserId, DmtsStatus, Notes, PinnedBy, PinnedAt) VALUES (?,?,?,?,?,?,$pinnedAt)",
            [$id, (string)$target['hrmis_id'], $dmtsUserId, $status, $note, (int)$actor['id']]);
        og_audit((int)$actor['id'], $id, $dmtsUserId !== null ? 'tracking_account_linked' : 'tracking_account_unlinked',
            ['tracking_account'=>$old['DmtsUserId'] ?? null, 'status'=>$old['DmtsStatus'] ?? null], ['tracking_account'=>$dmtsUserId, 'reason'=>$reason]);
        og_exec('UPDATE dbo.og_users SET rights_version=rights_version+1 WHERE id=?', [$id]);
    });
    return pgr_identity_check(og_public_user(og_one('SELECT * FROM dbo.og_users WHERE id=?', [(int)$target['id']])));
}
