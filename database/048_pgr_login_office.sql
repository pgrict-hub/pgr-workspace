/*
 * PGR-WORKSPACE v4.0.7 — 048_pgr_login_office.sql      (Position, Department and office code from the HRMIS login procedure)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * NEEDS:  040_pgr_access_rights.sql (phase 1).
 * SAFE:   re-runnable; adds one nullable column and nothing else; drops, deletes, truncates and updates NOTHING; the HRMIS
 *         database is never touched. Existing people keep every value they have today — the column fills in at each
 *         person's next sign-in, from the row the HRMIS login procedure returns (the same row DMTS reads).
 *
 * WHAT IT DOES
 *   Adds dbo.og_users.office_ab  nvarchar(100) NULL  — the person's office code as the login procedure reports it
 *   (columns tried: OfficeAb, Office_Ab, OfficeCode, Office, DeptCode). Position and Department already have columns; from
 *   v4.0.7 they are refreshed from the same row at every HRMIS sign-in. Without this script the application keeps working:
 *   Position and Department still come from the login row, only the office code is not stored.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 048_pgr_login_office.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the HRMIS database. Run 048_pgr_login_office.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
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
PRINT N'048_pgr_login_office.sql on database [' + DB_NAME() + N']';
GO
IF COL_LENGTH(N'dbo.og_users', N'office_ab') IS NULL
    EXEC (N'ALTER TABLE dbo.og_users ADD office_ab nvarchar(100) NULL;');
GO
EXEC (N'
IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N''048.login_office'')
    INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N''048.login_office'', N''og_users.office_ab added: office code from the HRMIS login procedure row'');');
GO
PRINT N'048 finished. Position, Department and the office code now follow the HRMIS login procedure at every sign-in.';
EXEC (N'SELECT COUNT(*) AS accounts, SUM(CASE WHEN office_ab IS NULL OR office_ab = N'''' THEN 0 ELSE 1 END) AS with_office_code,
        SUM(CASE WHEN position IS NULL OR position = N'''' THEN 0 ELSE 1 END) AS with_position,
        SUM(CASE WHEN department IS NULL OR department = N'''' THEN 0 ELSE 1 END) AS with_department FROM dbo.og_users;');
GO
