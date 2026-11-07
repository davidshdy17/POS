param([ValidatePattern('^[a-zA-Z0-9_]+$')][string]$Database='pos_central',[int]$Port=3306,[string]$Username='root')
$ErrorActionPreference='Stop'
$root=$PSScriptRoot
$source=Join-Path $root '.env'
$destination=Join-Path $root '.env.mobile'
if(Test-Path -LiteralPath $destination){throw '.env.mobile sudah ada. Tidak ditimpa.'}
$text=[IO.File]::ReadAllText($source)
function Set-Value([string]$key,[string]$value){
 $pattern='(?m)^'+[regex]::Escape($key)+'=.*$'
 if([regex]::IsMatch($script:text,$pattern)){$script:text=[regex]::Replace($script:text,$pattern,$key+'='+$value)}else{$script:text += "`n"+$key+'='+$value}
}
Set-Value 'APP_ENV' 'mobile'
Set-Value 'APP_URL' 'http://localhost:8001'
Set-Value 'DB_CONNECTION' 'mysql'
Set-Value 'DB_HOST' '127.0.0.1'
Set-Value 'DB_PORT' $Port.ToString()
Set-Value 'DB_DATABASE' $Database
Set-Value 'DB_USERNAME' $Username
Set-Value 'POS_STORE_ID' ([guid]::NewGuid().ToString())
[IO.File]::WriteAllText($destination,$text,[Text.UTF8Encoding]::new($false))
Write-Output 'Profil .env.mobile dibuat. Periksa DB_PASSWORD dan database tujuan sebelum menjalankan migration. Database belum disentuh.'
