/*
 * PGR-WORKSPACE v4.0 — 041_pgr_document_rights_dmts.sql       (phase 2)
 * RUN ON: the Tracking System (DMTS) database — connection.php 'dmts_database', normally [PGR-DMTS].
 * SAFE:   re-runnable; creates two new tables and their indexes only. No existing DMTS table, column or row is changed.
 *
 * WHY IN THE DMTS DATABASE: every Super User action (complete, delete, edit, create for another office) writes its audit
 * row and, for edits, the revision, IN THE SAME TRANSACTION as the change to tickets / office_documents /
 * travel_reimbursements — so a change can never exist without its audit, and no cross-database transaction is needed.
 *
 *   dbo.pgr_doc_audit      who (PGR-WORKSPACE account and DMTS account), which delegated right, what, which document,
 *                          where it was and in what state before, the state after, the reason, and the details
 *   dbo.pgr_doc_revisions  every edit as a numbered revision with the full values before and after (prior values are
 *                          never lost; finalized documents are corrected by a new revision, never silently)
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.tickets', N'U') IS NULL OR OBJECT_ID(N'dbo.office_documents', N'U') IS NULL OR OBJECT_ID(N'dbo.ticket_history', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE (OG) database. Run this script on the Tracking System (DMTS) database (connection.php ''dmts_database''); on the OG database run 041_pgr_document_rights.sql. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] has no dbo.tickets / dbo.office_documents / dbo.ticket_history. Select the Tracking System (DMTS) database (connection.php ''dmts_database'') and run again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'041_pgr_document_rights_dmts.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.pgr_doc_audit', N'U') IS NULL
    CREATE TABLE dbo.pgr_doc_audit (
        Id bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_pgr_doc_audit PRIMARY KEY,
        BatchId uniqueidentifier NULL,                       -- one batch (several documents in one action) shares an id
        ActorOgId int NOT NULL,                              -- PGR-WORKSPACE account (og_users.id in the OG database)
        ActorDmtsId nvarchar(100) NOT NULL,                  -- the actor's own DMTS account (users.id)
        ActorName nvarchar(300) NOT NULL,
        ActorOffice nvarchar(200) NOT NULL,
        Permission varchar(20) NOT NULL,                     -- view_all, search_all, create_any, edit_all, delete_all, print_all, complete_all
        Action varchar(20) NOT NULL,                         -- COMPLETE, DELETE, EDIT, CREATE
        SourceKind varchar(20) NOT NULL,                     -- ticket, office_document
        SourceId int NOT NULL,
        TrackingNumber nvarchar(150) NOT NULL,
        OfficeBefore nvarchar(400) NULL,
        StateBefore nvarchar(60) NULL,
        StateAfter nvarchar(60) NULL,
        Reason nvarchar(1000) NOT NULL,
        Details nvarchar(max) NULL,                          -- JSON: changed fields, linked rows, revision number
        CreatedAt datetime NOT NULL CONSTRAINT DF_pgr_doc_audit_At DEFAULT (GETDATE()));   -- DMTS keeps local time (GETDATE)
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_pgr_doc_audit_Tracking' AND object_id = OBJECT_ID(N'dbo.pgr_doc_audit'))
    CREATE INDEX IX_pgr_doc_audit_Tracking ON dbo.pgr_doc_audit (TrackingNumber, Id);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_pgr_doc_audit_At' AND object_id = OBJECT_ID(N'dbo.pgr_doc_audit'))
    CREATE INDEX IX_pgr_doc_audit_At ON dbo.pgr_doc_audit (CreatedAt DESC, Id DESC);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_pgr_doc_audit_Actor' AND object_id = OBJECT_ID(N'dbo.pgr_doc_audit'))
    CREATE INDEX IX_pgr_doc_audit_Actor ON dbo.pgr_doc_audit (ActorOgId, Id);
GO
IF OBJECT_ID(N'dbo.pgr_doc_revisions', N'U') IS NULL
    CREATE TABLE dbo.pgr_doc_revisions (
        Id bigint IDENTITY(1,1) NOT NULL CONSTRAINT PK_pgr_doc_revisions PRIMARY KEY,
        SourceKind varchar(20) NOT NULL,
        SourceId int NOT NULL,
        TrackingNumber nvarchar(150) NOT NULL,
        Revision int NOT NULL,
        BeforeJson nvarchar(max) NOT NULL,
        AfterJson nvarchar(max) NOT NULL,
        ActorOgId int NOT NULL,
        ActorName nvarchar(300) NOT NULL,
        Reason nvarchar(1000) NOT NULL,
        AuditId bigint NULL,
        CreatedAt datetime NOT NULL CONSTRAINT DF_pgr_doc_revisions_At DEFAULT (GETDATE()),
        CONSTRAINT UQ_pgr_doc_revisions UNIQUE (SourceKind, SourceId, Revision));
GO
SELECT N'pgr_doc_audit rows' AS [check], COUNT(*) AS [count] FROM dbo.pgr_doc_audit
UNION ALL SELECT N'pgr_doc_revisions rows', COUNT(*) FROM dbo.pgr_doc_revisions;
GO
SET NOEXEC OFF;
GO
