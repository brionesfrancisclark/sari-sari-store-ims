@echo off
rem Copies all the store data from this computer to the cloud website, then checks every record.
rem See docs\CLOUD_DEPLOYMENT.md. Options: --replace, --check, --ca=FILE
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\cloud-migrate.php %*
echo.
pause
