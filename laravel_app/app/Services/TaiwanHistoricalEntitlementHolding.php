<?php
namespace App\Services;

/** Owner-local retrospective sensitivity across known issuer distributions.
 * Monthly receipt coverage is necessary but not a verified exchange calendar.
 * No auto-adjustment, reinvestment, settlement assertion or model admission. */
final class TaiwanHistoricalEntitlementHolding
{
    public const METHOD='II_TAIWAN_HISTORICAL_ENTITLEMENT_HOLDING_V2';

    public function inspect(int $owner,string $identity,string $from,string $to,array $costs):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||
            !in_array($identity,['2330@XTAI','2303@XTAI'],true)||
            !UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||
            $from<'1999-01-01'||$to>'2009-12-31'||$from>=$to)
            throw new \InvalidArgumentException('II_HISTORICAL_ENTITLEMENT_SCOPE');
        $costs=HistoricalCorporateActionMath::costs($costs);
        $base=['contract'=>self::METHOD,'identity'=>$identity,'from'=>$from,'to'=>$to,
            'source'=>'FINMIND','currency'=>'TWD','cost_assumptions'=>$costs,
            'scope'=>'REPORTED_CLOSES_ASSUMED_RAW_KNOWN_DISTRIBUTIONS_ONLY_FRACTIONAL_MARK_NOT_REALIZED_RETURN',
            'observations'=>0,'source_hashes'=>[],'locally_observed_at'=>null,
            'issuer_manifest_sha256'=>null,'missing_receipt_months'=>[],'missing_event_dates'=>[],
            'known_events'=>[],'excluded_entry_date_events'=>[],'other_action_leads'=>[],
            'reference_review'=>null,'capital_reduction_review'=>null,'result'=>null,
            'calendar_verified'=>false,'historical_identity_verified'=>false,'price_basis_verified'=>false,
            'full_action_coverage_verified'=>false,'payment_verified'=>false,'stock_delivery_verified'=>false,
            'execution_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,
            'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'writes'=>0];
        $report=static function(string $status,array $b):array{
            $r=['status'=>$status]+$b;
            return $r+['report_sha256'=>hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
        };
        try{
            $r=app(TaiwanLocalHistory::class)->currentFinMind($owner,substr($identity,0,4),$from,$to);
            $rows=$r['rows'];$base['observations']=count($rows);
            $base['locally_observed_at']=$r['locally_observed_at'];
            $base['source_hashes']=array_values(array_unique(array_column($rows,'source_sha256')));
            $evidence=app(TaiwanIssuerDividendEvidence::class)->inspect($identity,$from,$to,$rows);
        }catch(\RuntimeException|\JsonException){return $report('HOLD_SOURCE_INTEGRITY',$base);}
        $base['issuer_manifest_sha256']=$evidence['manifest_sha256'];
        if($evidence['status']==='NOT_YET_REVIEWED')return $report('NOT_YET_REVIEWED',$base);
        $base['other_action_leads']=$evidence['other_action_leads']??[];
        $byDate=array_column($rows,null,'date');$months=[];
        foreach($rows as $r)$months[substr($r['date'],0,7)]=true;
        for($d=new \DateTimeImmutable(substr($from,0,7).'-01');$d->format('Y-m')<=substr($to,0,7);$d=$d->modify('+1 month')){
            $month=$d->format('Y-m');
            if(!isset($months[$month]))$base['missing_receipt_months'][]=$month;
        }
        $actions=[];
        foreach($evidence['events'] as $e){
            // Entry is at close, after that day's ex-date transition.
            if($e['ex_date']===$from){$base['excluded_entry_date_events'][]=$e['ex_date'];continue;}
            $base['known_events'][]=$e;
            if(!isset($byDate[$e['ex_date']])||$byDate[$e['ex_date']]['volume']<=0)$base['missing_event_dates'][]=$e['ex_date'];
            $actions[]=['date'=>$e['ex_date'],'type'=>$e['new_per_old']>1?($e['cash_per_old']>0?'COMBINED':'STOCK_DIVIDEND'):'CASH_DIVIDEND',
                'new_per_old'=>$e['new_per_old'],'cash_per_old'=>$e['cash_per_old'],'currency'=>$e['currency']];
        }
        if($base['other_action_leads']){
            // Only this exact reviewed event is supported. An interval
            // touching the risk window without the complete price pair
            // remains unresolved, even if its legal date is present.
            if($identity!=='2303@XTAI'||count($base['other_action_leads'])!==1||
                $from>UmcReviewedCapitalReduction::PRIOR_DATE||$to<UmcReviewedCapitalReduction::CONVERSION)
                return $report('HOLD_UNRESOLVED_OTHER_ACTION',$base);
            $review=app(UmcReviewedCapitalReduction::class)->inspect($owner);
            $base['capital_reduction_review']=$review;
            if($review['status']!=='CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_CALCULATED'||
                !isset($byDate[UmcReviewedCapitalReduction::PRIOR_DATE],$byDate[UmcReviewedCapitalReduction::CONVERSION])||
                $review['result']['previous_close']!==$byDate[UmcReviewedCapitalReduction::PRIOR_DATE]['close']||
                $review['result']['conversion_date_close']!==$byDate[UmcReviewedCapitalReduction::CONVERSION]['close']||
                array_diff($review['source_hashes'],$base['source_hashes']))
                return $report('HOLD_UNRESOLVED_OTHER_ACTION',$base);
            $actions[]=['date'=>UmcReviewedCapitalReduction::CONVERSION,'type'=>'CAPITAL_REDUCTION',
                'new_per_old'=>$review['result']['conditional_new_units_per_old'],
                'cash_per_old'=>$review['result']['derived_gross_return_of_capital_per_old'],'currency'=>'TWD'];
            // This service has no owner-specific capital tax attestation;
            // do not permit a supplied sensitivity to be mistaken for net.
            $costs['capital_return_tax_pct']=null;$base['cost_assumptions']=$costs;
        }
        if($base['missing_receipt_months'])return $report('HOLD_MONTHLY_RECEIPT_GAPS',$base);
        if(!isset($byDate[$from],$byDate[$to])||min($byDate[$from]['volume'],$byDate[$to]['volume'])<=0)
            return $report('HOLD_EXACT_ENTRY_EXIT_OBSERVATIONS',$base);
        if($base['missing_event_dates'])return $report('HOLD_KNOWN_EVENT_OBSERVATIONS',$base);
        // Absence in this manifest does not establish zero distributions.
        if(!$actions)return $report('HOLD_NO_REVIEWED_EVENT_IN_HOLDING',$base);
        if($identity==='2330@XTAI'&&isset($byDate['2009-07-14'],$byDate['2009-07-15'])&&$from<'2009-07-15'){
            $event=array_values(array_filter($actions,fn($a)=>$a['date']==='2009-07-15'))[0]??null;
            if($event){
                $previous=(float)$byDate['2009-07-14']['close'];
                $base['reference_review']=app(FinMindDistributionReference::class)->inspect($owner,$previous,
                    ($previous-$event['cash_per_old'])/$event['new_per_old']);
                if(in_array($base['reference_review']['status'],['HOLD_REPORTED_PREVIOUS_CLOSE_DIFFERENCE','HOLD_REFERENCE_INTEGRITY','HOLD_REFERENCE_LINEAGE'],true))
                    return $report('HOLD_EVENT_REFERENCE_CONFLICT',$base);
            }
        }
        // Reuse the existing mathematical engine, explicitly counterfactual.
        $holding=HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$costs);
        $price=HistoricalCorporateActionMath::netHolding($rows,[],'unadjusted_close','TWD',true,$costs);
        if(!in_array($holding['status'],['OWNER_ATTESTED_CONDITIONAL_NET_HOLDING','CONDITIONAL_GROSS_HOLDING_CAPITAL_TAX_UNKNOWN'],true)||
            $price['status']!=='OWNER_ATTESTED_CONDITIONAL_NET_HOLDING')
            return $report('HOLD_CONDITIONAL_ARITHMETIC',$base);
        $base['result']=['known_event_count'=>count($actions),'entry_close'=>$holding['entry_close'],'exit_close'=>$holding['exit_close'],
            'share_units_at_exit'=>$holding['share_units_at_exit'],
            'gross_cash_entitlement_per_initial_share'=>$holding['gross_cash_entitlement_per_initial_share'],
            'net_cash_entitlement_per_initial_share'=>$holding['net_cash_entitlement_per_initial_share'],
            'hypothetical_gross_entitlement_return_pct'=>$holding['gross_holding_return_pct'],
            'hypothetical_net_entitlement_return_pct'=>$holding['net_holding_return_pct'],
            'cost_matched_price_only_net_return_pct'=>$price['net_holding_return_pct'],
            'conditional_entitlement_increment_pp'=>$holding['net_holding_return_pct']===null?null:$holding['net_holding_return_pct']-$price['net_holding_return_pct'],
            'gross_dividend_entitlement_per_initial_share'=>$holding['gross_dividend_entitlement_per_initial_share'],
            'gross_return_of_capital_per_initial_share'=>$holding['gross_return_of_capital_per_initial_share'],
            'net_dividend_entitlement_per_initial_share'=>$holding['net_dividend_entitlement_per_initial_share'],
            'net_return_of_capital_per_initial_share'=>$holding['net_return_of_capital_per_initial_share'],
            'cost_adjusted_before_cash_tax_return_pct'=>$holding['cost_adjusted_before_cash_tax_return_pct'],
            'capital_return_tax_assumption_missing'=>$holding['capital_return_tax_assumption_missing'],
            'hypothetical_capital_component_pct'=>$holding['capital_component_net_pct'],
            'hypothetical_cash_component_pct'=>$holding['cash_component_net_pct'],
            'cash_reinvested'=>false,'fractional_entitlement_mark_only'=>true];
        return $report($holding['capital_return_tax_assumption_missing']?
            'CONDITIONAL_MIXED_ACTION_GROSS_HOLDING_CAPITAL_TAX_UNKNOWN':'CONDITIONAL_KNOWN_DISTRIBUTIONS_HOLDING_CALCULATED',$base);
    }
}
