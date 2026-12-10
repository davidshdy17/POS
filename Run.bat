@echo off
setlocal
title BuahPOS - Laravel MySQL Mobile
if not exist "%~dp0.env.mobile" (
  echo Profil .env.mobile belum tersedia. Ikuti docs/MOBILE-SETUP.md.
  pause
  exit /b 1
)
call "%~dp0POS-PHP.cmd" artisan config:clear --env=mobile --no-interaction
if errorlevel 1 (
  pause
  exit /b 1
)
call "%~dp0POS-PHP.cmd" artisan migrate:status --env=mobile --no-interaction >nul 2>&1
if errorlevel 1 (
  echo Database POS belum siap. Nyalakan MySQL di Laragon dan periksa .env.mobile.
  echo Periksa detail: POS-PHP.cmd artisan migrate:status --env=mobile
  pause
  exit /b 1
)
echo BuahPOS dengan Laragon: http://localhost:8001
echo Gunakan IP laptop dan port 8001 pada smartphone.
call "%~dp0POS-PHP.cmd" artisan serve --env=mobile --no-reload --host=0.0.0.0 --port=8001
set "POS_EXIT_CODE=%errorlevel%"
pause
exit /b %POS_EXIT_CODE%
