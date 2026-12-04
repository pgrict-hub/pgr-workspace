/*
 * PGR-WORKSPACE v4.6.0 - 062_check_pgr_workspace.sql      (READ-ONLY: changes nothing)
 * RUN ON: the PGR-WORKSPACE database - select it in SSMS before you press Execute - with a login that can read it and PGR-OG (an administrator login is the easiest). Run it after 060
 *         and 061, and again whenever you want to know whether the two databases still agree. The name of the database is set in the first DECLARE line; the application login, to check it, in the second.
 * NEEDS:  scripts 059, 060 and 061. What is not there yet is reported as MISSING, it does not stop the check.
 * SAFE:   read only and re-runnable. It reads catalog views, row counts and keys in both databases and writes nothing, in either database (the only thing it fills is a variable of its own). Run it as often as you like.
 *
 * WHAT IT DOES
 *   Compares the new database with PGR-OG and returns one result set, one row per fact. Columns: section, item, rows in PGR-OG, rows here, rows of PGR-OG missing here, size in MB in PGR-OG and here, result, detail.
 *   result is ok (nothing to do), info (for your information) or DIFFERENT / MISSING (tell the developer before the application is switched on). The first row, summary, counts the last two.
 *   collation     the collation of this database and of og_users.username, each compared with PGR-OG (they must be equal; username keeps Latin1_General_100_CI_AS in both)
 *   login         whether the application login (@AppLogin) has a user here and which roles it has (it should have db_datareader and db_datawriter and nothing more)
 *   table         the 8 moved tables and the 19 PRJ_ tables: rows in PGR-OG, rows here, the keys (ids) of PGR-OG that have no row here, and the size of the table in MB in both databases.
 *                 The PRJ_ tables are compared with the OGT_ tables of PGR-OG; PGR_ModuleAccess with the module key tasks read as projects
 *   registry      the ids in PGR-OG's og_users (the id registry) that are not in this database's og_users yet: people the older OG made after the copy. The application adopts each
 *                 of them at their first sign-in, so this is information, not an error
 *   rights        the rights rows that differ between the two databases (rows only in PGR-OG, rows only here, same key with another value): og_users role, status, login_allowed,
 *                 is_super_user, admin_access and rights_version, PGR_ModuleAccess, PGR_AdminRights and PGR_DocRights. A right changed in PGR-OG after the copy shows here; the developer
 *                 writes a delta script for your approval (nothing is ever removed and copied again)
 *   marker        the rows of dbo.WS_Migrations: 060.tables, 060.copied, 061.tables, 061.projects_copied and any other
 * If PGR-OG is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script (every use of the name has the brackets).
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @WorkspaceDatabase sysname = N'PGR-WORKSPACE';   -- the database script 059 made; change the name here only if you gave it another name there
DECLARE @AppLogin sysname = N'';                         -- the SQL login the application connects with (connection.php 'username'): fill it in to have its rights checked
DECLARE @og sysname = REPLACE(REPLACE(N'[PGR-OG]', N'[', N''), N']', N'');   -- the OG database
DECLARE @db sysname = DB_NAME();
IF DB_ID() <= 4 OR @db IN (@og, N'PGR-DMTS', N'OPAD-HRMIS')
BEGIN
    RAISERROR(N'STOP: [%s] is not the PGR-WORKSPACE database (it is a system database, PGR-OG, the Tracking System database PGR-DMTS or the HRMIS database OPAD-HRMIS). In SSMS select the database [%s] and run this script again. Nothing was read.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_NAME() <> @WorkspaceDatabase
BEGIN
    RAISERROR(N'STOP: this script is running in [%s], but @WorkspaceDatabase in the first DECLARE line says [%s]. Select that database in SSMS, or change the name in that line if you gave the database another name in script 059. Nothing was read.', 16, 1, @db, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_ID(@og) IS NULL
BEGIN
    RAISERROR(N'STOP: the OG database is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script, then run it again. Nothing was read.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END

-- the answer, one row per fact (sort and seq give the order); PGR-OG is read only in the statements built below
DECLARE @r TABLE (seq int IDENTITY(1,1), sort int NOT NULL, section nvarchar(20) NOT NULL, item nvarchar(100) NOT NULL, in_PGR_OG bigint NULL, here bigint NULL, missing_here bigint NULL,
                  mb_PGR_OG decimal(12,2) NULL, mb_here decimal(12,2) NULL, result nvarchar(12) NOT NULL, detail nvarchar(1500) NOT NULL);
DECLARE @sql nvarchar(max);

/* ---------------------------------------------------------------- collation */
DECLARE @c_here sysname = CONVERT(sysname, DATABASEPROPERTYEX(@db, N'Collation')), @c_og sysname = CONVERT(sysname, DATABASEPROPERTYEX(@og, N'Collation'));
INSERT @r (sort, section, item, result, detail)
VALUES (10, N'collation', N'database', CASE WHEN @c_here = @c_og THEN N'ok' ELSE N'DIFFERENT' END, N'here ' + ISNULL(@c_here, N'?') + N'; PGR-OG ' + ISNULL(@c_og, N'?'));
DECLARE @u_here sysname, @u_og sysname;
SELECT @u_here = c.collation_name FROM sys.columns c WHERE c.object_id = OBJECT_ID(N'dbo.og_users') AND c.name = N'username';
SET @sql = N'SELECT @u = c.collation_name FROM [PGR-OG].sys.columns c WHERE c.object_id = OBJECT_ID(N''[PGR-OG].dbo.og_users'') AND c.name = N''username''';
EXEC sys.sp_executesql @sql, N'@u sysname OUTPUT', @u = @u_og OUTPUT;
INSERT @r (sort, section, item, result, detail)
VALUES (11, N'collation', N'og_users.username', CASE WHEN @u_here IS NULL THEN N'MISSING' WHEN @u_here = @u_og THEN N'ok' ELSE N'DIFFERENT' END,
        N'here ' + ISNULL(@u_here, N'(no og_users here: run script 060)') + N'; PGR-OG ' + ISNULL(@u_og, N'?') + N'; the live PGR-OG has Latin1_General_100_CI_AS');

