/*
 * PGR-WORKSPACE v4.0 — 040_check_access_rights.sql   (READ-ONLY: changes nothing)
 * RUN ON: the OG database (the one that contains dbo.og_users), after 040_pgr_access_rights.sql.
 * Shows whether the update is complete and who can reach Administration.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SELECT N'og_users.is_super_user' AS [object], CASE WHEN COL_LENGTH(N'dbo.og_users', N'is_super_user') IS NULL THEN N'MISSING' ELSE N'ok' END AS [state]
UNION ALL SELECT N'og_users.admin_access', CASE WHEN COL_LENGTH(N'dbo.og_users', N'admin_access') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'og_users.rights_version', CASE WHEN COL_LENGTH(N'dbo.og_users', N'rights_version') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'dbo.PGR_ModuleAccess', CASE WHEN OBJECT_ID(N'dbo.PGR_ModuleAccess', N'U') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'dbo.PGR_AdminRights', CASE WHEN OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'dbo.PGR_IdentityMap', CASE WHEN OBJECT_ID(N'dbo.PGR_IdentityMap', N'U') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'dbo.PGR_Migrations', CASE WHEN OBJECT_ID(N'dbo.PGR_Migrations', N'U') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'CK_og_users_pgr_admin_needs_super', CASE WHEN OBJECT_ID(N'dbo.CK_og_users_pgr_admin_needs_super', N'C') IS NULL THEN N'MISSING' ELSE N'ok' END
UNION ALL SELECT N'CK_og_users_pgr_role_gate', CASE WHEN OBJECT_ID(N'dbo.CK_og_users_pgr_role_gate', N'C') IS NULL THEN N'MISSING' ELSE N'ok' END;
GO
IF OBJECT_ID(N'dbo.PGR_AdminRights', N'U') IS NOT NULL AND COL_LENGTH(N'dbo.og_users', N'admin_access') IS NOT NULL
EXEC (N'
SELECT u.id, u.full_name, u.username, u.status, u.login_allowed, u.is_super_user, u.admin_access,
       CASE WHEN u.status = N''active'' AND u.login_allowed = 1 AND u.is_super_user = 1 AND u.admin_access = 1 THEN N''yes'' ELSE N''no'' END AS administration_open,
       STUFF((SELECT N'', '' + r.RightKey FROM dbo.PGR_AdminRights r WHERE r.UserId = u.id ORDER BY r.RightKey FOR XML PATH(N'''')), 1, 2, N'''') AS management_rights
FROM dbo.og_users u WHERE u.is_super_user = 1 OR u.admin_access = 1 OR u.role = N''super_admin''
ORDER BY administration_open DESC, u.full_name;
SELECT u.full_name, m.ModuleKey, CASE m.Access WHEN ''D'' THEN N''off'' ELSE N''on'' END AS setting, m.UpdatedAt
FROM dbo.PGR_ModuleAccess m JOIN dbo.og_users u ON u.id = m.UserId ORDER BY u.full_name, m.ModuleKey;
SELECT KeyName, AppliedAt, Detail FROM dbo.PGR_Migrations ORDER BY AppliedAt;');
GO
