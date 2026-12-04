/*
 * OG Workspace v3.13 — Facility Scheduler: facilities for PGR employees (Oct 6, 2026)
 * Each facility is either open to the public or for PGR employees only (HRMIS sign-in on the booking page).
 * PGR Covered Court, MPB Hall and Magsaysay Park Lagoon Pavilion stay public; every other facility becomes
 * "PGR employees only" (changeable per facility in OG Workspace → Facility Scheduler → Facilities).
 * Also records which employee (HRMIS) sent a request.
 *
 * OG applies this by itself the first time the Facility Scheduler opens. Run it here only if OG says it could not.
 * Safe to run more than once. Run on the OG database in SQL Server Management Studio.
 */
SET NOCOUNT ON;
IF OBJECT_ID(N'dbo.OGFB_Facilities', N'U') IS NULL
BEGIN RAISERROR(N'Run database/003_og_facilities.sql first.', 16, 1); RETURN; END
GO
IF COL_LENGTH(N'dbo.OGFB_Facilities', N'Audience') IS NULL
BEGIN
    ALTER TABLE dbo.OGFB_Facilities ADD Audience nvarchar(12) NOT NULL CONSTRAINT DF_OGFB_Facilities_Aud DEFAULT (N'public');
    EXEC(N'UPDATE dbo.OGFB_Facilities SET Audience=N''employees'' WHERE NOT (Name LIKE N''%Covered Court%'' OR Name LIKE N''%MPB Hall%'' OR Name LIKE N''%Lagoon%'')');
END
GO
IF COL_LENGTH(N'dbo.OGFB_Requests', N'EmployeeHrmisId') IS NULL
    ALTER TABLE dbo.OGFB_Requests ADD EmployeeHrmisId nvarchar(150) NULL, EmployeeUsername nvarchar(150) NULL;
GO
PRINT 'Facility Scheduler employees-only facilities update applied.';
GO