/* ---------------------------------------------------------------- the application login: a user here with read and write, and nothing more */
DECLARE @user sysname, @roles nvarchar(500), @extra nvarchar(500);
IF LEN(ISNULL(@AppLogin, N'')) = 0
    INSERT @r (sort, section, item, result, detail)
    VALUES (20, N'login', N'application login', N'info', N'no login named in @AppLogin (the second DECLARE line of this script): fill it in to have its rights checked');
ELSE IF SUSER_SID(@AppLogin) IS NULL
    INSERT @r (sort, section, item, result, detail)
    VALUES (20, N'login', QUOTENAME(@AppLogin), N'MISSING', N'there is no login with this name on the server');
ELSE IF IS_SRVROLEMEMBER(N'sysadmin', @AppLogin) = 1
    INSERT @r (sort, section, item, result, detail)
    VALUES (20, N'login', QUOTENAME(@AppLogin), N'info', N'a server administrator: it reaches every database without a user here. A login with fewer rights is recommended (see README)');
ELSE
BEGIN
    SELECT @user = dp.name FROM sys.database_principals dp WHERE dp.sid = SUSER_SID(@AppLogin);
    IF @user IS NULL
        INSERT @r (sort, section, item, result, detail)
        VALUES (20, N'login', QUOTENAME(@AppLogin), N'MISSING', N'the login has no user in this database: run script 059 with @AppLogin filled in');
    ELSE
    BEGIN
        SELECT @roles = ISNULL(@roles + N', ', N'') + r.name
        FROM sys.database_role_members m JOIN sys.database_principals r ON r.principal_id = m.role_principal_id JOIN sys.database_principals u ON u.principal_id = m.member_principal_id
        WHERE u.sid = SUSER_SID(@AppLogin);
        SELECT @extra = ISNULL(@extra + N', ', N'') + r.name
        FROM sys.database_role_members m JOIN sys.database_principals r ON r.principal_id = m.role_principal_id JOIN sys.database_principals u ON u.principal_id = m.member_principal_id
        WHERE u.sid = SUSER_SID(@AppLogin) AND r.name NOT IN (N'db_datareader', N'db_datawriter');
        INSERT @r (sort, section, item, result, detail)
        VALUES (20, N'login', QUOTENAME(@AppLogin),
                CASE WHEN ISNULL(IS_ROLEMEMBER(N'db_datareader', @user), 0) = 0 OR ISNULL(IS_ROLEMEMBER(N'db_datawriter', @user), 0) = 0 THEN N'MISSING' WHEN @extra IS NOT NULL THEN N'info' ELSE N'ok' END,
                N'user ' + QUOTENAME(@user) + N'; roles: ' + ISNULL(@roles, N'(none)') + CASE WHEN @extra IS NOT NULL THEN N'. More than the application needs: ' + @extra ELSE N'' END
                + CASE WHEN ISNULL(IS_ROLEMEMBER(N'db_datareader', @user), 0) = 0 OR ISNULL(IS_ROLEMEMBER(N'db_datawriter', @user), 0) = 0 THEN N'. It needs db_datareader and db_datawriter: run script 059 with @AppLogin filled in' ELSE N'' END);
    END
