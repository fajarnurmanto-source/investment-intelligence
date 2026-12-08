<?php
namespace App\Services;

/** Direct ECB reference rates, not executable prices or publication vintages. */
final class EcbReferenceRates
{
    public const SOURCE='ECB_EXR';
    // Keep the accepted base queue scope unchanged on upgrade. Additional
    // currencies use the same published EXR dataset and exact dimensions,
    // but require a distinct successful archive pilot before queue admission.
    public const BASE_CURRENCIES=['USD','IDR','JPY'];
    public const COUNTRIES=['USD'=>'US','IDR'=>'ID','JPY'=>'JP','GBP'=>'GB','CHF'=>'CH','AUD'=>'AU','CAD'=>'CA','CNY'=>'CN','HKD'=>'HK','INR'=>'IN','KRW'=>'KR','MYR'=>'MY','PHP'=>'PH','SGD'=>'SG','THB'=>'TH'];
    public const CURRENCIES=['USD','IDR','JPY','GBP','CHF','AUD','CAD','CNY','HKD','INR','KRW','MYR','PHP','SGD','THB'];
    public const RIGHTS='Source: ECB statistics. Public reuse with attribution and unmodified statistics/metadata, excluding third-party data; information purposes only. https://www.ecb.europa.eu/stats/ecb_statistics/governance_and_quality_framework/html/usage_policy.en.html';
    public const START='2020-01-01';
    public const MAX_BYTES=3000000;
    public static function url(string $id):string {
        if(!in_array($id,self::CURRENCIES,true))throw new \InvalidArgumentException('II_ECB_SERIES');
        return 'https://data-api.ecb.europa.eu/service/data/EXR/D.'.$id.'.EUR.SP00.A?format=csvdata&startPeriod='.self::START;
    }
    public static function allowed(string $url):bool {
        foreach(self::CURRENCIES as $id)if($url===self::url($id))return true;
        return false;
    }
    public static function normalize(string $id,string $raw):array {
        self::url($id);
        if($raw===''||strlen($raw)>self::MAX_BYTES||!preg_match('//u',$raw))throw new \RuntimeException('II_ECB_ORIGINAL');
        $fp=fopen('php://temp','w+b');
        if(!$fp)throw new \RuntimeException('II_ECB_STREAM');
        try{
            fwrite($fp,$raw);rewind($fp);
            $header=fgetcsv($fp,0,',','"','');
            $required=['FREQ','CURRENCY','CURRENCY_DENOM','EXR_TYPE','EXR_SUFFIX','TIME_PERIOD','OBS_VALUE'];
            if(!is_array($header)||count($header)>128||count(array_unique($header))!==count($header)||array_diff($required,$header))throw new \RuntimeException('II_ECB_HEADER');
            $rows=[];$excluded=[];$seen=[];$n=0;
            while(($line=fgetcsv($fp,0,',','"',''))!==false){
                if($line===[null])continue;
                if(count($line)!==count($header)||++$n>10000)throw new \RuntimeException('II_ECB_ROW');
                $r=array_combine($header,$line);$date=$r['TIME_PERIOD'];
                if($r['FREQ']!=='D'||$r['CURRENCY']!==$id||$r['CURRENCY_DENOM']!=='EUR'||$r['EXR_TYPE']!=='SP00'||$r['EXR_SUFFIX']!=='A')throw new \RuntimeException('II_ECB_DIMENSION');
                if(!is_string($date)||!UnifiedHistoricalMarketData::date($date)||$date<self::START||$date>now('UTC')->toDateString()||isset($seen[$date]))throw new \RuntimeException('II_ECB_DATE');
                $seen[$date]=true;$v=$r['OBS_VALUE'];
                if($v===''){$excluded[]=$date;continue;}
                if(!is_string($v)||!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$v)||strlen($v)>40||!is_finite((float)$v)||(float)$v<=0||(float)$v>1e9)throw new \RuntimeException('II_ECB_VALUE');
                // Preserve source decimal and status, never infer missing observations.
                $rows[$date]=['date'=>$date,'value'=>$v,'observation_status'=>$r['OBS_STATUS']??null];
            }
            if(!$rows)throw new \RuntimeException('II_ECB_EMPTY');
            ksort($rows,SORT_STRING);sort($excluded,SORT_STRING);
            return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>array_values($rows),'observations'=>count($rows),'source_rows'=>$n,'excluded_dates'=>$excluded,'source_sha256'=>hash('sha256',$raw),
                'metadata'=>['frequency'=>'daily','units'=>$id.' per EUR','attribution'=>'Source: ECB statistics.','rights_reference'=>self::RIGHTS,'price_basis'=>'REFERENCE_RATE_INFORMATION_ONLY'],
                'usage_scope'=>'INFORMATION_ONLY_NO_MODEL_ADMISSION','pit_verified'=>false,'publication_vintage_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        }finally{fclose($fp);}
    }
}
