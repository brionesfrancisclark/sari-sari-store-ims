@echo off
rem First time on this computer, for example after downloading the system from GitHub?
rem 1. Start Apache and MySQL in the XAMPP Control Panel.  2. Double-click this file.
rem It makes app\config.php if it is missing, then creates the database (or updates it). Data is never deleted.
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\install-db.php %*
echo.
pause
