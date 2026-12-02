<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;

/** Immutable compressed originals for full IDX and additional cross-asset observations.
 * FRED daily series are levels/yields, not OHLCV or historical vintages. */
final class ExtendedMarketHistory
{
    public const FRED=[
        'DGS10'=>['yield','percent','US','US Treasury 10-year constant maturity'],
        'DCOILWTICO'=>['commodity','USD/barrel','US','WTI spot'],
        'DEXJPUS'=>['fx','JPY/USD','JP','Japanese yen per USD'],
        'DEXCHUS'=>['fx','CNY/USD','CN','Chinese yuan per USD'],
        'DEXTAUS'=>['fx','TWD/USD','TW','Taiwan dollar per USD'],
    ];
    private function owner(int $owner):void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_EXTENDED_OWNER');
    }
    public static function spec(string $source,string $id):array{
        if($source==='IDX'){
            $r=app(IdxHistoricalCatalog::class)->resolve($id);
            return ['url'=>'https://raw.githubusercontent.com/wildangunawan/Dataset-Saham-IDX/'.IdxHistoricalSnapshotSource::COMMIT.'/'.$r['path'],'blob'=>$r['blob'],'max'=>IdxHistoricalSnapshotSource::MAX_BYTES];
        }
        if($source==='FRED'&&isset(self::FRED[$id]))return ['url'=>'https://fred.stlouisfed.org/graph/fredgraph.csv?id='.$id,'max'=>5000000];
        throw new \InvalidArgumentException('II_EXTENDED_SOURCE');
    }
    public static function normalize(string $source,string $id,string $raw):array{
        $spec=self::spec($source,$id);
        if($raw===''||strlen($raw)>$spec['max']||!preg_match('//u',$raw)||isset($spec['blob'])&&!hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw)))throw new \RuntimeException('II_EXTENDED_ORIGINAL');
        $fp=fopen('php://temp','w+b');
        if(!$fp)throw new \RuntimeException('II_EXTENDED_STREAM');
        try{
            fwrite($fp,$raw);rewind($fp);
            $header=fgetcsv($fp,0,',','"','');
            $required=$source==='IDX'?['date','open_price','high','low','close','volume','listed_shares']:['observation_date',$id];
            if($source==='FRED'&&$header===['DATE',$id])$required=$header;
            if(!is_array($header)||count(array_unique($header))!==count($header)||array_diff($required,$header)||($source==='FRED'&&$header!==$required))throw new \RuntimeException('II_EXTENDED_HEADER');
            $rows=[];$excluded=[];$last='';$shares=null;$changes=[];$seen=0;
            while(($line=fgetcsv($fp,0,',','"',''))!==false){
                if($line===[null])continue;
                if(count($line)!==count($header)||++$seen>100000)throw new \RuntimeException('II_EXTENDED_ROW');
                $r=array_combine($header,$line);$date=$r[$required[0]];
                if(!UnifiedHistoricalMarketData::date($date)||$date<=$last||$date>gmdate('Y-m-d'))throw new \RuntimeException('II_EXTENDED_DATE');
                $last=$date;
                if($source==='FRED'){
                    $v=$r[$id];
                    if($v===''||$v==='.'){ $excluded[]=$date;continue; }
                    if(!is_numeric($v)||!is_finite((float)$v))throw new \RuntimeException('II_EXTENDED_VALUE');
                    $rows[]=['date'=>$date,'value'=>(float)$v];continue;
                }
                $bar=['date'=>$date];$valid=true;
                foreach(['open'=>'open_price','high'=>'high','low'=>'low','close'=>'close','volume'=>'volume','listed_shares'=>'listed_shares'] as $k=>$f){
                    if(!is_numeric($r[$f])||!is_finite((float)$r[$f])){$valid=false;break;}
                    $bar[$k]=(float)$r[$f];
                }
                if(!$valid||min($bar['open'],$bar['high'],$bar['low'],$bar['close'])<=0||$bar['high']<max($bar['open'],$bar['close'],$bar['low'])||$bar['low']>min($bar['open'],$bar['close'])||$bar['volume']<0||$bar['listed_shares']<=0){$excluded[]=$date;continue;}
                if($shares!==null&&$shares!==$bar['listed_shares'])$changes[]=['date'=>$date,'previous_listed_shares'=>$shares,'listed_shares'=>$bar['listed_shares'],'action'=>'UNKNOWN'];
                $shares=$bar['listed_shares'];$rows[]=$bar;
            }
            if(!$rows)throw new \RuntimeException('II_EXTENDED_EMPTY');
            return ['source'=>$source,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),'source_rows'=>$seen,'excluded_dates'=>$excluded,'share_basis_changes'=>$changes,'source_sha256'=>hash('sha256',$raw),'metadata'=>$source==='FRED'?self::FRED[$id]:['price_basis'=>'SOURCE_REPORTED_UNVERIFIED','currency'=>'IDR'],'pit_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        }finally{fclose($fp);}
    }
    public function read(int $owner,string $source,string $id,?string $asOf=null):?array{
        $this->owner($owner);$spec=self::spec($source,$id);
        $q=DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$id]);
        if($asOf!==null){
            if(!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_EXTENDED_CUTOFF');
            $q->where('acquired_at','<',$asOf.' 00:00:00');
        }
        $a=$q->orderByDesc('acquired_at')->orderByDesc('id')->first();
        if(!$a)return null;
        $raw=MarketHistoryCompression::decode($a->compressed_base64,$spec['max']);
        if(strlen($raw)!==(int)$a->raw_bytes||!hash_equals($a->sha256,hash('sha256',$raw))||$a->source_url!==$spec['url'])throw new \RuntimeException('II_EXTENDED_INTEGRITY');
        return self::normalize($source,$id,$raw)+['acquired_at'=>$a->acquired_at,'source_url'=>$a->source_url,'requests'=>0];
    }
    public function acquire(int $owner,string $source,string $id,bool $refresh=false):array{
        $this->owner($owner);$spec=self::spec($source,$id);
        return Cache::lock('ii-extended-'.$source.'-'.$id,120)->block(2,function()use($owner,$source,$id,$spec,$refresh){
            $this->owner($owner);
            $local=$this->read($owner,$source,$id);
            if($local&&($source==='IDX'||!$refresh))return ['status'=>'ALREADY_STORED','observations'=>$local['observations'],'requests'=>0,'source_sha256'=>$local['source_sha256']];
            $key=['user_id'=>$owner,'source'=>$source,'identity'=>$id];$q=DB::table('ii_market_history_runs')->where($key);$run=$q->first();
            if($run&&($run->status==='BLOCKED_COST'||($run->next_at&&$run->next_at>now('UTC')->format('Y-m-d H:i:s'))))return ['status'=>$run->status==='BLOCKED_COST'?'BLOCKED_COST':'COOLDOWN','requests'=>0];
            DB::table('ii_market_history_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>now('UTC')->addDay()]);
            try{
                $response=Http::withRequestMiddleware(function($request){app(ZeroCostAcquisitionPolicy::class)->assertAllowed($request);return $request;})->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]))->connectTimeout(10)->timeout(45)->get($spec['url']);
                $body=$response->toPsrResponse()->getBody();$raw='';
                try{
                    if($response->status()===402)throw new \RuntimeException('BLOCKED_COST');
                    if($response->status()===429)throw new \RuntimeException('WAIT_QUOTA');
                    if(in_array($response->status(),[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
                    if($response->status()!==200)throw new \RuntimeException('II_EXTENDED_HTTP');
                    while(!$body->eof()){
                        $part=$body->read(min(65536,$spec['max']+1-strlen($raw)));
                        if($part===''&&!$body->eof())throw new \RuntimeException('II_EXTENDED_READ');
                        $raw.=$part;if(strlen($raw)>$spec['max'])throw new \RuntimeException('II_EXTENDED_SIZE');
                    }
                }finally{$body->close();}
                $r=self::normalize($source,$id,$raw);
                DB::transaction(function()use($key,$spec,$raw,$r){
                    DB::table('ii_market_history_evidence')->insertOrIgnore($key+['sha256'=>$r['source_sha256'],'compressed_base64'=>MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$spec['url'],'acquired_at'=>now('UTC')]);
                    DB::table('ii_market_history_runs')->where($key)->update(['status'=>'STORED','next_at'=>now('UTC')->addDay()]);
                });
                return ['status'=>'STORED','requests'=>1,'observations'=>$r['observations'],'excluded'=>count($r['excluded_dates']),'source_sha256'=>$r['source_sha256']];
            }catch(\Throwable $e){
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                $q->update(['status'=>$status,'next_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay()]);
                return ['status'=>$status,'requests'=>1,'local_available'=>$local!==null];
            }
        });
    }
    public function inventory(int $owner):array{
        $this->owner($owner);
        return DB::table('ii_market_history_evidence')->where('user_id',$owner)->selectRaw('source, count(*) as versions, count(distinct identity) as series, sum(raw_bytes) as original_bytes')->groupBy('source')->get()->toArray();
    }
}
