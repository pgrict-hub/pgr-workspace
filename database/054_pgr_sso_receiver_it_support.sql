/*
 * PGR-WORKSPACE v4.2.0 — 054_pgr_sso_receiver_it_support.sql        (one-time sign-in from PGR-WORKSPACE to IT Support)
 * RUN ON: the IT SUPPORT database — the one the IT Support website uses (it contains dbo.og_users, dbo.og_meta and dbo.og_tickets; normally [PGR-ITSupport]).
 *         It stops with a plain message on any other database (HRMIS, the PGR-WORKSPACE database, the Tracking System (DMTS) database, the older
 *         OG Workspace database) and changes nothing there. For DMTS and the older OG Workspace use 049_pgr_sso_receiver.sql instead.
 * NEEDS:  nothing else. SAFE: re-runnable; creates two small new tables; drops, deletes, truncates and grants NOTHING; touches no IT Support table.
 *
 * WHAT IT DOES
 *   dbo.pgr_sso_settings  one row: which system this database belongs to ('it_support'), the shared SECRET and an on/off switch.
 *                         The secret is created here by SQL Server (CRYPT_GEN_RANDOM, 64 hex characters) the first time and SHOWN AT THE END of the script.
 *                         Copy it into PGR-WORKSPACE's connection.php:   'sso_secrets' => [ … , 'it_support' => '<the value shown>' ]
 *                         Running the script again never changes the secret (it shows it again). To replace it, set @RotateSecret = 1 below, run, and paste the new value.
 *                         To switch the hand-over off at IT Support:  UPDATE dbo.pgr_sso_settings SET enabled = 0;
 *   dbo.pgr_sso_used      the ticket ids already used (a ticket works once). The IT Support website adds a row for every ticket and removes rows older than six hours.
 *
 * THE ONE CHANGE TO AN EXISTING OBJECT: if 049_pgr_sso_receiver.sql was once run on this database by mistake (it would have marked it 'og'), the
 * CHECK constraint CK_pgr_sso_settings_audience of that one small table (created by PGR-WORKSPACE, not by IT Support) is replaced by one that also
 * allows 'it_support', and the row is marked 'it_support'. No row is deleted and the secret is kept.
 *
 * AFTER IT: copy sso_receivers\it_support\pgr_sso.php into the IT Support folder (next to its index.php) and put the secret into PGR-WORKSPACE's connection.php.
 * IT Support's SQL login needs SELECT on dbo.pgr_sso_settings and SELECT, INSERT, DELETE on dbo.pgr_sso_used — it normally has them already through its
 * database roles; this script does not grant anything.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @db sysname = DB_NAME();
DECLARE @hrmis bit = CASE WHEN OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @pgr bit = CASE WHEN OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL OR OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @dmts bit = CASE WHEN OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.users', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @og bit = CASE WHEN OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @its bit = CASE WHEN @og = 1 AND OBJECT_ID(N'dbo.og_tickets', N'U') IS NOT NULL THEN 1 ELSE 0 END;
IF @hrmis = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the HRMIS database. HRMIS is read only for PGR-WORKSPACE: no script is ever run on it. Select the IT Support database (dbo.og_users, dbo.og_meta, dbo.og_tickets) and run again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @pgr = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE database (it has the PGR_ access-rights tables). Run 054_pgr_sso_receiver_it_support.sql on the IT Support database instead. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @dmts = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database (dbo.tickets). Its hand-over is set up by 049_pgr_sso_receiver.sql. Run 054 on the IT Support database instead. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @og = 1 AND @its = 0
BEGIN
    RAISERROR(N'STOP: [%s] is the older OG Workspace database (dbo.og_users without dbo.og_tickets). Its hand-over is set up by 049_pgr_sso_receiver.sql. Run 054 on the IT Support database instead. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @its = 0
BEGIN
    RAISERROR(N'STOP: [%s] is not the IT Support database (dbo.og_users, dbo.og_meta, dbo.og_tickets). Select the database the IT Support website uses (normally [PGR-ITSupport]) and run again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'054_pgr_sso_receiver_it_support.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NULL
    CREATE TABLE dbo.pgr_sso_settings (
        id         tinyint      NOT NULL CONSTRAINT PK_pgr_sso_settings PRIMARY KEY,
        audience   varchar(10)  NOT NULL,
        secret     varchar(128) NOT NULL,
        enabled    bit          NOT NULL CONSTRAINT DF_pgr_sso_settings_enabled DEFAULT (1),
        created_at datetime2(0) NOT NULL CONSTRAINT DF_pgr_sso_settings_created DEFAULT (SYSUTCDATETIME()),
        rotated_at datetime2(0) NULL,
        CONSTRAINT CK_pgr_sso_settings_one CHECK (id = 1),
        CONSTRAINT CK_pgr_sso_settings_audience CHECK (audience IN ('dmts', 'og', 'it_support')),
        CONSTRAINT CK_pgr_sso_settings_secret CHECK (LEN(secret) >= 32)
    );
GO
/* 049 run here by mistake: its audience rule allows only 'dmts' and 'og'. Replace that one CHECK constraint (no row is touched by this step). */
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL
   AND EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_pgr_sso_settings_audience' AND parent_object_id = OBJECT_ID(N'dbo.pgr_sso_settings') AND definition NOT LIKE N'%it[_]support%')
