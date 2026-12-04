/*
 * PGR-WORKSPACE v4.4.0 — check_it_support_handover.sql            (READ-ONLY: changes nothing)
 * RUN ON: the IT SUPPORT database (the one with dbo.og_tickets), after pressing the IT Support card once in PGR-WORKSPACE.
 *
 * Shows what IT Support did with the sign-in tickets from the IT Support card:
 *   1. the hand-over setting made by 054 (on or off, and only the first and last 4 characters of the secret, to compare with connection.php);
 *   2. the tickets IT Support ACCEPTED (good secret, not too old, posted from the PGR-WORKSPACE address in 'sso_issuer');
 *   3. the IT Support sign-ins made with those tickets;
 *   4. the IT Support records of the people in 2 (blocked or archived records cannot sign in).
 * Times are shown as stored: tickets in UTC (Philippine time minus 8 hours), sign-ins as IT Support stores them.
 */
SET NOEXEC OFF;
SET NOCOUNT ON;
GO
IF OBJECT_ID(N'dbo.og_tickets', N'U') IS NULL OR OBJECT_ID(N'dbo.og_users', N'U') IS NULL OR OBJECT_ID(N'dbo.og_audit', N'U') IS NULL
BEGIN
    DECLARE @db sysname = DB_NAME();
    RAISERROR(N'[%s] is not the IT Support database (it has no dbo.og_tickets). Select the IT Support database in SSMS and run this again. Nothing was read.', 16, 1, @db);
    SET NOEXEC ON;
END
GO
PRINT N'== IT Support hand-over check on [' + DB_NAME() + N']';
IF OBJECT_ID(N'dbo.pgr_sso_settings', N'U') IS NULL OR OBJECT_ID(N'dbo.pgr_sso_used', N'U') IS NULL
    SELECT N'1. Hand-over setting' AS [Check], N'MISSING: script 054 has not been run on this database. Run 054_pgr_sso_receiver_it_support.sql here.' AS [Result];
ELSE
    EXEC (N'
SELECT N''1. Hand-over setting'' AS [Check],
       audience AS [System],
       CASE WHEN enabled = 1 THEN N''on'' ELSE N''OFF (UPDATE dbo.pgr_sso_settings SET enabled = 1 to switch it on)'' END AS [Hand-over],
       LEN(secret) AS [Secret length],
       LEFT(secret, 4) + N'' … '' + RIGHT(secret, 4) AS [Secret starts … ends (compare with connection.php)],
       created_at AS [Created (UTC)], rotated_at AS [Replaced (UTC)]
FROM dbo.pgr_sso_settings;
SELECT TOP (10) N''2. Tickets IT Support accepted'' AS [Check], used_at AS [Accepted (UTC)], username AS [HRMIS username], ip AS [From address]
FROM dbo.pgr_sso_used ORDER BY used_at DESC;
IF NOT EXISTS (SELECT 1 FROM dbo.pgr_sso_used)
    SELECT N''2. Tickets IT Support accepted'' AS [Check], N''NONE: no ticket from the IT Support card was accepted here yet.'' AS [Result];');
GO
SELECT TOP (10) N'3. IT Support sign-ins made with a ticket' AS [Check], a.created_at AS [Signed in (as stored)], u.username AS [HRMIS username], u.full_name AS [Name], a.action AS [IT Support event]
FROM dbo.og_audit a LEFT JOIN dbo.og_users u ON u.id = a.actor_id
WHERE a.after_json LIKE N'%pgr[_]workspace[_]ticket%'
ORDER BY a.id DESC;
IF NOT EXISTS (SELECT 1 FROM dbo.og_audit WHERE after_json LIKE N'%pgr[_]workspace[_]ticket%')
    SELECT N'3. IT Support sign-ins made with a ticket' AS [Check], N'NONE: IT Support has not signed anyone in from the IT Support card yet.' AS [Result];
GO
IF OBJECT_ID(N'dbo.pgr_sso_used', N'U') IS NOT NULL
    EXEC (N'
SELECT N''4. IT Support records of the people in 2'' AS [Check], t.username AS [HRMIS username],
       CASE WHEN u.id IS NULL THEN N''no IT Support record yet'' ELSE u.role END AS [Role],
       u.status AS [Status], u.login_allowed AS [Sign-in allowed],
       CASE WHEN u.id IS NULL THEN N''(made at the first sign-in)''
            WHEN u.login_allowed = 1 AND u.status <> N''archived'' AND (u.role IN (N''it_admin'', N''member'') OR u.status = N''active'') THEN N''yes''
            ELSE N''NO: this record is blocked or archived in IT Support'' END AS [Can sign in]
FROM (SELECT TOP (10) username, MAX(used_at) AS last_used FROM dbo.pgr_sso_used GROUP BY username ORDER BY MAX(used_at) DESC) t
LEFT JOIN dbo.og_users u ON u.username COLLATE DATABASE_DEFAULT = t.username COLLATE DATABASE_DEFAULT
ORDER BY t.last_used DESC;');
GO
