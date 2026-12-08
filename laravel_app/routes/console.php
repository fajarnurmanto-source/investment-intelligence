<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Schedule::command('ii:ingest-fred')
    ->dailyAt('06:15')
    ->timezone('Asia/Jakarta')
    ->withoutOverlapping();


// Provider BYOK acquisition is user-initiated, on-device, and never scheduled.

// Only an independently licensed private local feed; never the restricted BYOK endpoint.
// Evaluate persistent configuration when scheduling, not when a long-lived worker starts.
// The command and queued job recheck authorization independently under the shared lock.
Schedule::command('ii:sync-market-feed --queue')->everyFifteenMinutes()->withoutOverlapping()
    ->when(function (): bool {
        $cfg = app(\App\Services\MarketFeedSettings::class)->current();
        return ($cfg['enabled'] ?? false) === true && ($cfg['provider'] ?? 'local') === 'local';
    });

// ZERO_COST_ONLY: account-based provider scheduler disabled.

Artisan::command('ii:reconcile-market-runs', function () {
    $count = app(\App\Services\MarketAcquisitionLedger::class)->reconcileInterrupted();
    $this->info('II_MARKET_INTERRUPTED_RECONCILED='.$count);
})->purpose('Mark abandoned market acquisition receipts as outcome unknown');

Schedule::command('ii:reconcile-market-runs')->hourly()->withoutOverlapping();

// ZERO_COST_ONLY: account-based discovery scheduler disabled.

// Explicit owner opt-in; five immutable public candidates per 15-minute tick.
Schedule::command('ii:historical-cycle scheduled')->everyFifteenMinutes()->withoutOverlapping();

/** Explicit local manifest; never infer storage rights from an upload. */
Artisan::command('ii:idx-evidence-batch {action : preview|store} {--user=} {--manifest=}', function () {
    try {
        $action = $this->argument('action');
        $owner = filter_var($this->option('user'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        $path = $this->option('manifest');
        if (!in_array($action,['preview','store'],true) || !$owner || !is_string($path) || !is_file($path)) {
            throw new \InvalidArgumentException('II_IDX_BATCH_ARGUMENTS_INVALID');
        }
        $raw = file_get_contents($path,false,null,0,100001);
        if (!is_string($raw) || strlen($raw)>100000) {
            throw new \InvalidArgumentException('II_IDX_BATCH_MANIFEST_INVALID');
        }
        $pairs = json_decode($raw,true,12,JSON_THROW_ON_ERROR);
        if (!is_array($pairs)) {
            throw new \InvalidArgumentException('II_IDX_BATCH_MANIFEST_INVALID');
        }
        $result = app(\App\Services\IdxDailyEvidenceWarehouse::class)->ingestBatch($owner,$pairs,$action==='store');
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        return 0;
    } catch (\Throwable $e) {
        $this->error('II_IDX_BATCH_FAILED: '.($e instanceof \InvalidArgumentException ? $e->getMessage() : 'Check manifest, existing evidence and runtime.'));
        return 1;
    }
})->purpose('Preview or atomically store reviewed local IDX evidence pairs');

Artisan::command('ii:idx-history-inventory {--directory=}', function () {
    try {
        $directory=$this->option('directory');
        if (!is_string($directory) || $directory==='') {
            throw new \InvalidArgumentException('II_IDX_DIRECTORY_REQUIRED');
        }
        if (!class_exists(\ZipArchive::class) || !class_exists(\DOMDocument::class)) {
            throw new \RuntimeException('Native XLSX extensions required.');
        }
        $result=app(\App\Services\IdxHistoricalReadiness::class)->inventory($directory);
        $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_INVALID_UTF8_SUBSTITUTE));
        return 0;
    } catch (\Throwable $e) {
        $this->error('II_IDX_INVENTORY_FAILED: '.($e instanceof \InvalidArgumentException ? $e->getMessage() : 'Check local files and XLSX runtime.'));
        return 1;
    }
})->purpose('Inventory local IDX workbook candidates without storing or granting rights');

Artisan::command('ii:global-archive-cycle {action : enable|disable|run|scheduled|status} {--user=} {--rights=}', function () {
    try {
        $action=$this->argument('action');
        $service=app(\App\Services\GlobalArchiveCycle::class);
        if ($action==='scheduled') {
            foreach (\Illuminate\Support\Facades\DB::table('ii_global_archive_policies')->where('enabled',true)->pluck('user_id') as $owner) {
                if (app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner)) {
                    $this->line(json_encode($service->run((int)$owner),JSON_THROW_ON_ERROR));
                }
            }
            return 0;
        }
        $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$owner || !app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_GLOBAL_CYCLE_OWNER_REQUIRED');
        if (in_array($action,['enable','disable'],true)) {
            $service->configure($owner,$action==='enable',(string)$this->option('rights'));
            $this->info('II_GLOBAL_ARCHIVE_POLICY_UPDATED');
        } elseif ($action==='run') {
            $this->line(json_encode($service->run($owner),JSON_THROW_ON_ERROR));
        } elseif ($action==='status') {
            $this->line(json_encode(\Illuminate\Support\Facades\DB::table('ii_global_archive_receipts')->where('user_id',$owner)->get(),JSON_THROW_ON_ERROR));
        } else throw new \InvalidArgumentException('II_GLOBAL_CYCLE_ACTION');
        return 0;
    } catch (\Throwable) {
        $this->error('II_GLOBAL_ARCHIVE_CYCLE_FAILED');
        return 1;
    }
})->purpose('Manage authorized immutable archive storage; no trading');

Schedule::command('ii:global-archive-cycle scheduled')->everyFifteenMinutes()->withoutOverlapping();

Artisan::command('ii:twse-cycle {action : enable|disable|run|scheduled} {--user=}', function () {
    try {
        $s=app(\App\Services\TwseAcquisitionCycle::class);
        $action=$this->argument('action');
        if ($action==='scheduled') {
            foreach (\Illuminate\Support\Facades\DB::table('ii_twse_cycle_settings')->where('enabled',true)->pluck('user_id') as $owner) {
                if (app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner)) $this->line(json_encode($s->run((int)$owner),JSON_THROW_ON_ERROR));
            }
            return 0;
        }
        $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$owner) throw new \InvalidArgumentException('II_TWSE_OWNER');
        if (in_array($action,['enable','disable'],true)) $s->configure($owner,$action==='enable');
        elseif($action==='run') $this->line(json_encode($s->run($owner),JSON_THROW_ON_ERROR));
        else throw new \InvalidArgumentException('II_TWSE_ACTION');
        return 0;
    } catch (\Throwable) { $this->error('II_TWSE_CYCLE_FAILED'); return 1; }
})->purpose('Manage official TWSE open-data acquisition');

// Single owner, one bounded request, inner 120s lock and durable retry lease.
Schedule::command('ii:twse-cycle scheduled')->everyThirtyMinutes()->timezone('Asia/Taipei')->between('16:00','23:30')->withoutOverlapping(5);

