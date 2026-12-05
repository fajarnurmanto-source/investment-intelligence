<?php
namespace App\Services;

/** Catalog-qualified, manually acquired monthly revenue observations.
 * The table generation date is not an issuer filing timestamp. */
final class TwseMonthlyRevenueEvidence
{
    public const SOURCE='TWSE_MONTHLY_REVENUE';
    public const URL='https://openapi.twse.com.tw/v1/opendata/t187ap05_L';
    public const RIGHTS='TWSE listed company monthly revenue summary, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/en/datasets/18420';
    private const FIELDS=[
        'monthly_revenue_reported'=>'營業收入-當月營收',
        'previous_month_revenue_reported'=>'營業收入-上月營收',
        'prior_year_month_revenue_reported'=>'營業收入-去年當月營收',
        'month_change_pct_reported'=>'營業收入-上月比較增減(%)',
        'year_change_pct_reported'=>'營業收入-去年同月增減(%)',
        'cumulative_revenue_reported'=>'累計營業收入-當月累計營收',
        'prior_year_cumulative_revenue_reported'=>'累計營業收入-去年累計營收',
        'cumulative_change_pct_reported'=>'累計營業收入-前期比較增減(%)',
    ];
    public static function normalize(array $rows):array
    {
        if(!array_is_list($rows)||!$rows||count($rows)>10000)throw new \RuntimeException('II_TWSE_REVENUE_SCHEMA');
        $out=[];
        foreach($rows as $r){
            if(!is_array($r))throw new \RuntimeException('II_TWSE_REVENUE_SCHEMA');
            foreach(array_merge(['出表日期','資料年月','公司代號','公司名稱','產業別','備註'],array_values(self::FIELDS)) as $k)if(!array_key_exists($k,$r))throw new \RuntimeException('II_TWSE_REVENUE_SCHEMA');
            $date=$r['出表日期'];$month=$r['資料年月'];$code=$r['公司代號'];$name=$r['公司名稱'];
            if(!is_string($date)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$date,$d)||!is_string($month)||!preg_match('/^([0-9]{3})(0[1-9]|1[0-2])$/D',$month,$m)||!is_string($code)||!preg_match('/^[A-Z0-9]{2,16}$/D',$code)||!is_string($name)||trim($name)===''||strlen($name)>500||!preg_match('//u',$name)||preg_match('/[\x00-\x1f\x7f]/',$name))throw new \RuntimeException('II_TWSE_REVENUE_SCOPE');
            $reported=sprintf('%04d-%s-%s',(int)$d[1]+1911,$d[2],$d[3]);
            $period=sprintf('%04d-%s',(int)$m[1]+1911,$m[2]);
            if(!UnifiedHistoricalMarketData::date($reported)||$reported>now('Asia/Taipei')->toDateString()||$period<'2000-01'||$period>=substr($reported,0,7))throw new \RuntimeException('II_TWSE_REVENUE_DATE');
            $id=$code.'@XTAI';$key=$id.':'.$period;
            if(isset($out[$key]))throw new \RuntimeException('II_TWSE_REVENUE_DUPLICATE');
            $values=[];
            foreach(self::FIELDS as $k=>$field){
                $v=$r[$field];
                if($v===null||$v===''){$values[$k]=null;continue;}
                // Published percentage strings can have full floating-point
                // precision. Preserve them exactly, without converting to float.
                // Monetary fields retain the stricter existing decimal bound.
                $pattern=str_ends_with($k,'_pct_reported')
                    ?'/^-?[0-9]{1,20}(?:\.[0-9]{1,32})?$/D'
                    :'/^-?[0-9]{1,20}(?:\.[0-9]{1,8})?$/D';
                if(!is_string($v)||!preg_match($pattern,$v))throw new \RuntimeException('II_TWSE_REVENUE_DECIMAL');
                $values[$k]=$v;
            }
            if($values['monthly_revenue_reported']===null)throw new \RuntimeException('II_TWSE_REVENUE_MISSING_AMOUNT');
            $out[$key]=['identity'=>$id,'company_name_reported'=>$name,'report_date'=>$reported,'month_reported'=>$period,'amount_basis'=>'SOURCE_REPORTED_UNITS_NOT_VERIFIED','period_basis'=>'SOURCE_REPORTED_MONTH_AND_CUMULATIVE_NOT_INDEPENDENTLY_VERIFIED','values'=>$values];
        }
        return array_values($out);
    }

    public function inspect(int $owner,string $identity,?string $asOf=null):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_REVENUE_SCOPE');
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,'ALL',$asOf);
        if($r&&$r['rights_reference']!==self::RIGHTS)throw new \RuntimeException('II_TWSE_REVENUE_RIGHTS');
        $rows=array_values(array_filter($r['rows']??[],fn($v)=>$v['identity']===$identity));
        $profile=app(IssuerReferenceProfiles::class)->inspect($owner,$identity,$asOf);
        $status='MISSING';$row=null;
        if(count($rows)>1)$status='HOLD_MULTIPLE_REPORTED_PERIODS';
        elseif(count($rows)===1){
            if($profile['status']!=='CURRENT_REPORTED_PROFILE')$status='HOLD_CURRENT_ISSUER_PROFILE';
            elseif($asOf!==null&&($r['acquired_at']>=$asOf.' 00:00:00'||$rows[0]['report_date']>=$asOf||$profile['locally_observed_at']>=$asOf.' 00:00:00'||$profile['profile']['report_date']>=$asOf))$status='HOLD_CUTOFF';
            else{$row=$rows[0];$status='SOURCE_REPORTED_MONTH_RESEARCH_ONLY';}
        }
        return ['identity'=>$identity,'status'=>$status,'row'=>$row,'source_sha256'=>$r['source_sha256']??null,'source_url'=>$r['source_url']??null,'locally_observed_at'=>$r['acquired_at']??null,'rights_reference'=>$r['rights_reference']??null,'current_profile_sha256'=>$profile['source_sha256'],'as_of'=>$asOf,'historical_identity_verified'=>false,'original_filing_vintage_verified'=>false,'historical_coverage_verified'=>false,'ttm_verified'=>false,'valuation_admitted'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
