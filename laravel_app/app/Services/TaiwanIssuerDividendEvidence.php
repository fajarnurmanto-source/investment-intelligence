<?php
namespace App\Services;

/** Reviewed public factual amounts, not a raw provider archive or complete
 * action package. Common shares only; never mix ADS amounts/dates. */
final class TaiwanIssuerDividendEvidence
{
    /** Count candidate feature/outcome windows crossing known issuer
     * events; no claim that other windows have complete action coverage.
     * Treat any known event in the full feature-to-outcome interval as
     * potentially affected until price adjustment is reconciled. */
    public function windowDiagnostics(array $windows,array $dates):array
    {
        $affected=0;$matured=0;$feature=0;$outcome=0;$unresolved=0;
        foreach($windows as $v){
            $featureStart=$v['feature_start'];$anchor=$v['date'];$end=$v['end'];
            $inFeature=false;$inOutcome=false;
            foreach($dates as $date){
                if($date>=$featureStart&&$date<=$anchor)$inFeature=true;
                if($date>$anchor&&$date<=$end)$inOutcome=true;
            }
            if(!$inFeature&&!$inOutcome)continue;
            $affected++;$feature+=(int)$inFeature;$outcome+=(int)$inOutcome;
            if($v['y']===null)$unresolved++;else $matured++;
        }
        return ['candidate_feature_windows'=>count($windows),'known_action_affected_windows'=>$affected,
            'affected_feature_windows'=>$feature,'affected_outcome_windows'=>$outcome,
            'affected_matured_windows'=>$matured,'affected_unresolved_windows'=>$unresolved,
            'other_windows'=>count($windows)-$affected,'scope'=>'DESCRIPTIVE_KNOWN_EVENT_OVERLAP_NOT_CLEAN_SAMPLE_OR_ADJUSTED_RETURN',
            'action_coverage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }

    public function inspect(string $identity,string $from,string $to,array $rows):array
    {
        if(!in_array($identity,['2330@XTAI','2303@XTAI'],true)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to)
            throw new \InvalidArgumentException('II_ISSUER_DIVIDEND_SCOPE');
        $umc=$identity==='2303@XTAI';
        $raw=file_get_contents(resource_path('data/'.($umc?'umc':'tsmc').'-reviewed-dividend-facts-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!==($umc?'II_UMC_REVIEWED_COMMON_SHARE_DIVIDEND_FACTS_V1':'II_TSMC_REVIEWED_COMMON_SHARE_DIVIDEND_FACTS_V1')||$m['identity']!==$identity||
            $m['currency']!=='TWD'||count($m['rows'])!==($umc?10:11)||!UnifiedHistoricalMarketData::date($m['reviewed_on']))
            throw new \RuntimeException('II_ISSUER_DIVIDEND_MANIFEST');
        $base=['status'=>'NOT_YET_REVIEWED','source_url'=>$m['source_url'],'reviewed_on'=>$m['reviewed_on'],
            'manifest_sha256'=>hash('sha256',$raw),'scope'=>$m['scope'],'events'=>[],'known_event_dates'=>[],
            'full_action_coverage_verified'=>false,'price_basis_verified'=>false,'payment_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        if(now('UTC')->toDateString()<$m['reviewed_on'])return $base;
        $prices=array_column($rows,null,'date');$previous='';$events=[];
        foreach($m['rows'] as $v){
            $day=$v['ex_date'];
            if(!UnifiedHistoricalMarketData::date($day)||$day<=$previous||
                !is_numeric($v['stock_shares_per_old'])||!is_finite((float)$v['stock_shares_per_old'])||$v['stock_shares_per_old']<0||
                !is_numeric($v['cash_per_old'])||!is_finite((float)$v['cash_per_old'])||$v['cash_per_old']<0||
                ($v['stock_shares_per_old']==0&&$v['cash_per_old']==0))throw new \RuntimeException('II_ISSUER_DIVIDEND_FACT');
            $previous=$day;
            if($day<$from||$day>$to)continue;
            $events[]=$v+['new_per_old'=>1+$v['stock_shares_per_old'],'currency'=>'TWD',
                'price_on_ex_date_present'=>isset($prices[$day]),'price_source_sha256'=>$prices[$day]['source_sha256']??null,
                'status'=>'ISSUER_REPORTED_DISTRIBUTION_NOT_ALL_ACTIONS_VERIFIED'];
        }
        $out=array_replace($base,['status'=>$events?'REVIEWED_ISSUER_EVENTS':'NO_REVIEWED_EVENT_IN_RANGE_NOT_ZERO_DISTRIBUTION',
            'events'=>$events,'known_event_dates'=>array_column($events,'ex_date')]);
        if($umc){
            // A reported payment-year absence is not an exhaustive
            // corporate-action calendar or an inferred zero total return.
            if($m['reported_no_distribution_years']!==[2009]||count($m['other_action_leads'])!==1)
                throw new \RuntimeException('II_ISSUER_DIVIDEND_FACT');
            $out['reported_no_distribution_years']=array_values(array_filter($m['reported_no_distribution_years'],
                fn($year)=>$from<=$year.'-12-31'&&$to>=$year.'-01-01'));
            $lead=$m['other_action_leads'][0];
            if($lead['kind']!=='CAPITAL_REDUCTION'||!UnifiedHistoricalMarketData::date($lead['reported_effective_date'])||
                $lead['new_per_old']!==null||$lead['cash_per_old']!==null)
                throw new \RuntimeException('II_ISSUER_ACTION_LEAD');
            // The reviewed legal date is not the trading transition.
            // Hold any overlap through the announced conversion, without
            // promoting the lead into a verified action or dividend.
            $out['other_action_leads']=UmcReviewedCapitalReduction::overlaps($from,$to)?
                [$lead+['reviewed_conversion_context'=>UmcReviewedCapitalReduction::facts()]]:[];
            $out['distribution_year_basis']='PAYMENT_YEAR_NOT_FISCAL_EARNINGS_YEAR';
            $out['other_action_coverage_verified']=false;
        }
        return $out;
    }
}
