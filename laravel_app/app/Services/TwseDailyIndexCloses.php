<?php
namespace App\Services;

/** Exact named official index closes; not security returns or qualified benchmarks. */
final class TwseDailyIndexCloses
{
    public const SOURCE='TWSE_DAILY_INDEX_CLOSES';
    public const URL='https://openapi.twse.com.tw/v1/exchangeReport/MI_INDEX';
    public const RIGHTS='TWSE daily market closing index statistics, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/11555';
    private const TARGETS=[
        '發行量加權股價指數'=>['TAIEX_PRICE','PRICE_INDEX_POINTS'],
        '發行量加權股價報酬指數'=>['TAIEX_TOTAL_RETURN','TOTAL_RETURN_INDEX_POINTS'],
        '臺灣50指數'=>['TAIWAN50_PRICE','PRICE_INDEX_POINTS'],
        '臺灣50報酬指數'=>['TAIWAN50_TOTAL_RETURN','TOTAL_RETURN_INDEX_POINTS'],
    ];

    public static function normalize(array $rows):array
    {
        if(!array_is_list($rows)||!$rows||count($rows)>2000)throw new \RuntimeException('II_TWSE_INDEX_CLOSE_SCHEMA');
        $out=[];$date=null;
        foreach($rows as $row){
            if(!is_array($row)||!is_string($row['指數']??null)||!is_string($row['日期']??null)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$row['日期'],$m))throw new \RuntimeException('II_TWSE_INDEX_CLOSE_SCHEMA');
            $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
            if(!UnifiedHistoricalMarketData::date($d)||$d<'1999-01-05'||$d>now('Asia/Taipei')->toDateString()||($date!==null&&$date!==$d))throw new \RuntimeException('II_TWSE_INDEX_CLOSE_DATE');
            $date=$d;$name=$row['指數'];
            if(!isset(self::TARGETS[$name]))continue;
            [$id,$basis]=self::TARGETS[$name];
            if(isset($out[$id]))throw new \RuntimeException('II_TWSE_INDEX_CLOSE_DUPLICATE');
            $v=$row['收盤指數']??null;
            if(!is_string($v)||!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/D',$v)||(float)$v<=0)throw new \RuntimeException('II_TWSE_INDEX_CLOSE_VALUE');
            if(($row['特殊處理註記']??null)!=='')throw new \RuntimeException('II_TWSE_INDEX_CLOSE_SPECIAL_REVIEW');
            $out[$id]=['date'=>$d,'index'=>$id,'basis'=>$basis,'reported_name'=>$name,'close'=>$v];
        }
        if(count($out)!==count(self::TARGETS))throw new \RuntimeException('II_TWSE_INDEX_CLOSE_MISSING_TARGET');
        ksort($out,SORT_STRING);
        return array_values($out);
    }
}
