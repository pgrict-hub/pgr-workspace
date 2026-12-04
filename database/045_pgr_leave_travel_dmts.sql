/*
 * PGR-WORKSPACE v4.0.6 — 045_pgr_leave_travel_dmts.sql          (phases 5 and 6: Leave Request and Travel Request)
 * RUN ON: the Tracking System (DMTS) database — connection.php 'dmts_database', normally [PGR-DMTS].
 * SAFE:   re-runnable. Creates what is missing and adds columns / tables only. Nothing is dropped, truncated or deleted;
 *         no existing request, balance, file, history row, assignment or reimbursement link is changed except the
 *         one-time, evidence-based classification of requests that were still in flight (see section 6).
 * ORDER:  run this script AFTER 040–043 (they are on the PGR-OG database) and BEFORE opening Leave / Travel.
 *         Then run 046_pgr_workflow_rights.sql on the PGR-OG database. 047_check_leave_travel.sql only reads.
 *
 * WHY IN THE DMTS DATABASE: the employee portal's tables (dbo.portal_*) already live here. Leave balances, requests,
 * attachments, approval history, credit movements, Travel Order numbers and the reimbursement links stay where they are,
 * and every approval — the request row, its history, the leave-credit debit and the Travel Order number — is written in
 * ONE transaction on ONE connection, so a half-finished approval can never exist. No cross-database transaction is used.
 *
 * WHAT IT DOES
 *   1. creates the portal_* tables if this server never had the employee portal (an existing portal is left untouched);
 *      raises the portal schema marker to 3 (the extended leave-credit model) exactly as the portal's own 002 script does,
 *      so the old employee portal, if it is still deployed, keeps working next to PGR-WORKSPACE;
 *   2. dbo.portal_requests  + flow_version (1 = filed in the old portal, 2 = PGR-WORKSPACE sequence) and stage
 *      (hr | head | pbo | governor | legacy_review);   dbo.portal_actions + from/to status and stage, record version;
 *      dbo.portal_files + upload-part columns (uploads arrive in parts of at most 48 KB: the web server's request limit);
 *   3. dbo.portal_roles            who is the HR Manager, HR staff (balances), PBO budget reviewer, Governor, with
 *                                  alternates / delegates, effective dates and the reason recorded for a delegation;
 *   4. dbo.portal_budget_reviews   the PBO result of every travel request (fund source, amounts, reference, remarks);
 *   5. dbo.portal_travel_orders    one official Travel Order per approved trip, its own number sequence
 *      dbo.portal_travel_order_seq (never the Job Order sequence), an immutable snapshot and its SHA-256;
 *   6. one-time migrations (recorded in dbo.portal_workflow_migrations, so a re-run never repeats or undoes them):
 *        - requests still pending in the old portal become stage 'legacy_review': they are NOT approved, NOT moved to a
 *          new stage and NOT counted as Governor-ready; their owner withdraws them to a draft and files them again;
 *        - the old flags become assignments: HR staff (is_hr) → hr_staff; budget officers (is_budget) → pbo; the single
 *          active Leave signatory whose printed designation is "Provincial Governor" → governor (only when exactly one).
 *          NOBODY is made HR Manager automatically: an administrator assigns it (Administration → Leave & Travel approvers).
 *      Department heads stay in dbo.portal_heads (office + request type, alternate, dates), unchanged.
 *   7. (end of the script, each step rerunnable) the PBO remarks column is widened to 1500 characters, three indexes on dbo.portal_actions are
 *      added (request, signature image, actor), and the optional JSON validity checks (ISJSON) are added only when the database compatibility
 *      level is 130 or higher — below that they are skipped with a note (the application validates every JSON value itself; nothing else changes
 *      and the compatibility level is never touched).
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.tickets', N'U') IS NULL OR OBJECT_ID(N'dbo.users', N'U') IS NULL OR OBJECT_ID(N'dbo.ticket_history', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE (OG) database. Run this script on the Tracking System (DMTS) database (connection.php ''dmts_database''); on the OG database run 046_pgr_workflow_rights.sql. Nothing was changed.', 16, 1, @db);
    ELSE
        RAISERROR(N'STOP: database [%s] has no dbo.tickets / dbo.users / dbo.ticket_history. Select the Tracking System (DMTS) database (connection.php ''dmts_database'') and run again. Nothing was changed.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'045_pgr_leave_travel_dmts.sql on database [' + DB_NAME() + N']';
GO

/* ============================================================ 1. employee-portal tables (only what is missing) */
IF OBJECT_ID(N'dbo.portal_meta', N'U') IS NULL
    CREATE TABLE dbo.portal_meta (schema_version int NOT NULL, installed_at datetime2 NOT NULL CONSTRAINT DF_portal_meta_at DEFAULT SYSUTCDATETIME());
