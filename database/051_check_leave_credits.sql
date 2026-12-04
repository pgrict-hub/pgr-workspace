/*
 * PGR-WORKSPACE v4.1.0 — 051_check_leave_credits.sql   (READ-ONLY: changes nothing)
 * RUN ON: the Tracking System (DMTS) database after 050.
 * Shows: whether 050 is in place, balances that have no earnings month yet, the oldest and newest earnings month, the
 * monthly postings and yearly runs, how many balances have this year's yearly credits, and any balance whose leave card
 * does not add up to it (for example a balance changed outside PGR-WORKSPACE, such as in the old employee portal).
 */
SET NOEXEC OFF;
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.portal_credits', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL
        RAISERROR(N'[%s] is the PGR-WORKSPACE (OG) database. Run this check on the Tracking System (DMTS) database. Nothing was read.', 16, 1, @db);
    ELSE
        RAISERROR(N'[%s] has no leave balances (dbo.portal_credits). Select the Tracking System (DMTS) database and run again.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'== 051 leave credits check on [' + DB_NAME() + N']';
SELECT N'dbo.portal_credit_ledger' AS [object], CASE WHEN OBJECT_ID(N'dbo.portal_credit_ledger', N'U') IS NULL THEN N'MISSING — run 050' ELSE N'ok' END AS [state]
UNION ALL SELECT N'dbo.portal_credit_periods', CASE WHEN OBJECT_ID(N'dbo.portal_credit_periods', N'U') IS NULL THEN N'MISSING — run 050' ELSE N'ok' END
UNION ALL SELECT N'dbo.portal_credit_post_exceptions', CASE WHEN OBJECT_ID(N'dbo.portal_credit_post_exceptions', N'U') IS NULL THEN N'MISSING — run 050' ELSE N'ok' END
UNION ALL SELECT N'portal_credits.earned_through / solo_parent_until / year_opened / cert_version',
    CASE WHEN COL_LENGTH(N'dbo.portal_credits', N'earned_through') IS NULL OR COL_LENGTH(N'dbo.portal_credits', N'solo_parent_until') IS NULL
           OR COL_LENGTH(N'dbo.portal_credits', N'year_opened') IS NULL OR COL_LENGTH(N'dbo.portal_credits', N'cert_version') IS NULL THEN N'MISSING — run 050' ELSE N'ok' END
UNION ALL SELECT N'ledger once-index', CASE WHEN NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'UX_portal_credit_ledger_once') THEN N'MISSING — run 050' ELSE N'ok' END;
GO
IF OBJECT_ID(N'dbo.portal_credit_ledger', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_credit_periods', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.portal_credits', N'cert_version') IS NOT NULL
EXEC (N'
SELECT N''Balances without an earnings month (HR sets it in the balance dialog; they are not posted until then)'' AS section, e.full_name, c.as_of
FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id = c.employee_id WHERE c.deleted = 0 AND c.earned_through IS NULL ORDER BY e.full_name;
SELECT N''Earnings months on file'' AS section, MIN(earned_through) AS oldest, MAX(earned_through) AS newest, COUNT(*) AS balances FROM dbo.portal_credits WHERE deleted = 0;
SELECT N''Monthly postings and yearly runs'' AS section, p.kind, p.period, p.started_at, e.full_name AS started_by, p.done_at, p.employees
FROM dbo.portal_credit_periods p LEFT JOIN dbo.portal_employees e ON e.id = p.started_by ORDER BY p.kind, p.period DESC;
SELECT N''Yearly credits for this year'' AS section, SUM(CASE WHEN c.year_opened >= YEAR(GETDATE()) THEN 1 ELSE 0 END) AS posted, COUNT(*) AS active_balances
FROM dbo.portal_credits c JOIN dbo.portal_employees e ON e.id = c.employee_id WHERE c.deleted = 0 AND e.is_active = 1;
SELECT N''Leave card does not add up to the balance (should be empty)'' AS section, e.full_name, x.leave_type, x.balance, x.card_total
FROM (SELECT c.employee_id, N''Vacation Leave'' AS leave_type, c.vacation AS balance, SUM(l.days) AS card_total
      FROM dbo.portal_credits c JOIN dbo.portal_credit_ledger l ON l.employee_id = c.employee_id AND l.leave_type = N''Vacation Leave'' AND l.credit_id IS NULL
      WHERE c.deleted = 0 GROUP BY c.employee_id, c.vacation
      UNION ALL
      SELECT c.employee_id, N''Sick Leave'', c.sick, SUM(l.days)
      FROM dbo.portal_credits c JOIN dbo.portal_credit_ledger l ON l.employee_id = c.employee_id AND l.leave_type = N''Sick Leave'' AND l.credit_id IS NULL
      WHERE c.deleted = 0 GROUP BY c.employee_id, c.sick) x
JOIN dbo.portal_employees e ON e.id = x.employee_id WHERE x.card_total <> x.balance ORDER BY e.full_name, x.leave_type;
SELECT N''Leave card lines by event'' AS section, event, COUNT(*) AS lines FROM dbo.portal_credit_ledger GROUP BY event ORDER BY event;');
GO
