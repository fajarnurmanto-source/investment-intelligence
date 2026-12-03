# Read-only II local evidence collection. No start/stop, deploy, migrate, reset,
# download, credential printing, raw log output, or Laravel application bootstrap.
param(
    [Parameter(Mandatory=$true)][string]$RepositoryRoot,
    [ValidateRange(1024,65535)][int]$Port=8810
)
$ErrorActionPreference='Stop'
$root=(Resolve-Path -LiteralPath $RepositoryRoot).Path
if(-not (Test-Path -LiteralPath (Join-Path $root 'laravel_app\artisan') -PathType Leaf)){throw 'II_AUDIT_REPOSITORY_INVALID'}
$habitat=Split-Path -Parent $root
$runtime=Join-Path $habitat 'runtime\laravel'
$server=Join-Path $habitat 'runtime\server'
$db=Join-Path $runtime 'database\ii.sqlite'
$lock=Join-Path $root 'laravel_app\composer.lock'
$installed=Join-Path $runtime 'vendor\composer\installed.json'
$manifestPath=Join-Path $server 'processes.json'
$envPath=Join-Path $runtime '.env'
$report=[ordered]@{
 schema='II_LOCAL_AUDIT_V1'; captured_utc=[DateTime]::UtcNow.ToString('o')
 mode='READ_ONLY'; repository_root=$root; expected_runtime=$runtime; expected_port=$Port
 git=[ordered]@{}; runtime=[ordered]@{}; php=[ordered]@{}; files=[ordered]@{}
 database=[ordered]@{}; dependencies=[ordered]@{}; resources=[ordered]@{}
 backup=[ordered]@{}; logs=@(); limitations=@()
}
# Use explicit native process streams on both Windows PowerShell 5.1 and 7.
# Fixed arguments only; working directory is passed as a separate property.
function Invoke-IIGitAudit([string]$Arguments){
 $info=[Diagnostics.ProcessStartInfo]::new()
 $info.FileName=$g.Source
 $info.WorkingDirectory=$root
 $info.Arguments='-C "'+$root+'" '+$Arguments
 $info.UseShellExecute=$false
 $info.CreateNoWindow=$true
 $info.RedirectStandardOutput=$true
 $info.RedirectStandardError=$true
 $process=[Diagnostics.Process]::new()
 $process.StartInfo=$info
 try{
  if(-not $process.Start()){throw 'GIT_START'}
  $stdout=$process.StandardOutput.ReadToEndAsync()
  $stderr=$process.StandardError.ReadToEndAsync()
  if(-not $process.WaitForExit(15000)){
   $process.Kill()
   throw 'GIT_TIMEOUT'
  }
  $process.WaitForExit()
  $out=$stdout.GetAwaiter().GetResult()
  [void]$stderr.GetAwaiter().GetResult()
  return [pscustomobject]@{exit_code=$process.ExitCode;output=[string]$out}
 }finally{$process.Dispose()}
}
try{
 $g=Get-Command git -CommandType Application -ErrorAction Stop | Select-Object -First 1
 $report.git.stage='REPOSITORY'
 $scopeResult=Invoke-IIGitAudit '--no-optional-locks rev-parse --show-toplevel'
 $report.git.repository_exit=$scopeResult.exit_code
 if($scopeResult.exit_code -ne 0){throw 'GIT_REPOSITORY'}
 $actualRoot=[IO.Path]::GetFullPath($scopeResult.output.Trim().Replace('/','\'))
 if(-not [string]::Equals($actualRoot.TrimEnd('\'),$root.TrimEnd('\'),[StringComparison]::OrdinalIgnoreCase)){throw 'GIT_REPOSITORY_SCOPE'}
 $report.git.repository_match=$true
 $report.git.stage='HEAD'
 $headResult=Invoke-IIGitAudit '--no-optional-locks rev-parse HEAD'
 $report.git.head_exit=$headResult.exit_code
 $commit=$headResult.output.Trim()
 if($headResult.exit_code -ne 0 -or $commit -notmatch '^[a-f0-9]{40}$'){throw 'GIT_HEAD'}
 $report.git.head=$commit
 $report.git.stage='BRANCH'
 $branchResult=Invoke-IIGitAudit '--no-optional-locks branch --show-current'
 if($branchResult.exit_code -ne 0){throw 'GIT_BRANCH'}
 $report.git.branch=$branchResult.output.Trim()
 $report.git.stage='STATUS'
 $statusResult=Invoke-IIGitAudit '--no-optional-locks status --porcelain=v1 --untracked-files=normal'
 $report.git.status_exit=$statusResult.exit_code
 if($statusResult.exit_code -ne 0){throw 'GIT_STATUS'}
 $changes=@($statusResult.output -split '\r?\n' | Where-Object { -not [string]::IsNullOrWhiteSpace($_) })
 $report.git.changed_entries=$changes.Count
 $report.git.tracked_changed=@($changes | Where-Object {$_ -notmatch '^\?\? '}).Count
 $report.git.untracked_entries=@($changes | Where-Object {$_ -match '^\?\? '}).Count
 $report.git.stage='COMPLETE'
}catch{$report.git.error='GIT_UNVERIFIED'}
foreach($relative in @('laravel_app\composer.lock','laravel_app\composer.json','laravel_app\package.json','laravel_app\package-lock.json','start-ii.ps1','open-ii.ps1','open-ii.cmd','deploy\Caddyfile')){
 $f=Join-Path $root $relative
 if(Test-Path -LiteralPath $f -PathType Leaf){$report.files[$relative]=(Get-FileHash -LiteralPath $f -Algorithm SHA256).Hash.ToLowerInvariant()}else{$report.files[$relative]='MISSING'}
}
$report.runtime.env_exists=Test-Path -LiteralPath $envPath -PathType Leaf
$report.runtime.app_key='NOT_CHECKED'
if($report.runtime.env_exists -and (Get-Item -LiteralPath $envPath).Length -le 1048576){
 try{
  $keys=@(Get-Content -LiteralPath $envPath | Where-Object {$_ -match '^\s*APP_KEY\s*='})
  if($keys.Count -ne 1){$report.runtime.app_key='MISSING_OR_DUPLICATE'}
  else{
   $key=($keys[0] -split '=',2)[1].Trim().Trim('"').Trim("'")
   if($key.StartsWith('base64:')){
    $report.runtime.app_key=if([Convert]::FromBase64String($key.Substring(7)).Length -eq 32){'PRESENT_32_BYTES'}else{'FORMAT_REVIEW'}
   }else{$report.runtime.app_key=if($key.Length -eq 32){'PRESENT_32_CHARS'}else{'FORMAT_REVIEW'}}
  }
 }catch{$report.runtime.app_key='FORMAT_REVIEW'}finally{Remove-Variable key,keys -ErrorAction SilentlyContinue}
}
$report.runtime.autoload_exists=Test-Path -LiteralPath (Join-Path $runtime 'vendor\autoload.php') -PathType Leaf
$report.runtime.frankenphp_exists=Test-Path -LiteralPath (Join-Path $server 'bin\frankenphp.exe') -PathType Leaf
$report.runtime.config_cache_exists=Test-Path -LiteralPath (Join-Path $runtime 'bootstrap-cache\config.php') -PathType Leaf
$report.runtime.manifest_exists=Test-Path -LiteralPath $manifestPath -PathType Leaf
$report.runtime.processes=@()
$report.runtime.listener='NOT_VERIFIED'
$report.runtime.health='NOT_PROBED'
if($report.runtime.manifest_exists -and (Get-Item -LiteralPath $manifestPath).Length -le 1048576){
 try{
  $m=Get-Content -LiteralPath $manifestPath -Raw | ConvertFrom-Json
  $report.runtime.manifest_commit=if([string]$m.commit -match '^[a-f0-9]{40}$'){$m.commit}else{'UNKNOWN'}
  $report.runtime.manifest_matches_git=($report.git.head -and $report.git.head -eq $report.runtime.manifest_commit)
  $report.runtime.manifest_expected_url=([string]$m.url -eq "http://127.0.0.1:$Port")
  foreach($entry in @($m.processes | Select-Object -First 10)){
   $name=[string]$entry.name
   if($name -notin @('web','queue','scheduler')){continue}
   $proc=Get-Process -Id ([int]$entry.id) -ErrorAction SilentlyContinue
   $valid=$false;$pathMatch=$false
   if($proc){
    try{
     $started=([DateTimeOffset]$entry.started_at).LocalDateTime
     $valid=[Math]::Abs(($proc.StartTime-$started).TotalSeconds) -le 30
     if($name -eq 'web'){$pathMatch=$proc.Path -eq (Join-Path $server 'bin\frankenphp.exe')}
     else{$pathMatch=$proc.ProcessName -eq 'php'}
    }catch{}
   }
   $report.runtime.processes+= [ordered]@{name=$name;id=[int]$entry.id;running=[bool]$proc;start_match=$valid;executable_match=$pathMatch;working_set_bytes=if($proc){$proc.WorkingSet64}else{$null};cpu_seconds=if($proc){$proc.CPU}else{$null}}
  }
  $listeners=@(Get-NetTCPConnection -LocalPort $Port -State Listen -ErrorAction SilentlyContinue)
  $web=@($report.runtime.processes | Where-Object {$_.name -eq 'web' -and $_.running -and $_.start_match -and $_.executable_match})
  $owned=($report.runtime.manifest_expected_url -and $web.Count -eq 1 -and $listeners.Count -eq 1 -and $listeners[0].OwningProcess -eq $web[0].id -and $listeners[0].LocalAddress -eq '127.0.0.1')
  $report.runtime.listener=if($owned){'OWNED_LOOPBACK'}elseif($listeners.Count -gt 0){'UNMANAGED_OR_MISMATCH'}else{'NOT_LISTENING'}
  if($owned){
   $sw=[Diagnostics.Stopwatch]::StartNew()
   try{$r=Invoke-WebRequest -Uri "http://127.0.0.1:$Port/up" -UseBasicParsing -TimeoutSec 5 -MaximumRedirection 0;$report.runtime.health=[int]$r.StatusCode}catch{$report.runtime.health='FAILED'}
   finally{$sw.Stop();$report.runtime.health_latency_ms=$sw.ElapsedMilliseconds}
  }
 }catch{$report.runtime.manifest_error='MANIFEST_OR_PROCESS_REVIEW'}
}
$report.database.exists=Test-Path -LiteralPath $db -PathType Leaf
if($report.database.exists){$report.database.bytes=(Get-Item -LiteralPath $db).Length}
try{
 $php=Get-Command php -CommandType Application -ErrorAction Stop | Select-Object -First 1
 $report.php.executable=$php.Source
 $oldDb=[Environment]::GetEnvironmentVariable('II_AUDIT_DB','Process')
 $oldLock=[Environment]::GetEnvironmentVariable('II_AUDIT_LOCK','Process')
 $oldInstalled=[Environment]::GetEnvironmentVariable('II_AUDIT_INSTALLED','Process')
 try{
  [Environment]::SetEnvironmentVariable('II_AUDIT_DB',$db,'Process')
  [Environment]::SetEnvironmentVariable('II_AUDIT_LOCK',$lock,'Process')
  [Environment]::SetEnvironmentVariable('II_AUDIT_INSTALLED',$installed,'Process')
  $probe=@'
<?php
ini_set('display_errors','0');ini_set('log_errors','0');
$o=['php_version'=>PHP_VERSION,'extensions'=>[],'database'=>['status'=>'NOT_PROBED'],'dependencies'=>['status'=>'NOT_PROBED']];
foreach(['pdo_sqlite','sqlite3','curl','openssl','mbstring','intl','zip','dom','zlib','json','fileinfo'] as $ext)$o['extensions'][$ext]=extension_loaded($ext);
try{
 $p=getenv('II_AUDIT_DB');
 if(!is_file($p))$o['database']['status']='MISSING';
 elseif(!class_exists('SQLite3'))$o['database']['status']='SQLITE3_EXTENSION_UNAVAILABLE';
 else{
  $db=new SQLite3($p,SQLITE3_OPEN_READONLY);$db->enableExceptions(true);$db->busyTimeout(3000);$db->exec('PRAGMA query_only=ON');
  $checkStart=hrtime(true);
  $quick=$db->querySingle('PRAGMA quick_check(1)')==='ok'?'OK':'REVIEW';
  $o['database']=['status'=>'READ_ONLY_OPEN','quick_check'=>$quick,'quick_check_ms'=>round((hrtime(true)-$checkStart)/1000000,3),'tables'=>[]];
  $queryStart=hrtime(true);
  $rs=$db->query("SELECT name FROM sqlite_master WHERE type='table' ORDER BY name");
  while($row=$rs->fetchArray(SQLITE3_ASSOC)){
   $n=$row['name'];if(!preg_match('/^(ii_[a-z0-9_]+|users|migrations|jobs|failed_jobs|sessions|cache|cache_locks)$/D',$n))continue;
   try{
    $countStart=hrtime(true);
    $entry=['rows'=>(int)$db->querySingle('SELECT COUNT(*) FROM "'.$n.'"')];
    $entry['count_ms']=round((hrtime(true)-$countStart)/1000000,3);
    $cols=[];$cs=$db->query('PRAGMA table_info("'.$n.'")');while($col=$cs->fetchArray(SQLITE3_ASSOC))$cols[]=$col['name'];$cs->finalize();
    if(in_array('date',$cols,true)){
     $a=$db->querySingle('SELECT MIN(date) AS first_date,MAX(date) AS last_date FROM "'.$n.'"',true);
     foreach($a as $k=>$v)$entry[$k]=is_string($v)&&preg_match('/^\d{4}-\d{2}-\d{2}$/D',$v)?$v:null;
    }
    if(in_array('status',$cols,true)){
     $ss=$db->query('SELECT status,COUNT(*) AS n FROM "'.$n.'" GROUP BY status LIMIT 50');$entry['status_counts']=[];
     while($v=$ss->fetchArray(SQLITE3_ASSOC)){if(is_string($v['status'])&&preg_match('/^[A-Z_]{1,48}$/D',$v['status']))$entry['status_counts'][$v['status']]=(int)$v['n'];}$ss->finalize();
    }
    $o['database']['tables'][$n]=$entry;
   }catch(Throwable){$o['database']['tables'][$n]=['status'=>'QUERY_FAILED'];}
  }
  $rs->finalize();$o['database']['inventory_ms']=round((hrtime(true)-$queryStart)/1000000,3);$db->close();
 }
}catch(Throwable){$o['database']['status']='READ_ONLY_PROBE_FAILED';}
try{
 $a=getenv('II_AUDIT_LOCK');$b=getenv('II_AUDIT_INSTALLED');
 if(is_file($a)&&is_file($b)&&filesize($a)<=10000000&&filesize($b)<=10000000){
  $l=json_decode(file_get_contents($a),true,64,JSON_THROW_ON_ERROR);$i=json_decode(file_get_contents($b),true,64,JSON_THROW_ON_ERROR);
  $actual=array_column($i['packages']??$i,'version','name');$missing=0;$mismatch=0;$expected=$l['packages'];
  foreach($expected as $p){if(!isset($actual[$p['name']]))$missing++;elseif($actual[$p['name']]!==$p['version'])$mismatch++;}
  $o['dependencies']=['status'=>$missing||$mismatch?'DRIFT':'PRODUCTION_VERSION_MATCH','expected'=>count($expected),'installed'=>count($actual),'missing'=>$missing,'version_mismatch'=>$mismatch];
 }else{$o['dependencies']['status']='LOCK_OR_INSTALLED_MANIFEST_MISSING';}
}catch(Throwable){$o['dependencies']['status']='MANIFEST_REVIEW';}
$o['probe_peak_php_bytes']=memory_get_peak_usage(true);
echo json_encode($o,JSON_THROW_ON_ERROR);
'@
  # A temporary script avoids Windows PowerShell 5.1 native stdin encoding/CLI behavior.
  # Only this disposable probe is written, outside the application/runtime.
  $probePath=Join-Path ([IO.Path]::GetTempPath()) ('ii-audit-'+[Guid]::NewGuid().ToString('N')+'.php')
  try{
   [IO.File]::WriteAllText($probePath,$probe,[Text.UTF8Encoding]::new($false))
   $raw=(& $php.Source -f $probePath 2>$null | Out-String).Trim()
   $report.php.exit_code=$LASTEXITCODE
  }finally{if(Test-Path -LiteralPath $probePath){Remove-Item -LiteralPath $probePath -Force}}
  if($report.php.exit_code -ne 0){throw 'PHP_READ_ONLY_PROBE_EXIT'}
  if($raw.Length -gt 1000000){throw 'PHP_OUTPUT_LIMIT'}
  $parsed=$raw | ConvertFrom-Json
  $report.php.version=$parsed.php_version
  $report.php.extensions=$parsed.extensions
  $report.php.probe_peak_bytes=$parsed.probe_peak_php_bytes
  $report.database.probe=$parsed.database
  $report.dependencies=$parsed.dependencies
 }finally{
  [Environment]::SetEnvironmentVariable('II_AUDIT_DB',$oldDb,'Process')
  [Environment]::SetEnvironmentVariable('II_AUDIT_LOCK',$oldLock,'Process')
  [Environment]::SetEnvironmentVariable('II_AUDIT_INSTALLED',$oldInstalled,'Process')
 }
}catch{$report.php.error='PHP_READ_ONLY_PROBE_UNVERIFIED'}
try{
 $os=Get-CimInstance Win32_OperatingSystem
 $report.resources.total_ram_bytes=[long]$os.TotalVisibleMemorySize*1024
 $report.resources.free_ram_bytes=[long]$os.FreePhysicalMemory*1024
 $drive=[IO.DriveInfo]::new([IO.Path]::GetPathRoot($root))
 $report.resources.free_disk_bytes=$drive.AvailableFreeSpace
}catch{$report.resources.error='RESOURCE_REVIEW'}
$logRoot=Join-Path $runtime 'storage\logs'
if(Test-Path -LiteralPath $logRoot -PathType Container){
 $candidates=@(Get-ChildItem -LiteralPath $logRoot -File -Filter '*.log' -ErrorAction SilentlyContinue)
 $serviceRoot=Join-Path $logRoot 'services'
 if(Test-Path -LiteralPath $serviceRoot -PathType Container){$candidates+=@(Get-ChildItem -LiteralPath $serviceRoot -File -Filter '*.log' -ErrorAction SilentlyContinue)}
 foreach($f in @($candidates | Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 12)){
  $hits=$null;$stream=$null
  try{
   $stream=[IO.File]::Open($f.FullName,[IO.FileMode]::Open,[IO.FileAccess]::Read,[IO.FileShare]::ReadWrite)
   $count=[int][Math]::Min(131072,$stream.Length);$buffer=New-Object byte[] $count
   [void]$stream.Seek(-$count,[IO.SeekOrigin]::End);$n=$stream.Read($buffer,0,$count)
   $tail=[Text.Encoding]::UTF8.GetString($buffer,0,$n)
   $hits=[regex]::Matches($tail,'(?i)fatal error|uncaught|memory exhausted|SQLSTATE|\.ERROR:').Count
  }catch{}finally{if($stream){$stream.Dispose()}}
  $report.logs+=[ordered]@{bytes=$f.Length;last_write_utc=$f.LastWriteTimeUtc.ToString('o');error_markers_in_last_128KiB=$hits}
 }
}
$recovery=Join-Path $habitat 'recovery'
if(Test-Path -LiteralPath $recovery -PathType Container){
 $latest=Get-ChildItem -LiteralPath $recovery -Directory -ErrorAction SilentlyContinue | Sort-Object LastWriteTimeUtc -Descending | Select-Object -First 1
 $report.backup.latest_exists=[bool]$latest
 if($latest){$report.backup.manifest_exists=Test-Path -LiteralPath (Join-Path $latest.FullName 'manifest.sha256') -PathType Leaf;$report.backup.last_write_utc=$latest.LastWriteTimeUtc.ToString('o')}
}
$report.limitations=@('Only documented sibling runtime layout and selected port; other installations may exist.','No login/session write, no actual startup/restart, no vendor autoload execution.','APP_KEY format/presence only; historical equality not established.','Database counts are not validated coverage or investment admission.','No secret values or raw logs returned. Backup existence is not recovery verification.','No live external data requests, full workflow or model/performance acceptance.')
$report | ConvertTo-Json -Depth 12
