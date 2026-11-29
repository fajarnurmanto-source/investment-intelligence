function Invoke-IIVendorCutover {
    param(
        [Parameter(Mandatory)][string]$Live,
        [Parameter(Mandatory)][string]$Staged,
        [Parameter(Mandatory)][string]$Previous,
        [Parameter(Mandatory)][scriptblock]$Validate,
        [Parameter(Mandatory)][scriptblock]$Quiesce
    )
    $ErrorActionPreference = 'Stop'
    foreach ($path in @($Live,$Staged)) {
        if (-not (Test-Path -LiteralPath (Join-Path $path 'autoload.php') -PathType Leaf)) { throw 'II_VENDOR_INPUT_INVALID' }
        if ((Get-Item -LiteralPath $path).Attributes -band [IO.FileAttributes]::ReparsePoint) { throw 'II_VENDOR_REPARSE_POINT' }
    }
    $parent = Split-Path -Parent ([IO.Path]::GetFullPath($Live))
    if ((Split-Path -Parent ([IO.Path]::GetFullPath($Staged))) -ne $parent -or (Split-Path -Parent ([IO.Path]::GetFullPath($Previous))) -ne $parent -or $Live -eq $Staged -or (Test-Path -LiteralPath $Previous)) { throw 'II_VENDOR_LAYOUT_INVALID' }
    $moved = $false
    $promoted = $false
    try {
        [IO.Directory]::Move($Live,$Previous)
        $moved = $true
        [IO.Directory]::Move($Staged,$Live)
        $promoted = $true
        & $Validate
    } catch {
        $failure = $_
        if ($moved) {
            try {
                & $Quiesce
                if ($promoted) { [IO.Directory]::Move($Live,$Staged) }
                [IO.Directory]::Move($Previous,$Live)
                Write-Host 'II_VENDOR_ROLLBACK=PASS'
            } catch {
                Write-Warning 'II_VENDOR_ROLLBACK=HOLD; retain both vendor directories and recovery point'
                throw
            }
        }
        throw $failure
    }
    Write-Host 'II_VENDOR_CUTOVER=PASS'
}

# A persisted hold survives process exit and blocks ordinary launcher startup.
function New-IIDeploymentHold {
    param([Parameter(Mandatory)][string]$RuntimeRoot,[Parameter(Mandatory)][string]$Token,[Parameter(Mandatory)][string]$Commit)
    if ($Token -notmatch '^[a-f0-9]{32}$' -or $Commit -notmatch '^[a-f0-9]{40}$') { throw 'II_DEPLOYMENT_HOLD_INVALID' }
    $path=Join-Path $RuntimeRoot 'deployment-hold.json'
    $bytes=[Text.Encoding]::UTF8.GetBytes((@{token=$Token;commit=$Commit;state='RECOVERY_REQUIRED';created_at=[DateTimeOffset]::UtcNow.ToString('o')} | ConvertTo-Json -Compress))
    $stream=[IO.File]::Open($path,[IO.FileMode]::CreateNew,[IO.FileAccess]::Write,[IO.FileShare]::None)
    try { $stream.Write($bytes,0,$bytes.Length); $stream.Flush($true) } finally { $stream.Dispose() }
}

function Assert-IIStartupAllowed {
    param([Parameter(Mandatory)][string]$RuntimeRoot,[string]$Token='', [string]$Commit='')
    $path=Join-Path $RuntimeRoot 'deployment-hold.json'
    if (-not (Test-Path -LiteralPath $path)) {
        if ($Token) { throw 'II_DEPLOYMENT_HOLD_MISSING' }
        return
    }
    try { $hold=Get-Content -LiteralPath $path -Raw | ConvertFrom-Json } catch { throw 'II_DEPLOYMENT_RECOVERY_REQUIRED' }
    if (-not $Token -or $Token -notmatch '^[a-f0-9]{32}$' -or $hold.token -cne $Token -or $hold.commit -cne $Commit -or $hold.state -ne 'RECOVERY_REQUIRED') { throw 'II_DEPLOYMENT_RECOVERY_REQUIRED' }
}

function Complete-IIDeploymentHold {
    param([Parameter(Mandatory)][string]$RuntimeRoot,[Parameter(Mandatory)][string]$Token,[Parameter(Mandatory)][string]$Commit)
    Assert-IIStartupAllowed -RuntimeRoot $RuntimeRoot -Token $Token -Commit $Commit
    Remove-Item -LiteralPath (Join-Path $RuntimeRoot 'deployment-hold.json') -ErrorAction Stop
}
