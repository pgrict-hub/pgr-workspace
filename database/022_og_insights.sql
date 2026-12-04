/*
 * OG Workspace v3.29 — DMTS INSIGHTS and TODAY (OG database only; nothing is created in DMTS).
 *   OGI_Cache     heavy Insights aggregates for 10 minutes (Today: 60 seconds per person), keyed by kind|office|period
 *   OGI_Settings  'management' (JSON list of og_users ids; empty = every Super Admin), 'digest_offices' (e.g. OG),
 *                 'digest_week' (last ISO week the Monday digest was sent)
 * OG creates these by itself on first use. Run this in SSMS on the OG database only if OG's login cannot CREATE TABLE.
 * Safe to run more than once. Nothing existing is changed or removed.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGI_Cache', N'U') IS NULL
    CREATE TABLE dbo.OGI_Cache (CacheKey nvarchar(200) NOT NULL CONSTRAINT PK_OGI_Cache PRIMARY KEY, Payload nvarchar(max) NOT NULL,
        ExpiresAt datetime2(0) NOT NULL, CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGI_Cache_At DEFAULT (SYSUTCDATETIME()));
GO
IF OBJECT_ID(N'dbo.OGI_Settings', N'U') IS NULL
    CREATE TABLE dbo.OGI_Settings (KeyName nvarchar(60) NOT NULL CONSTRAINT PK_OGI_Settings PRIMARY KEY, Value nvarchar(4000) NOT NULL CONSTRAINT DF_OGI_Settings_Value DEFAULT (N''),
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGI_Settings_At DEFAULT (SYSUTCDATETIME()), UpdatedBy int NULL);
GO
