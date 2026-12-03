param(
    [ValidateRange(1024, 65535)][int]$Port = 8810,
    [Parameter(Mandatory)][ValidatePattern('^[a-f0-9]{40}$')][string]$ExpectedCommit,
    [switch]$SkipRecoveryPoint
)

$ErrorActionPreference = 'Stop'
$repositoryRoot = Split-Path -Parent (Split-Path -Parent $PSScriptRoot)
. (Join-Path $PSScriptRoot 'II-Production.Common.ps1')
$context = Get-IIProductionContext -RepositoryRoot $repositoryRoot -Port $Port
Set-IIProductionEnvironment -Context $context
. (Join-Path $PSScriptRoot 'II-Deployment.Transaction.ps1')
$mutex = Enter-IIRuntimeLock -Context $context
try {

$dirty = @(& git -C $context.RepositoryRoot status --porcelain)
if ($LASTEXITCODE -ne 0 -or $dirty.Count -gt 0) { throw 'Canonical worktree must be clean before production deployment.' }
$currentCommit = (& git -C $context.RepositoryRoot rev-parse HEAD).Trim()
if ($LASTEXITCODE -ne 0 -or $currentCommit -ne $ExpectedCommit) { throw "Deployment commit mismatch: expected $ExpectedCommit, found $currentCommit" }

Assert-IIStartupAllowed -RuntimeRoot $context.RuntimeRoot
if ($SkipRecoveryPoint) { throw 'Protected deployment requires a recovery point.' }
if (-not (Test-Path -LiteralPath $context.EnvironmentPath -PathType Leaf) -or -not (Test-Path -LiteralPath $context.DatabasePath -PathType Leaf) -or (Get-Item -LiteralPath $context.DatabasePath).Length -le 0) { throw 'Existing production environment and database required.' }
$protection = Get-MpComputerStatus -ErrorAction Stop
if (-not ($protection.AntivirusEnabled -and $protection.RealTimeProtectionEnabled -and $protection.BehaviorMonitorEnabled)) { throw 'Active malware protection required.' }
if (-not (Test-IICaBundle -Context $context)) { throw 'Existing verified CA bundle required.' }
$environmentHash = (Get-FileHash -LiteralPath $context.EnvironmentPath -Algorithm SHA256).Hash
if ((Get-IIDotEnvValue -Path $context.EnvironmentPath -Name 'DB_DATABASE') -ne $context.DatabasePath.Replace('\', '/')) { throw 'Canonical database configuration required.' }
$originalAppKey = Get-IIDotEnvValue -Path $context.EnvironmentPath -Name 'APP_KEY'
if ([string]::IsNullOrWhiteSpace($originalAppKey)) { throw 'Production APP_KEY is missing; refusing deployment.' }
$token = [Guid]::NewGuid().ToString('N')
$staged = Join-Path $context.RuntimeRoot "vendor-stage-$token"
$previous = Join-Path $context.RuntimeRoot "vendor-previous-$token"
Push-Location $context.AppRoot
try {
    & php (Join-Path $context.RepositoryRoot 'tools\security\check-composer-lock.php')
    if ($LASTEXITCODE -ne 0) { throw 'Dependency lock inspection failed.' }
    & composer --no-plugins --no-scripts validate --no-check-publish
    if ($LASTEXITCODE -ne 0) { throw 'Composer manifest validation failed.' }
    & composer --no-plugins --no-scripts audit --locked --format=json
    if ($LASTEXITCODE -ne 0) { throw 'Dependency security audit failed.' }
    $env:COMPOSER_VENDOR_DIR = $staged
    try {
        & composer --no-plugins --no-scripts install --no-dev --no-interaction --prefer-dist --classmap-authoritative
        if ($LASTEXITCODE -ne 0) { throw 'Dependency staging failed; production vendor unchanged.' }
        if (-not (Test-Path -LiteralPath (Join-Path $staged 'autoload.php') -PathType Leaf)) { throw 'Staged autoload missing.' }
        & composer --no-plugins --no-scripts check-platform-reqs --no-dev
        if ($LASTEXITCODE -ne 0) { throw 'Staged platform requirements failed.' }
    } finally { $env:COMPOSER_VENDOR_DIR = $context.VendorRoot }
} finally { Pop-Location }
Write-Host 'II_DEPLOY_SECURITY_PREFLIGHT=PASS'
New-IIDeploymentHold -RuntimeRoot $context.RuntimeRoot -Token $token -Commit $currentCommit
& (Join-Path $context.RepositoryRoot 'stop-ii.ps1') -Port $Port
if ((Get-IIRuntimeStatus -Context $context).state -ne 'STOPPED') { throw 'Runtime did not stop.' }
& (Join-Path $PSScriptRoot 'New-IIRecoveryPoint.ps1') -RepositoryRoot $context.RepositoryRoot -Label ('PROTECTED_'+$token)
if ($LASTEXITCODE -ne 0) { throw 'Production recovery point failed.' }
Write-Host "II_PREVIOUS_VENDOR=$previous"
Write-Host "II_STAGED_VENDOR=$staged"
Invoke-IIVendorCutover -Live $context.VendorRoot -Staged $staged -Previous $previous -Quiesce {
    & (Join-Path $context.RepositoryRoot 'stop-ii.ps1') -Port $Port
} -Validate {
Push-Location $context.AppRoot
try {
    foreach ($cacheFile in @('services.php', 'packages.php', 'config.php', 'routes.php', 'events.php')) {
        $cachePath = Join-Path $context.BootstrapCacheRoot $cacheFile
        if (Test-Path -LiteralPath $cachePath) { Remove-Item -LiteralPath $cachePath -Force }
    }
    & composer --no-plugins --no-scripts dump-autoload --no-dev --no-interaction --classmap-authoritative --no-scripts
    if ($LASTEXITCODE -ne 0) { throw 'Production autoload refresh failed.' }
    & php artisan package:discover --ansi
    if ($LASTEXITCODE -ne 0) { throw 'Laravel package discovery failed.' }
    & php artisan optimize:clear --except=cache
    if ($LASTEXITCODE -ne 0) { throw 'Laravel bootstrap cache reset failed.' }
    Write-Host 'II_APPLICATION_CACHE_PRESERVED=PASS'
    & php artisan migrate --force
    if ($LASTEXITCODE -ne 0) { throw 'Laravel migration failed.' }
    foreach ($command in @('config:cache', 'event:cache', 'route:cache', 'view:cache')) {
        & php artisan $command
        if ($LASTEXITCODE -ne 0) { throw "Laravel $command failed." }
    }
} finally { Pop-Location }

if ((Get-FileHash -LiteralPath $context.EnvironmentPath -Algorithm SHA256).Hash -ne $environmentHash) { throw 'Production environment changed unexpectedly.' }
if ((Get-IIDotEnvValue -Path $context.EnvironmentPath -Name 'APP_KEY') -ne $originalAppKey) { throw 'APP_KEY verification failed after deployment.' }
if ((Get-IIDotEnvValue -Path $context.EnvironmentPath -Name 'DB_DATABASE') -ne $context.DatabasePath.Replace('\', '/')) { throw 'Canonical production database path verification failed.' }

& (Join-Path $context.RepositoryRoot 'start-ii.ps1') -Port $Port -SkipMigrate -DeploymentToken $token

$status = Get-IIRuntimeStatus -Context $context
if ($status.state -ne 'HEALTHY') { throw 'Protected deployment runtime health failed.' }
}
Complete-IIDeploymentHold -RuntimeRoot $context.RuntimeRoot -Token $token -Commit $currentCommit
Write-Host 'II_PROTECTED_DEPLOYMENT=PASS'
Write-Host "II_DEPLOYED_COMMIT=$currentCommit"

} finally { Exit-IIRuntimeLock -Mutex $mutex }
