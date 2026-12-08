<?php
namespace App\Services;

/** Pure bounded statistical primitives for internally generated diagnostic
 * experiments. Callers must establish valid individual p-values separately.
 * No significance, execution, or market-admission claim by this service. */
final class ScientificDecisionStatistics
{
    public const CONTRACT='II_SCIENTIFIC_DECISION_STATS_V1';
    private function finite(mixed $v):bool {
        return (is_int($v)||is_float($v))&&is_finite((float)$v);
    }
    /** One-sided exact sign test: probability of >= observed wins under a
     * fair independent Bernoulli null, conditional on non-tied pairs.
     * Dependence or other invalid null assumptions invalidate inference. */
    public function pairedSign(array $candidateLoss,array $baselineLoss):array {
        if(!array_is_list($candidateLoss)||!array_is_list($baselineLoss)||count($candidateLoss)!==count($baselineLoss)
            ||count($candidateLoss)<1||count($candidateLoss)>256)throw new \InvalidArgumentException('II_STATS_PAIR_SCOPE');
        $wins=0;$losses=0;$ties=0;
        foreach($candidateLoss as $i=>$a){
            $b=$baselineLoss[$i];
            if(!$this->finite($a)||!$this->finite($b)||$a<0||$b<0)throw new \InvalidArgumentException('II_STATS_PAIR_VALUE');
            if(abs($a-$b)<=1e-12){$ties++;continue;}
            if($a<$b)$wins++;else $losses++;
        }
        $n=$wins+$losses;$p=null;
        if($n){
            $mass=2.0**(-$n);$tail=0.0;
            for($k=0;$k<=$n;$k++){
                if($k>=$wins)$tail+=$mass;
                if($k<$n)$mass*=($n-$k)/($k+1);
            }
            $p=min(1.0,$tail);
        }
        return ['wins'=>$wins,'losses'=>$losses,'ties'=>$ties,'non_tied'=>$n,'raw_p'=>$p,
            'null'=>'INDEPENDENT_FAIR_PAIRED_WIN_SIGNS','alternative'=>'CANDIDATE_WINS_MORE_THAN_HALF'];
    }
    /** Holm step-down adjustment, full fixed family incl unavailable tests.
     * Missing tests count toward m as p=1, but remain null in results.
     * FWER control is conditional on valid individual p-values. */
    public function holm(array $family):array {
        $m=count($family);
        if($m<1||$m>128||array_is_list($family))throw new \InvalidArgumentException('II_STATS_FAMILY');
        $ranked=[];
        foreach($family as $name=>$p){
            if(!is_string($name)||!preg_match('/^[A-Z0-9_]{1,64}$/D',$name)||($p!==null&&(!$this->finite($p)||$p<0||$p>1)))
                throw new \InvalidArgumentException('II_STATS_P_VALUE');
            $ranked[]=['name'=>$name,'raw_p'=>$p,'sort_p'=>$p===null?1.0:(float)$p];
        }
        usort($ranked,fn($a,$b)=>($a['sort_p']<=>$b['sort_p'])?:strcmp($a['name'],$b['name']));
        $max=0.0;$adjusted=[];
        foreach($ranked as $i=>$r){
            $max=max($max,min(1.0,($m-$i)*$r['sort_p']));
            $p=$r['raw_p']===null?null:$max;
            $adjusted[$r['name']]=['raw_p'=>$r['raw_p'],'adjusted_p'=>$p,'reject_at_0_05'=>$p!==null&&$p<=0.05];
        }
        ksort($adjusted,SORT_STRING);
        return ['method'=>'HOLM','family_size'=>$m,'alpha'=>0.05,'tests'=>$adjusted,
            'validity'=>'CONDITIONAL_ON_VALID_INDIVIDUAL_P_VALUES'];
    }
    /** Paired moving-block resampling of chronological quarter-level loss
     * differences. Fixed block lengths and deterministic local RNG; no circular
     * wrap, no bridging missing quarters, no fitted block length or retuning.
     * Quantiles are empirical resample sensitivity, NOT a confidence interval:
     * stationarity, representativeness, independent issuers and an untouched
     * test are not established. All columns use the same sampled time indices. */
    public function pairedQuarterBlocks(array $quarters):array {
        $n=count($quarters);
        if(!array_is_list($quarters)||$n>240)throw new \InvalidArgumentException('II_STATS_BLOCK_SCOPE');
        $metrics=['zero_minus_ridge_mae_pp','mean_minus_ridge_mae_pp'];
        $previous=null;$gaps=[];$values=[];
        foreach($quarters as $r){
            if(!is_array($r)||!is_string($r['outcome_quarter']??null)||
                !preg_match('/^([0-9]{4})-Q([1-4])$/D',$r['outcome_quarter'],$m))
                throw new \InvalidArgumentException('II_STATS_BLOCK_QUARTER');
            $index=(int)$m[1]*4+(int)$m[2]-1;
            if($previous!==null){
                if($index<=$previous)throw new \InvalidArgumentException('II_STATS_BLOCK_ORDER');
                if($index!==$previous+1)$gaps[]=$r['outcome_quarter'];
            }
            $previous=$index;
            foreach($metrics as $metric){
                if(!$this->finite($r[$metric]??null))throw new \InvalidArgumentException('II_STATS_BLOCK_VALUE');
                $values[$metric][]=(float)$r[$metric];
            }
        }
        $base=['contract'=>'II_PAIRED_QUARTER_BLOCKS_V1','method'=>'NONCIRCULAR_MOVING_BLOCK_BOOTSTRAP',
            'quarters'=>$n,'gap_starts'=>$gaps,'fixed_block_lengths_quarters'=>[2,4],
            'replicates_per_length'=>1024,'seed'=>20261208,'quantile_method'=>'NEAREST_RANK',
            'scope'=>'CONDITIONAL_POST_HOC_RESAMPLE_SENSITIVITY_NOT_CONFIDENCE_INTERVAL',
            'independence_verified'=>false,'effective_sample_size'=>null,'p_value'=>null,
            'confidence_interval'=>null,'predictive_admitted'=>false,'trading_authorized'=>false];
        if($gaps)return ['status'=>'HOLD_NONCONTIGUOUS_QUARTERS','scenarios'=>[]]+$base;
        if($n<12)return ['status'=>'INSUFFICIENT_QUARTERS','scenarios'=>[]]+$base;
        $scenarios=[];
        foreach([2,4] as $length){
            $rng=new \Random\Randomizer(new \Random\Engine\Mt19937(20261208));
            $draws=array_fill_keys($metrics,[]);$drawHash=hash_init('sha256');
            for($rep=0;$rep<1024;$rep++){
                $sum=array_fill_keys($metrics,0.0);$indices=[];
                while(count($indices)<$n){
                    $start=$rng->getInt(0,$n-$length);
                    for($k=0;$k<$length&&count($indices)<$n;$k++)$indices[]=$start+$k;
                }
                // Seal exact paired index sequence for repeatability.
                hash_update($drawHash,implode(',',$indices).';');
                foreach($indices as $i)foreach($metrics as $m)$sum[$m]+=$values[$m][$i];
                foreach($metrics as $m)$draws[$m][]=$sum[$m]/$n;
            }
            $summary=[];
            foreach($metrics as $m){
                $v=$draws[$m];sort($v,SORT_NUMERIC);
                $quantile=fn(float $p)=>$v[max(0,(int)ceil($p*count($v))-1)];
                $lo=$quantile(.025);$hi=$quantile(.975);
                $summary[$m]=['original_equal_quarter_mean_pp'=>array_sum($values[$m])/$n,
                    'resample_q025_pp'=>$lo,'resample_median_pp'=>$quantile(.5),'resample_q975_pp'=>$hi,
                    'positive_resample_fraction'=>count(array_filter($v,fn($x)=>$x>0))/count($v),
                    'sign_sensitivity'=>$lo>0?'ALL_CENTRAL_RESAMPLES_POSITIVE':($hi<0?'ALL_CENTRAL_RESAMPLES_NEGATIVE':'CENTRAL_RANGE_INCLUDES_ZERO')];
            }
            $scenarios[]=['block_length_quarters'=>$length,'overlapping_source_blocks'=>$n-$length+1,
                'draw_indices_sha256'=>hash_final($drawHash),'metrics'=>$summary];
        }
        return ['status'=>'DESCRIPTIVE_BLOCK_RESAMPLING_ONLY','scenarios'=>$scenarios]+$base;
    }