GO
IF OBJECT_ID(N'dbo.portal_employees', N'U') IS NULL
    CREATE TABLE dbo.portal_employees (
        id nvarchar(80) NOT NULL CONSTRAINT PK_portal_employees PRIMARY KEY, username nvarchar(150) NULL,
        first_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_emp_first DEFAULT '', middle_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_emp_middle DEFAULT '',
        last_name nvarchar(100) NOT NULL CONSTRAINT DF_portal_emp_last DEFAULT '', full_name nvarchar(310) NOT NULL,
        office_ab nvarchar(100) NOT NULL CONSTRAINT DF_portal_emp_office DEFAULT '', department nvarchar(200) NOT NULL CONSTRAINT DF_portal_emp_dept DEFAULT '',
        position nvarchar(200) NOT NULL CONSTRAINT DF_portal_emp_pos DEFAULT '', contact nvarchar(80) NOT NULL CONSTRAINT DF_portal_emp_contact DEFAULT '',
        is_admin bit NOT NULL CONSTRAINT DF_portal_emp_admin DEFAULT 0, is_hr bit NOT NULL CONSTRAINT DF_portal_emp_hr DEFAULT 0, is_budget bit NOT NULL CONSTRAINT DF_portal_emp_budget DEFAULT 0,
        is_active bit NOT NULL CONSTRAINT DF_portal_emp_active DEFAULT 1, version int NOT NULL CONSTRAINT DF_portal_emp_version DEFAULT 1,
        updated_at datetime2 NOT NULL CONSTRAINT DF_portal_emp_updated DEFAULT SYSUTCDATETIME());
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'portal_employee_username' AND object_id = OBJECT_ID(N'dbo.portal_employees'))
    CREATE UNIQUE INDEX portal_employee_username ON dbo.portal_employees(username) WHERE username IS NOT NULL;
GO
IF OBJECT_ID(N'dbo.portal_heads', N'U') IS NULL
    CREATE TABLE dbo.portal_heads (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_heads PRIMARY KEY, office_ab nvarchar(100) NOT NULL,
        kind varchar(10) NOT NULL CONSTRAINT CK_portal_heads_kind CHECK (kind IN ('leave','travel')),
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_heads_emp REFERENCES dbo.portal_employees(id),
        alternate_id nvarchar(80) NULL CONSTRAINT FK_portal_heads_alt REFERENCES dbo.portal_employees(id), designation nvarchar(200) NOT NULL,
        is_active bit NOT NULL CONSTRAINT DF_portal_heads_active DEFAULT 1, effective_from date NULL, effective_to date NULL,
        deleted bit NOT NULL CONSTRAINT DF_portal_heads_deleted DEFAULT 0, version int NOT NULL CONSTRAINT DF_portal_heads_version DEFAULT 1,
        updated_at datetime2 NOT NULL CONSTRAINT DF_portal_heads_updated DEFAULT SYSUTCDATETIME(),
        CONSTRAINT portal_head_dates CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'portal_head_office_kind' AND object_id = OBJECT_ID(N'dbo.portal_heads'))
    CREATE UNIQUE INDEX portal_head_office_kind ON dbo.portal_heads(office_ab, kind) WHERE deleted = 0;
