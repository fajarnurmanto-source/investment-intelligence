<?php
namespace App\Services;

/** Current descriptive ratios from exact issuer-reviewed versions only.
 * No annualization, market-price join, valuation, historical vintage or model admission. */
final class InvestorReviewedFinancials
{
    public function inspect(array $income,array $balance):array
    {
        $flags=['valuation_admitted'=>false,'ttm_verified'=>false,'predictive_admitted'=>false,
            'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $i=app(TwseIncomeBasisReview::class)->inspect($income);
        $b=app(TwseBalanceBasisReview::class)->inspect($balance);
        $out=['income_review'=>$i,'balance_review'=>$b,'ratios'=>[],
            'status'=>'HOLD_EXACT_FINANCIAL_BASIS']+$flags;
        if(($income['rights_reference']??null)!==TwseIncomeEvidence::RIGHTS
            ||($balance['rights_reference']??null)!==TwseBalanceEvidence::RIGHTS
            ||$i['status']!=='SCOPED_ISSUER_REPORT_CROSSCHECK_RESEARCH_ONLY'
            ||$b['status']!=='SCOPED_ISSUER_BALANCE_CROSSCHECK_RESEARCH_ONLY')return $out;
        $ir=$i['review'];$br=$b['review'];
        foreach(['identity','current_profile_sha256','fiscal_year_reported','quarter_reported','period_end','currency','monetary_scale','source_document_url'] as $k){
            if($ir[$k]!==$br[$k])return $out;
        }
        $iv=$ir['values'];$bv=$br['verified_values'];
        $ratio=static function($num,$den,float $scale=1):?float{
            if(!is_numeric($num)||!is_numeric($den)||!is_finite((float)$num)||!is_finite((float)$den)||(float)$den<=0)return null;
            $v=(float)$num/(float)$den*$scale;
            return is_finite($v)?$v:null;
        };
        $out['ratios']=[
            'gross_margin_pct'=>$ratio($iv['gross_profit_reported'],$iv['revenue_reported'],100),
            'operating_margin_pct'=>$ratio($iv['operating_profit_reported'],$iv['revenue_reported'],100),
            'net_margin_pct'=>$ratio($iv['net_income_reported'],$iv['revenue_reported'],100),
            'current_ratio'=>$ratio($bv['current_assets_reported'],$bv['current_liabilities_reported']),
            'liabilities_to_assets_pct'=>$ratio($bv['total_liabilities_reported'],$bv['total_assets_reported'],100),
        ];
        $out['status']='REVIEWED_DESCRIPTIVE_RATIOS_ONLY';
        $out['period_start']=$ir['period_start'];$out['period_end']=$ir['period_end'];
        return $out;
    }
}
