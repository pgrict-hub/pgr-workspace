/*
 * PGR-WORKSPACE v4.6.0 - 060_pgr_workspace_users_rights.sql      (people and rights: the 8 tables that move to the new database, filled from PGR-OG)
 * RUN ON: the PGR-WORKSPACE database that script 059 made - select it in SSMS before you press Execute - with an administrator login (it creates tables).
 *         The application's own login is not used here. The name of the database is set in the first DECLARE line of the script.
 * NEEDS:  059_pgr_workspace_create_database.sql run first. In PGR-OG (only READ here): the tables of scripts 040, 041, 043, 044 and 057 and the column office_ab of script 048.
 *         If script 057 has not been run on PGR-OG yet, run it there first.
 * SAFE:   re-runnable. It creates the tables that are missing and copies the rows ONCE: the copy runs in one transaction, so either every table is copied or none, and it is recorded as
 *         060.copied in dbo.WS_Migrations. A second run creates only a table that is missing (empty), copies nothing and says when the copy was made: once the application works on these
 *         tables it removes rows itself (a right taken away, a certificate removed, an office choice cleared), and a second copy would bring PGR-OG's old rows back. People the older OG
 *         makes after the copy are added to this database at their next sign-in. Nothing in PGR-OG is changed or removed, and nothing in this database is overwritten or removed.
 *         Once the workspace_database line is in connection.php, never run 060 or 061 again (the one exception: the Installation check says the copy is not recorded,
 *         so the application has not used this database yet): if anything else looks wrong, send a 062 result to the developer.
 *
 * WHAT IT DOES
 *   1. Stops on the wrong database, when the OG database is not named PGR-OG on this server, or when a table of PGR-OG that it copies is missing or has another number of columns.
 *   2. Creates dbo.WS_Migrations (the markers of the scripts 060 to 062 of this database; 063 comes in a later release) and the 8 tables that move here:
 *        og_users            the live structure of PGR-OG (19 columns, 5 CHECKs, 3 keys, 1 index) except that id is a plain key, not an identity: PGR-OG keeps making the numbers
 *                            (it becomes the id registry) and this table is the master the application reads. username keeps its collation Latin1_General_100_CI_AS.
 *        PGR_ModuleAccess, PGR_AdminRights, PGR_IdentityMap    as script 040 (PGR_IdentityMap with the column DmtsLegacySuper of 041)
 *        PGR_DocRights       as 041;   PGR_HrmisPhotos as 043;   PGR_UserCertificates as 044;   PGR_DirectoryOffice as 057
 *      with the foreign keys to THIS database's og_users (PGR_DirectoryOffice has none, as in 057). Records 060.tables.
 *   3. Copies the rows from PGR-OG ONCE, og_users first, with the same ids, in one transaction (each INSERT also skips a key that is here already). The module key tasks is copied as
 *      projects (the module is called Projects in v4.6.0), unless the person already has a projects row. Records 060.copied. A run that finds 060.copied copies nothing.
 *   4. Shows one row per table: the rows in PGR-OG, the rows here, and the rows of PGR-OG that are not here (062 compares them in detail).
 * If PGR-OG is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script (every use of the name has the brackets). The first message then says so; SSMS may add
 * "Database ... does not exist" for the batches after it (SQL Server reads every database name of a batch before it runs the batch): the same fact, nothing was changed.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @WorkspaceDatabase sysname = N'PGR-WORKSPACE';   -- the database script 059 made; change the name here only if you gave it another name there (it is the same name as 'workspace_database' in connection.php)
DECLARE @og sysname = REPLACE(REPLACE(N'[PGR-OG]', N'[', N''), N']', N'');   -- the OG database
DECLARE @db sysname = DB_NAME();
IF DB_ID() <= 4 OR @db IN (@og, N'PGR-DMTS', N'OPAD-HRMIS')
BEGIN
    RAISERROR(N'STOP: [%s] is not the PGR-WORKSPACE database (it is a system database, PGR-OG, the Tracking System database PGR-DMTS or the HRMIS database OPAD-HRMIS). In SSMS select the database [%s] and run this script again. Nothing was changed.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_NAME() <> @WorkspaceDatabase
BEGIN
    RAISERROR(N'STOP: this script is running in [%s], but @WorkspaceDatabase in the first DECLARE line says [%s]. Select that database in SSMS, or change the name in that line if you gave the database another name in script 059. Nothing was changed.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_ID(@og) IS NULL
BEGIN
    RAISERROR(N'STOP: the OG database is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script, then run it again. Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
-- the new database should have the collation of PGR-OG (script 059 makes it so); a difference is shown by 062 as well
DECLARE @collation_here sysname = CONVERT(sysname, DATABASEPROPERTYEX(@db, N'Collation')), @collation_og sysname = CONVERT(sysname, DATABASEPROPERTYEX(@og, N'Collation'));
IF @collation_here <> @collation_og
    PRINT N'WARNING: this database has the collation ' + @collation_here + N' but PGR-OG has ' + @collation_og + N'. Script 059 makes the database with the collation of PGR-OG. The copy still runs; tell the developer.';
GO
-- every table that is copied must be in PGR-OG with the number of columns of the live one: a table with more columns would be copied without them
-- (a batch of its own: SQL Server reads every database name of a batch before it runs the batch, so the message about a missing PGR-OG above comes first)
DECLARE @bad nvarchar(1000);
SELECT @bad = ISNULL(@bad + N', ', N'') + e.table_name
FROM (VALUES
    (N'og_users', 19), (N'PGR_ModuleAccess', 5), (N'PGR_AdminRights', 4), (N'PGR_DocRights', 5),
    (N'PGR_IdentityMap', 14), (N'PGR_HrmisPhotos', 10), (N'PGR_UserCertificates', 11), (N'PGR_DirectoryOffice', 4)) AS e(table_name, column_count)
LEFT JOIN (SELECT t.name, COUNT(*) AS column_count
           FROM [PGR-OG].sys.tables t
           JOIN [PGR-OG].sys.schemas sc ON sc.schema_id = t.schema_id AND sc.name = N'dbo'
           JOIN [PGR-OG].sys.columns c ON c.object_id = t.object_id
           GROUP BY t.name) x ON x.name = e.table_name
WHERE x.column_count IS NULL OR x.column_count <> e.column_count;
IF @bad IS NOT NULL
BEGIN
    RAISERROR(N'STOP: PGR-OG does not have these tables as expected (missing, or another number of columns than the live ones): %s. Run the earlier scripts (040, 041, 043, 044, 048 and 057) on PGR-OG first. Nothing was changed.', 16, 1, @bad) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'060_pgr_workspace_users_rights.sql on database [' + DB_NAME() + N']';
GO
/* ---------------------------------------------------------------- WS_Migrations: the markers of the scripts of this database */
IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NULL
    CREATE TABLE dbo.WS_Migrations (
        KeyName nvarchar(100) NOT NULL CONSTRAINT PK_WS_Migrations PRIMARY KEY,
        AppliedAt datetime2(3) NOT NULL CONSTRAINT DF_WS_Migrations_At DEFAULT (SYSUTCDATETIME()),
        Note nvarchar(400) NOT NULL CONSTRAINT DF_WS_Migrations_Note DEFAULT (N''));
