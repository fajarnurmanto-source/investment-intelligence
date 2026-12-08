<?php
namespace App\Services;

/** A read-only research capacity plan. No source qualification by inference,
 * no HTTP, no queue writes, no change to training or admission thresholds. */
final class HistoricalDepthPlanner
{
    /** SQLMesh-inspired interval subtraction, implemented natively for the
     * existing durable monthly jobs. Coverage means a verified source
     * receipt, not a complete exchange month or an independent sample. */
    public function taiwanArchivePlan(int $owner):array
    {
        $flags=['requests'=>0,'queue_writes'=>0,'calendar_verified'=>false,'historical_identity_verified'=>false,
            'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        if(!FinMindHistoryFallback::depthEnabled($owner)||!FinMindHistoryFallback::depthScope('2330','2009-12'))
            return ['status'=>'DISABLED','next_months'=>[]]+$flags;
        $code=FinMindHistoryFallback::DEPTH_CODE;
        $identity=$code.'@XTAI';
        if(!in_array($identity,array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity'),true))
            return ['status'=>'HOLD_CURRENT_IDENTITY','next_months'=>[]]+$flags;
        $from=FinMindHistoryFallback::DEPTH_FROM;$to=FinMindHistoryFallback::DEPTH_TO;
        $scope=['user_id'=>$owner,'code'=>$code];
        $jobs=\Illuminate\Support\Facades\DB::table('ii_twse_bulk_jobs')->where($scope)->whereBetween('month',[$from,$to])->pluck('status','month')->all();
        $covered=[];$bad=[];$observations=0;$manifest=[];
        $source=app(FinMindHistoryFallback::class);
        foreach(\Illuminate\Support\Facades\DB::table('ii_finmind_history_receipts')->where($scope+['status'=>'STORED'])->whereBetween('month',[$from,$to])->orderBy('month')->cursor() as $r){
            try{$rows=$source->verifiedReceipt($r,$code,$r->month);$covered[$r->month]=count($rows);$observations+=count($rows);
                $manifest[]=['month'=>$r->month,'sha256'=>$r->source_sha256,'observations'=>count($rows),'observed_at'=>$r->updated_at];}
            catch(\Throwable){$bad[]=$r->month;}
        }
        $missing=[];$intervals=[];$open=null;$held=[];$pending=[];
        for($m=new \DateTimeImmutable($from.'-01');$m->format('Y-m')<=$to;$m=$m->modify('+1 month')){
            $month=$m->format('Y-m');
            if(isset($covered[$month])){
                if($open!==null){$intervals[]=$open;$open=null;}
                continue;
            }
            if($open===null)$open=['from'=>$month,'to'=>$month];else $open['to']=$month;
            if(in_array($month,$bad,true)||in_array($jobs[$month]??null,['NEEDS_REVIEW','ALTERNATIVE_STORED','OFFICIAL_STORED'],true))$held[]=$month;
            elseif(isset($jobs[$month]))$pending[]=$month;
            else $missing[]=$month;
        }
        if($open!==null)$intervals[]=$open;
        // Rank missing receipt months by the amount of existing coverage
        // that could become adjacent. Never infer the missing month's rows.
        // The priority is evidence-local, not expected model profitability.
        $coverage=$this->receiptContinuity($covered,$pending?:$missing,$from,$to);
        $ranked=array_column($coverage['ranked_candidates'],'month');
        $next=(!$held&&!$bad&&!$pending)?array_slice($ranked,0,6):[];
        $priority=(!$held&&!$bad)?array_slice($ranked,0,6):[];
        $status=$held||$bad?'HOLD_ARCHIVE_REVIEW':($pending?'JOBS_PENDING':($next?'MISSING_INTERVALS':'SOURCE_RECEIPTS_COMPLETE_NOT_CALENDAR_VERIFIED'));
        return ['status'=>$status,'identity'=>$identity,'source'=>'FINMIND','scope_from'=>$from,'scope_to'=>$to,
            'issuer_listing_reference'=>'https://investor.cld.tsmc.com/english/faq','issuer_reported_listing_date'=>'1994-09-05',
            'source_receipts_verified'=>count($covered),'source_observations_verified'=>$observations,
            'missing_intervals'=>$intervals,'held_months'=>$held,'corrupt_months'=>$bad,'pending_months'=>$pending,
            'unqueued_months'=>count($missing),'next_months'=>$next,'priority_months'=>$priority,
            'archive_manifest_sha256'=>$bad?null:hash('sha256',json_encode($manifest,JSON_THROW_ON_ERROR)),
            'receipt_continuity'=>$coverage,
            'scope'=>'SINGLE_SOURCE_RETROSPECTIVE_ARCHIVE_NO_PRICE_SPLICING_OR_SAMPLE_ADMISSION']+$flags;
    }

    /** Adjacent verified receipt runs; not session continuity. A bridge
     * joins two observed runs only if the missing receipt is later valid.
     * The score uses known observations, never guesses a future row count.
     * Capacity is an optimistic necessary bound for one uninterrupted
     * monthly run under the existing 40/40 and adaptive study design. */
    private function receiptContinuity(array $covered,array $candidates,string $from,string $to):array
    {
        $segments=[];$open=null;$left=[];$right=[];
        for($d=new \DateTimeImmutable($from.'-01');$d->format('Y-m')<=$to;$d=$d->modify('+1 month')){
            $month=$d->format('Y-m');
            if(isset($covered[$month])){
                if($open===null)$open=['from'=>$month,'to'=>$month,'receipt_months'=>0,'observations'=>0];
                $open['to']=$month;$open['receipt_months']++;$open['observations']+=$covered[$month];
            }elseif($open!==null){$segments[]=$open;$open=null;}
        }
        if($open!==null)$segments[]=$open;
        $best=0;
        foreach($segments as $s){
            $best=max($best,$s['observations']);
            $left[(new \DateTimeImmutable($s['to'].'-01'))->modify('+1 month')->format('Y-m')]=$s['observations'];
            $right[(new \DateTimeImmutable($s['from'].'-01'))->modify('-1 month')->format('Y-m')]=$s['observations'];
        }
        $ranked=[];
        foreach($candidates as $month){
            $a=$left[$month]??0;$b=$right[$month]??0;
            $ranked[]=['month'=>$month,'bridge_existing_runs'=>$a>0&&$b>0,
                'potential_joined_known_observations'=>$a+$b,'potential_bridge_gain_known_observations'=>min($a,$b)];
        }
        usort($ranked,fn($a,$b)=>
            (int)$b['bridge_existing_runs']<=>(int)$a['bridge_existing_runs']
            ?: $b['potential_bridge_gain_known_observations']<=>$a['potential_bridge_gain_known_observations']
            ?: $b['potential_joined_known_observations']<=>$a['potential_joined_known_observations']
            ?: strcmp($b['month'],$a['month']));
        $capacity=[];
        foreach([5,10,20,60] as $h)$capacity[]=['horizon_observations'=>$h,
            'optimistic_additional_observations_fitted'=>max(0,21+81*$h-$best),
            'optimistic_additional_observations_adaptive'=>max(0,21+122*$h-$best)];
        return ['segments'=>$segments,'largest_run_observations'=>$best,'ranked_candidates'=>$ranked,
            'optimistic_largest_run_capacity'=>$capacity,
            'scope'=>'RECEIPT_MONTH_ADJACENCY_ONLY_NO_CALENDAR_OR_MODEL_VALIDATION'];
    }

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
