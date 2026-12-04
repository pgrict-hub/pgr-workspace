/*
 * PGR-WORKSPACE v4.1.0 — 050_pgr_leave_credits_by_type.sql        (leave credits by type, the leave card, monthly posting)
 * RUN ON: the Tracking System (DMTS) database — connection.php 'dmts_database', normally [PGR-DMTS] — AFTER 045.
 * SAFE:   re-runnable. Adds columns, tables and indexes only. Nothing is dropped, truncated or deleted, and no leave balance,
 *         grant, request or history row is changed. HRMIS is not touched.
 *
 * WHAT IT DOES
 *   1. dbo.portal_credits gets four columns:
 *        earned_through     the last month (YYYY-MM) whose +1.25 Vacation / +1.25 Sick Leave the balance already includes.
 *                           Left empty for existing balances (the old balance date cannot tell it: approvals and edits
 *                           moved it): HR sets it once per balance in Leave → Leave balances; until then that balance is not
 *                           posted monthly (the screen and 051 list them).
 *        solo_parent_until  the Solo Parent ID's valid-until date (empty = not a solo parent).
 *        year_opened        the last year whose yearly credits (Forced, Special Privilege, Wellness, Solo Parent) were posted.
 *        cert_version       the counter an HR certification is bound to. Set once to the current version, so every
 *                           certification made before this update stays valid.
 *   2. dbo.portal_credit_ledger    the leave card: one line for every credit and debit of every leave type (opening balance,
 *                                  monthly earning, tardiness, yearly credit, lapse, HR grant or correction, leave used,
 *                                  leave restored). A filtered unique index makes sure a month or a year is posted once.
 *   3. dbo.portal_credit_periods   each monthly posting and each yearly run, who started it and when it finished;
 *      dbo.portal_credit_post_exceptions  the days without pay and tardiness minutes HR enters for a month before posting it.
 *   4. the one-time steps are recorded in dbo.portal_workflow_migrations, so a re-run never repeats them.
 * THEN: copy the v4.1.0 files. 051_check_leave_credits.sql only reads.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @db sysname = DB_NAME();
IF OBJECT_ID(N'dbo.tickets', N'U') IS NULL OR OBJECT_ID(N'dbo.users', N'U') IS NULL OR OBJECT_ID(N'dbo.ticket_history', N'U') IS NULL
BEGIN
    IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE (OG) database. Run this script on the Tracking System (DMTS) database (connection.php ''dmts_database''). Nothing was changed.', 16, 1, @db);
    ELSE
        RAISERROR(N'STOP: database [%s] has no dbo.tickets / dbo.users / dbo.ticket_history. Select the Tracking System (DMTS) database (connection.php ''dmts_database'') and run again. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
ELSE IF OBJECT_ID(N'dbo.portal_credits', N'U') IS NULL OR COL_LENGTH(N'dbo.portal_credits', N'additional_credits') IS NULL OR OBJECT_ID(N'dbo.portal_workflow_migrations', N'U') IS NULL
BEGIN
    RAISERROR(N'STOP: Leave and Travel are not installed on [%s] yet. Run 045_pgr_leave_travel_dmts.sql on this database first, then this script. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'050_pgr_leave_credits_by_type.sql on database [' + DB_NAME() + N']';
GO

/* ============================================================ 1. four columns on dbo.portal_credits (only where missing) */
IF COL_LENGTH(N'dbo.portal_credits', N'earned_through') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits ADD earned_through char(7) NULL;';
IF COL_LENGTH(N'dbo.portal_credits', N'solo_parent_until') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits ADD solo_parent_until date NULL;';
IF COL_LENGTH(N'dbo.portal_credits', N'year_opened') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits ADD year_opened int NULL;';
IF COL_LENGTH(N'dbo.portal_credits', N'cert_version') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits ADD cert_version int NOT NULL CONSTRAINT DF_portal_credits_cert_version DEFAULT 1;';
GO
/* certifications made before this update were bound to the balance version: start the new counter there, once */
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'credit_cert_version_v410')
BEGIN
    BEGIN TRANSACTION;
    EXEC sys.sp_executesql N'UPDATE dbo.portal_credits SET cert_version = version;';
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('credit_cert_version_v410', N'portal_credits.cert_version started at each balance''s version (existing HR certifications stay valid).');
    COMMIT TRANSACTION;
END
GO
/* The month a balance already includes is NOT guessed from the balance date: v4.0.x moved that date to the day of every approval
   and every edit. Existing balances start without it; HR sets "Earnings included up to" in each balance (Leave → Leave balances),
   and until then that balance is left out of the monthly posting (the screen and 051 list them). */
GO
IF OBJECT_ID(N'dbo.CK_portal_credits_earned_through', N'C') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits WITH CHECK ADD CONSTRAINT CK_portal_credits_earned_through CHECK (earned_through IS NULL OR earned_through LIKE ''[12][0-9][0-9][0-9]-[01][0-9]'');';
GO

