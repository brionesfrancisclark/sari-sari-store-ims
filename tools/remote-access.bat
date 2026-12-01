@echo off
rem Phone access: double-click to check everything and see the addresses to open on your phone.
rem To add the app-only Apache site for Tailscale (once), run in Command Prompt:
rem     tools\remote-access.bat install
rem then restart Apache in the XAMPP Control Panel and double-click this file again.
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\remote-access.php %*
echo.
pause
