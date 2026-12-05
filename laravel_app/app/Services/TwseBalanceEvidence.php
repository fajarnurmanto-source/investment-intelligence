<?php
namespace App\Services;

/** Official catalog schema; live pilot must validate the actual JSON before
 * storing. Current general-industry balance sheets, not historical filings. */
final class TwseBalanceEvidence
{
    public const SOURCE='TWSE_BALANCE_GENERAL';
    public const URL='https://openapi.twse.com.tw/v1/opendata/t187ap07_L_ci';
    public const RIGHTS='TWSE general industry listed company balance sheet, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/94831';
    private const FIELDS=['current_assets_reported'=>'流動資產','noncurrent_assets_reported'=>'非流動資產','total_assets_reported'=>'資產總計','current_liabilities_reported'=>'流動負債','noncurrent_liabilities_reported'=>'非流動負債','total_liabilities_reported'=>'負債總計','parent_equity_reported'=>'歸屬於母公司業主之權益合計','total_equity_reported'=>'權益總計','book_value_per_share_reported'=>'每股參考淨值'];
    public static function normalize(array $rows):array{
        return TwseIncomeEvidence::normalizeReported($rows,self::FIELDS,'SOURCE_REPORTED_BALANCE_SHEET_DATE_NOT_INDEPENDENTLY_VERIFIED');
    }
    public function inspect(int $owner,string $identity,?string $asOf=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_BALANCE_SCOPE');
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,'ALL',$asOf);
        $rows=array_values(array_filter($r['rows']??[],fn($v)=>$v['identity']===$identity));
        $profile=app(IssuerReferenceProfiles::class)->inspect($owner,$identity,$asOf);
        $row=null;$status='MISSING';
        if(count($rows)>1)$status='HOLD_MULTIPLE_REPORTED_PERIODS';
        elseif(count($rows)===1){
            if($profile['status']!=='CURRENT_REPORTED_PROFILE')$status='HOLD_CURRENT_ISSUER_PROFILE';
            elseif($asOf!==null&&($r['acquired_at']>=$asOf.' 00:00:00'||$rows[0]['report_date']>=$asOf||$profile['locally_observed_at']>=$asOf.' 00:00:00'||$profile['profile']['report_date']>=$asOf))$status='HOLD_CUTOFF';
            else{$row=$rows[0];$status='SOURCE_REPORTED_BALANCE_RESEARCH_ONLY';}
        }
        return ['identity'=>$identity,'status'=>$status,'row'=>$row,'source_sha256'=>$r['source_sha256']??null,'source_url'=>$r['source_url']??null,'locally_observed_at'=>$r['acquired_at']??null,'rights_reference'=>$r['rights_reference']??null,'current_profile_sha256'=>$profile['source_sha256'],'as_of'=>$asOf,'historical_identity_verified'=>false,'original_filing_vintage_verified'=>false,'valuation_admitted'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