END

/* ---------------------------------------------------------------- the tables: the key each is matched on (s = PGR-OG, t = here); diff = the columns whose values count as a change of a right; rights = 1 for the rights tables */
DECLARE @t TABLE (n int IDENTITY(1,1) PRIMARY KEY, here_name sysname NOT NULL, og_name sysname NOT NULL, pred nvarchar(600) NOT NULL, diff nvarchar(600) NULL, rights bit NOT NULL);
INSERT @t (here_name, og_name, pred, diff, rights) VALUES
    (N'og_users', N'og_users', N't.id = s.id', N't.role <> s.role OR t.status <> s.status OR t.login_allowed <> s.login_allowed OR t.is_super_user <> s.is_super_user OR t.admin_access <> s.admin_access OR t.rights_version <> s.rights_version', 1),
    (N'PGR_ModuleAccess', N'PGR_ModuleAccess', N't.UserId = s.UserId AND t.ModuleKey = CASE WHEN s.ModuleKey = ''tasks'' THEN ''projects'' ELSE s.ModuleKey END COLLATE DATABASE_DEFAULT', N't.Access <> s.Access COLLATE DATABASE_DEFAULT', 1),
    (N'PGR_AdminRights', N'PGR_AdminRights', N't.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT', NULL, 1),
    (N'PGR_DocRights', N'PGR_DocRights', N't.UserId = s.UserId AND t.RightKey = s.RightKey COLLATE DATABASE_DEFAULT', N'ISNULL(t.OfficeScope, N'''') <> ISNULL(s.OfficeScope, N'''') COLLATE DATABASE_DEFAULT', 1),
    (N'PGR_IdentityMap', N'PGR_IdentityMap', N't.OgUserId = s.OgUserId', NULL, 0),
    (N'PGR_HrmisPhotos', N'PGR_HrmisPhotos', N't.UserId = s.UserId', NULL, 0),
    (N'PGR_UserCertificates', N'PGR_UserCertificates', N't.UserId = s.UserId', NULL, 0),
    (N'PGR_DirectoryOffice', N'PGR_DirectoryOffice', N't.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Activity', N'OGT_Activity', N't.Id = s.Id', NULL, 0),
    (N'PRJ_Comments', N'OGT_Comments', N't.Id = s.Id', NULL, 0),
    (N'PRJ_DivisionMembers', N'OGT_DivisionMembers', N't.DivisionId = s.DivisionId AND t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Divisions', N'OGT_Divisions', N't.Id = s.Id', NULL, 0),
    (N'PRJ_Files', N'OGT_Files', N't.Id = s.Id', NULL, 0),
    (N'PRJ_Mentions', N'OGT_Mentions', N't.CommentId = s.CommentId AND t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_ProjectMembers', N'OGT_ProjectMembers', N't.ProjectId = s.ProjectId AND t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Projects', N'OGT_Projects', N't.Id = s.Id', NULL, 0),
    (N'PRJ_ProjectStatus', N'OGT_ProjectStatus', N't.Id = s.Id', NULL, 0),
    (N'PRJ_RecurrencePeople', N'OGT_RecurrencePeople', N't.RecurrenceId = s.RecurrenceId AND t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Recurrences', N'OGT_Recurrences', N't.Id = s.Id', NULL, 0),
    (N'PRJ_RecurrenceSubtasks', N'OGT_RecurrenceSubtasks', N't.Id = s.Id', NULL, 0),
    (N'PRJ_Sections', N'OGT_Sections', N't.Id = s.Id', NULL, 0),
    (N'PRJ_Seen', N'OGT_Seen', N't.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT AND t.TaskId = s.TaskId', NULL, 0),
    (N'PRJ_Settings', N'OGT_Settings', N't.KeyName = s.KeyName COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Subtasks', N'OGT_Subtasks', N't.Id = s.Id', NULL, 0),
    (N'PRJ_TaskItems', N'OGT_TaskItems', N't.Id = s.Id', NULL, 0),
    (N'PRJ_TaskPeople', N'OGT_TaskPeople', N't.TaskId = s.TaskId AND t.HrmisId = s.HrmisId COLLATE DATABASE_DEFAULT', NULL, 0),
    (N'PRJ_Tasks', N'OGT_Tasks', N't.Id = s.Id', NULL, 0);

