<#
  Creates the root .env from .env.example and fills two local secrets with
  fresh random values:
    APP_KEY      - Laravel's encryption key
    DB_PASSWORD  - password for the local PostgreSQL container

  Safety: if .env already exists, the script stops and changes nothing.
  Run from anywhere:  powershell -ExecutionPolicy Bypass -File scripts\setup-env.ps1
#>
$ErrorActionPreference = 'Stop'
$root    = Split-Path -Parent $PSScriptRoot
$example = Join-Path $root '.env.example'
$target  = Join-Path $root '.env'

if (Test-Path $target) {
    Write-Host ".env already exists - nothing changed. Delete it yourself first if you really want a fresh one." -ForegroundColor Yellow
    exit 1
}
if (-not (Test-Path $example)) {
    Write-Host ".env.example not found next to the scripts folder." -ForegroundColor Red
    exit 1
}

function New-RandomBytes([int]$count) {
    $bytes = New-Object byte[] $count
    $rng = [System.Security.Cryptography.RandomNumberGenerator]::Create()
    $rng.GetBytes($bytes)
    $rng.Dispose()
    return $bytes
}

$appKey     = 'base64:' + [Convert]::ToBase64String((New-RandomBytes 32))
$dbPassword = -join ((New-RandomBytes 24) | ForEach-Object { $_.ToString('x2') })

$content = Get-Content -Raw -Path $example
$content = $content -replace '(?m)^APP_KEY=.*$', "APP_KEY=$appKey"
$content = $content -replace '(?m)^DB_PASSWORD=.*$', "DB_PASSWORD=$dbPassword"

# Write UTF-8 without BOM and with LF line endings (Docker reads it on Linux).
$content = $content -replace "`r`n", "`n"
[System.IO.File]::WriteAllText($target, $content, (New-Object System.Text.UTF8Encoding $false))

Write-Host "Created .env with a new APP_KEY and DB_PASSWORD." -ForegroundColor Green
Write-Host "Values were not printed. Pusher and DeepSeek keys stay empty until you add them (README, 'Keys')."
