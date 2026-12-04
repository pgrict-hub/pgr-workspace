/*
 * PGR-WORKSPACE v4.0 — 041_check_document_rights.sql           (phase 2, READ-ONLY)
 * RUN ON: the OG database (connection.php 'database', normally [PGR-OG]), after 041_pgr_document_rights.sql.
 * SAFE:   SELECT statements only. Changes nothing.
 *
 * Shows who holds which Super User document right and whether it applies now. A right applies only while the account is
 * active, may sign in and is a Super User, and (except "view") only together with "view_all".
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL OR OBJECT_ID(N'dbo.og_users', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. This check belongs on the PGR-WORKSPACE (OG) database (connection.php ''database''). It changes nothing.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL
        RAISERROR(N'STOP: 041_pgr_document_rights.sql has not been run on [%s] yet (run 040, then 041, on this database). This check changes nothing.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the PGR-WORKSPACE (OG) database. Select the database in connection.php ''database''. This check changes nothing.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
SELECT u.id AS [Account], u.full_name AS [Name], u.username AS [Username], u.status AS [Status],
       CASE WHEN u.login_allowed = 1 THEN N'yes' ELSE N'no' END AS [May sign in],
       CASE WHEN u.is_super_user = 1 THEN N'yes' ELSE N'no' END AS [Super User],
       r.RightKey AS [Document right], ISNULL(r.OfficeScope, CASE WHEN r.RightKey = 'create_any' THEN N'(any office)' ELSE N'' END) AS [Offices],
       CASE WHEN u.status = N'active' AND u.login_allowed = 1 AND u.is_super_user = 1
             AND (r.RightKey = 'view_all' OR EXISTS (SELECT 1 FROM dbo.PGR_DocRights v WHERE v.UserId = r.UserId AND v.RightKey = 'view_all'))
            THEN N'applies' ELSE N'stored, does not apply now' END AS [Effect],
       r.GrantedAt AS [Granted (UTC)], g.full_name AS [Granted by]
FROM dbo.PGR_DocRights r
JOIN dbo.og_users u ON u.id = r.UserId
LEFT JOIN dbo.og_users g ON g.id = r.GrantedBy
ORDER BY u.full_name, CASE r.RightKey WHEN 'view_all' THEN 1 WHEN 'search_all' THEN 2 WHEN 'create_any' THEN 3 WHEN 'edit_all' THEN 4 WHEN 'delete_all' THEN 5 WHEN 'print_all' THEN 6 ELSE 7 END;
GO
SELECT r.RightKey AS [Document right], COUNT(*) AS [Accounts holding it] FROM dbo.PGR_DocRights r GROUP BY r.RightKey ORDER BY r.RightKey;
GO
SET NOEXEC OFF;
GO
