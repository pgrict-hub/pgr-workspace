/*
 * OG Workspace v3.76 — BIRTHDAY GREETING (OG database). Safe to re-run; changes nothing that exists.
 * OG creates these tables by itself the first time the greeting loads. Run this in SSMS only if OG says it could not.
 *   - OGB_OptOut: people who chose to hide their own birthday greeting. Only the OG user id is kept.
 *   - OGI_Cache: the short-lived cache OG already uses (created here only if missing). Holds the day's celebrants.
 * Birth dates are NEVER copied into OG: they are read from HRMIS (read-only) each day, and only the day's names are cached.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGB_OptOut', N'U') IS NULL
    CREATE TABLE dbo.OGB_OptOut (UserId int NOT NULL CONSTRAINT PK_OGB_OptOut PRIMARY KEY,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGB_OptOut_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGI_Cache', N'U') IS NULL
    CREATE TABLE dbo.OGI_Cache (CacheKey nvarchar(200) NOT NULL CONSTRAINT PK_OGI_Cache PRIMARY KEY, Payload nvarchar(max) NOT NULL,
        ExpiresAt datetime2(0) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGI_Cache_At DEFAULT (SYSUTCDATETIME()));
GO
