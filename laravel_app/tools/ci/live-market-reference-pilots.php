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
// A first one-symbol dividend-history probe; never bypass a shared
// FinMind cooldown or send a paid all-symbol query.
$source=\App\Services\FinMindDividendHistory::SOURCE;$id='2330';
$result=$history->acquire($owner,$source,$id);
if($result['status']==='STORED'){
    $local=$history->read($owner,$source,$id);
    if(!$local||!$local['temporal_observation_recorded']||$local['source_sha256']!==$result['source_sha256']||
        $history->read($owner,$source,$id,now('UTC')->toDateString())!==null||$history->acquire($owner,$source,$id)['requests']!==0)throw new RuntimeException('II_LIVE_FINMIND_DIVIDEND_PARITY');
    $receipt($source.':'.$id,$local['observations']?'SOURCE_ARCHIVE_VERIFIED':'EMPTY_SOURCE_REPORTED',['observations'=>$local['observations'],'source_sha256'=>$local['source_sha256'],'observed_at'=>$local['acquired_at'],'reported_payment_dates'=>count(array_filter(array_column($local['rows'],'payment_date_reported'))),'payment_verified'=>false,'replay_requests'=>0,'trading_authorized'=>false]);
}else $receipt($source.':'.$id,'NOT_VERIFIED',array_intersect_key($result,array_flip(['status','reason','requests','next_at','http_status'])));
// Bounded empirical dividend scenario on one completed historical month.
 // Use the actual latest cash-only event whose full window is in that month.
 // Preserve actual archive timestamps and never fake the system clock.
if($source===\App\Services\FinMindDividendHistory::SOURCE&&$result['status']==='STORED'){
    $eligible=[];
    $recentDates=array_values(array_unique(array_filter(array_column($local['rows'],'cash_ex_date_reported'),fn($day)=>is_string($day)&&$day<now('UTC')->toDateString())));rsort($recentDates);$recentDates=array_slice($recentDates,0,\App\Services\DividendCaptureStudy::MAX_EVENTS);
    foreach($local['rows'] as $row){
        $day=$row['cash_ex_date_reported'];
        if(!in_array($day,$recentDates,true))continue;
        if(!$day||$day>=now('UTC')->toDateString()||$row['cash_per_share_reported']<=0||$row['date_order_review']||
            $row['stock_earnings_reported']!==0.0||$row['stock_reserves_reported']!==0.0||$row['stock_ex_date_reported']!==null)continue;
        $dt=new DateTimeImmutable($day);$month=$dt->format('Y-m');
        if($month>=now('Asia/Taipei')->format('Y-m')||$dt->modify('-7 days')->format('Y-m')!==$month||$dt->modify('+14 days')->format('Y-m')!==$month)continue;
        $eligible[$day]=$month;
    }
    krsort($eligible);
    if(!$eligible){
        $receipt('DIVIDEND_CAPTURE:2330','NO_BOUNDED_MONTH_SAMPLE',['requests'=>0]);
    }else{
        $month=reset($eligible);
        $price=app(\App\Services\TwseMonthlyHistorySource::class)->run($owner,'2330',$month);
        if(!in_array($price['status'],['STORED','ALREADY_STORED'],true)){
            $receipt('DIVIDEND_CAPTURE:2330','PRICE_SOURCE_NOT_VERIFIED',['month'=>$month,'price_result'=>$price]);
        }else{
            $study=app(\App\Services\DividendCaptureStudy::class)->inspect($owner,'2330@XTAI',$local,null,['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>10]);
            $measured=array_values(array_filter($study['events'],fn($e)=>count($e['outcomes'])>0));
            if($study['predictive_admitted']||$study['trading_authorized']||$study['point_in_time_backtest']||$study['requests']!==0)throw new RuntimeException('II_LIVE_DIVIDEND_STUDY_BOUNDARY');
            $receipt('DIVIDEND_CAPTURE:2330',$measured?'RETROSPECTIVE_PRICE_WINDOW_VERIFIED':'NO_MEASURED_WINDOW',['month'=>$month,'price_result'=>$price,'events'=>$measured,'dividend_source_sha256'=>$study['dividend_source_sha256'],'archive_read_mode'=>$study['archive_read_mode'],'cost_assumptions'=>$study['cost_assumptions'],'payment_verified'=>false,'predictive_admitted'=>false,'requests'=>$price['requests']]);
        }
    }
}
echo "II_GAP01_LIVE_PILOT_BOUNDARY=PASS".PHP_EOL;
