<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Build only a current-day, owner-selected comparable research pair.
 * Never create empty snapshots, backdate decisions or claim benchmark validity. */
final class ProspectivePairBootstrap
{
    public function run(int $owner,string $target,string $benchmark,string $source,bool $store=false):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_PAIR_OWNER');
        foreach([$target,$benchmark] as $id)if(!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$id))throw new \InvalidArgumentException('II_PAIR_IDENTITY');
        if($target===$benchmark||substr($target,-4)!==substr($benchmark,-4)||!in_array($source,PointInTimeFeatureStore::SOURCES,true))throw new \InvalidArgumentException('II_PAIR_SCOPE');
        $cutoff=now('UTC')->toDateString();
        $from=now('UTC')->subDays($source==='TWSE_DAILY'?TwseResearchContinuity::LOOKBACK_DAYS:90)->toDateString();
        $to=now('UTC')->subDay()->toDateString();
        $base=['target'=>$target,'benchmark'=>$benchmark,'source'=>$source,'decision_cutoff'=>$cutoff,'scope'=>'CURRENT_LOCAL_OBSERVATION_RESEARCH_ONLY','requests'=>0,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'benchmark_verified'=>false,'total_return_verified'=>false];
        return DB::transaction(function()use($owner,$target,$benchmark,$source,$store,$cutoff,$from,$to,$base){
            $hist=app(UnifiedHistoricalMarketData::class);
            $series=[];
            foreach([$target,$benchmark] as $id){
                $h=$hist->read($owner,$id,$from,$to,$cutoff);
                $s=array_values(array_filter($h['series'],fn($v)=>$v['source']===$source));
                if(isset($h['source_errors'][$source])||isset($h['source_errors']['TAIWAN_LOCAL']))return $base+['status'=>'HOLD_SOURCE_REVIEW','identity'=>$id];
                if(count($s)!==1||$s[0]['integrity']!=='RAW_HASH_VERIFIED')return $base+['status'=>'HOLD_MISSING_EXACT_SOURCE','identity'=>$id];
                $s=$s[0];
                if(count($s['rows'])<21)return $base+['status'=>'HOLD_INSUFFICIENT_OBSERVATIONS','identity'=>$id,'observations'=>count($s['rows'])];
                foreach($s['rows'] as $r)if(!is_string($r['locally_observed_at']??null)||$r['locally_observed_at']>=$cutoff.' 00:00:00'||!preg_match('/^[a-f0-9]{64}$/D',(string)($r['source_sha256']??'')))return $base+['status'=>'HOLD_OBSERVATION_LINEAGE','identity'=>$id];
                $series[$id]=$s;
            }
            $a=$series[$target];$b=$series[$benchmark];
            $dates=array_column($a['rows'],'date');
            if($dates!==array_column($b['rows'],'date')||$a['currency']!==$b['currency']||$a['price_basis']!==$b['price_basis'])return $base+['status'=>'HOLD_COMPARABILITY'];
            $last=end($dates);$first=$source==='TWSE_DAILY'?$from:$dates[0];
            if((new \DateTimeImmutable($last))->diff(new \DateTimeImmutable($cutoff))->days>7)return $base+['status'=>'HOLD_STALE_ANCHOR','anchor_date'=>$last];
            $meta=['from'=>$first,'to'=>$last,'observations'=>count($dates),'currency'=>$a['currency'],'price_basis'=>$a['price_basis']];
            $s=app(PointInTimeFeatureStore::class);
            $existing=[];
            foreach([$target,$benchmark] as $id){
                $ids=DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'identity'=>$id,'decision_cutoff'=>$cutoff])->pluck('id');
                if($ids->count()>1)return $base+['status'=>'HOLD_AMBIGUOUS_SNAPSHOT','identity'=>$id]+$meta;
                if($ids->count()===1){
                    $p=$s->read($owner,(int)$ids[0]);$m=$p['market']['evidence']??[];
                    $hash=hash('sha256',json_encode($series[$id]['rows'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION));
                    if($p['from']!==$first||$p['to']!==$last||$p['selected_source']!==$source||($m['rows_sha256']??null)!==$hash)return $base+['status'=>'HOLD_EXISTING_SNAPSHOT_CONFLICT','identity'=>$id]+$meta;
                    $existing[$id]=$p;
                }
            }
            if(!$store)return $base+['status'=>'READY_RESEARCH_PAIR_PREVIEW','existing_snapshots'=>count($existing)]+$meta;
            $result=[];
            foreach([$target,$benchmark] as $id){
                $p=$existing[$id]??$s->build($owner,$id,$source,$first,$last,$cutoff);
                $m=$p['market']['evidence']??[];
                if(($m['rows_sha256']??null)!==hash('sha256',json_encode($series[$id]['rows'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION))||($m['observations']??0)!==count($dates)||($p['market']['anchor']['date']??null)!==$last||($m['observation_dates_sha256']??null)!==hash('sha256',json_encode($dates,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)))throw new \RuntimeException('II_PAIR_BUILD_PARITY');
                $c=app(UnifiedPitContext::class)->build($owner,$p['id']);
                $result[$id]=['snapshot_id'=>$p['id'],'snapshot_sha256'=>$p['snapshot_sha256'],'context_id'=>$c['id'],'context_sha256'=>$c['context_sha256']];
            }
            return $base+['status'=>'STORED_RESEARCH_PAIR','pairs'=>$result,'protocol_registered'=>false]+$meta;
        });
    }
}
