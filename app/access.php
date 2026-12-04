<?php
declare(strict_types=1);
/*
 * PGR-WORKSPACE — access rights (v4.0).
 *
 * MODULE ACCESS  Every active account that is allowed to sign in gets each module's default. An administrator can store
 *                an explicit Allow or Deny per module (dbo.PGR_ModuleAccess). Nothing in sign-in or HRMIS profile sync
 *                touches these rows, so an explicit denial survives every login. Turning a module on does not grant the
 *                actions inside it: Donations, Facility Scheduler and Job Orders still need their own roles, the Tracking
 *                System still needs an active DMTS account and its document rules.
 * ADMINISTRATION Allowed only when the account is active AND allowed to sign in AND a Super User AND the Administration
 *                checkbox is ticked (og_users.is_super_user / og_users.admin_access). The management functions inside
 *                Administration are separate rights (dbo.PGR_AdminRights). og_users.role is kept in step for older code:
 *                'super_admin' exactly when Super User AND Administration (CHECK constraint in 040_pgr_access_rights.sql),
 *                and at run time the role every module sees is derived from this gate (og_public_user()).
 * NOT CONFERRED  Administration gives no workflow decision authority, no private chat access and no document powers that
 *                were not selected. Module administrator roles inside Donations / Facilities / Job Orders are their own
 *                right ('modules').
 *
 * Without the database update (040) ordinary use keeps working with the defaults; Administration is refused with a
 * setup message (never granted).
 */

const PGR_SETUP_SCRIPT = 'database/040_pgr_access_rights.sql';

/** module key => label, default for an active account, note shown to administrators, role list that also applies. */
const PGR_MODULES = [
    'home'       => ['label'=>'Home',                   'default'=>true, 'group'=>'workplace', 'note'=>'The portal home page always opens (it is how people reach everything else). This switch only controls the birthday greeting on it.'],
    'today'      => ['label'=>'Today',                  'default'=>true, 'group'=>'workplace', 'note'=>'Own tasks, own documents and own approval items. The office-wide digest also needs the Today management list.'],
    'chats'      => ['label'=>'Chats',                  'default'=>true, 'group'=>'workplace', 'note'=>'Direct and group conversations. Administrators cannot read other people’s chats.'],
    'projects'   => ['label'=>'Projects',               'default'=>true, 'group'=>'workplace', 'note'=>'Also needs the account to be linked to HRMIS.'],   // v4.6.0: was the module tasks (PGR_MODULE_ALIAS)
    'tracking'   => ['label'=>'Tracking System',        'default'=>true, 'group'=>'workplace', 'note'=>'Needs an active Tracking System (DMTS) account. Document rules and office scope still apply.'],
    'myspace'    => ['label'=>'My Profile',             'default'=>true, 'group'=>'workplace', 'note'=>'Own details, e-signature image and digital certificate (employee self-service). Your account settings below stay reachable.'],
    'leave'      => ['label'=>'Leave Request',          'default'=>true, 'group'=>'workplace', 'note'=>'File and follow own leave requests. Deciding a request also needs the approver assignment (HR Manager, Department Head or Governor) made in Administration → Leave & Travel approvers.'],
    'travel'     => ['label'=>'Travel Request',         'default'=>true, 'group'=>'workplace', 'note'=>'File and follow own travel requests and Travel Orders. Deciding a request also needs the approver assignment (Department Head, PBO or Governor) made in Administration → Leave & Travel approvers.'],
    'attendance' => ['label'=>'Certificate of Attendance', 'default'=>true, 'group'=>'workplace', 'note'=>'Create your own events and open events assigned to you as a signatory.'],
    'memos_post' => ['label'=>'Post office issuances',      'default'=>false, 'group'=>'workplace', 'note'=>'Post official issuances (Memorandum, Office Order, Executive Order and others) with their signed PDF in the name of the account\'s own office, see who has read them, correct and withdraw them. The account also needs an office on record. Everyone reads the issuances addressed to them without it.'],   // v4.15.0
    'announce'   => ['label'=>'Post announcements',     'default'=>false, 'group'=>'workplace', 'note'=>'Write posts on the Announcements feed on Home (photos, background colour, tagged HRMIS employees) and pin posts. Everyone can read, like and comment without it.'],   // v4.10.0
    'directory'  => ['label'=>'Directory',              'default'=>true, 'group'=>'workplace', 'note'=>'Provincial directory (read). Editing entries is a Workspace settings right.'],
    'donations'  => ['label'=>'Donations / Assistance', 'default'=>true, 'group'=>'business',  'note'=>'Also needs a Donations role below.', 'roles'=>'assistance_roles'],
    'facilities' => ['label'=>'Facility Scheduler',     'default'=>true, 'group'=>'business',  'note'=>'Also needs a Facility Scheduler role below.', 'roles'=>'facilities_roles'],
    'joborders'  => ['label'=>'Job Orders',             'default'=>true, 'group'=>'business',  'note'=>'Also needs a Job Orders role below.', 'roles'=>'joborders_roles'],
];
/**
 * v4.4.0 — modules of the Office of the Governor that stay in the older OG Workspace (same PGR-OG database). In PGR-WORKSPACE they are off for
 * everyone, whatever is stored in PGR_ModuleAccess: no card, menu, API, notification or reminder here. Their data, roles (OGAR_/OGFB_/OGJO_Access),
 * notifications and the older OG Workspace itself are not touched, and stored module settings are kept. Bringing a module back means taking it out of
 * this list AND restoring its Home card (app/services.php) and its bell filter (NOTIFY_FILTERS, app/notify.php). Their events raised by code that
 * still runs here (the public booking page book/, joborders/cron.php) still reach their role holders, for the OG Workspace to list and send.
 * The Governor's certificate kept in Job Orders → Settings is still read for signing Travel Orders (app/wf_to_bridge.php).
 */
