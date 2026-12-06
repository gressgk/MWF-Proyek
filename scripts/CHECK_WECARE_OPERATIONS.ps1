$ErrorActionPreference = "Stop"
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$paths = @(
  'app/Services/MonitoringDonationQuery.php',
  'app/Http/Controllers/Admin/MonitoringExportController.php',
  'app/Http/Controllers/Admin/MonitoringDonasiController.php',
  'tests/Feature/MonitoringOperationsTest.php',
  'tests/Feature/DashboardMetricsRegressionTest.php',
  'tests/Feature/ChatUnreadAccessRegressionTest.php'
)
foreach ($path in $paths) {
  if (-not (Test-Path $path)) { throw "File missing: $path" }
  Write-Host "Lint $path"
  & php -l $path
  if ($LASTEXITCODE -ne 0) { throw "PHP syntax failed: $path" }
}

& php artisan route:list --path=monitoring-donasi
if ($LASTEXITCODE -ne 0) { throw 'Laravel route list failed' }

& git diff --check
if ($LASTEXITCODE -ne 0) { throw 'Git whitespace check failed' }

& git status --short
Write-Host 'Static checks finished. This does not prove runtime tests passed.'
