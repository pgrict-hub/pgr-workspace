/*
 * PGR-WORKSPACE v4.0.6 — 046_pgr_workflow_rights.sql          (phases 5 and 6: Leave Request and Travel Request rights)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * NEEDS:  040_pgr_access_rights.sql (phase 1). Run 045_pgr_leave_travel_dmts.sql on the Tracking System database as well.
 * SAFE:   re-runnable; adds only what is missing; drops, deletes and truncates nothing. Module access rows are not touched:
 *         Leave and Travel are ON by default for every active account (the same default as Home, Today, Chats, Tasks and
 *         the Tracking System) until an administrator turns them off for a person in Users & Access Rights.
 *
 * WHAT IT DOES (once, recorded in dbo.PGR_Migrations as 046.workflow_right)
 *   The new Administration function "Leave & Travel approvers" (right key 'workflow': who is HR Manager, department heads,
 *   PBO budget officers and the Governor) is given to the active Super Users that already hold "Users & Access Rights"
 *   AND have the Administration box ticked — they could give it to themselves in one click, so nothing new is conferred.
 *   Everybody else keeps exactly the rights they have. The right gives NO approval authority: an administrator who is not
 *   also an assigned approver cannot decide a single leave or travel request.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 046_pgr_workflow_rights.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''); the DMTS script is 045_pgr_leave_travel_dmts.sql. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the HRMIS database. Run 046_pgr_workflow_rights.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the PGR-WORKSPACE (OG) database (no dbo.og_users / dbo.og_meta). Select the database in connection.php ''database''. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
IF OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL OR COL_LENGTH(N'dbo.og_users', N'admin_access') IS NULL
BEGIN
    RAISERROR(N'STOP: this database has the OG tables but not the PGR access-rights tables from script 040. If it is the PGR-WORKSPACE database, run 040_pgr_access_rights.sql on it first. If it is the OLDER OG Workspace database, stop: nothing from PGR-WORKSPACE is installed there except 049_pgr_sso_receiver.sql. Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'046_pgr_workflow_rights.sql on database [' + DB_NAME() + N']';
GO
EXEC (N'
SET XACT_ABORT ON;
BEGIN TRY
    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WITH (UPDLOCK, HOLDLOCK) WHERE KeyName = N''046.workflow_right'')
    BEGIN
        DECLARE @n int;
        INSERT dbo.PGR_AdminRights (UserId, RightKey, GrantedBy)
        SELECT u.id, N''workflow'', NULL
        FROM dbo.og_users u
        WHERE u.status = N''active'' AND u.login_allowed = 1 AND u.is_super_user = 1 AND u.admin_access = 1
          AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id AND r.RightKey = N''users'')
          AND NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights x WHERE x.UserId = u.id AND x.RightKey = N''workflow'');
        SET @n = @@ROWCOUNT;
        UPDATE u SET rights_version = rights_version + 1 FROM dbo.og_users u WHERE EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id AND r.RightKey = N''workflow'') AND u.is_super_user = 1 AND u.admin_access = 1 AND @n > 0;
        INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N''046.workflow_right'', N''Leave & Travel approvers right given to access managers: '' + CONVERT(nvarchar(20), @n));
    END
    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;');
GO
PRINT N'046 finished. Leave Request and Travel Request are on by default for every active account. Assign the approvers in Administration > Leave & Travel approvers.';
EXEC (N'SELECT u.full_name, u.username, CASE WHEN r.UserId IS NULL THEN N''no'' ELSE N''yes'' END AS can_assign_leave_travel_approvers
FROM dbo.og_users u LEFT JOIN dbo.PGR_AdminRights r ON r.UserId = u.id AND r.RightKey = N''workflow''
WHERE u.is_super_user = 1 AND u.admin_access = 1 ORDER BY u.full_name;');
GO
