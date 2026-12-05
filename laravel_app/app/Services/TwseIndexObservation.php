<?php
namespace App\Services;

/** Latest-month official market index OHLC. Not a security price or total-return series. */
final class TwseIndexObservation
{
    public const SOURCE='TWSE_INDEX_OPEN_DATA';
    public const URL='https://openapi.twse.com.tw/v1/indicesReport/MI_5MINS_HIST';
    public const RIGHTS='TWSE latest-month weighted stock price index historical data, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/11755';

    public static function normalize(array $rows):array
    {
        if(!array_is_list($rows)||!$rows||count($rows)>31)throw new \RuntimeException('II_TWSE_INDEX_OPEN_SCHEMA');
        $out=[];$prior='';$month=null;
        foreach($rows as $row){
            if(!is_array($row)||!is_string($row['Date']??null)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$row['Date'],$m))throw new \RuntimeException('II_TWSE_INDEX_OPEN_DATE');
            $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);$mo=substr($d,0,7);
            if(!UnifiedHistoricalMarketData::date($d)||$d<'1999-01-05'||$d>now('Asia/Taipei')->toDateString()||$d<=$prior||($month!==null&&$month!==$mo))throw new \RuntimeException('II_TWSE_INDEX_OPEN_DATE');
            $month=$mo;$prior=$d;$values=[];
            foreach(['open'=>'OpeningIndex','high'=>'HighestIndex','low'=>'LowestIndex','close'=>'ClosingIndex'] as $key=>$field){
                $v=$row[$field]??null;
                if(!is_string($v)||!preg_match('/^[0-9]{1,12}(?:\.[0-9]{1,8})?$/D',$v)||(float)$v<=0)throw new \RuntimeException('II_TWSE_INDEX_OPEN_VALUE');
                $values[$key]=$v;
            }
            if((float)$values['high']<max((float)$values['open'],(float)$values['close'],(float)$values['low'])||(float)$values['low']>min((float)$values['open'],(float)$values['close']))throw new \RuntimeException('II_TWSE_INDEX_OPEN_OHLC');
            $out[]=['date'=>$d,'index'=>'TAIEX_PRICE','basis'=>'PRICE_INDEX_POINTS','values'=>$values];
        }
        return $out;
    }
}
