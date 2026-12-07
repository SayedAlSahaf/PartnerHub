param([switch] $Run)

$ErrorActionPreference = 'Stop'
$profileDirectory = Join-Path $env:LOCALAPPDATA 'PartnerHub'
$settingsPath = Join-Path $profileDirectory 'hushman-worker.xml'
$logPath = Join-Path $profileDirectory 'hushman-worker.log'
$powerShell = Join-Path $env:SystemRoot 'System32/WindowsPowerShell/v1.0/powershell.exe'
$starter = Join-Path $PSScriptRoot 'start-hushman.ps1'

if ($Run) {
    $settings = Import-Clixml -LiteralPath $settingsPath
    $env:PH_TELEGRAM_TOKEN = [PSCredential]::new('telegram', $settings.Token).GetNetworkCredential().Password
    $env:PH_TELEGRAM_USERNAME = $settings.Username
    $env:PH_TELEGRAM_CHAT_ID = $settings.ChatId
    $env:PH_TELEGRAM_APPROVERS = $settings.Approvers
    $env:PH_TELEGRAM_SUBMITTERS = $settings.Submitters
    while ($true) {
        if ((Test-Path -LiteralPath $logPath) -and (Get-Item -LiteralPath $logPath).Length -gt 2MB) {
            Move-Item -LiteralPath $logPath -Destination "$logPath.previous" -Force
        }
        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Starting HushMan."
        $process = Start-Process -FilePath $powerShell -ArgumentList "-NoProfile -ExecutionPolicy Bypass -File `"$starter`"" -WindowStyle Hidden -PassThru -RedirectStandardOutput "$logPath.stdout" -RedirectStandardError "$logPath.stderr"
        $process.WaitForExit()
        foreach ($output in @("$logPath.stdout", "$logPath.stderr")) {
            Get-Content -LiteralPath $output | Add-Content -LiteralPath $logPath
        }
        Add-Content -LiteralPath $logPath -Value "[$(Get-Date -Format s)] Worker exited ($($process.ExitCode)). Retrying in 15 seconds."
        Start-Sleep -Seconds 15
    }
}

function Read-Setting([string] $Value, [string] $Prompt) {
    if ([string]::IsNullOrWhiteSpace($Value)) {
        return (Read-Host $Prompt).Trim()
    }
    return $Value.Trim()
}

$previous = if (Test-Path -LiteralPath $settingsPath) { Import-Clixml -LiteralPath $settingsPath }
$token = if ($env:PH_TELEGRAM_TOKEN) {
    ConvertTo-SecureString $env:PH_TELEGRAM_TOKEN -AsPlainText -Force
} elseif ($previous) {
    $previous.Token
} else {
    Read-Host 'Enter your current HushMan bot token' -AsSecureString
}
if ([PSCredential]::new('telegram', $token).GetNetworkCredential().Password.Trim() -notmatch '^\d+:[A-Za-z0-9_-]+$') {
    throw 'The Telegram token format is invalid.'
}
$chat = if ($env:PH_TELEGRAM_CHAT_ID) { $env:PH_TELEGRAM_CHAT_ID } else { $previous.ChatId }
$chat = Read-Setting $chat 'Telegram Chat ID (negative number)'
if ($chat -notmatch '^-[1-9]\d*$') {
    throw 'Enter the negative Telegram group Chat ID.'
}
$approvers = if ($env:PH_TELEGRAM_APPROVERS) { $env:PH_TELEGRAM_APPROVERS } else { $previous.Approvers }
if ([string]::IsNullOrWhiteSpace($approvers)) {
    $senderId = Read-Setting '' 'Your Telegram Sender ID'
    if ($senderId -notmatch '^[1-9]\d*$') {
        throw 'Enter your numeric Telegram Sender ID.'
    }
    $approvers = "{`"$senderId`":1}"
}
$approverMap = ConvertFrom-Json $approvers
if (!$approverMap -or @($approverMap.PSObject.Properties | Where-Object { $_.Name -match '^[1-9]\d*$' -and $_.Value -is [ValueType] -and $_.Value -ge 1 }).Count -eq 0) {
    throw 'Set a valid mapping from Telegram Sender ID to PartnerHub user ID.'
}

New-Item -ItemType Directory -Path $profileDirectory -Force | Out-Null
@{
    Token = $token
    ChatId = $chat
    Username = 'hushmabot'
    Approvers = $approvers
    Submitters = if ($env:PH_TELEGRAM_SUBMITTERS) { $env:PH_TELEGRAM_SUBMITTERS } else { $previous.Submitters }
} | Export-Clixml -LiteralPath $settingsPath

$user = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name
$taskName = 'PartnerHub HushMan Telegram'
$action = New-ScheduledTaskAction -Execute $powerShell -Argument "-NoProfile -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$PSCommandPath`" -Run"
$trigger = New-ScheduledTaskTrigger -AtLogOn -User $user
$principal = New-ScheduledTaskPrincipal -UserId $user -LogonType Interactive -RunLevel Limited
$settings = New-ScheduledTaskSettingsSet -ExecutionTimeLimit ([TimeSpan]::Zero) -MultipleInstances IgnoreNew -AllowStartIfOnBatteries -DontStopIfGoingOnBatteries -StartWhenAvailable
Register-ScheduledTask -TaskName $taskName -Action $action -Trigger $trigger -Principal $principal -Settings $settings -Force | Out-Null
Start-ScheduledTask -TaskName $taskName
Write-Host 'HushMan is scheduled to start when you sign in. You can close VS Code.'
Write-Host "Worker output: $logPath.stdout"
Write-Host "Worker errors: $logPath.stderr"
Write-Host 'PartnerHub: http://localhost/PartnerHub/public/login.php'
