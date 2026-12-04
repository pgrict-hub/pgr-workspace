-- 082_pgr_leave_credits_card.sql - PGR-WORKSPACE v5.5.0 Leave Credits card (HR). Run on the Workspace database (PGR-WORKSPACE). Safe to run again.
-- Adds one read-only stored procedure; no table changes. Rollback: 082_pgr_leave_credits_card_rollback.sql
SET NOCOUNT ON;
IF OBJECT_ID(N'dbo.portal_credits', N'U') IS NULL OR OBJECT_ID(N'dbo.portal_employees', N'U') IS NULL THROW 50001, 'Leave and Travel (045/050/063) are not installed in this database.', 1;
GO
-- Active employees who have no leave balance on file yet (HR enters their opening balance). Name or office search, 20 a page.
CREATE OR ALTER PROCEDURE dbo.usp_Leave_NoBalanceList @Q nvarchar(60) = NULL, @Page int = 1, @PageSize int = 20
AS
BEGIN
    SET NOCOUNT ON; SET XACT_ABORT ON;
    DECLARE @text nvarchar(60) = LTRIM(RTRIM(ISNULL(@Q, N'')));
    DECLARE @like nvarchar(200) = N'%' + REPLACE(REPLACE(REPLACE(@text, N'[', N'[[]'), N'%', N'[%]'), N'_', N'[_]') + N'%';
    IF @Page IS NULL OR @Page < 1 SET @Page = 1;
    IF @PageSize IS NULL OR @PageSize < 1 OR @PageSize > 100 SET @PageSize = 20;
    SELECT e.id AS employee_id, e.full_name, e.office_ab, e.position, COUNT(*) OVER () AS total
    FROM dbo.portal_employees e
    WHERE e.is_active = 1
      AND NOT EXISTS (SELECT 1 FROM dbo.portal_credits c WHERE c.employee_id = e.id AND c.deleted = 0)
      AND (@text = N'' OR e.full_name LIKE @like OR e.office_ab LIKE @like)
    ORDER BY e.full_name, e.id
    OFFSET (@Page - 1) * @PageSize ROWS FETCH NEXT @PageSize ROWS ONLY;
END
GO
