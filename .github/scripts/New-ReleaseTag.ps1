# Run on the trusted release PC, from a reviewed checkout. This script never pushes a tag.
[CmdletBinding(DefaultParameterSetName='Tag')]
param(
    [Parameter(Mandatory, ParameterSetName='Tag', Position=0)]
    [ValidatePattern('^v[0-9]{1,9}\.[0-9]{1,9}\.[0-9]{1,9}$')]
    [string]$Version,

    [Parameter(Mandatory, ParameterSetName='Init')]
    [switch]$InitializeKey,

    [Parameter(Mandatory, ParameterSetName='Check')]
    [switch]$CheckKey
)

$ErrorActionPreference = 'Stop'
Add-Type -AssemblyName System.Security
$scope = [Security.Cryptography.DataProtectionScope]::CurrentUser
$keyDir = Join-Path ([Environment]::GetFolderPath('LocalApplicationData')) 'OrganilogGateway'
$keyFile = Join-Path $keyDir 'manifest-seed.dpapi'
$php = (Get-Command php.exe -CommandType Application | Select-Object -First 1).Source
$extensions = Join-Path (Split-Path $php) 'ext'
$publicFile = Join-Path $PSScriptRoot '../../data/manifest-signing.pub'
$signer = Join-Path $PSScriptRoot 'sign-manifest.php'

function Invoke-ManifestSigner([byte[]]$Seed, [string]$Action, [string]$Commit) {
    # Only the pipe carries key material. No key in command arguments, environment or staging files.
    $result = [Convert]::ToBase64String($Seed) | & $php -n -d "extension_dir=$extensions" -d extension=sodium $signer $Action $Commit
    if ($LASTEXITCODE -ne 0 -or !$result) { throw 'Signing helper failed.' }
    return $result
}

Push-Location (Join-Path $PSScriptRoot '../..')
$seed = $null
try {
    if ($InitializeKey) {
        if ((Test-Path -LiteralPath $keyFile) -or (Test-Path -LiteralPath $publicFile)) {
            throw 'A signing key already exists. Never silently replace a trust anchor.'
        }
        $seed = [byte[]]::new(32)
        $rng = [Security.Cryptography.RandomNumberGenerator]::Create()
        try { $rng.GetBytes($seed) } finally { $rng.Dispose() }
        $public = Invoke-ManifestSigner $seed 'public' '-'
        if ($public -cnotmatch '^[A-Za-z0-9+/]{43}=$') { throw 'Unexpected public key.' }
        $encrypted = [Security.Cryptography.ProtectedData]::Protect($seed, $null, $scope)
        [IO.Directory]::CreateDirectory($keyDir) | Out-Null
        $stream = [IO.File]::Open($keyFile, [IO.FileMode]::CreateNew, [IO.FileAccess]::Write, [IO.FileShare]::None)
        try { $stream.Write($encrypted, 0, $encrypted.Length) } finally { $stream.Dispose() }
        [IO.File]::WriteAllText($publicFile, $public + [char]10, [Text.Encoding]::ASCII)
        Write-Output "Encrypted signing seed saved to $keyFile. Commit only data/manifest-signing.pub."
        return
    }

    if (!$CheckKey) {
        $dirty = git status --porcelain
        if ($LASTEXITCODE -ne 0 -or $dirty) { throw 'Use a clean checkout for release signing.' }
        $commit = git rev-parse --verify HEAD
        if ($LASTEXITCODE -ne 0 -or $commit -cnotmatch '^[a-f0-9]{40}$') { throw 'Cannot identify commit.' }
    }
    $seed = [Security.Cryptography.ProtectedData]::Unprotect([IO.File]::ReadAllBytes($keyFile), $null, $scope)
    if ($CheckKey) {
        $public = Invoke-ManifestSigner $seed 'public' '-'
        if ($public -cne [IO.File]::ReadAllText($publicFile).Trim()) { throw 'Signing key mismatch.' }
        Write-Output 'Signing key matches the bundled verification key.'
        return
    }
    $signature = Invoke-ManifestSigner $seed $Version $commit
    if ($signature -cnotmatch '^[A-Za-z0-9+/]{86}==$') { throw 'Unexpected signature.' }
    git tag -a $Version $commit -m "Release $Version" -m "Organilog-Manifest-Signature: $signature"
    if ($LASTEXITCODE -ne 0) { throw 'Tag creation failed.' }
    Write-Output "Created local tag $Version for $commit. Review before pushing."
} finally {
    if ($seed) { [Array]::Clear($seed, 0, $seed.Length) }
    Pop-Location
}
