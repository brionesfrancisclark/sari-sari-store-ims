@echo off
rem Saves all the store data (records and product photos) in one zip file in storage\backups.
rem Copy that file to a USB drive or Google Drive. MySQL must be running in XAMPP.
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\backup.php %*
echo.
pause