const PGR_OG_ONLY_MODULES = ['donations', 'facilities', 'joborders'];
function pgr_og_only(string $module): bool { return in_array($module, PGR_OG_ONLY_MODULES, true); }
/**
 * v4.6.0 — module keys that were renamed: the name an older stored PGR_ModuleAccess row, request or OG_Notifications.Module row carries => the key it stands for now (Tasks became Projects). The stored rows are never
 * rewritten (OG_Notifications is shared with the older OG Workspace): they are read through this table. A row under the key's own name wins over one under an old name.
 */
const PGR_MODULE_ALIAS = ['tasks'=>'projects'];
/** The module key an old or current name stands for. */
function pgr_module_key(string $name): string { return PGR_MODULE_ALIAS[$name] ?? $name; }
/** The names a module's stored rows may carry: its own key first, then the old names that stand for it (projects => [projects, tasks]). */
function pgr_module_names(string $module): array { return array_merge([$module], array_keys(array_filter(PGR_MODULE_ALIAS, fn(string $to): bool => $to === $module))); }
/**
 * Stored module rows (each ['ModuleKey'=>, 'Access'=>'A'|'D']) as [module key => 'allow'|'deny'], the old names read as the keys they stand for. A row under the key's own name wins over one under an old name, whatever their order.
 * $onlyModules: leave out names that are no module (what pgr_rights reads); false keeps them (what the audit of a save compares).
 */
