<?php
namespace App\Services;

/** Exact-version issuer report cross-check, never a historical/PIT or valuation admission. */
final class TwseBalanceBasisReview
{
    public function inspect(array $evidence):array
    {
        $flags=['document_locally_archived'=>false,'period_basis_generalized'=>false,'book_value_per_share_verified'=>false,'original_filing_vintage_verified'=>false,'historical_identity_verified'=>false,'valuation_admitted'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        if(($evidence['as_of']??null)!==null)return ['status'=>'HOLD_REVIEW_NOT_PIT_ADMITTED']+$flags;
        if(($evidence['status']??null)!=='SOURCE_REPORTED_BALANCE_RESEARCH_ONLY')return ['status'=>'HOLD_SOURCE_EVIDENCE']+$flags;
        $raw=file_get_contents(resource_path('data/twse-reviewed-balance-basis.json'),false,null,0,100001);
        if(!is_string($raw)||strlen($raw)>100000)throw new \RuntimeException('II_TWSE_BALANCE_REVIEW_BYTES');
        $registry=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(($registry['contract']??null)!=='II_TWSE_REVIEWED_BALANCE_BASIS_V1'||!is_array($registry['reviews']??null)||!array_is_list($registry['reviews'])||count($registry['reviews'])>100)throw new \RuntimeException('II_TWSE_BALANCE_REVIEW_SCHEMA');
        $row=$evidence['row']??[];$matches=[];
        foreach($registry['reviews'] as $r){
            if(($r['identity']??null)!==($evidence['identity']??null)||($r['source_sha256']??null)!==($evidence['source_sha256']??null)||($r['current_profile_sha256']??null)!==($evidence['current_profile_sha256']??null))continue;
            $fields=['current_assets_reported','noncurrent_assets_reported','total_assets_reported','current_liabilities_reported','noncurrent_liabilities_reported','total_liabilities_reported','parent_equity_reported','total_equity_reported'];
            if(!is_array($r['verified_values']??null)||array_keys($r['verified_values'])!==$fields||!is_array($r['unverified_values']??null)||array_keys($r['unverified_values'])!==['book_value_per_share_reported']||($r['currency']??null)!=='TWD'||($r['monetary_scale']??null)!==1000||($r['period_basis']??null)!=='PERIOD_END'||!is_string($r['period_end']??null)||!UnifiedHistoricalMarketData::date($r['period_end'])||$r['period_end']>($r['report_date']??''))throw new \RuntimeException('II_TWSE_BALANCE_REVIEW_SCHEMA');
            if(($r['report_date']??null)!==($row['report_date']??null)||($r['fiscal_year_reported']??null)!==($row['fiscal_year_reported']??null)||($r['quarter_reported']??null)!==($row['quarter_reported']??null)||($r['verified_values']+$r['unverified_values'])!==($row['values']??null))return ['status'=>'HOLD_REVIEW_VALUE_MISMATCH']+$flags;
            if(!is_string($r['review_date']??null)||!UnifiedHistoricalMarketData::date($r['review_date'])||$r['review_date']>now('UTC')->toDateString())return ['status'=>'HOLD_REVIEW_DATE']+$flags;
            $matches[]=$r;
        }
        if(count($matches)!==1)return ['status'=>$matches?'HOLD_REVIEW_CONFLICT':'HOLD_NO_EXACT_VERSION_REVIEW']+$flags;
        return ['status'=>'SCOPED_ISSUER_BALANCE_CROSSCHECK_RESEARCH_ONLY','verified_field_count'=>8,'review'=>$matches[0],'registry_sha256'=>hash('sha256',$raw)]+$flags;
    }
}
