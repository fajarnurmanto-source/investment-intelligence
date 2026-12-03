$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'II-Deployment.Transaction.ps1')
foreach ($name in @('Deploy-IIProduction.ps1','II-Deployment.Transaction.ps1','Test-IIProtectedDeployment.ps1','../../start-ii.ps1')) {
    $tokens=$null; $errors=$null
    [void][System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot $name),[ref]$tokens,[ref]$errors)
    if ($errors.Count -ne 0) { throw ($errors | Out-String) }
}
function Assert-True([bool]$Condition,[string]$Label) {
    if (-not $Condition) { throw "ASSERT_FAILED=$Label" }
    Write-Host "ASSERT_PASS=$Label"
}
$deploymentSource=Get-Content -LiteralPath (Join-Path $PSScriptRoot 'Deploy-IIProduction.ps1') -Raw
Assert-True ($deploymentSource -match '(?m)^\s*& php artisan optimize:clear --except=cache\s*$') 'deployment clears bootstrap caches without deleting application quota ledger'
Assert-True ($deploymentSource -notmatch '(?m)^\s*& php artisan (?:cache:clear|optimize:clear)\s*$') 'deployment never flushes application cache'
$root=Join-Path ([IO.Path]::GetTempPath()) ('ii-cutover-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $root | Out-Null
try {
    $live=Join-Path $root 'vendor'
    $stage=Join-Path $root 'vendor-stage'
    $old=Join-Path $root 'vendor-previous'
    foreach($p in @($live,$stage)) { New-Item -ItemType Directory -Path $p | Out-Null }
    Set-Content -LiteralPath (Join-Path $live 'autoload.php') -Value 'old'
    Set-Content -LiteralPath (Join-Path $stage 'autoload.php') -Value 'new'
    $failed=$false
    try {
        Invoke-IIVendorCutover -Live $live -Staged $stage -Previous $old -Quiesce {} -Validate { throw 'INJECTED_STARTUP_FAILURE' }
    } catch { $failed=$_.Exception.Message -eq 'INJECTED_STARTUP_FAILURE' }
    Assert-True $failed 'startup failure propagated'
    Assert-True ((Get-Content -LiteralPath (Join-Path $live 'autoload.php')) -eq 'old') 'old vendor restored'
    Assert-True ((Get-Content -LiteralPath (Join-Path $stage 'autoload.php')) -eq 'new') 'failed candidate preserved'
    Assert-True (-not (Test-Path -LiteralPath $old)) 'rollback directory restored'
    Invoke-IIVendorCutover -Live $live -Staged $stage -Previous $old -Quiesce {} -Validate {
        Assert-True ((Get-Content -LiteralPath (Join-Path $live 'autoload.php')) -eq 'new') 'candidate promoted'
    }
    Assert-True ((Get-Content -LiteralPath (Join-Path $old 'autoload.php')) -eq 'old') 'previous vendor retained'
    $failed=$false
    try { Invoke-IIVendorCutover -Live $live -Staged $stage -Previous $old -Quiesce {} -Validate {} } catch { $failed=$true }
    Assert-True $failed 'invalid repeated cutover refused'
    Assert-True ((Get-Content -LiteralPath (Join-Path $live 'autoload.php')) -eq 'new') 'valid live remains intact'
    $token='a'*32
    $commit='b'*40
    Assert-IIStartupAllowed -RuntimeRoot $root
    New-IIDeploymentHold -RuntimeRoot $root -Token $token -Commit $commit
    foreach ($attempt in @('',('c'*32))) {
        $failed=$false
        try { Assert-IIStartupAllowed -RuntimeRoot $root -Token $attempt -Commit $commit } catch { $failed=$true }
        Assert-True $failed 'ordinary or wrong-token startup blocked'
    }
    $failed=$false
    try { Assert-IIStartupAllowed -RuntimeRoot $root -Token $token -Commit ('d'*40) } catch { $failed=$true }
    Assert-True $failed 'wrong-commit startup blocked'
    $failed=$false
    try { New-IIDeploymentHold -RuntimeRoot $root -Token ('c'*32) -Commit $commit } catch { $failed=$true }
    Assert-True $failed 'existing hold cannot be overwritten'
    Assert-IIStartupAllowed -RuntimeRoot $root -Token $token -Commit $commit
    Complete-IIDeploymentHold -RuntimeRoot $root -Token $token -Commit $commit
    Assert-IIStartupAllowed -RuntimeRoot $root
    Set-Content -LiteralPath (Join-Path $root 'deployment-hold.json') -Value '{invalid'
    $failed=$false
    try { Assert-IIStartupAllowed -RuntimeRoot $root } catch { $failed=$true }
    Assert-True $failed 'corrupt hold fails closed'
    Write-Host 'II_WINDOWS_RECOVERY_INTERLOCK_ACCEPTANCE=PASS'
    Write-Host 'II_WINDOWS_VENDOR_TRANSACTION_ACCEPTANCE=PASS'
} finally { Remove-Item -LiteralPath $root -Recurse -Force }
