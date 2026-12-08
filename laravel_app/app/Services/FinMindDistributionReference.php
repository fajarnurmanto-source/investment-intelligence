<?php
namespace App\Services;

/** Exact reviewed event only. Provider reference fields are NOT traded closes,
 * actual settlement, independent corroboration, or a historical basis certificate. */
final class FinMindDistributionReference
{
    public const SOURCE='FINMIND_DISTRIBUTION_REFERENCE';
    public const ID='2330:2009-07-15';
    public const RIGHTS=FinMindHistoryFallback::RIGHTS;
    public static function spec(string $id):array{
        if($id!==self::ID)throw new \InvalidArgumentException('II_FINMIND_REFERENCE_SCOPE');
        return ['url'=>FinMindHistoryFallback::URL.'?dataset=TaiwanStockDividendResult&data_id=2330&start_date=2009-07-15&end_date=2009-07-15','max'=>65536];
    }
    public static function allowed(string $url):bool{return $url===self::spec(self::ID)['url'];}
    public static function normalize(string $id,string $raw):array{
        $spec=self::spec($id);
        if($raw===''||strlen($raw)>$spec['max'])throw new \RuntimeException('II_FINMIND_REFERENCE_SIZE');
        $j=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $status=$j['status']??null;
        if($status===429)throw new \RuntimeException('WAIT_QUOTA');
        if($status===402)throw new \RuntimeException('BLOCKED_COST');
        if(in_array($status,[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
        if($status!==200||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>1)
            throw new \RuntimeException('II_FINMIND_REFERENCE_SCHEMA');
        $rows=[];
        foreach($j['data'] as $v){
            if(!is_array($v)||($v['stock_id']??null)!=='2330'||($v['date']??null)!=='2009-07-15')
                throw new \RuntimeException('II_FINMIND_REFERENCE_IDENTITY_DATE');
            $r=['date'=>$v['date'],'stock_id'=>$v['stock_id']];
            foreach(['before_price','after_price','stock_and_cache_dividend','max_price','min_price','open_price','reference_price'] as $f){
                $x=$v[$f]??null;
                if(!is_numeric($x)||!is_finite((float)$x)||(float)$x<0||(float)$x>1e12)
                    throw new \RuntimeException('II_FINMIND_REFERENCE_FIELD');
                $r[$f]=(float)$x;
            }
            $type=$v['stock_or_cache_dividend']??null;
            if(!is_string($type)||$type===''||strlen($type)>64||preg_match('/[\x00-\x1f\x7f]/',$type))
                throw new \RuntimeException('II_FINMIND_REFERENCE_TYPE');
            $rows[]=$r+['stock_or_cache_dividend'=>$type];
        }
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),
            'excluded_dates'=>[],'source_sha256'=>hash('sha256',$raw),'rights_reference'=>self::RIGHTS,
            'status'=>$rows?'SOURCE_REPORTED_EVENT_REFERENCE':'SOURCE_REPORTED_EMPTY',
            'historical_identity_verified'=>false,'price_basis_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    /** No network. Compare the exact provider-reported prior close with
     * the archived price, and compare reported reference to the unrounded
     * issuer-term calculation without inferring historic tick rules. */
    public function inspect(int $owner,?float $previousClose=null,?float $theoreticalReference=null):array{
        $base=['source'=>self::SOURCE,'identity'=>self::ID,'status'=>'MISSING_LOCAL_REFERENCE',
            'source_sha256'=>null,'locally_observed_at'=>null,'reported'=>null,
            'previous_close_difference'=>null,'reference_minus_unrounded_formula'=>null,
            'reference_is_traded_close'=>false,'price_basis_verified'=>false,'independent_corroboration_verified'=>false,
            'historical_tick_rule_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,
            'trading_authorized'=>false,'requests'=>0];
        try{$a=app(ExtendedMarketHistory::class)->read($owner,self::SOURCE,self::ID);}
        catch(\RuntimeException|\JsonException){return array_replace($base,['status'=>'HOLD_REFERENCE_INTEGRITY']);}
        if(!$a)return $base;
        $base['source_sha256']=$a['source_sha256'];$base['locally_observed_at']=$a['acquired_at'];
        if(!$a['temporal_observation_recorded'])return array_replace($base,['status'=>'HOLD_REFERENCE_LINEAGE']);
        if(!$a['rows'])return array_replace($base,['status'=>'SOURCE_REPORTED_EMPTY_NOT_NO_EVENT']);
        $r=$a['rows'][0];$base['reported']=$r;
        if($previousClose!==null&&$r['before_price']>0)$base['previous_close_difference']=$r['before_price']-$previousClose;
        if($theoreticalReference!==null&&$r['reference_price']>0)$base['reference_minus_unrounded_formula']=$r['reference_price']-$theoreticalReference;
        $base['status']=$base['previous_close_difference']===null?'SOURCE_REFERENCE_ONLY_NO_PRICE_COMPARISON':
            (abs($base['previous_close_difference'])<1e-9?'REPORTED_PREVIOUS_CLOSE_AGREES_NOT_BASIS_CERTIFIED':'HOLD_REPORTED_PREVIOUS_CLOSE_DIFFERENCE');
        return $base;
    }
}
