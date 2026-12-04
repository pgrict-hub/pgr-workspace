/*
 * PGR-WORKSPACE v4.6.0 - 059_pgr_workspace_create_database.sql      (creates the PGR-WORKSPACE database: the first of the scripts 059 to 062)
 * RUN ON: any database of the SQL Server that holds PGR-OG (the one SSMS opens with is fine), with an ADMINISTRATOR login: a member of sysadmin or dbcreator.
 *         The application's own login should not be used for it (it needs no such right). Set the two variables at the top first (the second is optional).
 * NEEDS:  nothing but the OG database. It must be named PGR-OG on this server; if it is not, use Find and Replace on [PGR-OG] in this script (the name is written once).
 * SAFE:   re-runnable. It creates the database only when it is missing; a database that is already there is never altered (collation, files and recovery model stay as they are), and when
 *         it has another collation than PGR-OG the script stops and changes nothing. It touches nothing in PGR-OG, PGR-DMTS or HRMIS. No login is created, and the application login
 *         gets read and write on the new database only (no right to create or change tables, no administrator-level role).
 *
 * WHAT IT DOES
 *   1. Stops unless the login is a member of sysadmin or dbcreator, the OG database is there, and the name of the new database is acceptable.
 *   2. Creates the database with the collation of PGR-OG (CREATE DATABASE ... COLLATE <the collation of PGR-OG>), so the two databases compare text the same way. The file locations,
 *      sizes and the recovery model are the server's defaults (the result row shows the recovery model: put the new database into your backup routine).
 *   3. @AppLogin: the SQL login the application connects with (the 'username' in connection.php). Empty: nothing is done. A login that does not exist: a message. A login that is a
 *      server administrator already reaches every database: a message, nothing is granted. Any other login gets a user in the new database (if it has none) and the roles
 *      db_datareader and db_datawriter, so the application can read and write the data but never create or change a table. The step runs inside TRY/CATCH and the result row is built from
 *      what is true afterwards (the user and the two roles are read again): if a statement fails the row says FAILED and why, and the red message names the error.
 *   4. Shows one row: the database, its collation, its recovery model and what is true for @AppLogin.
 * Next: run 060_pgr_workspace_users_rights.sql on the new database.
 */
SET NOEXEC OFF;   -- a script cancelled earlier in this SSMS window cannot leave execution switched off
SET NOCOUNT ON;
SET ANSI_NULLS ON; SET QUOTED_IDENTIFIER ON; SET ANSI_PADDING ON; SET ANSI_WARNINGS ON; SET ARITHABORT ON; SET CONCAT_NULL_YIELDS_NULL ON; SET NUMERIC_ROUNDABORT OFF;
GO
DECLARE @WorkspaceDatabase sysname = N'PGR-WORKSPACE';   -- the name of the new database; the same name goes into connection.php as 'workspace_database' (letters, digits, spaces, - and _)
DECLARE @AppLogin sysname = N'';                         -- the SQL login the application connects with (connection.php 'username'); leave it empty to give nobody access
DECLARE @og sysname = REPLACE(REPLACE(N'[PGR-OG]', N'[', N''), N']', N'');   -- the OG database
DECLARE @collation sysname, @existing sysname, @sql nvarchar(max), @probe nvarchar(max), @proc nvarchar(400), @user sysname, @has_reader int, @has_writer int, @did nvarchar(200) = N'', @err nvarchar(2000);
DECLARE @login_result nvarchar(2000) = N'';

