/*
 * OG Workspace — TASKS: longer HRMIS employee IDs (nvarchar(40) → nvarchar(128)).
 * OG runs this by itself when Tasks opens. Run it in SSMS on the OG database only if OG says it could not.
 * Safe to run more than once: every step checks first. No rows are deleted.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF COL_LENGTH(N'dbo.OGT_Tasks', N'AssigneeHrmisId') < 256 OR COL_LENGTH(N'dbo.OGT_Tasks', N'AssignerHrmisId') < 256
BEGIN
    IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assignee' AND object_id = OBJECT_ID(N'dbo.OGT_Tasks')) DROP INDEX IX_OGT_Tasks_Assignee ON dbo.OGT_Tasks;
    IF EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assigner' AND object_id = OBJECT_ID(N'dbo.OGT_Tasks')) DROP INDEX IX_OGT_Tasks_Assigner ON dbo.OGT_Tasks;
    ALTER TABLE dbo.OGT_Tasks ALTER COLUMN AssigneeHrmisId nvarchar(128) NOT NULL;
    ALTER TABLE dbo.OGT_Tasks ALTER COLUMN AssignerHrmisId nvarchar(128) NOT NULL;
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assignee' AND object_id = OBJECT_ID(N'dbo.OGT_Tasks')) CREATE INDEX IX_OGT_Tasks_Assignee ON dbo.OGT_Tasks (AssigneeHrmisId, Status, DueDate);
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_Tasks_Assigner' AND object_id = OBJECT_ID(N'dbo.OGT_Tasks')) CREATE INDEX IX_OGT_Tasks_Assigner ON dbo.OGT_Tasks (AssignerHrmisId, Status, DueDate);
GO
IF COL_LENGTH(N'dbo.OGT_Recurrences', N'AssigneeHrmisId') < 256 ALTER TABLE dbo.OGT_Recurrences ALTER COLUMN AssigneeHrmisId nvarchar(128) NOT NULL;
IF COL_LENGTH(N'dbo.OGT_Recurrences', N'AssignerHrmisId') < 256 ALTER TABLE dbo.OGT_Recurrences ALTER COLUMN AssignerHrmisId nvarchar(128) NOT NULL;
IF COL_LENGTH(N'dbo.OGT_Comments', N'AuthorHrmisId') < 256 ALTER TABLE dbo.OGT_Comments ALTER COLUMN AuthorHrmisId nvarchar(128) NOT NULL;
GO
IF COL_LENGTH(N'dbo.OGT_DivisionMembers', N'HrmisId') < 256
BEGIN
    IF EXISTS (SELECT 1 FROM sys.key_constraints WHERE name = N'PK_OGT_DivisionMembers') ALTER TABLE dbo.OGT_DivisionMembers DROP CONSTRAINT PK_OGT_DivisionMembers;
    ALTER TABLE dbo.OGT_DivisionMembers ALTER COLUMN HrmisId nvarchar(128) NOT NULL;
END
GO
IF NOT EXISTS (SELECT 1 FROM sys.key_constraints WHERE name = N'PK_OGT_DivisionMembers')
    ALTER TABLE dbo.OGT_DivisionMembers ADD CONSTRAINT PK_OGT_DivisionMembers PRIMARY KEY (DivisionId, HrmisId);
GO
SELECT TABLE_NAME, COLUMN_NAME, CHARACTER_MAXIMUM_LENGTH FROM INFORMATION_SCHEMA.COLUMNS
WHERE TABLE_NAME LIKE N'OGT[_]%' AND COLUMN_NAME LIKE N'%HrmisId' ORDER BY TABLE_NAME, COLUMN_NAME;
GO
