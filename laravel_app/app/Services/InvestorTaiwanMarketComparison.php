<?php
namespace App\Services;

/** Descriptive, same-date stock versus official market PRICE index comparison.
 * No cross-source splicing, adjustment, benchmark qualification or trading admission. */
final class InvestorTaiwanMarketComparison
{
    public function inspect(int $owner,array $history):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_INVESTOR_COMPARISON_OWNER');
        $identity=$history['identity']??'';
        $cutoff=$history['as_of']??null;
        if(!preg_match('/^[0-9]{4}@XTAI$/D',$identity)||!is_string($cutoff)||!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>gmdate('Y-m-d'))throw new \InvalidArgumentException('II_INVESTOR_COMPARISON_SCOPE');
        $base=['identity'=>$identity,'as_of'=>$cutoff,'index'=>'TAIEX_PRICE','index_source'=>TwseIndexObservation::SOURCE,'index_evidence'=>null,'comparisons'=>[],
            'calendar_complete_verified'=>false,'benchmark_verified'=>false,'security_total_return_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $a=app(OfficialMarketReferenceArchive::class)->read($owner,TwseIndexObservation::SOURCE,'ALL',$cutoff);
        if(!$a)return array_replace($base,['status'=>'HOLD_NO_INDEX_AT_CUTOFF']);
        if($a['rights_reference']!==TwseIndexObservation::RIGHTS||!$a['temporal_observation_recorded']||$a['acquired_at']>=$cutoff.' 00:00:00')return array_replace($base,['status'=>'HOLD_INDEX_LINEAGE']);
        $index=[];
        foreach($a['rows'] as $row){
            if($row['date']>=$cutoff||$row['date']<$history['from']||$row['date']>$history['to'])continue;
            $index[$row['date']]=(float)$row['values']['close'];
        }
        $base['index_evidence']=array_intersect_key($a,array_flip(['source_sha256','source_url','rights_reference','acquired_at']))+['basis'=>'PRICE_INDEX_POINTS','dates'=>array_keys($index)];
        if(count($index)<2)return $base+['status'=>'HOLD_INSUFFICIENT_INDEX_DATES'];
        foreach($history['series'] as $s){
            if(!in_array($s['source'],['TWSE_DAILY','TWSE_MONTHLY'],true)||$s['integrity']!=='RAW_HASH_VERIFIED'||$s['price_basis']!=='SOURCE_REPORTED_UNVERIFIED'||$s['currency']!=='TWD')continue;
            $c=['source'=>$s['source'],'stock_basis'=>$s['price_basis'],'index_basis'=>'PRICE_INDEX_POINTS','matched_dates'=>[],'missing_index_dates'=>[],'stock_only_dates'=>[],'daily_gap_diagnosis'=>[],'measurement'=>null];
            $stock=[];
            foreach($s['rows'] as $r){
                if(!is_string($r['locally_observed_at']??null)||$r['locally_observed_at']>=$cutoff.' 00:00:00'||!preg_match('/^[a-f0-9]{64}$/D',(string)($r['source_sha256']??''))||!is_numeric($r['close']??null)||!is_finite((float)$r['close'])||$r['close']<=0||isset($stock[$r['date']]))throw new \RuntimeException('II_INVESTOR_COMPARISON_ROW_LINEAGE');
                if($r['date']>=$cutoff)throw new \RuntimeException('II_INVESTOR_COMPARISON_CUTOFF');
                $stock[$r['date']]=$r;
            }
            $dates=array_values(array_intersect(array_keys($index),array_keys($stock)));
            $c['matched_dates']=$dates;
            if(count($dates)<2){$base['comparisons'][]=$c+['status'=>'HOLD_INSUFFICIENT_COMMON_DATES'];continue;}
            $first=$dates[0];$last=end($dates);
            $within=fn($d)=>$d>=$first&&$d<=$last;
            $c['missing_index_dates']=array_values(array_diff(array_filter(array_keys($index),$within),$dates));
            $c['stock_only_dates']=array_values(array_diff(array_filter(array_keys($stock),$within),$dates));
            if($s['source']==='TWSE_DAILY')foreach($c['missing_index_dates'] as $date){
                $c['daily_gap_diagnosis'][]=app(TaiwanLocalHistory::class)->diagnoseDailyDate($owner,substr($identity,0,4),$date,$cutoff);
            }
            if($c['missing_index_dates']||$c['stock_only_dates']){$base['comparisons'][]=$c+['status'=>'HOLD_UNMATCHED_OBSERVED_DATES'];continue;}
            $sp=100*((float)$stock[$last]['close']/(float)$stock[$first]['close']-1);
            $ip=100*($index[$last]/$index[$first]-1);
            $c['measurement']=['from'=>$first,'to'=>$last,'matched_observations'=>count($dates),'stock_start'=>$stock[$first]['close'],'stock_end'=>$stock[$last]['close'],'index_start'=>$index[$first],'index_end'=>$index[$last],'stock_close_change_pct'=>$sp,'index_close_change_pct'=>$ip,'difference_pp'=>$sp-$ip,'stock_start_sha256'=>$stock[$first]['source_sha256'],'stock_end_sha256'=>$stock[$last]['source_sha256']];
            $base['comparisons'][]=$c+['status'=>'DESCRIPTIVE_PRICE_COMPARISON_ONLY'];
        }
        $base['status']=in_array('DESCRIPTIVE_PRICE_COMPARISON_ONLY',array_column($base['comparisons'],'status'),true)?'DESCRIPTIVE_PRICE_COMPARISON_ONLY':'HOLD_COMPARABLE_PRICE_SERIES';
        return $base;
    }
}
