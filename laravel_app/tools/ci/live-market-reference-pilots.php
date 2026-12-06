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
}
$source=EcbReferenceRates::SOURCE;$id='CNY';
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
}
echo "II_GAP01_LIVE_PILOT_BOUNDARY=PASS".PHP_EOL;
