<?php
namespace App\Services;

/** Descriptive matched forecast-error sensitivity, not clustered statistical
 * inference. Quarter assignment uses outcome end dates, not arbitrary row
 * counts. Dependence may cross quarter boundaries; never estimate ESS or
 * use these results to admit a model. Equal issuer weighting within each
 * quarter limits repeated issuer observations dominating common shocks. */
final class PairedCalendarResearchDiagnostics
{
    public function summarize(array $rows):array
    {
        $groups=[];
        foreach($rows as $r){
            $date=$r['end']??null;
            if(!is_string($date)||!UnifiedHistoricalMarketData::date($date)||
                !is_string($r['basis']??null)||!is_string($r['identity']??null)||
                !is_numeric($r['actual']??null)||!is_finite((float)$r['actual']))
                throw new \InvalidArgumentException('II_PAIRED_CALENDAR_ROW');
            $errors=[];
            foreach(['ZERO','MEAN','TECH_RIDGE'] as $m){
                $v=$r['predictions'][$m]??null;
                if(!is_numeric($v)||!is_finite((float)$v))throw new \InvalidArgumentException('II_PAIRED_CALENDAR_PREDICTION');
                $errors[$m]=abs((float)$r['actual']-(float)$v);
            }
            $quarter=substr($date,0,4).'-Q'.(intdiv((int)substr($date,5,2)-1,3)+1);
            $groups[$r['basis']][$quarter][$r['identity']][]=[
                'zero_minus_ridge'=>$errors['ZERO']-$errors['TECH_RIDGE'],
                'mean_minus_ridge'=>$errors['MEAN']-$errors['TECH_RIDGE']];
        }
        ksort($groups,SORT_STRING);$out=[];
        foreach($groups as $basis=>$quarters){
            ksort($quarters,SORT_STRING);$clusters=[];$issuers=[];$total=0;
            foreach($quarters as $q=>$byIssuer){
                ksort($byIssuer,SORT_STRING);$issuerMeans=[];$count=0;
                foreach($byIssuer as $id=>$values){
                    $issuers[$id]=true;$n=count($values);$count+=$n;
                    $issuerMeans[]=['zero_minus_ridge'=>array_sum(array_column($values,'zero_minus_ridge'))/$n,
                        'mean_minus_ridge'=>array_sum(array_column($values,'mean_minus_ridge'))/$n];
                }
                $total+=$count;
                $clusters[]=['outcome_quarter'=>$q,'matched_rows'=>$count,'issuer_count'=>count($byIssuer),
                    'zero_minus_ridge_mae_pp'=>array_sum(array_column($issuerMeans,'zero_minus_ridge'))/count($issuerMeans),
                    'mean_minus_ridge_mae_pp'=>array_sum(array_column($issuerMeans,'mean_minus_ridge'))/count($issuerMeans)];
            }
            $n=count($clusters);$sensitivity=[];
            foreach(['zero_minus_ridge_mae_pp','mean_minus_ridge_mae_pp'] as $metric){
                $v=array_column($clusters,$metric);$sum=array_sum($v);$leave=[];
                if($n>1)foreach($v as $x)$leave[]=($sum-$x)/($n-1);
                $sensitivity[$metric]=['equal_quarter_equal_issuer_mean_pp'=>$sum/$n,
                    'positive_quarters'=>count(array_filter($v,fn($x)=>$x>0)),
                    'negative_quarters'=>count(array_filter($v,fn($x)=>$x<0)),
                    'zero_quarters'=>count(array_filter($v,fn($x)=>$x==0)),
                    'leave_one_quarter_out_min_pp'=>$leave?min($leave):null,
                    'leave_one_quarter_out_max_pp'=>$leave?max($leave):null];
            }
            $out[$basis]=['matched_rows'=>$total,'distinct_issuers'=>count($issuers),'outcome_quarters'=>$n,
                'multi_issuer_quarters'=>count(array_filter($clusters,fn($q)=>$q['issuer_count']>1)),
                'clusters'=>$clusters,'sensitivity'=>$sensitivity,
                'moving_block_resampling'=>app(ScientificDecisionStatistics::class)->pairedQuarterBlocks($clusters)];
        }
        return ['contract'=>'II_PAIRED_CALENDAR_DIAGNOSTICS_V1',
            'scope'=>'MATCHED_MATURED_FORECAST_ERRORS_EQUAL_ISSUER_WITHIN_OUTCOME_QUARTER_THEN_EQUAL_QUARTER',
            'status'=>$out?'DESCRIPTIVE_DEPENDENCE_SENSITIVITY_ONLY':'INSUFFICIENT_MATCHED_FORECASTS',
            'basis_groups'=>$out,'independence_verified'=>false,'effective_sample_size'=>null,
            'confidence_interval'=>null,'p_value'=>null,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