function pgr_module_states(array $rows, bool $onlyModules = true): array {
    $out = []; $own = [];
    foreach ($rows as $r) {
        $name = (string)$r['ModuleKey']; $key = pgr_module_key($name);
        if ($onlyModules && !isset(PGR_MODULES[$key])) continue;
        $state = $r['Access'] === 'D' ? 'deny' : 'allow';
        if ($name === $key) { $out[$key] = $state; $own[$key] = true; }
        elseif (empty($own[$key])) $out[$key] = $state;
    }
    return $out;
}
/** Management functions inside Administration (each needs the Administration gate as well). */
const PGR_ADMIN_RIGHTS = [
    'users'    => ['label'=>'Users & Access Rights', 'note'=>'Add, edit and archive accounts; set module access, Super User, Administration and these management rights.'],
    'audit'    => ['label'=>'Sign-in history and access audit', 'note'=>'Read the account and sign-in history of every user.'],
    'tracking' => ['label'=>'Tracking System accounts', 'note'=>'DMTS account administration: users, offices, audit and index check.'],
    'settings' => ['label'=>'Workspace settings', 'note'=>'Today management list and digest offices, Directory entries, the setup check page.'],
    'modules'  => ['label'=>'Business-module administrator', 'note'=>'Projects administration: every division and the Projects settings.'],   // v4.4.0: the other business modules are administered in the older OG Workspace
    'workflow' => ['label'=>'Leave & Travel approvers', 'note'=>'Assign the HR Manager, HR staff, Department Heads, Provincial Budget Officer and Governor; review leave balances and requests that cannot move. Gives no power to decide a request.'],
    'monitoring' => ['label'=>'Monitoring and insights', 'note'=>'Staff and Department Performance, province-wide Insights and the weekly digest; on the default Today management list.'],
    'signatories' => ['label'=>'Signatory Management', 'note'=>'See who has an e-signature image or a digital certificate and when it expires, and remove one. Never shows, downloads or uses a signature or certificate.'],
];
/** First folder of the requested script => module. Every endpoint in these folders (API, print, export, file) is gated. The old folder tasks/ (the forwarders of v4.6.0) is gated as the module its name stands for (PGR_MODULE_ALIAS). */
const PGR_SCRIPT_MODULES = ['assistance'=>'donations', 'facilities'=>'facilities', 'joborders'=>'joborders', 'dmts'=>'tracking',
    'projects'=>'projects', 'messenger'=>'chats', 'today'=>'today', 'directory'=>'directory', 'birthdays'=>'home', 'myspace'=>'myspace', 'leave'=>'leave', 'travel'=>'travel'];
/** OG_Notifications.Module => module key (notifications of a module the person cannot use are not created, sent or opened). A stored row of the old module name tasks is read as projects (PGR_MODULE_ALIAS). */
const PGR_NOTIFY_MODULES = ['donations'=>'donations', 'facilities'=>'facilities', 'joborders'=>'joborders', 'documents'=>'tracking', 'projects'=>'projects', 'messenger'=>'chats', 'leave'=>'leave', 'travel'=>'travel'];

/** True when the 040 database update is present (checked once per request). */
function pgr_installed(): bool {
    static $ok = null;
    if ($ok !== null) return $ok;
    $row = og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NOT NULL AND COL_LENGTH(N'dbo.og_users', N'admin_access') IS NOT NULL
        AND COL_LENGTH(N'dbo.og_users', N'rights_version') IS NOT NULL AND OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NOT NULL
        AND OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NOT NULL THEN 1 ELSE 0 END AS ok");
    return $ok = !empty($row['ok']);
}
/** The Super User / Administration columns exist (decides how the first administrator is written, even mid-update). */
function pgr_flag_columns(): bool {
    static $ok = null;
    return $ok ??= !empty(og_one("SELECT CASE WHEN COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NOT NULL AND COL_LENGTH(N'dbo.og_users', N'admin_access') IS NOT NULL THEN 1 ELSE 0 END AS ok")['ok']);
}
function pgr_setup_message(): string {
    return 'Administration needs the PGR-WORKSPACE database update. Ask IT to run '.PGR_SETUP_SCRIPT.' on the OG database in SQL Server Management Studio.';
}
/** Active and allowed to sign in (works on a raw og_users row and on og_public_user()). */
function pgr_account_open(array $u): bool { return ($u['status'] ?? '') === 'active' && !empty($u['login_allowed']); }
/** The Administration gate on a row: active AND login allowed AND Super User AND Administration checked. */
function pgr_gate(array $u): bool { return pgr_account_open($u) && !empty($u['is_super_user']) && !empty($u['admin_access']) && pgr_installed(); }

/**
 * Effective rights of one account (cached for the request; $fresh re-reads, e.g. under a lock).
 * modules[key] = may use it · explicit[key] = 'allow'|'deny' (absent = default) · administration = the gate ·
 * adminRights = management rights that apply (empty without the gate) · grantedAdminRights = stored rows.
 */
