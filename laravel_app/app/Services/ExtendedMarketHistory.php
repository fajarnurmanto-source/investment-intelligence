<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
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
    public const MACRO=[
        'CPIAUCSL'=>['inflation','index 1982-1984=100','US','Consumer price index'],
        'FEDFUNDS'=>['policy_rate','percent','US','Effective federal funds rate'],
    ];
    private function owner(int $owner):void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_EXTENDED_OWNER');
    }
    public static function spec(string $source,string $id):array{
        if($source===FinMindDatedRecovery::SOURCE)return FinMindDatedRecovery::spec($id);
        if($source===FinMindDividendHistory::SOURCE)return FinMindDividendHistory::spec($id);
        if($source===FinMindRevenueHistory::SOURCE)return FinMindRevenueHistory::spec($id);
        if($source===FinMindDistributionReference::SOURCE)return FinMindDistributionReference::spec($id);
        if($source===FinMindTradingCalendar::SOURCE)return FinMindTradingCalendar::spec($id);
        if($source===EcbReferenceRates::SOURCE)return ['url'=>EcbReferenceRates::url($id),'max'=>EcbReferenceRates::MAX_BYTES];
        if($source==='BLS_CPI_RELEASE')return ['url'=>BlsCpiReleaseSource::url($id),'max'=>5000000];
        if($source===BlsCpiSeriesSource::SOURCE)return ['url'=>BlsCpiSeriesSource::url($id),'max'=>BlsCpiSeriesSource::MAX_BYTES];
        if($source==='IDX'){
            $r=app(IdxHistoricalCatalog::class)->resolve($id);
            return ['url'=>'https://raw.githubusercontent.com/wildangunawan/Dataset-Saham-IDX/'.IdxHistoricalSnapshotSource::COMMIT.'/'.$r['path'],'blob'=>$r['blob'],'max'=>IdxHistoricalSnapshotSource::MAX_BYTES];
        }
        if($source==='FRED'&&isset((self::FRED+self::MACRO)[$id]))return ['url'=>'https://fred.stlouisfed.org/graph/fredgraph.csv?id='.$id,'max'=>5000000];
        throw new \InvalidArgumentException('II_EXTENDED_SOURCE');
    }
    public static function normalize(string $source,string $id,string $raw):array{
        $spec=self::spec($source,$id);
        if($source===FinMindDatedRecovery::SOURCE)return FinMindDatedRecovery::normalize($id,$raw);
        if($source===FinMindDividendHistory::SOURCE)return FinMindDividendHistory::normalize($id,$raw);
        if($source===FinMindRevenueHistory::SOURCE)return FinMindRevenueHistory::normalize($id,$raw);
        if($source===FinMindDistributionReference::SOURCE)return FinMindDistributionReference::normalize($id,$raw);
        if($source===FinMindTradingCalendar::SOURCE)return FinMindTradingCalendar::normalize($id,$raw);
        if($source===EcbReferenceRates::SOURCE)return EcbReferenceRates::normalize($id,$raw);
        if($source==='BLS_CPI_RELEASE')return BlsCpiReleaseSource::normalize($id,$raw);
        if($source===BlsCpiSeriesSource::SOURCE)return BlsCpiSeriesSource::normalize($id,$raw);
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
            return ['source'=>$source,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),'source_rows'=>$seen,'excluded_dates'=>$excluded,'share_basis_changes'=>$changes,'source_sha256'=>hash('sha256',$raw),'metadata'=>$source==='FRED'?(self::FRED+self::MACRO)[$id]:['price_basis'=>'SOURCE_REPORTED_UNVERIFIED','currency'=>'IDR'],'pit_verified'=>false,'model_training_admitted'=>false,'usage_scope'=>$source==='FRED'?'RESTRICTED_RESEARCH_DISPLAY_ONLY':'UNVERIFIED_RESEARCH_ONLY','predictive_admitted'=>false,'trading_authorized'=>false];
        }finally{fclose($fp);}
    }
    public function read(int $owner,string $source,string $id,?string $asOf=null):?array{
        $this->owner($owner);$spec=self::spec($source,$id);
        $obs=app(TemporalEvidence::class)->latest($owner,'MARKET',$source,$id,$asOf);
        if(!$obs)return null;
        $a=DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$id,'sha256'=>$obs['content_sha256']])->first();
        if(!$a)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
        $raw=MarketHistoryCompression::decode($a->compressed_base64,$spec['max']);
        if(strlen($raw)!==(int)$a->raw_bytes||!hash_equals($a->sha256,hash('sha256',$raw))||$a->source_url!==$spec['url'])throw new \RuntimeException('II_EXTENDED_INTEGRITY');
        return self::normalize($source,$id,$raw)+['acquired_at'=>$obs['observed_at'],'content_first_acquired_at'=>$a->acquired_at,'temporal_observation_recorded'=>(bool)$obs['recorded'],'source_url'=>$a->source_url,'requests'=>0];
    }
    /** Preserve already-fetched public macro content without another request.
     * Caller owns the surrounding successful ingestion transaction. */
    public function storeMacroObservation(int $owner,string $id,string $raw):array{
        $this->owner($owner);
        if(!isset(self::MACRO[$id])||DB::transactionLevel()<1)throw new \InvalidArgumentException('II_MACRO_TEMPORAL_SCOPE');
        $r=self::normalize('FRED',$id,$raw);$spec=self::spec('FRED',$id);
        $observed=now('UTC')->format('Y-m-d H:i:s');
        DB::table('ii_market_history_evidence')->insertOrIgnore(['user_id'=>$owner,'source'=>'FRED','identity'=>$id,'sha256'=>$r['source_sha256'],'compressed_base64'=>MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$spec['url'],'acquired_at'=>$observed]);
        app(TemporalEvidence::class)->record($owner,'MARKET','FRED',$id,$r['source_sha256'],$observed);
        return ['source_sha256'=>$r['source_sha256'],'observations'=>$r['observations'],'publication_vintage_verified'=>false];
    }
    public function acquire(int $owner,string $source,string $id,bool $refresh=false):array{
        $this->owner($owner);$spec=self::spec($source,$id);
        if(in_array($source,[FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)&&$refresh)throw new \InvalidArgumentException('II_FINMIND_REFERENCE_REFRESH');
        if($source===FinMindDatedRecovery::SOURCE){if($refresh)throw new \InvalidArgumentException('II_FINMIND_DATED_REFRESH');return app(FinMindDatedRecovery::class)->acquire($owner,$id);}
        $lock=in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)?'ii-finmind-history-global':'ii-extended-'.$source.(in_array($source,['BLS_CPI_RELEASE','FRED','IDX',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE],true)?'':'-'.$id);
        return Cache::lock($lock,120)->block(2,function()use($owner,$source,$id,$spec,$refresh){
            $this->owner($owner);
            $local=$this->read($owner,$source,$id);
            if(in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)&&$local&&!$local['temporal_observation_recorded'])throw new \RuntimeException('II_FINMIND_DIVIDEND_LINEAGE');
            if($local&&($source==='IDX'||!$refresh||(in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)&&$local['acquired_at']>now('UTC')->subDays(FinMindDividendHistory::INTERVAL_DAYS)->format('Y-m-d H:i:s'))))return ['status'=>'ALREADY_STORED','observations'=>$local['observations'],'requests'=>0,'source_sha256'=>$local['source_sha256']];
            // Cost/entitlement applies to the provider, not merely one series.
            // Local verified reuse above remains available despite provider restrictions.
            if(in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)){
                $stop=FinMindDatedRecovery::providerStop();if($stop)return ['status'=>$stop,'requests'=>0];
                if($source===FinMindDistributionReference::SOURCE&&
                    !in_array('2330@XTAI',array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows']??[],'identity'),true))
                    return ['status'=>'UNVERIFIED_IDENTITY','requests'=>0];
            }
            if(in_array($source,['FRED','IDX'],true)){
                $provider=DB::table('ii_market_history_runs')->where('source',$source);
                if((clone $provider)->where('status','BLOCKED_COST')->exists())return ['status'=>'BLOCKED_COST','requests'=>0];
                if((clone $provider)->whereIn('status',['WAIT_QUOTA','ACCESS_DENIED','PENDING'])->where('next_at','>',now('UTC'))->exists())return ['status'=>'COOLDOWN','requests'=>0];
            }
            if(in_array($source,['BLS_CPI_RELEASE',BlsCpiSeriesSource::SOURCE],true)){
                $provider=DB::table('ii_market_history_runs')->where('source',$source);
                if((clone $provider)->where('status','BLOCKED_COST')->exists())return ['status'=>'BLOCKED_COST','requests'=>0];
                if((clone $provider)->where('next_at','>',now('UTC'))->exists())return ['status'=>'COOLDOWN','requests'=>0];
            }
            if($source===EcbReferenceRates::SOURCE){
                $provider=DB::table('ii_market_history_runs')->where('source',$source);
                if((clone $provider)->where('status','BLOCKED_COST')->exists())return ['status'=>'BLOCKED_COST','requests'=>0];
                if((clone $provider)->whereIn('status',['WAIT_QUOTA','ACCESS_DENIED','PENDING'])->where('next_at','>',now('UTC'))->exists())return ['status'=>'COOLDOWN','requests'=>0];
            }
            $key=['user_id'=>$owner,'source'=>$source,'identity'=>$id];$q=DB::table('ii_market_history_runs')->where($key);$run=$q->first();
            if($run&&($run->status==='BLOCKED_COST'||($run->next_at&&$run->next_at>now('UTC')->format('Y-m-d H:i:s'))))return ['status'=>$run->status==='BLOCKED_COST'?'BLOCKED_COST':'COOLDOWN','requests'=>0];
            DB::table('ii_market_history_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)?now('UTC')->addMinutes(5):now('UTC')->addDay()]);
            $stage='TRANSPORT';
            try{
                $raw=app(GlobalProviderTransport::class)->publicBytes($spec['url'],$spec['max']);
                $stage='NORMALIZATION';
                $r=self::normalize($source,$id,$raw);
                $stage='PERSISTENCE';
                DB::transaction(function()use($key,$spec,$raw,$r){
                    $observed=now('UTC')->format('Y-m-d H:i:s');
                    DB::table('ii_market_history_evidence')->insertOrIgnore($key+['sha256'=>$r['source_sha256'],'compressed_base64'=>MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$spec['url'],'acquired_at'=>$observed]);
                    app(TemporalEvidence::class)->record($key['user_id'],'MARKET',$key['source'],$key['identity'],$r['source_sha256'],$observed);
                    DB::table('ii_market_history_runs')->where($key)->update(['status'=>'STORED','next_at'=>in_array($key['source'],[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE],true)?now('UTC')->addMinute():now('UTC')->addDay()]);
                });
                return ['status'=>'STORED','requests'=>1,'observations'=>$r['observations'],'excluded'=>count($r['excluded_dates']),'source_sha256'=>$r['source_sha256']];
            }catch(\Throwable $e){
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                $q->update(['status'=>$status,'next_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay()]);
                $reason=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():$status;
                $httpStatus=$stage==='TRANSPORT'&&in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED','II_PUBLIC_TRANSPORT_HTTP'],true)&&is_int($e->getCode())&&$e->getCode()>=100&&$e->getCode()<=599?$e->getCode():null;
                $diagnostic=['source'=>$source,'failure_stage'=>$stage,'reason'=>$reason,'http_status'=>$httpStatus,'status'=>$status,'next_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay()->format('Y-m-d H:i:s')];
                \Illuminate\Support\Facades\Log::warning('II_EXTENDED_ACQUISITION_FAILED',$diagnostic);
                return $diagnostic+['requests'=>1,'local_available'=>$local!==null];
            }
        });
    }
    public function inventory(int $owner):array{
        $this->owner($owner);
        return DB::table('ii_market_history_evidence')->where('user_id',$owner)->selectRaw('source, count(*) as versions, count(distinct identity) as series, sum(raw_bytes) as original_bytes')->groupBy('source')->get()->toArray();
    }
}