DECLARE @i int = 1, @max int = (SELECT MAX(n) FROM @t);
DECLARE @h sysname, @o sysname, @p nvarchar(600), @d nvarchar(600), @rt bit;
DECLARE @a bigint, @b bigint, @c bigint, @x bigint, @y bigint, @mb_o decimal(12,2), @mb_h decimal(12,2), @res nvarchar(12);
WHILE @i <= @max
BEGIN
    SELECT @h = here_name, @o = og_name, @p = pred, @d = diff, @rt = rights FROM @t WHERE n = @i;
    SELECT @a = NULL, @b = NULL, @c = NULL, @x = NULL, @y = NULL, @mb_o = NULL, @mb_h = NULL;
    IF OBJECT_ID(N'dbo.' + @h, N'U') IS NULL
        INSERT @r (sort, section, item, result, detail)
        VALUES (100 + @i, N'table', @h, N'MISSING', N'the table is not in this database: run script ' + CASE WHEN @i <= 8 THEN N'060' ELSE N'061' END);
    ELSE IF OBJECT_ID(N'[PGR-OG].dbo.' + @o, N'U') IS NULL
        INSERT @r (sort, section, item, result, detail)
        VALUES (100 + @i, N'table', @h, N'info', N'the table ' + @o + N' is not in PGR-OG, so there is nothing to compare with');
    ELSE
    BEGIN
        -- rows in PGR-OG, rows here, rows of PGR-OG whose key is not here
        SET @sql = N'SELECT @a = (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.' + QUOTENAME(@o) + N'), @b = (SELECT COUNT_BIG(*) FROM dbo.' + QUOTENAME(@h) + N'), '
                 + N'@c = (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.' + QUOTENAME(@o) + N' s WHERE NOT EXISTS (SELECT 1 FROM dbo.' + QUOTENAME(@h) + N' t WHERE ' + @p + N'));';
        EXEC sys.sp_executesql @sql, N'@a bigint OUTPUT, @b bigint OUTPUT, @c bigint OUTPUT', @a = @a OUTPUT, @b = @b OUTPUT, @c = @c OUTPUT;
        -- the size of the table in MB in each database
        SET @sql = N'SELECT @m = CONVERT(decimal(12,2), SUM(a.total_pages) * 8 / 1024.0) FROM [PGR-OG].sys.partitions p JOIN [PGR-OG].sys.allocation_units a ON a.container_id = CASE WHEN a.type = 2 THEN p.partition_id ELSE p.hobt_id END '
                 + N'WHERE p.object_id = OBJECT_ID(N''[PGR-OG].dbo.' + @o + N''')';
        EXEC sys.sp_executesql @sql, N'@m decimal(12,2) OUTPUT', @m = @mb_o OUTPUT;
        SELECT @mb_h = CONVERT(decimal(12,2), SUM(a.total_pages) * 8 / 1024.0)
        FROM sys.partitions p JOIN sys.allocation_units a ON a.container_id = CASE WHEN a.type = 2 THEN p.partition_id ELSE p.hobt_id END
        WHERE p.object_id = OBJECT_ID(N'dbo.' + @h);
        SET @res = CASE WHEN @c = 0 THEN N'ok' WHEN @h = N'og_users' THEN N'info' ELSE N'DIFFERENT' END;   -- people of the registry that are not in the master are adopted at sign-in
        INSERT @r (sort, section, item, in_PGR_OG, here, missing_here, mb_PGR_OG, mb_here, result, detail)
        VALUES (100 + @i, N'table', @h, @a, @b, @c, @mb_o, @mb_h, @res,
                CASE WHEN @c = 0 THEN N'every key of ' + @o + N' in PGR-OG has a row here'
                     WHEN @h = N'og_users' THEN CONVERT(nvarchar(20), @c) + N' person(s) of the registry are not in the master yet: the application adopts them at their first sign-in (see the registry row)'
                     ELSE CONVERT(nvarchar(20), @c) + N' key(s) of ' + @o + N' in PGR-OG have no row here: written in PGR-OG after the copy? tell the developer' END);
        -- rights tables: rows only here, and rows with the same key and another value (the rows only in PGR-OG are the missing_here above)
        IF @rt = 1
        BEGIN
            SET @sql = N'SELECT @x = (SELECT COUNT_BIG(*) FROM dbo.' + QUOTENAME(@h) + N' t WHERE NOT EXISTS (SELECT 1 FROM [PGR-OG].dbo.' + QUOTENAME(@o) + N' s WHERE ' + @p + N')), '
                     + CASE WHEN @d IS NULL THEN N'@y = CONVERT(bigint, 0);'
                            ELSE N'@y = (SELECT COUNT_BIG(*) FROM [PGR-OG].dbo.' + QUOTENAME(@o) + N' s JOIN dbo.' + QUOTENAME(@h) + N' t ON ' + @p + N' WHERE ' + @d + N');' END;
            EXEC sys.sp_executesql @sql, N'@x bigint OUTPUT, @y bigint OUTPUT', @x = @x OUTPUT, @y = @y OUTPUT;
            INSERT @r (sort, section, item, in_PGR_OG, here, missing_here, result, detail)
            VALUES (300 + @i, N'rights', @h, @a, @b, CASE WHEN @h = N'og_users' THEN NULL ELSE @c END,
                    CASE WHEN @x = 0 AND @y = 0 AND (@c = 0 OR @h = N'og_users') THEN N'ok' ELSE N'DIFFERENT' END,
                    N'only here: ' + CONVERT(nvarchar(20), @x) + N'; same key, another value: ' + CONVERT(nvarchar(20), @y)
                    + CASE WHEN @h = N'og_users' THEN N'' ELSE N'; only in PGR-OG: ' + CONVERT(nvarchar(20), @c) END
                    + CASE WHEN @x = 0 AND @y = 0 AND (@c = 0 OR @h = N'og_users') THEN N'' ELSE N'. A right was changed in one place after the copy: tell the developer, a delta script is written for your approval' END);
        END
    END
    SET @i = @i + 1;
END

/* ---------------------------------------------------------------- the id registry: people of PGR-OG that are not in the master yet */
IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL AND OBJECT_ID(N'[PGR-OG].dbo.og_users', N'U') IS NOT NULL
BEGIN
    DECLARE @ids nvarchar(max), @cnt bigint;
    SET @sql = N'SELECT @ids = CASE WHEN ISNULL(@cnt, 0) < 50 THEN ISNULL(@ids + N'', '', N'''') + CONVERT(nvarchar(12), s.id) ELSE @ids END, @cnt = ISNULL(@cnt, 0) + 1 FROM [PGR-OG].dbo.og_users s WHERE NOT EXISTS (SELECT 1 FROM dbo.og_users t WHERE t.id = s.id);';
    EXEC sys.sp_executesql @sql, N'@ids nvarchar(max) OUTPUT, @cnt bigint OUTPUT', @ids = @ids OUTPUT, @cnt = @cnt OUTPUT;
    INSERT @r (sort, section, item, missing_here, result, detail)
    VALUES (200, N'registry', N'registry ids missing in the master', ISNULL(@cnt, 0), N'info',
            CASE WHEN @cnt IS NULL THEN N'none: every id of the PGR-OG registry has a row in this database'
                 ELSE N'ids ' + @ids + CASE WHEN @cnt > 50 THEN N' and ' + CONVERT(nvarchar(20), @cnt - 50) + N' more' ELSE N'' END + N' - people the older OG made after the copy; the application adopts each of them at their first sign-in, so this is not an error' END);
