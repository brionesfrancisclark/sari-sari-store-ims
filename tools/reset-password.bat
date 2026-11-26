@echo off
rem Forgot the admin password AND lost the recovery code? Double-click this file on the store computer.
rem It sets a temporary password (see reset-password.php). MySQL must be running in XAMPP.
cd /d "%~dp0.."
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
"%PHP%" tools\reset-password.php
echo.
pause
