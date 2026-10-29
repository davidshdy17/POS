@echo off
title BuahPOS - Server Toko
cd /d "%~dp0"
echo.
echo  BuahPOS siap dijalankan.
echo  Komputer ini: http://localhost:8000
echo  Smartphone: http://IP-KOMPUTER:8000 pada Wi-Fi yang sama.
echo  Tutup jendela ini untuk menghentikan server.
echo.
php artisan serve --host=0.0.0.0 --port=8000
pause
