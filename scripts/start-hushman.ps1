param([switch] $SetupOnly)

$ErrorActionPreference = 'Stop'
$mysql = 'C:/xampp/mysql/bin/mysql.exe'
$php = 'C:/xampp/php/php.exe'
$database = 'partnerhub'
$connection = @('--protocol=TCP','-h','127.0.0.1','-P','3307','--connect-timeout=5')
$profileDirectory = Join-Path $env:LOCALAPPDATA 'PartnerHub'
$credentialPath = Join-Path $profileDirectory 'hushman-db.xml'

function Invoke-LocalDatabase([string] $Sql) {
    $Sql | & $mysql @connection -u root --skip-password --batch --skip-column-names $database
    if ($LASTEXITCODE -ne 0) {
        throw 'Could not configure the XAMPP PartnerHub database on port 3307.'
    }
}

if (Test-Path -LiteralPath $credentialPath) {
    $credential = Import-Clixml -LiteralPath $credentialPath
} else {
    $user = 'ph_hushman_' + [Guid]::NewGuid().ToString('N').Substring(0, 12)
    $password = [Guid]::NewGuid().ToString('N') + [Guid]::NewGuid().ToString('N')
    $draftTable = Invoke-LocalDatabase "SHOW TABLES LIKE 'telegram_drafts';"
    if ($draftTable -ne 'telegram_drafts') {
        throw 'Import sql/telegram.sql into the partnerhub database first.'
    }

    Invoke-LocalDatabase @"
CREATE TABLE IF NOT EXISTS posting_lock (id INT PRIMARY KEY) ENGINE=InnoDB;
INSERT IGNORE INTO posting_lock (id) VALUES (1);
CREATE VIEW IF NOT EXISTS v_account_movements AS
SELECT account_id, txn_date,
       CASE WHEN type IN ('income','capital') THEN amount ELSE -amount END AS movement
FROM transactions WHERE status='active'
UNION ALL
SELECT to_account_id, txn_date, amount
FROM transactions WHERE status='active' AND type='transfer';
CREATE USER '$user'@'localhost' IDENTIFIED BY '$password';
GRANT SELECT ON partnerhub.users TO '$user'@'localhost';
GRANT SELECT ON partnerhub.financial_accounts TO '$user'@'localhost';
GRANT SELECT ON partnerhub.v_account_movements TO '$user'@'localhost';
GRANT SELECT, UPDATE (id) ON partnerhub.posting_lock TO '$user'@'localhost';
GRANT SELECT, INSERT, UPDATE (status, transaction_id, approved_by, reply_message_id)
ON partnerhub.telegram_drafts TO '$user'@'localhost';
GRANT INSERT ON partnerhub.transactions TO '$user'@'localhost';
GRANT INSERT ON partnerhub.audit_logs TO '$user'@'localhost';
"@
    if ((Invoke-LocalDatabase "SHOW TABLES LIKE 'categories';") -eq 'categories') {
        Invoke-LocalDatabase "GRANT SELECT ON partnerhub.categories TO '$user'@'localhost';"
    }
    if ((Invoke-LocalDatabase "SHOW TABLES LIKE 'monthly_closings';") -eq 'monthly_closings') {
        Invoke-LocalDatabase "GRANT SELECT ON partnerhub.monthly_closings TO '$user'@'localhost';"
    }
    $credential = [PSCredential]::new($user, (ConvertTo-SecureString $password -AsPlainText -Force))
    New-Item -ItemType Directory -Path $profileDirectory -Force | Out-Null
    $credential | Export-Clixml -LiteralPath $credentialPath
}

$env:PH_DB_HOST = '127.0.0.1'
$env:PH_DB_PORT = '3307'
$env:PH_DB_NAME = $database
$env:PH_DB_USER = $credential.UserName
$env:PH_DB_PASSWORD = $credential.GetNetworkCredential().Password
$config = Join-Path $PSScriptRoot '../config/db.php'
if (-not (Test-Path -LiteralPath $config)) {
    Copy-Item -LiteralPath (Join-Path $PSScriptRoot '../config/db.example.php') -Destination $config
}
if (-not $SetupOnly) {
    & $php (Join-Path $PSScriptRoot 'telegram-worker.php')
    exit $LASTEXITCODE
}