GO
IF OBJECT_ID(N'dbo.portal_credits', N'U') IS NULL
    CREATE TABLE dbo.portal_credits (
        employee_id nvarchar(80) NOT NULL CONSTRAINT PK_portal_credits PRIMARY KEY CONSTRAINT FK_portal_credits_emp REFERENCES dbo.portal_employees(id),
        vacation decimal(10,3) NOT NULL CONSTRAINT CK_portal_credits_vl CHECK (vacation >= 0), sick decimal(10,3) NOT NULL CONSTRAINT CK_portal_credits_sl CHECK (sick >= 0),
        as_of date NOT NULL, remarks nvarchar(500) NOT NULL CONSTRAINT DF_portal_credits_remarks DEFAULT '', deleted bit NOT NULL CONSTRAINT DF_portal_credits_deleted DEFAULT 0,
        version int NOT NULL CONSTRAINT DF_portal_credits_version DEFAULT 1, updated_by nvarchar(80) NOT NULL CONSTRAINT FK_portal_credits_by REFERENCES dbo.portal_employees(id),
        updated_at datetime2 NOT NULL CONSTRAINT DF_portal_credits_updated DEFAULT SYSUTCDATETIME());
GO
IF OBJECT_ID(N'dbo.portal_requests', N'U') IS NULL
    CREATE TABLE dbo.portal_requests (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_requests PRIMARY KEY, employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_requests_emp REFERENCES dbo.portal_employees(id),
        client_key char(36) NOT NULL, kind varchar(10) NOT NULL CONSTRAINT CK_portal_requests_kind CHECK (kind IN ('leave','travel')),
        office_ab nvarchar(100) NOT NULL, head_id nvarchar(80) NULL CONSTRAINT FK_portal_requests_head REFERENCES dbo.portal_employees(id),
        status varchar(30) NOT NULL CONSTRAINT CK_portal_requests_status CHECK (status IN ('draft','submitted','pending_approval','approved','declined','returned','cancel_pending','cancelled')),
        date_from date NOT NULL, date_to date NOT NULL, payload nvarchar(max) NOT NULL,
        certification nvarchar(max) NULL,
        revision int NOT NULL CONSTRAINT DF_portal_requests_rev DEFAULT 1, version int NOT NULL CONSTRAINT DF_portal_requests_ver DEFAULT 1,
        created_at datetime2 NOT NULL CONSTRAINT DF_portal_requests_created DEFAULT SYSUTCDATETIME(), updated_at datetime2 NOT NULL CONSTRAINT DF_portal_requests_updated DEFAULT SYSUTCDATETIME(),
        CONSTRAINT portal_request_dates CHECK (date_to >= date_from), CONSTRAINT portal_request_once UNIQUE (employee_id, client_key));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'portal_requests_inbox' AND object_id = OBJECT_ID(N'dbo.portal_requests'))
    CREATE INDEX portal_requests_inbox ON dbo.portal_requests(head_id, status, id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'portal_requests_owner' AND object_id = OBJECT_ID(N'dbo.portal_requests'))
    CREATE INDEX portal_requests_owner ON dbo.portal_requests(employee_id, id);
GO
IF OBJECT_ID(N'dbo.portal_files', N'U') IS NULL
    CREATE TABLE dbo.portal_files (
        id char(36) NOT NULL CONSTRAINT PK_portal_files PRIMARY KEY, employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_files_emp REFERENCES dbo.portal_employees(id),
        request_id int NULL CONSTRAINT FK_portal_files_req REFERENCES dbo.portal_requests(id),
        kind varchar(20) NOT NULL CONSTRAINT CK_portal_files_kind CHECK (kind IN ('signature','support','itinerary','travel_order','claim_itinerary','claim_travel_order')),
        file_name nvarchar(200) NOT NULL, mime varchar(40) NOT NULL, data nvarchar(max) NOT NULL, byte_size int NOT NULL,
        deleted bit NOT NULL CONSTRAINT DF_portal_files_deleted DEFAULT 0, created_at datetime2 NOT NULL CONSTRAINT DF_portal_files_created DEFAULT SYSUTCDATETIME());
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'portal_files_owner' AND object_id = OBJECT_ID(N'dbo.portal_files'))
    CREATE INDEX portal_files_owner ON dbo.portal_files(employee_id, kind, created_at);
