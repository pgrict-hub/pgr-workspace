/*
 * PGR-WORKSPACE v4.17.0 rollback - removes the task Status column (dbo.PRJ_Tasks.Health).
 * Put the v4.16.0 files back FIRST (the v4.17.0 files keep working without the column, but there is no need for it then).
 * Refuses while any task has a Status set, unless @force = 1 (the Status values are then lost).
 */
SET XACT_ABORT ON;
SET NOCOUNT ON;
DECLARE @force bit = 0;   -- set to 1 to drop the column even though tasks have a Status

DECLARE @used int = 0;
IF COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NOT NULL   -- read through dynamic SQL: the batch still compiles once the column is gone
    EXEC sys.sp_executesql N'SELECT @n = COUNT(*) FROM dbo.PRJ_Tasks WHERE Health IS NOT NULL', N'@n int OUTPUT', @n = @used OUTPUT;
IF @used > 0 AND @force = 0
    THROW 50010, 'Some tasks have a Status. Set @force = 1 to remove the column anyway (those values are lost).', 1;

BEGIN TRAN;
IF EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_PRJ_Tasks_Health')
    ALTER TABLE dbo.PRJ_Tasks DROP CONSTRAINT CK_PRJ_Tasks_Health;
IF COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NOT NULL
    EXEC sys.sp_executesql N'ALTER TABLE dbo.PRJ_Tasks DROP COLUMN Health';
IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NOT NULL
    DELETE dbo.WS_Migrations WHERE KeyName = N'078.task_health';
COMMIT;
SELECT 'rolled back' AS result, CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NULL THEN 1 ELSE 0 END AS health_removed;
