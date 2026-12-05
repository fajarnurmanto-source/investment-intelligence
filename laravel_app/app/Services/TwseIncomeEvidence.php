<?php
namespace App\Services;

/** Taiwan general-industry reported-period income evidence.
 * Preserve exact decimal strings and source period; no unverified currency,
 * single-quarter, YTD or TTM interpretation. */
final class TwseIncomeEvidence
{
    public const SOURCE='TWSE_INCOME_GENERAL';
    public const URL='https://openapi.twse.com.tw/v1/opendata/t187ap06_L_ci';
    public const RIGHTS='TWSE general industry listed company income statement, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/en/datasets/91998';
    private const FIELDS=['revenue_reported'=>'營業收入','cost_reported'=>'營業成本','gross_profit_reported'=>'營業毛利（毛損）','operating_profit_reported'=>'營業利益（損失）','net_income_reported'=>'本期淨利（淨損）','parent_net_income_reported'=>'淨利（淨損）歸屬於母公司業主','basic_eps_reported'=>'基本每股盈餘（元）'];
    private static function decimal(mixed $v):?string{
        if($v===null||$v==='')return null;
        if(!is_string($v)||!preg_match('/^-?[0-9]{1,20}(?:\.[0-9]{1,8})?$/D',$v))throw new \RuntimeException('II_TWSE_INCOME_DECIMAL');
        return $v;
    }
    public static function normalize(array $rows):array{
        return self::normalizeReported($rows,self::FIELDS,'SOURCE_REPORTED_PERIOD_NOT_VERIFIED_YTD_OR_SINGLE_QUARTER');
    }
    /** Shared reported-period validation for the two fixed general-industry schemas. */
    public static function normalizeReported(array $rows,array $fields,string $periodBasis):array{
        if(!array_is_list($rows)||!$rows||count($rows)>10000)throw new \RuntimeException('II_TWSE_INCOME_SCHEMA');
        $out=[];
        foreach($rows as $r){
            if(!is_array($r))throw new \RuntimeException('II_TWSE_INCOME_SCHEMA');
            foreach(array_merge(['出表日期','年度','季別','公司代號','公司名稱'],array_values($fields)) as $k)if(!array_key_exists($k,$r))throw new \RuntimeException('II_TWSE_INCOME_SCHEMA');
            $date=$r['出表日期'];$year=$r['年度'];$quarter=$r['季別'];$code=$r['公司代號'];$name=$r['公司名稱'];
            if(!is_string($date)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$date,$m)||!is_string($year)||!preg_match('/^[0-9]{3}$/D',$year)||!is_string($quarter)||!preg_match('/^[1-4]$/D',$quarter)||!is_string($code)||!preg_match('/^[A-Z0-9]{2,16}$/D',$code)||!is_string($name)||trim($name)===''||strlen($name)>500||!preg_match('//u',$name)||preg_match('/[\x00-\x1f\x7f]/',$name))throw new \RuntimeException('II_TWSE_INCOME_SCOPE');
            $reported=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
            $fy=(int)$year+1911;
            if(!UnifiedHistoricalMarketData::date($reported)||$reported>now('Asia/Taipei')->toDateString()||$fy<2000||$fy>(int)substr($reported,0,4))throw new \RuntimeException('II_TWSE_INCOME_DATE');
            $id=$code.'@XTAI';$key=$id.':'.$fy.':'.$quarter;
            if(isset($out[$key]))throw new \RuntimeException('II_TWSE_INCOME_DUPLICATE');
            $v=[];foreach($fields as $k=>$field)$v[$k]=self::decimal($r[$field]);
            $out[$key]=['identity'=>$id,'company_name_reported'=>$name,'report_date'=>$reported,'fiscal_year_reported'=>$fy,'quarter_reported'=>(int)$quarter,
                'amount_basis'=>'SOURCE_REPORTED_UNITS_NOT_VERIFIED','period_basis'=>$periodBasis,'values'=>$v];
        }
        return array_values($out);
    }
    public function inspect(int $owner,string $identity,?string $asOf=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_INCOME_SCOPE');
        $s=app(OfficialMarketReferenceArchive::class);
        $r=$s->read($owner,self::SOURCE,'ALL',$asOf);
        $rows=array_values(array_filter($r['rows']??[],fn($v)=>$v['identity']===$identity));
        $profile=app(IssuerReferenceProfiles::class)->inspect($owner,$identity,$asOf);
        $status='MISSING';$row=null;
        if(count($rows)>1)$status='HOLD_MULTIPLE_REPORTED_PERIODS';
        elseif(count($rows)===1){
            if($profile['status']!=='CURRENT_REPORTED_PROFILE')$status='HOLD_CURRENT_ISSUER_PROFILE';
            elseif($asOf!==null&&($r['acquired_at']>=$asOf.' 00:00:00'||$rows[0]['report_date']>=$asOf||$profile['locally_observed_at']>=$asOf.' 00:00:00'||$profile['profile']['report_date']>=$asOf))$status='HOLD_CUTOFF';
            else{$row=$rows[0];$status='SOURCE_REPORTED_PERIOD_RESEARCH_ONLY';}
        }
        return ['identity'=>$identity,'status'=>$status,'row'=>$row,'source_sha256'=>$r['source_sha256']??null,
            'source_url'=>$r['source_url']??null,'locally_observed_at'=>$r['acquired_at']??null,'rights_reference'=>$r['rights_reference']??null,
            'current_profile_sha256'=>$profile['source_sha256'],'as_of'=>$asOf,'historical_identity_verified'=>false,
            'original_filing_vintage_verified'=>false,'ttm_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
