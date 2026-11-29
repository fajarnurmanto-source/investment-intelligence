$ErrorActionPreference = 'Stop'
. (Join-Path $PSScriptRoot 'II-Deployment.Transaction.ps1')
foreach ($name in @('Deploy-IIProduction.ps1','II-Deployment.Transaction.ps1','Test-IIProtectedDeployment.ps1')) {
    $tokens=$null; $errors=$null
    [void][System.Management.Automation.Language.Parser]::ParseFile((Join-Path $PSScriptRoot $name),[ref]$tokens,[ref]$errors)
    if ($errors.Count -ne 0) { throw ($errors | Out-String) }
}
function Assert-True([bool]$Condition,[string]$Label) {
    if (-not $Condition) { throw "ASSERT_FAILED=$Label" }
    Write-Host "ASSERT_PASS=$Label"
}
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
    Write-Host 'II_WINDOWS_VENDOR_TRANSACTION_ACCEPTANCE=PASS'
} finally { Remove-Item -LiteralPath $root -Recurse -Force }