END

/* ---------------------------------------------------------------- the markers of the scripts */
IF OBJECT_ID(N'dbo.WS_Migrations', N'U') IS NULL
    INSERT @r (sort, section, item, result, detail) VALUES (400, N'marker', N'WS_Migrations', N'MISSING', N'the table is not in this database: run script 060');
ELSE
BEGIN
    INSERT @r (sort, section, item, result, detail)
    SELECT 400 + e.n, N'marker', e.k, CASE WHEN m.KeyName IS NULL THEN N'MISSING' ELSE N'ok' END,
           CASE WHEN m.KeyName IS NULL THEN N'not recorded: run script ' + LEFT(e.k, 3) ELSE CONVERT(nvarchar(30), m.AppliedAt, 121) + N' UTC - ' + m.Note END
    FROM (VALUES (1, N'060.tables'), (2, N'060.copied'), (3, N'061.tables'), (4, N'061.projects_copied')) AS e(n, k)
    LEFT JOIN dbo.WS_Migrations m ON m.KeyName = e.k;
    INSERT @r (sort, section, item, result, detail)
    SELECT 450, N'marker', m.KeyName, N'info', CONVERT(nvarchar(30), m.AppliedAt, 121) + N' UTC - ' + m.Note
    FROM dbo.WS_Migrations m
    WHERE m.KeyName NOT IN (N'060.tables', N'060.copied', N'061.tables', N'061.projects_copied');
END

/* ---------------------------------------------------------------- the summary row comes first */
DECLARE @bad_n int = (SELECT COUNT(*) FROM @r WHERE result IN (N'DIFFERENT', N'MISSING'));
INSERT @r (sort, section, item, result, detail)
VALUES (0, N'summary', N'overall', CASE WHEN @bad_n = 0 THEN N'ok' ELSE N'DIFFERENT' END,
        CASE WHEN @bad_n = 0 THEN N'nothing differs and nothing is missing'
             ELSE CONVERT(nvarchar(10), @bad_n) + N' row(s) below say DIFFERENT or MISSING: read them before the application is switched on' END);

SELECT section, item, in_PGR_OG, here, missing_here, mb_PGR_OG, mb_here, result, detail FROM @r ORDER BY sort, seq;
GO
SET NOEXEC OFF;   -- after a STOP above this frees the SSMS window for the next script (harmless otherwise)