GO
/* ---------------------------------------------------------------- og_users: the live structure of PGR-OG, id without IDENTITY (DESKTOP_FINDINGS.md item 2) */
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL
    CREATE TABLE dbo.og_users (
        id             int            NOT NULL,
        hrmis_id       nvarchar(150)  COLLATE Latin1_General_CI_AI      NOT NULL,
        username       nvarchar(150)  COLLATE Latin1_General_100_CI_AS  NOT NULL,
        full_name      nvarchar(250)  COLLATE Latin1_General_CI_AI      NOT NULL,
        department     nvarchar(250)  COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_department    DEFAULT (N''),
        position       nvarchar(250)  COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_position      DEFAULT (N''),
        role           nvarchar(20)   COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_role          DEFAULT (N'member'),
        status         nvarchar(20)   COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_status        DEFAULT (N'active'),
        contact        nvarchar(80)   COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_contact       DEFAULT (N''),
        notes          nvarchar(1000) COLLATE Latin1_General_CI_AI      NOT NULL CONSTRAINT DF_og_users_notes         DEFAULT (N''),
        version        int            NOT NULL CONSTRAINT DF_og_users_version        DEFAULT ((1)),
        created_at     datetime2(3)   NOT NULL CONSTRAINT DF_og_users_created        DEFAULT (sysutcdatetime()),
        updated_at     datetime2(3)   NOT NULL CONSTRAINT DF_og_users_updated        DEFAULT (sysutcdatetime()),
        last_login_at  datetime2(3)   NULL,
        login_allowed  bit            NOT NULL CONSTRAINT DF_og_users_login_allowed  DEFAULT ((0)),
        is_super_user  bit            NOT NULL CONSTRAINT DF_og_users_is_super_user  DEFAULT ((0)),
        admin_access   bit            NOT NULL CONSTRAINT DF_og_users_admin_access   DEFAULT ((0)),
        rights_version int            NOT NULL CONSTRAINT DF_og_users_rights_version DEFAULT ((1)),
        office_ab      nvarchar(100)  COLLATE Latin1_General_CI_AI      NULL,
        CONSTRAINT PK_og_users          PRIMARY KEY CLUSTERED (id),
        CONSTRAINT UQ_og_users_hrmis    UNIQUE NONCLUSTERED (hrmis_id),
        CONSTRAINT UQ_og_users_username UNIQUE NONCLUSTERED (username),
        CONSTRAINT CK_og_users_role     CHECK ([role]=N'member' OR [role]=N'super_admin'),
        CONSTRAINT CK_og_users_status   CHECK ([status]=N'archived' OR [status]=N'inactive' OR [status]=N'active'),
        CONSTRAINT CK_og_users_version  CHECK ([version]>(0)),
        CONSTRAINT CK_og_users_pgr_admin_needs_super CHECK ([admin_access]=(0) OR [is_super_user]=(1)),
        CONSTRAINT CK_og_users_pgr_role_gate CHECK ([role]=N'super_admin' AND [is_super_user]=(1) AND [admin_access]=(1)
                                                 OR [role]<>N'super_admin' AND ([is_super_user]=(0) OR [admin_access]=(0)))
    );
