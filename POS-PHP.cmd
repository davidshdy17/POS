@echo off
setlocal DisableDelayedExpansion
if not defined BUAHPOS_PHP set "BUAHPOS_PHP=C:\laragon\bin\php\php-8.3.30-Win32-vs16-x64\php.exe"
if not exist "%BUAHPOS_PHP%" (
  >&2 echo PHP Laragon tidak ditemukan: "%BUAHPOS_PHP%"
  >&2 echo Atur BUAHPOS_PHP ke lokasi php.exe yang benar.
  exit /b 1
)
for %%I in ("%BUAHPOS_PHP%") do set "PHP_BINARY=%%~fI"
pushd "%~dp0" || exit /b 1
"%PHP_BINARY%" %*
set "POS_EXIT_CODE=%errorlevel%"
popd
exit /b %POS_EXIT_CODE%