function pgr_rights(array $user, bool $fresh = false): array {
    static $cache = [];
    $id = (int)($user['id'] ?? 0);
    $key = $id.'|'.(int)($user['rights_version'] ?? 0).'|'.(string)($user['status'] ?? '').'|'.(int)!empty($user['login_allowed']).'|'.(int)!empty($user['is_super_user']).'|'.(int)!empty($user['admin_access']);
    if (!$fresh && isset($cache[$key])) return $cache[$key];
    $installed = pgr_installed();
    $explicit = []; $granted = [];
    if ($installed && $id > 0) {   // one round trip: module settings (M) and management rights (R)
        $stored = []; $moduleRows = [];
        foreach (og_all("SELECT 'M' AS Kind, ModuleKey AS KeyName, Access FROM dbo.PGR_ModuleAccess WHERE UserId=? UNION ALL SELECT 'R', RightKey, '' FROM dbo.PGR_AdminRights WHERE UserId=?", [$id, $id]) as $r) {
            $k = (string)$r['KeyName'];
            if ($r['Kind'] === 'R') $stored[] = $k;
            else $moduleRows[] = ['ModuleKey'=>$k, 'Access'=>(string)$r['Access']];
        }
        $explicit = pgr_module_states($moduleRows);   // v4.6.0: a row stored under the old key tasks counts as projects
        $granted = array_values(array_filter(array_keys(PGR_ADMIN_RIGHTS), fn($k) => in_array($k, $stored, true)));
    }
    $open = pgr_account_open($user);
    $modules = [];
    foreach (PGR_MODULES as $k => $m) $modules[$k] = $open && !pgr_og_only($k) && (isset($explicit[$k]) ? $explicit[$k] === 'allow' : (bool)$m['default']);   // v4.4.0: OG-only modules are never on here
    $gate = $installed && $open && !empty($user['is_super_user']) && !empty($user['admin_access']);
    return $cache[$key] = ['installed'=>$installed, 'version'=>(int)($user['rights_version'] ?? 0), 'modules'=>$modules, 'explicit'=>$explicit,
        'superUser'=>$installed && !empty($user['is_super_user']), 'administrationChecked'=>$installed && !empty($user['admin_access']),
        'administration'=>$gate, 'adminRights'=>$gate ? $granted : [], 'grantedAdminRights'=>$granted];
}
function pgr_module_allowed(array $user, string $module): bool { return !empty(pgr_rights($user)['modules'][$module]); }
function pgr_require_module(array $user, string $module): void {
    if (!isset(PGR_MODULES[$module])) return;
    if (pgr_og_only($module)) og_fail(PGR_MODULES[$module]['label'].' is used in the older OG Workspace, not in PGR-WORKSPACE. Open the OG Workspace to use it.', 403);
    if (!pgr_module_allowed($user, $module)) og_fail(PGR_MODULES[$module]['label'].' is turned off for your account. Ask an administrator if you need it.', 403);
}
function pgr_is_admin(array $user): bool { return pgr_rights($user)['administration']; }
function pgr_admin_can(array $user, string $right): bool { return in_array($right, pgr_rights($user)['adminRights'], true); }

/**
 * Server gate for every Administration function. $right = the management right needed ('' = the gate alone).
 * Replaces the old role-only check: a legacy super_admin role without the gate gets 403.
 */
function og_admin(array $user, string $right = 'users'): void {
    if (!pgr_installed()) og_fail(pgr_setup_message(), 503);
    if (($why = pgr_admin_refusal($user, $right)) !== '') og_fail($why, 403);
}
/** v4.3.1 — why the Administration gate or one management right refuses this person: '' = allowed (the sentences og_admin answers with). */
function pgr_admin_refusal(array $user, string $right): string {
    if (!pgr_is_admin($user)) return 'Administration access is required. It is given only to an active Super User whose Administration box is ticked.';
    if ($right !== '' && !pgr_admin_can($user, $right)) return 'Your Administration access does not include '.(PGR_ADMIN_RIGHTS[$right]['label'] ?? 'this function').'.';
    return '';
}
/**
 * v4.3.1 — what setup_check.php tells someone it refuses (plain text; field report: an administrator only read "Sign in … as an administrator"):
 * $user = the account signed in in this browser, or null when nobody is. $localUrl = this page's address on the server itself.
 */
