$ErrorActionPreference = 'Stop'
$appDir = Join-Path $PSScriptRoot 'app'
$exe = Join-Path $appDir 'target\release\epms-rust.exe'
if (-not (Test-Path $exe)) {
    throw "Release binary tidak ditemukan di $exe. Jalankan cargo build --release terlebih dahulu."
}
Set-Location $appDir
& $exe serve --host 0.0.0.0 --port 8000
