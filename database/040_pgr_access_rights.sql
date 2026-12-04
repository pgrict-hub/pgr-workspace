/*
 * PGR-WORKSPACE v4.0 — 040_pgr_access_rights.sql
 * RUN ON: the OG database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 *         In SSMS choose that database in the toolbar (or run: USE [PGR-OG];) and then execute this whole script.
 * SAFE:   re-runnable. Adds columns, tables, indexes and constraints that are missing. Drops nothing, deletes nothing,
 *         truncates nothing. The one-time move of existing Super Admins into the new rights runs ONCE (recorded in
 *         dbo.PGR_Migrations), so running the script again never gives back a right that was later removed.
 *
 * WHAT IT ADDS
 *   og_users.is_super_user   Super User designation (needed for Administration and for delegated document rights)
 *   og_users.admin_access    the Administration checkbox (only valid together with Super User)
 *   og_users.rights_version  increases on every access change (caches use it; open tabs re-check on it)
 *   CK_og_users_pgr_admin_needs_super   admin_access = 1 only when is_super_user = 1
 *   CK_og_users_pgr_role_gate           role = 'super_admin' exactly when Super User AND Administration — so the old
 *                                       role can never open Administration on its own
 *   dbo.PGR_ModuleAccess     explicit per-person module setting: 'A' = on, 'D' = off (no row = the module default)
 *   dbo.PGR_AdminRights      management functions inside Administration (users, audit, tracking, settings, modules, monitoring)
 *   dbo.PGR_IdentityMap      linked accounts: Workspace ↔ HRMIS ↔ employee portal ↔ Tracking System (DMTS) account
 *   dbo.PGR_Migrations       one-time steps already applied
 *
 * ONE-TIME STEP 040.initial_administrators
 *   Every account whose role is 'super_admin' today becomes Super User + Administration and receives every management
 *   right (users, audit, tracking, settings, modules, monitoring) — the same management capabilities a Super Admin had before.
 *   Ordinary accounts receive nothing new. Each account changed gets an og_audit row.
 *
 * WRONG DATABASE: the first check stops the script with one STOP line and changes nothing. Every statement that names a
 * column this script adds runs as dynamic SQL, so SQL Server does not compile it (and print "Invalid column name") on a
 * database where the script stopped. (Revised in phase 2; the result on the OG database is the same as before.)
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
SET XACT_ABORT ON;
GO

/* ---------------------------------------------------------------- preflight: stop if this is not the OG database */
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL OR OBJECT_ID(N'dbo.og_audit', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 040_pgr_access_rights.sql on the PGR-WORKSPACE (OG) database instead (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] has no dbo.og_users / dbo.og_meta / dbo.og_audit. Select the PGR-WORKSPACE (OG) database (connection.php ''database'') and run again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'040_pgr_access_rights.sql on database [' + DB_NAME() + N']';
GO

/* ---------------------------------------------------------------- og_users columns */
IF COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NULL
    ALTER TABLE dbo.og_users ADD is_super_user bit NOT NULL CONSTRAINT DF_og_users_is_super_user DEFAULT (0);
GO
IF COL_LENGTH(N'dbo.og_users', N'admin_access') IS NULL
    ALTER TABLE dbo.og_users ADD admin_access bit NOT NULL CONSTRAINT DF_og_users_admin_access DEFAULT (0);
GO
IF COL_LENGTH(N'dbo.og_users', N'rights_version') IS NULL
    ALTER TABLE dbo.og_users ADD rights_version int NOT NULL CONSTRAINT DF_og_users_rights_version DEFAULT (1);
GO

/* ---------------------------------------------------------------- tables */
IF OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL
    CREATE TABLE dbo.PGR_Migrations (
        KeyName nvarchar(100) NOT NULL CONSTRAINT PK_PGR_Migrations PRIMARY KEY,
        AppliedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_Migrations_At DEFAULT (SYSUTCDATETIME()),
        Detail nvarchar(1000) NOT NULL CONSTRAINT DF_PGR_Migrations_Detail DEFAULT (N''));
GO
IF OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NULL
    CREATE TABLE dbo.PGR_ModuleAccess (
        UserId int NOT NULL CONSTRAINT FK_PGR_ModuleAccess_User FOREIGN KEY REFERENCES dbo.og_users(id),
        ModuleKey varchar(30) NOT NULL,                                   -- home, today, chats, tasks, tracking, myspace, directory, donations, facilities, joborders, …
        Access char(1) NOT NULL CONSTRAINT CK_PGR_ModuleAccess_Access CHECK (Access IN ('A', 'D')),   -- A = on, D = off
        UpdatedBy int NULL,                                               -- og_users.id of the administrator
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_ModuleAccess_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_ModuleAccess PRIMARY KEY (UserId, ModuleKey));
GO
IF OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL
    CREATE TABLE dbo.PGR_AdminRights (
        UserId int NOT NULL CONSTRAINT FK_PGR_AdminRights_User FOREIGN KEY REFERENCES dbo.og_users(id),
        RightKey varchar(30) NOT NULL,                                    -- users, audit, tracking, settings, modules, monitoring (later: signatories)
        GrantedBy int NULL,
        GrantedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_AdminRights_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_AdminRights PRIMARY KEY (UserId, RightKey));
GO
IF OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NULL
    CREATE TABLE dbo.PGR_IdentityMap (
        OgUserId int NOT NULL CONSTRAINT PK_PGR_IdentityMap PRIMARY KEY CONSTRAINT FK_PGR_IdentityMap_User FOREIGN KEY REFERENCES dbo.og_users(id),
        HrmisId nvarchar(150) NOT NULL,                                   -- = og_users.hrmis_id (HRMIS UsersProfileId)
        PortalEmployeeId nvarchar(80) NULL,                               -- 'U:' + UsersProfileId when the portal knows the employee
        DmtsUserId int NULL,                                              -- PGR-DMTS dbo.users.id
        DmtsUsername nvarchar(150) NULL,
        DmtsActive bit NULL, DmtsOffice nvarchar(100) NULL, DmtsAdmin bit NULL,
        DmtsStatus varchar(12) NOT NULL CONSTRAINT DF_PGR_IdentityMap_Status DEFAULT ('unmapped')
            CONSTRAINT CK_PGR_IdentityMap_Status CHECK (DmtsStatus IN ('linked', 'pinned', 'unmapped', 'ambiguous', 'unavailable')),
        Notes nvarchar(500) NOT NULL CONSTRAINT DF_PGR_IdentityMap_Notes DEFAULT (N''),
        PinnedBy int NULL, PinnedAt datetime2(0) NULL,
        CheckedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_IdentityMap_Checked DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_PGR_IdentityMap_Dmts' AND object_id = OBJECT_ID(N'dbo.PGR_IdentityMap'))
    CREATE UNIQUE INDEX UX_PGR_IdentityMap_Dmts ON dbo.PGR_IdentityMap (DmtsUserId) WHERE DmtsUserId IS NOT NULL;   -- one Tracking System account ↔ one person
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_ModuleAccess_Module' AND object_id = OBJECT_ID(N'dbo.PGR_ModuleAccess'))
    CREATE INDEX IX_PGR_ModuleAccess_Module ON dbo.PGR_ModuleAccess (ModuleKey, Access) INCLUDE (UserId);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_AdminRights_Right' AND object_id = OBJECT_ID(N'dbo.PGR_AdminRights'))
    CREATE INDEX IX_PGR_AdminRights_Right ON dbo.PGR_AdminRights (RightKey) INCLUDE (UserId);
GO

/* ---------------------------------------------------------------- one-time: today's Super Admins keep their management capabilities */
IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'040.initial_administrators')
BEGIN
    EXEC sys.sp_executesql N'BEGIN TRANSACTION;
DECLARE @moved TABLE (id int PRIMARY KEY);
INSERT @moved (id) SELECT id FROM dbo.og_users WITH (UPDLOCK, HOLDLOCK) WHERE role = N''super_admin'';

UPDATE u SET is_super_user = 1, admin_access = 1, rights_version = u.rights_version + 1
FROM dbo.og_users u JOIN @moved m ON m.id = u.id;

INSERT dbo.PGR_AdminRights (UserId, RightKey, GrantedBy)
SELECT m.id, r.RightKey, NULL
FROM @moved m CROSS JOIN (VALUES (''users''), (''audit''), (''tracking''), (''settings''), (''modules''), (''monitoring'')) r(RightKey)
WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights x WHERE x.UserId = m.id AND x.RightKey = r.RightKey);