function pgr_setup_check_refusal(?array $user, string $localUrl): string {
    $local = ' You can also open this page on the server itself: '.$localUrl;
    if ($user === null) return 'You are not signed in to PGR-WORKSPACE in this browser. Sign in, then open this page again in the same browser.'.$local;
    $users = PGR_ADMIN_RIGHTS['users']['label']; $settings = PGR_ADMIN_RIGHTS['settings']['label'];
    return pgr_admin_refusal($user, 'settings').' This page needs Administration with the “'.$settings.'” right. An administrator who holds “'.$users
        .'” can tick it for your account in Administration → '.$users.' (nobody can give a right to themselves).'.$local;
}

/** The module of the requested script (by its first folder), or null for general endpoints. */
function pgr_script_module(?string $file = null): ?string {
    if (PHP_SAPI === 'cli') return null;
    // By default the entry script = the first file PHP included (it does not depend on server variables).
    $root = realpath(dirname(__DIR__)); $script = realpath($file ?? (string)(get_included_files()[0] ?? ''));
    if (!$root || !$script || strncasecmp($script, $root.DIRECTORY_SEPARATOR, strlen($root) + 1) !== 0) return null;
    return pgr_module_of_script(strtolower(str_replace('\\', '/', substr($script, strlen($root) + 1))));
}
/** The module of a script path relative to the application folder (lower case, with /): its first folder, or null for general endpoints. */
function pgr_module_of_script(string $rel): ?string {
    if ($rel === 'mobile/dmts.php') return 'tracking';
    $slash = strpos($rel, '/');
    if ($slash === false) return null;
    $folder = substr($rel, 0, $slash);
    return PGR_SCRIPT_MODULES[$folder] ?? PGR_MODULE_ALIAS[$folder] ?? null;   // v4.6.0: tasks/ (the forwarders) is gated as projects
}
/** Called by og_user() on every authenticated request: refuses a script whose module is turned off for this account.
 *  Both the first included file and SCRIPT_FILENAME are checked, so a php.ini auto_prepend_file cannot hide the module. */
function pgr_guard_request(array $user): void {
    foreach (array_unique(array_filter([pgr_script_module(), pgr_script_module((string)($_SERVER['SCRIPT_FILENAME'] ?? ''))])) as $module) pgr_require_module($user, $module);
}

/** Of these og_users ids, the ones who may use $module (defaults + explicit rows; inactive / blocked accounts are left out). */
function pgr_filter_module_users(array $ids, string $module): array {
    $ids = array_values(array_unique(array_map('intval', $ids)));
    if (pgr_og_only($module)) return [];   // v4.4.0: nobody here (the older OG Workspace notifies its own users)
    if (!$ids || !isset(PGR_MODULES[$module]) || !pgr_installed()) return $ids;
    $explicit = [];
    foreach (pgr_module_names($module) as $i => $name) {   // the key's own rows first; a row under an old name (tasks) counts only for a person who has none under the key
        foreach (array_chunk($ids, 1000) as $part) {   // SQL Server accepts at most 2,100 parameters
            $marks = implode(',', array_fill(0, count($part), '?'));
            foreach (og_all("SELECT UserId, Access FROM dbo.PGR_ModuleAccess WHERE ModuleKey=? AND UserId IN ($marks)", array_merge([$name], $part)) as $r) if ($i === 0 || !isset($explicit[(int)$r['UserId']])) $explicit[(int)$r['UserId']] = (string)$r['Access'];
        }
    }
    $default = (bool)PGR_MODULES[$module]['default'];
    return array_values(array_filter($ids, fn($id) => isset($explicit[$id]) ? $explicit[$id] === 'A' : $default));
}
/** May this og_users id still receive / open a notification of OG_Notifications.Module $notifyModule? */
function pgr_notify_module_allowed(int $userId, string $notifyModule): bool {
    $module = PGR_NOTIFY_MODULES[pgr_module_key($notifyModule)] ?? null;   // v4.6.0: a stored row of the old module name tasks is read as projects
    return $module === null || pgr_filter_module_users([$userId], $module) === [$userId];
}

