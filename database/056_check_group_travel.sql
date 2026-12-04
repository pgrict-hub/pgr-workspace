/*
 * PGR-WORKSPACE v4.3.0 — 056_check_group_travel.sql   (READ-ONLY: changes nothing)
 * RUN ON: the Tracking System (DMTS) database after 055.
 * Shows: whether 055 is in place (the two tables, the one-valid-order index, the old constraint replaced), Travel Orders that have
 * no link row yet, requests with more than one valid Travel Order (expected: none), and how many requests carry several travellers.
 */
SET NOEXEC OFF;
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL
        RAISERROR(N'[%s] is the PGR-WORKSPACE (OG) database. Run this check on the Tracking System (DMTS) database. Nothing was read.', 16, 1, @db);
    ELSE
        RAISERROR(N'[%s] has no Travel Orders (dbo.portal_travel_orders). Select the Tracking System (DMTS) database and run again.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'== 056 group travel check on [' + DB_NAME() + N']';
SELECT N'dbo.portal_request_travellers' AS [object], CASE WHEN OBJECT_ID(N'dbo.portal_request_travellers', N'U') IS NULL THEN N'MISSING — run 055' ELSE N'ok' END AS [state]
UNION ALL SELECT N'dbo.portal_travel_order_requests', CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_requests', N'U') IS NULL THEN N'MISSING — run 055' ELSE N'ok' END
UNION ALL SELECT N'one valid Travel Order per request (UX_portal_travel_orders_req_issued)', CASE WHEN NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_travel_orders_req_issued' AND object_id = OBJECT_ID(N'dbo.portal_travel_orders')) THEN N'MISSING — run 055' ELSE N'ok' END
UNION ALL SELECT N'UQ_portal_travel_orders_req replaced', CASE WHEN OBJECT_ID(N'dbo.UQ_portal_travel_orders_req', N'UQ') IS NOT NULL THEN N'NOT YET — run 055' ELSE N'ok' END
UNION ALL SELECT N'migration group_travel_v430', CASE WHEN OBJECT_ID(N'dbo.portal_workflow_migrations', N'U') IS NULL OR NOT EXISTS (SELECT 1 FROM dbo.portal_workflow_migrations WHERE key_name = 'group_travel_v430') THEN N'MISSING — run 055' ELSE N'ok' END;
GO
IF OBJECT_ID(N'dbo.portal_request_travellers', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_order_requests', N'U') IS NOT NULL
EXEC (N'
SELECT N''Travel Orders without a link row (run 055 again to add them)'' AS section, o.id, o.request_id, o.printed_no, o.status, o.issued_at
FROM dbo.portal_travel_orders o WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_travel_order_requests l WHERE l.order_id = o.id) ORDER BY o.id;
SELECT N''Requests with more than one valid Travel Order (expected: none)'' AS section, l.request_id, COUNT(*) AS valid_orders
FROM dbo.portal_travel_order_requests l JOIN dbo.portal_travel_orders o ON o.id = l.order_id
WHERE o.status = ''issued'' GROUP BY l.request_id HAVING COUNT(*) > 1;
SELECT N''Requests for several employees'' AS section, COUNT(DISTINCT t.request_id) AS requests, SUM(CASE WHEN t.removed_at IS NULL THEN 1 ELSE 0 END) AS travellers_now,
       SUM(CASE WHEN t.removed_at IS NULL THEN 0 ELSE 1 END) AS travellers_removed
FROM dbo.portal_request_travellers t;
SELECT N''Travel Orders covering several requests'' AS section, l.order_id, o.printed_no, o.status, COUNT(*) AS requests
FROM dbo.portal_travel_order_requests l JOIN dbo.portal_travel_orders o ON o.id = l.order_id
GROUP BY l.order_id, o.printed_no, o.status HAVING COUNT(*) > 1 ORDER BY l.order_id DESC;');
GO
