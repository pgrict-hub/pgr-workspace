/*
 * PGR-WORKSPACE v4.0.5 — 043_pgr_open_signin_hrmis_photos.sql     (open sign-in, profile pictures from the HRMIS login)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * NEEDS:  040_pgr_access_rights.sql (already run in phase 1).
 * SAFE:   re-runnable; adds only what is missing; drops, deletes and truncates nothing. Nothing is granted to anybody.
 *         It touches only the PGR-WORKSPACE database. The HRMIS database is never changed (no script of this release runs there).
 *
 * WHAT IT DOES
 *   A. Open sign-in (once; recorded in dbo.PGR_Migrations as 043.open_sign_in), for accounts that were ACTIVE but had
 *      sign-in switched off (the switch is gone in 4.0.4):
 *        - an ordinary account gets sign-in back (og_users.login_allowed = 1), so it appears in Chats, Tasks and the
 *          people lists at once;
 *        - a Super User or administrator account is shown as Inactive instead (status = 'inactive'), so it is not
 *          unblocked with its rights by a later save in Users & Access Rights; if the person signs in, it becomes an
 *          ordinary user (see the README).
 *      Inactive and archived accounts are not changed. From 4.0.4 the application itself lets every HRMIS account
 *      sign in; this step only tidies old rows. All of it is one transaction: on an error nothing is changed or recorded.
 *   B. dbo.PGR_HrmisPhotos     the picture of each person as the HRMIS login procedure returned it at the person's sign-in
 *                              (a small one for avatars, a larger one for the profile card), when it was last checked, and why
 *                              there is none (no picture in HRMIS, …)
 *      (v4.0.4 also created dbo.PGR_HrmisPhotoRun, a one-row table for a background refresh that no longer exists. This script
 *       does not create it any more; where it already exists it is simply left alone and unused. Nothing is dropped.)
 *
 * WRONG DATABASE: the first check stops the script with one STOP line and changes nothing. Statements that name a column
 * this script relies on run as dynamic SQL, so they are never compiled on a database where the script stopped.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO

/* ---------------------------------------------------------------- preflight */
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 043_pgr_open_signin_hrmis_photos.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the HRMIS database. Run 043_pgr_open_signin_hrmis_photos.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the PGR-WORKSPACE (OG) database (no dbo.og_users / dbo.og_meta). Select the database in connection.php ''database''. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
IF COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NULL OR COL_LENGTH(N'dbo.og_users', N'admin_access') IS NULL OR COL_LENGTH(N'dbo.og_users', N'login_allowed') IS NULL
BEGIN
    RAISERROR(N'STOP: run 040_pgr_access_rights.sql on this database first (dbo.og_users has no is_super_user / admin_access columns). Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'043_pgr_open_signin_hrmis_photos.sql on database [' + DB_NAME() + N']';
GO

/* ---------------------------------------------------------------- A. open sign-in (once) */
IF OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL
    CREATE TABLE dbo.PGR_Migrations (
        KeyName nvarchar(100) NOT NULL CONSTRAINT PK_PGR_Migrations PRIMARY KEY,
        AppliedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_Migrations_At DEFAULT (SYSUTCDATETIME()),
        Detail nvarchar(1000) NOT NULL CONSTRAINT DF_PGR_Migrations_Detail DEFAULT (N''));
GO
SET XACT_ABORT ON;
GO
IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'043.open_sign_in')
BEGIN
    DECLARE @n int = 0, @e int = 0;
    BEGIN TRY
        BEGIN TRANSACTION;
        EXEC sys.sp_executesql N'UPDATE dbo.og_users SET login_allowed = 1, version = version + 1, updated_at = SYSUTCDATETIME()
            WHERE status = N''active'' AND login_allowed = 0 AND role <> N''super_admin'' AND is_super_user = 0 AND admin_access = 0;
            SET @count = @@ROWCOUNT;', N'@count int OUTPUT', @count = @n OUTPUT;
        EXEC sys.sp_executesql N'UPDATE dbo.og_users SET status = N''inactive'', version = version + 1, updated_at = SYSUTCDATETIME()
            WHERE status = N''active'' AND login_allowed = 0 AND (role = N''super_admin'' OR is_super_user = 1 OR admin_access = 1);
            SET @count = @@ROWCOUNT;', N'@count int OUTPUT', @count = @e OUTPUT;
        INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N'043.open_sign_in', N'Open sign-in: ' + CAST(@n AS nvarchar(20)) + N' active ordinary account(s) had sign-in switched back on; '
            + CAST(@e AS nvarchar(20)) + N' active Super User / administrator account(s) with sign-in off are now shown as Inactive. Other accounts were not changed.');
        COMMIT TRANSACTION;
        PRINT N'Open sign-in: ' + CAST(@n AS nvarchar(20)) + N' active ordinary account(s) can sign in again; ' + CAST(@e AS nvarchar(20)) + N' Super User / administrator account(s) with sign-in off are now Inactive.';
    END TRY
    BEGIN CATCH
        IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
        PRINT N'Open sign-in step failed and changed nothing (it runs again next time). The error follows:';
        THROW;
    END CATCH
END
ELSE PRINT N'Open sign-in: already done earlier (nothing changed now).';
GO

/* ---------------------------------------------------------------- B. HRMIS pictures */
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
-- the list of picture versions (read on every chat-list change) uses this narrow index instead of the picture rows
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_HrmisPhotos_Hash' AND object_id = OBJECT_ID(N'dbo.PGR_HrmisPhotos'))
    CREATE INDEX IX_PGR_HrmisPhotos_Hash ON dbo.PGR_HrmisPhotos (Hash) INCLUDE (UpdatedAt);
GO

/* ---------------------------------------------------------------- C. record and summary */
IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'043.installed')
    INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N'043.installed', N'HRMIS picture table added (PGR_HrmisPhotos).');
GO
EXEC sys.sp_executesql N'SELECT N''HRMIS picture table present (of 1)'' AS [check], (SELECT COUNT(*) FROM sys.tables WHERE name = N''PGR_HrmisPhotos'') AS [count]
UNION ALL SELECT N''People with an HRMIS picture kept so far (at their sign-in)'', (SELECT COUNT(*) FROM dbo.PGR_HrmisPhotos WHERE Hash IS NOT NULL)
UNION ALL SELECT N''Active accounts'', (SELECT COUNT(*) FROM dbo.og_users WHERE status = N''active'')
UNION ALL SELECT N''Active accounts with sign-in still off (become ordinary users at their next sign-in)'', (SELECT COUNT(*) FROM dbo.og_users WHERE status = N''active'' AND login_allowed = 0)
UNION ALL SELECT N''Inactive or archived accounts (become Active, as ordinary users, if they sign in)'', (SELECT COUNT(*) FROM dbo.og_users WHERE status <> N''active'');';
GO