INSERT dbo.og_audit (actor_id, target_id, action, before_json, after_json, ip_address)
SELECT CASE WHEN COLUMNPROPERTY(OBJECT_ID(N''dbo.og_audit''), N''actor_id'', ''AllowsNull'') = 1 THEN NULL ELSE m.id END, m.id, N''pgr_initial_administration'', N''{"role":"super_admin"}'',
       N''{"super_user":true,"administration":true,"admin_rights":["users","audit","tracking","settings","modules","monitoring"]}'', N''040 script''
FROM @moved m;

DECLARE @n int = (SELECT COUNT(*) FROM @moved);
INSERT dbo.PGR_Migrations (KeyName, Detail)
VALUES (N''040.initial_administrators'', CONCAT(N''Super Admins moved to Super User + Administration with every management right: '', @n));
COMMIT TRANSACTION;
PRINT CONCAT(N''One-time step done: '', @n, N'' administrator account(s) kept their management capabilities.'');';
END
ELSE PRINT N'One-time step 040.initial_administrators was already applied earlier — not repeated.';
GO

/* ---------------------------------------------------------------- constraints (added after the one-time step, only when every 040 object exists) */
IF OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NULL
   OR NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'040.initial_administrators')
BEGIN
    RAISERROR(N'STOP: an earlier part of this script did not complete (see the messages above). Constraints were not added. Fix the cause and run the whole script again.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_og_users_pgr_admin_needs_super' AND parent_object_id = OBJECT_ID(N'dbo.og_users'))
