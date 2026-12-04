/*
 * PGR-WORKSPACE — pgr_which_database.sql                       (READ-ONLY: changes nothing)
 * RUN ON: any database. Run it on the OG database and on the DMTS database before running an update script.
 *
 * Says which database this is (PGR-WORKSPACE / OG, Tracking System / DMTS, HRMIS, or neither), which PGR-WORKSPACE update
 * scripts it already has, and which scripts belong on it. It also lists every object whose name starts with og_ or PGR_,
 * with its kind (table, view, synonym…), so a stray copy in the wrong database is easy to spot.
 */
SET NOEXEC OFF;
SET NOCOUNT ON;
GO
DECLARE @og bit = CASE WHEN OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_meta', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.og_audit', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @dmts bit = CASE WHEN OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.office_documents', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @hrmis bit = CASE WHEN OBJECT_ID(N'dbo.UsersProfile', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PDS_PersonalInfo', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @pgr bit = CASE WHEN OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL OR OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL THEN 1 ELSE 0 END;
DECLARE @s046 nvarchar(60) = N'no (only relevant on the OG database)';
IF OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL   -- dynamic, so a database without the table still compiles
    EXEC sys.sp_executesql N'SELECT @r = CASE WHEN EXISTS (SELECT 1 FROM dbo.PGR_Migrations WHERE KeyName = N''046.workflow_right'') THEN N''yes'' ELSE N''no'' END', N'@r nvarchar(60) OUTPUT', @r = @s046 OUTPUT;
SELECT DB_NAME() AS [This database],
       CASE WHEN @og = 1 AND @dmts = 1 THEN N'BOTH the OG and the DMTS tables are here — ask IT before running any update script'
            WHEN @og = 1 AND @pgr = 1 THEN N'PGR-WORKSPACE (OG) database — connection.php ''database'''
            WHEN @og = 1 THEN N'An OG database without the PGR_ tables: the PGR-WORKSPACE database before its first update script, OR the older OG Workspace database (connection.php ''og_workspace_database'')'
            WHEN @dmts = 1 THEN N'Tracking System (DMTS) database — connection.php ''dmts_database'''
            WHEN @hrmis = 1 THEN N'HRMIS database — connection.php ''hrmis_database'''
            ELSE N'Neither the OG, the DMTS nor the HRMIS database' END AS [Kind],
       CASE WHEN @og = 1 AND @dmts = 0 AND @pgr = 1 THEN N'040_pgr_access_rights.sql, then 041_pgr_document_rights.sql, then 042_pgr_chats_calls.sql, then 043_pgr_open_signin_hrmis_photos.sql, then 044_pgr_user_certificates.sql, then 046_pgr_workflow_rights.sql, then 048_pgr_login_office.sql (and the read-only 040_check / 041_check / 047_check). NOT 049: that one belongs on the DMTS database and on the older OG Workspace database'
            WHEN @og = 1 AND @dmts = 0 THEN N'If this is the PGR-WORKSPACE database: 040_pgr_access_rights.sql first, then the later ones in order. If this is the older OG Workspace database: only 049_pgr_sso_receiver.sql'
            WHEN @dmts = 1 AND @og = 0 THEN N'041_pgr_document_rights_dmts.sql, then 045_pgr_leave_travel_dmts.sql, then 049_pgr_sso_receiver.sql (and the read-only 047_check)'
            WHEN @hrmis = 1 AND @og = 0 AND @dmts = 0 THEN N'NONE — HRMIS is read only for PGR-WORKSPACE; no PGR-WORKSPACE script is ever run on it'
            ELSE N'none of the PGR-WORKSPACE update scripts' END AS [Scripts that belong here];
SELECT N'040 (access rights) installed' AS [PGR-WORKSPACE update], CASE WHEN COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NOT NULL AND OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NOT NULL THEN N'yes' ELSE N'no' END AS [State]
UNION ALL SELECT N'041 (document rights, OG part) installed', CASE WHEN OBJECT_ID(N'dbo.PGR_DocRights', N'U') IS NOT NULL THEN N'yes' ELSE N'no' END
UNION ALL SELECT N'041 (document rights, DMTS part) installed', CASE WHEN OBJECT_ID(N'dbo.pgr_doc_audit', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.pgr_doc_revisions', N'U') IS NOT NULL THEN N'yes' ELSE N'no' END
UNION ALL SELECT N'042 (chats: presence, calls, attachments) installed', CASE WHEN OBJECT_ID(N'dbo.OGM_Presence', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGM_Calls', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGM_Files', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.OGM_State', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.OGM_Conversations', N'ListVersion') IS NOT NULL AND COL_LENGTH(N'dbo.OGM_Messages', N'CallId') IS NOT NULL THEN N'yes' ELSE N'no' END
UNION ALL SELECT N'043 (open sign-in, HRMIS pictures) installed', CASE WHEN OBJECT_ID(N'dbo.PGR_HrmisPhotos', N'U') IS NOT NULL THEN N'yes' ELSE N'no' END
UNION ALL SELECT N'044 (My Profile certificate, Signatory Management) installed', CASE WHEN OBJECT_ID(N'dbo.PGR_UserCertificates', N'U') IS NOT NULL THEN N'yes' ELSE N'no (only relevant on the OG database)' END
UNION ALL SELECT N'045 (Leave and Travel, DMTS part) installed', CASE WHEN OBJECT_ID(N'dbo.portal_roles', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_travel_orders', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.portal_budget_reviews', N'U') IS NOT NULL THEN N'yes' ELSE N'no (only relevant on the DMTS database)' END
UNION ALL SELECT N'046 (Leave and Travel rights, OG part) installed', @s046
UNION ALL SELECT N'048 (office code from the HRMIS login, OG part) installed', CASE WHEN COL_LENGTH(N'dbo.og_users', N'office_ab') IS NOT NULL THEN N'yes' ELSE N'no (only relevant on the OG database)' END
UNION ALL SELECT N'049 (one-time sign-in receiver) installed', CASE WHEN OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.pgr_sso_used', N'U') IS NOT NULL THEN N'yes' ELSE N'no (only relevant on the DMTS database and on the older OG Workspace database)' END;
SELECT o.name AS [Object], o.type_desc AS [Kind], o.create_date AS [Created], s.base_object_name AS [Synonym points to]
FROM sys.objects o LEFT JOIN sys.synonyms s ON s.object_id = o.object_id
WHERE o.schema_id = SCHEMA_ID(N'dbo') AND (o.name LIKE N'og[_]%' OR o.name LIKE N'OGM[_]%' OR o.name LIKE N'PGR[_]%' OR o.name LIKE N'pgr[_]%') AND o.type IN ('U', 'V', 'SN')
ORDER BY o.name;
GO
