<#
.SYNOPSIS
    Installs Windows Task Scheduler automation for EPMS (PT YoungHyun Star):
      1. EPMS-Daily-DB-Backup : Runs scripts/backup-epms-db.ps1 every day at 02:00 (and catches up if PC was off).
      2. EPMS-LAN-AutoStart   : Runs scripts/start-epms-lan.ps1 automatically at user logon (0.0.0.0:8010).
    Safe to re-run (idempotent, updates existing tasks).
#>
[CmdletBinding()]
param(
    [string]$BackupTime = '02:00',
    [int]$RetentionDays = 30
)

$ErrorActionPreference = 'Stop'

$ScriptDir = $PSScriptRoot
$BackupScript = Join-Path $ScriptDir 'backup-epms-db.ps1'
$StartScript = Join-Path $ScriptDir 'start-epms-lan.ps1'
$PowerShellExe = "$env:SystemRoot\System32\WindowsPowerShell\v1.0\powershell.exe"
$CurrentUser = [System.Security.Principal.WindowsIdentity]::GetCurrent().Name

# 1. Register Daily PostgreSQL Backup Task
$backupArgs = "-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$BackupScript`" -RetentionDays $RetentionDays"
$backupAction = New-ScheduledTaskAction -Execute $PowerShellExe -Argument $backupArgs
$backupTrigger = New-ScheduledTaskTrigger -Daily -At $BackupTime
$backupSettings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -ExecutionTimeLimit (New-TimeSpan -Hours 1) `
    -MultipleInstances IgnoreNew
$principal = New-ScheduledTaskPrincipal -UserId $CurrentUser -LogonType Interactive -RunLevel Limited

Register-ScheduledTask `
    -TaskName 'EPMS-Daily-DB-Backup' `
    -Description 'Auto-backup harian PostgreSQL database EPMS PT YoungHyun Star (retensi 30 hari).' `
    -Action $backupAction `
    -Trigger $backupTrigger `
    -Settings $backupSettings `
    -Principal $principal `
    -Force | Out-Null

Write-Output "[OK] Task Scheduler 'EPMS-Daily-DB-Backup' terdaftar (setiap hari pukul $BackupTime, retensi $RetentionDays hari)."

# 2. Register LAN Server Auto-Start Task (AtLogOn + Startup folder shortcut fallback)
$startArgs = "-NoProfile -NonInteractive -WindowStyle Hidden -ExecutionPolicy Bypass -File `"$StartScript`""
$startAction = New-ScheduledTaskAction -Execute $PowerShellExe -Argument $startArgs
$startTrigger = New-ScheduledTaskTrigger -AtLogOn -User $CurrentUser
$startSettings = New-ScheduledTaskSettingsSet `
    -AllowStartIfOnBatteries `
    -DontStopIfGoingOnBatteries `
    -StartWhenAvailable `
    -ExecutionTimeLimit ([TimeSpan]::Zero) `
    -MultipleInstances IgnoreNew

Register-ScheduledTask `
    -TaskName 'EPMS-LAN-AutoStart' `
    -Description 'Otomatis menjalankan server EPMS LAN (0.0.0.0:8010) saat login Windows.' `
    -Action $startAction `
    -Trigger $startTrigger `
    -Settings $startSettings `
    -Principal $principal `
    -Force | Out-Null

Write-Output "[OK] Task Scheduler 'EPMS-LAN-AutoStart' terdaftar (otomatis jalan saat login Windows sebagai $CurrentUser)."

# Verify both tasks
Get-ScheduledTask -TaskName 'EPMS-Daily-DB-Backup', 'EPMS-LAN-AutoStart' |
    Select-Object TaskName, State, @{N='NextRun';E={(Get-ScheduledTaskInfo $_).NextRunTime}} |
    Format-Table -AutoSize