GO
-- an og_users that was made some other way (an identity id, other columns) is not touched: the copy would not fit it
DECLARE @db sysname = DB_NAME();
DECLARE @columns int = (SELECT COUNT(*) FROM sys.columns WHERE object_id = OBJECT_ID(N'dbo.og_users'));
IF @columns > 0 AND (ISNULL(COLUMNPROPERTY(OBJECT_ID(N'dbo.og_users'), N'id', N'IsIdentity'), 0) = 1 OR @columns <> 19)
BEGIN
    RAISERROR(N'STOP: dbo.og_users already exists in [%s] but is not the table this script makes (19 columns, id a plain key without identity). Nothing was copied. Tell the developer.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_og_users_status_name' AND object_id = OBJECT_ID(N'dbo.og_users'))
    CREATE NONCLUSTERED INDEX IX_og_users_status_name ON dbo.og_users (status, full_name, id) INCLUDE (role, department, last_login_at);
GO
/* ---------------------------------------------------------------- the rights tables: as in scripts 040, 041, 043, 044 and 057, with the foreign keys to this database's og_users */
IF OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NULL
    CREATE TABLE dbo.PGR_ModuleAccess (
        UserId int NOT NULL CONSTRAINT FK_PGR_ModuleAccess_User FOREIGN KEY REFERENCES dbo.og_users(id),
        ModuleKey varchar(30) NOT NULL,                                   -- home, today, chats, projects, tracking, myspace, directory, donations, facilities, joborders, ...
        Access char(1) NOT NULL CONSTRAINT CK_PGR_ModuleAccess_Access CHECK (Access IN ('A', 'D')),   -- A = on, D = off
        UpdatedBy int NULL,                                               -- og_users.id of the administrator
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_ModuleAccess_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_ModuleAccess PRIMARY KEY (UserId, ModuleKey));
GO
IF OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL
    CREATE TABLE dbo.PGR_AdminRights (
        UserId int NOT NULL CONSTRAINT FK_PGR_AdminRights_User FOREIGN KEY REFERENCES dbo.og_users(id),
        RightKey varchar(30) NOT NULL,                                    -- users, audit, tracking, settings, modules, monitoring, signatories, workflow
        GrantedBy int NULL,
        GrantedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_AdminRights_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_AdminRights PRIMARY KEY (UserId, RightKey));