/** What the shell and the phone need: modules, gate, management rights and the setup state. */
function pgr_rights_public(array $user): array {
    $r = pgr_rights($user);
    return ['installed'=>$r['installed'], 'version'=>$r['version'], 'modules'=>$r['modules'], 'superUser'=>$r['superUser'],
        'administration'=>$r['administration'], 'adminRights'=>$r['adminRights'], 'docRights'=>pgr_doc_rights($user)['rights'], 'ogOnly'=>PGR_OG_ONLY_MODULES,   // v4.4.0
        'setup'=>$r['installed'] ? '' : 'The PGR-WORKSPACE database update ('.PGR_SETUP_SCRIPT.') is not installed yet: Administration is closed until IT runs it.'];
}

/** The detailed, explainable picture for the administrator's editor: each module's default, explicit setting, roles and result. */
function pgr_access_detail(array $row): array {
    $r = pgr_rights($row, true);
    $modules = [];
    foreach (PGR_MODULES as $k => $m) {
        if (pgr_og_only($k)) continue;   // v4.4.0: administered in the older OG Workspace
        $setting = $r['explicit'][$k] ?? 'default';
        $roles = isset($m['roles']) ? array_values(array_filter((array)($row[$m['roles']] ?? []), fn($x) => $x !== 'admin')) : null;
        $source = !pgr_account_open($row) ? 'Account is not active or may not sign in' : ($setting === 'default' ? 'Default ('.($m['default'] ? 'on' : 'off').')' : ($setting === 'allow' ? 'Allowed by an administrator' : 'Turned off by an administrator'));
        $modules[] = ['key'=>$k, 'label'=>$m['label'], 'group'=>$m['group'], 'note'=>$m['note'], 'default'=>(bool)$m['default'], 'setting'=>$setting,
            'effective'=>$r['modules'][$k], 'source'=>$source, 'roles'=>$roles, 'needsRole'=>$roles !== null && !$roles];
    }
    $rights = [];
    foreach (PGR_ADMIN_RIGHTS as $k => $x) $rights[] = ['key'=>$k, 'label'=>$x['label'], 'note'=>$x['note'], 'granted'=>in_array($k, $r['grantedAdminRights'], true), 'effective'=>in_array($k, $r['adminRights'], true)];
    return ['installed'=>$r['installed'], 'setup'=>$r['installed'] ? '' : pgr_setup_message(), 'version'=>$r['version'],
        'superUser'=>$r['superUser'], 'administrationChecked'=>$r['administrationChecked'], 'administration'=>$r['administration'],
        'modules'=>$modules, 'adminRights'=>$rights];
}

/* ======================================================================= saving (Users & Access Rights) */

