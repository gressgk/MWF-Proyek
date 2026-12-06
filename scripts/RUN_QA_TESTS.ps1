$ErrorActionPreference = 'Stop'
$root = Split-Path -Parent $PSScriptRoot
Set-Location $root

$xml = Get-Content '.\phpunit.xml' -Raw
if ($xml -notmatch 'name="DB_DATABASE"\s+value="wecare_testing"\s+force="true"') {
  throw 'STOP: phpunit.xml must explicitly force DB_DATABASE=wecare_testing.'
}
if ($xml -notmatch 'name="DB_CONNECTION"\s+value="mysql"\s+force="true"') {
  throw 'STOP: phpunit.xml must explicitly force MySQL for tests.'
}

Write-Host 'SAFETY: Tests must use the separate wecare_testing database with an imported schema.'
$tests = @(
  'tests/Feature/MonitoringOperationsTest.php',
  'tests/Feature/DashboardMetricsRegressionTest.php',
  'tests/Feature/ChatUnreadAccessRegressionTest.php',
  'tests/Feature/ChatJeffersonTest.php',
  'tests/Feature/ApprovalNotificationJeffersonTest.php'
)
foreach ($path in $tests) {
  if (-not (Test-Path $path)) { throw "Missing test: $path" }
}
& php artisan test @tests
if ($LASTEXITCODE -ne 0) {
  throw 'QA suite failed or test DB is not prepared; read the output and DO NOT mark tests PASS.'
}
Write-Host 'QA suite completed successfully.'