GO
IF OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL
    CREATE TABLE dbo.PGR_DocRights (
        UserId int NOT NULL CONSTRAINT FK_PGR_DocRights_User FOREIGN KEY REFERENCES dbo.og_users(id),
        RightKey varchar(20) NOT NULL CONSTRAINT CK_PGR_DocRights_Key CHECK (RightKey IN ('view_all', 'search_all', 'create_any', 'edit_all', 'delete_all', 'print_all', 'complete_all')),
        OfficeScope nvarchar(1000) NULL,
        GrantedBy int NULL,
        GrantedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_DocRights_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_DocRights PRIMARY KEY (UserId, RightKey));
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
        CheckedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_IdentityMap_Checked DEFAULT (SYSUTCDATETIME()),
        DmtsLegacySuper bit NULL);                                        -- the column script 041 adds
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_PGR_IdentityMap_Dmts' AND object_id = OBJECT_ID(N'dbo.PGR_IdentityMap'))
    CREATE UNIQUE INDEX UX_PGR_IdentityMap_Dmts ON dbo.PGR_IdentityMap (DmtsUserId) WHERE DmtsUserId IS NOT NULL;   -- one Tracking System account <-> one person
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_ModuleAccess_Module' AND object_id = OBJECT_ID(N'dbo.PGR_ModuleAccess'))
    CREATE INDEX IX_PGR_ModuleAccess_Module ON dbo.PGR_ModuleAccess (ModuleKey, Access) INCLUDE (UserId);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_AdminRights_Right' AND object_id = OBJECT_ID(N'dbo.PGR_AdminRights'))
    CREATE INDEX IX_PGR_AdminRights_Right ON dbo.PGR_AdminRights (RightKey) INCLUDE (UserId);
