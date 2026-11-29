$ErrorActionPreference = 'Stop'
$project = (Resolve-Path (Join-Path $PSScriptRoot '..')).Path
$state = Join-Path $project '.dev'
$mysqlData = (Resolve-Path (Join-Path $state 'fiscal-lab/mysql')).Path
if (-not (Test-Path (Join-Path $mysqlData 'auto.cnf'))) { throw 'Dati MySQL locali non inizializzati.' }
$mysqlBin = if ($env:SHUB_MYSQLD) { $env:SHUB_MYSQLD } else { Join-Path $env:ProgramFiles 'MySQL/MySQL Server 8.4/bin/mysqld.exe' }
$python = (Resolve-Path (Join-Path $state 'shub-venv/Scripts/python.exe')).Path
$manage = (Resolve-Path (Join-Path $project 'shub/manage.py')).Path
$metaSettings = Join-Path $state 'shub-meta-oauth.xml'
if (-not ($env:SHUB_META_APP_ID -or $env:SHUB_META_APP_SECRET -or $env:SHUB_META_REDIRECT_URI) -and
        (Test-Path -LiteralPath $metaSettings -PathType Leaf)) {
    $meta = Import-Clixml -LiteralPath $metaSettings
    if ($meta.App -isnot [pscredential] -or -not $meta.RedirectUri -or -not $meta.ConfigurationId) {
        throw 'La configurazione Meta locale è incompleta.'
    }
    $env:SHUB_META_APP_ID = $meta.App.UserName
    $env:SHUB_META_APP_SECRET = $meta.App.GetNetworkCredential().Password
    $env:SHUB_META_REDIRECT_URI = $meta.RedirectUri
    $env:SHUB_META_LOGIN_CONFIG_ID = $meta.ConfigurationId
}
if (-not $env:SHUB_AGENT_URL) {
    $ollama = Get-Command ollama -ErrorAction SilentlyContinue
    $modelRoot = if ($env:OLLAMA_MODELS) { $env:OLLAMA_MODELS } else { Join-Path $env:USERPROFILE '.ollama/models' }
    $localModel = Join-Path $modelRoot 'manifests/registry.ollama.ai/library/qwen2.5/3b'
    if ($ollama -and (Test-Path -LiteralPath $localModel)) {
        if (-not (Get-NetTCPConnection -State Listen -LocalPort 11434 -ErrorAction SilentlyContinue)) {
            $env:OLLAMA_HOST = '127.0.0.1:11434'
            $env:OLLAMA_CONTEXT_LENGTH = '12288'
            Start-Process -FilePath $ollama.Source -ArgumentList 'serve' -WindowStyle Hidden -RedirectStandardError (Join-Path $state 'shub-ollama.err')
        }
        $env:SHUB_AGENT_URL = 'http://127.0.0.1:11434/v1/chat/completions'
        if (-not $env:SHUB_AGENT_MODEL) { $env:SHUB_AGENT_MODEL = 'qwen2.5:3b' }
    }
}
if (-not (Get-NetTCPConnection -State Listen -LocalPort 3317 -ErrorAction SilentlyContinue)) {
    Start-Process -FilePath $mysqlBin -ArgumentList @('--no-defaults',("--datadir=`"{0}`"" -f $mysqlData),'--port=3317','--bind-address=127.0.0.1','--mysqlx=0','--console') -WindowStyle Hidden -RedirectStandardError (Join-Path $state 'fiscal-lab/mysql.log')
}
if (-not (Get-NetTCPConnection -State Listen -LocalPort 8100 -ErrorAction SilentlyContinue)) {
    Start-Process -FilePath $python -ArgumentList @('manage.py','runserver','127.0.0.1:8100','--noreload') -WorkingDirectory (Join-Path $project 'shub') -WindowStyle Hidden -RedirectStandardOutput (Join-Path $state 'shub-server.log') -RedirectStandardError (Join-Path $state 'shub-server.err')
}
$pattern = [regex]::Escape($manage) + '"?\s+culture_worker\s+--watch'
if (-not (Get-CimInstance Win32_Process -Filter "Name='python.exe'" | Where-Object { $_.CommandLine -match $pattern })) {
    Start-Process -FilePath $python -ArgumentList @(('"{0}"' -f $manage),'culture_worker','--watch') -WorkingDirectory (Join-Path $project 'shub') -WindowStyle Hidden -RedirectStandardOutput (Join-Path $state 'shub-cultura-worker.log') -RedirectStandardError (Join-Path $state 'shub-cultura-worker.err')
}
Write-Output 'SHUB locale: http://127.0.0.1:8100/'
