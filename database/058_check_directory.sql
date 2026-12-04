/*
 * PGR-WORKSPACE v4.5.0 — 058_check_directory.sql      (READ-ONLY: changes nothing)
 * RUN ON: the HRMIS database (connection.php 'hrmis_database') — the one that contains dbo.UsersProfile and dbo.PDS_PersonalInfo — in SSMS, with a login that
 *         can read it and the MasterList database. Optional: PGR-WORKSPACE works without it; run it before the update to see the numbers, and again after.
 *
 * It applies, in T-SQL, the rules the people directory applies in PHP to every ACTIVE HRMIS employee (the ones the application lists):
 *   1. Department = the temporary posting (dbo.TemPost.OfficeName; the MIN of several; a posting row counts even when its OfficeName is empty), else the
 *      plantilla (dbo.Plantillia.OfficeName; the MIN of several; a plantilla with no OfficeName counts as none), else dbo.UsersProfile.Department — worked out per
 *      dbo.PDS_PersonalInfo row of the person.
 *      A person with no PDS_PersonalInfo row has no Department, so no office.
 *   2. Office = the main office of [MasterList].dbo.OfficeMainCat whose OfficeName equals that Department (trimmed, upper/lower case ignored); when none does,
 *      the main office whose OfficeAb (office code) equals it, the same way. A name match wins over a code match.
 *   3. Never guessed: two PDS rows that give different Departments, or a Department that is the name of two offices with different codes, are "ambiguous".
 *
 * RETURNS
 *   1. the people counted: employees counted, with an office (by name, by code), with no PDS row, with a Department that matches no office, ambiguous, and the
 *      share with an office;
 *   2. the 50 commonest Department texts that matched no office (what to add to the office list, or to correct in HRMIS).
 * The other sources of an office (the last PGR-WORKSPACE sign-in, the Tracking System, the Leave and Travel record, a Super User) are not in HRMIS and are not counted here.
 *
 * The office list database is called MasterList here; if connection.php 'masterlist_database' names another, change the name on the first DECLARE below.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.UsersProfile', N'U') IS NULL OR OBJECT_ID(N'dbo.PDS_PersonalInfo', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    IF OBJECT_ID(N'dbo.tickets', N'U') IS NOT NULL AND OBJECT_ID(N'dbo.ticket_history', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the Tracking System (DMTS) database. Run 058_check_directory.sql on the HRMIS database (connection.php ''hrmis_database''). Nothing was read.', 16, 1, @db) WITH NOWAIT;
    ELSE IF OBJECT_ID(N'dbo.og_users', N'U') IS NOT NULL
        RAISERROR(N'STOP: [%s] is the PGR-WORKSPACE (OG) database. Run 058_check_directory.sql on the HRMIS database (connection.php ''hrmis_database''). Nothing was read.', 16, 1, @db) WITH NOWAIT;
    ELSE
        RAISERROR(N'STOP: database [%s] is not the HRMIS database (no dbo.UsersProfile / dbo.PDS_PersonalInfo). Select the HRMIS database (connection.php ''hrmis_database'') and run again. Nothing was read.', 16, 1, @db) WITH NOWAIT;
    SET NOEXEC ON;
END
GO
PRINT N'== 058 directory check on [' + DB_NAME() + N'] (read only: nothing is changed)';
GO
DECLARE @ml nvarchar(130) = QUOTENAME(N'MasterList');   -- the office list database (connection.php 'masterlist_database'); change the name here if yours differs
DECLARE @missing nvarchar(500) = N'';
IF OBJECT_ID(N'dbo.Plantillia', N'U') IS NULL SET @missing = @missing + N' dbo.Plantillia';
IF OBJECT_ID(N'dbo.TemPost', N'U') IS NULL SET @missing = @missing + N' dbo.TemPost';
IF OBJECT_ID(@ml + N'.dbo.OfficeMainCat', N'U') IS NULL SET @missing = @missing + N' ' + @ml + N'.dbo.OfficeMainCat';
IF @missing <> N''
BEGIN
    RAISERROR(N'The check cannot run: not found, or not readable with this login:%s. Nothing was read or changed.', 16, 1, @missing);
    RETURN;
END
DECLARE @active nvarchar(60) = CASE WHEN COL_LENGTH(N'dbo.UsersProfile', N'is_active') IS NULL THEN N'' ELSE N' AND ISNULL(is_active, 1) = 1' END;   -- the list the application shows leaves out inactive employees
-- p: the employees the directory lists (an id and a username, the id held once); d: the Department of each PDS row (rule 1); e: one row per employee; o: the main offices;
-- m: how many offices the Department names (by name, by code); c: the outcome per employee
DECLARE @with nvarchar(max) = REPLACE(REPLACE(N'
WITH p AS (
    SELECT x.id, x.profile_dept FROM (
        SELECT LTRIM(RTRIM(CAST(UsersProfileId AS nvarchar(128)))) AS id, Department AS profile_dept,
               COUNT(*) OVER (PARTITION BY LTRIM(RTRIM(CAST(UsersProfileId AS nvarchar(128))))) AS n
        FROM dbo.UsersProfile
        WHERE UsersProfileId IS NOT NULL AND LTRIM(RTRIM(CAST(UsersProfileId AS nvarchar(128)))) <> N'''' AND Username IS NOT NULL AND LTRIM(RTRIM(Username)) <> N''''{active}
    ) x WHERE x.n = 1),
d AS (
    SELECT p.id, s.PersonalInfoID AS pid,
           CASE WHEN EXISTS (SELECT 1 FROM dbo.TemPost t WHERE t.PersonalInfoId = s.PersonalInfoID)
                THEN (SELECT MIN(t.OfficeName) FROM dbo.TemPost t WHERE t.PersonalInfoId = s.PersonalInfoID)
                ELSE COALESCE((SELECT MIN(l.OfficeName) FROM dbo.Plantillia l WHERE l.PersonalInfoId = s.PersonalInfoID), p.profile_dept) END AS dept
    FROM p JOIN dbo.PDS_PersonalInfo s ON LTRIM(RTRIM(CAST(s.UseUsersProfileID AS nvarchar(128)))) = p.id),
e AS (
    SELECT p.id, COUNT(d.pid) AS pds_rows, COUNT(DISTINCT LTRIM(RTRIM(ISNULL(d.dept, N'''')))) AS depts, MIN(LTRIM(RTRIM(ISNULL(d.dept, N'''')))) AS dept
    FROM p LEFT JOIN d ON d.id = p.id GROUP BY p.id),
o AS (
    SELECT LTRIM(RTRIM(OfficeName)) AS name, UPPER(LTRIM(RTRIM(OfficeAb))) AS ab FROM {ml}.dbo.OfficeMainCat
    WHERE OfficeAb IS NOT NULL AND LTRIM(RTRIM(OfficeAb)) <> N'''' AND OfficeName IS NOT NULL AND LTRIM(RTRIM(OfficeName)) <> N''''),
m AS (
    SELECT e.dept, e.pds_rows, e.depts,
           (SELECT COUNT(DISTINCT o.ab) FROM o WHERE e.dept <> N'''' AND o.name = e.dept COLLATE Latin1_General_CI_AS) AS by_name,
           (SELECT COUNT(DISTINCT o.ab) FROM o WHERE e.dept <> N'''' AND o.ab = e.dept COLLATE Latin1_General_CI_AS) AS by_code
    FROM e),
c AS (
    SELECT dept, CASE WHEN pds_rows = 0 THEN ''no_pds'' WHEN depts > 1 OR by_name > 1 THEN ''ambiguous'' WHEN by_name = 1 THEN ''name'' WHEN by_code = 1 THEN ''code'' ELSE ''none'' END AS k FROM m)
', N'{ml}', @ml), N'{active}', @active);
DECLARE @q nvarchar(max) = @with + N'
SELECT COUNT(*) AS [Employees counted],
       SUM(CASE WHEN k IN (''name'', ''code'') THEN 1 ELSE 0 END) AS [With an office],
       SUM(CASE WHEN k = ''name'' THEN 1 ELSE 0 END) AS [... by office name],
       SUM(CASE WHEN k = ''code'' THEN 1 ELSE 0 END) AS [... by office code],
       SUM(CASE WHEN k = ''no_pds'' THEN 1 ELSE 0 END) AS [No PDS_PersonalInfo row],
       SUM(CASE WHEN k = ''none'' THEN 1 ELSE 0 END) AS [Department matches no office],
       SUM(CASE WHEN k = ''ambiguous'' THEN 1 ELSE 0 END) AS [Ambiguous],
       CAST(100.0 * SUM(CASE WHEN k IN (''name'', ''code'') THEN 1 ELSE 0 END) / NULLIF(COUNT(*), 0) AS decimal(5, 1)) AS [% with an office]
FROM c;';
EXEC sys.sp_executesql @q;
SET @q = @with + N'
SELECT TOP (50) CASE WHEN dept = N'''' THEN N''(empty)'' ELSE dept END AS [Department text that matches no office], COUNT(*) AS [Employees]
FROM c WHERE k = ''none'' GROUP BY dept ORDER BY COUNT(*) DESC, dept;';
EXEC sys.sp_executesql @q;
GO
