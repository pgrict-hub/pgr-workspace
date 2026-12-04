/* =====================================================================================================
   OG Workspace v3.18 — DMTS supporting indexes (run on the DMTS database, PGR-DMTS — NOT on the OG database)
   This is DMTS's own docs/recommended_indexes.sql, unchanged below this note. OG's Documents module reads the same
   history the DMTS dashboard reads; without these indexes the queues and counts time out at production volume.
   SAFE: CREATE INDEX only, no table/column/data change, idempotent. Building an index locks writes on that table
   while it builds: run OFF-HOURS (evening / weekend), after a backup. setup_check.php shows "9 of 9 present" after.
   ===================================================================================================== */
/* ============================================================================
   DMTS — Recommended supporting indexes (SQL Server)
   ----------------------------------------------------------------------------
   WHY: every dashboard queue (Received, Outgoing, Floating, Incoming, Aging)
   looks up each document's latest history rows with correlated
   "SELECT TOP 1 ... WHERE ticket_id = ? ORDER BY entered_at DESC" probes.
   Without an index on (ticket_id, entered_at) each probe scans the whole
   ticket_history table; at PTO volume every dashboard count then exceeds the
   15-second query timeout and all cards show 0. Load testing showed these
   indexes take the full set of dashboard counts from over 60 seconds to a few
   seconds. The same applies to office_documents_history.

   SAFE: CREATE INDEX only — no table, column or data changes. Idempotent
   (each guarded by a sys.indexes check). Building an index on a large table
   takes time and locks writes while it builds, so run OFF-HOURS, and back up
   the database first as usual. Rerun it any time; existing indexes are kept.
   ============================================================================ */
SET NOCOUNT ON;
USE [PGR-DMTS];
GO

IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_ticket_history_ticket_time' AND object_id=OBJECT_ID('dbo.ticket_history'))
    CREATE NONCLUSTERED INDEX IX_dmts_ticket_history_ticket_time
        ON dbo.ticket_history (ticket_id, entered_at DESC, id DESC)
        INCLUDE (action, office_ab, out_time, destination_office, entered_by, entered_by_name, duration_minutes);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_ticket_history_ticket_action' AND object_id=OBJECT_ID('dbo.ticket_history'))
    CREATE NONCLUSTERED INDEX IX_dmts_ticket_history_ticket_action
        ON dbo.ticket_history (ticket_id, action, entered_at DESC)
        INCLUDE (office_ab, out_time, destination_office);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_tickets_status_office' AND object_id=OBJECT_ID('dbo.tickets'))
    CREATE NONCLUSTERED INDEX IX_dmts_tickets_status_office
        ON dbo.tickets (current_status, current_office)
        INCLUDE (is_active, completed, destination_office, tracking_number);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_tickets_office' AND object_id=OBJECT_ID('dbo.tickets'))
    CREATE NONCLUSTERED INDEX IX_dmts_tickets_office
        ON dbo.tickets (current_office)
        INCLUDE (current_status, is_active, completed);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_tickets_tracking' AND object_id=OBJECT_ID('dbo.tickets'))
    CREATE NONCLUSTERED INDEX IX_dmts_tickets_tracking
        ON dbo.tickets (tracking_number);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_odh_doc_time' AND object_id=OBJECT_ID('dbo.office_documents_history'))
    CREATE NONCLUSTERED INDEX IX_dmts_odh_doc_time
        ON dbo.office_documents_history (doc_id, entered_at DESC, id DESC)
        INCLUDE (action, office_ab, destination_office, entered_by);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_odh_doc_action' AND object_id=OBJECT_ID('dbo.office_documents_history'))
    CREATE NONCLUSTERED INDEX IX_dmts_odh_doc_action
        ON dbo.office_documents_history (doc_id, action, entered_at DESC)
        INCLUDE (office_ab, destination_office);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_od_status_office' AND object_id=OBJECT_ID('dbo.office_documents'))
    CREATE NONCLUSTERED INDEX IX_dmts_od_status_office
        ON dbo.office_documents (status, current_office)
        INCLUDE (tracking_number);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name='IX_dmts_od_tracking' AND object_id=OBJECT_ID('dbo.office_documents'))
    CREATE NONCLUSTERED INDEX IX_dmts_od_tracking
        ON dbo.office_documents (tracking_number);
GO

PRINT 'Index check complete.';
SELECT OBJECT_NAME(i.object_id) AS table_name, i.name AS index_name
FROM sys.indexes i
WHERE i.name LIKE 'IX_dmts_%'
ORDER BY table_name, index_name;
GO
