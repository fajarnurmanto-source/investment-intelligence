<?php
namespace App\Services;

/** Retrospective candidate discovery from existing official delisting
 * originals, including securities absent from the current snapshot.
 * No inference of a listing interval, terminal payoff, code reuse or
 * survivorship-complete universe. Read-only, no acquisition permission. */
final class TaiwanHistoricalLifecycleUniverse
{
    private const MAX_PAGES=5;
    private const MAX_CANDIDATES=2000;
    public function inspect(int $owner,string $from='1999-01-01',string $to='2009-12-31',?string $asOf=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||
            !UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||
            $from<'1999-01-01'||$to>'2009-12-31'||
            ($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$to>=$asOf||$asOf>now('UTC')->toDateString())))
            throw new \InvalidArgumentException('II_TAIWAN_LIFECYCLE_UNIVERSE_SCOPE');
        $base=['contract'=>'II_TAIWAN_HISTORICAL_LIFECYCLE_UNIVERSE_V1','from'=>$from,'to'=>$to,'as_of_exclusive'=>$asOf,
            'scope'=>'REPORTED_DELISTING_CANDIDATES_NOT_LISTING_INTERVALS_OR_VERIFIED_TERMINAL_PAYOFFS',
            'source'=>'TWSE_DELISTINGS','total_source_observations'=>0,'source_observations_examined'=>0,
            'distinct_originals_examined'=>0,'truncated'=>false,'candidate_count'=>0,'candidates'=>[],
            'current_snapshot_context_only'=>true,'historical_identity_verified'=>false,
            'historical_universe_verified'=>false,'survivorship_bias_controlled'=>false,
            'terminal_return_verified'=>false,'total_return_verified'=>false,'new_dispatch_allowed'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'queue_writes'=>0];
        $archive=app(OfficialMarketReferenceArchive::class);$seen=[];$records=[];
        // Current membership is explicitly retrospective context, never
        // a filter and never a historical feature at an earlier cutoff.
        $current=$asOf===null?array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity'):null;
        try{
            for($page=1;$page<=self::MAX_PAGES;$page++){
                $h=$archive->lifecycleHistory($owner,'TWSE_DELISTINGS','ALL',null,$asOf,$page);
                if($page===1)$base['total_source_observations']=$h['total_observations'];
                elseif($base['total_source_observations']!==$h['total_observations'])throw new \RuntimeException('II_LIFECYCLE_UNIVERSE_CHANGED');
                foreach($h['versions'] as $v){
                    $base['source_observations_examined']++;
                    if($v['rights_reference']!==CorporateLifecycleSources::TWSE_RIGHTS['TWSE_DELISTINGS']||
                        !$v['temporal_observation_recorded'])throw new \RuntimeException('II_LIFECYCLE_UNIVERSE_LINEAGE');
                    $sha=$v['source_sha256'];
                    // Keep the earliest observed timestamp within the examined
                    // versions, not the original issuer publication time.
                    if(isset($seen[$sha]))continue;
                    $seen[$sha]=true;
                    foreach($v['rows'] as $row){
                        $date=$row['effective_date'];
                        if($date<$from||$date>$to)continue;
                        $id=$row['candidate_identity'];
                        $key=hash('sha256',json_encode([$id,$date,$row['name']],JSON_THROW_ON_ERROR));
                        if(!isset($records[$key])){
                            if(count($records)>=self::MAX_CANDIDATES)throw new \RuntimeException('II_LIFECYCLE_UNIVERSE_CANDIDATE_LIMIT');
                            $records[$key]=['identity'=>$id,'reported_delisting_date'=>$date,'reported_name'=>$row['name'],
                                'current_snapshot_member'=>$current===null?null:in_array($id,$current,true),
                                'listing_start_verified'=>false,'executed_verified'=>false,'successor_identity'=>null,
                                'terminal_cash_per_old'=>null,'terminal_currency'=>null,'originals'=>[]];
                        }
                        $records[$key]['originals'][]=['source_sha256'=>$sha,'content_first_acquired_at'=>$v['content_first_acquired_at']];
                    }
                }
                if($base['source_observations_examined']>=$base['total_source_observations'])break;
            }
        }catch(\Throwable $e){
            return array_replace($base,['status'=>'HOLD_SOURCE_REVIEW','reason'=>preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_LIFECYCLE_UNIVERSE_REVIEW_REQUIRED',
                'candidates'=>[],'candidate_count'=>0]);
        }
        $base['distinct_originals_examined']=count($seen);
        $base['truncated']=$base['source_observations_examined']<$base['total_source_observations'];
        $base['candidates']=array_values($records);
        usort($base['candidates'],fn($a,$b)=>strcmp($a['reported_delisting_date'],$b['reported_delisting_date'])?:strcmp($a['identity'],$b['identity'])?:strcmp($a['reported_name'],$b['reported_name']));
        $base['candidate_count']=count($records);
        $status=$base['truncated']?'BOUNDED_SCAN_TRUNCATED':(!$seen?'MISSING_LOCAL_DELISTING_ARCHIVES':($records?'REPORTED_DELISTING_CANDIDATES_ONLY':'NO_MATCH_IN_EXAMINED_ARCHIVES_NOT_NO_DELISTINGS'));
        $r=['status'=>$status]+$base;
        return $r+['report_sha256'=>hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
