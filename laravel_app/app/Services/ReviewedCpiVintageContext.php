<?php
namespace App\Services;

/** Selected official release facts, never current-series substitutes.
 * Separate initial and recalculated values; original vintage not certified. */
final class ReviewedCpiVintageContext
{
    public const METHOD='II_REVIEWED_US_CPI_VINTAGES_V1';
    /** Fixed descriptive baseline: prior adjacent month's first reviewed
     * release versus zero-change forecast. First-release targets never
     * substituted with revised observations. Decision dates are reconstructed
     * from the known release schedule; no prospective protocol claim. */
    public function baseline(string $asOf):array{
        $review=$this->at($asOf);$rows=[];$excluded=[];
        foreach([['2009-08','2009-09','2009-10-15'],['2009-09','2009-10','2009-11-18']] as [$prior,$target,$anchor]){
            if($asOf<=$anchor){$excluded[]=['period'=>$target,'reason'=>'NOT_MATURED_AT_CUTOFF'];continue;}
            $before=$this->at($anchor,$prior);$targetBefore=$this->at($anchor,$target);$after=$this->at($asOf,$target);
            $a=$before['initial'];$b=$after['initial'];
            if(!$a||!$b||$targetBefore['latest']!==null||$b['release_date']!==$anchor||
                $a['published_at_utc']>=$b['published_at_utc']||$before['manifest_sha256']!==$after['manifest_sha256']||
                $after['manifest_sha256']!==$review['manifest_sha256']){
                $excluded[]=['period'=>$target,'reason'=>'HOLD_EXACT_FIRST_RELEASE_OR_CHRONOLOGY'];continue;
            }
            $forecast=$a['mom_sa_pct'];$actual=$b['mom_sa_pct'];
            $rows[]=['period'=>$target,'previous_period'=>$prior,'decision_date_taipei'=>$anchor,
                'prior_initial_release'=>$a,'target_initial_release'=>$b,
                'previous_initial_baseline_pct'=>$forecast,'zero_baseline_pct'=>0,
                'actual_initial_pct'=>$actual,'previous_initial_error_pp'=>round($actual-$forecast,8),
                'zero_error_pp'=>round($actual,8)];
        }
        $n=count($rows);$mae=null;
        if($n)$mae=['previous_initial'=>array_sum(array_map(fn($r)=>abs($r['previous_initial_error_pp']),$rows))/$n,
            'zero'=>array_sum(array_map(fn($r)=>abs($r['zero_error_pp']),$rows))/$n];
        return ['status'=>$n?'DESCRIPTIVE_FIRST_RELEASE_BASELINES_ONLY':'NO_MATURED_REVIEWED_BASELINE',
            'as_of'=>$asOf,'manifest_sha256'=>$review['manifest_sha256'],'scope'=>'FIXED_TWO_TARGETS_RECONSTRUCTED_CHRONOLOGY_NOT_PROSPECTIVE',
            'matured_targets'=>$n,'rows'=>$rows,'excluded'=>$excluded,'mean_absolute_error_pp'=>$mae,
            'statistical_skill_verified'=>false,'consensus'=>null,'surprise_pp'=>null,
            'original_publication_vintage_verified'=>false,'model_training_admitted'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    public function at(string $anchor,?string $period=null):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2010-12-31'||
            ($period!==null&&!preg_match('/^2009-(0[1-9]|1[0-2])$/D',$period)))
            throw new \InvalidArgumentException('II_CPI_VINTAGE_SCOPE');
        $raw=file_get_contents(resource_path('data/reviewed-us-cpi-release-vintages-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!==self::METHOD||$m['instrument']!=='US_CPI_U_ALL_ITEMS'||count($m['rows'])!==4||
            !UnifiedHistoricalMarketData::date($m['reviewed_on']))throw new \RuntimeException('II_CPI_VINTAGE_MANIFEST');
        $cutoff=new \DateTimeImmutable($anchor.' 00:00:00',new \DateTimeZone('Asia/Taipei'));
        $eligible=[];$seen=[];$excluded=0;
        foreach($m['rows'] as $v){
            if(!preg_match('/^2009-(0[1-9]|1[0-2])$/D',$v['period'])||
                !UnifiedHistoricalMarketData::date($v['release_date'])||
                $v['period']>=substr($v['release_date'],0,7)||
                !in_array($v['kind'],['INITIAL_REPORTED','SEASONAL_RECALCULATION_REPORTED'],true)||
                $v['source_url']!=='https://www.bls.gov/news.release/archives/cpi_'.(new \DateTimeImmutable($v['release_date']))->format('mdY').'.htm'||
                !is_numeric($v['mom_sa_pct'])||!is_finite((float)$v['mom_sa_pct'])||abs($v['mom_sa_pct'])>30||
                ($v['later_reissue_reported']!==null&&(!UnifiedHistoricalMarketData::date($v['later_reissue_reported'])||$v['later_reissue_reported']<$v['release_date'])))
                throw new \RuntimeException('II_CPI_VINTAGE_FACT');
            $key=$v['period'].':'.$v['release_date'];
            if(isset($seen[$key]))throw new \RuntimeException('II_CPI_VINTAGE_DUPLICATE');$seen[$key]=true;
            $release=new \DateTimeImmutable($v['release_date'].' 08:30:00',new \DateTimeZone('America/New_York'));
            if($period!==null&&$period!==$v['period'])continue;
            if(now('UTC')->toDateString()<$m['reviewed_on']||$release>=$cutoff){$excluded++;continue;}
            $eligible[$v['period']][]=$v+['published_at_utc'=>$release->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'release_time_source'=>'REVIEWED_BLS_EMBARGO_HEADER'];
        }
        krsort($eligible,SORT_STRING);$selected=$eligible?array_key_first($eligible):null;
        $versions=$selected===null?[]:$eligible[$selected];
        usort($versions,fn($a,$b)=>strcmp($a['release_date'],$b['release_date']));
        $initial=$versions&&$versions[0]['kind']==='INITIAL_REPORTED'?$versions[0]:null;
        $latest=$versions?$versions[array_key_last($versions)]:null;
        return ['status'=>$latest?'REVIEWED_RELEASE_CONTEXT_ONLY':'NO_REVIEWED_RELEASE_BEFORE_CUTOFF',
            'anchor'=>$anchor,'requested_period'=>$period,'selected_period'=>$selected,'instrument'=>$m['instrument'],
            'manifest_sha256'=>hash('sha256',$raw),'reviewed_on'=>$m['reviewed_on'],'versions'=>$versions,
            'initial'=>$initial,'latest'=>$latest,'excluded_not_yet_available'=>$excluded,
            'mom_revision_pp'=>$initial&&count($versions)>1?round($latest['mom_sa_pct']-$initial['mom_sa_pct'],8):null,
            'consensus_pct'=>null,'surprise_pp'=>null,'scope'=>$m['scope'],'original_publication_vintage_verified'=>false,
            'local_observation_before_anchor_verified'=>false,'revision_history_complete'=>false,
            'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