BEGIN
    EXEC sys.sp_executesql N'IF EXISTS (SELECT 1 FROM dbo.og_users WHERE admin_access = 1 AND is_super_user = 0)
    PRINT N''WARNING: some accounts have Administration without Super User; constraint CK_og_users_pgr_admin_needs_super was NOT added. Fix them in Users & Access Rights and run this script again.'';
ELSE
    ALTER TABLE dbo.og_users WITH CHECK ADD CONSTRAINT CK_og_users_pgr_admin_needs_super CHECK (admin_access = 0 OR is_super_user = 1);';
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_og_users_pgr_role_gate' AND parent_object_id = OBJECT_ID(N'dbo.og_users'))
BEGIN
    EXEC sys.sp_executesql N'IF EXISTS (SELECT 1 FROM dbo.og_users WHERE NOT ((role = N''super_admin'' AND is_super_user = 1 AND admin_access = 1) OR (role <> N''super_admin'' AND (is_super_user = 0 OR admin_access = 0))))
    PRINT N''WARNING: some accounts have a role that does not match Super User + Administration; constraint CK_og_users_pgr_role_gate was NOT added. Open them in Users & Access Rights, save, and run this script again.'';
ELSE
    ALTER TABLE dbo.og_users WITH CHECK ADD CONSTRAINT CK_og_users_pgr_role_gate
        CHECK ((role = N''super_admin'' AND is_super_user = 1 AND admin_access = 1) OR (role <> N''super_admin'' AND (is_super_user = 0 OR admin_access = 0)));';
END
GO

/* ---------------------------------------------------------------- read-only summary */
EXEC sys.sp_executesql N'SELECT N''Accounts with Administration'' AS [check], COUNT(*) AS [count] FROM dbo.og_users WHERE is_super_user = 1 AND admin_access = 1 AND status = N''active'' AND login_allowed = 1
UNION ALL SELECT N''… of them with Users & Access Rights'', COUNT(*) FROM dbo.og_users u WHERE u.is_super_user = 1 AND u.admin_access = 1 AND u.status = N''active'' AND u.login_allowed = 1 AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id AND r.RightKey = ''users'')
UNION ALL SELECT N''Super Users without Administration'', COUNT(*) FROM dbo.og_users WHERE is_super_user = 1 AND admin_access = 0
UNION ALL SELECT N''Explicit module settings (on/off)'', COUNT(*) FROM dbo.PGR_ModuleAccess
UNION ALL SELECT N''Linked-account rows'', COUNT(*) FROM dbo.PGR_IdentityMap;';
GO
SET NOEXEC OFF;
GO
