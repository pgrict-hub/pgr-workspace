/*
 * OG Workspace v3.70 — FOLLOW-UP TASKS from other modules (OG database). Safe to re-run; changes nothing that exists.
 * OG creates this table by itself the first time "Assign follow-up" is used. Run this in SSMS only if OG says it could not.
 *   - OGT_TaskItems: one row per item put in a follow-up task (a DMTS tracking number or a Donations request), linked to its sub-task.
 *     StartSig = where the item stood when it was assigned. When it moves (received, released, completed, next stage…) OG ticks the
 *     sub-task by itself and writes DoneNote ("Received by BAC"). When every sub-task is done, the task is done.
 */
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
IF OBJECT_ID(N'dbo.OGT_TaskItems', N'U') IS NULL
    CREATE TABLE dbo.OGT_TaskItems (Id int IDENTITY(1,1) NOT NULL CONSTRAINT PK_OGT_TaskItems PRIMARY KEY,
        TaskId int NOT NULL, SubtaskId int NULL,
        Source nvarchar(12) NOT NULL,                  -- dmts · donation
        ItemKey nvarchar(100) NOT NULL,                -- tracking number · request id
        Label nvarchar(300) NOT NULL CONSTRAINT DF_OGT_TI_Label DEFAULT (N''),
        Route nvarchar(200) NOT NULL CONSTRAINT DF_OGT_TI_Route DEFAULT (N''),
        StartSig nvarchar(200) NOT NULL CONSTRAINT DF_OGT_TI_Sig DEFAULT (N''),
        AssigneeHrmisId nvarchar(256) NOT NULL,
        DoneAt datetime2(0) NULL, DoneNote nvarchar(300) NULL, CheckedAt datetime2(0) NULL,
        CreatedAt datetime2(0) NOT NULL CONSTRAINT DF_OGT_TI_Created DEFAULT (SYSUTCDATETIME()));
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_TaskItems_Task') CREATE INDEX IX_OGT_TaskItems_Task ON dbo.OGT_TaskItems (TaskId, DoneAt);
GO
IF NOT EXISTS (SELECT 1 FROM sys.indexes WHERE name = N'IX_OGT_TaskItems_Item') CREATE INDEX IX_OGT_TaskItems_Item ON dbo.OGT_TaskItems (Source, ItemKey, DoneAt);
GO
SELECT name AS created_table FROM sys.tables WHERE name = N'OGT_TaskItems';
GO
