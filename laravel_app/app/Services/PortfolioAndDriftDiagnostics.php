<?php
namespace App\Services;

/** Internal fictional two-instrument scenario harness; no market input,
 * portfolio order, external model or automatic promotion. */
final class PortfolioAndDriftDiagnostics
{
    public const CONTRACT='II_PORTFOLIO_DRIFT_V1';
    private function sha(array $p):string {
        return hash('sha256',json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION));
    }
    private function fixtures(bool $adverse,bool $cash):array {
        $rows=[];
        for($i=0;$i<120;$i++){
            $u=fn(string $k)=>(hexdec(substr(hash('sha256','ii-portfolio-v1|'.$k.'|'.$i),0,8))/4294967295)*2-1;
            // Aligned rows preserve a common shock; never combine marginal tails.
            $a=1.7+1.4*$u('common')+0.7*$u('a');
            $b=1.4+1.2*$u('common')+0.8*$u('b');
            if($cash){$a-=3;$b-=3;}
            if($adverse&&$i>=80){$a-=4;$b-=4;}
            $rows[]=['a'=>$a,'b'=>$b];
        }
        return $rows;
    }
    private function metrics(array $rows,int $a,int $b,int $bps):array {
        $invested=($a+$b)/10.0;
        // Starting and ending in cash for a single hypothetical horizon.
        // Round-trip cost is charged per unit of gross risky exposure once.
        $cost=$invested*$bps/100.0;
        $net=array_map(fn($r)=>$r['a']*$a/10+$r['b']*$b/10-$cost,$rows);
        $risk=app(ScientificDecisionStatistics::class)->netRisk(0.0,$net)['cost_scenarios'][0];
        return ['weights_pct'=>['A'=>$a*10,'B'=>$b*10,'CASH'=>100-($a+$b)*10],
            'roundtrip_bps_per_risky_notional'=>$bps,'cost_pp'=>$cost,'mean_net_pp'=>$risk['mean_net_pp'],
            'es90_loss_pp'=>$risk['expected_shortfall_90_loss_pp'],'loss_fraction'=>$risk['empirical_loss_fraction'],
            'objective'=>$risk['illustrative_mean_minus_nonnegative_es_pp']];
    }
    public function portfolio(string $scenario='stable'):array {
        if(!in_array($scenario,['stable','adverse_holdout','cash_only'],true))throw new \InvalidArgumentException('II_PORTFOLIO_SCENARIO');
        $rows=$this->fixtures($scenario==='adverse_holdout',$scenario==='cash_only');
        $cal=array_slice($rows,0,80);$test=array_slice($rows,80);
        $best=$this->metrics($cal,0,0,50);$weights=[0,0];$n=0;$eligible=0;
        for($a=0;$a<=5;$a++)for($b=0;$b<=5;$b++){
            if($a+$b>8)continue;
            $n++;$m=$this->metrics($cal,$a,$b,50);
            if($m['es90_loss_pp']>1.5+1e-12)continue;
            $eligible++;
            // Strict gain over cash; ties preserve the first enumerated candidate.
            if($m['objective']>$best['objective']+1e-12){$best=$m;$weights=[$a,$b];}
        }
        $frozen=['contract'=>self::CONTRACT,'calibration_sha256'=>$this->sha($cal),
            'constraints'=>['weight_increment_pct'=>10,'max_single_asset_pct'=>50,'min_cash_pct'=>20,
                'max_es90_loss_pp'=>1.5,'selection_cost_bps'=>50,'shorting'=>false,'leverage'=>false],
            'candidate_count'=>$n,'eligible_count'=>$eligible,'selected_calibration'=>$best];
        $held=[];foreach([0,20,50] as $bps)$held[]=$this->metrics($test,$weights[0],$weights[1],$bps);
        return $frozen+['frozen_before_holdout_sha256'=>$this->sha($frozen),'holdout_sha256'=>$this->sha($test),
            'holdout_observations'=>count($test),'held_out_cost_scenarios'=>$held,'status'=>'SYNTHETIC_GRID_OPTIMIZATION_ONLY',
            'limitations'=>'NO_REAL_UNIVERSE_TOTAL_RETURN_FX_LIQUIDITY_EXECUTION_OR_CAPACITY_EVIDENCE',
            'decision'=>'ABSTAIN','model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** Connect frozen synthetic model risk to a fixed, long-or-cash exposure grid.
     * No external forecast or price inputs; the test actuals never select weights. */
    public function decisionReview(string $scenario='signal'):array {
        $r=app(PredictiveModelCompetition::class)->runSynthetic($scenario);
        $d=$r['scientific_diagnostics'];$final=end($r['folds']);
        if($final['kind']!=='FINAL_HOLDOUT'||$d['risk_selected_model']!==$final['selection']['selected'])throw new \RuntimeException('II_DECISION_SCOPE');
        $policy=['exposure_candidates_pct'=>[0,25,50],'minimum_cash_pct'=>50,
            'minimum_empirical_net_gain_fraction'=>0.60,'max_es90_loss_pp'=>1.5,'minimum_scenarios'=>30,
            'roundtrip_stress_bps'=>[0,20,50],'objective'=>'MEAN_NET_MINUS_NONNEGATIVE_ES90',
            'shorting'=>false,'leverage'=>false,'threshold_status'=>'FIXED_ILLUSTRATIVE_NOT_EMPIRICALLY_QUALIFIED'];
        $decisions=[];$riskSteps=[];
        foreach($d['risk_scenarios'] as $v){
            $step=$v['step'];$risk=$v['risk'];
            if(isset($riskSteps[$step]))throw new \RuntimeException('II_DECISION_SCOPE');
            $riskSteps[$step]=$v;
            $best=['exposure_pct'=>0,'stress_mean_net_pp'=>0.0,'stress_es90_loss_pp'=>0.0,
                'objective_pp'=>0.0,'stress_empirical_gain_fraction'=>null];
            $reason='INSUFFICIENT_CALIBRATION_SCENARIOS';
            if($risk['observations']>=$policy['minimum_scenarios']&&$risk['status']==='SYNTHETIC_EMPIRICAL_SCENARIOS_ONLY'){
                $stress=array_values(array_filter($risk['cost_scenarios'],fn($x)=>$x['roundtrip_bps']===50));
                if(count($stress)!==1)throw new \RuntimeException('II_DECISION_RISK_SCOPE');
                $s=$stress[0];$reason='NO_RISK_ADJUSTED_ADVANTAGE_OVER_CASH';
                foreach([25,50] as $weight){
                    $w=$weight/100.0;$mean=$w*$s['mean_net_pp'];$es=$w*$s['expected_shortfall_90_loss_pp'];
                    $score=$mean-max(0.0,$es);
                    if($s['empirical_gain_fraction']<$policy['minimum_empirical_net_gain_fraction']||
                        $mean<=0||$es>$policy['max_es90_loss_pp']+1e-12||$score<=$best['objective_pp']+1e-12)continue;
                    $best=['exposure_pct'=>$weight,'stress_mean_net_pp'=>$mean,'stress_es90_loss_pp'=>$es,
                        'objective_pp'=>$score,'stress_empirical_gain_fraction'=>$s['empirical_gain_fraction']];
                    $reason='ILLUSTRATIVE_RISK_GATE_PASS';
                }
            }
            $decisions[$step]=['step'=>$step,'prediction_pp'=>$v['prediction'],'calibration_scenarios'=>$risk['observations'],
                'reason'=>$reason,'cash_pct'=>100-$best['exposure_pct']]+$best;
        }
        // Seal every simulated choice before inspecting outcomes. This is deterministic
        // replay, not prospective evidence or an independently registered live policy.
        $frozen=['contract'=>'II_SYNTHETIC_DECISION_V1','policy'=>$policy,'model'=>$d['risk_selected_model'],
            'model_fit_sha256'=>$final['frozen_before_test_sha256'],'calibration_residuals_sha256'=>$d['risk_calibration_residuals_sha256'],
            'decisions'=>array_values($decisions)];
        $out=[];$seen=[];$lastMature=null;
        foreach($final['test']['predictions'] as $p){
            $step=$p['step'];$choice=$decisions[$step]??null;
            if(!$choice||isset($seen[$step])||$p['prediction']!==$choice['prediction_pp']||
                ($lastMature!==null&&$step<=$lastMature)||$p['mature']<=$step)throw new \RuntimeException('II_DECISION_OUTCOME_SCOPE');
            $lastMature=$p['mature'];$seen[$step]=true;$net=[];$w=$choice['exposure_pct']/100.0;
            foreach($policy['roundtrip_stress_bps'] as $bps)$net[(string)$bps]=$w*($p['synthetic_actual']-$bps/100.0);
            $out[]=['step'=>$step,'mature'=>$p['mature'],'synthetic_actual_pp'=>$p['synthetic_actual'],'exposure_pct'=>$choice['exposure_pct'],
                'net_scenarios_pp'=>$net];
        }
        if(count($seen)!==count($decisions))throw new \RuntimeException('II_DECISION_OUTCOME_SCOPE');
        $summary=[];
        foreach($policy['roundtrip_stress_bps'] as $bps){
            $values=array_map(fn($v)=>$v['net_scenarios_pp'][(string)$bps],$out);
            $summary[]=['roundtrip_bps'=>$bps,'observations'=>count($values),
                'mean_net_pp'=>$values?array_sum($values)/count($values):null,'sum_net_pp'=>array_sum($values),
                'loss_observations'=>count(array_filter($values,fn($v)=>$v<0))];
        }
        return $frozen+['frozen_decision_sha256'=>$this->sha($frozen),'competition_report_sha256'=>$r['report_sha256'],
            'outcome_sha256'=>$this->sha($out),'outcomes'=>$out,'cost_summaries'=>$summary,
            'active_observations'=>count(array_filter($decisions,fn($v)=>$v['exposure_pct']>0)),
            'status'=>'SYNTHETIC_RISK_CONSTRAINED_DECISION_ONLY','limitations'=>'DEPENDENT_CALIBRATION_RESIDUALS_SMALL_SYNTHETIC_HOLDOUT_NO_EXECUTION_OR_COMPOUNDING',
            'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }


    /** Historical, aligned cross-sectional research. Separate forecasts from
     * allocation and stress the same frozen weights, not retuned decisions. */
    public function historicalOptimization(int $owner):array{
        $r=app(PredictiveModelCompetition::class)->runRegimeReplay($owner,true);
        $base=['contract'=>'II_PORTFOLIO_ABLATION_V1','status'=>$r['status'],'source_hashes'=>$r['source_hashes'],
            'cohort'=>$r['cohort'],'missing'=>$r['missing'],'decision'=>'ABSTAIN','predictive_admitted'=>false,
            'model_training_admitted'=>false,'trading_authorized'=>false,'dividends_included'=>false,
            'point_in_time_vintage_verified'=>false,'calendar_verified'=>false,'corporate_actions_verified'=>false,'requests'=>0];
        if($r['status']!=='RECONSTRUCTED_REGIME_REPLAY')return $base;
        $groups=[];
        foreach($r['records'] as $x)$groups[$x['date']][]=$x;
        ksort($groups);
        if(count($groups)!==54||array_sum($r['skipped_features_or_training'])!==0)return array_replace($base,['status'=>'INCOMPLETE_ALIGNED_SAMPLE']);
        $methods=['CASH','EQUAL_PERIODIC','OLS5','FULL','NO_M5','NO_M20','NO_VOL','NO_VOLUME','TOP2','RISK_TOP2'];
        $forecastMethods=['OLS5','FULL','NO_M5','NO_M20','NO_VOL','NO_VOLUME'];
        $threshold=100*(1.001/.997-1);$frozen=[];$lastExit=null;$loss=array_fill_keys($forecastMethods,0.0);
        foreach($groups as $date=>$xs){
            if(count($xs)!==6||count(array_unique(array_column($xs,'symbol')))!==6||
                count(array_unique(array_column($xs,'entry')))!==1||count(array_unique(array_column($xs,'exit')))!==1)
                return array_replace($base,['status'=>'INCOMPLETE_ALIGNED_SAMPLE']);
            $entry=$xs[0]['entry'];$exit=$xs[0]['exit'];
            if($entry<=$date||$exit<$entry||($lastExit!==null&&$entry<=$lastExit))throw new \RuntimeException('II_PORTFOLIO_REPLAY_CHRONOLOGY');
            $lastExit=$exit;$weights=[];
            foreach($methods as $m){
                $w=array_fill_keys(array_column($xs,'symbol'),0.0);
                if($m==='EQUAL_PERIODIC')$w=array_fill_keys(array_keys($w),1/6);
                elseif(in_array($m,['TOP2','RISK_TOP2'],true)){
                    $eligible=array_values(array_filter($xs,fn($x)=>$x['forecasts']['FULL']>$threshold));
                    $rank=fn($x)=>$m==='TOP2'?$x['forecasts']['FULL']:($x['forecasts']['FULL']-$threshold)/max($x['features']['vol'],.1);
                    usort($eligible,fn($a,$b)=>($rank($b)<=>$rank($a))?:strcmp($a['symbol'],$b['symbol']));
                    foreach(array_slice($eligible,0,2) as $x)$w[$x['symbol']]=$m==='TOP2'?1/3:min(1,2/max($x['features']['vol'],.1))/3;
                }elseif($m!=='CASH')foreach($xs as $x)if($x['forecasts'][$m]>$threshold)$w[$x['symbol']]=1/6;
                $weights[$m]=$w;
            }
            $frozen[$date]=['date'=>$date,'entry'=>$entry,'exit'=>$exit,'weights'=>$weights];
        }
        // A fixed portfolio rebalances from cash at each next-open and exits
        // at fifth close. Common dated outcomes preserve co-movement.
        $outcomes=[];$outcomeCount=0;
        foreach($groups as $date=>$xs){
            foreach($xs as $x){
                if($x['actual']===null)return array_replace($base,['status'=>'UNRESOLVED_PRICE_OUTCOME']);
                if($x['train_last_mature']>=$date)throw new \RuntimeException('II_PORTFOLIO_REPLAY_LEAKAGE');
                foreach($forecastMethods as $m)$loss[$m]+=abs($x['forecasts'][$m]-$x['actual']);
                $outcomeCount++;
            }
            $outcomes[$date]=array_column($xs,'actual','symbol');
        }
        $results=[];
        foreach($methods as $m)foreach(['base'=>[10,30],'stress'=>[25,75]] as $scenario=>[$buy,$sell]){
            $capital=1.0;$peak=1.0;$dd=0.0;$exposure=0.0;$positions=0;$positive=0;
            foreach($frozen as $date=>$d){
                $w=$d['weights'][$m];$net=0.0;
                foreach($w as $code=>$weight){
                    $net+=$weight*((1+$outcomes[$date][$code]/100)*(1-$sell/10000)/(1+$buy/10000)-1);
                    $exposure+=$weight;$positions+=(int)($weight>0);
                }
                $positive+=(int)($net>0);$capital*=1+$net;$peak=max($peak,$capital);$dd=max($dd,100*(1-$capital/$peak));
            }
            $results[$m][$scenario]=['return_pct'=>100*($capital-1),'close_window_drawdown_pct'=>$dd,
                'mean_exposure_pct'=>100*$exposure/count($frozen),'positions'=>$positions,'positive_windows'=>$positive];
        }
        $hold=$r['buy_hold_inputs'];$holdReturns=[];
        foreach(['base'=>[10,30],'stress'=>[25,75]] as $scenario=>[$buy,$sell]){
            $ratios=array_column($hold,'gross_ratio');$holdReturns[$scenario]=count($ratios)===6&&!in_array(null,$ratios,true)
                ?100*(array_sum($ratios)/6*(1-$sell/10000)/(1+$buy/10000)-1):null;
        }
        $report=array_replace($base,['status'=>'EXPLORATORY_ALIGNED_PORTFOLIO_REPLAY','price_windows'=>count($frozen),
            'forecast_count'=>$outcomeCount,'forecast_mae_pct'=>array_map(fn($v)=>$v/$outcomeCount,$loss),
            'policies'=>$methods,'costs_bps'=>['base'=>[10,30],'stress'=>[25,75]],
            'base_signal_break_even_pct'=>$threshold,'max_single_asset_pct'=>100/3,'max_top2_exposure_pct'=>200/3,
            'policy_scope'=>'SAME_FIXED_WEIGHTS_AT_BOTH_COST_LEVELS_NO_LEVERAGE_NO_SHORTING',
            'results'=>$results,'equal_initial_weight_buy_hold_return_pct'=>$holdReturns,
            'frozen_weights_sha256'=>$this->sha($frozen),'outcomes_sha256'=>$this->sha($outcomes),
            'limitations'=>'PREVIOUSLY_EXAMINED_COHORT_NO_DIVIDENDS_NO_INTRAWINDOW_DRAWDOWN_OR_EXECUTION_VERIFICATION',
            'reason'=>'NO_PROSPECTIVE_VALIDATION']);
        return $report+['report_sha256'=>$this->sha($report)];
    }

    /** Owner-local readiness for decision use. Do not return a portfolio or
     * expected profit from unadmitted data, even if a protocol window ended. */
    public function decisionReadiness(int $owner,?int $protocol=null):array {
        $s=app(ScientificValidationReadiness::class);
        $r=$protocol===null?$s->inspect($owner):$s->protocolAudit($owner,$protocol);
        return ['contract'=>'II_REAL_DECISION_READINESS_V1','status'=>'HOLD_REAL_DECISION_ADMISSION',
            'validation_report_sha256'=>$r['report_sha256'],'validation_status'=>$r['status'],
            'blockers'=>array_values(array_unique(array_merge($r['blockers'],[
                'NO_VERIFIED_NET_EXPECTED_RETURN_DISTRIBUTION','NO_VERIFIED_EXECUTION_COST_LIQUIDITY_CAPACITY',
                'NO_VERIFIED_PORTFOLIO_COVARIANCE_FX_AND_CONSTRAINT_EVIDENCE']))),
            'expected_net_return'=>null,'probability_net_gain'=>null,'risk_distribution'=>null,'portfolio_weights'=>null,
            'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Descriptive drift alarm only. Loss samples must originate from the
     * same frozen model and comparable non-overlapping chronological cohorts.
     * No hypothesis test or retraining authorization. */
    public function drift(array $reference,array $recent):array {
        foreach([$reference,$recent] as $sample){
            if(!array_is_list($sample)||count($sample)>1024)throw new \InvalidArgumentException('II_DRIFT_SCOPE');
            foreach($sample as $v)if((!is_float($v)&&!is_int($v))||!is_finite((float)$v)||$v<0||$v>10000)
                throw new \InvalidArgumentException('II_DRIFT_VALUE');
        }
        $r=count($reference);$n=count($recent);
        $base=['reference_n'=>$r,'recent_n'=>$n,'minimum_per_window'=>30,'relative_mae_trigger'=>0.5,
            'absolute_mae_increase_trigger_pp'=>0.25,'threshold_status'=>'FIXED_HEURISTIC_NOT_VALIDATED',
            'training_authorized'=>false,'promotion_authorized'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN'];
        if($r<30||$n<30)return $base+['status'=>'INSUFFICIENT_COMPARABLE_OUTCOMES','reference_mae'=>null,'recent_mae'=>null,
            'relative_increase'=>null,'action'=>'COLLECT_MATURED_OUTCOMES_NO_RETRAIN'];
        $a=array_sum($reference)/$r;$b=array_sum($recent)/$n;$delta=$b-$a;
        $rel=$a>1e-12?$delta/$a:null;
        $alert=$delta>=0.25&&($rel===null||$rel>=0.5);
        return $base+['status'=>$alert?'DEGRADATION_REVIEW_REQUIRED':'NO_HEURISTIC_ALERT',
            'reference_mae'=>$a,'recent_mae'=>$b,'relative_increase'=>$rel,'absolute_increase_pp'=>$delta,
            'action'=>$alert?'HOLD_PROMOTION_REVIEW_DATA_AND_MODEL':'CONTINUE_SHADOW_MONITORING_NO_PROMOTION'];
    }
}
