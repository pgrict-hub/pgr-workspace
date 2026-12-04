/*
 * PGR-WORKSPACE v4.17.0 - Projects: task Status (On track / At risk / Off track) shown in the List and Board.
 * Run on the WORKSPACE database (PGR-WORKSPACE; on the test copy PGR-WORKSPACE-TEST). Safe to run again: every step is made only if missing.
 * Needs 061 (the PRJ_ tables), 063 (dbo.WS_Migrations).
 *   dbo.PRJ_Tasks.Health   how the task is going: on_track, at_risk, off_track, or NULL (not set)
 *                          (separate from Status, which stays open / done / missed / cancelled)
 * The project's own status (Set status) already exists in dbo.PRJ_ProjectStatus; nothing changes there.
 * The app works BEFORE this script is run: the Status column is simply not offered.
 * Rollback: 078_pgr_task_health_rollback.sql
 */
SET XACT_ABORT ON;
SET NOCOUNT ON;
BEGIN TRAN;

IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NULL
    THROW 50001, 'Run 063 first (dbo.WS_Migrations is missing).', 1;
IF OBJECT_ID(N'dbo.PRJ_Tasks', N'U') IS NULL
    THROW 50002, 'Run 061 first (the Projects tables are missing).', 1;

IF COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NULL
    ALTER TABLE dbo.PRJ_Tasks ADD Health nvarchar(20) NULL;
-- the check names the new column, so it is compiled separately (one batch, no GO needed)
IF NOT EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_PRJ_Tasks_Health')
    EXEC sys.sp_executesql N'ALTER TABLE dbo.PRJ_Tasks ADD CONSTRAINT CK_PRJ_Tasks_Health CHECK (Health IS NULL OR Health IN (N''on_track'', N''at_risk'', N''off_track''))';

IF NOT EXISTS (SELECT 1 FROM dbo.WS_Migrations WHERE KeyName = N'078.task_health')
    INSERT dbo.WS_Migrations (KeyName, AppliedAt, Note) VALUES (N'078.task_health', SYSUTCDATETIME(), N'v4.17.0: Projects task Status column (PRJ_Tasks.Health)');

COMMIT;
SELECT 'ok' AS result,
       CASE WHEN COL_LENGTH(N'dbo.PRJ_Tasks', N'Health') IS NOT NULL THEN 1 ELSE 0 END AS health,
       CASE WHEN EXISTS (SELECT 1 FROM sys.check_constraints WHERE name = N'CK_PRJ_Tasks_Health') THEN 1 ELSE 0 END AS health_check;
