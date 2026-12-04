/*
 * PGR-WORKSPACE v4.0.7 — 044_pgr_user_certificates.sql          (My Profile: PNPKI / digital certificate (.p12) + Signatory Management)
 * RUN ON: the PGR-WORKSPACE (OG) database — the one that contains dbo.og_users (connection.php 'database', normally [PGR-OG]).
 * NEEDS:  040_pgr_access_rights.sql (phase 1).
 * SAFE:   re-runnable; creates one table and one index if they are missing, gives the new Administration function once, and
 *         drops, deletes, truncates and changes NOTHING that exists. The HRMIS database and the Tracking System database are never touched.
 *
 * WHAT IT DOES
 *   1. dbo.PGR_UserCertificates  one row per person who added a certificate in My Profile. The .p12 file itself is stored ONLY as an
 *      AES-256-GCM sealed value (Sealed) that the browser never receives again; the certificate's password is NOT stored anywhere.
 *      The other columns are the certificate's public facts (subject, issuer, validity, fingerprint) for Signatory Management.
 *   2. The Administration function "Signatory Management" (right key 'signatories': who has an e-signature image or a certificate,
 *      validity, remove) is given — once, recorded in dbo.PGR_Migrations as 044.signatories_right — to the active Super Users that
 *      already hold "Users & Access Rights" with Administration ticked (they could give it to themselves in one click, so nothing new
 *      is conferred). Everybody else keeps exactly the rights they have. The right lets an administrator SEE that a signature or
 *      certificate exists and REMOVE it; it never shows, downloads or uses one.
 *
 * Without this script the rest of PGR-WORKSPACE keeps working; My Profile then says the certificate part is not set up yet.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_meta', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 044_pgr_user_certificates.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the HRMIS database. Run 044_pgr_user_certificates.sql on the PGR-WORKSPACE (OG) database (connection.php ''database''). Nothing was changed.', 16, 1, @db) WITH NOWAIT;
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
PRINT N'044_pgr_user_certificates.sql on database [' + DB_NAME() + N']';
GO
IF OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NULL
    CREATE TABLE dbo.PGR_UserCertificates (
        UserId int NOT NULL CONSTRAINT PK_PGR_UserCertificates PRIMARY KEY CONSTRAINT FK_PGR_UserCertificates_User FOREIGN KEY REFERENCES dbo.og_users(id),
        Sealed varchar(max) NOT NULL,                       -- 'v2:' + base64(iv + tag + AES-256-GCM(.p12 bytes)), tied to this UserId; never sent to a browser
        Subject nvarchar(300) NOT NULL,                     -- certificate owner (CN); My Profile only accepts a certificate whose name matches the account's name
        Issuer nvarchar(300) NOT NULL CONSTRAINT DF_PGR_UserCertificates_Issuer DEFAULT (N''),
        SerialHex varchar(80) NOT NULL CONSTRAINT DF_PGR_UserCertificates_Serial DEFAULT (''),
        Fingerprint char(64) NOT NULL,                      -- SHA-256 of the certificate (not of the private key)
        ValidFrom date NOT NULL,
        ValidTo date NOT NULL,
        FileName nvarchar(200) NOT NULL CONSTRAINT DF_PGR_UserCertificates_File DEFAULT (N''),
        ByteSize int NOT NULL CONSTRAINT DF_PGR_UserCertificates_Size DEFAULT (0),
        UploadedAt datetime2(0) NOT NULL CONSTRAINT DF_PGR_UserCertificates_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_PGR_UserCertificates_ValidTo' AND object_id = OBJECT_ID(N'dbo.PGR_UserCertificates'))
    CREATE INDEX IX_PGR_UserCertificates_ValidTo ON dbo.PGR_UserCertificates (ValidTo) INCLUDE (UserId);
GO
EXEC (N'
SET XACT_ABORT ON;
BEGIN TRY
    BEGIN TRANSACTION;
    IF NOT EXISTS (SELECT 1 FROM dbo.PGR_Migrations WITH (UPDLOCK, HOLDLOCK) WHERE KeyName = N''044.signatories_right'')
    BEGIN
        DECLARE @n int;
        INSERT dbo.PGR_AdminRights (UserId, RightKey, GrantedBy)
        SELECT u.id, N''signatories'', NULL
        FROM dbo.og_users u
        WHERE u.status = N''active'' AND u.login_allowed = 1 AND u.is_super_user = 1 AND u.admin_access = 1
          AND EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id AND r.RightKey = N''users'')
          AND NOT EXISTS (SELECT 1 FROM dbo.PGR_AdminRights x WHERE x.UserId = u.id AND x.RightKey = N''signatories'');
        SET @n = @@ROWCOUNT;
        UPDATE u SET rights_version = rights_version + 1 FROM dbo.og_users u WHERE EXISTS (SELECT 1 FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id AND r.RightKey = N''signatories'') AND u.is_super_user = 1 AND u.admin_access = 1 AND @n > 0;
        INSERT dbo.PGR_Migrations (KeyName, Detail) VALUES (N''044.signatories_right'', N''Signatory Management right given to access managers: '' + CONVERT(nvarchar(20), @n));
    END
    COMMIT TRANSACTION;
END TRY
BEGIN CATCH
    IF XACT_STATE() <> 0 ROLLBACK TRANSACTION;
    THROW;
END CATCH;');
GO
PRINT N'044 finished. My Profile can now take a digital certificate (.p12); Administration > Signatory Management lists who has a signature or certificate.';
EXEC (N'SELECT (SELECT COUNT(*) FROM dbo.PGR_UserCertificates) AS certificates_on_file,
        (SELECT COUNT(*) FROM dbo.PGR_AdminRights WHERE RightKey = N''signatories'') AS accounts_with_signatory_management;');
GO
