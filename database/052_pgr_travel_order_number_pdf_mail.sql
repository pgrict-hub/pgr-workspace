/*
 * PGR-WORKSPACE v4.1.1 — 052_pgr_travel_order_number_pdf_mail.sql   (the Travel Order: monthly number, saved PDF, email log)
 * RUN ON: the Tracking System (DMTS) database — connection.php 'dmts_database', normally [PGR-DMTS] — AFTER 045.
 * SAFE:   re-runnable. Adds columns, tables, constraints and indexes only. Nothing is dropped, truncated or deleted, and no
 *         request, Travel Order or history row is changed. HRMIS is not touched.
 *
 * WHAT IT DOES
 *   1. dbo.portal_travel_orders gets three columns (empty for the Travel Orders issued before v4.1.1, which keep their
 *      TO-YYYY-NNNN number and their printout):
 *        order_month  the month of issue (1–12)
 *        month_seq    the number within that month: 11-001, 11-002 … starting again at 001 every month
 *        printed_no   the number printed on the Travel Order, e.g. 11-001
 *      A filtered unique index makes sure a number is used once per year and month.
 *   2. dbo.portal_travel_order_month_seq   the counter of each month's numbers.
 *   3. dbo.portal_travel_order_files       the Travel Order PDF, made once when the Governor approves (digitally signed when the
 *                                          Governor's PNPKI certificate is on file in Job Orders). It is the emailed and printed copy.
 *   4. dbo.portal_travel_order_mail        one line per email attempt (sent, failed, email switched off, no email in HRMIS).
 * THEN: copy the v4.1.1 files. 053_check_travel_orders.sql only reads.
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
ELSE IF OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NULL OR OBJECT_ID(N'dbo.portal_travel_order_seq', N'U') IS NULL OR OBJECT_ID(N'dbo.portal_workflow_migrations', N'U') IS NULL
BEGIN
    RAISERROR(N'STOP: Leave and Travel are not installed on [%s] yet. Run 045_pgr_leave_travel_dmts.sql on this database first, then this script. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'052_pgr_travel_order_number_pdf_mail.sql on database [' + DB_NAME() + N']';
GO

/* ============================================================ 1. the monthly number on dbo.portal_travel_orders (only where missing) */
IF COL_LENGTH(N'dbo.portal_travel_orders', N'order_month') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders ADD order_month tinyint NULL;';
IF COL_LENGTH(N'dbo.portal_travel_orders', N'month_seq') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders ADD month_seq int NULL;';
IF COL_LENGTH(N'dbo.portal_travel_orders', N'printed_no') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders ADD printed_no nvarchar(20) NULL;';
GO
IF OBJECT_ID(N'dbo.CK_portal_travel_orders_month', N'C') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders WITH CHECK ADD CONSTRAINT CK_portal_travel_orders_month CHECK (order_month IS NULL OR order_month BETWEEN 1 AND 12);';
IF OBJECT_ID(N'dbo.CK_portal_travel_orders_month_seq', N'C') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders WITH CHECK ADD CONSTRAINT CK_portal_travel_orders_month_seq CHECK (month_seq IS NULL OR month_seq >= 1);';
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_travel_orders_month' AND object_id = OBJECT_ID(N'dbo.portal_travel_orders'))
    EXEC sys.sp_executesql N'CREATE UNIQUE INDEX UX_portal_travel_orders_month ON dbo.portal_travel_orders(order_year, order_month, month_seq) WHERE month_seq IS NOT NULL;';
GO

/* ============================================================ 2. the counter of each month's numbers */
IF OBJECT_ID(N'dbo.portal_travel_order_month_seq', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_order_month_seq (
        order_year int NOT NULL,
        order_month tinyint NOT NULL CONSTRAINT CK_portal_travel_order_month_seq_m CHECK (order_month BETWEEN 1 AND 12),
        last_seq int NOT NULL CONSTRAINT CK_portal_travel_order_month_seq_n CHECK (last_seq >= 0),
        CONSTRAINT PK_portal_travel_order_month_seq PRIMARY KEY (order_year, order_month));
GO

/* ============================================================ 3. the Travel Order PDF (made once, never replaced) */
IF OBJECT_ID(N'dbo.portal_travel_order_files', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_order_files (
        order_id int NOT NULL CONSTRAINT PK_portal_travel_order_files PRIMARY KEY CONSTRAINT FK_portal_travel_order_files_order REFERENCES dbo.portal_travel_orders(id),
        pdf varbinary(max) NOT NULL,
        byte_size int NOT NULL,
        sha256 char(64) NOT NULL,
        signed bit NOT NULL CONSTRAINT DF_portal_travel_order_files_signed DEFAULT 0,
        signer nvarchar(200) NOT NULL CONSTRAINT DF_portal_travel_order_files_signer DEFAULT N'',
        cert_serial nvarchar(100) NOT NULL CONSTRAINT DF_portal_travel_order_files_serial DEFAULT N'',
        made_at datetime2 NOT NULL CONSTRAINT DF_portal_travel_order_files_at DEFAULT SYSUTCDATETIME(),
        made_by nvarchar(150) NOT NULL CONSTRAINT DF_portal_travel_order_files_by DEFAULT N'');
GO

/* ============================================================ 4. the email log: one line per attempt */
IF OBJECT_ID(N'dbo.portal_travel_order_mail', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_order_mail (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_travel_order_mail PRIMARY KEY,
        order_id int NOT NULL CONSTRAINT FK_portal_travel_order_mail_order REFERENCES dbo.portal_travel_orders(id),
        to_address nvarchar(320) NULL,
        result varchar(10) NOT NULL CONSTRAINT CK_portal_travel_order_mail_result CHECK (result IN ('sending', 'sent', 'failed', 'off', 'no_email')),
        detail nvarchar(300) NOT NULL CONSTRAINT DF_portal_travel_order_mail_detail DEFAULT N'',
        auto bit NOT NULL CONSTRAINT DF_portal_travel_order_mail_auto DEFAULT 0,
        by_id nvarchar(150) NOT NULL,
        by_name nvarchar(310) NOT NULL,
        attempted_at datetime2 NOT NULL CONSTRAINT DF_portal_travel_order_mail_at DEFAULT SYSUTCDATETIME(),
        finished_at datetime2 NULL);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_travel_order_mail_order' AND object_id = OBJECT_ID(N'dbo.portal_travel_order_mail'))
    CREATE INDEX IX_portal_travel_order_mail_order ON dbo.portal_travel_order_mail(order_id, id DESC);
GO

/* ============================================================ 5. record and report */
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'travel_order_v411')
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('travel_order_v411', N'v4.1.1 Travel Order: monthly number MM-NNN, saved PDF (PNPKI when on file), email log.');
GO
EXEC (N'
SELECT N''052 result'' AS [check],
       (SELECT COUNT(*) FROM dbo.portal_travel_orders) AS travel_orders_on_file,
       (SELECT COUNT(*) FROM dbo.portal_travel_orders WHERE printed_no IS NULL) AS earlier_orders_keeping_their_number,
       (SELECT COUNT(*) FROM dbo.portal_travel_order_files) AS saved_pdfs,
       (SELECT COUNT(*) FROM dbo.portal_travel_order_mail) AS email_attempts;');
PRINT N'Done. Copy the v4.1.1 files. The next Travel Order the Governor approves gets this month''s number (for example 11-001) and is emailed to the applicant''s HRMIS address.';
GO
