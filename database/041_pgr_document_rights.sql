/*
 * PGR-WORKSPACE v4.0 — 041_pgr_document_rights.sql            (phase 2)
 * RUN ON: the OG database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 *         Run 040_pgr_access_rights.sql first. Then also run 041_pgr_document_rights_dmts.sql on the DMTS database.
 * SAFE:   re-runnable; adds what is missing; drops, deletes and truncates nothing; grants nothing to anybody.
 *
 * WHAT IT ADDS
 *   dbo.PGR_DocRights   delegated document rights of a Super User, one row per right:
 *                       view_all · search_all · create_any · edit_all · delete_all · print_all · complete_all
 *                       (All Offices / All Locations / All Stages). OfficeScope (create_any only): NULL = any office,
 *                       otherwise a comma-separated list of office abbreviations the person may create for.
 *                       Rights apply only while the account is active, may sign in and is a Super User.
 *   PGR_IdentityMap.DmtsLegacySuper   shows the old DMTS2 "is_super_user" flag (delete in own Floating/Aging lists).
 *                       It is shown to administrators only; it is NOT turned into any new right.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
SET XACT_ABORT ON;
GO
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL OR OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run this script on the PGR-WORKSPACE (OG) database (connection.php ''database''); on the DMTS database run 041_pgr_document_rights_dmts.sql. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL
        RAISERROR(N'STOP: 040_pgr_access_rights.sql (Phase 1) has not been run on [%s] yet. Run 040 on this database first, then run this script again. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the PGR-WORKSPACE (OG) database (no dbo.og_users / dbo.og_meta). Select the database in connection.php ''database''. Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'041_pgr_document_rights.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NULL
    CREATE TABLE dbo.PGR_DocRights (
        UserId int NOT NULL CONSTRAINT FK_PGR_DocRights_User FOREIGN KEY REFERENCES dbo.og_users(id),
        RightKey varchar(20) NOT NULL CONSTRAINT CK_PGR_DocRights_Key CHECK (RightKey IN ('view_all', 'search_all', 'create_any', 'edit_all', 'delete_all', 'print_all', 'complete_all')),
        OfficeScope nvarchar(1000) NULL,
        GrantedBy int NULL,
        GrantedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_DocRights_At DEFAULT (SYSUTCDATETIME()),
        CONSTRAINT PK_PGR_DocRights PRIMARY KEY (UserId, RightKey));
GO
IF COL_LENGTH(N'dbo.PGR_IdentityMap', N'DmtsLegacySuper') IS NULL
    ALTER TABLE dbo.PGR_IdentityMap ADD DmtsLegacySuper bit NULL;
GO
IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N'041.installed')
    INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N'041.installed', N'Document rights table created. No rights were granted automatically.');
GO
SELECT N'Accounts with document rights' AS [check], COUNT(DISTINCT UserId) AS [count] FROM dbo.PGR_DocRights
UNION ALL SELECT N'Document right rows', COUNT(*) FROM dbo.PGR_DocRights;
GO
SET NOEXEC OFF;
GO
