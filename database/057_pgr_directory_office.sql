/*
 * PGR-WORKSPACE v4.5.0 — 057_pgr_directory_office.sql      (the people directory: an office set by a Super User for a person who has none)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * NEEDS:  040_pgr_access_rights.sql (phase 1).
 * SAFE:   re-runnable; creates one table if it is missing and nothing else; drops, deletes, truncates and updates NOTHING; the HRMIS
 *         database and the Tracking System database are never touched. Existing people, offices and sign-ins are not changed.
 *
 * WHAT IT DOES
 *   Creates dbo.PGR_DirectoryOffice — one row per HRMIS employee whose office a Super User set by hand (People without an office):
 *     HrmisId   the employee's HRMIS id (UsersProfile.UsersProfileId)
 *     OfficeAb  the office code the Super User chose (an office of the office list)
 *     SetBy     the og_users.id of the Super User who set it
 *     SetAt     when (UTC)
 *   A row beats every other source of the person's office; deleting it in the application gives the person back the office HRMIS,
 *   the last sign-in, the Tracking System or the Leave and Travel record gives. There is NO foreign key on purpose: in v4.6.0 this table
 *   moves to the PGR-WORKSPACE database together with the people tables.
 *
 * Without this script the directory keeps working (offices come from HRMIS and the sign-ins); a Super User then cannot set an office by hand
 * and the Installation check says so.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 057_pgr_directory_office.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the HRMIS database. Run 057_pgr_directory_office.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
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
PRINT N'057_pgr_directory_office.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.PGR_DirectoryOffice', N'U') IS NULL
    CREATE TABLE dbo.PGR_DirectoryOffice (
        HrmisId nvarchar(128) NOT NULL CONSTRAINT PK_PGR_DirectoryOffice PRIMARY KEY,
        OfficeAb nvarchar(100) NOT NULL CONSTRAINT CK_PGR_DirectoryOffice_Ab CHECK (LEN(LTRIM(RTRIM(OfficeAb))) > 0),
        SetBy int NOT NULL,
        SetAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_DirectoryOffice_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.PGR_DirectoryOffice', N'U') IS NOT NULL
BEGIN
    EXEC (N'SELECT COUNT(*) AS offices_set_by_hand FROM dbo.PGR_DirectoryOffice;');
    PRINT N'057 finished: dbo.PGR_DirectoryOffice EXISTS. A Super User can now set the office of a person who has none.';
END
ELSE
    PRINT N'057 did NOT create dbo.PGR_DirectoryOffice: the table does NOT exist. Read the messages above, then run the script again.';
GO
