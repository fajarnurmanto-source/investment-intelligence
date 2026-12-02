# Disposable diagnostic contract: no production path, network, or secret.
$ErrorActionPreference='Stop'
$script=Join-Path (Split-Path -Parent $PSScriptRoot) 'Get-IILocalAudit.ps1'
$tokens=$null;$errors=$null
[void][System.Management.Automation.Language.Parser]::ParseFile($script,[ref]$tokens,[ref]$errors)
if($errors.Count -gt 0){throw 'II_AUDIT_PARSER_FAILED'}
$fixture=Join-Path ([IO.Path]::GetTempPath()) ('ii-local-audit-'+[Guid]::NewGuid().ToString('N'))
$root=Join-Path $fixture 'repo'
$runtime=Join-Path $fixture 'runtime\laravel'
$db=Join-Path $runtime 'database\ii.sqlite'
try{
 foreach($d in @((Join-Path $root 'laravel_app'),(Join-Path $runtime 'database'),(Join-Path $runtime 'vendor\composer'),(Join-Path $runtime 'storage\logs'))){[void](New-Item -ItemType Directory -Path $d -Force)}
 [IO.File]::WriteAllText((Join-Path $root 'laravel_app\artisan'),'fixture')
 [IO.File]::WriteAllText((Join-Path $root 'laravel_app\composer.lock'),'{"packages":[{"name":"fixture/package","version":"1.0.0"}]}')
 [IO.File]::WriteAllText((Join-Path $runtime 'vendor\composer\installed.json'),'{"packages":[{"name":"fixture/package","version":"1.0.0"}]}')
 $key='base64:'+([Convert]::ToBase64String([byte[]](1..32)))
 $envPath=Join-Path $runtime '.env'
 [IO.File]::WriteAllText($envPath,('APP_KEY='+$key))
 [IO.File]::WriteAllText((Join-Path $runtime 'storage\logs\fixture.log'),'SECRET_MARKER_DO_NOT_PRINT fatal error')
 $old=[Environment]::GetEnvironmentVariable('II_AUDIT_FIXTURE_DB','Process')
 try{
  [Environment]::SetEnvironmentVariable('II_AUDIT_FIXTURE_DB',$db,'Process')
  $php=@'
<?php
$db=new SQLite3(getenv('II_AUDIT_FIXTURE_DB'));
$db->exec('CREATE TABLE ii_audit_fixture (date TEXT, status TEXT)');
$db->exec("INSERT INTO ii_audit_fixture VALUES ('2025-01-02','STORED')");
$db->close();
'@
  $fixturePhp=Join-Path $fixture 'fixture.php'
  [IO.File]::WriteAllText($fixturePhp,$php,[Text.UTF8Encoding]::new($false))
  $cli=Get-Command php -CommandType Application -ErrorAction Stop | Select-Object -First 1
  & $cli.Source -f $fixturePhp
  if($LASTEXITCODE -ne 0 -or -not (Test-Path -LiteralPath $db)){throw 'II_AUDIT_FIXTURE_SQLITE'}
 }finally{[Environment]::SetEnvironmentVariable('II_AUDIT_FIXTURE_DB',$old,'Process')}
 & git -C $root init -q --initial-branch=ii-audit-fixture --object-format=sha1 --ref-format=files
 if($LASTEXITCODE -ne 0){throw 'II_AUDIT_FIXTURE_GIT_INIT'}
 & git -C $root add laravel_app
 if($LASTEXITCODE -ne 0){throw 'II_AUDIT_FIXTURE_GIT_ADD'}
 & git -C $root -c user.name=CI -c user.email=ci@example.invalid commit -qm fixture
 if($LASTEXITCODE -ne 0){throw 'II_AUDIT_FIXTURE_GIT_COMMIT'}
 $beforeDb=(Get-FileHash -LiteralPath $db -Algorithm SHA256).Hash
 $beforeEnv=(Get-FileHash -LiteralPath $envPath -Algorithm SHA256).Hash
 $raw=(& $script -RepositoryRoot $root | Out-String).Trim()
 $r=$raw|ConvertFrom-Json
 if($r.schema -ne 'II_LOCAL_AUDIT_V1' -or $r.mode -ne 'READ_ONLY'){throw 'II_AUDIT_RECEIPT_INVALID'}
 if($r.runtime.app_key -ne 'PRESENT_32_BYTES' -or $raw.Contains($key) -or $raw.Contains('SECRET_MARKER_DO_NOT_PRINT')){throw 'II_AUDIT_SECRET_EXPOSURE'}
 # Independent oracle: a fresh SHA-1/files fixture has a loose branch ref.
 # Do not use another shell native pipeline or its inherited LASTEXITCODE.
 $headRef=[IO.File]::ReadAllText((Join-Path $root '.git\HEAD')).Trim()
 if($headRef -cne 'ref: refs/heads/ii-audit-fixture'){throw 'II_AUDIT_FIXTURE_REF'}
 $expectedHead=[IO.File]::ReadAllText((Join-Path $root '.git\refs\heads\ii-audit-fixture')).Trim()
 if($expectedHead -cnotmatch '^[a-f0-9]{40}
 if($r.database.probe.quick_check -ne 'OK' -or $r.database.probe.tables.ii_audit_fixture.rows -ne 1 -or $r.database.probe.tables.ii_audit_fixture.first_date -ne '2025-01-02'){throw 'II_AUDIT_DB_EVIDENCE'}
 if($r.dependencies.status -ne 'PRODUCTION_VERSION_MATCH' -or $r.runtime.health -ne 'NOT_PROBED'){throw 'II_AUDIT_BOUNDARY_EVIDENCE'}
 if((Get-FileHash -LiteralPath $db -Algorithm SHA256).Hash -ne $beforeDb -or (Get-FileHash -LiteralPath $envPath -Algorithm SHA256).Hash -ne $beforeEnv){throw 'II_AUDIT_MUTATED_PROTECTED_FILE'}
 [IO.File]::WriteAllText((Join-Path $root 'laravel_app\artisan'),'changed fixture')
 [IO.File]::WriteAllText((Join-Path $root 'untracked.txt'),'fixture')
 $dirty=(& $script -RepositoryRoot $root | Out-String).Trim()|ConvertFrom-Json
 if([string]$dirty.git.head -cne $expectedHead -or $dirty.git.changed_entries -ne 2 -or $dirty.git.tracked_changed -ne 1 -or $dirty.git.untracked_entries -ne 1){throw 'II_AUDIT_GIT_DIRTY_EVIDENCE'}
 Write-Host 'II_LOCAL_AUDIT_SYNTHETIC_READ_ONLY=PASS'
}finally{if(Test-Path -LiteralPath $fixture){Remove-Item -LiteralPath $fixture -Recurse -Force}}
){throw 'II_AUDIT_FIXTURE_HEAD'}
 if([string]$r.git.head -cne $expectedHead -or $r.git.branch -cne 'ii-audit-fixture' -or $r.git.stage -ne 'COMPLETE' -or $r.git.head_exit -ne 0 -or $r.git.status_exit -ne 0 -or $r.git.changed_entries -ne 0){
  throw ('II_AUDIT_GIT_EVIDENCE expected='+$expectedHead+' actual='+$r.git.head+' branch='+$r.git.branch+' stage='+$r.git.stage+' head_exit='+$r.git.head_exit+' status_exit='+$r.git.status_exit+' entries='+$r.git.changed_entries)
 }
 if($r.database.probe.quick_check -ne 'OK' -or $r.database.probe.tables.ii_audit_fixture.rows -ne 1 -or $r.database.probe.tables.ii_audit_fixture.first_date -ne '2025-01-02'){throw 'II_AUDIT_DB_EVIDENCE'}
 if($r.dependencies.status -ne 'PRODUCTION_VERSION_MATCH' -or $r.runtime.health -ne 'NOT_PROBED'){throw 'II_AUDIT_BOUNDARY_EVIDENCE'}
 if((Get-FileHash -LiteralPath $db -Algorithm SHA256).Hash -ne $beforeDb -or (Get-FileHash -LiteralPath $envPath -Algorithm SHA256).Hash -ne $beforeEnv){throw 'II_AUDIT_MUTATED_PROTECTED_FILE'}
 [IO.File]::WriteAllText((Join-Path $root 'laravel_app\artisan'),'changed fixture')
 [IO.File]::WriteAllText((Join-Path $root 'untracked.txt'),'fixture')
 $dirty=(& $script -RepositoryRoot $root | Out-String).Trim()|ConvertFrom-Json
 if($dirty.git.head -ne $expectedHead -or $dirty.git.changed_entries -ne 2 -or $dirty.git.tracked_changed -ne 1 -or $dirty.git.untracked_entries -ne 1){throw 'II_AUDIT_GIT_DIRTY_EVIDENCE'}
 Write-Host 'II_LOCAL_AUDIT_SYNTHETIC_READ_ONLY=PASS'
}finally{if(Test-Path -LiteralPath $fixture){Remove-Item -LiteralPath $fixture -Recurse -Force}}