Artisan::command('ii:free-source-registry', function () {
    $this->line(json_encode(app(\App\Services\FreeResearchSourceRegistry::class)->sources(),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
    return 0;
})->purpose('List eligible and quarantined research data sources');

Artisan::command('ii:twse-history-backfill {--user=}', function () {
    try {
        $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if (!$owner) throw new \InvalidArgumentException('II_TWSE_OWNER');
        $this->line(json_encode(app(\App\Services\TwseHistoricalBackfill::class)->run($owner),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));
        return 0;
    } catch (\Throwable $e) {
        $this->error('II_TWSE_BACKFILL_FAILED');
        return 1;
    }
})->purpose('Reconstruct Taiwan history from verified local daily archives without network');

Artisan::command('ii:twse-monthly {code} {month} {--user=}', function () {
    try {
        $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        if(!$owner) throw new \InvalidArgumentException('II_TWSE_OWNER');
        $this->line(json_encode(app(\App\Services\TwseMonthlyHistorySource::class)->run($owner,(string)$this->argument('code'),(string)$this->argument('month')),JSON_THROW_ON_ERROR));
        return 0;
    } catch (\Throwable) { $this->error('II_TWSE_MONTH_FAILED'); return 1; }
})->purpose('Acquire one completed TWSE month for individual research, zero-cost only');

Artisan::command('ii:twse-bulk {action : seed|enable|disable|tick|status|scheduled} {--user=} {--from=2010-01} {--to=} {--limit=10} {--codes=}',function(){
 try{
  $s=app(\App\Services\TwseBulkBackfill::class);$a=$this->argument('action');
  if($a==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_twse_bulk_settings')->where('enabled',true)->pluck('user_id') as $owner)if(app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))$this->line(json_encode($s->tick((int)$owner),JSON_THROW_ON_ERROR));
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_OWNER');
  if($a==='seed')$r=$s->seed($owner,(string)$this->option('from'),(string)($this->option('to')?:now('Asia/Taipei')->startOfMonth()->subMonth()->format('Y-m')),(int)$this->option('limit'),$this->option('codes')===null?null:explode(',',(string)$this->option('codes')));
  elseif(in_array($a,['enable','disable'],true)){$s->enable($owner,$a==='enable');$r=['status'=>'UPDATED'];}
  elseif($a==='tick')$r=$s->tick($owner);
  elseif($a==='status')$r=$s->status($owner);
  else throw new \InvalidArgumentException('II_BULK_ACTION');
  $this->line(json_encode($r,JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_TWSE_BULK_FAILED');return 1;}
})->purpose('Manage durable individual TWSE backfill queue');
// Job lease is five minutes and the inner bulk lock is three minutes.
// Bound crash recovery of the outer scheduler mutex; preserve existing cache.
Schedule::command('ii:twse-bulk scheduled')->everyMinute()->withoutOverlapping(5);

Artisan::command('ii:sec-archive {action : acquire|read|analysis|filing-history} {cik} {--user=} {--refresh} {--as-of=} {--filed-before=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_SEC_OWNER');
  $s=app(\App\Services\SecFundamentalArchive::class);$cik=(string)$this->argument('cik');
  $r=match($this->argument('action')){
   'acquire'=>$s->acquire($owner,$cik,(string)getenv('II_SEC_CONTACT'),(bool)$this->option('refresh')),
   'read'=>$s->read($owner,$cik,true,$this->option('as-of')),
   'analysis'=>$s->analysis($owner,$cik,$this->option('as-of')),
   'filing-history'=>$s->filingHistory($owner,$cik,(string)($this->option('filed-before')??now('UTC')->toDateString()),$this->option('as-of')),
   default=>throw new \InvalidArgumentException('II_SEC_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_SEC_ARCHIVE_FAILED');return 1;}
})->purpose('Archive official annual SEC facts for local research; contact from II_SEC_CONTACT');

Artisan::command('ii:economic-events {action : acquire|read|event} {--user=} {--source=} {--event-key=} {--as-of=}',function(){
 try {
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_ECON_OWNER');
  $s=app(\App\Services\EconomicEventWarehouse::class);
  $action=$this->argument('action');
  if($action==='read')$r=$s->read($owner);
  elseif($action==='event')$r=$s->event($owner,(string)$this->option('source'),(string)$this->option('event-key'),$this->option('as-of'));
  elseif($action==='acquire'){
   $selected=$this->option('source');
   $r=[];
   // Preserve original default bulk scope; newly introduced pilots require a named source.
   foreach($selected!==null?[(string)$selected]:['FED_MONETARY','BLS_CPI','BLS_EMPLOYMENT','GLOBAL_VOICES'] as $provider)$r[]=$s->acquire($owner,$provider);
  }
  else throw new \InvalidArgumentException('II_ECON_ACTION');
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_ECON_EVENTS_FAILED');return 1;}
})->purpose('Acquire official publication notices or read the local event warehouse');

Artisan::command('ii:mh-raw {action : acquire|read} {--user=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_MH_OWNER');
  $s=app(\App\Services\MarketHistoryRawPilot::class);
  $r=match($this->argument('action')){'acquire'=>$s->acquire($owner),'read'=>$s->read($owner),default=>throw new \InvalidArgumentException('II_MH_ACTION')};
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_MH_RAW_FAILED');return 1;}
})->purpose('Free keyless raw US equity price pilot, local research only');

Artisan::command('ii:historical-data {action : inventory|read|cross-asset|linked-bulk|action-review|net-holding|taiwan-distribution-scenario|taiwan-entitlement-holding|umc-capital-reduction|umc-reduction-backfill|taiwan-calendar-review|taiwan-basis-review|taiwan-depth-universe|taiwan-lifecycle-universe|taiwan-matched-panel|taiwan-historical-context|monthly-rejections|reference|calendar|universe} {--user=} {--identity=} {--from=} {--to=} {--reference=} {--as-of=} {--source=FRED} {--personal-research} {--buy-bps=} {--sell-bps=} {--dividend-tax-pct=} {--month=}',function(){
 try {
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_HISTORY_OWNER');
  $s=app(\App\Services\UnifiedHistoricalMarketData::class);$r=app(\App\Services\HistoricalReferenceArchive::class);
  $result=match($this->argument('action')){
   'inventory'=>$s->inventory($owner),
   'read'=>$s->read($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'cross-asset'=>$s->crossAsset($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of'),(string)$this->option('source')),
   'linked-bulk'=>$s->linkedBulk($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'action-review'=>$s->actionReview($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'monthly-rejections'=>app(\App\Services\MonthlySourceRejectionEvidence::class)->inspect($owner,(string)$this->option('source'),(string)$this->option('identity'),(string)$this->option('month')),
   'taiwan-lifecycle-universe'=>app(\App\Services\TaiwanHistoricalLifecycleUniverse::class)->inspect($owner,$this->option('from')??'1999-01-01',$this->option('to')??'2009-12-31',$this->option('as-of')),
   'taiwan-historical-context'=>app(\App\Services\TaiwanHistoricalResearchContext::class)->inspect($owner),
   'taiwan-matched-panel'=>app(\App\Services\TaiwanMatchedHistoricalPanel::class)->inspect($owner),
   'taiwan-depth-universe'=>app(\App\Services\TaiwanHistoricalUniverse::class)->inspect($owner,$this->option('from')??'1999-01-01',$this->option('to')??'2009-12-31'),
   'taiwan-distribution-scenario'=>app(\App\Services\TaiwanReviewedDistributionScenario::class)->inspect($owner,['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   'taiwan-entitlement-holding'=>app(\App\Services\TaiwanHistoricalEntitlementHolding::class)->inspect($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   'umc-capital-reduction'=>app(\App\Services\UmcReviewedCapitalReduction::class)->inspect($owner),
   'umc-reduction-backfill'=>app(\App\Services\UmcCapitalReductionBackfill::class)->plan($owner),
   'taiwan-calendar-review'=>app(\App\Services\FinMindTradingCalendar::class)->inspect($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to')),
   'taiwan-basis-review'=>app(\App\Services\TaiwanMonthlyBasisReview::class)->inspect($owner,(string)$this->option('identity'),(string)$this->option('month')),
   'net-holding'=>$s->actionReview($owner,(string)$this->option('identity'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   'reference'=>$r->acquire($owner,(string)$this->option('reference'),(bool)$this->option('personal-research')),
   'calendar'=>$r->calendar($owner,(string)$this->option('reference'),(string)$this->option('from'),(string)$this->option('to')),
   'universe'=>$r->universe($owner,(string)$this->option('to')),
   default=>throw new \InvalidArgumentException('II_HISTORY_ACTION')
  };
  $this->line(json_encode($result,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_HISTORICAL_DATA_FAILED');return 1;}
})->purpose('Read unified local histories and acquire pinned market reference archives');

Artisan::command('ii:global-bulk-history {action : seed|enable|disable|tick|read|status|scheduled} {--user=} {--group=all} {--candidate=} {--rights-reference=}',function(){
 try{
  $s=app(\App\Services\BulkMarketArchive::class);$action=$this->argument('action');
  if($action==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_bulk_market_settings')->where('enabled',true)->pluck('user_id') as $owner)
    if(app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))$this->line(json_encode($s->tick((int)$owner),JSON_THROW_ON_ERROR));
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_BULK_OWNER');
  if(in_array($action,['enable','disable'],true)){
   $s->configure($owner,$action==='enable',(string)$this->option('rights-reference'));$r=['status'=>'CONFIGURED'];
  }else $r=match($action){
   'seed'=>$s->seed($owner,(string)$this->option('group')),
   'tick'=>$s->tick($owner),
   'read'=>$s->read($owner,(string)$this->option('candidate')),
   'status'=>$s->status($owner),
   default=>throw new \InvalidArgumentException('II_BULK_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_GLOBAL_BULK_HISTORY_FAILED');return 1;}
})->purpose('Manage pinned historical constituent and index archive; zero-cost local research');
Schedule::command('ii:global-bulk-history scheduled')->everyFiveMinutes()->withoutOverlapping()->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_bulk_market_settings'));

Artisan::command('ii:issuer-country {action : import|search} {--user=} {--file=} {--basis=headquarters} {--country=ALL} {--query=} {--page=1} {--personal-research}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_COUNTRY_OWNER');
  if($this->argument('action')==='import'){
   $file=(string)$this->option('file');
   if(!$this->option('personal-research')||!is_file($file)||filesize($file)>5000000)throw new \InvalidArgumentException('II_COUNTRY_INPUT');
   $raw=file_get_contents($file,false,null,0,5000001);
   if(!is_string($raw))throw new \InvalidArgumentException('II_COUNTRY_INPUT');
   $r=app(\App\Services\IssuerCountryContext::class)->import($owner,$raw);
  }elseif($this->argument('action')==='search'){
   $r=app(\App\Services\GlobalCatalogWarehouse::class)->countrySearch($owner,(string)$this->option('query'),(string)$this->option('basis'),(string)$this->option('country'),(int)$this->option('page'));
  }else throw new \InvalidArgumentException('II_COUNTRY_ACTION');
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_ISSUER_COUNTRY_FAILED');return 1;}
})->purpose('Country-based equity research and owner-attested profile intake');

Artisan::command('ii:extended-market-history {action : acquire|read|inventory} {--user=} {--source=FRED} {--identity=} {--as-of=} {--refresh} {--personal-research}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_EXTENDED_OWNER');
  $s=app(\App\Services\ExtendedMarketHistory::class);$source=(string)$this->option('source');$id=(string)$this->option('identity');
  $r=match($this->argument('action')){
   'acquire'=>$this->option('personal-research')?$s->acquire($owner,$source,$id,(bool)$this->option('refresh')):throw new \InvalidArgumentException('II_EXTENDED_SCOPE'),
   'read'=>$s->read($owner,$source,$id,$this->option('as-of')),
   'inventory'=>$s->inventory($owner),
   default=>throw new \InvalidArgumentException('II_EXTENDED_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_EXTENDED_MARKET_HISTORY_FAILED');return 1;}
})->purpose('Acquire full IDX originals or cross-asset FRED series and read immutable local snapshots');

Artisan::command('ii:market-reference {action : import|read|candidate|candidates|security} {--user=} {--file=} {--kind=} {--subject=} {--from=} {--to=} {--as-of=} {--page=1} {--personal-research}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_REFERENCE_OWNER');
  $s=app(\App\Services\HistoricalMarketReferenceEvidence::class);
  $action=$this->argument('action');
  if($action==='import'){
   $file=(string)$this->option('file');
   if(!$this->option('personal-research')||!is_file($file)||filesize($file)>5000000)throw new \InvalidArgumentException('II_REFERENCE_INPUT');
   $raw=file_get_contents($file,false,null,0,5000001);
   if(!is_string($raw))throw new \InvalidArgumentException('II_REFERENCE_INPUT');
   $r=$s->import($owner,$raw);
  }else $r=match($action){
   'read'=>$s->covering($owner,(string)$this->option('kind'),(string)$this->option('subject'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'candidate'=>app(\App\Services\UnifiedHistoricalMarketData::class)->candidate($owner,(string)$this->option('subject'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'security'=>$s->securityContext($owner,(string)$this->option('subject'),(string)$this->option('from'),(string)$this->option('to'),$this->option('as-of')),
   'candidates'=>app(\App\Services\BulkMarketArchive::class)->candidates($owner,(string)$this->option('subject'),(int)$this->option('page')),
   default=>throw new \InvalidArgumentException('II_REFERENCE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_MARKET_REFERENCE_FAILED');return 1;}
})->purpose('Import reference coverage, read provenance and browse bulk market candidates');

Artisan::command('ii:extended-history-queue {action : seed|enable|activate-verified|disable|tick|status|scheduled} {--user=} {--source=FRED} {--rights-reference=} {--identities=}',function(){
 try{
  $s=app(\App\Services\ExtendedHistoryQueue::class);$a=$this->argument('action');
  if($a==='scheduled'){
   $failed=false;
   $owner=(int)\Illuminate\Support\Facades\DB::table('ii_market_feed_settings')->where('id',1)->value('user_id');
   if($owner>0&&app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner)){
    try{
     $this->line(json_encode($s->enrollPublicReferences($owner),JSON_THROW_ON_ERROR));
     $this->line(json_encode($s->enrollDividendHistory($owner),JSON_THROW_ON_ERROR));
     $this->line(json_encode($s->enrollRevenueHistory($owner),JSON_THROW_ON_ERROR));
     $this->line(json_encode(app(\App\Services\SecDailyFilingIndex::class)->collect($owner,(string)getenv('II_SEC_CONTACT')),JSON_THROW_ON_ERROR));
    }catch(\Throwable $e){
     $failed=true;
     \Illuminate\Support\Facades\Log::warning('II_PUBLIC_COLLECTION_FAILED',['exception_class'=>get_class($e)]);
     $this->error('II_PUBLIC_COLLECTION_FAILED');
    }
   }
   foreach(\Illuminate\Support\Facades\DB::table('ii_extended_history_policies')->where('enabled',true)->orderByRaw("CASE WHEN source = 'FINMIND_REVENUE' THEN 0 ELSE 1 END")->get(['user_id','source']) as $p){
    try{
     if(app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$p->user_id))$this->line(json_encode($s->tick((int)$p->user_id,$p->source),JSON_THROW_ON_ERROR));
    }catch(\Throwable $e){
     $failed=true;
     \Illuminate\Support\Facades\Log::warning('II_EXTENDED_SCHEDULE_SOURCE_FAILED',['source'=>in_array($p->source,array_merge(['IDX','FRED','ECB_EXR',\App\Services\BlsCpiSeriesSource::SOURCE,'SEC_FACTS',\App\Services\FinMindDatedRecovery::SOURCE,\App\Services\FinMindDividendHistory::SOURCE,\App\Services\FinMindRevenueHistory::SOURCE],\App\Services\ExtendedHistoryQueue::REFERENCE_SOURCES,\App\Services\ExtendedHistoryQueue::IDENTITY_SOURCES),true)?$p->source:'UNKNOWN','exception_class'=>get_class($e)]);
     $this->error('II_EXTENDED_SCHEDULE_SOURCE_FAILED');
    }
   }
   return $failed?1:0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_EXTENDED_QUEUE_OWNER');
  $source=(string)$this->option('source');
  $r=match($a){
   'seed'=>$s->seed($owner,$source,$this->option('identities')===null?null:explode(',',(string)$this->option('identities'))),
   'enable','disable'=>$s->configure($owner,$source,$a==='enable',(string)$this->option('rights-reference')),
   'activate-verified'=>$s->activateVerified($owner,$source,(string)$this->option('rights-reference'),$this->option('identities')===null?null:explode(',',(string)$this->option('identities'))),
   'tick'=>$s->tick($owner,$source),
   'status'=>$s->status($owner,$source),
   default=>throw new \InvalidArgumentException('II_EXTENDED_QUEUE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_EXTENDED_HISTORY_QUEUE_FAILED');return 1;}
})->purpose('Manage durable zero-cost historical and reference acquisition');
Schedule::command('ii:extended-history-queue scheduled')->everyFiveMinutes()->withoutOverlapping(5)->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_extended_history_policies'));

Artisan::command('ii:twse-reference-index {--user=} {--source=} {--after=0} {--limit=100}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $after=filter_var($this->option('after'),FILTER_VALIDATE_INT,['options'=>['min_range'=>0]]);
  $limit=filter_var($this->option('limit'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>100]]);
  if(!$owner||$after===false||$limit===false)throw new \InvalidArgumentException('II_TWSE_DATE_INDEX_SCOPE');
  $r=app(\App\Services\TwseReferenceDateIndex::class)->repair($owner,(string)$this->option('source'),$after,$limit);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return $r['status']==='REVIEW_REQUIRED'?1:0;
 }catch(\Throwable){$this->error('II_TWSE_DATE_INDEX_REPAIR_FAILED');return 1;}
})->purpose('Repair derived Taiwan reference date locators from verified local originals only');

Artisan::command('ii:taiwan-coverage {identity} {--user=} {--from=} {--to=} {--as-of=} {--seed}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
  $cutoff=(string)($this->option('as-of')?:now('UTC')->toDateString());
  $r=app(\App\Services\TaiwanMarketCoverage::class)->inspect($owner,(string)$this->argument('identity'),
      (string)($this->option('from')?:now('UTC')->subDays(30)->toDateString()),(string)($this->option('to')?:now('UTC')->subDay()->toDateString()),$cutoff);
  if($this->option('seed')){
   if($cutoff!==now('UTC')->toDateString())throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SEED_CURRENT_ONLY');
   $r['seed']=$r['recovery_candidates']?app(\App\Services\ExtendedHistoryQueue::class)->seed($owner,\App\Services\FinMindDatedRecovery::SOURCE,$r['recovery_candidates']):['status'=>'NO_RECOVERY_CANDIDATES','requests'=>0];
  }
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TAIWAN_COVERAGE_FAILED');return 1;}
})->purpose('Inspect observed Taiwan market dates and optionally seed exact missing-date recovery jobs without acquisition');

Artisan::command('ii:official-market-reference {action : acquire|read|issuer|compare-twse|lifecycle-history} {--user=} {--source=SEC_TICKERS} {--subject=ALL} {--identity=} {--as-of=} {--rights-reference=} {--refresh} {--page=1}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_OWNER');
  $s=app(\App\Services\OfficialMarketReferenceArchive::class);$source=(string)$this->option('source');$subject=(string)$this->option('subject');
  $r=match($this->argument('action')){
   'acquire'=>$s->acquire($owner,$source,$subject,(string)$this->option('rights-reference'),(string)getenv('II_SEC_CONTACT'),(bool)$this->option('refresh')),
   'read'=>$s->read($owner,$source,$subject,$this->option('as-of')),
   'issuer'=>$s->issuerCandidates($owner,(string)$this->option('identity'),$this->option('as-of')),
   'lifecycle-history'=>$s->lifecycleHistory($owner,$source,$subject,$this->option('identity'),$this->option('as-of'),(int)$this->option('page')),
   'compare-twse'=>$s->compareTaiwanMonth($owner,$subject,$this->option('as-of')),
   default=>throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_OFFICIAL_MARKET_REFERENCE_FAILED');return 1;}
})->purpose('Archive official SEC mappings and TWSE observed index sessions; no historical certification');

Artisan::command('ii:twse-material-notices {identity} {--user=} {--as-of=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_NOTICE_SCOPE');
  $r=app(\App\Services\TwseMaterialNotices::class)->inspect($owner,(string)$this->argument('identity'),$this->option('as-of'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TWSE_NOTICE_READ_FAILED');return 1;}
})->purpose('Read issuer material notices from the local TWSE archive without acquisition');

Artisan::command('ii:taiex-history {--user=} {--as-of=} {--page=1}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $page=filter_var($this->option('page'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
  if(!$owner||!$page)throw new \InvalidArgumentException('II_TWSE_INDEX_HISTORY_SCOPE');
  $r=app(\App\Services\OfficialMarketReferenceArchive::class)->indexHistory($owner,$this->option('as-of'),$page);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TWSE_INDEX_HISTORY_FAILED');return 1;}
})->purpose('Read local official TAIEX price-index snapshots; no benchmark or total-return admission');

Artisan::command('ii:twse-daily-diagnosis {code} {--user=} {--date=} {--as-of=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TAIWAN_DAILY_DIAGNOSIS_SCOPE');
  $r=app(\App\Services\TaiwanLocalHistory::class)->diagnoseDailyDate($owner,(string)$this->argument('code'),(string)$this->option('date'),(string)$this->option('as-of'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TAIWAN_DAILY_DIAGNOSIS_FAILED');return 1;}
})->purpose('Diagnose missing local TWSE price observations at a fixed cutoff without acquiring data');

Artisan::command('ii:temporal-evidence {--user=} {--domain=} {--source=} {--subject=} {--as-of=} {--page=1}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TEMPORAL_OWNER');
  $r=app(\App\Services\TemporalEvidence::class)->history($owner,(string)$this->option('domain'),(string)$this->option('source'),(string)$this->option('subject'),$this->option('as-of'),(int)$this->option('page'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TEMPORAL_EVIDENCE_FAILED');return 1;}
})->purpose('Read local observation timeline; no network or predictive admission');

Artisan::command('ii:release-vintage {action : acquire|read} {--user=} {--release-date=} {--as-of=} {--personal-research}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_BLS_RELEASE_OWNER');
  $date=(string)$this->option('release-date');
  $r=match($this->argument('action')){
   'acquire'=>$this->option('personal-research')?app(\App\Services\ExtendedMarketHistory::class)->acquire($owner,'BLS_CPI_RELEASE',$date):throw new \InvalidArgumentException('II_BLS_RELEASE_SCOPE'),
   'read'=>app(\App\Services\UnifiedHistoricalMarketData::class)->releaseVintage($owner,$date,(string)$this->option('as-of')),
   default=>throw new \InvalidArgumentException('II_BLS_RELEASE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_RELEASE_VINTAGE_FAILED');return 1;}
})->purpose('Acquire and read dated BLS CPI release evidence; no original-byte vintage certification');

Artisan::command('ii:pit-features {action : definitions|build|read|label|read-label|inventory} {--user=} {--identity=} {--source=} {--from=} {--to=} {--as-of=} {--release=} {--id=} {--outcome=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner||!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FEATURE_OWNER');
  $s=app(\App\Services\PointInTimeFeatureStore::class);
  $r=match($this->argument('action')){
   'definitions'=>$s->definitions(),
   'build'=>$s->build($owner,(string)$this->option('identity'),(string)$this->option('source'),(string)$this->option('from'),(string)$this->option('to'),(string)$this->option('as-of'),$this->option('release')),
   'read'=>$s->read($owner,(int)$this->option('id')),
   'label'=>$s->label($owner,(int)$this->option('id'),(string)$this->option('outcome'),(string)$this->option('as-of')),
   'read-label'=>$s->readLabel($owner,(int)$this->option('id')),
   'inventory'=>$s->inventory($owner),
   default=>throw new \InvalidArgumentException('II_FEATURE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_FEATURE_FAILED');return 1;}
})->purpose('Build immutable cutoff-scoped research features and separate matured outcome labels; no training export');

Artisan::command('ii:factor-research {action : definitions|study|readiness} {--user=} {--snapshots=} {--labels=} {--basis=exchange} {--contexts=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner||!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FACTOR_OWNER');
  $ids=function($raw){if($raw===null||$raw==='')return [];if(!preg_match('/^[1-9][0-9]{0,14}(,[1-9][0-9]{0,14}){0,499}$/D',$raw))throw new \InvalidArgumentException('II_FACTOR_IDS');return array_map('intval',explode(',',$raw));};
  $s=app(\App\Services\UnifiedFactorResearch::class);
  $r=match($this->argument('action')){
   'definitions'=>$s->definitions(),
   'study'=>$s->study($owner,$ids($this->option('snapshots')),(string)$this->option('basis'),$ids($this->option('contexts'))),
   'readiness'=>$s->evaluationReadiness($owner,$ids($this->option('snapshots')),$ids($this->option('labels'))),
   default=>throw new \InvalidArgumentException('II_FACTOR_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_FACTOR_FAILED');return 1;}
})->purpose('Local factor diagnostics over immutable feature snapshots; no model admission');

Artisan::command('ii:model-competition {action : definitions|synthetic|historical|regime|similarity|portfolio-ablation|prospective-regression|prospective-profit|sec-historical|revenue-release|revenue-calendar|revenue-current|pinned-market-comparison|finmind-depth-replay} {--scenario=signal} {--user=} {--ticker=BBCA} {--protocol=} {--series} {--as-of=} {--buy-bps=} {--sell-bps=} {--dividend-tax-pct=} {--identity=} {--price-source=PINNED_GLOBAL_ARCHIVE} {--from=} {--to=}',function(){
 try{
  $s=app(\App\Services\PredictiveModelCompetition::class);
  $r=match($this->argument('action')){
   'definitions'=>$s->definitions(),
   'synthetic'=>$s->runSynthetic((string)$this->option('scenario')),
   'historical'=>$s->runHistorical((int)$this->option('user'),(string)$this->option('ticker')),
   'regime'=>$s->runRegimeReplay((int)$this->option('user')),
   'similarity'=>$s->runSimilarityReplay((int)$this->option('user')),
   'portfolio-ablation'=>app(\App\Services\PortfolioAndDriftDiagnostics::class)->historicalOptimization((int)$this->option('user')),
   'prospective-regression'=>app(\App\Services\UnifiedFactorResearch::class)->prospectiveRegression((int)$this->option('user'),(int)$this->option('protocol'),(bool)$this->option('series')),
   'finmind-depth-replay'=>app(\App\Services\UnifiedFactorResearch::class)->taiwanFinMindReplay((int)$this->option('user'),(string)$this->option('from'),(string)$this->option('to'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps')]),
   'pinned-market-comparison'=>app(\App\Services\UnifiedFactorResearch::class)->pinnedMarketComparison((int)$this->option('user'),(string)$this->option('from'),(string)$this->option('to'),(string)$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps')]),
   'revenue-current'=>app(\App\Services\EconomicEventImpact::class)->currentRevenueCalendar((int)$this->option('user'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   'revenue-calendar'=>app(\App\Services\EconomicEventImpact::class)->revenueReleaseStudy((int)$this->option('user'),(string)$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')],true,$this->option('price-source')==='PINNED_GLOBAL_ARCHIVE'?'TWSE_MONTHLY':(string)$this->option('price-source')),
   'revenue-release'=>app(\App\Services\EconomicEventImpact::class)->revenueReleaseStudy((int)$this->option('user'),(string)$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   'sec-historical'=>app(\App\Services\UnifiedFactorResearch::class)->historicalSecRegression((int)$this->option('user'),(string)$this->option('identity'),(string)$this->option('price-source'),(string)$this->option('from'),(string)$this->option('to'),(string)$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps')]),
   'prospective-profit'=>app(\App\Services\UnifiedFactorResearch::class)->prospectiveProfit((int)$this->option('user'),(int)$this->option('protocol'),(string)$this->option('as-of'),['buy_bps'=>$this->option('buy-bps'),'sell_bps'=>$this->option('sell-bps'),'dividend_tax_pct'=>$this->option('dividend-tax-pct')]),
   default=>throw new \InvalidArgumentException('II_MODEL_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_MODEL_COMPETITION_FAILED');return 1;}
})->purpose('Deterministic synthetic competition and pinned local historical regression replay; no live prediction or trading');

Artisan::command('ii:event-impact {--user=} {--event-source=} {--subject=} {--identity=} {--price-source=} {--as-of=} {--post=3} {--benchmark=} {--benchmark-source=} {--accession=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $post=filter_var($this->option('post'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10]]);
  if(!$owner||!$post)throw new \InvalidArgumentException('II_IMPACT_SCOPE');
  $r=app(\App\Services\EconomicEventImpact::class)->study($owner,(string)$this->option('event-source'),(string)$this->option('subject'),(string)$this->option('identity'),(string)$this->option('price-source'),(string)$this->option('as-of'),$post,$this->option('benchmark'),$this->option('benchmark-source'),$this->option('accession'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_IMPACT_FAILED');return 1;}
})->purpose('Cutoff-bounded retrospective event reaction; no causal or predictive claim');

Artisan::command('ii:evidence-intelligence {action : definitions|discover|dossier|review} {--user=} {--source=} {--after=} {--refs=} {--as-of=} {--identity=} {--snapshot=} {--proposal=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner||!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_INTELLIGENCE_OWNER');
  $s=app(\App\Services\EvidenceIntelligence::class);
  $raw=(string)$this->option('refs');
  if(strlen($raw)>32768)throw new \InvalidArgumentException('II_INTELLIGENCE_REFS');
  $refs=in_array($this->argument('action'),['definitions','discover'],true)?[]:json_decode($raw,true,12,JSON_THROW_ON_ERROR);
  $snapshot=$this->option('snapshot')===null?null:filter_var($this->option('snapshot'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if($snapshot===false)throw new \InvalidArgumentException('II_INTELLIGENCE_SNAPSHOT_SCOPE');
  $r=match($this->argument('action')){
   'definitions'=>$s->definitions(),
   'discover'=>$s->discover($owner,(string)$this->option('source'),(string)$this->option('as-of'),$this->option('after')),
   'dossier'=>$s->dossier($owner,$refs,(string)$this->option('as-of'),$this->option('identity'),$snapshot),
   'review'=>$s->review($owner,$refs,(string)$this->option('as-of'),(string)$this->option('proposal'),$this->option('identity'),$snapshot),
   default=>throw new \InvalidArgumentException('II_INTELLIGENCE_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_INTELLIGENCE_FAILED');return 1;}
})->purpose('Local evidence extraction and exact claim verification; no LLM or external export');

Artisan::command('ii:local-evidence {action : import|extract|qualify-ai|analyze-ai} {--user=} {--file=} {--url=} {--publisher=} {--published=} {--rights=} {--attest-local-rights} {--id=} {--as-of=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner||!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_DOCUMENT_OWNER');
  $s=app(\App\Services\LocalEvidenceDocuments::class);
  $r=match($this->argument('action')){
   'qualify-ai'=>app(\App\Services\LocalEvidenceModelGateway::class)->qualify($owner),
   'analyze-ai'=>app(\App\Services\LocalEvidenceModelGateway::class)->document($owner,(int)$this->option('id'),(string)$this->option('as-of')),
   'extract'=>$s->extract($owner,(int)$this->option('id'),(string)$this->option('as-of')),
   'import'=>(function()use($s,$owner){
    $name=(string)$this->option('file');
    if(!$this->option('attest-local-rights')||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,95}\.txt$/D',$name)||str_contains($name,'..'))throw new \InvalidArgumentException('II_DOCUMENT_INTAKE_SCOPE');
    $root=realpath(storage_path('app/private/ii-evidence-intake'));
    $path=$root===false?false:realpath($root.DIRECTORY_SEPARATOR.$name);
    if(!$path||dirname($path)!==$root||!is_file($path)||is_link($root.DIRECTORY_SEPARATOR.$name)||filesize($path)>\App\Services\LocalEvidenceDocuments::MAX_BYTES)throw new \InvalidArgumentException('II_DOCUMENT_INTAKE_PATH');
    $raw=file_get_contents($path,false,null,0,\App\Services\LocalEvidenceDocuments::MAX_BYTES+1);
    if($raw===false)throw new \RuntimeException('II_DOCUMENT_INTAKE_READ');
    return $s->import($owner,$raw,(string)$this->option('url'),(string)$this->option('publisher'),(string)$this->option('published'),(string)$this->option('rights'),true);
   })(),
   default=>throw new \InvalidArgumentException('II_DOCUMENT_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_DOCUMENT_FAILED');return 1;}
})->purpose('Local evidence text intake, exact excerpts and synthetic-only local AI qualification');


Artisan::command('ii:validation-readiness {action : inspect|synthetic|protocol} {--user=} {--scenario=signal} {--snapshots=} {--protocol=}',function(){
 try{
  $s=app(\App\Services\ScientificValidationReadiness::class);
  $action=$this->argument('action');
  if($action==='inspect'){
   $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if(!$owner)throw new \InvalidArgumentException('II_VALIDATION_OWNER');
   $raw=$this->option('snapshots');
   $ids=null;
   if($raw!==null){
    if(!preg_match('/^[1-9][0-9]{0,14}(,[1-9][0-9]{0,14}){0,499}$/D',(string)$raw))throw new \InvalidArgumentException('II_VALIDATION_SELECTION');
    $ids=array_map('intval',explode(',',(string)$raw));
   }
   $r=$s->inspect($owner,$ids);
  }elseif($action==='protocol'){
   $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $id=filter_var($this->option('protocol'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if(!$owner||!$id)throw new \InvalidArgumentException('II_VALIDATION_PROTOCOL_SCOPE');
   $r=$s->protocolAudit($owner,$id);
  }elseif($action==='synthetic'){
   $r=$s->synthetic((string)$this->option('scenario'));
  }else throw new \InvalidArgumentException('II_VALIDATION_ACTION');
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_VALIDATION_FAILED');return 1;}
})->purpose('Read-only scientific cohort and synthetic decision/monitoring diagnostics; no admission');


Artisan::command('ii:validation-protocol {action : register|read} {--user=} {--target=} {--benchmark=} {--from=} {--to=} {--id=}',function(){
 try{
  $positive=fn($v)=>filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $owner=$positive($this->option('user'));
  if(!$owner)throw new \InvalidArgumentException('II_PROTOCOL_OWNER');
  $s=app(\App\Services\ProspectiveValidationProtocol::class);
  $r=match($this->argument('action')){
   'register'=>($target=$positive($this->option('target')))&&($benchmark=$positive($this->option('benchmark')))?$s->register($owner,$target,$benchmark,(string)$this->option('from'),(string)$this->option('to')):throw new \InvalidArgumentException('II_PROTOCOL_SCOPE'),
   'read'=>($id=$positive($this->option('id')))?$s->read($owner,$id):throw new \InvalidArgumentException('II_PROTOCOL_SCOPE'),
   default=>throw new \InvalidArgumentException('II_PROTOCOL_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_PROTOCOL_FAILED');return 1;}
})->purpose('Register or read a prospective validation plan; no prediction or trading admission');


Artisan::command('ii:shadow-ledger {action : issue|mature|report} {--user=} {--protocol=} {--snapshot=} {--outcome=} {--cutoff=} {--label=}',function(){
 try{
  $positive=fn($v)=>filter_var($v,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $owner=$positive($this->option('user'));$protocol=$positive($this->option('protocol'));
  if(!$owner||!$protocol)throw new \InvalidArgumentException('II_SHADOW_SCOPE');
  $s=app(\App\Services\ShadowOutcomeLedger::class);
  $r=match($this->argument('action')){
   'issue'=>($id=$positive($this->option('snapshot')))?$s->issue($owner,$protocol,$id,(string)$this->option('outcome')):throw new \InvalidArgumentException('II_SHADOW_SCOPE'),
   'mature'=>($id=$positive($this->option('label')))?$s->mature($owner,$protocol,(string)$this->option('cutoff'),$id):throw new \InvalidArgumentException('II_SHADOW_SCOPE'),
   'report'=>$s->report($owner,$protocol),
   default=>throw new \InvalidArgumentException('II_SHADOW_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_SHADOW_FAILED');return 1;}
})->purpose('Record and monitor prospective abstentions and actual stored raw-close outcomes; no trading');


Artisan::command('ii:portfolio-diagnostics {--scenario=stable}',function(){
 try{
  $r=app(\App\Services\PortfolioAndDriftDiagnostics::class)->portfolio((string)$this->option('scenario'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_PORTFOLIO_FAILED');return 1;}
})->purpose('Fictional two-instrument portfolio scenario diagnostic; no real recommendations');


Artisan::command('ii:twse-research {action : enable|disable|status|collect|depth-feedback|depth-status|panel-feedback|panel-status|scheduled} {--user=} {--target=} {--proxy=}',function(){
 try{
  $s=app(\App\Services\TwseResearchContinuity::class);$a=$this->argument('action');
  if($a==='scheduled'){
   $failed=false;
   foreach(\Illuminate\Support\Facades\DB::table('ii_twse_research_plans')->where('enabled',true)->pluck('user_id') as $owner){
    if(!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))continue;
    // Independent local feedback; a prospective HOLD does not suppress it.
    try{$this->line(json_encode($s->collect((int)$owner),JSON_THROW_ON_ERROR));}
    catch(\Throwable){$failed=true;$this->error('II_TWSE_RESEARCH_COLLECTION_FAILED');}
    try{
     $r=app(\App\Services\TaiwanDepthResearchFeedback::class)->refresh((int)$owner);
     $this->line(json_encode(array_intersect_key($r,array_flip(['status','receipt_id','replayed','requests','predictive_admitted','trading_authorized'])),JSON_THROW_ON_ERROR));
    }catch(\Illuminate\Contracts\Cache\LockTimeoutException){$this->line('II_DEPTH_FEEDBACK_BUSY');}
    catch(\Throwable){$failed=true;$this->error('II_DEPTH_FEEDBACK_FAILED');}
    try{
     $r=app(\App\Services\TaiwanMatchedPanelFeedback::class)->refresh((int)$owner);
     $this->line(json_encode(array_intersect_key($r,array_flip(['status','receipt_id','receipt_created','requests','predictive_admitted','trading_authorized'])),JSON_THROW_ON_ERROR));
    }catch(\Illuminate\Contracts\Cache\LockTimeoutException){$this->line('II_MATCHED_PANEL_BUSY');}
    catch(\Throwable){$failed=true;$this->error('II_MATCHED_PANEL_FEEDBACK_FAILED');}
   }
   return $failed?1:0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_RESEARCH_OWNER');
  $r=match($a){
   'enable'=>$s->enable($owner,(string)$this->option('target'),(string)$this->option('proxy')),
   'disable'=>$s->disable($owner),
   'status'=>$s->status($owner),
   'collect'=>$s->collect($owner),
   'depth-feedback'=>app(\App\Services\TaiwanDepthResearchFeedback::class)->refresh($owner),
   'depth-status'=>app(\App\Services\TaiwanDepthResearchFeedback::class)->status($owner),
   'panel-feedback'=>app(\App\Services\TaiwanMatchedPanelFeedback::class)->refresh($owner),
   'panel-status'=>app(\App\Services\TaiwanMatchedPanelFeedback::class)->status($owner),
   default=>throw new \InvalidArgumentException('II_TWSE_RESEARCH_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TWSE_RESEARCH_FAILED');return 1;}
})->purpose('Owner-opted local prospective research collection without external requests');
Schedule::command('ii:twse-research scheduled')->everyThirtyMinutes()->withoutOverlapping()->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_twse_research_plans'));


Artisan::command('ii:ecb-source-health {--user=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_ECB_HEALTH_OWNER');
  $this->line(json_encode(app(\App\Services\EcbSourceHealth::class)->inspect($owner),JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_ECB_HEALTH_FAILED');return 1;}
})->purpose('Read local ECB source freshness, integrity and queue status; no requests');


Artisan::command('ii:event-clusters {--user=} {--as-of=} {--days=7}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $days=filter_var($this->option('days'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>30]]);
  if(!$owner||!$days)throw new \InvalidArgumentException('II_EVENT_CLUSTER_SCOPE');
  $r=app(\App\Services\LocalEventClusters::class)->report($owner,(string)($this->option('as-of')?:now('UTC')->toDateString()),$days);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_EVENT_CLUSTER_FAILED');return 1;}
})->purpose('Bounded local event headline groups at exclusive UTC cutoff, no network or AI');


Artisan::command('ii:economic-continuity {action : enable|disable|status|tick|scheduled} {--user=}',function(){
 try{
  $s=app(\App\Services\EconomicEventContinuity::class);$a=$this->argument('action');
  if($a==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_economic_continuity_policies')->where('enabled',true)->pluck('user_id') as $owner){
    if(!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))continue;
    $this->line(json_encode($s->tick((int)$owner,'SCHEDULED_COMMAND'),JSON_THROW_ON_ERROR));
   }
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_ECON_CONTINUITY_OWNER');
  $r=match($a){
   'enable'=>$s->configure($owner,true),
   'disable'=>$s->configure($owner,false),
   'status'=>$s->status($owner),
   'tick'=>$s->tick($owner),
   default=>throw new \InvalidArgumentException('II_ECON_CONTINUITY_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable $e){$this->error('II_ECON_CONTINUITY_FAILED');return 1;}
})->purpose('Opt-in recurring reviewed economic notices; one eligible feed per tick');
// Single owner, one eligible feed, inner 180s lock and durable provider lease.
Schedule::command('ii:economic-continuity scheduled')->everyFiveMinutes()->withoutOverlapping(5)->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_economic_continuity_policies'));


Artisan::command('ii:news-discovery {action : enable|disable|status|tick|scheduled} {--user=}',function(){
 try{
  $s=app(\App\Services\NewsSourceDiscovery::class);$a=$this->argument('action');
  if($a==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_news_discovery_policies')->where('enabled',true)->pluck('user_id') as $owner){
    if(!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))continue;
    $this->line(json_encode($s->tick((int)$owner),JSON_THROW_ON_ERROR));
   }
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_DISCOVERY_OWNER');
  $r=match($a){
   'enable'=>$s->configure($owner,true),
   'disable'=>$s->configure($owner,false),
   'status'=>$s->status($owner),
   'tick'=>$s->tick($owner),
   default=>throw new \InvalidArgumentException('II_DISCOVERY_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_DISCOVERY_FAILED');return 1;}
})->purpose('Discover metadata from exact reviewed directory; never fetch or admit candidates');
// Single owner, one bounded directory read, inner 120s lock and durable provider lease.
Schedule::command('ii:news-discovery scheduled')->hourly()->withoutOverlapping(5)->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_news_discovery_policies'));


Artisan::command('ii:news-qualification {--user=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_DISCOVERY_OWNER');
  $r=app(\App\Services\NewsCandidateQualification::class)->inspect($owner);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_NEWS_QUALIFICATION_FAILED');return 1;}
})->purpose('Local-only candidate qualification against existing transport and evidence; no new permission');


Artisan::command('ii:issuer-profile {identity} {--user=} {--as-of=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_ISSUER_PROFILE_OWNER');
  $r=app(\App\Services\IssuerReferenceProfiles::class)->inspect($owner,(string)$this->argument('identity'),$this->option('as-of'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_ISSUER_PROFILE_FAILED');return 1;}
})->purpose('Read source-specific issuer industry and registration evidence, not historical identity');


Artisan::command('ii:integrated-event-research {--user=} {--cluster=} {--identity=} {--price-source=} {--as-of=} {--days=7} {--post=3} {--benchmark=} {--benchmark-source=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_INTEGRATED_EVENT_OWNER');
  $r=app(\App\Services\IntegratedEventResearch::class)->report($owner,(string)$this->option('cluster'),(string)$this->option('identity'),(string)$this->option('price-source'),(string)$this->option('as-of'),(int)$this->option('days'),(int)$this->option('post'),$this->option('benchmark'),$this->option('benchmark-source'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_INTEGRATED_EVENT_RESEARCH_FAILED');return 1;}
})->purpose('Join local cluster, evidence dossier and separate publication-window studies; no causal claim');


Artisan::command('ii:pit-context {action : build|read} {--user=} {--snapshot=} {--refs=} {--id=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_PIT_CONTEXT_OWNER');
  $s=app(\App\Services\UnifiedPitContext::class);
  $r=match($this->argument('action')){
   'build'=>$s->build($owner,(int)$this->option('snapshot'),$this->option('refs')===null?[]:json_decode((string)$this->option('refs'),true,16,JSON_THROW_ON_ERROR)),
   'read'=>$s->read($owner,(int)$this->option('id')),
   default=>throw new \InvalidArgumentException('II_PIT_CONTEXT_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_PIT_CONTEXT_FAILED');return 1;}
})->purpose('Build immutable cutoff-bound research context linked to an existing PIT snapshot');


Artisan::command('ii:decision-research {action : synthetic|readiness} {--scenario=signal} {--user=} {--protocol=}',function(){
 try{
  $s=app(\App\Services\PortfolioAndDriftDiagnostics::class);
  $a=$this->argument('action');
  if($a==='synthetic')$r=$s->decisionReview((string)$this->option('scenario'));
  elseif($a==='readiness'){
   $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   $protocol=$this->option('protocol')===null?null:filter_var($this->option('protocol'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
   if(!$owner||$protocol===false)throw new \InvalidArgumentException('II_DECISION_SCOPE');
   $r=$s->decisionReadiness($owner,$protocol);
  }else throw new \InvalidArgumentException('II_DECISION_ACTION');
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_DECISION_FAILED');return 1;}
})->purpose('Synthetic risk-constrained decisions and real-data admission readiness; no trade recommendations');


Artisan::command('ii:shadow-continuity {action : enable|disable|status|tick|scheduled} {--user=} {--protocol=}',function(){
 try{
  $s=app(\App\Services\ShadowResearchContinuity::class);$action=$this->argument('action');
  if($action==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_shadow_continuity_policies')->where('enabled',true)->get(['user_id','protocol_id']) as $p){
    if(!app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$p->user_id))continue;
    $this->line(json_encode($s->tick((int)$p->user_id,(int)$p->protocol_id),JSON_THROW_ON_ERROR));
   }
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  $id=filter_var($this->option('protocol'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner||!$id)throw new \InvalidArgumentException('II_SHADOW_CONTINUITY_SCOPE');
  $r=match($action){
   'enable'=>$s->configure($owner,$id,true),'disable'=>$s->configure($owner,$id,false),
   'status'=>$s->status($owner,$id),'tick'=>$s->tick($owner,$id),
   default=>throw new \InvalidArgumentException('II_SHADOW_CONTINUITY_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_SHADOW_CONTINUITY_FAILED');return 1;}
})->purpose('Opt-in prospective shadow abstention and exact local outcome monitoring');
Schedule::command('ii:shadow-continuity scheduled')->everyThirtyMinutes()->withoutOverlapping()->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_shadow_continuity_policies'));


Artisan::command('ii:case-monitor {action : enable|disable|status|tick|scheduled|history} {--user=} {--case=}',function(){
 try{
  $s=app(\App\Services\InvestorCaseMonitorContinuity::class);$a=$this->argument('action');
  if($a==='scheduled'){
   foreach(\Illuminate\Support\Facades\DB::table('ii_case_monitor_policies')->where('enabled',true)->pluck('user_id') as $owner){
    if(app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)$owner))$this->line(json_encode($s->tick((int)$owner,'SCHEDULED_COMMAND'),JSON_THROW_ON_ERROR));
   }
   return 0;
  }
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_CASE_MONITOR_OWNER');
  $r=match($a){
   'enable'=>$s->configure($owner,true),
   'disable'=>$s->configure($owner,false),
   'status'=>$s->status($owner),
   'tick'=>$s->tick($owner),
   'history'=>$s->history($owner,(string)$this->option('case')),
   default=>throw new \InvalidArgumentException('II_CASE_MONITOR_ACTION')
  };
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_CASE_MONITOR_FAILED');return 1;}
})->purpose('Opt-in daily local saved-case evidence checks and immutable receipt history');
Schedule::command('ii:case-monitor scheduled')->everyFiveMinutes()->withoutOverlapping(5)->when(fn()=>\Illuminate\Support\Facades\Schema::hasTable('ii_case_monitor_policies'));

Artisan::command('ii:product-readiness {--user=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_FINAL_READINESS_OWNER');
  $r=app(\App\Services\IntegratedProductReadiness::class)->inspect($owner);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error('II_FINAL_READINESS_FAILED');return 1;}
})->purpose('Read-only integrated local acceptance inventory; never grants model admission');


Artisan::command('ii:twse-income {identity} {--user=} {--as-of=} {--history} {--page=1} {--basis}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_INCOME_OWNER');
  $page=filter_var($this->option('page'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
  if(!$page||(!$this->option('history')&&$page!==1))throw new \InvalidArgumentException('II_TWSE_INCOME_PAGE');
  if($this->option('basis')&&$this->option('history'))throw new \InvalidArgumentException('II_TWSE_INCOME_BASIS_SCOPE');
  $r=$this->option('history')
   ?app(\App\Services\OfficialMarketReferenceArchive::class)->incomeHistory($owner,(string)$this->argument('identity'),$this->option('as-of'),$page)
   :app(\App\Services\TwseIncomeEvidence::class)->inspect($owner,(string)$this->argument('identity'),$this->option('as-of'));
  if($this->option('basis'))$r['basis_review']=app(\App\Services\TwseIncomeBasisReview::class)->inspect($r);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TWSE_INCOME_FAILED');return 1;}
})->purpose('Read current Taiwan reported-period income evidence from local verified archive');


Artisan::command('ii:prospective-pair {target} {benchmark} {--user=} {--source=TWSE_DAILY} {--store}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_PAIR_OWNER');
  $r=app(\App\Services\ProspectivePairBootstrap::class)->run($owner,(string)$this->argument('target'),(string)$this->argument('benchmark'),(string)$this->option('source'),(bool)$this->option('store'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));return 0;
 }catch(\Throwable $e){$this->error(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_PAIR_FAILED');return 1;}
})->purpose('Preview or explicitly store a current cutoff comparable research pair; no model admission');


Artisan::command('ii:twse-revenue {identity} {--user=} {--as-of=}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_REVENUE_OWNER');
  $r=app(\App\Services\TwseMonthlyRevenueEvidence::class)->inspect($owner,(string)$this->argument('identity'),$this->option('as-of'));
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TWSE_REVENUE_FAILED');return 1;}
})->purpose('Read local issuer monthly revenue pilot; no valuation or prediction admission');

Artisan::command('ii:twse-balance {identity} {--user=} {--as-of=} {--history} {--page=1} {--basis}',function(){
 try{
  $owner=filter_var($this->option('user'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
  if(!$owner)throw new \InvalidArgumentException('II_TWSE_BALANCE_OWNER');
  $page=filter_var($this->option('page'),FILTER_VALIDATE_INT,['options'=>['min_range'=>1,'max_range'=>10000]]);
  if(!$page||(!$this->option('history')&&$page!==1))throw new \InvalidArgumentException('II_TWSE_BALANCE_PAGE');
  if($this->option('basis')&&$this->option('history'))throw new \InvalidArgumentException('II_TWSE_BALANCE_BASIS_SCOPE');
  $r=$this->option('history')
   ?app(\App\Services\OfficialMarketReferenceArchive::class)->balanceHistory($owner,(string)$this->argument('identity'),$this->option('as-of'),$page)
   :app(\App\Services\TwseBalanceEvidence::class)->inspect($owner,(string)$this->argument('identity'),$this->option('as-of'));
  if($this->option('basis'))$r['basis_review']=app(\App\Services\TwseBalanceBasisReview::class)->inspect($r);
  $this->line(json_encode($r,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR));return 0;
 }catch(\Throwable){$this->error('II_TWSE_BALANCE_FAILED');return 1;}
})->purpose('Read verified local reported balance sheet observation; no valuation admission');
