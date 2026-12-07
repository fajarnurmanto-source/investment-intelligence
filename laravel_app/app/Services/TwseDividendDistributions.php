<?php
namespace App\Services;

/** Reported dividend decisions, not verified entitlement or payment. */
final class TwseDividendDistributions
{
    public const SOURCE='TWSE_DIVIDEND_DISTRIBUTIONS';
    public const URL='https://openapi.twse.com.tw/v1/opendata/t187ap45_L';
    public const RIGHTS='TWSE listed company dividend distributions, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/31612';
    private const CASH=[
        'earnings_cash_per_share'=>'股東配發-盈餘分配之現金股利(元/股)',
        'legal_reserve_cash_per_share'=>'股東配發-法定盈餘公積發放之現金(元/股)',
        'capital_reserve_cash_per_share'=>'股東配發-資本公積發放之現金(元/股)',
    ];
    private static function date(mixed $value):?string{
        if(!is_string($value)||!preg_match('/^([0-9]{2,3})([0-9]{2})([0-9]{2})$/D',$value,$m))return null;
        $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
        return UnifiedHistoricalMarketData::date($d)?$d:null;
    }
    private static function decimal(mixed $value,bool $signed=false):?string{
        if(!is_string($value)&&!is_int($value))return null;
        $value=trim((string)$value);
        return preg_match($signed?'/^-?[0-9]{1,20}(?:\.[0-9]{1,12})?$/D':'/^[0-9]{1,20}(?:\.[0-9]{1,12})?$/D',$value)?$value:null;
    }
    public static function normalize(array $data):array{
        if(!array_is_list($data)||!$data||count($data)>20000)throw new \RuntimeException('II_TWSE_DIVIDEND_SCHEMA');
        $rows=[];
        foreach($data as $v){
            if(!is_array($v))continue;
            $code=$v['公司代號']??null;$report=self::date($v['出表日期']??null);
            if(!is_string($code)||!preg_match('/^[A-Z0-9]{2,16}$/D',$code)||$report===null||$report>now('Asia/Taipei')->toDateString())continue;
            $values=[];
            foreach(self::CASH as $key=>$field)$values[$key]=self::decimal($v[$field]??null);
            $cash=null;
            if(!in_array(null,$values,true))$cash=array_sum(array_map('floatval',$values));
            $period=is_string($v['股利所屬期間']??null)?explode('~',$v['股利所屬期間']):[];
            $row=['candidate_identity'=>$code.'@XTAI','report_date'=>$report,
                'name'=>is_string($v['公司名稱']??null)?$v['公司名稱']:'',
                'decision_reported'=>is_string($v['決議（擬議）進度']??null)?$v['決議（擬議）進度']:'',
                'fiscal_year_reported'=>is_string($v['股利年度']??null)?$v['股利年度']:null,
                'fiscal_period_reported'=>is_string($v['股利所屬年(季)度']??null)?$v['股利所屬年(季)度']:null,
                'period_from'=>self::date($period[0]??null),'period_to'=>self::date($period[1]??null),
                'installment_reported'=>is_string($v['期別']??null)?$v['期別']:null,
                'board_date'=>self::date($v['董事會（擬議）股利分派日']??null),
                'shareholder_meeting_date'=>self::date($v['股東會日期']??null),
                'cash_components'=>$values,'cash_per_share_reported'=>$cash,'currency'=>'TWD',
                'net_income_reported'=>self::decimal($v['本期淨利(淨損)(元)']??null,true),
                'cash_total_reported'=>self::decimal($v['股東配發-股東配發之現金(股利)總金額(元)']??null),
                'ex_date'=>null,'record_date'=>null,'payment_date'=>null,'paid_verified'=>false];
            $rows[hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]=$row;
        }
        if(!$rows)throw new \RuntimeException('II_TWSE_DIVIDEND_EMPTY');
        return array_values($rows);
    }
    public function inspect(int $owner,string $identity,?string $asOf=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity))throw new \InvalidArgumentException('II_TWSE_DIVIDEND_SCOPE');
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,'ALL',$asOf);
        $rows=array_values(array_filter($r['rows']??[],fn($v)=>$v['candidate_identity']===$identity&&($asOf===null||$v['report_date']<$asOf)));
        usort($rows,fn($a,$b)=>strcmp($b['period_to']??'',$a['period_to']??''));
        return ['identity'=>$identity,'status'=>$rows?'SOURCE_REPORTED_DECISIONS':($r?'NO_MATCH_IN_CURRENT_SNAPSHOT':'MISSING'),
            'rows'=>$rows,'source_sha256'=>$r['source_sha256']??null,'source_url'=>self::URL,'observed_at'=>$r['acquired_at']??null,
            'annual_yield_verified'=>false,'payment_history_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
