<?php
namespace App\Services;

/** BLS public API v1, exact single-series GET, no account or key.
 * Current revised observations, NOT publication-release vintages. */
final class BlsCpiSeriesSource
{
    public const SOURCE='BLS_CPI_SERIES';
    public const BASE='https://api.bls.gov/publicAPI/v1/timeseries/data/';
    public const RIGHTS='BLS public-domain data; cite BLS and retrieval date. BLS.gov cannot vouch for the data or analyses derived from these data after the data have been retrieved from BLS.gov. https://www.bls.gov/developers/termsOfService.htm';
    public const SERIES=[
        'CUUR0000SA0'=>'NOT_SEASONALLY_ADJUSTED',
        'CUSR0000SA0'=>'SEASONALLY_ADJUSTED',
    ];
    public const MAX_BYTES=524288;
    public static function url(string $id):string{
        if(!isset(self::SERIES[$id]))throw new \InvalidArgumentException('II_BLS_SERIES_SCOPE');
        return self::BASE.$id;
    }
    public static function normalize(string $id,string $raw):array{
        $url=self::url($id);
        if($raw===''||strlen($raw)>self::MAX_BYTES)throw new \RuntimeException('II_BLS_SERIES_BYTES');
        $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if(($j['status']??null)!=='REQUEST_SUCCEEDED'||($j['message']??null)!==[])throw new \RuntimeException('II_BLS_SERIES_RESPONSE_REVIEW');
        $series=$j['Results']['series']??null;
        if(!is_array($series)||!array_is_list($series)||count($series)!==1||($series[0]['seriesID']??null)!==$id)throw new \RuntimeException('II_BLS_SERIES_IDENTITY');
        $data=$series[0]['data']??null;
        if(!is_array($data)||!array_is_list($data)||count($data)<1||count($data)>60)throw new \RuntimeException('II_BLS_SERIES_ROWS');
        $rows=[];$missing=[];$annual=0;$seen=[];
        foreach($data as $r){
            $year=$r['year']??null;$period=$r['period']??null;
            if(!is_string($year)||!preg_match('/^20[0-9]{2}$/D',$year)||!is_string($period)||!preg_match('/^M(0[1-9]|1[0-3])$/D',$period))throw new \RuntimeException('II_BLS_SERIES_PERIOD');
            $key=$year.'-'.$period;
            if(isset($seen[$key]))throw new \RuntimeException('II_BLS_SERIES_DUPLICATE');
            $seen[$key]=true;
            if($period==='M13'){
                if((int)$year>=(int)now('UTC')->format('Y'))throw new \RuntimeException('II_BLS_SERIES_PERIOD');
                $annual++;continue;
            }
            $date=$year.'-'.substr($period,1).'-01';
            if($date>=now('UTC')->startOfMonth()->toDateString())throw new \RuntimeException('II_BLS_SERIES_PERIOD');
            $value=$r['value']??null;
            // BLS documents '-' with an explanatory footnote for missing
            // observations. Never coerce it to zero or interpolate a level.
            $footnotes=$r['footnotes']??null;
            if(!is_array($footnotes)||!array_is_list($footnotes)||count($footnotes)>10)throw new \RuntimeException('II_BLS_SERIES_FOOTNOTES');
            $notes=[];
            foreach($footnotes as $note){
                if(!is_array($note))throw new \RuntimeException('II_BLS_SERIES_FOOTNOTES');
                if($note===[])continue;
                $code=$note['code']??null;$text=$note['text']??null;
                if(!is_string($code)||!preg_match('/^[A-Za-z0-9]{1,8}$/D',$code)||!is_string($text)||trim($text)===''||strlen($text)>1000)throw new \RuntimeException('II_BLS_SERIES_FOOTNOTES');
                $notes[]=['code'=>$code,'text'=>$text];
            }
            if($value==='-'){
                if(!$notes)throw new \RuntimeException('II_BLS_SERIES_UNEXPLAINED_MISSING');
                $missing[$date]=['date'=>$date,'status'=>'SOURCE_REPORTED_MISSING','footnotes'=>$notes];
                continue;
            }
            if(!is_string($value)||!preg_match('/^[0-9]{1,8}(?:\.[0-9]{1,8})?$/D',$value)||(float)$value<=0)throw new \RuntimeException('II_BLS_SERIES_VALUE');
            $annotated=(bool)$notes;
            $rows[$date]=['date'=>$date,'value'=>$value,'observation_status'=>$annotated?'SOURCE_FOOTNOTE_PRESENT':'SOURCE_REPORTED'];
        }
        if(!$rows)throw new \RuntimeException('II_BLS_SERIES_EMPTY');
        ksort($rows,SORT_STRING);ksort($missing,SORT_STRING);
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>array_values($rows),'observations'=>count($rows),'source_rows'=>count($data),'excluded_dates'=>array_keys($missing),'missing_observations'=>array_values($missing),'excluded_annual_observations'=>$annual,'source_sha256'=>hash('sha256',$raw),'source_url'=>$url,'metadata'=>['kind'=>'inflation_index','units'=>'index 1982-1984=100','country'=>'US','seasonal_basis'=>self::SERIES[$id],'frequency'=>'MONTHLY','rights_reference'=>self::RIGHTS],'rights_reference'=>self::RIGHTS,'usage_scope'=>'CURRENT_REFERENCE_ONLY_NO_MODEL_ADMISSION','publication_vintage_verified'=>false,'pit_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
