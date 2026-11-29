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