GO
IF OBJECT_ID(N'dbo.PGR_HrmisPhotos', N'U') IS NULL
    CREATE TABLE dbo.PGR_HrmisPhotos (
        UserId int NOT NULL CONSTRAINT PK_PGR_HrmisPhotos PRIMARY KEY CONSTRAINT FK_PGR_HrmisPhotos_User FOREIGN KEY REFERENCES dbo.og_users(id),
        HrmisId nvarchar(150) NOT NULL,
        Small varbinary(max) NULL,
        SmallMime varchar(40) NULL,
        Large varbinary(max) NULL,
        LargeMime varchar(40) NULL,
        Hash char(64) NULL,
        Note nvarchar(200) NULL,
        CheckedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_HrmisPhotos_Checked DEFAULT (SYSUTCDATETIME()),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_HrmisPhotos_Updated DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_HrmisPhotos_Hash' AND object_id = OBJECT_ID(N'dbo.PGR_HrmisPhotos'))
    CREATE INDEX IX_PGR_HrmisPhotos_Hash ON dbo.PGR_HrmisPhotos (Hash) INCLUDE (UpdatedAt);
GO
IF OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NULL
    CREATE TABLE dbo.PGR_UserCertificates (
        UserId int NOT NULL CONSTRAINT PK_PGR_UserCertificates PRIMARY KEY CONSTRAINT FK_PGR_UserCertificates_User FOREIGN KEY REFERENCES dbo.og_users(id),
        Sealed varchar(max) NOT NULL,                       -- 'v2:' + base64(iv + tag + AES-256-GCM(.p12 bytes)), tied to this UserId; never sent to a browser
        Subject nvarchar(300) NOT NULL,                     -- certificate owner (CN); My Profile only accepts a certificate whose name matches the account's name
        Issuer nvarchar(300) NOT NULL CONSTRAINT DF_PGR_UserCertificates_Issuer DEFAULT (N''),
        SerialHex varchar(80) NOT NULL CONSTRAINT DF_PGR_UserCertificates_Serial DEFAULT (''),
        Fingerprint char(64) NOT NULL,                      -- SHA-256 of the certificate (not of the private key)
        ValidFrom date NOT NULL,
        ValidTo date NOT NULL,
        FileName nvarchar(200) NOT NULL CONSTRAINT DF_PGR_UserCertificates_File DEFAULT (N''),
        ByteSize int NOT NULL CONSTRAINT DF_PGR_UserCertificates_Size DEFAULT (0),
        UploadedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_UserCertificates_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_UserCertificates_ValidTo' AND object_id = OBJECT_ID(N'dbo.PGR_UserCertificates'))
    CREATE INDEX IX_PGR_UserCertificates_ValidTo ON dbo.PGR_UserCertificates (ValidTo) INCLUDE (UserId);
GO
IF OBJECT_ID(N'dbo.PGR_DirectoryOffice', N'U') IS NULL
    CREATE TABLE dbo.PGR_DirectoryOffice (
        HrmisId nvarchar(128) NOT NULL CONSTRAINT PK_PGR_DirectoryOffice PRIMARY KEY,
        OfficeAb nvarchar(100) NOT NULL CONSTRAINT CK_PGR_DirectoryOffice_Ab CHECK (LEN(LTRIM(RTRIM(OfficeAb))) > 0),
        SetBy int NOT NULL,
        SetAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_DirectoryOffice_At DEFAULT (SYSUTCDATETIME()));
GO
/* ---------------------------------------------------------------- record that the tables are there */
DECLARE @db sysname = DB_NAME();
IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NULL OR OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL
   OR OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_HrmisPhotos', N'U') IS NULL
   OR OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_DirectoryOffice', N'U') IS NULL
BEGIN
    RAISERROR(N'STOP: not all 9 tables exist in [%s]. Read the messages above (a table that could not be created), then run the script again. Nothing was copied.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'060.tables')
    INSERT dbo.WS_Migrations (KeyName, Note) VALUES (N'060.tables', N'WS_Migrations and the 8 moved tables exist: og_users, PGR_ModuleAccess, PGR_AdminRights, PGR_DocRights, PGR_IdentityMap, PGR_HrmisPhotos, PGR_UserCertificates, PGR_DirectoryOffice.');
GO
/* ---------------------------------------------------------------- the copy: once (marker 060.copied), og_users first, one transaction */
SET XACT_ABORT ON;
DECLARE @db sysname = DB_NAME();
-- the copy is made once. After it the application changes these tables itself (it removes a right, a certificate, an office choice) and takes people the older OG makes later in at their
-- next sign-in as ordinary members: a second copy would bring PGR-OG's old rows back, and those people with PGR-OG's role, Super User and Administration. With 060.copied this batch copies nothing.
DECLARE @done datetime2(3) = (SELECT AppliedAt FROM dbo.WS_Migrations WHERE KeyName = N'060.copied');
IF @done IS NOT NULL
    PRINT N'already copied on ' + CONVERT(nvarchar(30), @done, 121) + N'; people the older OG makes later are added at their next sign-in. Nothing was copied.';
ELSE
BEGIN
    -- a person of PGR-OG who clashes with a DIFFERENT person already here (same HRMIS id or username under another id, or the same id for another HRMIS id) is never merged: the copy stops, nothing is changed
    DECLARE @clash int = (SELECT COUNT(*) FROM [PGR-OG].dbo.og_users s
                          WHERE EXISTS (SELECT 1 FROM dbo.og_users t WHERE (t.id <> s.id AND (t.hrmis_id = s.hrmis_id OR t.username = s.username)) OR (t.id = s.id AND t.hrmis_id <> s.hrmis_id)));
    IF @clash > 0
    BEGIN
        RAISERROR(N'STOP: %d person(s) in PGR-OG clash with a different person already in [%s] (the same HRMIS id or username under another id, or the same id for another HRMIS id). They are never merged. Nothing was copied. Tell the developer.', 16, 1, @clash, @db) WITH NOWAIT;
        SET NOEXEC ON;
        RETURN;
    END
    DECLARE @n int, @total bigint = 0;
    BEGIN TRY
        BEGIN TRANSACTION;
        INSERT dbo.og_users (id, hrmis_id, username, full_name, department, position, role, status, contact, notes, version, created_at, updated_at, last_login_at, login_allowed, is_super_user, admin_access, rights_version, office_ab)
        SELECT s.id, s.hrmis_id, s.username, s.full_name, s.department, s.position, s.role, s.status, s.contact, s.notes, s.version, s.created_at, s.updated_at, s.last_login_at, s.login_allowed, s.is_super_user, s.admin_access, s.rights_version, s.office_ab
        FROM [PGR-OG].dbo.og_users s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.og_users t WHERE t.id = s.id);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  og_users: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        -- the module key tasks is called projects from v4.6.0; a person who already has a projects row keeps it (in PGR-OG or here) and the tasks row is not copied
        INSERT dbo.PGR_ModuleAccess (UserId, ModuleKey, Access, UpdatedBy, UpdatedAt)
        SELECT s.UserId, k.ModuleKey, s.Access, s.UpdatedBy, s.UpdatedAt
        FROM [PGR-OG].dbo.PGR_ModuleAccess s
        CROSS APPLY (SELECT CASE WHEN s.ModuleKey = 'tasks' THEN 'projects' ELSE s.ModuleKey END COLLATE DATABASE_DEFAULT AS ModuleKey) k
        WHERE NOT EXISTS (SELECT 1 FROM [PGR-OG].dbo.PGR_ModuleAccess p WHERE s.ModuleKey = 'tasks' AND p.UserId = s.UserId AND p.ModuleKey = 'projects')
          AND NOT EXISTS (SELECT 1 FROM dbo.PGR_ModuleAccess t WHERE t.UserId = s.UserId AND t.ModuleKey = k.ModuleKey);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_ModuleAccess: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_AdminRights (UserId, RightKey, GrantedBy, GrantedAt)
        SELECT s.UserId, s.RightKey, s.GrantedBy, s.GrantedAt
        FROM [PGR-OG].dbo.PGR_AdminRights s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights t WHERE t.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_AdminRights: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_DocRights (UserId, RightKey, OfficeScope, GrantedBy, GrantedAt)
        SELECT s.UserId, s.RightKey, s.OfficeScope, s.GrantedBy, s.GrantedAt
        FROM [PGR-OG].dbo.PGR_DocRights s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_DocRights t WHERE t.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_DocRights: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_IdentityMap (OgUserId, HrmisId, PortalEmployeeId, DmtsUserId, DmtsUsername, DmtsActive, DmtsOffice, DmtsAdmin, DmtsStatus, Notes, PinnedBy, PinnedAt, CheckedAt, DmtsLegacySuper)
        SELECT s.OgUserId, s.HrmisId, s.PortalEmployeeId, s.DmtsUserId, s.DmtsUsername, s.DmtsActive, s.DmtsOffice, s.DmtsAdmin, s.DmtsStatus, s.Notes, s.PinnedBy, s.PinnedAt, s.CheckedAt, s.DmtsLegacySuper
        FROM [PGR-OG].dbo.PGR_IdentityMap s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_IdentityMap t WHERE t.OgUserId = s.OgUserId);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_IdentityMap: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_HrmisPhotos (UserId, HrmisId, Small, SmallMime, Large, LargeMime, Hash, Note, CheckedAt, UpdatedAt)
        SELECT s.UserId, s.HrmisId, s.Small, s.SmallMime, s.Large, s.LargeMime, s.Hash, s.Note, s.CheckedAt, s.UpdatedAt
        FROM [PGR-OG].dbo.PGR_HrmisPhotos s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_HrmisPhotos t WHERE t.UserId = s.UserId);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_HrmisPhotos: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_UserCertificates (UserId, Sealed, Subject, Issuer, SerialHex, Fingerprint, ValidFrom, ValidTo, FileName, ByteSize, UploadedAt)
        SELECT s.UserId, s.Sealed, s.Subject, s.Issuer, s.SerialHex, s.Fingerprint, s.ValidFrom, s.ValidTo, s.FileName, s.ByteSize, s.UploadedAt
        FROM [PGR-OG].dbo.PGR_UserCertificates s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_UserCertificates t WHERE t.UserId = s.UserId);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_UserCertificates: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        INSERT dbo.PGR_DirectoryOffice (HrmisId, OfficeAb, SetBy, SetAt)
        SELECT s.HrmisId, s.OfficeAb, s.SetBy, s.SetAt
        FROM [PGR-OG].dbo.PGR_DirectoryOffice s
        WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_DirectoryOffice t WHERE t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT);
        SET @n = @@ROWCOUNT; SET @total = @total + @n; PRINT N'  PGR_DirectoryOffice: ' + CONVERT(nvarchar(20), @n) + N' row(s) copied.';

        IF NOT EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'060.copied')
            INSERT dbo.WS_Migrations (KeyName, Note) VALUES (N'060.copied', N'Copied once from PGR-OG (tasks read as projects in PGR_ModuleAccess): ' + CONVERT(nvarchar(20), @total) + N' rows. A later run of 060 copies nothing.');
        COMMIT TRANSACTION;
        PRINT N'Copied ' + CONVERT(nvarchar(20), @total) + N' row(s) in all (rows that were already here are not touched).';
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        DECLARE @err nvarchar(2000) = ERROR_MESSAGE(), @num int = ERROR_NUMBER(), @line int = ERROR_LINE();
        RAISERROR(N'STOP: the copy failed and was rolled back, so nothing was copied (and nothing in PGR-OG was touched). SQL Server error %d at line %d: %s. Fix the cause and run the script again.', 16, 1, @num, @line, @err);
        SET NOEXEC ON;
        RETURN;
    END CATCH
