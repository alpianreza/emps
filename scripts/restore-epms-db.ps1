<#
.SYNOPSIS
    Safe restore helper for EPMS PostgreSQL custom-format (.dump) backups.
    Requires explicit -ConfirmRestore to prevent accidental overwrite.
#>
[CmdletBinding()]
param(
    [Parameter(Mandatory = $true)]
    [string]$DumpFile,
    [switch]$ConfirmRestore
)

$ErrorActionPreference = 'Stop'

if (-not (Test-Path $DumpFile)) {
    throw "File backup tidak ditemukan: $DumpFile"
}
if (-not $ConfirmRestore) {
    Write-Host "DRY-RUN: Tambahkan flag -ConfirmRestore untuk menimpa database live dengan '$DumpFile'." -ForegroundColor Yellow
    exit 0
}

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvFile = Join-Path $RepoRoot 'rust\app\.env'

$envMap = @{}
foreach ($raw in Get-Content -Path $EnvFile -Encoding UTF8) {
    $line = $raw.Trim()
    if ([string]::IsNullOrWhiteSpace($line) -or $line.StartsWith('#')) { continue }
    $idx = $line.IndexOf('=')
    if ($idx -le 0) { continue }
    $k = $line.Substring(0, $idx).Trim()
    $v = $line.Substring($idx + 1).Trim().Trim('"').Trim("'")
    $envMap[$k] = $v
}

$dbHost = '127.0.0.1'; $dbPort = '5432'; $dbName = 'epms'; $dbUser = 'postgres'; $dbPass = ''
if ($envMap['DATABASE_URL']) {
    $uri = [System.Uri]$envMap['DATABASE_URL']
    if ($uri.Host) { $dbHost = $uri.Host }
    if ($uri.Port -gt 0) { $dbPort = [string]$uri.Port }
    if ($uri.AbsolutePath.TrimStart('/')) { $dbName = $uri.AbsolutePath.TrimStart('/') }
    if ($uri.UserInfo) {
        $parts = $uri.UserInfo.Split(':', 2)
        $dbUser = [System.Uri]::UnescapeDataString($parts[0])
        if ($parts.Length -gt 1) { $dbPass = [System.Uri]::UnescapeDataString($parts[1]) }
    }
}

$cmd = Get-Command 'pg_restore.exe' -ErrorAction SilentlyContinue
$pgRestore = if ($cmd) { $cmd.Source } else {
    (Get-ChildItem 'C:\Program Files\PostgreSQL\*\bin\pg_restore.exe' -ErrorAction SilentlyContinue | Sort-Object FullName -Descending | Select-Object -First 1).FullName
}
if (-not $pgRestore) { throw 'pg_restore.exe tidak ditemukan.' }

# Verify SHA-256 if companion checksum exists
$shaFile = "$DumpFile.sha256"
if (Test-Path $shaFile) {
    $expected = ((Get-Content $shaFile -Raw).Trim() -split '\s+')[0].ToLowerInvariant()
    $actual = (Get-FileHash -Path $DumpFile -Algorithm SHA256).Hash.ToLowerInvariant()
    if ($expected -ne $actual) {
        throw "Checksum SHA-256 tidak cocok! Expected=$expected Actual=$actual"
    }
    Write-Output "Checksum SHA-256 terverifikasi ($actual)."
}

$prevPass = $env:PGPASSWORD
try {
    $env:PGPASSWORD = $dbPass
    Write-Output "Merestore '$DumpFile' ke database '$dbName' (${dbHost}:${dbPort})..."
    & $pgRestore -h $dbHost -p $dbPort -U $dbUser -d $dbName --clean --if-exists --no-owner --no-privileges $DumpFile
    if ($LASTEXITCODE -ne 0) { throw "pg_restore gagal (exit $LASTEXITCODE)." }
    Write-Output "Restore berhasil selesai."
} finally {
    $env:PGPASSWORD = $prevPass
}
