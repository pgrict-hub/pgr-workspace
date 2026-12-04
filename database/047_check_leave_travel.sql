/*
 * PGR-WORKSPACE v4.0.6 — 047_check_leave_travel.sql   (READ-ONLY: changes nothing)
 * RUN ON: the Tracking System (DMTS) database after 045, and again on the OG database after 046 — it shows the part that
 * belongs to the database it runs on.
 *   DMTS database: tables and columns present, assignments (who is HR Manager / HR staff / PBO / Governor, and which
 *                  offices have no department head), requests by flow and stage, the legacy in-flight list that needs the
 *                  owner's action, leave balances reconciled with the credit movements, Travel Orders and number gaps.
 *   OG database:   the Leave / Travel module settings and the Administration right 'workflow'.
 */
SET NOEXEC OFF;
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.portal_requests', N'U') IS NOT NULL
BEGIN
    PRINT N'== Tracking System (DMTS) database [' + DB_NAME() + N']';
    SELECT N'dbo.portal_roles' AS [object], CASE WHEN OBJECT_ID(N'dbo.portal_roles', N'U') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END AS [state]
    UNION ALL SELECT N'dbo.portal_budget_reviews', CASE WHEN OBJECT_ID(N'dbo.portal_budget_reviews', N'U') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'dbo.portal_travel_orders', CASE WHEN OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'dbo.portal_travel_order_seq', CASE WHEN OBJECT_ID(N'dbo.portal_travel_order_seq', N'U') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'portal_requests.flow_version / stage', CASE WHEN COL_LENGTH(N'dbo.portal_requests', N'flow_version') IS NULL OR COL_LENGTH(N'dbo.portal_requests', N'stage') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'portal_actions.from_stage / to_stage', CASE WHEN COL_LENGTH(N'dbo.portal_actions', N'from_stage') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'portal_files.is_complete', CASE WHEN COL_LENGTH(N'dbo.portal_files', N'is_complete') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END
    UNION ALL SELECT N'portal_credits.additional_credits', CASE WHEN COL_LENGTH(N'dbo.portal_credits', N'additional_credits') IS NULL THEN N'MISSING — run 045' ELSE N'ok' END;
    IF OBJECT_ID(N'dbo.portal_roles', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.portal_requests', N'stage') IS NOT NULL
    EXEC (N'
    SELECT N''Assignments'' AS section, r.role, e.full_name, r.holder, r.designation, r.is_active, r.effective_from, r.effective_to, r.source, r.reason
    FROM dbo.portal_roles r JOIN dbo.portal_employees e ON e.id = r.employee_id WHERE r.deleted = 0 ORDER BY r.role, r.holder, e.full_name;
    SELECT N''Problem: no HR Manager assigned'' AS problem WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_roles WHERE role = ''hr_manager'' AND deleted = 0 AND is_active = 1)
    UNION ALL SELECT N''Problem: no PBO budget officer assigned'' WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_roles WHERE role = ''pbo'' AND deleted = 0 AND is_active = 1)
    UNION ALL SELECT N''Problem: no Governor assigned'' WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_roles WHERE role = ''governor'' AND deleted = 0 AND is_active = 1)
    UNION ALL SELECT N''Problem: more than one primary Governor'' WHERE (SELECT COUNT(*) FROM dbo.portal_roles WHERE role = ''governor'' AND holder = ''primary'' AND deleted = 0 AND is_active = 1) > 1;
    SELECT N''Offices of employees with no department head (leave / travel)'' AS section, e.office_ab, k.kind, COUNT(*) AS employees
    FROM dbo.portal_employees e CROSS JOIN (VALUES (''leave''), (''travel'')) k(kind)
    WHERE e.is_active = 1 AND e.office_ab <> N'''' AND NOT EXISTS (SELECT 1 FROM dbo.portal_heads h WHERE h.office_ab = e.office_ab AND h.kind = k.kind AND h.deleted = 0 AND h.is_active = 1)
    GROUP BY e.office_ab, k.kind ORDER BY e.office_ab, k.kind;
    SELECT N''Employees with no office (cannot file)'' AS section, COUNT(*) AS employees FROM dbo.portal_employees WHERE is_active = 1 AND office_ab = N'''';
    SELECT N''Requests by flow and stage'' AS section, kind, flow_version, status, stage, COUNT(*) AS requests FROM dbo.portal_requests GROUP BY kind, flow_version, status, stage ORDER BY kind, flow_version, status, stage;
    SELECT N''Legacy in-flight requests waiting for their owner (withdraw to draft and file again)'' AS section, r.id, r.kind, r.status, e.full_name, r.date_from, r.date_to
    FROM dbo.portal_requests r JOIN dbo.portal_employees e ON e.id = r.employee_id WHERE r.stage = ''legacy_review'' ORDER BY r.id;
    SELECT N''Reconciliation: approved leave (PGR sequence) without a credit debit'' AS section, r.id, r.employee_id
    FROM dbo.portal_requests r WHERE r.kind = ''leave'' AND r.flow_version = 2 AND r.status IN (''approved'', ''cancel_pending'') AND NOT EXISTS (SELECT 1 FROM dbo.portal_credit_movements m WHERE m.request_id = r.id AND m.action = ''debit'');
    SELECT N''Reconciliation: cancelled leave (PGR sequence) debited but not reversed'' AS section, r.id, r.employee_id
    FROM dbo.portal_requests r WHERE r.kind = ''leave'' AND r.flow_version = 2 AND r.status = ''cancelled'' AND EXISTS (SELECT 1 FROM dbo.portal_credit_movements m WHERE m.request_id = r.id AND m.action = ''debit'') AND NOT EXISTS (SELECT 1 FROM dbo.portal_credit_movements m WHERE m.request_id = r.id AND m.action = ''reverse'');
    SELECT N''Reconciliation: approved travel (PGR sequence) without a Travel Order'' AS section, r.id
    FROM dbo.portal_requests r WHERE r.kind = ''travel'' AND r.flow_version = 2 AND r.status IN (''approved'', ''cancel_pending'') AND NOT EXISTS (SELECT 1 FROM dbo.portal_travel_orders o WHERE o.request_id = r.id);
    SELECT N''Travel Orders'' AS section, order_year, COUNT(*) AS issued, MIN(order_seq) AS first_no, MAX(order_seq) AS last_no, SUM(CASE WHEN status = ''voided'' THEN 1 ELSE 0 END) AS voided FROM dbo.portal_travel_orders GROUP BY order_year ORDER BY order_year;
    SELECT N''Travel Order number gaps'' AS section, o.order_year, o.order_seq + 1 AS gap_starts_at FROM dbo.portal_travel_orders o WHERE NOT EXISTS (SELECT 1 FROM dbo.portal_travel_orders n WHERE n.order_year = o.order_year AND n.order_seq = o.order_seq + 1) AND o.order_seq < (SELECT MAX(order_seq) FROM dbo.portal_travel_orders m WHERE m.order_year = o.order_year);');
END
ELSE IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL
BEGIN
    PRINT N'== PGR-WORKSPACE (OG) database [' + DB_NAME() + N']';
    IF OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL
    EXEC (N'
    SELECT N''Leave & Travel approvers right (workflow)'' AS section, u.full_name, u.username, u.status
    FROM dbo.PGR_AdminRights r JOIN dbo.og_users u ON u.id = r.UserId WHERE r.RightKey = N''workflow'' ORDER BY u.full_name;
    SELECT N''Accounts with Leave or Travel turned off'' AS section, u.full_name, m.ModuleKey, CASE m.Access WHEN ''D'' THEN N''off'' ELSE N''on'' END AS setting
    FROM dbo.PGR_ModuleAccess m JOIN dbo.og_users u ON u.id = m.UserId WHERE m.ModuleKey IN (''leave'', ''travel'') ORDER BY u.full_name, m.ModuleKey;
    SELECT KeyName, AppliedAt, Detail FROM dbo.PGR_Migrations WHERE KeyName LIKE N''046.%'';');
    ELSE PRINT N'Run 040_pgr_access_rights.sql first.';
END
ELSE PRINT N'This is neither the Tracking System (DMTS) nor the PGR-WORKSPACE (OG) database. Nothing to show.';
GO
