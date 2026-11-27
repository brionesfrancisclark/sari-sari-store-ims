@echo off
rem Turns on the automatic daily backup in Windows Task Scheduler. Double-click it once.
rem   - Every day at 8:00 PM (or the time given, e.g.  schedule-backup.bat 21:30) it saves a backup
rem     in storage\backups. Only the newest automatic copies are kept (14 unless set in app\config.php).
rem   - Also 10 minutes after you log on to Windows, if the last backup is more than 20 hours old
rem     (for days the computer was off at backup time). Windows may ask for administrator rights for this one.
rem MySQL must be running in XAMPP at that time; if it is not, the Backups page in the system shows a warning.
rem To turn it off again, double-click tools\unschedule-backup.bat.
setlocal
cd /d "%~dp0.."
set "PROJECT=%CD%"
set "PHP=%~dp0..\..\..\php\php.exe"
if not exist "%PHP%" set "PHP=C:\xampp\php\php.exe"
for %%I in ("%PHP%") do set "PHP=%%~fI"
if not exist "%PHP%" (
    echo Cannot find XAMPP's php.exe. Is XAMPP installed in C:\xampp?
    pause
    exit /b 1
)
set "AT=%~1"
if "%AT%"=="" set "AT=20:00"
set "TASK=Sari-Sari Store backup"

schtasks /Create /F /TN "%TASK%" /SC DAILY /ST %AT% /TR "\"%PHP%\" \"%PROJECT%\tools\backup.php\" --auto"
if errorlevel 1 (
    echo.
    echo Could not create the daily backup task. Try right-clicking this file and choosing "Run as administrator".
    pause
    exit /b 1
)
echo The daily backup at %AT% is on.

schtasks /Create /F /TN "%TASK% (after log on)" /SC ONLOGON /DELAY 0010:00 /TR "\"%PHP%\" \"%PROJECT%\tools\backup.php\" --auto --skip-if-recent=20" >nul 2>&1
if errorlevel 1 (
    echo The extra backup after logging on needs administrator rights: right-click this file and choose "Run as administrator" to add it.
) else (
    echo The backup after logging on, for days the computer was off at %AT%, is on.
)

echo.
echo Making a first backup now to check that it works...
"%PHP%" "%PROJECT%\tools\backup.php" --auto
echo.
pause
