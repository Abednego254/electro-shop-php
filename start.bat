@echo off
setlocal EnableExtensions
cd /d "%~dp0"
title Electro Shop (PHP)
set "PORT=8000"
set "URL=http://127.0.0.1:%PORT%"
set "HOST=127.0.0.1"
set "DORESET="
set "DOSTOP="
for %%A in (%*) do (
  if /i "%%A"=="lan" set "HOST=0.0.0.0"
  if /i "%%A"=="reset" set "DORESET=1"
  if /i "%%A"=="stop" set "DOSTOP=1"
)

echo.
echo   Electro Shop (PHP)
echo   ------------------

set "BUSY="
set "OTHER="
for /f "tokens=5" %%P in ('netstat -ano ^| findstr /R /C:":%PORT% .*LISTENING"') do call :check_pid %%P
if defined OTHER goto port_taken
if defined DOSTOP (
  if defined BUSY (echo   The shop has been stopped.) else (echo   The shop is not running.)
  exit /b 0
)

set "PHP="
for /f "delims=" %%P in ('where php 2^>nul') do if not defined PHP set "PHP=%%P"
for /d %%D in ("%LOCALAPPDATA%\Microsoft\WinGet\Packages\PHP.PHP*") do if not defined PHP if exist "%%D\php.exe" set "PHP=%%D\php.exe"
if not defined PHP if exist "C:\xampp\php\php.exe" set "PHP=C:\xampp\php\php.exe"
if not defined PHP goto no_php
for %%P in ("%PHP%") do set "PHPDIR=%%~dpP"

set PHPFLAGS=
"%PHP%" -r "exit(extension_loaded('pdo_sqlite') ? 0 : 1);" >nul 2>nul
if errorlevel 1 set PHPFLAGS=-d extension_dir="%PHPDIR%ext" -d extension=pdo_sqlite

if defined DORESET (
  echo   Resetting to fresh demo data...
  "%PHP%" %PHPFLAGS% seed.php --reset || goto fail
) else if not exist "data\shop.db" (
  echo   Loading demo data...
  "%PHP%" %PHPFLAGS% seed.php || goto fail
)

echo.
echo   Ready. Open this in your browser:
echo       %URL%
if "%HOST%"=="0.0.0.0" (
  echo   From a phone on the same Wi-Fi, use one of these:
  for /f "tokens=2 delims=:" %%I in ('ipconfig ^| findstr /C:"IPv4"') do echo       http://%%I:%PORT%
)
echo.
echo   Logins:  owner / owner123    brian / brian123    faith / faith123
echo   Leave this window open while you use the shop. Close it or press Ctrl+C to stop.
echo.
if not defined NO_BROWSER start "" /b powershell -NoProfile -WindowStyle Hidden -Command "Start-Sleep -Seconds 2; Start-Process '%URL%'"
"%PHP%" %PHPFLAGS% -S %HOST%:%PORT% -t public public/index.php
exit /b 0

:no_php
echo.
echo   PHP was not found. Install it with:  winget install PHP.PHP.8.3
echo   Then run this file again.
echo.
pause
exit /b 1

:fail
echo.
echo   Something went wrong during setup. The message above says what.
echo.
pause
exit /b 1

:check_pid
tasklist /FI "PID eq %1" /NH | findstr /I /C:"php.exe" >nul
if errorlevel 1 (
  set "OTHER=1"
  exit /b 0
)
set "BUSY=1"
taskkill /F /T /PID %1 >nul 2>nul
timeout /t 2 >nul 2>nul
exit /b 0

:port_taken
echo.
echo   Another program is already using port %PORT%. Close it, then run this file again.
echo.
exit /b 1
