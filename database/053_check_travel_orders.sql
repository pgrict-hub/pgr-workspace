/*
 * PGR-WORKSPACE v4.1.1 — 053_check_travel_orders.sql   (READ-ONLY: changes nothing)
 * RUN ON: the Tracking System (DMTS) database after 052.
 * Shows: whether 052 is in place, the Travel Orders of each month with their first and last numbers, gaps in the monthly
 * numbers, approved Travel Orders whose PDF has not been made yet, and the latest email result of each Travel Order.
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
PRINT N'== 053 Travel Order check on [' + DB_NAME() + N']';
SELECT N'dbo.portal_travel_order_month_seq' AS [object], CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_month_seq', N'U') IS NULL THEN N'MISSING — run 052' ELSE N'ok' END AS [state]
UNION ALL SELECT N'dbo.portal_travel_order_files', CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_files', N'U') IS NULL THEN N'MISSING — run 052' ELSE N'ok' END
UNION ALL SELECT N'dbo.portal_travel_order_mail', CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_mail', N'U') IS NULL THEN N'MISSING — run 052' ELSE N'ok' END
UNION ALL SELECT N'portal_travel_orders.order_month / month_seq / printed_no',
    CASE WHEN COL_LENGTH(N'dbo.portal_travel_orders', N'order_month') IS NULL OR COL_LENGTH(N'dbo.portal_travel_orders', N'month_seq') IS NULL
           OR COL_LENGTH(N'dbo.portal_travel_orders', N'printed_no') IS NULL THEN N'MISSING — run 052' ELSE N'ok' END
UNION ALL SELECT N'monthly-number index', CASE WHEN NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_travel_orders_month') THEN N'MISSING — run 052' ELSE N'ok' END;
GO
IF OBJECT_ID(N'dbo.portal_travel_order_files', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_order_mail', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.portal_travel_orders', N'printed_no') IS NOT NULL
EXEC (N'
SELECT N''Travel Orders per month'' AS section, order_year, order_month, COUNT(*) AS issued, MIN(month_seq) AS first_no, MAX(month_seq) AS last_no,
       SUM(CASE WHEN status = ''voided'' THEN 1 ELSE 0 END) AS voided
FROM dbo.portal_travel_orders WHERE month_seq IS NOT NULL GROUP BY order_year, order_month ORDER BY order_year DESC, order_month DESC;
SELECT N''Monthly number gaps (a number skipped, e.g. after a failed approval)'' AS section, o.order_year, o.order_month, o.month_seq + 1 AS gap_starts_at
FROM dbo.portal_travel_orders o
WHERE o.month_seq IS NOT NULL
  AND NOT EXISTS (SELECT 1 FROM dbo.portal_travel_orders n WHERE n.order_year = o.order_year AND n.order_month = o.order_month AND n.month_seq = o.month_seq + 1)
  AND o.month_seq < (SELECT MAX(m.month_seq) FROM dbo.portal_travel_orders m WHERE m.order_year = o.order_year AND m.order_month = o.order_month)
ORDER BY o.order_year, o.order_month, o.month_seq;
SELECT N''Issued Travel Orders without a saved PDF (it is made the first time it is opened or sent)'' AS section, o.printed_no, o.order_year, o.issued_at
FROM dbo.portal_travel_orders o WHERE o.status = ''issued'' AND o.printed_no IS NOT NULL AND NOT EXISTS (SELECT 1 FROM dbo.portal_travel_order_files f WHERE f.order_id = o.id)
ORDER BY o.issued_at DESC;
SELECT N''Latest email result per Travel Order'' AS section, x.result, COUNT(*) AS travel_orders
FROM (SELECT m.order_id, m.result, ROW_NUMBER() OVER (PARTITION BY m.order_id ORDER BY m.id DESC) AS rn FROM dbo.portal_travel_order_mail m) x
WHERE x.rn = 1 GROUP BY x.result ORDER BY x.result;');
GO
