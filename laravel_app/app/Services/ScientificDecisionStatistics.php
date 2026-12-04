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
                'expected_shortfall_90_loss_pp'=>$es,'tail_effective_mass'=>$mass,
                'illustrative_mean_minus_nonnegative_es_pp'=>$mean-max(0.0,$es)];
        }
        return ['status'=>'SYNTHETIC_EMPIRICAL_SCENARIOS_ONLY','observations'=>$n,'cost_scenarios'=>$out,
            'uncertainty'=>'RESIDUAL_STABILITY_AND_EXECUTION_COST_NOT_VERIFIED','decision'=>'ABSTAIN'];
    }
}