IF ISNULL(IS_SRVROLEMEMBER(N'sysadmin'), 0) = 0 AND ISNULL(IS_SRVROLEMEMBER(N'dbcreator'), 0) = 0
BEGIN
    RAISERROR(N'STOP: this login is not a member of sysadmin or dbcreator, so it cannot create a database. Run the script in SSMS with an administrator login. Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF DB_ID(@og) IS NULL
BEGIN
    RAISERROR(N'STOP: the OG database is not named PGR-OG on this server: use Find and Replace on [PGR-OG] in this script, then run it again. Nothing was changed.', 16, 1) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END
IF @WorkspaceDatabase IS NULL OR LEN(@WorkspaceDatabase) = 0 OR RIGHT(@WorkspaceDatabase, 1) = N' '
   OR @WorkspaceDatabase COLLATE Latin1_General_BIN2 NOT LIKE N'[A-Za-z0-9_]%' OR @WorkspaceDatabase COLLATE Latin1_General_BIN2 LIKE N'%[^A-Za-z0-9_ -]%'
   OR @WorkspaceDatabase IN (@og, N'PGR-DMTS', N'OPAD-HRMIS', N'master', N'model', N'msdb', N'tempdb')
BEGIN
    RAISERROR(N'STOP: [%s] is not a name this script accepts for the new database. Use letters, digits, spaces, - and _ only (no space at the end), and not the name of PGR-OG, PGR-DMTS, OPAD-HRMIS or a system database. Nothing was changed.', 16, 1, @WorkspaceDatabase) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END

-- the collation of PGR-OG: the new database gets the same
SET @collation = CONVERT(sysname, DATABASEPROPERTYEX(@og, N'Collation'));
IF @collation IS NULL OR @collation LIKE N'%[^A-Za-z0-9_]%'
BEGIN
    RAISERROR(N'STOP: the collation of [%s] could not be read (is the database online?). Nothing was changed.', 16, 1, @og) WITH NOWAIT;
    SET NOEXEC ON;
    RETURN;
END

IF DB_ID(@WorkspaceDatabase) IS NULL
BEGIN
    SET @sql = N'CREATE DATABASE ' + QUOTENAME(@WorkspaceDatabase) + N' COLLATE ' + @collation + N';';
    EXEC (@sql);
    IF DB_ID(@WorkspaceDatabase) IS NULL
    BEGIN
        RAISERROR(N'STOP: the database [%s] was not created. Read the error above (usually: this login may not create databases, or the disk is full). Nothing else was done.', 16, 1, @WorkspaceDatabase) WITH NOWAIT;
        SET NOEXEC ON;
        RETURN;
    END
    ELSE PRINT N'Database [' + @WorkspaceDatabase + N'] created with the collation of PGR-OG (' + @collation + N').';
END
ELSE
BEGIN
    SET @existing = CONVERT(sysname, DATABASEPROPERTYEX(@WorkspaceDatabase, N'Collation'));
    IF ISNULL(CONVERT(sysname, DATABASEPROPERTYEX(@WorkspaceDatabase, N'Status')), N'') <> N'ONLINE'
    BEGIN
        RAISERROR(N'STOP: the database [%s] exists but is not online. Nothing was changed.', 16, 1, @WorkspaceDatabase) WITH NOWAIT;
        SET NOEXEC ON;
        RETURN;
    END
    ELSE IF @existing IS NULL OR @existing <> @collation
    BEGIN
        RAISERROR(N'STOP: the database [%s] already exists with the collation %s, but PGR-OG has %s. The two must have the same collation. Nothing was changed. Name another database in @WorkspaceDatabase, or ask the developer.', 16, 1, @WorkspaceDatabase, @existing, @collation) WITH NOWAIT;
        SET NOEXEC ON;
        RETURN;
    END
    ELSE PRINT N'Database [' + @WorkspaceDatabase + N'] already exists with the collation of PGR-OG (' + @collation + N'): it is kept as it is.';
END

-- the application login: read and write on the new database only. The result is built from what is true in the new database afterwards, not from what the script meant to do.
IF LEN(ISNULL(@AppLogin, N'')) = 0
    SET @login_result = N'no login named in @AppLogin: nothing was granted';
ELSE IF SUSER_SID(@AppLogin) IS NULL
    SET @login_result = N'the login ' + QUOTENAME(@AppLogin) + N' does not exist on this server: nothing was granted';
ELSE IF IS_SRVROLEMEMBER(N'sysadmin', @AppLogin) = 1
    SET @login_result = @AppLogin + N' is a server administrator and already reaches every database; nothing was granted. A login with fewer rights is recommended (see README).';
ELSE
BEGIN
    SET @proc = QUOTENAME(@WorkspaceDatabase) + N'.sys.sp_executesql';   -- runs the statement inside the new database
    -- the one statement that reads the facts: the user the login has in the new database (found by its SID) and whether that user is in the two roles
    SET @probe = N'SELECT @u = dp.name, @r = IS_ROLEMEMBER(N''db_datareader'', dp.name), @w = IS_ROLEMEMBER(N''db_datawriter'', dp.name) FROM sys.database_principals dp WHERE dp.sid = SUSER_SID(@l)';
    BEGIN TRY
        EXEC @proc @probe, N'@l sysname, @u sysname OUTPUT, @r int OUTPUT, @w int OUTPUT', @l = @AppLogin, @u = @user OUTPUT, @r = @has_reader OUTPUT, @w = @has_writer OUTPUT;
        IF @user = N'dbo'
            SET @login_result = QUOTENAME(@AppLogin) + N' owns the database (it is dbo): nothing was granted. A login with fewer rights is recommended (see README).';
        ELSE
        BEGIN
            IF @user IS NULL
            BEGIN
                SET @sql = N'CREATE USER ' + QUOTENAME(@AppLogin) + N' FOR LOGIN ' + QUOTENAME(@AppLogin) + N';';
                EXEC @proc @sql;
                SET @did = @did + N'user created; ';
                SET @user = @AppLogin;
            END
            IF ISNULL(@has_reader, 0) = 0
            BEGIN
                SET @sql = N'ALTER ROLE db_datareader ADD MEMBER ' + QUOTENAME(@user) + N';';
                EXEC @proc @sql;
                SET @did = @did + N'db_datareader added; ';
            END
            IF ISNULL(@has_writer, 0) = 0
            BEGIN
                SET @sql = N'ALTER ROLE db_datawriter ADD MEMBER ' + QUOTENAME(@user) + N';';
                EXEC @proc @sql;
                SET @did = @did + N'db_datawriter added; ';
            END
            -- read the facts again: what the row says is what is true now
            SELECT @user = NULL, @has_reader = NULL, @has_writer = NULL;
            EXEC @proc @probe, N'@l sysname, @u sysname OUTPUT, @r int OUTPUT, @w int OUTPUT', @l = @AppLogin, @u = @user OUTPUT, @r = @has_reader OUTPUT, @w = @has_writer OUTPUT;
            SET @login_result = CASE
                WHEN @user IS NULL THEN N'FAILED: the login ' + QUOTENAME(@AppLogin) + N' has no user in [' + @WorkspaceDatabase + N'] after the script ran. Done: ' + CASE WHEN @did = N'' THEN N'nothing' ELSE @did END
                WHEN ISNULL(@has_reader, 0) = 0 OR ISNULL(@has_writer, 0) = 0 THEN N'FAILED: the user ' + QUOTENAME(@user) + N' in [' + @WorkspaceDatabase + N'] is still without '
                    + CASE WHEN ISNULL(@has_reader, 0) = 0 THEN N'db_datareader ' ELSE N'' END + CASE WHEN ISNULL(@has_writer, 0) = 0 THEN N'db_datawriter ' ELSE N'' END + N'after the script ran. Done: ' + CASE WHEN @did = N'' THEN N'nothing' ELSE @did END
                ELSE N'login ' + QUOTENAME(@AppLogin) + N' is the user ' + QUOTENAME(@user) + N' in [' + @WorkspaceDatabase + N'] with db_datareader and db_datawriter ('
                    + CASE WHEN @did = N'' THEN N'already so: nothing changed' ELSE N'done now: ' + @did END + N')' END;
        END
    END TRY
    BEGIN CATCH
        SET @err = ERROR_MESSAGE();
        SET @login_result = N'FAILED: ' + ISNULL(@err, N'') + N' Done before the error: ' + CASE WHEN @did = N'' THEN N'nothing' ELSE @did END + N'. Fix the cause and run the script again (it is re-runnable).';
        RAISERROR(N'The application login was NOT set up: %s', 16, 1, @err);
    END CATCH
END
PRINT N'@AppLogin: ' + @login_result;
PRINT N'Next: run 060_pgr_workspace_users_rights.sql on the database [' + @WorkspaceDatabase + N'], and put the new database into your backup routine.';

SELECT @WorkspaceDatabase AS [database],
       CONVERT(sysname, DATABASEPROPERTYEX(@WorkspaceDatabase, N'Collation')) AS [collation],
       CONVERT(sysname, DATABASEPROPERTYEX(@WorkspaceDatabase, N'Recovery')) AS recovery_model,
       @login_result AS app_login;
GO
SET NOEXEC OFF;   -- after a STOP above this frees the SSMS window for the next script (harmless otherwise)