GO
IF OBJECT_ID(N'dbo.portal_actions', N'U') IS NULL
    CREATE TABLE dbo.portal_actions (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_actions PRIMARY KEY, request_id int NOT NULL CONSTRAINT FK_portal_actions_req REFERENCES dbo.portal_requests(id), revision int NOT NULL,
        action varchar(30) NOT NULL, actor_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_actions_actor REFERENCES dbo.portal_employees(id),
        actor_name nvarchar(310) NOT NULL, designation nvarchar(200) NOT NULL, signature_id char(36) NULL CONSTRAINT FK_portal_actions_sig REFERENCES dbo.portal_files(id),
        remarks nvarchar(1500) NOT NULL CONSTRAINT DF_portal_actions_remarks DEFAULT '', created_at datetime2 NOT NULL CONSTRAINT DF_portal_actions_created DEFAULT SYSUTCDATETIME());
GO
IF OBJECT_ID(N'dbo.portal_credit_movements', N'U') IS NULL
    CREATE TABLE dbo.portal_credit_movements (
        id int IDENTITY NOT NULL CONSTRAINT PK_portal_credit_movements PRIMARY KEY, request_id int NOT NULL CONSTRAINT FK_portal_credit_move_req REFERENCES dbo.portal_requests(id),
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_credit_move_emp REFERENCES dbo.portal_employees(id),
        action varchar(10) NOT NULL CONSTRAINT CK_portal_credit_move_action CHECK (action IN ('debit','reverse')), vacation decimal(10,3) NOT NULL, sick decimal(10,3) NOT NULL,
        actor_id nvarchar(80) NOT NULL, created_at datetime2 NOT NULL CONSTRAINT DF_portal_credit_move_created DEFAULT SYSUTCDATETIME(),
        CONSTRAINT portal_credit_move_once UNIQUE (request_id, action));
GO
IF OBJECT_ID(N'dbo.portal_dmts_links', N'U') IS NULL
    CREATE TABLE dbo.portal_dmts_links (
        request_id int NOT NULL CONSTRAINT PK_portal_dmts_links PRIMARY KEY CONSTRAINT FK_portal_dmts_links_req REFERENCES dbo.portal_requests(id),
        ticket_id int NOT NULL, travel_id int NOT NULL, tracking_number nvarchar(150) NOT NULL CONSTRAINT UQ_portal_dmts_links_tracking UNIQUE,
        created_by nvarchar(80) NOT NULL, created_at datetime2 NOT NULL CONSTRAINT DF_portal_dmts_links_created DEFAULT SYSUTCDATETIME());
GO
IF OBJECT_ID(N'dbo.portal_audit', N'U') IS NULL
    CREATE TABLE dbo.portal_audit (
        id bigint IDENTITY NOT NULL CONSTRAINT PK_portal_audit PRIMARY KEY, actor_id nvarchar(80) NOT NULL, entity varchar(30) NOT NULL, entity_id nvarchar(100) NOT NULL,
        action varchar(30) NOT NULL, before_json nvarchar(max) NULL, after_json nvarchar(max) NULL, created_at datetime2 NOT NULL CONSTRAINT DF_portal_audit_created DEFAULT SYSUTCDATETIME());
GO
IF OBJECT_ID(N'dbo.portal_login_limits', N'U') IS NULL
    CREATE TABLE dbo.portal_login_limits (bucket char(64) NOT NULL CONSTRAINT PK_portal_login_limits PRIMARY KEY, attempts int NOT NULL, reset_at datetime2 NOT NULL);
GO

/* ---- the extended leave-credit model (the portal's 002 script), only where it is still missing */
IF COL_LENGTH(N'dbo.portal_credits', N'additional_credits') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits ADD additional_credits nvarchar(max) NOT NULL CONSTRAINT DF_portal_additional_credits DEFAULT N''[]'';';
IF COL_LENGTH(N'dbo.portal_credit_movements', N'additional_deductions') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credit_movements ADD additional_deductions nvarchar(max) NOT NULL CONSTRAINT DF_portal_additional_deductions DEFAULT N''[]'';';
GO
IF NOT EXISTS (SELECT 1 FROM dbo.portal_meta)
    INSERT dbo.portal_meta(schema_version) VALUES (3);
GO
EXEC sys.sp_executesql N'UPDATE dbo.portal_meta SET schema_version = 3 WHERE schema_version = 2;';
GO

