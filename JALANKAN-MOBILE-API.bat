@echo off
title BuahPOS - Laravel MySQL Mobile
cd /d "%~dp0"
if not exist ".env.mobile" (
  echo Profil .env.mobile belum tersedia. Ikuti docs/MOBILE-SETUP.md.
  pause
  exit /b 1
)
echo Laravel MySQL: http://localhost:8001
echo Gunakan IP laptop dan port 8001 pada smartphone.
php artisan config:clear --env=mobile --no-interaction
if errorlevel 1 exit /b 1
php artisan serve --env=mobile --no-reload --host=0.0.0.0 --port=8001
pause
