$ErrorActionPreference='Stop'
$php=(Get-Command php.exe -ErrorAction SilentlyContinue).Source
if(!$php){$php='C:\xampp\php\php.exe'}
if(!(Test-Path $php)){throw 'Install PHP 8.1+ with PDO MySQL first.'}
function Read-LocalSecret($prompt){
 $secure=Read-Host $prompt -AsSecureString
 return [System.Net.NetworkCredential]::new('local',$secure).Password
}
$env:PH_DB_HOST='127.0.0.1'
$env:PH_DB_PORT='3306'
$env:PH_DB_NAME='taskmate'
$env:PH_DB_USER='taskmate_app'
$env:PH_OWNER_EMAIL='admin@example.test'
$env:PH_BASE_URL='http://127.0.0.1:8091'
if(!(Test-Path config/local.key)){
 Write-Host 'First run creates taskmate and taskmate_app on local MySQL 8.'
 $env:PH_INSTALL_PASSWORD=Read-LocalSecret 'MySQL root password'
 $env:PH_NEW_PASSWORD=Read-LocalSecret 'Choose a demo login password (12+ characters)'
 & $php scripts/local.php install
 $status=$LASTEXITCODE
 Remove-Item Env:PH_INSTALL_PASSWORD,Env:PH_NEW_PASSWORD -ErrorAction SilentlyContinue
 if($status -ne 0){throw 'Check the setup message above. Do not delete existing databases.'}
}
$env:PH_DB_PASSWORD=(Get-Content config/local.key -Raw).Trim()
& $php scripts/local.php
if($LASTEXITCODE -ne 0){throw 'Check MySQL and your local key.'}
Write-Host 'Sign in as admin@example.test with your demo password. Keep this window open.'
Start-Process 'http://127.0.0.1:8091/login.php'
& $php -S 127.0.0.1:8091 -t public