/* ============================================================ 2. the leave card */
IF OBJECT_ID(N'dbo.portal_credit_ledger', N'U') IS NULL
    CREATE TABLE dbo.portal_credit_ledger (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_credit_ledger PRIMARY KEY,
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_credit_ledger_emp REFERENCES dbo.portal_employees(id),
        leave_type nvarchar(100) NOT NULL,
        credit_id char(36) NULL,
        event varchar(12) NOT NULL CONSTRAINT CK_portal_credit_ledger_event CHECK (event IN ('opening', 'earned', 'tardiness', 'yearly', 'lapsed', 'granted', 'adjusted', 'used', 'restored')),
        days decimal(10,3) NOT NULL,
        balance_after decimal(10,3) NOT NULL,
        period varchar(7) NULL,
        reference nvarchar(100) NULL,
        request_id int NULL CONSTRAINT FK_portal_credit_ledger_req REFERENCES dbo.portal_requests(id),
        note nvarchar(500) NOT NULL CONSTRAINT DF_portal_credit_ledger_note DEFAULT N'',
        actor_id nvarchar(80) NULL,
        created_at datetime2 NOT NULL CONSTRAINT DF_portal_credit_ledger_at DEFAULT SYSUTCDATETIME());
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_credit_ledger_once' AND object_id = OBJECT_ID(N'dbo.portal_credit_ledger'))
    CREATE UNIQUE INDEX UX_portal_credit_ledger_once ON dbo.portal_credit_ledger(employee_id, event, period, leave_type) WHERE period IS NOT NULL;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_credit_ledger_emp' AND object_id = OBJECT_ID(N'dbo.portal_credit_ledger'))
    CREATE INDEX IX_portal_credit_ledger_emp ON dbo.portal_credit_ledger(employee_id, id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_credit_ledger_type' AND object_id = OBJECT_ID(N'dbo.portal_credit_ledger'))
    CREATE INDEX IX_portal_credit_ledger_type ON dbo.portal_credit_ledger(employee_id, leave_type, id);
GO

/* ============================================================ 3. posting runs */
IF OBJECT_ID(N'dbo.portal_credit_periods', N'U') IS NULL
    CREATE TABLE dbo.portal_credit_periods (
        kind varchar(10) NOT NULL CONSTRAINT CK_portal_credit_periods_kind CHECK (kind IN ('monthly', 'yearly')),
        period varchar(7) NOT NULL,
        started_at datetime2 NOT NULL CONSTRAINT DF_portal_credit_periods_at DEFAULT SYSUTCDATETIME(),
        started_by nvarchar(80) NULL,
        done_at datetime2 NULL,
        employees int NOT NULL CONSTRAINT DF_portal_credit_periods_n DEFAULT 0,
        CONSTRAINT PK_portal_credit_periods PRIMARY KEY (kind, period));
GO

/* ============================================================ 3b. the exceptions HR enters for a month before it is posted (days without pay, tardiness),
   kept here so two HR officers can share the work and an interrupted posting keeps them */
IF OBJECT_ID(N'dbo.portal_credit_post_exceptions', N'U') IS NULL
    CREATE TABLE dbo.portal_credit_post_exceptions (
        period varchar(7) NOT NULL,
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_credit_postx_emp REFERENCES dbo.portal_employees(id),
        lwop_half int NOT NULL CONSTRAINT CK_portal_credit_postx_lwop CHECK (lwop_half BETWEEN 0 AND 60),
        minutes int NOT NULL CONSTRAINT CK_portal_credit_postx_min CHECK (minutes BETWEEN 0 AND 9999),
        entered_by nvarchar(80) NOT NULL,
        entered_at datetime2 NOT NULL CONSTRAINT DF_portal_credit_postx_at DEFAULT SYSUTCDATETIME(),
        CONSTRAINT PK_portal_credit_post_exceptions PRIMARY KEY (period, employee_id));
GO

/* ============================================================ 4. record and report */
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'leave_credits_v410')
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('leave_credits_v410', N'v4.1.0 leave credits by type: leave card, monthly posting, yearly credits.');
GO
EXEC (N'
SELECT N''050 result'' AS [check],
       (SELECT COUNT(*) FROM dbo.portal_credits WHERE deleted = 0) AS balances_on_file,
       (SELECT COUNT(*) FROM dbo.portal_credits WHERE deleted = 0 AND earned_through IS NULL) AS without_earnings_month,
       (SELECT MIN(earned_through) FROM dbo.portal_credits WHERE deleted = 0) AS oldest_earnings_month,
       (SELECT COUNT(*) FROM dbo.portal_credit_ledger) AS leave_card_lines;');
PRINT N'Done. Copy the v4.1.0 files, then open Leave. HR posts each month''s credits in Leave → Leave balances; the yearly credits post themselves the first time Leave is opened in a new year.';
GO
