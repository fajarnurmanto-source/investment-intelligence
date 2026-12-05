<?php
namespace App\Services;

/** Repository-reviewed, exact-version issuer cross-checks. No inference of
 * other rows, later revisions, historical availability or training rights. */
final class TwseIncomeBasisReview
{
    public function inspect(array $evidence):array
    {
        $flags=['original_filing_vintage_verified'=>false,'historical_identity_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        // A repository review has no certified local observation timeline.
        // Never inject it into historical/PIT reads, even after the review day.
        if(($evidence['as_of']??null)!==null)return ['status'=>'HOLD_REVIEW_NOT_PIT_ADMITTED']+$flags;
        if(($evidence['status']??null)!=='SOURCE_REPORTED_PERIOD_RESEARCH_ONLY')return ['status'=>'HOLD_SOURCE_EVIDENCE']+$flags;
        $path=resource_path('data/twse-reviewed-income-basis.json');
        $raw=file_get_contents($path,false,null,0,100001);
        if(!is_string($raw)||strlen($raw)>100000)throw new \RuntimeException('II_TWSE_BASIS_REGISTRY_BYTES');
        $registry=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if(($registry['contract']??null)!=='II_TWSE_REVIEWED_BASIS_V1'||!is_array($registry['reviews']??null)||!array_is_list($registry['reviews'])||count($registry['reviews'])>100)throw new \RuntimeException('II_TWSE_BASIS_REGISTRY_SCHEMA');
        $row=$evidence['row']??[];
        $matches=[];
        foreach($registry['reviews'] as $r){
            if(($r['identity']??null)!==($evidence['identity']??null)||($r['source_sha256']??null)!==($evidence['source_sha256']??null)||($r['current_profile_sha256']??null)!==($evidence['current_profile_sha256']??null))continue;
            if(($r['report_date']??null)!==($row['report_date']??null)||($r['fiscal_year_reported']??null)!==($row['fiscal_year_reported']??null)||($r['quarter_reported']??null)!==($row['quarter_reported']??null)||($r['values']??null)!==($row['values']??null))return ['status'=>'HOLD_REVIEW_VALUE_MISMATCH']+$flags;
            if(!is_string($r['review_date']??null)||!UnifiedHistoricalMarketData::date($r['review_date'])||$r['review_date']>now('UTC')->toDateString())return ['status'=>'HOLD_REVIEW_DATE']+$flags;
            if(($r['currency']??null)!=='TWD'||($r['monetary_scale']??null)!==1000||($r['eps_scale']??null)!==1||($r['period_basis']??null)!=='YEAR_TO_DATE'||!is_string($r['period_start']??null)||!is_string($r['period_end']??null)||!UnifiedHistoricalMarketData::date($r['period_start'])||!UnifiedHistoricalMarketData::date($r['period_end'])||$r['period_start']>$r['period_end']||$r['period_end']>$row['report_date'])throw new \RuntimeException('II_TWSE_BASIS_REVIEW_SCHEMA');
            $matches[]=$r;
        }
        if(count($matches)!==1)return ['status'=>$matches?'HOLD_REVIEW_CONFLICT':'HOLD_NO_EXACT_VERSION_REVIEW']+$flags;
        return ['status'=>'SCOPED_ISSUER_REPORT_CROSSCHECK_RESEARCH_ONLY','review'=>$matches[0],'registry_sha256'=>hash('sha256',$raw),'document_locally_archived'=>false,'period_basis_generalized'=>false,'ttm_verified'=>false]+$flags;
    }
}