BEGIN
    EXEC sys.sp_executesql N'ALTER TABLE dbo.pgr_sso_settings DROP CONSTRAINT CK_pgr_sso_settings_audience;';
    EXEC sys.sp_executesql N'ALTER TABLE dbo.pgr_sso_settings WITH CHECK ADD CONSTRAINT CK_pgr_sso_settings_audience CHECK (audience IN (''dmts'', ''og'', ''it_support''));';
    PRINT N'The audience rule of dbo.pgr_sso_settings now allows it_support (049 had been run on this database).';
END
GO
IF OBJECT_ID(N'dbo.pgr_sso_used', N'U') IS NULL
    CREATE TABLE dbo.pgr_sso_used (
        jti        char(32)      NOT NULL CONSTRAINT PK_pgr_sso_used PRIMARY KEY,
        used_at    datetime2(0)  NOT NULL CONSTRAINT DF_pgr_sso_used_at DEFAULT (SYSUTCDATETIME()),
        expires_at datetime2(0)  NOT NULL,
        username   nvarchar(150) NULL,
        ip         varchar(64)   NULL
    );
GO
IF OBJECT_ID(N'dbo.pgr_sso_used', N'U') IS NOT NULL AND NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_pgr_sso_used_expires' AND object_id = OBJECT_ID(N'dbo.pgr_sso_used'))
    CREATE INDEX IX_pgr_sso_used_expires ON dbo.pgr_sso_used (expires_at);
GO
/* The secret. Set @RotateSecret = 1 only to REPLACE it (then paste the new value into PGR-WORKSPACE's connection.php). */
DECLARE @RotateSecret bit = 0;
DECLARE @new varchar(64) = LOWER(CONVERT(varchar(64), CRYPT_GEN_RANDOM(32), 2));
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL
BEGIN
    IF NOT EXISTS (SELECT 1 FROM dbo.pgr_sso_settings)
        INSERT dbo.pgr_sso_settings (id, audience, secret) VALUES (1, 'it_support', @new);
    ELSE IF @RotateSecret = 1
        UPDATE dbo.pgr_sso_settings SET secret = @new, audience = 'it_support', rotated_at = SYSUTCDATETIME() WHERE id = 1;
    ELSE IF EXISTS (SELECT 1 FROM dbo.pgr_sso_settings WHERE audience <> 'it_support')
        UPDATE dbo.pgr_sso_settings SET audience = 'it_support' WHERE id = 1;
END
GO
PRINT N'054 finished. Copy the value below into PGR-WORKSPACE connection.php (see the column "Config line"). Keep it private: anyone who has it can create sign-in tickets for IT Support.';
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL
    EXEC (N'SELECT audience AS [System], secret AS [Secret (copy into PGR-WORKSPACE connection.php)], CASE WHEN enabled = 1 THEN N''on'' ELSE N''OFF'' END AS [Hand-over],
        N''Config line: '''''' + audience + N'''''' => '''''' + secret + N'''''','' AS [Config line (goes inside sso_secrets)] FROM dbo.pgr_sso_settings;');
GO
