<?php
/** Real-source acceptance only in the isolated existing GitHub Actions job.
 * No production data, account, secrets, automatic retry, or billing.
 * Report actual transport outcome separately from code CI success. */
use App\Services\CorporateLifecycleSources;
use App\Services\EcbReferenceRates;
use App\Services\ExtendedHistoryQueue;
use App\Services\ExtendedMarketHistory;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseTradingSchedule;
use Illuminate\Support\Facades\DB;

if (!app()->environment('testing') || getenv('GITHUB_ACTIONS') !== 'true' ||
    config('database.default') !== 'sqlite' ||
    !is_string(getenv('DB_DATABASE')) ||
    !str_starts_with(realpath(getenv('DB_DATABASE')) ?: '', '/tmp/') ||
    realpath(config('database.connections.sqlite.database')) !== realpath(getenv('DB_DATABASE'))) {
    throw new RuntimeException('II_LIVE_PILOT_ISOLATION');
}
$owner=(int) DB::table('ii_market_feed_settings')->value('user_id');
if ($owner<1 || !app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
    throw new RuntimeException('II_LIVE_PILOT_OWNER');
}
$archive=app(OfficialMarketReferenceArchive::class);
$history=app(ExtendedMarketHistory::class);
$queue=app(ExtendedHistoryQueue::class);
$receipt=function(string $source,string $status,array $detail):void{
    echo 'II_GAP01_LIVE_PILOT '.json_encode(['source'=>$source,'acceptance'=>$status]+$detail,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES).PHP_EOL;
};
$continuity=function(string $source,string $rights,?array $ids,string $sha)use($owner,$queue,$receipt):void{
    $activation=$queue->activateVerified($owner,$source,$rights,$ids);
    if($activation['status']!=='VERIFIED_SCOPE_ACTIVATED'||$activation['requests']!==0)throw new RuntimeException('II_LIVE_CONTINUITY_ACTIVATION');
    $r=$queue->tick($owner,$source);
    $status=$queue->status($owner,$source);
    if($r['status']!=='ALREADY_STORED'||$r['requests']!==0||$r['source_sha256']!==$sha||
        !$status['enabled']||($status['jobs']['STORED']??0)!=1||!$status['next_due_at'])throw new RuntimeException('II_LIVE_CONTINUITY_REUSE');
    $queue->configure($owner,$source,false);
    if($queue->tick($owner,$source)['status']!=='DISABLED')throw new RuntimeException('II_LIVE_CONTINUITY_DISABLE');
    $receipt($source.($ids?':'.implode(',',$ids):''),'CONTINUITY_REUSE_VERIFIED',['source_sha256'=>$sha,'next_due_at'=>$status['next_due_at'],'requests'=>0,'disabled_after_check'=>true,'trading_authorized'=>false]);
};
foreach ([
    'TWSE_LISTINGS'=>CorporateLifecycleSources::TWSE_RIGHTS['TWSE_LISTINGS'],
    TwseTradingSchedule::SOURCE=>TwseTradingSchedule::RIGHTS,
] as $source=>$rights) {
    $result=$archive->acquire($owner,$source,'ALL',$rights);
    if($result['status']!=='STORED'){
        $receipt($source,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','failure_stage','requests','next_at'])));
        continue;
    }
    $r=$archive->read($owner,$source,'ALL');
    if(!$r||$r['source_sha256']!==$result['source_sha256']||$r['rights_reference']!==$rights||
        !$r['temporal_observation_recorded']||$result['requests']!==1||
        $archive->read($owner,$source,'ALL',now('UTC')->toDateString())!==null||
        $archive->acquire($owner,$source,'ALL',$rights)['requests']!==0||
        $queue->status($owner,$source)['enabled'])throw new RuntimeException('II_LIVE_REFERENCE_PARITY');
    if($r['observations']<1){$receipt($source,'EMPTY_NO_PILOT_ADMISSION',['observations'=>0,'source_sha256'=>$r['source_sha256']]);continue;}
    if($source==='TWSE_LISTINGS'){
        foreach($r['rows'] as $row)if($row['effective_date']!==null||$row['historical_security_id']!==null||$row['executed_verified']!==false)throw new RuntimeException('II_LIVE_LISTING_BOUNDARY');
    }
    $receipt($source,'SOURCE_ARCHIVE_VERIFIED',['observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at'],'historical_identity_verified'=>false,'calendar_complete_verified'=>false,'trading_authorized'=>false]);
    $continuity($source,$rights,null,$r['source_sha256']);
}
$source=EcbReferenceRates::SOURCE;$id='CNY';
if(getenv('II_PROBE_ECB_CNY')!=='true'){
    $receipt($source.':'.$id,'NOT_RUN_PROVIDER_REVIEW',['requests'=>0]);
}else{
$result=$history->acquire($owner,$source,$id);
if($result['status']!=='STORED'){
    $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','failure_stage','http_status','next_at'])));
}else{
    $r=$history->read($owner,$source,$id);
    if(!$r||$result['requests']!==1||$r['observations']<1||$r['source_sha256']!==$result['source_sha256']||
        $r['metadata']['units']!=='CNY per EUR'||$r['metadata']['rights_reference']!==EcbReferenceRates::RIGHTS||
        !$r['temporal_observation_recorded']||$r['predictive_admitted']!==false||
        $history->read($owner,$source,$id,now('UTC')->toDateString())!==null||
        $history->acquire($owner,$source,$id)['requests']!==0||
        $queue->seed($owner,$source,[$id])['inserted']!==1||
        $queue->status($owner,$source)['enabled'])throw new RuntimeException('II_LIVE_ECB_PARITY');
    $receipt($source.':'.$id,'SOURCE_ARCHIVE_VERIFIED',['observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at'],'latest_date'=>$r['rows'][array_key_last($r['rows'])]['date'],'predictive_admitted'=>false,'trading_authorized'=>false]);
    $continuity($source,EcbReferenceRates::RIGHTS,[$id],$r['source_sha256']);
}
}
// Separate official API service and data concept. Never substitute this
// revised series for the dated release or retry the denied archive here.
$source=\App\Services\BlsCpiSeriesSource::SOURCE;$id='CUUR0000SA0';
$result=$history->acquire($owner,$source,$id);
if($result['status']!=='STORED'){
    $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','failure_stage','http_status','next_at'])));
}else{
    $r=$history->read($owner,$source,$id);
    if(!$r||$r['observations']<1||$r['source_sha256']!==$result['source_sha256']||
        $r['metadata']['seasonal_basis']!=='NOT_SEASONALLY_ADJUSTED'||!$r['temporal_observation_recorded']||
        $r['publication_vintage_verified']!==false||$r['predictive_admitted']!==false||
        $history->read($owner,$source,$id,now('UTC')->toDateString())!==null||
        $history->acquire($owner,$source,$id)['requests']!==0)throw new RuntimeException('II_LIVE_BLS_SERIES_PARITY');
    $missing=array_column($r['missing_observations'],null,'date');
    if(array_intersect(array_keys($missing),array_column($r['rows'],'date')))throw new RuntimeException('II_LIVE_BLS_MISSING_PARITY');
    if($r['rows'][0]['date']<'2025-10-01'&&end($r['rows'])['date']>'2025-10-01'&&!isset($missing['2025-10-01']))throw new RuntimeException('II_LIVE_BLS_KNOWN_GAP_UNVERIFIED');
    $receipt($source.':'.$id,'SOURCE_ARCHIVE_VERIFIED',['observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at'],'latest_date'=>end($r['rows'])['date'],'missing_dates'=>array_keys($missing),'missing_observations'=>$r['missing_observations'],'publication_vintage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
    $continuity($source,\App\Services\BlsCpiSeriesSource::RIGHTS,[$id],$r['source_sha256']);
}
// Positive sample independently reported in SEC Form N-PORT filings.
// Prior documentation sample returned no match; retain that as a negative receipt.
$source=\App\Services\GleifIsinIssuerSource::SOURCE;$id='DE0007164600';$rights=\App\Services\GleifIsinIssuerSource::RIGHTS;
$result=$archive->acquire($owner,$source,$id,$rights);
if($result['status']!=='STORED'){
    $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','failure_stage','next_at'])));
}else{
    $r=app(\App\Services\GleifIsinIssuerSource::class)->inspect($owner,$id);
    if($r['source_sha256']!==$result['source_sha256']||$r['historical_identity_verified']!==false||$archive->read($owner,$source,$id,now('UTC')->toDateString())!==null||$archive->acquire($owner,$source,$id,$rights)['requests']!==0)throw new RuntimeException('II_LIVE_GLEIF_PARITY');
    $expected='529900D6BF99LW9R2E68';
    $matched=count($r['rows'])===1&&$r['rows'][0]['lei']===$expected;
    $receipt($source.':'.$id,$matched?'SOURCE_ARCHIVE_VERIFIED':($r['rows']?'MAPPING_REVIEW_REQUIRED':'EMPTY_NO_MAPPING_ADMISSION'),['observations'=>count($r['rows']),'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['observed_at'],'mapping_status'=>$r['status'],'reported_leis'=>array_column($r['rows'],'lei'),'expected_lei'=>$expected,'expected_relation_matched'=>$matched,'change_review_status'=>$r['change_review']['status'],'distinct_content_versions'=>$r['change_review']['distinct_content_versions'],'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
    if($matched)$continuity($source,$rights,[$id],$r['source_sha256']);
}
// Original exact XNAS scope returned no match. Test documented US composite
// separately, never substitute it for the MIC or automatically retry.
$source=\App\Services\OpenFigiPairSource::SOURCE;$id='AAPL@US:US0378331005';$rights=\App\Services\OpenFigiPairSource::RIGHTS;
$result=$archive->acquire($owner,$source,$id,$rights);
if($result['status']!=='STORED'){
    $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','failure_stage','next_at'])));
}else{
    $r=app(\App\Services\OpenFigiPairSource::class)->inspect($owner,$id);
    if($r['source_sha256']!==$result['source_sha256']||$r['historical_identity_verified']!==false||$archive->read($owner,$source,$id,now('UTC')->toDateString())!==null||$archive->acquire($owner,$source,$id,$rights)['requests']!==0)throw new RuntimeException('II_LIVE_OPENFIGI_PARITY');
    $receipt($source.':'.$id,$r['status']==='CURRENT_COMPOSITE_PAIR_CORROBORATED'?'COMPOSITE_PAIR_VERIFIED':'MAPPING_REVIEW_REQUIRED',['query_scope'=>$r['query_scope'],'mapping_status'=>$r['status'],'ticker_candidate_count'=>$r['ticker_candidate_count'],'isin_candidate_count'=>$r['isin_candidate_count'],'ticker_lookup_status'=>$r['ticker_lookup_status'],'isin_lookup_status'=>$r['isin_lookup_status'],'shared_figis'=>$r['shared_figis'],'source_sha256'=>$r['source_sha256'],'request_sha256'=>$r['request_sha256'],'observed_at'=>$r['observed_at'],'change_review_status'=>$r['change_review']['status'],'distinct_content_versions'=>$r['change_review']['distinct_content_versions'],'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
    if($r['status']==='CURRENT_COMPOSITE_PAIR_CORROBORATED')$continuity($source,$rights,[$id],$r['source_sha256']);
}
// One exact missing historical date, using the real latest TWSE identity
// already stored by this isolated job. No synthetic listing or price input,
// no token, no all-symbol query and no automatic repeat after a failure.
$source=\App\Services\FinMindDatedRecovery::SOURCE;$id='2330:2026-12-03';$day='2026-12-03';
if(getenv('II_PROBE_FINMIND_DATED')!=='true'){
    $receipt($source.':'.$id,'NOT_RUN_PRIOR_RECEIPT',['requests'=>0]);
}elseif(now('UTC')->toDateString()<=$day){
    $receipt($source.':'.$id,'NOT_RUN_DATE_NOT_HISTORICAL',['requests'=>0]);
}else{
    $dated=app(\App\Services\FinMindDatedRecovery::class);
    $result=$dated->acquire($owner,$id,false);
    if($result['status']!=='STORED'){
        $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests'])));
    }else{
        $local=$history->read($owner,$source,$id);
        $series=$dated->series($owner,'2330',$day,$day,null);
        if(!$local||$result['requests']!==1||!$local['temporal_observation_recorded']||
            $local['source_sha256']!==$result['source_sha256']||$local['observations']!==1||
            array_column($series['rows'],'date')!==[$day]||
            $history->read($owner,$source,$id,now('UTC')->toDateString())!==null||
            $dated->acquire($owner,$id,false)['requests']!==0||
            $queue->status($owner,$source)['enabled'])throw new RuntimeException('II_LIVE_FINMIND_DATED_PARITY');
        $receipt($source.':'.$id,'SOURCE_ARCHIVE_VERIFIED',['observations'=>1,'date'=>$day,'source_sha256'=>$local['source_sha256'],'observed_at'=>$local['acquired_at'],'replay_requests'=>0,'separate_provider_series'=>true,'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
    }
}
// First actual dividend source acceptance; use existing isolated scheduler.
$source=\App\Services\TwseDividendDistributions::SOURCE;
$queue->enrollPublicReferences($owner);
$result=$queue->tick($owner,$source);
if($result['status']==='STORED'){
    $r=$archive->read($owner,$source,'ALL');
    if(!$r||$r['source_sha256']!==$result['source_sha256']||!$r['temporal_observation_recorded']||$r['observations']<1)throw new RuntimeException('II_LIVE_DIVIDEND_PARITY');
    $issuer=app(\App\Services\TwseDividendDistributions::class)->inspect($owner,'2330@XTAI');
    $receipt($source,'SOURCE_ARCHIVE_VERIFIED',['observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'tsmc_decisions'=>count($issuer['rows']),'payment_verified'=>false,'trading_authorized'=>false]);
}else $receipt($source,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','next_at'])));
// Single bounded revenue probe, replacing repeated prior dividend pilot
// for this revision. No contact credential, paid request or cooldown reset.
$source=\App\Services\FinMindRevenueHistory::SOURCE;$id='2330';
if(getenv('II_PROBE_FINMIND_REVENUE')!=='true'){
    $receipt($source.':'.$id,'NOT_RUN_PRIOR_RECEIPT',['requests'=>0]);
}else{
$result=$history->acquire($owner,$source,$id);
if($result['status']==='STORED'){
    $local=$history->read($owner,$source,$id);
    $v=app(\App\Services\FinMindRevenueHistory::class)->inspect($owner,$id);
    if(!$local||!$local['temporal_observation_recorded']||$v['source_sha256']!==$result['source_sha256']||
        $history->read($owner,$source,$id,now('UTC')->toDateString())!==null||$history->acquire($owner,$source,$id)['requests']!==0||
        $v['predictive_admitted']||$v['official_publication_vintage_verified'])throw new RuntimeException('II_LIVE_FINMIND_REVENUE_PARITY');
    $receipt($source.':'.$id,$v['rows']?'SOURCE_ARCHIVE_VERIFIED':'EMPTY_OR_CONFLICTING',['observations'=>$local['observations'],'usable_periods'=>count($v['rows']),
        'first_period'=>$v['rows'][0]['period']??null,'latest_period'=>$v['rows']?end($v['rows'])['period']:null,
        'latest_row'=>$v['rows']?end($v['rows']):null,'provider_ingestion_dates'=>count(array_filter(array_column($v['rows'],'provider_ingestion_date'))),
        'conflicting_periods'=>$v['conflicting_periods'],'source_sha256'=>$v['source_sha256'],'observed_at'=>$v['locally_observed_at'],
        'official_publication_vintage_verified'=>false,'replay_requests'=>0,'trading_authorized'=>false]);
}else $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','next_at','http_status'])));
}
// The initial integrated run remains on its exact prior commit. Later
// revisions must not repeat it automatically in disposable CI databases.
if(getenv('II_PROBE_REVENUE_CALENDAR')!=='true'){
    $receipt('REVENUE_CALENDAR:2330','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
}else{
// One integrated current-archive replay of the fixed consecutive calendar.
// The three isolated prior recovery receipts remain in the state capsule.
// A single bounded session, one request per completed month, honor the
// existing 30s source cooldown; stop on any denial/failure, never retry.
$scope=\App\Services\EconomicEventImpact::revenueCalendarScope();
$last=min($scope['to'],now('Asia/Taipei')->startOfMonth()->subMonth()->format('Y-m'));
$source=app(\App\Services\TwseMonthlyHistorySource::class);
$stored=0;$requests=0;$stop=null;
for($m=new DateTimeImmutable($scope['from'].'-01');$m->format('Y-m')<=$last;$m=$m->modify('+1 month')){
    if($requests>=25)throw new RuntimeException('II_LIVE_CALENDAR_REQUEST_BOUND');
    if($requests>0)sleep(31);
    $month=$m->format('Y-m');
    $a=$source->run($owner,'2330',$month);$requests+=$a['requests'];
    if(!in_array($a['status'],['STORED','ALREADY_STORED'],true)){
        $stop=['month'=>$month]+array_intersect_key($a,array_flip(['status','reason','requests','next_attempt_at']));break;
    }
    if($source->run($owner,'2330',$month)['requests']!==0)throw new RuntimeException('II_LIVE_CALENDAR_REUSE');
    $stored++;
}
$v=app(\App\Services\EconomicEventImpact::class)->currentRevenueCalendar($owner,['buy_bps'=>10,'sell_bps'=>30]);
if($v['as_of']!==null||$v['predictive_admitted']||$v['trading_authorized']||$v['requests']!==0||count($v['rows'])!==22)throw new RuntimeException('II_LIVE_CALENDAR_BOUNDARY');
$receipt('REVENUE_CALENDAR:2330',$stop?'PARTIAL_SOURCE_HOLD':($v['coverage_summary']['post_window_ready']===22?'RETROSPECTIVE_CALENDAR_VERIFIED':'PARTIAL_PRICE_COVERAGE'),
    ['months_stored'=>$stored,'requests'=>$requests,'stop'=>$stop,'evaluated_at'=>$v['evaluated_at'],'report_sha256'=>$v['report_sha256'],
     'summary'=>$v['summary'],'coverage'=>$v['coverage_summary'],'policies'=>$v['policy_comparison'],
     'cost_sensitivity'=>$v['policy_cost_sensitivity'],
     'rows'=>array_map(fn($r)=>['period'=>$r['period'],'publication_date'=>$r['publication_date'],'yoy_pct'=>$r['yoy_pct'],
       'acceleration_pp'=>$r['yoy_acceleration_pp'],'pre'=>$r['pre_event_features'],'measurement'=>$r['measurement'],'status'=>$r['status']],$v['rows']),
     'predictive_admitted'=>false,'trading_authorized'=>false]);
}
if(getenv('II_PROBE_REVENUE_CLOSURE')==='true'&&getenv('II_PROBE_REVENUE_CALENDAR')!=='true'){
// Targeted closure-boundary acceptance only. Original integrated archive
// was disposable; no repeated 24-month acquisition on this revision.
$source=app(\App\Services\TwseMonthlyHistorySource::class);
$months=['2026-01','2026-02','2026-03'];$requests=0;$stop=null;$stored=[];
foreach($months as $month){
    if($requests>0)sleep(31);
    $a=$source->run($owner,'2330',$month);$requests+=$a['requests'];
    if(!in_array($a['status'],['STORED','ALREADY_STORED'],true)){
        $stop=['month'=>$month]+array_intersect_key($a,array_flip(['status','reason','requests','next_attempt_at']));break;
    }
    if($source->run($owner,'2330',$month)['requests']!==0)throw new RuntimeException('II_LIVE_CLOSURE_REUSE');
    $stored[]=$month;
}
$v=app(\App\Services\EconomicEventImpact::class)->currentRevenueCalendar($owner,['buy_bps'=>10,'sell_bps'=>30]);
$rows=array_values(array_filter($v['rows'],fn($x)=>in_array($x['publication_date'],['2026-02-10','2026-03-10'],true)));
if(count($rows)!==2||$v['predictive_admitted']||$v['trading_authorized'])throw new RuntimeException('II_LIVE_CLOSURE_BOUNDARY');
$verified=$rows[0]['measurement']!==null&&$rows[1]['pre_event_features']!==null;
$receipt('REVENUE_CALENDAR_CLOSURE:2330',$verified?'TARGETED_CLOSURE_REPLAY_VERIFIED':'PARTIAL_OR_HELD',
    ['months_stored'=>$stored,'requests'=>$requests,'stop'=>$stop,'evaluated_at'=>$v['evaluated_at'],
      'report_sha256'=>$v['report_sha256'],'rows'=>$rows,'predictive_admitted'=>false,'trading_authorized'=>false]);
}else{
    $receipt('REVENUE_CALENDAR_CLOSURE:2330','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
}
// Exact pre-2010 candidate; reuse existing monthly receipt, shared lock,
// quota/stop and normalization. No current-to-historical identity inference.
if(getenv('II_PROBE_FINMIND_PRE2010')==='true'){
    $source=app(\App\Services\FinMindHistoryFallback::class);
    $a=$source->run($owner,'2330','2009-12');
    if($a['status']!=='STORED'){
        $receipt('FINMIND_PRE2010:2330:2009-12','NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason'])));
    }else{
        $r=DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2330','month'=>'2009-12'])->first();
        $raw=base64_decode($r->raw_base64,true);
        if($raw===false||!hash_equals($r->source_sha256,hash('sha256',$raw))||$r->rights_reference!==\App\Services\FinMindHistoryFallback::RIGHTS||
            $a['requests']!==1||$a['trading_authorized']!==false||$source->run($owner,'2330','2009-12')['requests']!==0)throw new RuntimeException('II_FINMIND_PRE2010_PARITY');
        $rows=$source->normalize($raw,'2330','2009-12');
        if(count($rows)!==(int)$r->observations||count($rows)<1)throw new RuntimeException('II_FINMIND_PRE2010_COUNT');
        $dates=array_column($rows,'date');sort($dates,SORT_STRING);
        $receipt('FINMIND_PRE2010:2330:2009-12','SOURCE_ARCHIVE_VERIFIED',[
            'observations'=>count($rows),'first_date'=>$dates[0],'last_date'=>end($dates),'source_sha256'=>$r->source_sha256,
            'observed_at'=>$r->updated_at,'requests'=>1,'reuse_requests'=>0,'historical_identity_verified'=>false,
            'calendar_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
    }
}else{
    $receipt('FINMIND_PRE2010:2330:2009-12','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
}
// One real boundary acquisition using the scoped production policy and
// isolated queue lease (not a claim of live scheduler/owner deployment).
if(getenv('II_PROBE_FINMIND_1999')==='true'&&getenv('II_PROBE_FINMIND_PRE2010')!=='true'&&
   getenv('II_PROBE_FINMIND_REVENUE')!=='true'&&getenv('II_PROBE_FINMIND_DATED')!=='true'){
    $source=app(\App\Services\FinMindHistoryFallback::class);
    $known=array_column(app(\App\Services\GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity');
    if(!in_array('2330@XTAI',$known,true)||!in_array('0050@XTAI',$known,true)){
        $receipt('FINMIND_DEPTH:2330:1999-01','NOT_VERIFIED_IDENTITY_SCOPE',['requests'=>0]);
    }elseif(\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt('FINMIND_DEPTH:2330:1999-01','NOT_RUN_PROVIDER_STOP',['requests'=>0]);
    }else{
        $bulk=app(\App\Services\TwseBulkBackfill::class);$research=app(\App\Services\TwseResearchContinuity::class);
        $bulk->enable($owner,true);$research->enable($owner,'2330@XTAI','0050@XTAI');
        $key=['user_id'=>$owner,'code'=>'2330','month'=>'1999-01'];
        DB::table('ii_twse_bulk_jobs')->insert($key+['status'=>'RUNNING','updated_at'=>now('UTC')]);
        $a=$source->run($owner,'2330','1999-01');
        if($a['status']==='STORED'){
            $read=app(\App\Services\TaiwanLocalHistory::class)->currentFinMind($owner,'2330','1999-01-01','1999-01-31');
            $r=app(\App\Services\UnifiedFactorResearch::class)->taiwanFinMindReplay($owner,'1999-01-01','1999-01-31',['buy_bps'=>10,'sell_bps'=>30]);
            $p=app(\App\Services\HistoricalDepthPlanner::class)->taiwanArchivePlan($owner);
            if($a['requests']!==1||$source->run($owner,'2330','1999-01')['requests']!==0||
                count($read['rows'])!==$a['observations']||$r['observations']!==$a['observations']||
                $p['source_receipts_verified']!==1||$r['requests']!==0||$r['predictive_admitted']||$r['trading_authorized'])throw new RuntimeException('II_FINMIND_DEPTH_BOUNDARY_PARITY');
            DB::table('ii_twse_bulk_jobs')->where($key)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
            $receipt('FINMIND_DEPTH:2330:1999-01','SOURCE_ARCHIVE_AND_REPLAY_VERIFIED',[
                'observations'=>$r['observations'],'first_date'=>$r['first_date'],'last_date'=>$r['last_date'],
                'source_hashes'=>$r['source_hashes'],'observed_at'=>$r['locally_observed_at'],'report_sha256'=>$r['report_sha256'],
                'priority_horizon'=>$r['historical_depth_plan']['priority_horizon_observations'],'requests'=>1,'reuse_requests'=>0,
                'predictive_admitted'=>false,'trading_authorized'=>false]);
        }else{
            $receipt('FINMIND_DEPTH:2330:1999-01','NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason'])));
        }
        $research->disable($owner);$bulk->enable($owner,false);
    }
}else{
    $receipt('FINMIND_DEPTH:2330:1999-01','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
}
// New month, not another download of already accepted Jan1999/Dec2009.
// Verify real source bytes -> existing reader -> durable feedback -> reuse.
// No fake source receipts or claims about installed scheduler execution.
if(getenv('II_PROBE_FINMIND_DEPTH_FEEDBACK')==='true'&&
   getenv('II_PROBE_FINMIND_1999')!=='true'&&getenv('II_PROBE_FINMIND_PRE2010')!=='true'&&
   getenv('II_PROBE_FINMIND_REVENUE')!=='true'&&getenv('II_PROBE_FINMIND_DATED')!=='true'){
    $id='FINMIND_DEPTH_FEEDBACK:2330:2009-11';
    $known=array_column(app(\App\Services\GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity');
    if(!in_array('2330@XTAI',$known,true)||!in_array('0050@XTAI',$known,true)){
        $receipt($id,'NOT_VERIFIED_IDENTITY_SCOPE',['requests'=>0]);
    }elseif(\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt($id,'NOT_RUN_PROVIDER_STOP',['requests'=>0]);
    }else{
        $bulk=app(\App\Services\TwseBulkBackfill::class);
        $research=app(\App\Services\TwseResearchContinuity::class);
        $feedback=app(\App\Services\TaiwanDepthResearchFeedback::class);
        $source=app(\App\Services\FinMindHistoryFallback::class);
        $bulk->enable($owner,true);$research->enable($owner,'2330@XTAI','0050@XTAI');
        if($feedback->status($owner)['status']!=='MISSING_LOCAL_ARCHIVE')
            throw new RuntimeException('II_LIVE_FEEDBACK_INITIAL_SCOPE');
        $key=['user_id'=>$owner,'code'=>'2330','month'=>'2009-11'];
        DB::table('ii_twse_bulk_jobs')->insert($key+['status'=>'RUNNING','updated_at'=>now('UTC')]);
        $a=$source->run($owner,'2330','2009-11');
        if($a['status']==='STORED'){
            $raw=DB::table('ii_finmind_history_receipts')->where($key)->first();
            if(!$raw||$a['requests']!==1||$source->run($owner,'2330','2009-11')['requests']!==0)
                throw new RuntimeException('II_LIVE_FEEDBACK_ACQUISITION');
            $rows=$source->verifiedReceipt($raw,'2330','2009-11');
            DB::table('ii_twse_bulk_jobs')->where($key)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
            if($feedback->status($owner)['status']!=='RESEARCH_RECALCULATION_REQUIRED')
                throw new RuntimeException('II_LIVE_FEEDBACK_STALE');
            $r=$feedback->refresh($owner);$reuse=$feedback->refresh($owner);$current=$feedback->status($owner);
            if($r['status']!=='RESEARCH_RECEIPT_STORED'||!$r['replayed']||
                $reuse['status']!=='UNCHANGED_RESEARCH_INPUT'||$reuse['replayed']||
                $current['status']!=='CURRENT_RESEARCH_RECEIPT'||$r['receipt_id']!==$reuse['receipt_id']||
                $r['receipt_id']!==$current['receipt_id']||$r['receipt']!==$current['receipt']||
                $r['receipt']['observations']!==count($rows)||$r['receipt']['verified_months']!==1||
                count($r['receipt']['horizons'])!==4||$r['receipt']['coverage_delta']!==null||
                $r['requests']!==0||$reuse['requests']!==0||$r['predictive_admitted']||$r['trading_authorized']||
                DB::table(\App\Services\TaiwanDepthResearchFeedback::TABLE)->where('user_id',$owner)->count()!==1)
                throw new RuntimeException('II_LIVE_FEEDBACK_PARITY');
            $receipt($id,'REAL_ARCHIVE_TO_DURABLE_FEEDBACK_VERIFIED',[
                'observations'=>count($rows),'first_date'=>$r['receipt']['first_date'],'last_date'=>$r['receipt']['last_date'],
                'source_sha256'=>$raw->source_sha256,'observed_at'=>$raw->updated_at,
                'archive_manifest_sha256'=>$r['receipt']['archive_manifest_sha256'],
                'research_input_sha256'=>$r['receipt']['research_input_sha256'],
                'replay_report_sha256'=>$r['receipt']['replay_report_sha256'],'receipt_id'=>$r['receipt_id'],
                'horizons'=>$r['receipt']['horizons'],'requests'=>1,'feedback_requests'=>0,'reuse_requests'=>0,
                'reuse_replayed'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
        }else{
            $receipt($id,'NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason'])));
        }
        $research->disable($owner);$bulk->enable($owner,false);
    }
}else{
    $receipt('FINMIND_DEPTH_FEEDBACK:2330:2009-11','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
}
// Exact new overlap month with a reviewed issuer cash event. Two source
// requests maximum; no retries, prior probe replay or source expansion.
if(getenv('II_PROBE_TAIWAN_BASIS_OVERLAP')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE']),true)){
    $id='TAIWAN_BASIS_OVERLAP:2330:2010-07';
    $known=array_column(app(\App\Services\GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity');
    // Checkpoint105 received HTTP data but rejected a row. Its raw bytes
    // were not retained; do not bypass the existing 24h retry boundary
    // merely because the next isolated CI database starts empty.
    if(now('UTC')->toDateTimeString()<'2026-12-09 12:23:00'){
        $receipt($id,'NOT_RUN_PRIOR_PARSE_FAILURE_COOLDOWN',['requests'=>0,'next_attempt_at'=>'2026-12-09 12:23:00']);
    }elseif(!in_array('2330@XTAI',$known,true)||\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt($id,'NOT_RUN_IDENTITY_OR_PROVIDER_STOP',['requests'=>0]);
    }else{
        $tw=app(\App\Services\TwseMonthlyHistorySource::class);$fm=app(\App\Services\FinMindHistoryFallback::class);
        $a=$tw->run($owner,'2330','2010-07');$requests=$a['requests'];
        if(!in_array($a['status'],['STORED','ALREADY_STORED'],true)){
            $receipt($id,'NOT_VERIFIED_TWSE',['requests'=>$requests,'source_status'=>$a['status'],'reason'=>$a['reason']??null]);
        }else{
            $b=$fm->run($owner,'2330','2010-07');$requests+=$b['requests'];
            if(!in_array($b['status'],['STORED','ALREADY_STORED'],true)){
                $receipt($id,'NOT_VERIFIED_FINMIND',['requests'=>$requests,'source_status'=>$b['status'],'reason'=>$b['reason']??null]);
            }else{
                $s=app(\App\Services\TaiwanMonthlyBasisReview::class);
                $r=$s->inspect($owner,'2330@XTAI','2010-07');
                if($requests>2||$r['requests']!==0||$r['price_basis_verified']||$r['total_return_verified']||
                    $r['independent_corroboration_verified']||$r['predictive_admitted']||$r['trading_authorized']||
                    $r['series']['TWSE_MONTHLY']['observations']!==$a['observations']||
                    $r['series']['FINMIND']['observations']!==$b['observations']||
                    $r!==$s->inspect($owner,'2330@XTAI','2010-07')||
                    $tw->run($owner,'2330','2010-07')['requests']!==0||$fm->run($owner,'2330','2010-07')['requests']!==0)
                    throw new RuntimeException('II_LIVE_BASIS_OVERLAP_PARITY');
                $receipt($id,'REAL_SOURCE_COMPARISON_EXECUTED_NOT_BASIS_CERTIFIED',[
                    'requests'=>$requests,'reuse_requests'=>0,'review'=>$r]);
            }
        }
    }
}else $receipt('TAIWAN_BASIS_OVERLAP:2330:2010-07','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
// One new issuer/month; no TWSE monthly request, no TSMC repeat.
if(getenv('II_PROBE_FINMIND_UNIVERSE')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP']),true)){
    $id='FINMIND_UNIVERSE:2303:2009-12';$s=app(\App\Services\TaiwanHistoricalUniverse::class);
    $before=$s->inspect($owner,'2009-12-01','2009-12-31');
    if(!$before['candidates']['2303@XTAI']['current_snapshot_member']||\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt($id,'NOT_RUN_IDENTITY_OR_PROVIDER_STOP',['requests'=>0]);
    }else{
        $fm=app(\App\Services\FinMindHistoryFallback::class);$a=$fm->run($owner,'2303','2009-12');
        if($a['status']==='STORED'){
            $r=$s->inspect($owner,'2009-12-01','2009-12-31');$u=$r['candidates']['2303@XTAI'];
            if($a['requests']!==1||$fm->run($owner,'2303','2009-12')['requests']!==0||
                $u['source_observations']!==$a['observations']||$u['status']!=='SOURCE_ARCHIVE_VERIFIED_NOT_BASIS_CERTIFIED'||
                $u['production_depth_scope']||$r['new_production_dispatch_allowed']||$r['historical_universe_verified']||
                $r['predictive_admitted']||$r['trading_authorized']||$r['requests']!==0||$r['queue_writes']!==0||
                $r!==$s->inspect($owner,'2009-12-01','2009-12-31'))
                throw new RuntimeException('II_LIVE_UNIVERSE_PARITY');
            $receipt($id,'ADDITIONAL_ISSUER_SOURCE_ARCHIVE_VERIFIED_NOT_UNIVERSE_CERTIFIED',[
                'candidate'=>$u,'source_archive_candidates'=>$r['source_archive_candidates'],'report_sha256'=>$r['report_sha256'],
                'requests'=>1,'reuse_requests'=>0,'new_production_dispatch_allowed'=>false,
                'historical_universe_verified'=>false,'price_basis_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false]);
        }else $receipt($id,'NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason'])));
    }
}else $receipt('FINMIND_UNIVERSE:2303:2009-12','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
// Two distinct new Oct2009 monthly archives in one isolated owner DB.
// Do not reset the provider cooldown, replay accepted months or expand
// production scope. Wait only for the existing successful-request cooldown.
if(getenv('II_PROBE_FINMIND_MATCHED_PANEL')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP','II_PROBE_FINMIND_UNIVERSE']),true)){
    $id='FINMIND_MATCHED_PANEL:2330+2303:2009-10';$month='2009-10';
    $w=app(\App\Services\GlobalResearchWarehouse::class);
    $known=array_column($w->latestTaiwan($owner)['rows'],'identity');
    if(array_diff(['2330@XTAI','2303@XTAI','0050@XTAI'],$known)||\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt($id,'NOT_RUN_IDENTITY_OR_PROVIDER_STOP',['requests'=>0]);
    }else{
        $bulk=app(\App\Services\TwseBulkBackfill::class);$research=app(\App\Services\TwseResearchContinuity::class);
        $fm=app(\App\Services\FinMindHistoryFallback::class);$companion=app(\App\Services\TaiwanCompanionBackfill::class);
        $bulk->enable($owner,true);$research->enable($owner,'2330@XTAI','0050@XTAI');$w->watch($owner,'2303@XTAI',true);
        $key=['user_id'=>$owner,'code'=>'2330','month'=>$month];
        DB::table('ii_twse_bulk_jobs')->insert($key+['status'=>'RUNNING','updated_at'=>now('UTC')]);
        $a=$fm->run($owner,'2330',$month);
        if($a['status']!=='STORED')$receipt($id,'NOT_VERIFIED_ANCHOR',['requests'=>$a['requests'],'status'=>$a['status']]);
        else{
            DB::table('ii_twse_bulk_jobs')->where($key)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
            $plan=$companion->plan($owner);
            if($plan['next_month']!==$month)throw new RuntimeException('II_LIVE_MATCHED_COMPANION_PLAN');
            $due=DB::table('ii_finmind_history_receipts')->where($key)->value('next_attempt_at');
            $wait=$due?max(0,strtotime($due.' UTC')-time()+1):0;
            if($wait>65)throw new RuntimeException('II_LIVE_MATCHED_COOLDOWN_BOUND');
            if($wait>0)sleep($wait);
            if(\App\Services\FinMindDatedRecovery::providerStop()){
                $receipt($id,'NOT_RUN_COMPANION_PROVIDER_STOP',['requests'=>$a['requests']]);
            }else{
                $key2=['user_id'=>$owner,'code'=>'2303','month'=>$month];
                DB::table('ii_twse_bulk_jobs')->insert($key2+['status'=>'RUNNING','updated_at'=>now('UTC')]);
                $b=$fm->run($owner,'2303',$month);
                if($b['status']!=='STORED')$receipt($id,'NOT_VERIFIED_COMPANION',['requests'=>$a['requests']+$b['requests'],'status'=>$b['status']]);
                else{
                    DB::table('ii_twse_bulk_jobs')->where($key2)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
                    $s=app(\App\Services\TaiwanMatchedHistoricalPanel::class);$f=app(\App\Services\TaiwanMatchedPanelFeedback::class);
                    $r=$s->inspect($owner);$plan=$companion->plan($owner);$stored=$f->refresh($owner);$reuse=$f->refresh($owner);
                    if($a['requests']!==1||$b['requests']!==1||$r['shared_dates']<1||$r['shared_dates']!==$plan['shared_observed_dates']||
                        $r['series']['2330@XTAI']['observations']!==$a['observations']||$r['series']['2303@XTAI']['observations']!==$b['observations']||
                        $stored['status']!=='PANEL_RECEIPT_STORED'||$reuse['status']!=='UNCHANGED_PANEL_INPUT'||
                        $stored['receipt_id']!==$reuse['receipt_id']||$stored['receipt']['panel']!==$r||
                        $r['calendar_verified']||$r['price_basis_verified']||$r['predictive_admitted']||$r['trading_authorized']||
                        $stored['requests']!==0||$reuse['requests']!==0||$r['requests']!==0)
                        throw new RuntimeException('II_LIVE_MATCHED_PANEL_PARITY');
                    $receipt($id,'REAL_PAIRED_ARCHIVE_AND_COVERAGE_RECEIPT_VERIFIED_NOT_MODEL_PANEL',[
                        'requests'=>2,'local_feedback_requests'=>0,'reuse_requests'=>0,'receipt_id'=>$stored['receipt_id'],'panel'=>$r]);
                }
            }
        }
        $w->watch($owner,'2303@XTAI',false);$research->disable($owner);$bulk->enable($owner,false);
    }
}else $receipt('FINMIND_MATCHED_PANEL:2330+2303:2009-10','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
// New exact month on existing qualified TSMC scope, no TWSE monthly
// request, no repeat of accepted months or automatic retry.
if(getenv('II_PROBE_FINMIND_DISTRIBUTION_SCENARIO')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP','II_PROBE_FINMIND_UNIVERSE','II_PROBE_FINMIND_MATCHED_PANEL']),true)){
    $id='FINMIND_COMBINED_DISTRIBUTION:2330:2009-07';$month='2009-07';
    // Checkpoint122 failed after archive acquisition and terminal transition.
    // Explicit reviewed recheck only; preserve the successful-request
    // cooldown across disposable CI databases, even after a local test failure.
    if(now('UTC')->toDateTimeString()<'2026-12-08 21:43:52'){
        $receipt($id,'NOT_RUN_PRIOR_SUCCESS_COOLDOWN',['requests'=>0]);
    }else{
    $w=app(\App\Services\GlobalResearchWarehouse::class);
    $known=array_column($w->latestTaiwan($owner)['rows'],'identity');
    if(array_diff(['2330@XTAI','0050@XTAI'],$known)||\App\Services\FinMindDatedRecovery::providerStop()){
        $receipt($id,'NOT_RUN_IDENTITY_OR_PROVIDER_STOP',['requests'=>0]);
    }else{
        $bulk=app(\App\Services\TwseBulkBackfill::class);$research=app(\App\Services\TwseResearchContinuity::class);
        $bulk->enable($owner,true);$research->enable($owner,'2330@XTAI','0050@XTAI');
        $fm=app(\App\Services\FinMindHistoryFallback::class);$key=['user_id'=>$owner,'code'=>'2330','month'=>$month];
        DB::table('ii_twse_bulk_jobs')->insert($key+['status'=>'RUNNING','updated_at'=>now('UTC')]);
        $a=$fm->run($owner,'2330',$month);
        if($a['status']==='STORED'){
            // An acquisition reuse check still requires the RUNNING lease.
            $reuse=$fm->run($owner,'2330',$month);
            DB::table('ii_twse_bulk_jobs')->where($key)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
            // After terminal transition use the authenticated, read-only archive path.
            $local=app(\App\Services\TaiwanLocalHistory::class)->currentFinMind($owner,'2330','2009-07-01','2009-07-31');
            $s=app(\App\Services\TaiwanReviewedDistributionScenario::class);$costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>0];
            $r=$s->inspect($owner,$costs);
            if($a['requests']!==1||$reuse['status']!=='ALREADY_STORED'||$reuse['requests']!==0||
                $reuse['observations']!==$a['observations']||$local['requests']!==0||
                count($local['rows'])!==$a['observations']||
                array_values(array_unique(array_column($local['rows'],'source_sha256')))!==$r['source_hashes']||
                $r['observations']!==$a['observations']||$r!==$s->inspect($owner,$costs)||
                $r['total_return_verified']||$r['price_basis_verified']||
                $r['predictive_admitted']||$r['trading_authorized']||$r['requests']!==0)
                {
                    $receipt($id,'HOLD_SCENARIO_PARITY',['requests'=>$a['requests'],'archive_observations'=>$a['observations'],
                        'review_status'=>$r['status'],'review_observations'=>$r['observations'],
                        'reuse_status'=>$reuse['status'],'reuse_requests'=>$reuse['requests'],'local_observations'=>count($local['rows'])]);
                    throw new RuntimeException('II_LIVE_DISTRIBUTION_SCENARIO_PARITY');
                }
            $receipt($id,$r['status']==='CONDITIONAL_COMBINED_DISTRIBUTION_MARK_CALCULATED'?
                'REAL_ARCHIVE_CONDITIONAL_ENTITLEMENT_MARK_NOT_TOTAL_RETURN_CERTIFIED':'SOURCE_ARCHIVE_STORED_EVENT_REVIEW_HOLD',
                ['requests'=>1,'reuse_requests'=>0,'review'=>$r]);
        }else $receipt($id,'NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason'])));
        $research->disable($owner);$bulk->enable($owner,false);
    }
    }
}else $receipt('FINMIND_COMBINED_DISTRIBUTION:2330:2009-07','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
// Exact new reference endpoint only, no repeated July price acquisition.
if(getenv('II_PROBE_FINMIND_DISTRIBUTION_REFERENCE')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP','II_PROBE_FINMIND_UNIVERSE','II_PROBE_FINMIND_MATCHED_PANEL',
       'II_PROBE_FINMIND_DISTRIBUTION_SCENARIO']),true)){
    $id='FINMIND_DISTRIBUTION_REFERENCE:2330:2009-07-15';
    // Prior July price acquisition observed 2026-12-08 22:18:57 UTC.
    if(now('UTC')->toDateTimeString()<'2026-12-08 22:19:58'||\App\Services\FinMindDatedRecovery::providerStop())
        $receipt($id,'NOT_RUN_PROVIDER_COOLDOWN',['requests'=>0]);
    else{
        $s=app(\App\Services\FinMindDistributionReference::class);
        $source=\App\Services\FinMindDistributionReference::SOURCE;$key=\App\Services\FinMindDistributionReference::ID;
        // ExtendedMarketHistory is the immutable source archive for this
        // adapter, not OfficialMarketReferenceArchive used by TWSE sources.
        $a=$history->acquire($owner,$source,$key);
        if($a['status']!=='STORED')$receipt($id,'NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason','failure_stage','http_status'])));
        else{
            $r=$s->inspect($owner);$reuse=$history->acquire($owner,$source,$key);
            if($a['requests']!==1||$reuse['status']!=='ALREADY_STORED'||$reuse['requests']!==0||
                $r['source_sha256']!==$a['source_sha256']||$r['requests']!==0||$r!==$s->inspect($owner)||
                $r['price_basis_verified']||$r['total_return_verified']||$r['trading_authorized'])
                throw new RuntimeException('II_LIVE_DISTRIBUTION_REFERENCE_PARITY');
            $receipt($id,$r['reported']!==null?'REAL_SOURCE_REFERENCE_ARCHIVE_VERIFIED_NOT_BASIS_CERTIFIED':'SOURCE_REPORTED_EMPTY_NOT_NO_EVENT',
                ['requests'=>1,'reuse_requests'=>0,'review'=>$r]);
        }
    }
}else $receipt('FINMIND_DISTRIBUTION_REFERENCE:2330:2009-07-15','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
// New exact issuer/month pair. Same disposable DB, provider lock and stops.
if(getenv('II_PROBE_FINMIND_UMC_REDUCTION')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP','II_PROBE_FINMIND_UNIVERSE','II_PROBE_FINMIND_MATCHED_PANEL',
       'II_PROBE_FINMIND_DISTRIBUTION_SCENARIO','II_PROBE_FINMIND_DISTRIBUTION_REFERENCE']),true)){
    $id='FINMIND_UMC_CAPITAL_REDUCTION:2303:2007-09+10';
    if(now('UTC')->toDateTimeString()<'2026-12-08 22:26:34'||\App\Services\FinMindDatedRecovery::providerStop())
        $receipt($id,'NOT_RUN_PROVIDER_COOLDOWN',['requests'=>0]);
    else{
        $fm=app(\App\Services\FinMindHistoryFallback::class);$requests=0;$reuses=0;$months=[];
        foreach(['2007-09','2007-10'] as $month){
            if($requests>0){
                // Wait beyond the successful-request cooldown. This is not a
                // retry; the second month is a distinct qualified scope.
                sleep(61);
                if(\App\Services\FinMindDatedRecovery::providerStop())break;
            }
            $a=$fm->run($owner,'2303',$month);$requests+=$a['requests'];
            $months[$month]=['status'=>$a['status'],'requests'=>$a['requests'],'observations'=>$a['observations']??null];
            if($a['status']!=='STORED')break;
            $reuse=$fm->run($owner,'2303',$month);$reuses+=$reuse['requests'];
            if($reuse['status']!=='ALREADY_STORED'||$reuse['requests']!==0||$reuse['observations']!==$a['observations'])
                throw new RuntimeException('II_LIVE_UMC_REDUCTION_REUSE');
            $r=DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2303','month'=>$month,'status'=>'STORED'])->first();
            $months[$month]['source_sha256']=$r->source_sha256;
            $receipt($id.':'.$month,'SOURCE_MONTH_ARCHIVE_VERIFIED',$months[$month]);
        }
        $s=app(\App\Services\UmcReviewedCapitalReduction::class);$r=$s->inspect($owner);
        if($requests>2||$reuses!==0||$r['requests']!==0||$r['writes']!==0||$r['price_basis_verified']||
            $r['total_return_verified']||$r['predictive_admitted']||$r['trading_authorized']||$r!==$s->inspect($owner))
            throw new RuntimeException('II_LIVE_UMC_REDUCTION_PARITY');
        $receipt($id,$r['status']==='CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_CALCULATED'?
            'REAL_ARCHIVES_CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_NOT_TOTAL_RETURN_CERTIFIED':'SOURCE_OR_EVENT_REVIEW_HOLD',
            ['requests'=>$requests,'reuse_requests'=>$reuses,'months'=>$months,'review'=>$r]);
    }
}else $receipt('FINMIND_UMC_CAPITAL_REDUCTION:2303:2007-09+10','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
if(getenv('II_PROBE_FINMIND_TRADING_CALENDAR')==='true'&&
   !in_array('true',array_map('getenv',['II_PROBE_FINMIND_1999','II_PROBE_FINMIND_PRE2010','II_PROBE_FINMIND_REVENUE',
       'II_PROBE_FINMIND_DATED','II_PROBE_FINMIND_DEPTH_FEEDBACK','II_PROBE_REVENUE_CALENDAR','II_PROBE_REVENUE_CLOSURE',
       'II_PROBE_TAIWAN_BASIS_OVERLAP','II_PROBE_FINMIND_UNIVERSE','II_PROBE_FINMIND_MATCHED_PANEL',
       'II_PROBE_FINMIND_DISTRIBUTION_SCENARIO','II_PROBE_FINMIND_DISTRIBUTION_REFERENCE','II_PROBE_FINMIND_UMC_REDUCTION']),true)){
    $id='FINMIND_TRADING_CALENDAR:XTAI:1999-2009';
    if(now('UTC')->toDateTimeString()<'2026-12-08 22:59:12'||\App\Services\FinMindDatedRecovery::providerStop())
        $receipt($id,'NOT_RUN_PROVIDER_COOLDOWN',['requests'=>0]);
    else{
        $s=app(\App\Services\FinMindTradingCalendar::class);$source=\App\Services\FinMindTradingCalendar::SOURCE;$key=\App\Services\FinMindTradingCalendar::ID;
        $a=$history->acquire($owner,$source,$key);
        if($a['status']!=='STORED')$receipt($id,'NOT_VERIFIED',array_intersect_key($a,array_flip(['status','requests','reason','failure_stage','http_status'])));
        else{
            $r=$history->read($owner,$source,$key);$reuse=$history->acquire($owner,$source,$key);
            $review=$s->inspect($owner,'2303@XTAI','2007-09-19','2007-10-09');
            if($a['requests']!==1||$reuse['status']!=='ALREADY_STORED'||$reuse['requests']!==0||
                $r['source_sha256']!==$a['source_sha256']||!$r['temporal_observation_recorded']||
                $review['calendar_source_sha256']!==$a['source_sha256']||$review['requests']!==0||
                $review['calendar_complete_verified']||$review['predictive_admitted']||$review['trading_authorized']||
                $review!==$s->inspect($owner,'2303@XTAI','2007-09-19','2007-10-09'))
                throw new RuntimeException('II_LIVE_TRADING_CALENDAR_PARITY');
            $receipt($id,'REAL_PROVIDER_CALENDAR_ARCHIVE_VERIFIED_NOT_OFFICIAL_CALENDAR',
                ['requests'=>1,'reuse_requests'=>0,'observations'=>$r['observations'],'first_date'=>$r['first_date'],'last_date'=>$r['last_date'],'source_sha256'=>$r['source_sha256'],'review'=>$review]);
        }
    }
}else $receipt('FINMIND_TRADING_CALENDAR:XTAI:1999-2009','NOT_RUN_EXPLICIT_RECHECK_ONLY',['requests'=>0]);
echo "II_GAP01_LIVE_PILOT_BOUNDARY=PASS".PHP_EOL;