/* ============================================================ 2. new workflow columns (named only inside dynamic SQL) */
IF COL_LENGTH(N'dbo.portal_requests', N'flow_version') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests ADD flow_version tinyint NOT NULL CONSTRAINT DF_portal_requests_flow DEFAULT 1;';
IF COL_LENGTH(N'dbo.portal_requests', N'stage') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests ADD stage varchar(20) NULL;';
IF COL_LENGTH(N'dbo.portal_requests', N'submitted_at') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests ADD submitted_at datetime2 NULL;';
GO
IF OBJECT_ID(N'dbo.CK_portal_requests_flow', N'C') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests WITH CHECK ADD CONSTRAINT CK_portal_requests_flow CHECK (flow_version IN (1, 2));';
IF OBJECT_ID(N'dbo.CK_portal_requests_stage', N'C') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests WITH CHECK ADD CONSTRAINT CK_portal_requests_stage CHECK (stage IS NULL OR stage IN (''hr'', ''head'', ''pbo'', ''governor'', ''legacy_review''));';
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_requests_stage' AND object_id = OBJECT_ID(N'dbo.portal_requests'))
    EXEC sys.sp_executesql N'CREATE INDEX IX_portal_requests_stage ON dbo.portal_requests(kind, stage, status, id) INCLUDE (employee_id, office_ab, head_id);';
GO
IF COL_LENGTH(N'dbo.portal_actions', N'from_status') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_actions ADD from_status varchar(30) NULL, to_status varchar(30) NULL, from_stage varchar(20) NULL, to_stage varchar(20) NULL, request_version int NULL;';
GO
IF COL_LENGTH(N'dbo.portal_files', N'is_complete') IS NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_files ADD is_complete bit NOT NULL CONSTRAINT DF_portal_files_complete DEFAULT 1, parts_done int NOT NULL CONSTRAINT DF_portal_files_pdone DEFAULT 1, parts_total int NOT NULL CONSTRAINT DF_portal_files_ptotal DEFAULT 1, sha256 char(64) NULL, upload_key char(36) NULL;';
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_files_request' AND object_id = OBJECT_ID(N'dbo.portal_files'))
    EXEC sys.sp_executesql N'CREATE INDEX IX_portal_files_request ON dbo.portal_files(request_id, deleted, is_complete);';
GO

/* ============================================================ 3. assignments: HR Manager, HR staff, PBO, Governor */
IF OBJECT_ID(N'dbo.portal_roles', N'U') IS NULL
    CREATE TABLE dbo.portal_roles (
        id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_portal_roles PRIMARY KEY,
        role varchar(20) NOT NULL CONSTRAINT CK_portal_roles_role CHECK (role IN ('hr_manager', 'hr_staff', 'pbo', 'governor')),
        employee_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_roles_emp REFERENCES dbo.portal_employees(id),
        holder varchar(10) NOT NULL CONSTRAINT DF_portal_roles_holder DEFAULT 'primary' CONSTRAINT CK_portal_roles_holder CHECK (holder IN ('primary', 'alternate')),
        designation nvarchar(200) NOT NULL CONSTRAINT DF_portal_roles_designation DEFAULT '',
        is_active bit NOT NULL CONSTRAINT DF_portal_roles_active DEFAULT 1,
        effective_from date NULL, effective_to date NULL,
        reason nvarchar(300) NOT NULL CONSTRAINT DF_portal_roles_reason DEFAULT '',          -- the delegation / assignment record (required for an alternate)
        source varchar(10) NOT NULL CONSTRAINT DF_portal_roles_source DEFAULT 'admin' CONSTRAINT CK_portal_roles_source CHECK (source IN ('admin', 'legacy')),
        deleted bit NOT NULL CONSTRAINT DF_portal_roles_deleted DEFAULT 0,
        version int NOT NULL CONSTRAINT DF_portal_roles_version DEFAULT 1,
        updated_by nvarchar(80) NULL, updated_at datetime2 NOT NULL CONSTRAINT DF_portal_roles_updated DEFAULT SYSUTCDATETIME(),
        CONSTRAINT CK_portal_roles_dates CHECK (effective_to IS NULL OR effective_from IS NULL OR effective_to >= effective_from));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_roles_one' AND object_id = OBJECT_ID(N'dbo.portal_roles'))
    CREATE UNIQUE INDEX UX_portal_roles_one ON dbo.portal_roles(role, employee_id) WHERE deleted = 0;
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_roles_role' AND object_id = OBJECT_ID(N'dbo.portal_roles'))
    CREATE INDEX IX_portal_roles_role ON dbo.portal_roles(role, is_active, deleted) INCLUDE (employee_id, holder, effective_from, effective_to);
