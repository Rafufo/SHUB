param(
    [Parameter(Mandatory)]
    [ValidatePattern('^[0-9]{1,30}$')]
    [string]$AppId,

    [Parameter(Mandatory)]
    [ValidatePattern('^[0-9]{1,30}$')]
    [string]$ConfigurationId,

    [uri]$RedirectUri = 'http://localhost:8100/connettori/meta/ritorno/',

    [securestring]$AppSecret
)

$ErrorActionPreference = 'Stop'

if (-not $IsWindows -and $PSVersionTable.PSEdition -ne 'Desktop') {
    throw 'Il salvataggio cifrato locale richiede Windows.'
}
if (-not $RedirectUri.IsAbsoluteUri -or $RedirectUri.AbsolutePath -ne '/connettori/meta/ritorno/' -or
        $RedirectUri.UserInfo -or $RedirectUri.Query -or $RedirectUri.Fragment -or
        ($RedirectUri.Scheme -ne 'https' -and
        ($RedirectUri.Scheme -ne 'http' -or -not $RedirectUri.IsLoopback))) {
    throw "Indica l'URI di ritorno di SHUB autorizzato in Meta."
}
if (-not $AppSecret) {
    $AppSecret = Read-Host "Segreto dell'app Meta" -AsSecureString
}
$appCredential = [pscredential]::new($AppId, $AppSecret)
if ($appCredential.GetNetworkCredential().Password -notmatch '^[A-Fa-f0-9]{32}$') {
    throw "Il segreto dell'app Meta deve contenere 32 caratteri esadecimali."
}

$state = Join-Path (Resolve-Path (Join-Path $PSScriptRoot '..')).Path '.dev'
[void][System.IO.Directory]::CreateDirectory($state)
$target = Join-Path $state 'shub-meta-oauth.xml'
$temporary = Join-Path $state ('shub-meta-' + [guid]::NewGuid().ToString('N') + '.tmp')
$config = [pscustomobject]@{
    App = $appCredential
    ConfigurationId = $ConfigurationId
    RedirectUri = $RedirectUri.AbsoluteUri
}
try {
    $config | Export-Clixml -LiteralPath $temporary -Depth 3
    Move-Item -LiteralPath $temporary -Destination $target -Force
} finally {
    if (Test-Path -LiteralPath $temporary -PathType Leaf) {
        Remove-Item -LiteralPath $temporary
    }
}
Write-Output "Configurazione Meta salvata e cifrata per l'utente Windows corrente."
