/* OG Workspace v3.22 — profile pictures. OG creates this table by itself; run in SSMS on the OG database only if OG says it could not. */
IF OBJECT_ID(N'dbo.OG_UserPhotos', N'U') IS NULL
    CREATE TABLE dbo.OG_UserPhotos (UserId int NOT NULL CONSTRAINT PK_OG_UserPhotos PRIMARY KEY, Photo varbinary(max) NOT NULL,
        UpdatedAt datetime2(0) NOT NULL CONSTRAINT DF_OG_UserPhotos_At DEFAULT (SYSUTCDATETIME()));
GO