GO

/* ============================================================ 4. PBO budget review (travel) */
IF OBJECT_ID(N'dbo.portal_budget_reviews', N'U') IS NULL
    CREATE TABLE dbo.portal_budget_reviews (
        id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_portal_budget_reviews PRIMARY KEY,
        request_id int NOT NULL CONSTRAINT FK_portal_budget_req REFERENCES dbo.portal_requests(id),
        revision int NOT NULL,                                          -- the revision of the request that was reviewed
        result varchar(15) NOT NULL CONSTRAINT CK_portal_budget_result CHECK (result IN ('approved', 'insufficient', 'returned', 'disapproved')),
        fund_source nvarchar(200) NOT NULL CONSTRAINT DF_portal_budget_source DEFAULT '',
        budget_reference nvarchar(100) NOT NULL CONSTRAINT DF_portal_budget_ref DEFAULT '',
        requested_amount decimal(14,2) NOT NULL,
        available_balance decimal(14,2) NULL,                           -- as certified by the PBO officer (entered by hand: this is not a ledger reservation)
        remarks nvarchar(1500) NOT NULL CONSTRAINT DF_portal_budget_remarks DEFAULT '',
        reviewer_id nvarchar(80) NOT NULL CONSTRAINT FK_portal_budget_reviewer REFERENCES dbo.portal_employees(id),
        reviewer_name nvarchar(310) NOT NULL, designation nvarchar(200) NOT NULL CONSTRAINT DF_portal_budget_desig DEFAULT '',
        reviewed_at datetime2 NOT NULL CONSTRAINT DF_portal_budget_at DEFAULT SYSUTCDATETIME(),
        CONSTRAINT UQ_portal_budget_once UNIQUE (request_id, revision));
GO

