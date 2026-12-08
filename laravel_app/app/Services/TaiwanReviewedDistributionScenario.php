<?php
namespace App\Services;

/** Exact historical distribution case, not an adjustment factor feed.
 * Observed price basis remains unverified. Stock entitlement is marked at
 * ex-date close, NOT assumed delivered or immediately sellable. */
final class TaiwanReviewedDistributionScenario
{
    public const METHOD='II_TAIWAN_REVIEWED_DISTRIBUTION_SCENARIO_V3';
    public function inspect(int $owner,array $costs):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))
            throw new \InvalidArgumentException('II_DISTRIBUTION_SCENARIO_OWNER');
        $costs=HistoricalCorporateActionMath::costs($costs);
        $base=['contract'=>self::METHOD,'identity'=>'2330@XTAI','source'=>'FINMIND','month'=>'2009-07',
            'scope'=>'ONE_REVIEWED_EVENT_CONDITIONAL_ENTITLEMENT_MARK_NOT_REALIZED_OR_VERIFIED_TOTAL_RETURN',
            'previous_date'=>'2009-07-14','ex_date'=>'2009-07-15','reported_record_date'=>'2009-07-21',
            'reported_distribution_date'=>'2009-08-11','date_source_url'=>'https://investor.tsmc.com/english/dividends/2008',
            'date_reviewed_on'=>'2026-12-08', // UTC date of the reviewed issuer page (Dec9 WIB)
           'cost_assumptions'=>$costs,'observations'=>0,
            'source_hashes'=>[],'issuer_manifest_sha256'=>null,'result'=>null,
            'price_basis_verified'=>false,'calendar_verified'=>false,'historical_identity_verified'=>false,
            'full_action_coverage_verified'=>false,'payment_verified'=>false,'stock_delivery_verified'=>false,
            'execution_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,
            'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'writes'=>0];
        if(now('UTC')->toDateString()<$base['date_reviewed_on'])return ['status'=>'NOT_YET_REVIEWED']+$base;
        try{$r=app(TaiwanLocalHistory::class)->currentFinMind($owner,'2330','2009-07-01','2009-07-31');}
        catch(\RuntimeException|\JsonException){return ['status'=>'HOLD_SOURCE_INTEGRITY']+$base;}
        $rows=$r['rows'];$base['observations']=count($rows);
        $base['source_hashes']=array_values(array_unique(array_column($rows,'source_sha256')));
        $base['locally_observed_at']=$r['locally_observed_at'];
        if(!$rows)return ['status'=>'MISSING_LOCAL_ARCHIVE']+$base;
        $ev=app(TaiwanIssuerDividendEvidence::class)->inspect('2330@XTAI',$base['ex_date'],$base['ex_date'],$rows);
        $base['issuer_manifest_sha256']=$ev['manifest_sha256'];
        if(count($ev['events'])!==1)return ['status'=>'HOLD_ISSUER_EVENT']+$base;
        $e=$ev['events'][0];
        if($e['new_per_old']<=1||$e['cash_per_old']<=0||$e['currency']!=='TWD')
            return ['status'=>'HOLD_ISSUER_EVENT_TERMS']+$base;
        $dates=array_column($rows,'date');$i=array_search($base['ex_date'],$dates,true);
        if($i===false||$i===0||$dates[$i-1]!==$base['previous_date']||min($rows[$i-1]['volume'],$rows[$i]['volume'])<=0)
            return ['status'=>'HOLD_EVENT_OBSERVED_DATE_PAIR']+$base;
        $a=$rows[$i-1];$b=$rows[$i];
        // Reuse the existing holding calculator ONLY as a counterfactual.
        // The assumed raw basis and single-event coverage are NOT attestations;
        // never propagate the calculator's owner-attested status.
        $hypothesis=HistoricalCorporateActionMath::netHolding([$a,$b],[
            ['date'=>$base['ex_date'],'type'=>'COMBINED','new_per_old'=>$e['new_per_old'],
                'cash_per_old'=>$e['cash_per_old'],'currency'=>'TWD']
        ],'unadjusted_close','TWD',true,$costs);
        if($hypothesis['status']!=='OWNER_ATTESTED_CONDITIONAL_NET_HOLDING')
            return ['status'=>'HOLD_CONDITIONAL_ARITHMETIC']+$base;
        // Compare like-for-like transaction costs without adding entitlement
        // to the reported prices. This is a sensitivity, not evidence that
        // the provider has adjusted prices or that either basis is correct.
        $priceOnly=HistoricalCorporateActionMath::netHolding([$a,$b],[],'unadjusted_close','TWD',true,$costs);
        if($priceOnly['status']!=='OWNER_ATTESTED_CONDITIONAL_NET_HOLDING')
            return ['status'=>'HOLD_CONDITIONAL_ARITHMETIC']+$base;
        $outlay=$a['close']*(1+$costs['buy_bps']/10000);
        $saleMultiplier=1-$costs['sell_bps']/10000;
        $netCash=$hypothesis['net_cash_entitlement_per_initial_share'];
        $base['result']=[
            'assumptions'=>'REPORTED_CLOSES_ASSUMED_RAW_ONE_EVENT_ONLY_FRACTIONAL_ENTITLEMENT_MARK_COSTS_HYPOTHETICAL',
            'previous_close'=>$a['close'],'ex_date_close'=>$b['close'],
            'price_only_change_pct'=>100*($b['close']/$a['close']-1),
            'cash_entitlement_per_initial_share'=>$e['cash_per_old'],
            'additional_stock_entitlement_per_initial_share'=>$e['stock_shares_per_old'],
            'theoretical_ex_right_reference_before_tick_rounding'=>($a['close']-$e['cash_per_old'])/$e['new_per_old'],
            'reference_formula_source'=>'https://www.twse.com.tw/en/announcement/ex-right/twt49u.html',
            'reference_price_observed_from_exchange'=>false,
            'gross_entitlement_mark_change_pct'=>$hypothesis['gross_holding_return_pct'],
            'hypothetical_net_equivalent_mark_change_pct'=>$hypothesis['net_holding_return_pct'],
            'cost_matched_price_only_net_change_pct'=>$priceOnly['net_holding_return_pct'],
            'conditional_entitlement_increment_pp'=>$hypothesis['net_holding_return_pct']-$priceOnly['net_holding_return_pct'],
            'price_only_break_even_exit_close'=>$outlay/$saleMultiplier,
            'conditional_entitlement_break_even_exit_close'=>max(0.0,$outlay-$netCash)/($e['new_per_old']*$saleMultiplier),
            'break_even_scope'=>'HYPOTHETICAL_CLOSE_MARK_ONLY_NOT_EXECUTABLE_PRICE_OR_ADJUSTMENT_BASIS_EVIDENCE',
            'hypothetical_capital_component_pct'=>$hypothesis['capital_component_net_pct'],
            'hypothetical_cash_component_pct'=>$hypothesis['cash_component_net_pct'],
            'cash_or_stock_received_on_ex_date_assumed'=>false,
            'settlement_and_actual_tax_not_verified'=>true];
        $base['reference_review']=app(FinMindDistributionReference::class)->inspect($owner,(float)$a['close'],
            $base['result']['theoretical_ex_right_reference_before_tick_rounding']);
        // Keep the hypothetical arithmetic visible, but explicitly expose
        // any contradictory reference; no admission or automatic adjustment.
        $report=['status'=>'CONDITIONAL_COMBINED_DISTRIBUTION_MARK_CALCULATED']+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
