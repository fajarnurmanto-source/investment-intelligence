<?php
namespace App\Services;

use MathPHP\Statistics\Correlation;

/** Numerical primitives only. No dataset admission or automated decisions. */
final class FactorStatistics
{
    public function ranks(array $values):array{
        foreach($values as $v)if((!is_int($v)&&!is_float($v))||!is_finite((float)$v))throw new \InvalidArgumentException('II_FACTOR_NUMBER');
        asort($values,SORT_NUMERIC);$keys=array_keys($values);$n=count($keys);$out=[];
        for($i=0;$i<$n;){
            $j=$i+1;
            while($j<$n&&(float)$values[$keys[$j]]===(float)$values[$keys[$i]])$j++;
            $rank=($i+1+$j)/2.0;
            for($k=$i;$k<$j;$k++)$out[$keys[$k]]=$rank;
            $i=$j;
        }
        return $out;
    }
    public function spearman(array $a,array $b,int $minimum=5):?float{
        if($minimum<3)throw new \InvalidArgumentException('II_FACTOR_SAMPLE');
        $a=array_intersect_key($a,$b);$b=array_intersect_key($b,$a);
        if(count($a)<$minimum)return null;
        ksort($a);ksort($b);
        $x=$this->ranks($a);$y=$this->ranks($b);ksort($x);ksort($y);
        if(max($x)===min($x)||max($y)===min($y))return null;
        $r=Correlation::r(array_values($x),array_values($y));
        return is_finite($r)?round(max(-1,min(1,$r)),8):null;
    }
    public function summarizeIc(array $values):array{
        $valid=[];foreach($values as $v){
            if($v===null)continue;
            if((!is_int($v)&&!is_float($v))||!is_finite((float)$v)||abs($v)>1)throw new \InvalidArgumentException('II_FACTOR_IC');
            $valid[]=$v;
        }
        $n=count($valid);$mean=$n?array_sum($valid)/$n:null;
        $sd=$n>1?sqrt(array_sum(array_map(fn($x)=>($x-$mean)**2,$valid))/($n-1)):null;
        return ['periods'=>$n,'missing_periods'=>count($values)-$n,'mean_ic'=>$mean,'sample_sd'=>$sd,'ic_ir'=>$sd!==null&&$sd>0?$mean/$sd:null,'positive_fraction'=>$n?count(array_filter($valid,fn($x)=>$x>0))/$n:null,'weak_sample'=>$n<12];
    }
}
