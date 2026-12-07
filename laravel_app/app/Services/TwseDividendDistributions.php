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
    /** Use the already acquired exchange notice as a separate event calendar.
     * A notice is not a paid dividend or a match to a specific fiscal decision.
     * The price comparison is purely arithmetic, not a forecast or buy signal. */
    public function calendar(int $owner,string $identity,?string $asOf,?array $history):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||
            ($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_DIVIDEND_SCOPE');
        $day=$asOf??now('Asia/Taipei')->toDateString();
        $base=['status'=>'MISSING','reference_date'=>$day,'events'=>[],'price_reference'=>null,'source_sha256'=>null,
            'source_url'=>CorporateLifecycleSources::TWSE_ACTIONS,'observed_at'=>null,'requests'=>0];
        // Reuse the one instrument's local official closing price already
        // read by Investor Mode; never make another network request.
        foreach($history['series']??[] as $price){
            if(($price['source']??null)!=='TWSE_DAILY'||($price['currency']??null)!=='TWD'||($price['integrity']??null)!=='RAW_HASH_VERIFIED'||
                !is_numeric($price['close']??null)||!is_finite((float)$price['close'])||$price['close']<=0||
                !is_string($price['last_date']??null)||!UnifiedHistoricalMarketData::date($price['last_date'])||$price['last_date']>=$day||
                !preg_match('/^[a-f0-9]{64}$/D',$price['last_source_sha256']??'')||
                ($asOf!==null&&($history['as_of']??null)!==$asOf))continue;
            $base['price_reference']=['source'=>'TWSE_DAILY','date'=>$price['last_date'],'close'=>(float)$price['close'],'currency'=>'TWD',
                'source_sha256'=>$price['last_source_sha256'],'age_days'=>(new \DateTimeImmutable($price['last_date']))->diff(new \DateTimeImmutable($day))->days,
                'price_basis'=>$price['price_basis']??'SOURCE_REPORTED_UNVERIFIED'];
            break;
        }
        try{$notice=app(OfficialMarketReferenceArchive::class)->read($owner,'TWSE_ACTION_NOTICES','ALL',$asOf);}
        catch(\Throwable){return array_replace($base,['status'=>'SOURCE_REVIEW_REQUIRED']);}
        if(!$notice)return $base;
        $base['source_sha256']=$notice['source_sha256'];$base['observed_at']=$notice['acquired_at'];
        $groups=[];
        foreach($notice['rows'] as $row){
            if($row['candidate_identity']!==$identity||$row['announced_ex_date']<$day)continue;
            $groups[$row['announced_ex_date']][]=$row;
        }
        ksort($groups);
        foreach($groups as $date=>$rows){
            $amounts=[];$unknown=false;$mixed=false;
            foreach($rows as $row){
                $cash=$row['cash_dividend_reported'];
                if($row['kind']!=='DIVIDEND_NOTICE'||($row['stock_dividend_ratio_reported']!==null&&(float)$row['stock_dividend_ratio_reported']>0)||
                    ($row['subscription_ratio_reported']!==null&&(float)$row['subscription_ratio_reported']>0))$mixed=true;
                if($cash===null)$unknown=true;else $amounts[(string)(float)$cash]=(float)$cash;
            }
            $amount=count($amounts)===1&&!$unknown?reset($amounts):null;
            $status=count($amounts)>1?'CONFLICTING_REPORTED_AMOUNTS':($mixed?'MIXED_OR_NONCASH_ACTION':($amount===null?'AMOUNT_NOT_AVAILABLE':'CASH_NOTICE_ONLY'));
            $reference=$base['price_reference'];$yield=null;$breakEven=null;
            if($status==='CASH_NOTICE_ONLY'&&$amount>0&&$reference&&$date>$day&&$reference['date']<$date){
                $yield=100*$amount/$reference['close'];
                if($amount<$reference['close'])$breakEven=$reference['close']-$amount;
            }
            $base['events'][]=['ex_date_reported'=>$date,'status'=>$status,'cash_per_share_reported'=>$amount,
                'gross_cash_to_reference_price_pct'=>$yield,'break_even_exit_before_costs'=>$breakEven,
                'currency'=>'TWD','reported_rows'=>count($rows),'payment_date'=>null,'paid_verified'=>false];
        }
        $base['status']=$base['events']?'REPORTED_EX_DATE_CALENDAR':'NO_MATCH_IN_CURRENT_SNAPSHOT';
        return $base;
    }
    private function historicalDistributions(int $owner,string $identity,?string $asOf,?array $costs):array{
        $base=['status'=>'MISSING','observations'=>0,'rows'=>[],'source_sha256'=>null,'observed_at'=>null,'source_url'=>null,'payment_history_verified'=>false,'requests'=>0,'study'=>null];
        if(!preg_match('/^([0-9]{4})@XTAI$/D',$identity,$m))return $base;
        try{
            $r=app(ExtendedMarketHistory::class)->read($owner,FinMindDividendHistory::SOURCE,$m[1],$asOf);
            if(!$r)return $base;
            if(!$r['temporal_observation_recorded'])return array_replace($base,['status'=>'SOURCE_REVIEW_REQUIRED']);
            $study=null;
            try{$study=app(DividendCaptureStudy::class)->inspect($owner,$identity,$r,$asOf,$costs);}
            catch(\Throwable){$study=['status'=>'REVIEW_REQUIRED','events'=>[],'cost_assumptions'=>$costs];}
            return array_replace($base,['status'=>$r['status'],'observations'=>$r['observations'],'rows'=>array_slice($r['rows'],0,24),'excluded_rows'=>$r['excluded_rows'],'study'=>$study,
                'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at'],'source_url'=>$r['source_url']]);
        }catch(\Throwable){return array_replace($base,['status'=>'SOURCE_REVIEW_REQUIRED']);}
    }
    public function inspect(int $owner,string $identity,?string $asOf=null,?array $history=null,?array $costs=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity))throw new \InvalidArgumentException('II_TWSE_DIVIDEND_SCOPE');
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,'ALL',$asOf);
        $rows=array_values(array_filter($r['rows']??[],fn($v)=>$v['candidate_identity']===$identity&&($asOf===null||$v['report_date']<$asOf)));
        usort($rows,fn($a,$b)=>strcmp($b['period_to']??'',$a['period_to']??''));
        return ['identity'=>$identity,'status'=>$rows?'SOURCE_REPORTED_DECISIONS':($r?'NO_MATCH_IN_CURRENT_SNAPSHOT':'MISSING'),
            'rows'=>$rows,'calendar'=>$this->calendar($owner,$identity,$asOf,$history),'historical'=>$this->historicalDistributions($owner,$identity,$asOf,$costs),'source_sha256'=>$r['source_sha256']??null,'source_url'=>self::URL,'observed_at'=>$r['acquired_at']??null,
            'annual_yield_verified'=>false,'payment_history_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
