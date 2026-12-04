/*
 * PGR-WORKSPACE v4.3.0 — 055_pgr_group_travel_dmts.sql   (group travel: one request for several employees, one Travel Order for several requests)
 * RUN ON: the Tracking System (DMTS) database — connection.php 'dmts_database', normally [PGR-DMTS] — AFTER 052.
 *         Run it BEFORE copying the v4.3.0 files (it can be run again at any time).
 * SAFE:   re-runnable. Adds two tables and their indexes. No row is changed or deleted, and no table is dropped.
 *         ONE change to an existing object (stated here on purpose):
 *           dbo.portal_travel_orders.request_id is UNIQUE today (constraint UQ_portal_travel_orders_req), so a request can only
 *           ever have one Travel Order. When a traveller or a request drops out of an order, v4.3.0 voids that order (it is kept)
 *           and issues a NEW order for the others, so a request can then have a voided order AND a new one.
 *           The constraint is replaced by the filtered unique index UX_portal_travel_orders_req_issued (request_id WHERE
 *           status = 'issued'): a request still has at most ONE valid order. The column keeps its foreign key.
 *           The swap runs in one transaction: either both happen or neither.
 *         HRMIS is not touched.
 *
 * WHAT IT DOES
 *   1. dbo.portal_request_travellers       the travellers of a request filed for several employees (none = a request for the
 *                                          applicant alone, as before). A removed traveller keeps the row (removed_at).
 *   2. dbo.portal_travel_order_requests    which requests one Travel Order covers (one row each; is_main = the request whose
 *                                          purpose the order prints). active = 0 once that order is voided. A request is in at
 *                                          most one valid order (filtered unique index).
 *   3. the constraint swap described above.
 *   4. one link row for every Travel Order already on file (recorded as migration group_travel_v430).
 * THEN: copy the v4.3.0 files. 056_check_group_travel.sql only reads.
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
ELSE IF OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NULL OR OBJECT_ID(N'dbo.portal_requests', N'U') IS NULL OR OBJECT_ID(N'dbo.portal_workflow_migrations', N'U') IS NULL
BEGIN
    RAISERROR(N'STOP: Leave and Travel are not installed on [%s] yet. Run 045_pgr_leave_travel_dmts.sql and 052_pgr_travel_order_number_pdf_mail.sql on this database first, then this script. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
ELSE IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'travel_order_v411')
BEGIN
    RAISERROR(N'STOP: database [%s] does not have the v4.1.1 Travel Order update yet. Run 052_pgr_travel_order_number_pdf_mail.sql on this database first, then this script. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'055_pgr_group_travel_dmts.sql on database [' + DB_NAME() + N']';
GO

/* ============================================================ 1. the travellers of a request filed for several employees */
IF OBJECT_ID(N'dbo.portal_request_travellers', N'U') IS NULL
    CREATE TABLE dbo.portal_request_travellers (
        id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_portal_request_travellers PRIMARY KEY,
        request_id int NOT NULL CONSTRAINT FK_portal_request_travellers_req REFERENCES dbo.portal_requests(id),
        seq int NOT NULL CONSTRAINT CK_portal_request_travellers_seq CHECK (seq >= 1),
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_request_travellers_emp REFERENCES dbo.portal_employees(id),
        full_name nvarchar(310) NOT NULL,
        first_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_request_travellers_first DEFAULT '',
        middle_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_request_travellers_middle DEFAULT '',
        last_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_request_travellers_last DEFAULT '',
        position nvarchar(200) NOT NULL CONSTRAINT DF_portal_request_travellers_pos DEFAULT '',
        department nvarchar(200) NOT NULL CONSTRAINT DF_portal_request_travellers_dept DEFAULT '',
        office_ab nvarchar(100) NOT NULL CONSTRAINT DF_portal_request_travellers_office DEFAULT '',
        added_at datetime2 NOT NULL CONSTRAINT DF_portal_request_travellers_added DEFAULT SYSUTCDATETIME(),
        removed_at datetime2 NULL,
        removed_by nvarchar(80) NULL,
        CONSTRAINT UQ_portal_request_travellers UNIQUE (request_id, employee_id)
    );
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_request_travellers_emp' AND object_id = OBJECT_ID(N'dbo.portal_request_travellers'))
    CREATE INDEX IX_portal_request_travellers_emp ON dbo.portal_request_travellers(employee_id) INCLUDE (request_id, removed_at);
