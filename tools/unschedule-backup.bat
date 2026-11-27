@echo off
rem Turns off the automatic daily backup that tools\schedule-backup.bat turned on.
rem The backups already saved in storage\backups are kept.
set "TASK=Sari-Sari Store backup"
schtasks /Delete /F /TN "%TASK%" >nul 2>&1 && echo The daily backup is off. || echo There was no daily backup task.
schtasks /Delete /F /TN "%TASK% (after log on)" >nul 2>&1 && echo The backup after logging on is off.
echo.
pause