END
GO
IF EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'060.copied')
    PRINT N'060 finished: the tables are in place and the copy is recorded (060.copied). The first time: run 061_pgr_workspace_projects.sql on this database next. Once the workspace_database line is in connection.php, never run 060 or 061 again.';
ELSE
    PRINT N'060 did NOT record 060.copied: the copy has not been made. Read the messages above, then run the script again.';
GO
-- one row per table: rows in PGR-OG, rows here, and the rows of PGR-OG that are not here (by the key of the table; a tasks module key counts as projects)
SELECT N'og_users' AS table_name,
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.og_users) AS rows_in_PGR_OG,
       (SELECT COUNT_BIG(*) FROM dbo.og_users) AS rows_here,
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.og_users s WHERE NOT EXISTS (SELECT 1 FROM dbo.og_users t WHERE t.id = s.id)) AS missing_here
UNION ALL
SELECT N'PGR_ModuleAccess', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_ModuleAccess), (SELECT COUNT_BIG(*) FROM dbo.PGR_ModuleAccess),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_ModuleAccess s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_ModuleAccess t WHERE t.UserId = s.UserId AND t.ModuleKey = CASE WHEN s.ModuleKey = 'tasks' THEN 'projects' ELSE s.ModuleKey END COLLATE DATABASE_DEFAULT))
UNION ALL
SELECT N'PGR_AdminRights', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_AdminRights), (SELECT COUNT_BIG(*) FROM dbo.PGR_AdminRights),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_AdminRights s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights t WHERE t.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT))
UNION ALL
SELECT N'PGR_DocRights', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_DocRights), (SELECT COUNT_BIG(*) FROM dbo.PGR_DocRights),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_DocRights s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_DocRights t WHERE t.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT))
UNION ALL
SELECT N'PGR_IdentityMap', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_IdentityMap), (SELECT COUNT_BIG(*) FROM dbo.PGR_IdentityMap),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_IdentityMap s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_IdentityMap t WHERE t.OgUserId = s.OgUserId))
UNION ALL
SELECT N'PGR_HrmisPhotos', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_HrmisPhotos), (SELECT COUNT_BIG(*) FROM dbo.PGR_HrmisPhotos),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_HrmisPhotos s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_HrmisPhotos t WHERE t.UserId = s.UserId))
UNION ALL
SELECT N'PGR_UserCertificates', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_UserCertificates), (SELECT COUNT_BIG(*) FROM dbo.PGR_UserCertificates),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_UserCertificates s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_UserCertificates t WHERE t.UserId = s.UserId))
UNION ALL
SELECT N'PGR_DirectoryOffice', (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_DirectoryOffice), (SELECT COUNT_BIG(*) FROM dbo.PGR_DirectoryOffice),
       (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.PGR_DirectoryOffice s WHERE NOT EXISTS (SELECT 1 FROM dbo.PGR_DirectoryOffice t WHERE t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT));
GO
GO
SET NOEXEC OFF;   -- after a STOP above this frees the SSMS window for the next script (harmless otherwise)
