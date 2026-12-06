<?php
namespace App\Services;

/** Official dated schedule entries, not a complete historical session calendar. */
final class TwseTradingSchedule
{
    public const SOURCE='TWSE_TRADING_SCHEDULE';
    public const URL='https://openapi.twse.com.tw/v1/holidaySchedule/holidaySchedule';
    public const RIGHTS='TWSE exchange opening/closing dates, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/en/datasets/11761';
    public static function normalize(array $data):array
    {
        if(!array_is_list($data)||!$data||count($data)>400)throw new \RuntimeException('II_TWSE_SCHEDULE_SCHEMA');
        $out=[];$seen=[];
        foreach($data as $r){
            if(!is_array($r))throw new \RuntimeException('II_TWSE_SCHEDULE_ROW');
            foreach(['Name','Date','Weekday','Description'] as $f)if(!is_string($r[$f]??null)||strlen($r[$f])>8000||!preg_match('//u',$r[$f]))throw new \RuntimeException('II_TWSE_SCHEDULE_ROW');
            if(!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$r['Date'],$m))throw new \RuntimeException('II_TWSE_SCHEDULE_DATE');
            $date=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
            if(!UnifiedHistoricalMarketData::date($date)||isset($seen[$date])||trim($r['Name'])==='')throw new \RuntimeException('II_TWSE_SCHEDULE_DATE');
            $day=new \DateTimeImmutable($date,new \DateTimeZone('Asia/Taipei'));
            if($r['Weekday']!==['日','一','二','三','四','五','六'][(int)$day->format('w')])throw new \RuntimeException('II_TWSE_SCHEDULE_WEEKDAY');
            $seen[$date]=true;
            // Classify only unambiguous wording on the named date. Narrative
            // references to other dates must not override the row's meaning.
            $kind=match(true){
                str_contains($r['Name'],'開始交易日'),str_contains($r['Name'],'最後交易日')=>'SCHEDULED_TRADING',
                str_contains($r['Name'],'市場無交易')=>'SCHEDULED_NO_TRADING',
                default=>'NAMED_SCHEDULE_ENTRY',
            };
            $out[]=['date'=>$date,'name'=>$r['Name'],'weekday'=>$r['Weekday'],'description'=>$r['Description'],'kind'=>$kind];
        }
        usort($out,fn($a,$b)=>strcmp($a['date'],$b['date']));
        return $out;
    }
}