/** Validates the access part of a save_user request. Returns null for fields that were not sent (= keep as they are). */
function pgr_access_input(array $data): array {
    $flag = static function (string $key) use ($data): ?bool {
        if (!array_key_exists($key, $data)) return null;
        $v = $data[$key];
        if (!in_array($v, [true, false, 1, 0, '1', '0'], true)) og_fail('Choose a valid value for '.str_replace('_', ' ', $key).'.', 422);
        return $v === true || $v === 1 || $v === '1';
    };
    $out = ['is_super_user'=>$flag('is_super_user'), 'admin_access'=>$flag('admin_access'), 'admin_rights'=>null, 'module_access'=>null];
    if (array_key_exists('admin_rights', $data)) {
        $list = $data['admin_rights'];
        if (!is_array($list) || count($list) > count(PGR_ADMIN_RIGHTS)) og_fail('Choose valid management rights.', 422);
        foreach ($list as $v) if (!is_string($v) || !isset(PGR_ADMIN_RIGHTS[$v])) og_fail('Choose valid management rights.', 422);
        $out['admin_rights'] = array_values(array_filter(array_keys(PGR_ADMIN_RIGHTS), fn($k) => in_array($k, $list, true)));
    }
    if (array_key_exists('module_access', $data)) {
        $map = $data['module_access'];
        if (!is_array($map) || array_is_list($map) && $map !== []) og_fail('Choose valid module access.', 422);
        $clean = [];
        foreach ($map as $k => $v) {
            if (is_string($k)) $k = pgr_module_key($k);   // v4.6.0: a screen opened before the update still sends the key tasks
            if (!is_string($k) || !isset(PGR_MODULES[$k]) || !in_array($v, ['default', 'allow', 'deny'], true)) og_fail('Choose valid module access.', 422);
            if (pgr_og_only($k)) continue;   // v4.4.0: an older open screen may still send them; their stored setting is kept as it is
            $clean[$k] = $v;
        }
        $out['module_access'] = $clean;
    }
    return $out;
}
/** Current stored access of an account (inside the save transaction). */
function pgr_access_stored(int $id): array {
    $mods = pgr_module_states(og_all('SELECT ModuleKey, Access FROM dbo.PGR_ModuleAccess WITH (UPDLOCK, HOLDLOCK) WHERE UserId=?', [$id]), false);   // v4.6.0: a row under the old key tasks is the row of projects
    ksort($mods);
    $rights = array_column(og_all('SELECT RightKey FROM dbo.PGR_AdminRights WITH (UPDLOCK, HOLDLOCK) WHERE UserId=? ORDER BY RightKey', [$id]), 'RightKey');
    return ['modules'=>$mods, 'admin_rights'=>array_values($rights)];
}
/** Writes module settings (only the modules sent) and the management rights. Returns the stored state afterwards. */
function pgr_access_write(int $id, int $actorId, ?array $modules, array $rights): array {
    if ($modules !== null) foreach ($modules as $k => $v) {
        foreach (array_slice(pgr_module_names((string)$k), 1) as $old) og_exec('DELETE FROM dbo.PGR_ModuleAccess WHERE UserId=? AND ModuleKey=?', [$id, $old]);   // v4.6.0: saving Projects replaces the person's row stored under the old key tasks
        if ($v === 'default') { og_exec('DELETE FROM dbo.PGR_ModuleAccess WHERE UserId=? AND ModuleKey=?', [$id, $k]); continue; }
        $code = $v === 'deny' ? 'D' : 'A';
        og_exec('UPDATE dbo.PGR_ModuleAccess SET Access=?, UpdatedBy=?, UpdatedAt=SYSUTCDATETIME() WHERE UserId=? AND ModuleKey=?', [$code, $actorId, $id, $k]);
        og_exec('IF NOT EXISTS (SELECT 1 FROM dbo.PGR_ModuleAccess WHERE UserId=? AND ModuleKey=?) INSERT dbo.PGR_ModuleAccess(UserId, ModuleKey, Access, UpdatedBy) VALUES (?,?,?,?)', [$id, $k, $id, $k, $code, $actorId]);
    }
    $have = array_column(og_all('SELECT RightKey FROM dbo.PGR_AdminRights WHERE UserId=?', [$id]), 'RightKey');
    foreach (array_diff($have, $rights) as $k) og_exec('DELETE FROM dbo.PGR_AdminRights WHERE UserId=? AND RightKey=?', [$id, $k]);
    foreach (array_diff($rights, $have) as $k) og_exec('INSERT dbo.PGR_AdminRights(UserId, RightKey, GrantedBy) VALUES (?,?,?)', [$id, $k, $actorId]);
    return pgr_access_stored($id);
}
/**
 * At least one active account that can manage access must remain: active, allowed to sign in, Super User, Administration
 * and the Users & Access Rights right. Call inside the transaction with the target's state before and after the change.
 */
function pgr_protect_last_manager(int $id, bool $qualifiedBefore, bool $qualifiedAfter): void {
    if (!$qualifiedBefore || $qualifiedAfter) return;
    $other = og_one("SELECT TOP (1) u.id FROM dbo.og_users u WITH (UPDLOCK, HOLDLOCK) JOIN dbo.PGR_AdminRights r ON r.UserId=u.id AND r.RightKey=N'users'
        WHERE u.id<>? AND u.status=N'active' AND u.login_allowed=1 AND u.is_super_user=1 AND u.admin_access=1", [$id]);
    if (!$other) og_fail('At least one active account with Administration and Users & Access Rights must remain. Give another account these rights first.', 409);
}
/** Is this stored state an access manager (for the last-manager rule)? */
function pgr_is_manager_state(string $status, bool $login, bool $super, bool $admin, array $rights): bool {
    return $status === 'active' && $login && $super && $admin && in_array('users', $rights, true);
}
require_once __DIR__.'/docrights.php';   // phase 2: delegated document rights of Super Users
