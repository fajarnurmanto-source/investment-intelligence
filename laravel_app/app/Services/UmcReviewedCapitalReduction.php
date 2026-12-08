<?php
namespace App\Services;

/** Reviewed factual extracts from UMC filings, not a raw filing archive or
 * a complete action calendar. Common shares only. Keep return of capital
 * distinct from ordinary dividends; no assumed tax basis or payment. */
final class UmcReviewedCapitalReduction
{
    public const METHOD='II_UMC_REVIEWED_CAPITAL_REDUCTION_V2';
    public const REVIEWED_ON='2026-12-08'; // UTC date of checkpoint128 review (Dec9 WIB)
    public const EFFECTIVE='2007-08-07';
    public const PRIOR_DATE='2007-09-19';
    public const SUSPENSION_FROM='2007-09-20';
    public const SUSPENSION_TO='2007-10-08';
    public const CONVERSION='2007-10-09';

    public static function overlaps(string $from,string $to):bool
    {
        // Conservative risk window: legal effective date through announced
        // conversion. Do not assume the legal date is a price adjustment.
        return $from<=self::CONVERSION&&$to>=self::EFFECTIVE;
    }

    public static function facts():array
    {
        $f=['identity'=>'2303@XTAI','currency'=>'TWD','reviewed_on'=>self::REVIEWED_ON,
            'scope'=>'REVIEWED_ISSUER_REPORTED_COMMON_SHARE_TERMS_NOT_ACTUAL_EXECUTION',
            'reported_effective_date'=>self::EFFECTIVE,
            'expected_prior_trading_date'=>self::PRIOR_DATE,
            'announced_suspension_from'=>self::SUSPENSION_FROM,
            'announced_suspension_to'=>self::SUSPENSION_TO,
            'announced_record_date'=>'2007-09-30',
            'announced_conversion_date'=>self::CONVERSION,
            'announced_cash_distribution_date'=>self::CONVERSION,
            'reported_old_issued_shares'=>18952184690,'reported_cancelled_shares'=>5739357807,
            'reported_new_issued_shares'=>13212826883,
            'reported_par_value_twd'=>10.0,'reported_reduction_pct'=>30.283357,
            'reported_conversion_pct'=>69.716643,
            'reported_capital_reduction_twd'=>57393578070,
            'annual_report_cash_distribution_million_twd'=>53911,
            'annual_report_treasury_shares_cancelled_million'=>348,
            'reported_dividend_income_fraction_of_cash_pct'=>0.137518,
            'source_urls'=>[
                'https://www.umc.com/en/News/press_release/Content/technology_related/20070823',
                'https://www.sec.gov/Archives/edgar/data/1033767/000130901407000519/exhibit1.htm',
                'https://www.umc.com/en/News/press_release/Content/investor/20071009',
                'https://www.sec.gov/Archives/edgar/data/1033767/000114554908000782/h02077e20vf.htm',
            ],
            'actual_shareholder_payment_verified'=>false,'actual_trading_resumption_verified'=>false,
            'historical_tax_treatment_verified'=>false,'fractional_share_cash_rounding_applied'=>false];
        return $f+['facts_sha256'=>hash('sha256',json_encode($f,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }

    public function inspect(int $owner):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))
            throw new \InvalidArgumentException('II_UMC_REDUCTION_OWNER');
        $f=self::facts();
        $base=['contract'=>self::METHOD,'identity'=>'2303@XTAI',
            'scope'=>'EXACT_ANNOUNCED_CONVERSION_GROSS_COUNTERFACTUAL_NOT_NET_OR_REALIZED_RETURN',
            'facts'=>null,'source'=>'FINMIND','observations'=>0,'source_hashes'=>[],
            'locally_observed_at'=>null,'unexpected_positive_volume_dates'=>[],
            'result'=>null,'price_basis_verified'=>false,'calendar_verified'=>false,
            'historical_identity_verified'=>false,'full_action_coverage_verified'=>false,
            'payment_verified'=>false,'execution_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,
            'requests'=>0,'writes'=>0];
        $report=static function(string $status,array $b):array{
            $r=['status'=>$status]+$b;
            return $r+['report_sha256'=>hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
        };
        if(now('UTC')->toDateString()<self::REVIEWED_ON)return $report('NOT_YET_REVIEWED',$base);
        $base['facts']=$f;
        try{$r=app(TaiwanLocalHistory::class)->currentFinMind($owner,'2303',self::PRIOR_DATE,self::CONVERSION);}
        catch(\RuntimeException|\JsonException){return $report('HOLD_SOURCE_INTEGRITY',$base);}
        $rows=$r['rows'];$base['observations']=count($rows);
        $base['source_hashes']=array_values(array_unique(array_column($rows,'source_sha256')));
        $base['locally_observed_at']=$r['locally_observed_at'];
        foreach($rows as $v)
            if($v['date']>=self::SUSPENSION_FROM&&$v['date']<=self::SUSPENSION_TO&&$v['volume']>0)
                $base['unexpected_positive_volume_dates'][]=$v['date'];
        if($base['unexpected_positive_volume_dates'])return $report('HOLD_ANNOUNCED_SUSPENSION_CONFLICT',$base);
        $by=array_column($rows,null,'date');
        if(!isset($by[self::PRIOR_DATE],$by[self::CONVERSION])||
            min($by[self::PRIOR_DATE]['volume'],$by[self::CONVERSION]['volume'])<=0)
            return $report('HOLD_EXACT_CONVERSION_PRICE_PAIR',$base);
        $before=$by[self::PRIOR_DATE];$after=$by[self::CONVERSION];
        // Fractional theoretical entitlement per original share from the
        // issuer's reported conversion percentage and NT$10 par. The plan
        // allows subsequent changes; actual holder-level cash and rounding
        // are unverified. Do not apply ordinary dividend tax to this amount.
        $ratio=$f['reported_conversion_pct']/100;
        $cash=$f['reported_reduction_pct']/100*$f['reported_par_value_twd'];
        $h=HistoricalCorporateActionMath::netHolding([$before,$after],[
            ['date'=>self::CONVERSION,'type'=>'CAPITAL_REDUCTION','new_per_old'=>$ratio,'cash_per_old'=>$cash,'currency'=>'TWD']
        ],'unadjusted_close','TWD',true,['buy_bps'=>0,'sell_bps'=>0,'dividend_tax_pct'=>0]);
        if($h['status']!=='CONDITIONAL_GROSS_HOLDING_CAPITAL_TAX_UNKNOWN'||$h['net_holding_return_pct']!==null)
            return $report('HOLD_CONDITIONAL_ARITHMETIC',$base);
        $base['result']=['assumptions'=>'ASSUMED_RAW_CLOSES_ANNOUNCED_TERMS_FRACTIONAL_GROSS_MARK_NO_COSTS_OR_TAX',
            'previous_close'=>$before['close'],'conversion_date_close'=>$after['close'],
            'reported_price_only_change_pct'=>100*($after['close']/$before['close']-1),
            'conditional_new_units_per_old'=>$ratio,
            'derived_gross_return_of_capital_per_old'=>$cash,
            'derived_cash_scope'=>'REPORTED_REDUCTION_RATIO_TIMES_PAR_NOT_VERIFIED_HOLDER_PAYMENT',
            'hypothetical_gross_entitlement_return_pct'=>$h['gross_holding_return_pct'],
            'hypothetical_net_return_pct'=>$h['net_holding_return_pct'],'tax_assumption'=>null,
            'capital_return_tax_assumption_missing'=>$h['capital_return_tax_assumption_missing'],
            'cash_classification'=>'RETURN_OF_CAPITAL_NOT_ORDINARY_DIVIDEND',
            'cash_reinvested'=>false,'fractional_entitlement_mark_only'=>true];
        return $report('CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_CALCULATED',$base);
    }
}