GO

/* ============================================================ 2. which requests a Travel Order covers */
IF OBJECT_ID(N'dbo.portal_travel_order_requests', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_order_requests (
        id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_portal_travel_order_requests PRIMARY KEY,
        order_id int NOT NULL CONSTRAINT FK_portal_to_requests_order REFERENCES dbo.portal_travel_orders(id),
        request_id int NOT NULL CONSTRAINT FK_portal_to_requests_req REFERENCES dbo.portal_requests(id),
        is_main bit NOT NULL CONSTRAINT DF_portal_to_requests_main DEFAULT 0,
        active bit NOT NULL CONSTRAINT DF_portal_to_requests_active DEFAULT 1,
        created_at datetime2 NOT NULL CONSTRAINT DF_portal_to_requests_created DEFAULT SYSUTCDATETIME(),
        CONSTRAINT UQ_portal_to_requests_pair UNIQUE (order_id, request_id)
    );
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_to_requests_active' AND object_id = OBJECT_ID(N'dbo.portal_travel_order_requests'))
    CREATE UNIQUE INDEX UX_portal_to_requests_active ON dbo.portal_travel_order_requests(request_id) WHERE active = 1;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_to_requests_order' AND object_id = OBJECT_ID(N'dbo.portal_travel_order_requests'))
    CREATE INDEX IX_portal_to_requests_order ON dbo.portal_travel_order_requests(order_id);
GO

/* ============================================================ 3. at most one VALID Travel Order per request (replaces "one Travel Order ever") */
SET XACT_ABORT ON;
BEGIN TRAN;
    IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_travel_orders_req_issued' AND object_id = OBJECT_ID(N'dbo.portal_travel_orders'))
        CREATE UNIQUE INDEX UX_portal_travel_orders_req_issued ON dbo.portal_travel_orders(request_id) WHERE status = 'issued';
    IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_travel_orders_req' AND object_id = OBJECT_ID(N'dbo.portal_travel_orders'))
        CREATE INDEX IX_portal_travel_orders_req ON dbo.portal_travel_orders(request_id);
    IF OBJECT_ID(N'dbo.UQ_portal_travel_orders_req', N'UQ') IS NOT NULL
    BEGIN
        ALTER TABLE dbo.portal_travel_orders DROP CONSTRAINT UQ_portal_travel_orders_req;
        PRINT N'UQ_portal_travel_orders_req replaced by UX_portal_travel_orders_req_issued (one valid Travel Order per request).';
    END
COMMIT;
SET XACT_ABORT OFF;
GO

/* ============================================================ 4. one link row for every Travel Order already on file (again on every run: picks up orders issued in between) */
INSERT dbo.portal_travel_order_requests(order_id, request_id, is_main, active)
SELECT o.id, o.request_id, 1, CASE WHEN o.status = 'issued' THEN 1 ELSE 0 END
FROM dbo.portal_travel_orders o
WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_travel_order_requests l WHERE l.order_id = o.id);
PRINT N'Travel Orders linked now: ' + CAST(@@ROWCOUNT AS nvarchar(20));
GO
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'group_travel_v430')
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('group_travel_v430', N'v4.3.0 group travel: travellers of a request, Travel Orders covering several requests, one valid order per request.');
GO
EXEC (N'
SELECT N''055 result'' AS [check],
       (SELECT COUNT(*) FROM dbo.portal_travel_orders) AS travel_orders_on_file,
       (SELECT COUNT(*) FROM dbo.portal_travel_order_requests) AS order_links,
       (SELECT COUNT(*) FROM dbo.portal_travel_orders o WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_travel_order_requests l WHERE l.order_id = o.id)) AS orders_without_link,
       (SELECT COUNT(DISTINCT request_id) FROM dbo.portal_request_travellers) AS group_requests;');
PRINT N'Done. Copy the v4.3.0 files. A travel request can now carry several employees of one department, and the Governor step can approve several requests for one trip into one Travel Order.';
GO
