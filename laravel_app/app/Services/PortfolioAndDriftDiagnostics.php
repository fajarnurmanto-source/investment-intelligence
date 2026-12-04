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