    /** Fixed probability bins, never fitted on evaluation outcomes.
     * Descriptive reliability only; no independence or calibration guarantee. */
    public function reliability(array $pairs):array {
        if(!array_is_list($pairs)||count($pairs)>1024)throw new \InvalidArgumentException('II_STATS_CALIBRATION_SCOPE');
        $bins=array_fill(0,5,['n'=>0,'prob_sum'=>0.0,'positive'=>0]);
        $missing=0;$sum=0.0;
        foreach($pairs as $r){
            if(!is_array($r)||!array_key_exists('probability',$r)||!is_bool($r['positive']??null))throw new \InvalidArgumentException('II_STATS_CALIBRATION_VALUE');
            $p=$r['probability'];
            if($p===null){$missing++;continue;}
            if(!$this->finite($p)||$p<0||$p>1)throw new \InvalidArgumentException('II_STATS_CALIBRATION_VALUE');
            $k=min(4,(int)floor($p*5));
            $bins[$k]['n']++;$bins[$k]['prob_sum']+=$p;$bins[$k]['positive']+=(int)$r['positive'];
            $sum+=($p-(int)$r['positive'])**2;
        }
        $n=count($pairs)-$missing;$ece=0.0;$out=[];
        foreach($bins as $k=>$v){
            $count=$v['n'];$mean=$count?$v['prob_sum']/$count:null;$rate=$count?$v['positive']/$count:null;
            $gap=$count?abs($mean-$rate):null;
            if($count)$ece+=$count*$gap;
            $out[]=['lower'=>$k/5,'upper'=>($k+1)/5,'upper_inclusive'=>$k===4,'observations'=>$count,
                'mean_probability'=>$mean,'observed_positive_fraction'=>$rate,'absolute_gap'=>$gap,
                'sample_status'=>$count>=20?'DESCRIPTIVE_ONLY':'INSUFFICIENT_BIN_SAMPLE'];
        }
        return ['status'=>$n===0?'NO_PROBABILITIES':($n<30?'INSUFFICIENT_CALIBRATION_SAMPLE':'DESCRIPTIVE_ONLY'),
            'observations'=>$n,'missing_probabilities'=>$missing,'brier'=>$n?$sum/$n:null,
            'weighted_absolute_bin_gap'=>$n?$ece/$n:null,'bins'=>$out,'calibration_verified'=>false,
            'predictive_admitted'=>false];
    }

