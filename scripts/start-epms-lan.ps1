<#
.SYNOPSIS
    Idempotent launcher for EPMS Rust release server on LAN (0.0.0.0:8010).
    Safe to run at Windows logon/startup or manually: skips launch if port 8010 is already served by epms-rust.
#>
[CmdletBinding()]
param(
    [string]$BindHost = '0.0.0.0',
    [int]$Port = 8010
)

$ErrorActionPreference = 'Stop'

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$AppDir = Join-Path $RepoRoot 'rust\app'
$ExePath = Join-Path $AppDir 'target\release\epms-rust.exe'
$LogDir = Join-Path $AppDir 'storage\logs'
New-Item -ItemType Directory -Path $LogDir -Force | Out-Null
$StdOutLog = Join-Path $LogDir 'epms-lan.log'
$StdErrLog = Join-Path $LogDir 'epms-lan.err.log'

if (-not (Test-Path $ExePath)) {
    throw "Binary release tidak ditemukan: $ExePath. Jalankan 'cargo build --release' di rust\app terlebih dahulu."
}

# Check if already listening on target port
$existing = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
if ($existing) {
    $ownerPid = $existing[0].OwningProcess
    $proc = Get-Process -Id $ownerPid -ErrorAction SilentlyContinue
    Write-Output "EPMS server sudah berjalan di port $Port (PID $ownerPid - $($proc.ProcessName))."
    exit 0
}

# Rotate oversized logs (> 10 MB)
foreach ($lf in @($StdOutLog, $StdErrLog)) {
    if ((Test-Path $lf) -and ((Get-Item $lf).Length -gt 10MB)) {
        Move-Item -Path $lf -Destination ("$lf.old") -Force -ErrorAction SilentlyContinue
    }
}

$started = Start-Process -FilePath $ExePath `
    -ArgumentList @('serve', '--host', $BindHost, '--port', [string]$Port) `
    -WorkingDirectory $AppDir `
    -WindowStyle Hidden `
    -RedirectStandardOutput $StdOutLog `
    -RedirectStandardError $StdErrLog `
    -PassThru

Start-Sleep -Seconds 2
$check = Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue
if ($check) {
    Write-Output "EPMS server berhasil dijalankan pada ${BindHost}:${Port} (PID $($started.Id))."
    exit 0
} else {
    Write-Error "Server dimulai (PID $($started.Id)) namun port $Port belum merespons. Periksa $StdErrLog."
    exit 1
}
