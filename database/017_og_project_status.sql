/*
 * OG Workspace v3.25 (script restored in v3.29) — Tasks · Projects: status updates ("On track / At risk / Off track" with a note).
 * OG applies this by itself the first time Tasks opens. Run it in SSMS on the OG database only if OG says it could not.
 * Safe to run more than once: each step checks first. Nothing existing is changed.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGT_ProjectStatus', N'U') IS NULL
    CREATE TABLE dbo.OGT_ProjectStatus (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_ProjectStatus PRIMARY KEY, ProjectId int NOT NULL,
        StatusKind nvarchar(12) NOT NULL, Note nvarchar(1000) NOT NULL CONSTRAINT DF_OGT_PS_Note DEFAULT (N''),
        ByHrmisId nvarchar(128) NOT NULL CONSTRAINT DF_OGT_PS_By DEFAULT (N''), ByName nvarchar(200) NOT NULL CONSTRAINT DF_OGT_PS_Name DEFAULT (N''),
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_PS_At DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_ProjectStatus_Project') CREATE INDEX IX_OGT_ProjectStatus_Project ON dbo.OGT_ProjectStatus (ProjectId, Id);
GO
