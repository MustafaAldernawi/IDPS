#Requires -Version 7.0
# Prepares a new Windows computer with demonstration data only. Safe to run again after a failure.
# It refuses to touch a computer that already has its own IDPS setup. Start MySQL in Laragon first.
# If the MySQL root account has a password, set $env:IDPS_SETUP_PASSWORD before running.
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$false
$root=(Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$backend=Join-Path $root 'apps/backend'
$frontend=Join-Path $root 'apps/frontend'
$dotenv=Join-Path $backend '.env'
$local=Join-Path $root '.local'
$marker=Join-Path $local 'new-device-setup'
function Invoke-Step([string]$label,[scriptblock]$command){
 Write-Host "$label..."
 & $command
 if($LASTEXITCODE -ne 0){throw "$label failed."}
}
function Set-DotEnv([string]$key,[string]$value){
 $lines=@(Get-Content -LiteralPath $dotenv | Where-Object {-not $_.StartsWith("$key=")})
 Set-Content -LiteralPath $dotenv -Value ($lines+"$key=$value") -Encoding utf8NoBOM
}
if(-not(Test-Path -LiteralPath $marker) -and ((Test-Path -LiteralPath $dotenv) -or (Test-Path -LiteralPath (Join-Path $local 'mysql.json')))){
 throw 'IDPS is already set up here. Nothing was changed. Use ./scripts/local-runtime.ps1 -Action start'
}
foreach($tool in 'php','composer','node','npm','python'){if(-not(Get-Command $tool -ErrorAction SilentlyContinue)){throw "$tool is missing or not on PATH."}}
php -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);'
if($LASTEXITCODE -ne 0){throw 'PHP 8.4.1 or newer is required.'}
$modules=@(php -m)
foreach($extension in 'pdo_mysql','bcmath','zip','gd','mbstring','fileinfo','openssl','dom'){if($modules -notcontains $extension){throw "PHP extension $extension is not enabled in php.ini."}}
$node=[version]((node --version).TrimStart('v'))
if(-not(($node.Major -eq 22 -and $node.Minor -ge 18) -or ($node.Major -eq 24 -and $node.Minor -ge 12) -or $node.Major -gt 24)){throw 'Node.js 24.12 or newer is required.'}
python -c 'import sys; sys.exit(sys.version_info < (3, 11))'
if($LASTEXITCODE -ne 0){throw 'Python 3.13 is required.'}
if(-not(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue)){throw 'MySQL is not running. Open Laragon and start MySQL.'}

New-Item -ItemType Directory -Path $local -Force | Out-Null
New-Item -ItemType File -Path $marker -Force | Out-Null
$previousDatabase=$env:IDPS_SETUP_DATABASE
Push-Location $root
try{
 Invoke-Step 'Installing backend packages' {composer install "--working-dir=$backend" --no-interaction --prefer-dist}
 Invoke-Step 'Installing frontend packages' {npm --prefix $frontend ci --ignore-scripts}
 Invoke-Step 'Installing Python packages' {python -m pip install -q -r services/ai/requirements.txt}
 Invoke-Step 'Preparing database accounts' {php scripts/setup_local_mysql.php}
 if(-not(Select-String -LiteralPath $dotenv -Pattern '^APP_KEY=base64:' -Quiet)){Invoke-Step 'Creating application key' {php apps/backend/artisan key:generate --no-interaction}}
 if(-not(Select-String -LiteralPath $dotenv -Pattern '^IDPS_AI_SERVICE_KEY=.' -Quiet)){Set-DotEnv 'IDPS_AI_SERVICE_KEY' ([guid]::NewGuid().ToString('N')+[guid]::NewGuid().ToString('N'))}
 Set-DotEnv 'DB_DATABASE' 'idps_demo'
 Set-Content -LiteralPath (Join-Path $frontend '.env.local') -Value 'VITE_IDPS_DEMO=1' -Encoding utf8NoBOM
 Invoke-Step 'Creating demonstration database' {php scripts/reset_local_demo.php}
 Invoke-Step 'Creating tables' {php apps/backend/artisan migrate --database=mysql_migrations --force --no-interaction}
 $env:IDPS_SETUP_DATABASE='idps_demo'
 Invoke-Step 'Limiting database privileges' {php scripts/harden_local_mysql.php}
 Invoke-Step 'Writing demonstration data, about a minute' {php apps/backend/artisan db:seed --class=DemoOperationsSeeder --force --no-interaction}
}finally{
 $env:IDPS_SETUP_DATABASE=$previousDatabase
 Pop-Location
}
Write-Host ''
Write-Host 'Done. Start with: ./scripts/local-runtime.ps1 -Action start'
Write-Host 'Then open http://127.0.0.1:5173. Accounts: .local/demo-accounts.json'
