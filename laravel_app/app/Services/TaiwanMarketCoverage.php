<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Bounded recovery planner from observed index sessions, never inferred holidays.
 * A plan is not a request. Only explicitly enabled queue jobs may acquire. */
final class TaiwanMarketCoverage
{
    public function inspect(int $owner,string $identity,string $from,string $to,string $asOf,?array $verifiedHistory=null):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^([0-9]{4})@XTAI$/D',$identity,$m)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||!UnifiedHistoricalMarketData::date($asOf)||$from>$to||$to>=$asOf||$asOf>now('UTC')->toDateString()||(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>120)throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $h=$verifiedHistory??app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$asOf);
        if($h['identity']!==$identity||$h['from']!==$from||$h['to']!==$to||$h['as_of']!==$asOf)throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $archive=app(OfficialMarketReferenceArchive::class);
        $index=[];$errors=[];
        // Retain observed index dates from archived vintages across month rollover.
        // At most 50 recent observations; incomplete history remains explicit.
        $versionsExamined=0;$totalVersions=0;
        for($page=1;$page<=10;$page++){
            $r=$archive->indexHistory($owner,$asOf,$page);
            $totalVersions=$r['total_observations'];$versionsExamined+=count($r['versions']);
            foreach($r['versions'] as $v){
                if(!($v['temporal_observation_recorded']??false))continue;
                foreach($v['rows'] as $row){
                    $d=$row['date'];
                    if($d<$from||$d>$to)continue;
                    $value=$row['values']['close'];
                    if(isset($index[$d])&&(float)$index[$d]['close']!==(float)$value)$errors[$d]='INDEX_VERSION_CONFLICT';
                    $index[$d]??=['date'=>$d,'close'=>$value,'source_sha256'=>$v['source_sha256'],'observed_at'=>$v['acquired_at']];
                }
            }
            if($page*5>=$r['total_observations'])break;
        }
        ksort($index);
        $coverage=[];$available=[];
        foreach($h['series'] as $s){
            if($s['integrity']!=='RAW_HASH_VERIFIED')continue;
            foreach($s['rows'] as $row)$available[$row['date']][]=$s['source'];
            $coverage[]=['source'=>$s['source'],'observations'=>$s['observations'],'first_date'=>$s['first_date'],'last_date'=>$s['last_date'],'missing_observed_index_dates'=>array_values(array_diff(array_keys($index),array_column($s['rows'],'date')))];
        }
        $gaps=[];$jobs=[];
        foreach($index as $date=>$v){
            if(isset($errors[$date]))continue;
            if(isset($available[$date]))continue; // Any verified local source before cutoff: do not spend quota.
            $diagnosis=app(TaiwanLocalHistory::class)->diagnoseDailyDate($owner,$m[1],$date,$asOf);
            $status=$diagnosis['status'];
            $gaps[]=['date'=>$date,'daily_status'=>$status,'index_sha256'=>$v['source_sha256'],'index_observed_at'=>$v['observed_at']];
            if(!$h['source_errors']&&$status==='NO_LOCAL_DAILY_ARCHIVE'&&$date>='2010-01-01')$jobs[]=$m[1].':'.$date;
        }
        $schedule=$archive->read($owner,TwseTradingSchedule::SOURCE,'ALL',$asOf);
        if($schedule&&($schedule['rights_reference']!==TwseTradingSchedule::RIGHTS||!$schedule['temporal_observation_recorded']))throw new \RuntimeException('II_TWSE_SCHEDULE_LINEAGE');
        return ['identity'=>$identity,'from'=>$from,'to'=>$to,'as_of'=>$asOf,'observed_index_dates'=>array_keys($index),'index_versions_examined'=>$versionsExamined,'index_total_versions'=>$totalVersions,'index_conflicts'=>$errors,'source_coverage'=>$coverage,'source_errors'=>$h['source_errors'],'uncovered_observed_dates'=>$gaps,'recovery_candidates'=>array_slice($jobs,0,50),'calendar_notice'=>$schedule?['source_sha256'=>$schedule['source_sha256'],'acquired_at'=>$schedule['acquired_at'],'entries'=>$schedule['observations'],'first_date'=>$schedule['rows'][0]['date'],'last_date'=>end($schedule['rows'])['date']]:null,'calendar_complete_verified'=>false,'historical_identity_verified'=>false,'total_return_verified'=>false,'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
