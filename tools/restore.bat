@echo off
rem Moving the store here? Run setup.bat first, then drag the backup zip file onto this file.
rem Double-clicked without a file, it lists the backups in storage\backups. It asks before replacing anything
rem and keeps a safety backup of the data that was here. MySQL must be running in XAMPP.
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\restore.php %*
echo.
pause
