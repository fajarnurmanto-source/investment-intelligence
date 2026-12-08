<?php
namespace App\Services;

/** A read-only research capacity plan. No source qualification by inference,
 * no HTTP, no queue writes, no change to training or admission thresholds. */
final class HistoricalDepthPlanner
{
    public function plan(string $identity,string $basis,?string $first,?string $last,array $studies):array
    {
        if(!preg_match('/^[A-Z0-9.]{1,16}@[A-Z0-9]{4}$/D',$identity)||
            ($first!==null&&!UnifiedHistoricalMarketData::date($first))||
            ($last!==null&&!UnifiedHistoricalMarketData::date($last))||
            (($first===null)!==($last===null))||($first!==null&&$first>$last))
            throw new \InvalidArgumentException('II_DEPTH_PLAN_SCOPE');
        $deficits=[];
        foreach($studies as $study){
            $h=$study['horizon_observations'];
            $c=$study['sample_capacity'];
            if(!in_array($h,[5,10,20,60],true)||isset($deficits[$h]))
                throw new \InvalidArgumentException('II_DEPTH_PLAN_HORIZON');
            $deficits[$h]=['horizon_observations'=>$h,
                'available_observations'=>$c['available_observations'],
                'minimum_observations_fitted'=>$c['optimistic_min_observations_fitted'],
                'minimum_observations_adaptive'=>$c['optimistic_min_observations_adaptive'],
                'additional_observations_fitted'=>$c['optimistic_additional_observations_fitted'],
                'additional_observations_adaptive'=>$c['optimistic_additional_observations_adaptive'],
                'matured_rule_windows'=>$study['matured_windows'],
                'unknown_rule_windows'=>$study['unknown_outcome_windows']];
        }
        // Prioritize by optimistic adaptive deficit, then fitted deficit.
        // Do not sum nested horizon requirements or infer calendar sessions.
        uasort($deficits,fn($a,$b)=>$b['additional_observations_adaptive']<=>$a['additional_observations_adaptive']
            ?:$b['additional_observations_fitted']<=>$a['additional_observations_fitted']
            ?:$b['horizon_observations']<=>$a['horizon_observations']);
        $ordered=array_values($deficits);
        $shortage=($ordered[0]['additional_observations_adaptive']??0)>0;
        $sources=[];
        if($shortage){
            $market=substr($identity,-4);
            foreach(app(FreeResearchSourceRegistry::class)->sources() as $s){
                if($s['id']==='pinned_global'){
                    $sources[]=['id'=>$s['id'],'status'=>'REVIEW_LOCAL_ARCHIVE_AND_COMPATIBLE_PEER_COVERAGE_FIRST',
                        'reason'=>'Existing pinned source has fixed scope; longer history, same basis and rights must be proved separately',
                        'source_url'=>$s['url'],'dispatch_allowed'=>false];
                }elseif($market==='XTAI'&&in_array($s['id'],['finmind_pre2010_candidate','twse_close_pre2010_candidate'],true)){
                    $sources[]=['id'=>$s['id'],'status'=>'QUALIFICATION_REQUIRED','source_url'=>$s['url'],
                        'advertised_from'=>$s['advertised_from'],'rights'=>$s['rights'],'basis_scope'=>$s['basis_scope'],
                        'reason'=>'No historical identity, compatible price basis, exact payload or automatic acquisition admission established',
                        'dispatch_allowed'=>false];
                }
            }
        }
        return ['contract'=>'II_HISTORICAL_DEPTH_PLAN_V1','identity'=>$identity,'price_basis'=>$basis,
            'first_observed'=>$first,'last_observed'=>$last,'horizons'=>$ordered,
            'status'=>$shortage?'HISTORICAL_DEPTH_DEFICIT':'NO_OPTIMISTIC_DEPTH_DEFICIT_NOT_VALIDATION',
            'priority_horizon_observations'=>$shortage?$ordered[0]['horizon_observations']:null,
            'source_candidates'=>$sources,'next_action'=>$shortage?'REVIEW_LOCAL_COVERAGE_THEN_QUALIFY_COMPATIBLE_EARLIER_SOURCES_AND_PEERS':'REASSESS_ACTUAL_VALID_WINDOWS_AND_VALIDATION',
            'scope'=>'OPTIMISTIC_LOWER_BOUND_NOT_CALENDAR_COVERAGE_OR_INDEPENDENT_SAMPLE',
            'requests'=>0,'queue_writes'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