    /** Equal-weight empirical residual scenarios, not a calibrated forecast.
     * All inputs and outputs in percentage points, cost in round-trip bps.
     * ES90 is the fractional-mass mean of the worst 10% loss distribution;
     * negative ES is possible when even the worst scenarios gain. */
    public function netRisk(float $prediction,array $calibrationResiduals):array {
        $n=count($calibrationResiduals);
        if(!is_finite($prediction)||abs($prediction)>1000||!array_is_list($calibrationResiduals)||$n>1024)
            throw new \InvalidArgumentException('II_STATS_RISK_SCOPE');
        foreach($calibrationResiduals as $r)if(!$this->finite($r)||abs($r)>1000)throw new \InvalidArgumentException('II_STATS_RISK_VALUE');
        if($n<30)return ['status'=>'INSUFFICIENT_CALIBRATION_SCENARIOS','observations'=>$n,'cost_scenarios'=>[],'decision'=>'ABSTAIN'];
        $out=[];
        foreach([0,20,50] as $bps){
            $cost=$bps/100.0;
            $net=array_map(fn($r)=>$prediction+$r-$cost,$calibrationResiduals);
            sort($net,SORT_NUMERIC);
            $mass=$n*0.1;$remaining=$mass;$sum=0.0;
            foreach($net as $v){
                if($remaining<=1e-12)break;
                $w=min(1.0,$remaining);$sum-=$w*$v;$remaining-=$w;
            }
            $mean=array_sum($net)/$n;$es=$sum/$mass;
            $out[]=['roundtrip_bps'=>$bps,'mean_net_pp'=>$mean,'empirical_loss_fraction'=>count(array_filter($net,fn($v)=>$v<0))/$n,
                'empirical_gain_fraction'=>count(array_filter($net,fn($v)=>$v>0))/$n,
                'empirical_break_even_fraction'=>count(array_filter($net,fn($v)=>$v==0.0))/$n,
                'var90_loss_pp'=>-$net[max(0,(int)ceil($mass)-1)],
                'expected_shortfall_90_loss_pp'=>$es,'tail_effective_mass'=>$mass,
                'illustrative_mean_minus_nonnegative_es_pp'=>$mean-max(0.0,$es)];
        }
        return ['status'=>'SYNTHETIC_EMPIRICAL_SCENARIOS_ONLY','observations'=>$n,'cost_scenarios'=>$out,
            'uncertainty'=>'RESIDUAL_STABILITY_AND_EXECUTION_COST_NOT_VERIFIED','decision'=>'ABSTAIN'];
    }
}
