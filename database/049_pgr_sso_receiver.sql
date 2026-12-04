/*
 * PGR-WORKSPACE v4.0.7 — 049_pgr_sso_receiver.sql          (one-time sign-in from PGR-WORKSPACE to DMTS and to the older OG Workspace)
 * RUN ON: (1) the Tracking System (DMTS) database — the one the DMTS website track.romblon.com.ph uses (it contains dbo.tickets and dbo.users);
 *         (2) the OLDER OG WORKSPACE database — the one the website romblon.com.ph/og uses (it contains dbo.og_users and dbo.og_meta).
 *         Run it ONCE ON EACH, one after the other (select the database, then run). It stops with a plain message on any other database
 *         (the PGR-WORKSPACE database, the HRMIS database, or one that is neither) and changes nothing there.
 * v4.2.0: it now also refuses the IT Support database (dbo.og_tickets): IT Support is set up by 054_pgr_sso_receiver_it_support.sql. Nothing else
 *         changed: there is no need to run 049 again where it already ran.
 * NEEDS:  nothing else. SAFE: re-runnable; creates only two small new tables; drops, deletes, truncates and grants NOTHING; touches no existing table.
 *
 * WHAT IT DOES
 *   dbo.pgr_sso_settings  one row: which system this database belongs to ('dmts' or 'og'), the shared SECRET and an on/off switch.
 *                         The secret is created here by SQL Server (CRYPT_GEN_RANDOM, 64 hex characters) the first time and SHOWN AT THE END of the script.
 *                         Copy it into PGR-WORKSPACE's connection.php:   'sso_secrets' => ['dmts' => '<the value shown on the DMTS database>', 'og' => '<the value shown on the OG database>']
 *                         Running the script again never changes the secret (it shows it again). To replace it, set @RotateSecret = 1 below, run, and paste the new value.
 *                         To switch the hand-over off at the receiving system:  UPDATE dbo.pgr_sso_settings SET enabled = 0;
 *   dbo.pgr_sso_used      the ticket ids already used (a ticket works once). The receiving website adds a row for every ticket and removes rows older than six hours.
 *
 * AFTER IT: copy pgr_sso.php into the website folder (see README_SSO_RECEIVERS.md) and put the secret into PGR-WORKSPACE's connection.php.
 * The website's SQL login needs SELECT on dbo.pgr_sso_settings and SELECT, INSERT, DELETE on dbo.pgr_sso_used — it normally has them already through its
 * database roles; this script does not grant anything.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @dmts bit = CASE WHEN OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.users', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @og bit = CASE WHEN OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @pgr bit = CASE WHEN OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL OR OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @hrmis bit = CASE WHEN OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @its bit = CASE WHEN @og = 1 AND OBJECT_ID(N'dbo.og_tickets', N'U') IS NOT NULL THEN 1 ELSE 0 END;   -- v4.2.0: the IT Support database also has og_users and og_meta
DECLARE @db sysname = DB_NAME();
IF @hrmis = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the HRMIS database. HRMIS is read only for PGR-WORKSPACE: no script is ever run on it. Select the Tracking System (DMTS) database or the older OG Workspace database. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @pgr = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE database (it has the PGR_ access-rights tables). Run 049_pgr_sso_receiver.sql on the Tracking System (DMTS) database and on the OLDER OG Workspace database instead. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @its = 1
BEGIN
    RAISERROR(N'STOP: [%s] is the IT Support database. Run 054_pgr_sso_receiver_it_support.sql there instead. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @dmts = 1 AND @og = 1
BEGIN
    RAISERROR(N'STOP: [%s] has both the DMTS tables and the OG Workspace tables, so the script cannot tell which website it is for. Ask IT which website uses this database. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
ELSE IF @dmts = 0 AND @og = 0
BEGIN
    RAISERROR(N'STOP: [%s] is neither the Tracking System (DMTS) database (dbo.tickets, dbo.ticket_history, dbo.users) nor the older OG Workspace database (dbo.og_users, dbo.og_meta). Select the right database and run again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'049_pgr_sso_receiver.sql on database [' + DB_NAME() + N']';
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
        CONSTRAINT CK_pgr_sso_settings_audience CHECK (audience IN ('dmts', 'og')),
        CONSTRAINT CK_pgr_sso_settings_secret CHECK (LEN(secret) >= 32)
    );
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
DECLARE @aud varchar(10) = CASE WHEN OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL THEN 'dmts' ELSE 'og' END;
DECLARE @new varchar(64) = LOWER(CONVERT(varchar(64), CRYPT_GEN_RANDOM(32), 2));
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL
BEGIN
    IF NOT EXISTS (SELECT 1 FROM dbo.pgr_sso_settings)
        INSERT dbo.pgr_sso_settings (id, audience, secret) VALUES (1, @aud, @new);
    ELSE IF @RotateSecret = 1
        UPDATE dbo.pgr_sso_settings SET secret = @new, audience = @aud, rotated_at = SYSUTCDATETIME() WHERE id = 1;
    ELSE IF EXISTS (SELECT 1 FROM dbo.pgr_sso_settings WHERE audience <> @aud)
        UPDATE dbo.pgr_sso_settings SET audience = @aud WHERE id = 1;
END
GO
PRINT N'049 finished. Copy the value below into PGR-WORKSPACE connection.php (see the line after "Config line"). Keep it private: anyone who has it can create sign-in tickets for this website.';
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL
    EXEC (N'SELECT audience AS [System], secret AS [Secret (copy into PGR-WORKSPACE connection.php)], CASE WHEN enabled = 1 THEN N''on'' ELSE N''OFF'' END AS [Hand-over],
        N''Config line: '''''' + audience + N'''''' => '''''' + secret + N'''''','' AS [Config line (goes inside sso_secrets)] FROM dbo.pgr_sso_settings;');
GO