/* ============================================================ 5. Travel Orders (own number sequence, immutable snapshot) */
IF OBJECT_ID(N'dbo.portal_travel_order_seq', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_order_seq (order_year int NOT NULL CONSTRAINT PK_portal_travel_order_seq PRIMARY KEY, last_seq int NOT NULL);
GO
IF OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NULL
    CREATE TABLE dbo.portal_travel_orders (
        id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_portal_travel_orders PRIMARY KEY,
        request_id int NOT NULL CONSTRAINT UQ_portal_travel_orders_req UNIQUE CONSTRAINT FK_portal_travel_orders_req REFERENCES dbo.portal_requests(id),
        order_year int NOT NULL, order_seq int NOT NULL,
        order_no nvarchar(30) NOT NULL CONSTRAINT UQ_portal_travel_orders_no UNIQUE,
        status varchar(10) NOT NULL CONSTRAINT DF_portal_travel_orders_status DEFAULT 'issued' CONSTRAINT CK_portal_travel_orders_status CHECK (status IN ('issued', 'voided')),
        version int NOT NULL CONSTRAINT DF_portal_travel_orders_version DEFAULT 1,
        snapshot nvarchar(max) NOT NULL,   -- the approved request as it was approved (never edited); its JSON check is added at the end of the script
        snapshot_sha256 char(64) NOT NULL,
        approved_by nvarchar(80) NOT NULL, approved_by_name nvarchar(310) NOT NULL, approved_designation nvarchar(200) NOT NULL,
        signature_id char(36) NULL,
        signature_state varchar(10) NOT NULL CONSTRAINT DF_portal_travel_orders_sig DEFAULT 'unsigned' CONSTRAINT CK_portal_travel_orders_sig CHECK (signature_state IN ('unsigned', 'image', 'wet')),   -- a digital (P12) state arrives with Signatory Management
        issued_at datetime2 NOT NULL CONSTRAINT DF_portal_travel_orders_issued DEFAULT SYSUTCDATETIME(),
        voided_at datetime2 NULL, void_reason nvarchar(500) NULL,
        CONSTRAINT UQ_portal_travel_orders_seq UNIQUE (order_year, order_seq));
GO

/* ============================================================ 6. one-time migrations (never repeated, never undone) */
IF OBJECT_ID(N'dbo.portal_workflow_migrations', N'U') IS NULL
    CREATE TABLE dbo.portal_workflow_migrations (key_name varchar(60) NOT NULL CONSTRAINT PK_portal_workflow_migrations PRIMARY KEY, note nvarchar(300) NOT NULL, applied_at datetime2 NOT NULL CONSTRAINT DF_portal_wf_mig_at DEFAULT SYSUTCDATETIME());
GO
-- 6.1 requests that were still in flight in the old portal: classified by evidence, never approved or advanced
EXEC sys.sp_executesql N'
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = ''legacy_in_flight_v1'')
BEGIN
    DECLARE @n int;
    UPDATE dbo.portal_requests SET stage = ''legacy_review'' WHERE flow_version = 1 AND stage IS NULL AND status IN (''submitted'', ''pending_approval'', ''cancel_pending'');
    SET @n = @@ROWCOUNT;
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES (''legacy_in_flight_v1'', N''Requests still pending in the old portal were marked legacy_review (not approved, not advanced). Rows: '' + CONVERT(nvarchar(20), @n));
END';
GO
-- 6.2 assignments from the old flags: HR staff (balances), PBO budget officers, the single Leave signatory titled Provincial Governor. No HR Manager is invented.
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'roles_from_portal_flags_v1')
BEGIN
    INSERT dbo.portal_roles(role, employee_id, holder, designation, reason, source)
    SELECT 'hr_staff', e.id, 'primary', N'HR staff', N'Migrated from the employee portal HR flag', 'legacy'
    FROM dbo.portal_employees e WHERE e.is_hr = 1 AND e.is_active = 1
      AND NOT EXISTS (SELECT 1 FROM dbo.portal_roles r WHERE r.role = 'hr_staff' AND r.employee_id = e.id AND r.deleted = 0);
    INSERT dbo.portal_roles(role, employee_id, holder, designation, reason, source)
    SELECT 'pbo', e.id, 'primary', N'Budget officer', N'Migrated from the employee portal budget flag', 'legacy'
    FROM dbo.portal_employees e WHERE e.is_budget = 1 AND e.is_active = 1
      AND NOT EXISTS (SELECT 1 FROM dbo.portal_roles r WHERE r.role = 'pbo' AND r.employee_id = e.id AND r.deleted = 0);
    DECLARE @gov TABLE (employee_id nvarchar(80) PRIMARY KEY);
    INSERT @gov(employee_id)
    SELECT DISTINCT h.employee_id FROM dbo.portal_heads h JOIN dbo.portal_employees e ON e.id = h.employee_id
    WHERE h.kind = 'leave' AND h.deleted = 0 AND h.is_active = 1 AND e.is_active = 1
      AND UPPER(LTRIM(RTRIM(REPLACE(h.designation, N'  ', N' ')))) = N'PROVINCIAL GOVERNOR'
      AND (h.effective_from IS NULL OR h.effective_from <= CAST(GETDATE() AS date)) AND (h.effective_to IS NULL OR h.effective_to >= CAST(GETDATE() AS date));
    IF (SELECT COUNT(*) FROM @gov) = 1
        INSERT dbo.portal_roles(role, employee_id, holder, designation, reason, source)
        SELECT 'governor', g.employee_id, 'primary', N'Provincial Governor', N'Migrated from the portal Leave signatory assignment — please confirm in Administration', 'legacy'
        FROM @gov g WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_roles r WHERE r.role = 'governor' AND r.employee_id = g.employee_id AND r.deleted = 0);
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('roles_from_portal_flags_v1', N'HR staff, PBO officers and (when exactly one) the Governor were copied from the portal flags / Leave signatory. HR Manager must be assigned by an administrator.');
END
GO
IF NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'workflow_schema_v1')
    INSERT dbo.portal_workflow_migrations(key_name, note) VALUES ('workflow_schema_v1', N'045_pgr_leave_travel_dmts.sql applied');
