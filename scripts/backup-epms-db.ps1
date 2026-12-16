<#
.SYNOPSIS
    Automated PostgreSQL backup for EPMS (PT YoungHyun Star).
    Reads DB credentials dynamically from rust/app/.env (never hardcoded),
    writes compressed custom-format (.dump) + SHA-256 checksum into backups/postgres/,
    and prunes backups older than RetentionDays while always keeping at least MinKeep newest dumps.
#>
[CmdletBinding()]
param(
    [int]$RetentionDays = 30,
    [int]$MinKeep = 5,
    [string]$BackupRoot = ''
)

$ErrorActionPreference = 'Stop'

$RepoRoot = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$EnvFile = Join-Path $RepoRoot 'rust\app\.env'
if ([string]::IsNullOrWhiteSpace($BackupRoot)) {
    $BackupRoot = Join-Path $RepoRoot 'backups\postgres'
}
New-Item -ItemType Directory -Path $BackupRoot -Force | Out-Null
$LogFile = Join-Path $BackupRoot 'backup.log'

function Write-Log {
    param([string]$Message, [string]$Level = 'INFO')
    $ts = (Get-Date).ToString('yyyy-MM-dd HH:mm:ss')
    $line = "[$ts] [$Level] $Message"
    Add-Content -Path $LogFile -Value $line -Encoding UTF8
    Write-Output $line
}

function Read-DotEnv {
    param([string]$Path)
    $map = @{}
    if (-not (Test-Path $Path)) { return $map }
    foreach ($raw in Get-Content -Path $Path -Encoding UTF8) {
        $line = $raw.Trim()
        if ([string]::IsNullOrWhiteSpace($line) -or $line.StartsWith('#')) { continue }
        $idx = $line.IndexOf('=')
        if ($idx -le 0) { continue }
        $k = $line.Substring(0, $idx).Trim()
        $v = $line.Substring($idx + 1).Trim()
        if (($v.StartsWith('"') -and $v.EndsWith('"')) -or ($v.StartsWith("'") -and $v.EndsWith("'"))) {
            $v = $v.Substring(1, $v.Length - 2)
        }
        $map[$k] = $v
    }
    return $map
}

function Find-PgDump {
    $cmd = Get-Command 'pg_dump.exe' -ErrorAction SilentlyContinue
    if ($cmd) { return $cmd.Source }
    $candidates = Get-ChildItem 'C:\Program Files\PostgreSQL\*\bin\pg_dump.exe' -ErrorAction SilentlyContinue |
        Sort-Object FullName -Descending
    if ($candidates) { return $candidates[0].FullName }
    throw 'pg_dump.exe tidak ditemukan di PATH maupun C:\Program Files\PostgreSQL\*\bin.'
}

try {
    $envMap = Read-DotEnv -Path $EnvFile

    $dbHost = '127.0.0.1'
    $dbPort = '5432'
    $dbName = 'epms'
    $dbUser = 'postgres'
    $dbPass = ''

    if ($envMap.ContainsKey('DATABASE_URL') -and -not [string]::IsNullOrWhiteSpace($envMap['DATABASE_URL'])) {
        $uri = [System.Uri]$envMap['DATABASE_URL']
        if ($uri.Host) { $dbHost = $uri.Host }
        if ($uri.Port -gt 0) { $dbPort = [string]$uri.Port }
        $pathName = $uri.AbsolutePath.TrimStart('/')
        if ($pathName) { $dbName = $pathName }
        if ($uri.UserInfo) {
            $parts = $uri.UserInfo.Split(':', 2)
            $dbUser = [System.Uri]::UnescapeDataString($parts[0])
            if ($parts.Length -gt 1) { $dbPass = [System.Uri]::UnescapeDataString($parts[1]) }
        }
    } else {
        if ($envMap['DB_HOST']) { $dbHost = $envMap['DB_HOST'] }
        if ($envMap['DB_PORT']) { $dbPort = $envMap['DB_PORT'] }
        if ($envMap['DB_DATABASE']) { $dbName = $envMap['DB_DATABASE'] }
        if ($envMap['DB_USERNAME']) { $dbUser = $envMap['DB_USERNAME'] }
        if ($envMap['DB_PASSWORD']) { $dbPass = $envMap['DB_PASSWORD'] }
    }

    $pgDump = Find-PgDump
    $stamp = (Get-Date).ToString('yyyyMMdd_HHmmss')
    $dumpPath = Join-Path $BackupRoot ("${dbName}_${stamp}.dump")
    $shaPath = "${dumpPath}.sha256"

    Write-Log "Memulai backup PostgreSQL '$dbName' (${dbHost}:${dbPort}) -> $dumpPath"

    $prevPass = $env:PGPASSWORD
    try {
        $env:PGPASSWORD = $dbPass
        $errFile = Join-Path $BackupRoot ("${dbName}_${stamp}.stderr.tmp")
        $proc = Start-Process -FilePath $pgDump `
            -ArgumentList @('-h', $dbHost, '-p', $dbPort, '-U', $dbUser, '-d', $dbName, '-Fc', '--no-owner', '--no-privileges', '-f', $dumpPath) `
            -NoNewWindow -Wait -PassThru -RedirectStandardError $errFile

        $errText = ''
        if (Test-Path $errFile) {
            $errText = (Get-Content -Path $errFile -Raw -ErrorAction SilentlyContinue)
            Remove-Item -Path $errFile -Force -ErrorAction SilentlyContinue
        }

        if ($proc.ExitCode -ne 0) {
            if (Test-Path $dumpPath) { Remove-Item -Path $dumpPath -Force -ErrorAction SilentlyContinue }
            throw "pg_dump gagal (exit $($proc.ExitCode)): $errText"
        }
    } finally {
        $env:PGPASSWORD = $prevPass
    }

    if (-not (Test-Path $dumpPath) -or (Get-Item $dumpPath).Length -le 0) {
        throw "File dump kosong atau tidak terbuat: $dumpPath"
    }

    $fileInfo = Get-Item $dumpPath
    $hash = (Get-FileHash -Path $dumpPath -Algorithm SHA256).Hash.ToLowerInvariant()
    Set-Content -Path $shaPath -Value "$hash  $($fileInfo.Name)" -Encoding ASCII

    $sizeMb = [math]::Round($fileInfo.Length / 1MB, 2)
    Write-Log "Backup selesai: $($fileInfo.Name) ($sizeMb MB, SHA256=$hash)"

    # Rotate old backups while preserving at least $MinKeep newest dumps
    $allDumps = Get-ChildItem -Path $BackupRoot -Filter "${dbName}_*.dump" -File |
        Sort-Object LastWriteTime -Descending
    $cutoff = (Get-Date).AddDays(-$RetentionDays)
    $pruned = 0
    for ($i = $MinKeep; $i -lt $allDumps.Count; $i++) {
        if ($allDumps[$i].LastWriteTime -lt $cutoff) {
            Remove-Item -Path $allDumps[$i].FullName -Force -ErrorAction SilentlyContinue
            Remove-Item -Path ("$($allDumps[$i].FullName).sha256") -Force -ErrorAction SilentlyContinue
            $pruned++
        }
    }
    if ($pruned -gt 0) {
        Write-Log "Rotasi retensi ($RetentionDays hari): $pruned backup lama dihapus."
    }
} catch {
    Write-Log "ERROR: $($_.Exception.Message)" 'ERROR'
    exit 1
}
