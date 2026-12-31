# Prepares a new Windows computer with demonstration data only. Safe to run again after a failure.
# Checks PHP, Node.js, Python, MySQL and Composer, then installs only what is missing (after one confirmation).
# It refuses to touch a computer that already has its own IDPS setup.
# Run: powershell -ExecutionPolicy Bypass -File scripts\setup-new-device.ps1
# A MySQL that already runs on port 3306 is used as is; if its root account has a password, set $env:IDPS_SETUP_PASSWORD first.
# Keep this file ASCII and free of PowerShell 7 syntax: Windows PowerShell 5.1 starts it and hands over to version 7.
param([switch]$Yes)
$ErrorActionPreference='Stop'
$PSNativeCommandUseErrorActionPreference=$false
$root=(Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$backend=Join-Path $root 'apps/backend'
$frontend=Join-Path $root 'apps/frontend'
$dotenv=Join-Path $backend '.env'
$local=Join-Path $root '.local'
$marker=Join-Path $local 'new-device-setup'
$toolsFile=Join-Path $local 'tools.json'
$mysqlHome=Join-Path $local 'mysql'
$mysqlReady=Join-Path $mysqlHome 'ready'
$rootPassword=Join-Path $mysqlHome 'root-password'
$runtime=Join-Path $PSScriptRoot 'local-runtime.ps1'
$extensions='pdo_mysql','bcmath','zip','gd','mbstring','fileinfo','openssl','dom'
function Invoke-Step([string]$label,[scriptblock]$command){
 Write-Host "$label..."
 & $command
 if($LASTEXITCODE -ne 0){throw "$label failed."}
}
function Set-DotEnv([string]$key,[string]$value){
 $lines=@(Get-Content -LiteralPath $dotenv | Where-Object {-not $_.StartsWith("$key=")})
 Set-Content -LiteralPath $dotenv -Value ($lines+"$key=$value") -Encoding utf8NoBOM
}
function Install-Package([string]$id){
 if(-not(Get-Command winget -ErrorAction SilentlyContinue)){throw 'winget is missing. Install or update "App Installer" from the Microsoft Store, then run this again.'}
 Write-Host "Installing $id..."
 $arguments=@('install','--id',$id,'--exact','--source','winget','--silent','--disable-interactivity','--accept-package-agreements','--accept-source-agreements')
 # The exit code is not trusted ("already installed" is an error for winget); each program is looked up again afterwards.
 & winget @arguments | Out-Host
 $env:Path=(@($env:Path,[Environment]::GetEnvironmentVariable('Path','Machine'),[Environment]::GetEnvironmentVariable('Path','User')) | Where-Object {$_}) -join ';'
}
# Not through winget: its MySQL address stops working when a newer release comes out. The archive address stays.
# The SHA256 is the one published for this file in the winget catalogue.
function Install-MySql{
 Install-Package 'Microsoft.VCRedist.2015+.x64'
 Write-Host 'Downloading MySQL 8.4.9 (130 MB)...'
 $msi=Join-Path ([IO.Path]::GetTempPath()) "idps-mysql-$PID.msi"
 $previousProgress=$ProgressPreference
 try{
  $ProgressPreference='SilentlyContinue'
  Invoke-WebRequest -Uri 'https://cdn.mysql.com/archives/mysql-8.4/mysql-8.4.9-winx64.msi' -OutFile $msi -MaximumRetryCount 3 -RetryIntervalSec 5
  if((Get-FileHash -LiteralPath $msi -Algorithm SHA256).Hash -ne '7C3CAEDE97BB4AF923505A92E0B9C9FAB1E5074A841B632387AF7FB059AFBD1E'){throw 'The MySQL download is damaged. Run this again.'}
  Write-Host 'Installing MySQL 8.4.9...'
  $process=Start-Process msiexec.exe -ArgumentList '/i',"`"$msi`"",'/passive','/norestart' -Verb RunAs -Wait -PassThru
  if($process.ExitCode -notin 0,3010){throw "The MySQL installer failed with code $($process.ExitCode)."}
 }finally{$ProgressPreference=$previousProgress;Remove-Item -LiteralPath $msi -ErrorAction SilentlyContinue}
}
function Confirm-Install([string[]]$names){
 Write-Host ''
 Write-Host "Missing on this computer: $($names -join ', ')"
 Write-Host 'They will be downloaded from their official sources and their licences accepted. Windows may ask for permission.'
 if(-not $Yes -and (Read-Host 'Install them now? (y/n)') -notmatch '^\s*[yY]'){throw 'Nothing was installed.'}
}
# The first existing program that passes its version test. The Microsoft Store placeholders are skipped.
function Find-Program([string]$name,[string[]]$patterns,[scriptblock]$test){
 $candidates=@(foreach($pattern in $patterns){Get-Item -Path $pattern -ErrorAction SilentlyContinue | ForEach-Object {$_.FullName}})
 $candidates+=@(Get-Command "$name.exe" -All -CommandType Application -ErrorAction SilentlyContinue | ForEach-Object {$_.Source} | Where-Object {$_ -notlike '*\Microsoft\WindowsApps\*'})
 foreach($candidate in $candidates){
  try{& $test $candidate | Out-Null; if($LASTEXITCODE -eq 0){return $candidate}}catch{Write-Verbose "$candidate does not run"}
 }
 return $null
}
function Find-Php{Find-Program 'php' @("$env:LOCALAPPDATA\Microsoft\WinGet\Packages\PHP.PHP.8.4_*\php.exe","$env:ProgramFiles\WinGet\Packages\PHP.PHP.8.4_*\php.exe",'C:\laragon\bin\php\*\php.exe') {param($exe) & $exe -n -r 'exit(PHP_VERSION_ID >= 80401 ? 0 : 1);'}}
function Find-Node{Find-Program 'node' @("$env:ProgramFiles\nodejs\node.exe") {param($exe) & $exe -e 'const [a,b]=process.versions.node.split(String.fromCharCode(46)).map(Number); process.exit((a===22&&b>=18)||(a===24&&b>=12)||a>24?0:1)'}}
function Find-Python{Find-Program 'python' @("$env:LOCALAPPDATA\Programs\Python\Python313\python.exe","$env:ProgramFiles\Python313\python.exe") {param($exe) & $exe -c 'import sys; sys.exit(sys.version_info < (3, 11) or sys.maxsize < 2**32)'}}
function Find-Mysqld{Find-Program 'mysqld' @("$env:ProgramFiles\MySQL\MySQL Server 8.4\bin\mysqld.exe") {param($exe) $text=(& $exe --no-defaults --version) -join ' '; if($text -notmatch 'Ver 8\.4\.'){throw 'Not MySQL 8.4'}}}
function Get-MissingExtensions{$loaded=@(& $php -m); @($extensions | Where-Object {$loaded -notcontains $_})}

if(-not(Test-Path -LiteralPath $marker) -and ((Test-Path -LiteralPath $dotenv) -or (Test-Path -LiteralPath $mysqlHome) -or (Test-Path -LiteralPath (Join-Path $local 'mysql.json')))){
 throw 'IDPS is already set up here. Nothing was changed. Use: pwsh scripts\local-runtime.ps1 -Action start'
}
if($root -match '[^\x20-\x7E]'){throw "MySQL cannot use a folder with Arabic letters in its path. Move the project, for example to C:\IDPS. Current folder: $root"}

if($PSVersionTable.PSVersion.Major -lt 7){
 $findPwsh={Get-Item -Path "$env:ProgramFiles\PowerShell\7\pwsh.exe" -ErrorAction SilentlyContinue | ForEach-Object {$_.FullName}; Get-Command pwsh.exe -ErrorAction SilentlyContinue | ForEach-Object {$_.Source}}
 $pwsh=& $findPwsh | Select-Object -First 1
 if(-not $pwsh){
  Confirm-Install @('PowerShell 7')
  Install-Package 'Microsoft.PowerShell'
  $pwsh=& $findPwsh | Select-Object -First 1
 }
 if(-not $pwsh){throw 'PowerShell 7 could not be installed. Read the winget message above.'}
 $forward=@('-NoProfile','-ExecutionPolicy','Bypass','-File',$PSCommandPath)
 if($Yes){$forward+='-Yes'}
 & $pwsh @forward
 exit $LASTEXITCODE
}

Write-Host 'Checking programs...'
# A private database inside .local, unless this computer already has a MySQL for development.
$ownMysql=(Test-Path -LiteralPath $mysqlHome) -or (-not(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue) -and -not(Test-Path -LiteralPath 'C:\laragon\bin\mysql'))
if(-not $ownMysql -and -not(Get-NetTCPConnection -State Listen -LocalPort 3306 -ErrorAction SilentlyContinue)){throw 'Laragon is installed but its MySQL is not running. Open Laragon, start MySQL, then run this again.'}
$programs=@(
 @{name='PHP 8.4';id='PHP.PHP.8.4';find={Find-Php}},
 @{name='Node.js 24';id='OpenJS.NodeJS.24';find={Find-Node}},
 @{name='Python 3.13';id='Python.Python.3.13';find={Find-Python}}
)
if($ownMysql){$programs+=@{name='MySQL 8.4';find={Find-Mysqld}}}
$missing=@()
foreach($program in $programs){
 $program.path=& $program.find
 if($program.path){Write-Host "  found    $($program.name): $($program.path)"}else{Write-Host "  missing  $($program.name)";$missing+=$program}
}
if($missing.Count){
 Confirm-Install @($missing | ForEach-Object {$_.name})
 foreach($program in $missing){
  if($program.id){Install-Package $program.id}else{Install-MySql}
  $program.path=& $program.find
  if(-not $program.path){throw "$($program.name) could not be installed. Read the messages above, then run this again."}
 }
}
$php=$programs[0].path;$node=$programs[1].path;$python=$programs[2].path
$mysqld=if($ownMysql){$programs[3].path}else{$null}
$env:Path="$(Split-Path $php);$(Split-Path $node);$env:Path"

New-Item -ItemType Directory -Path $local -Force | Out-Null
New-Item -ItemType File -Path $marker -Force | Out-Null
$previousDatabase=$env:IDPS_SETUP_DATABASE;$previousPassword=$env:IDPS_SETUP_PASSWORD
$phpConfig=$null
if(@(Get-MissingExtensions).Count){
 # A private php.ini: the installed PHP and its own settings stay as they are.
 $phpConfig=Join-Path $local 'php'
 New-Item -ItemType Directory -Path $phpConfig -Force | Out-Null
 $lines=@("extension_dir=`"$(Join-Path (Split-Path $php) 'ext')`"")+@('curl','fileinfo','gd','mbstring','openssl','pdo_mysql','zip' | ForEach-Object {"extension=$_"})
 Set-Content -LiteralPath (Join-Path $phpConfig 'php.ini') -Value $lines -Encoding utf8NoBOM
 $env:PHPRC=$phpConfig
 $stillMissing=@(Get-MissingExtensions)
 if($stillMissing.Count){throw "PHP extensions could not be enabled: $($stillMissing -join ', ')"}
}
$composerPhar=Join-Path $local 'tools/composer.phar'
if(-not(Get-Command composer -ErrorAction SilentlyContinue) -and -not(Test-Path -LiteralPath $composerPhar)){
 Write-Host 'Downloading Composer...'
 New-Item -ItemType Directory -Path (Split-Path $composerPhar) -Force | Out-Null
 $installer=Join-Path $local 'tools/composer-setup.php'
 Invoke-WebRequest -Uri 'https://getcomposer.org/installer' -OutFile $installer
 $expected=([string](Invoke-RestMethod -Uri 'https://composer.github.io/installer.sig')).Trim()
 if((Get-FileHash -LiteralPath $installer -Algorithm SHA384).Hash -ne $expected){Remove-Item -LiteralPath $installer;throw 'The Composer download is damaged. Run this again.'}
 Invoke-Step 'Preparing Composer' {& $php $installer --quiet "--install-dir=$(Split-Path $composerPhar)" --filename=composer.phar}
 Remove-Item -LiteralPath $installer
}
$aiPython=Join-Path $local 'ai-venv/Scripts/python.exe'
Push-Location $root
try{
 Invoke-Step 'Installing backend packages' {if(Test-Path -LiteralPath $composerPhar){& $php $composerPhar install "--working-dir=$backend" --no-interaction --prefer-dist}else{composer install "--working-dir=$backend" --no-interaction --prefer-dist}}
 Invoke-Step 'Installing frontend packages' {& (Join-Path (Split-Path $node) 'npm.cmd') --prefix $frontend ci --ignore-scripts}
 if(-not(Test-Path -LiteralPath $aiPython)){Invoke-Step 'Creating Python environment' {& $python -m venv (Join-Path $local 'ai-venv')}}
 Invoke-Step 'Installing Python packages' {& $aiPython -m pip install -q -r services/ai/requirements.txt}
 [ordered]@{php=$php;php_config=$phpConfig;node=$node;python=$aiPython;mysqld=$mysqld} | ConvertTo-Json | Set-Content -LiteralPath $toolsFile -Encoding utf8NoBOM
 if($ownMysql){
  if(-not(Test-Path -LiteralPath $mysqlReady)){
   # Without the ready file the folder only holds an interrupted first initialisation by this script.
   & $runtime -Action stop | Out-Null
   if(Test-Path -LiteralPath $mysqlHome){Remove-Item -LiteralPath $mysqlHome -Recurse -Force}
   New-Item -ItemType Directory -Path $mysqlHome -Force | Out-Null
   Invoke-Step 'Creating database folder' {& $mysqld --no-defaults --initialize-insecure "--datadir=$(Join-Path $mysqlHome 'data')"}
   & $runtime -Action start-mysql
   $env:IDPS_SETUP_PASSWORD=[guid]::NewGuid().ToString('N')+[guid]::NewGuid().ToString('N')
   Set-Content -LiteralPath $rootPassword -Value $env:IDPS_SETUP_PASSWORD -NoNewline -Encoding utf8NoBOM
   Invoke-Step 'Protecting database' {& $php -r '$p = new PDO(''mysql:host=127.0.0.1;port=3306'', ''root''); $p->exec(''ALTER USER CURRENT_USER() IDENTIFIED BY ''.$p->quote(getenv(''IDPS_SETUP_PASSWORD'')));'}
   New-Item -ItemType File -Path $mysqlReady -Force | Out-Null
  }else{
   & $runtime -Action start-mysql
   $env:IDPS_SETUP_PASSWORD=Get-Content -LiteralPath $rootPassword -Raw
  }
 }
 Invoke-Step 'Preparing database accounts' {& $php scripts/setup_local_mysql.php}
 if(-not(Select-String -LiteralPath $dotenv -Pattern '^APP_KEY=base64:' -Quiet)){Invoke-Step 'Creating application key' {& $php apps/backend/artisan key:generate --no-interaction}}
 if(-not(Select-String -LiteralPath $dotenv -Pattern '^IDPS_AI_SERVICE_KEY=.' -Quiet)){Set-DotEnv 'IDPS_AI_SERVICE_KEY' ([guid]::NewGuid().ToString('N')+[guid]::NewGuid().ToString('N'))}
 Set-DotEnv 'DB_DATABASE' 'idps_demo'
 Set-DotEnv 'IDPS_PYTHON' "`"$($aiPython.Replace('\','/'))`""
 Set-Content -LiteralPath (Join-Path $frontend '.env.local') -Value 'VITE_IDPS_DEMO=1' -Encoding utf8NoBOM
 Invoke-Step 'Creating demonstration database' {& $php scripts/reset_local_demo.php}
 Invoke-Step 'Creating tables' {& $php apps/backend/artisan migrate --database=mysql_migrations --force --no-interaction}
 $env:IDPS_SETUP_DATABASE='idps_demo'
 Invoke-Step 'Limiting database privileges' {& $php scripts/harden_local_mysql.php}
 Invoke-Step 'Writing demonstration data, about a minute' {& $php apps/backend/artisan db:seed --class=DemoOperationsSeeder --force --no-interaction}
}finally{
 $env:IDPS_SETUP_DATABASE=$previousDatabase;$env:IDPS_SETUP_PASSWORD=$previousPassword
 Pop-Location
}
Write-Host ''
Write-Host 'Done. Open a new terminal in this folder and start with: pwsh scripts\local-runtime.ps1 -Action start'
Write-Host 'Then open http://127.0.0.1:5173. Accounts: .local/demo-accounts.json'