GO

/* ============================================================ 7. widths, indexes and JSON validity checks (each step rerunnable) */
IF EXISTS (SELECT 1 FROM sys.columns WHERE object_id = OBJECT_ID(N'dbo.portal_budget_reviews') AND name = N'remarks' AND max_length < 3000)
    EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_budget_reviews ALTER COLUMN remarks nvarchar(1500) NOT NULL;';   -- the PBO's remarks are accepted up to 1500 characters, like every other decision remark
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_actions_request' AND object_id = OBJECT_ID(N'dbo.portal_actions'))
    CREATE INDEX IX_portal_actions_request ON dbo.portal_actions(request_id, id);                               -- history, who-may-see-it and "has this person acted" checks
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_actions_signature' AND object_id = OBJECT_ID(N'dbo.portal_actions'))
    CREATE INDEX IX_portal_actions_signature ON dbo.portal_actions(signature_id, request_id) WHERE signature_id IS NOT NULL;   -- the signature image on a printed form
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_portal_actions_actor' AND object_id = OBJECT_ID(N'dbo.portal_actions'))
    CREATE INDEX IX_portal_actions_actor ON dbo.portal_actions(actor_id, request_id);
GO
/* ISJSON() needs database compatibility level 130 (SQL Server 2016 mode). The application validates every JSON value before saving it, so below 130 these
   extra database-side checks are skipped (with a note) instead of stopping the whole script. The compatibility level is NOT changed here. */
IF (SELECT compatibility_level FROM sys.databases WHERE name = DB_NAME()) >= 130
BEGIN
    IF OBJECT_ID(N'dbo.CK_portal_requests_payload', N'C') IS NULL
        EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests WITH CHECK ADD CONSTRAINT CK_portal_requests_payload CHECK (ISJSON(payload) = 1);';
    IF OBJECT_ID(N'dbo.CK_portal_requests_cert', N'C') IS NULL
        EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_requests WITH CHECK ADD CONSTRAINT CK_portal_requests_cert CHECK (certification IS NULL OR ISJSON(certification) = 1);';
    IF OBJECT_ID(N'dbo.CK_portal_travel_orders_snapshot', N'C') IS NULL
        EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_travel_orders WITH CHECK ADD CONSTRAINT CK_portal_travel_orders_snapshot CHECK (ISJSON(snapshot) = 1);';
    IF OBJECT_ID(N'dbo.CK_portal_additional_credits', N'C') IS NULL
        EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credits WITH CHECK ADD CONSTRAINT CK_portal_additional_credits CHECK (ISJSON(additional_credits)=1);';
    IF OBJECT_ID(N'dbo.CK_portal_additional_deductions', N'C') IS NULL
        EXEC sys.sp_executesql N'ALTER TABLE dbo.portal_credit_movements WITH CHECK ADD CONSTRAINT CK_portal_additional_deductions CHECK (ISJSON(additional_deductions)=1);';
END
ELSE PRINT N'NOTE: database compatibility level is below 130, so the optional JSON validity checks were skipped (the application validates JSON itself). Nothing else is affected.';
GO

/* ============================================================ result */
PRINT N'045 finished. Next: run 046_pgr_workflow_rights.sql on the PGR-WORKSPACE (OG) database, then assign the HR Manager, department heads, PBO officers and Governor in Administration → Leave & Travel approvers.';
SELECT DB_NAME() AS [database], (SELECT schema_version FROM dbo.portal_meta) AS portal_schema_version,
       (SELECT COUNT(*) FROM dbo.portal_requests) AS requests_total,
       (SELECT COUNT(*) FROM dbo.portal_roles WHERE deleted = 0) AS role_assignments;
EXEC sys.sp_executesql N'SELECT kind, status, COUNT(*) AS requests_marked_legacy_review FROM dbo.portal_requests WHERE stage = ''legacy_review'' GROUP BY kind, status ORDER BY kind, status;';
SELECT role, COUNT(*) AS assigned FROM dbo.portal_roles WHERE deleted = 0 GROUP BY role ORDER BY role;
GO
