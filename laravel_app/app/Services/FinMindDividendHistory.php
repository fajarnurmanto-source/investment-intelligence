<?php
namespace App\Services;

/** FinMind per-symbol public dividend history. Provider-reported dates and
 * amounts, not verified cash settlement or permanent historical identity. */
final class FinMindDividendHistory
{
    public const SOURCE='FINMIND_DIVIDENDS';
    public const RIGHTS=FinMindHistoryFallback::RIGHTS;
    public const START='2010-01-01';
    public const INTERVAL_DAYS=7;
    public static function spec(string $id):array{
        if(!preg_match('/^[0-9]{4}$/D',$id))throw new \InvalidArgumentException('II_FINMIND_DIVIDEND_SCOPE');
        return ['url'=>FinMindHistoryFallback::URL.'?dataset=TaiwanStockDividend&data_id='.$id.'&start_date='.self::START,'max'=>2097152];
    }
    public static function allowed(string $url):bool{
        return preg_match('#^https://api\.finmindtrade\.com/api/v4/data\?dataset=TaiwanStockDividend&data_id=([0-9]{4})&start_date=2010-01-01$#D',$url,$m)===1&&self::spec($m[1])['url']===$url;
    }
    private static function date(mixed $value):?string{
        return is_string($value)&&UnifiedHistoricalMarketData::date($value)?$value:null;
    }
    private static function amount(mixed $value):?float{
        if(!is_numeric($value)||!is_finite((float)$value)||(float)$value<0||(float)$value>1e12)return null;
        return (float)$value;
    }
    public static function normalize(string $id,string $raw):array{
        $spec=self::spec($id);
        if($raw===''||strlen($raw)>$spec['max'])throw new \RuntimeException('II_FINMIND_DIVIDEND_SIZE');
        $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        $status=$j['status']??null;
        if($status===429)throw new \RuntimeException('WAIT_QUOTA');
        if($status===402)throw new \RuntimeException('BLOCKED_COST');
        if(in_array($status,[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
        if($status!==200||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>4000)throw new \RuntimeException('II_FINMIND_DIVIDEND_SCHEMA');
        $rows=[];$excluded=[];$bad=0;
        foreach($j['data'] as $v){
            if(!is_array($v)||($v['stock_id']??null)!==$id)throw new \RuntimeException('II_FINMIND_DIVIDEND_IDENTITY');
            $date=self::date($v['date']??null);
            if($date===null||$date<self::START){$bad++;continue;}
            $cash=self::amount($v['CashEarningsDistribution']??null);$reserve=self::amount($v['CashStatutorySurplus']??null);
            $ex=self::date($v['CashExDividendTradingDate']??null);$pay=self::date($v['CashDividendPaymentDate']??null);
            $record=['record_date_reported'=>$date,'fiscal_period_reported'=>is_string($v['year']??null)?$v['year']:null,
                'cash_earnings_per_share_reported'=>$cash,'cash_reserves_per_share_reported'=>$reserve,
                'cash_per_share_reported'=>$cash===null||$reserve===null?null:$cash+$reserve,
                'cash_ex_date_reported'=>$ex,'payment_date_reported'=>$pay,
                'stock_earnings_reported'=>self::amount($v['StockEarningsDistribution']??null),
                'stock_reserves_reported'=>self::amount($v['StockStatutorySurplus']??null),
                'stock_ex_date_reported'=>self::date($v['StockExDividendTradingDate']??null),
                'announcement_date_reported'=>self::date($v['AnnouncementDate']??null),
                'announcement_time_reported'=>is_string($v['AnnouncementTime']??null)&&preg_match('/^\d{2}:\d{2}:\d{2}$/D',$v['AnnouncementTime'])?$v['AnnouncementTime']:null,
                'date_order_review'=>$ex!==null&&($ex>$date||($pay!==null&&$pay<$date)),
                'currency'=>'TWD','paid_verified'=>false];
            $rows[hash('sha256',json_encode($record,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]=$record;
        }
        if($j['data']&&!$rows)throw new \RuntimeException('II_FINMIND_DIVIDEND_EMPTY_NORMALIZED');
        $rows=array_values($rows);
        usort($rows,fn($a,$b)=>strcmp($b['record_date_reported'],$a['record_date_reported']));
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),'excluded_dates'=>$excluded,'excluded_rows'=>$bad,
            'source_sha256'=>hash('sha256',$raw),'rights_reference'=>self::RIGHTS,
            'status'=>$rows?'SOURCE_REPORTED_HISTORY':'SOURCE_REPORTED_EMPTY','historical_identity_verified'=>false,'payment_history_verified'=>false,
            'historical_coverage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
