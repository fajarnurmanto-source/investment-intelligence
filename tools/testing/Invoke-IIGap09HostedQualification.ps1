# Disposable public GitHub-hosted Windows runner ONLY.
# No production data, no user credentials, no model installation on owner host.
$ErrorActionPreference='Stop'
if($env:GITHUB_ACTIONS -ne 'true' -or $env:RUNNER_ENVIRONMENT -ne 'github-hosted' -or $env:RUNNER_OS -ne 'Windows'){throw 'II_GAP09_HOSTED_ONLY'}
$root=(Resolve-Path (Join-Path $PSScriptRoot '..\..')).Path
$stage=Join-Path $env:RUNNER_TEMP ('ii-gap09-'+[Guid]::NewGuid().ToString('N'))
New-Item -ItemType Directory -Path $stage | Out-Null
$zip=Join-Path $stage 'ollama.zip'
$sha='0114b9f103d783b96f14390cf7f11d0fa360040b3ee9941f370fdee503cca308'
$proc=$null
try{
    if(@(Get-NetTCPConnection -LocalPort 11434 -State Listen -ErrorAction SilentlyContinue).Count){throw 'II_GAP09_PORT_IN_USE'}
    & curl.exe --fail --location --proto '=https' --proto-redir '=https' --max-time 240 --max-filesize 1718318809 --output $zip 'https://github.com/ollama/ollama/releases/download/v0.40.19/ollama-windows-amd64.zip'
    if($LASTEXITCODE -ne 0 -or (Get-Item -LiteralPath $zip).Length -ne 1718318809 -or (Get-FileHash -LiteralPath $zip -Algorithm SHA256).Hash.ToLowerInvariant() -ne $sha){throw 'II_GAP09_ARCHIVE_INTEGRITY'}
    Write-Host "II_GAP09_RUNTIME_ARCHIVE_SHA256=$sha"
    $bin=Join-Path $stage 'bin'
    Expand-Archive -LiteralPath $zip -DestinationPath $bin
    $exe=Join-Path $bin 'ollama.exe'
    if(-not(Test-Path -LiteralPath $exe -PathType Leaf)){throw 'II_GAP09_EXECUTABLE_MISSING'}
    Write-Host "II_GAP09_EXECUTABLE_SHA256=$((Get-FileHash -LiteralPath $exe -Algorithm SHA256).Hash.ToLowerInvariant())"
    $sig=Get-AuthenticodeSignature -LiteralPath $exe
    Write-Host "II_GAP09_EXECUTABLE_SIGNATURE=$($sig.Status)"
    $env:OLLAMA_HOST='127.0.0.1:11434'
    $env:OLLAMA_MODELS=Join-Path $stage 'models'
    $env:OLLAMA_NO_CLOUD='1'
    $env:OLLAMA_NOHISTORY='1'
    $env:OLLAMA_NUM_PARALLEL='1'
    $env:OLLAMA_MAX_LOADED_MODELS='1'
    $env:OLLAMA_CONTEXT_LENGTH='2048'
    $env:CUDA_VISIBLE_DEVICES='-1'
    $env:ROCR_VISIBLE_DEVICES='-1'
    $env:GGML_VK_VISIBLE_DEVICES='-1'
    $proc=Start-Process -FilePath $exe -ArgumentList 'serve' -WorkingDirectory $bin -PassThru -RedirectStandardOutput (Join-Path $stage 'stdout.log') -RedirectStandardError (Join-Path $stage 'stderr.log')
    $ready=$false
    for($i=0;$i -lt 40;$i++){
        if($proc.HasExited){throw 'II_GAP09_DAEMON_EXIT'}
        try{$v=Invoke-RestMethod -Uri 'http://127.0.0.1:11434/api/version' -NoProxy -TimeoutSec 2; if($v.version -eq '0.40.19'){$ready=$true;break}}catch{}
        Start-Sleep -Seconds 1
    }
    if(-not $ready){throw 'II_GAP09_DAEMON_NOT_READY'}
    $listeners=@(Get-NetTCPConnection -LocalPort 11434 -State Listen)
    if($listeners.Count -ne 1 -or $listeners[0].LocalAddress -ne '127.0.0.1' -or $listeners[0].OwningProcess -ne $proc.Id){throw 'II_GAP09_BINDING'}
    # Official public model candidate; capture full manifest digest for review.
    # Published prefix is only a discovery anchor, NOT full model approval.
    & $exe pull 'qwen2.5:1.5b'
    if($LASTEXITCODE -ne 0){throw 'II_GAP09_MODEL_PULL_FAILED'}
    $inventory=Invoke-RestMethod -Uri 'http://127.0.0.1:11434/api/tags' -NoProxy -TimeoutSec 5
    $models=@($inventory.models | Where-Object {$_.name -eq 'qwen2.5:1.5b'})
    if($models.Count -ne 1 -or $models[0].digest -notmatch '^65ec06548149[a-f0-9]{52}$' -or $models[0].details.format -ne 'gguf' -or $models[0].size -gt 1500000000){throw 'II_GAP09_MODEL_IDENTITY'}
    $manifest=Join-Path $env:OLLAMA_MODELS 'manifests\registry.ollama.ai\library\qwen2.5\1.5b'
    if(-not(Test-Path -LiteralPath $manifest -PathType Leaf)){throw 'II_GAP09_MANIFEST_MISSING'}
    if((Get-FileHash -LiteralPath $manifest -Algorithm SHA256).Hash.ToLowerInvariant() -ne $models[0].digest){throw 'II_GAP09_MANIFEST_HASH'}
    $m=Get-Content -LiteralPath $manifest -Raw | ConvertFrom-Json
    $objects=@($m.config)+@($m.layers)
    if($objects.Count -lt 2 -or $objects.Count -gt 20){throw 'II_GAP09_MODEL_OBJECT_COUNT'}
    foreach($o in $objects){
        if($o.digest -notmatch '^sha256:[a-f0-9]{64}$'){throw 'II_GAP09_BLOB_DIGEST'}
        $blob=Join-Path $env:OLLAMA_MODELS ('blobs\'+$o.digest.Replace(':','-'))
        if(-not(Test-Path -LiteralPath $blob -PathType Leaf) -or (Get-Item -LiteralPath $blob).Length -ne $o.size -or (Get-FileHash -LiteralPath $blob -Algorithm SHA256).Hash.ToLowerInvariant() -ne $o.digest.Substring(7)){throw 'II_GAP09_BLOB_INTEGRITY'}
    }
    Write-Host "II_GAP09_MODEL_DIGEST=$($models[0].digest)"
    Write-Host "II_GAP09_MODEL_SIZE=$($models[0].size)"
    Write-Host "II_GAP09_MODEL_OBJECTS_VERIFIED=$($objects.Count)"
    # Synthetic input only. No claim of independently verified network isolation.
    # Runtime is disposable, cloud disabled; no paid service or real documents.
    $env:APP_ENV='testing'
    $env:APP_KEY='base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='
    $env:DB_CONNECTION='sqlite'
    $env:DB_DATABASE=(Join-Path $stage 'acceptance.sqlite').Replace('\','/')
    New-Item -ItemType File -Path $env:DB_DATABASE | Out-Null
    $env:CACHE_STORE='array'
    $env:SESSION_DRIVER='array'
    $env:QUEUE_CONNECTION='sync'
    $env:II_LOCAL_AI_ENABLED='true'
    # Operator review of disposable SYNTHETIC test scope only.
    $env:II_LOCAL_AI_OFFLINE_REVIEWED='true'
    $env:II_LOCAL_AI_MODEL='qwen2.5:1.5b'
    $env:II_LOCAL_AI_DIGEST=$models[0].digest
    $env:II_LOCAL_AI_DOCUMENT_PROCESSING='false'
    Push-Location (Join-Path $root 'laravel_app')
    try{
        & php artisan migrate --force
        if($LASTEXITCODE -ne 0){throw 'II_GAP09_MIGRATE'}
        & php artisan tinker --execute 'if (!app()->environment("testing")) throw new RuntimeException("CI only"); $u=App\Models\User::factory()->create(["ii_research_role"=>"analyst"]); Illuminate\Support\Facades\DB::table("ii_market_feed_settings")->insert(["id"=>1,"user_id"=>$u->id,"configuration"=>"{}","created_at"=>now(),"updated_at"=>now()]); if($u->id!==1)throw new RuntimeException("II_GAP09_OWNER");'
        if($LASTEXITCODE -ne 0){throw 'II_GAP09_SEED'}
        $watch=[Diagnostics.Stopwatch]::StartNew()
        $out=@(& php artisan ii:local-evidence qualify-ai --user=1)
        if($LASTEXITCODE -ne 0){throw 'II_GAP09_COMMAND'}
        $watch.Stop()
        $r=($out -join [Environment]::NewLine) | ConvertFrom-Json
        $receipt=[ordered]@{candidate=$env:GITHUB_SHA;runtime_version=$v.version;model=$r.model;status=$r.status;reason=$r.reason;baseline=$r.baseline;ai=$r.ai;delta=$r.ai_f1_delta;requests=$r.requests;elapsed_ms=$watch.ElapsedMilliseconds;real_document_ai_authorized=$r.real_document_ai_authorized;input_scope='SYNTHETIC_ONLY';host='GITHUB_HOSTED_WINDOWS';network_isolation_verified=$false}
        Write-Host ('II_GAP09_HOSTED_RECEIPT='+($receipt | ConvertTo-Json -Depth 8 -Compress))
        if($r.status -ne 'SYNTHETIC_QUALIFICATION_ONLY' -or $r.ai_f1_delta -lt 0 -or $r.real_document_ai_authorized -ne $false -or $r.requests -ne 3){throw 'II_GAP09_HOSTED_MODEL_QUALIFICATION_NOT_MET'}
        Write-Host 'II_GAP09_HOSTED_REAL_MODEL=PASS'
    }finally{Pop-Location}
}finally{
    if($proc -and -not $proc.HasExited){Stop-Process -Id $proc.Id -ErrorAction SilentlyContinue}
    # The hosted runner is disposable. Do not touch the owner machine or any external data.
}
