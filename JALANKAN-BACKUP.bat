@echo off
title BuahPOS - Backup Harian
cd /d "%~dp0"
echo Backup lokal harian pukul 21.00 WIB.
echo Biarkan jendela ini aktif dan komputer menyala agar jadwal berjalan.
echo Untuk backup langsung: php artisan pos:backup
echo Untuk backup langsung ke Google Drive: php artisan pos:backup --cloud
php artisan schedule:work
pause
