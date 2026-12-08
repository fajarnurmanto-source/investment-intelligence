<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Exact historical date only; the alternate remains separate from monthly and
 * official daily prices. Share provider stops/lock with existing bulk fallback. */
final class FinMindDatedRecovery
{
    public const SOURCE='FINMIND_DATED';
    public const RIGHTS=FinMindHistoryFallback::RIGHTS;
    public static function spec(string $id):array
    {
        if(!preg_match('/^([0-9]{4}):([0-9]{4}-[0-9]{2}-[0-9]{2})$/D',$id,$m)||!UnifiedHistoricalMarketData::date($m[2])||$m[2]<'2010-01-01'||$m[2]>=now('UTC')->toDateString())throw new \InvalidArgumentException('II_FINMIND_DATED_SCOPE');
        return ['code'=>$m[1],'date'=>$m[2],'url'=>FinMindHistoryFallback::URL.'?dataset=TaiwanStockPrice&data_id='.$m[1].'&start_date='.$m[2].'&end_date='.$m[2],'max'=>1048576];
    }
    public static function normalize(string $id,string $raw):array
    {
        $s=self::spec($id);
        $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if(($j['status']??null)===429)throw new \RuntimeException('WAIT_QUOTA');
        if(in_array($j['status']??null,[400,401,402,403],true))throw new \RuntimeException('BLOCKED_COST');
        if(!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])!==1||($j['data'][0]['date']??null)!==$s['date'])throw new \RuntimeException('II_FINMIND_DATED_EXACT_DATE');
        $rows=app(FinMindHistoryFallback::class)->normalize($raw,$s['code'],substr($s['date'],0,7));
        if(count($rows)!==1||$rows[0]['date']!==$s['date'])throw new \RuntimeException('II_FINMIND_DATED_EXACT_DATE');
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>$rows,'observations'=>1,'excluded_dates'=>[],'source_sha256'=>hash('sha256',$raw),'rights_reference'=>self::RIGHTS,'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    public static function providerStop():?string
    {
        $monthly=DB::table('ii_finmind_history_receipts');
        $dated=DB::table('ii_market_history_runs')->whereIn('source',[self::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE,FinMindDistributionReference::SOURCE,FinMindTradingCalendar::SOURCE]);
        if((clone $monthly)->where('status','BLOCKED_COST')->exists()||(clone $dated)->where('status','BLOCKED_COST')->exists())return 'BLOCKED_COST';
        if((clone $monthly)->whereIn('status',['PENDING','STORED','WAIT_QUOTA','ACCESS_DENIED'])->where('next_attempt_at','>',now('UTC'))->exists()||
            (clone $dated)->whereIn('status',['PENDING','STORED','WAIT_QUOTA','ACCESS_DENIED'])->where('next_at','>',now('UTC'))->exists())return 'COOLDOWN';
        return null;
    }
    public function acquire(int $owner,string $id,bool $requireObserved=false):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FINMIND_DATED_OWNER');
        $s=self::spec($id);
        return Cache::lock('ii-finmind-history-global',120)->block(2,function()use($owner,$id,$s,$requireObserved){
            if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FINMIND_DATED_OWNER');
            $archive=app(ExtendedMarketHistory::class);
            // This source was introduced with mandatory temporal recording.
            // Legacy fallback in the generic reader must not certify reuse.
            try{$local=$archive->read($owner,self::SOURCE,$id);}
            catch(\Throwable){return ['status'=>'REVIEW_REQUIRED','reason'=>'II_FINMIND_DATED_ARCHIVE_REVIEW','requests'=>0];}
            if($local){
                if(!$local['temporal_observation_recorded'])return ['status'=>'REVIEW_REQUIRED','reason'=>'II_FINMIND_DATED_LINEAGE','requests'=>0];
                return ['status'=>'ALREADY_STORED','requests'=>0,'observations'=>1,'source_sha256'=>$local['source_sha256']];
            }
            $stop=self::providerStop();if($stop)return ['status'=>$stop,'requests'=>0];
            $key=['user_id'=>$owner,'source'=>self::SOURCE,'identity'=>$id];
            $q=DB::table('ii_market_history_runs')->where($key);$old=$q->first();
            if($old&&$old->next_at&&$old->next_at>now('UTC')->format('Y-m-d H:i:s'))return ['status'=>'COOLDOWN','requests'=>0];
            $known=app(GlobalResearchWarehouse::class)->latestTaiwan($owner);
            if(!in_array($s['code'].'@XTAI',array_column($known['rows']??[],'identity'),true))return ['status'=>'UNVERIFIED_IDENTITY','reason'=>'II_FINMIND_DATED_IDENTITY_UNVERIFIED','requests'=>0];
            // Do not spend quota if official or existing alternate evidence is
            // already available locally, including content observed today. This is
            // operational reuse only, not an admitted historical cutoff.
            $r=app(TaiwanLocalHistory::class)->at($owner,$s['code'],$s['date'],$s['date'],now('UTC')->addDay()->toDateString());
            if($r['provider_errors'])return ['status'=>'REVIEW_REQUIRED','requests'=>0];
            foreach($r['provider_series'] as $v)if($v['rows'])return ['status'=>'LOCAL_COVERAGE_EXISTS','requests'=>0];
            // Local absence is not proof of a trading session. Recheck the
            // current reference originals before spending any provider quota.
            try{$eligibility=app(TaiwanMarketCoverage::class)->dispatchEvidence($owner,$id,$requireObserved);}
            catch(\Throwable){return ['status'=>'REVIEW_REQUIRED','reason'=>'II_TAIWAN_DISPATCH_REFERENCE_REVIEW','requests'=>0];}
            if($eligibility['status']!=='ELIGIBLE')return ['status'=>'REVIEW_REQUIRED','reason'=>$eligibility['status'],'requests'=>0];
            DB::table('ii_market_history_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>now('UTC')->addMinutes(5)]);
            try{
                $raw=app(GlobalProviderTransport::class)->publicBytes($s['url'],$s['max']);
                $r=self::normalize($id,$raw);
                DB::transaction(function()use($key,$s,$raw,$r){
                    $observed=now('UTC')->format('Y-m-d H:i:s');
                    DB::table('ii_market_history_evidence')->insertOrIgnore($key+['sha256'=>$r['source_sha256'],'compressed_base64'=>MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$s['url'],'acquired_at'=>$observed]);
                    app(TemporalEvidence::class)->record($key['user_id'],'MARKET',self::SOURCE,$key['identity'],$r['source_sha256'],$observed);
                    DB::table('ii_market_history_runs')->where($key)->update(['status'=>'STORED','next_at'=>now('UTC')->addMinute()]);
                });
                return ['status'=>'STORED','requests'=>1,'observations'=>1,'source_sha256'=>$r['source_sha256'],'predictive_admitted'=>false];
            }catch(\Throwable $e){
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                $q->update(['status'=>$status,'next_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay()]);
                return ['status'=>$status,'requests'=>1,'reason'=>preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():$status];
            }
        });
    }
    public function series(int $owner,string $code,string $from,string $to,?string $asOf):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code))throw new \InvalidArgumentException('II_FINMIND_DATED_SCOPE');
        $ids=DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>self::SOURCE])->whereBetween('identity',[$code.':'.$from,$code.':'.$to])->distinct()->orderBy('identity')->pluck('identity');
        $rows=[];$observed=null;
        foreach($ids as $id){
            $r=app(ExtendedMarketHistory::class)->read($owner,self::SOURCE,$id,$asOf);
            if(!$r)continue;
            if(!$r['temporal_observation_recorded'])throw new \RuntimeException('II_FINMIND_DATED_LINEAGE');
            $rows[]=$r['rows'][0]+['source_sha256'=>$r['source_sha256'],'locally_observed_at'=>$r['acquired_at']];
            $observed=max($observed??'',$r['acquired_at']);
        }
        return ['rows'=>$rows,'locally_observed_at'=>$observed];
    }
}
