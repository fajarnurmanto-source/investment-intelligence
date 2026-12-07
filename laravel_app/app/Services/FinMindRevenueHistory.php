<?php
namespace App\Services;

/** FinMind single issuer monthly revenue archive. Provider period dates
 * are not publication dates; create_time is provider ingestion date only. */
final class FinMindRevenueHistory
{
    public const SOURCE='FINMIND_REVENUE';
    public const RIGHTS=FinMindHistoryFallback::RIGHTS;
    public const START='2010-01-01';
    public const INTERVAL_DAYS=7;
    public static function spec(string $id):array{
        if(!preg_match('/^[0-9]{4}$/D',$id))throw new \InvalidArgumentException('II_FINMIND_REVENUE_SCOPE');
        return ['url'=>FinMindHistoryFallback::URL.'?dataset=TaiwanStockMonthRevenue&data_id='.$id.'&start_date='.self::START,'max'=>2097152];
    }
    public static function allowed(string $url):bool{
        return preg_match('#^https://api\.finmindtrade\.com/api/v4/data\?dataset=TaiwanStockMonthRevenue&data_id=([0-9]{4})&start_date=2010-01-01$#D',$url,$m)===1&&self::spec($m[1])['url']===$url;
    }
    public static function normalize(string $id,string $raw):array{
        $spec=self::spec($id);
        if($raw===''||strlen($raw)>$spec['max'])throw new \RuntimeException('II_FINMIND_REVENUE_SIZE');
        $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        $status=$j['status']??null;
        if($status===429)throw new \RuntimeException('WAIT_QUOTA');
        if($status===402)throw new \RuntimeException('BLOCKED_COST');
        if(in_array($status,[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
        if($status!==200||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>4000)throw new \RuntimeException('II_FINMIND_REVENUE_SCHEMA');
        $rows=[];$bad=0;$excluded=[];
        foreach($j['data'] as $v){
            if(!is_array($v)||($v['stock_id']??null)!==$id||($v['country']??null)!=='Taiwan')throw new \RuntimeException('II_FINMIND_REVENUE_IDENTITY');
            $date=$v['date']??null;$year=$v['revenue_year']??null;$month=$v['revenue_month']??null;$amount=$v['revenue']??null;
            if(!is_string($date)||!UnifiedHistoricalMarketData::date($date)||$date<self::START||$date>now('Asia/Taipei')->toDateString()||
                !is_int($year)||$year<2002||!is_int($month)||$month<1||$month>12||!is_numeric($amount)||!is_finite((float)$amount)||
                (float)$amount<0||(float)$amount>1e15||floor((float)$amount)!==(float)$amount){
                $bad++;if(is_string($date)&&UnifiedHistoricalMarketData::date($date))$excluded[]=$date;continue;
            }
            $period=sprintf('%04d-%02d',$year,$month);
            if((new \DateTimeImmutable($period.'-01'))->modify('+1 month')->format('Y-m-d')!==$date){$bad++;$excluded[]=$date;continue;}
            $created=$v['create_time']??null;
            $observed=is_string($created)&&UnifiedHistoricalMarketData::date($created)&&$created>'2026-04-21'&&$created>=$date&&$created<=now('Asia/Taipei')->toDateString()?$created:null;
            $r=['period'=>$period,'provider_period_date'=>$date,'revenue_reported'=>(float)$amount,'currency'=>'TWD',
                'provider_ingestion_date'=>$observed,'raw_create_time'=>is_string($created)?substr($created,0,32):null,'official_publication_date'=>null];
            $rows[hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))]=$r;
        }
        if($j['data']&&!$rows)throw new \RuntimeException('II_FINMIND_REVENUE_EMPTY_NORMALIZED');
        $rows=array_values($rows);usort($rows,fn($a,$b)=>[$a['period'],$a['raw_create_time'],$a['revenue_reported']]<=>[$b['period'],$b['raw_create_time'],$b['revenue_reported']]);
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),'excluded_rows'=>$bad,
            'excluded_dates'=>array_values(array_unique($excluded)),'source_sha256'=>hash('sha256',$raw),'rights_reference'=>self::RIGHTS,
            'status'=>$rows?'SOURCE_REPORTED_HISTORY':'SOURCE_REPORTED_EMPTY','official_publication_vintage_verified'=>false,
            'historical_identity_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
    }
    /** Compute growth on exact comparable months, not adjacent surviving rows.
     * Conflicting records stay unavailable. Local observation cutoff is
     * mandatory for a contextual feature; no reconstructed publication claim. */
    public function inspect(int $owner,string $id,?string $asOf=null):array{
        if($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString()))throw new \InvalidArgumentException('II_FINMIND_REVENUE_CUTOFF');
        $a=app(ExtendedMarketHistory::class)->read($owner,self::SOURCE,$id,$asOf);
        $out=['status'=>'MISSING','rows'=>[],'source_sha256'=>null,'locally_observed_at'=>null,'conflicting_periods'=>[],
            'official_publication_vintage_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        if(!$a)return $out;
        $out['source_sha256']=$a['source_sha256'];$out['locally_observed_at']=$a['acquired_at'];
        if(!$a['temporal_observation_recorded'])return array_replace($out,['status'=>'SOURCE_REVIEW_REQUIRED']);
        $groups=[];foreach($a['rows'] as $r)$groups[$r['period']][]=$r;
        $values=[];
        foreach($groups as $period=>$v){
            if(count($v)!==1){$out['conflicting_periods'][]=$period;continue;}
            $values[$period]=$v[0];
        }
        $growth=static fn($a,$b)=>$b!==null&&$b>0?100*($a/$b-1):null;
        foreach($values as $period=>$r){
            $d=new \DateTimeImmutable($period.'-01');$prev=$d->modify('-1 month')->format('Y-m');$year=$d->modify('-1 year')->format('Y-m');
            $out['rows'][]=$r+['mom_pct'=>$growth($r['revenue_reported'],$values[$prev]['revenue_reported']??null),
                'yoy_pct'=>$growth($r['revenue_reported'],$values[$year]['revenue_reported']??null)];
        }
        $out['status']=$out['rows']?'LOCALLY_OBSERVED_REVENUE_HISTORY':'SOURCE_REPORTED_EMPTY_OR_CONFLICTING';
        $out['excluded_rows']=$a['excluded_rows'];
        return $out;
    }
}
