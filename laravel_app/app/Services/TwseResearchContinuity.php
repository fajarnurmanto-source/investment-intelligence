<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Explicit owner-scoped prospective collection; no acquisition, backdating or model admission. */
final class TwseResearchContinuity
{
    public const LOOKBACK_DAYS=120;
    public const PROTOCOL_DAYS=365;
    private function owner(int $owner):void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_TWSE_RESEARCH_OWNER');
    }

    public function enable(int $owner,string $target,string $proxy):array {
        $this->owner($owner);
        if($target===$proxy||!preg_match('/^[0-9]{4}@XTAI$/D',$target)||!preg_match('/^[0-9]{4}@XTAI$/D',$proxy))
            throw new \InvalidArgumentException('II_TWSE_RESEARCH_SCOPE');
        return Cache::lock('ii-twse-research-'.$owner,180)->block(2,function()use($owner,$target,$proxy){
            $available=array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity');
            if(!in_array($target,$available,true)||!in_array($proxy,$available,true))throw new \InvalidArgumentException('II_TWSE_RESEARCH_SCOPE');
            $p=DB::table('ii_twse_research_plans')->where('user_id',$owner)->first();
            if($p&&($p->target!==$target||$p->proxy!==$proxy))throw new \RuntimeException('II_TWSE_RESEARCH_SCOPE_LOCKED');
            if(!$p)DB::table('ii_twse_research_plans')->insert(['user_id'=>$owner,'target'=>$target,'proxy'=>$proxy,'enabled'=>true,'created_at'=>now('UTC'),'updated_at'=>now('UTC')]);
            else DB::table('ii_twse_research_plans')->where('user_id',$owner)->update(['enabled'=>true,'updated_at'=>now('UTC')]);
            return $this->status($owner);
        });
    }

    public function disable(int $owner):array {
        $this->owner($owner);
        return Cache::lock('ii-twse-research-'.$owner,180)->block(2,function()use($owner){
            DB::table('ii_twse_research_plans')->where('user_id',$owner)->update(['enabled'=>false,'updated_at'=>now('UTC')]);
            return $this->status($owner);
        });
    }

    public function status(int $owner):array {
        $this->owner($owner);
        $p=DB::table('ii_twse_research_plans')->where('user_id',$owner)->first();
        return ['status'=>$p&&$p->enabled?'ENABLED':'DISABLED','target'=>$p?->target,'proxy'=>$p?->proxy,'requests'=>0,'model_training_admitted'=>false,'trading_authorized'=>false];
    }

    public function collect(int $owner):array {
        $this->owner($owner);
        return Cache::lock('ii-twse-research-'.$owner,180)->block(2,fn()=>DB::transaction(function()use($owner){
            $p=DB::table('ii_twse_research_plans')->where('user_id',$owner)->first();
            $flags=['requests'=>0,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
            if(!$p||!$p->enabled)return ['status'=>'DISABLED']+$flags;
            $today=now('UTC')->toDateString();$from=now('UTC')->subDays(self::LOOKBACK_DAYS)->toDateString();$to=now('UTC')->subDay()->toDateString();
            $ids=[$p->target,$p->proxy];$series=[];$monthly=[];$h=app(UnifiedHistoricalMarketData::class);
            foreach($ids as $identity){
                $r=$h->read($owner,$identity,$from,$to,$today);
                $m=array_values(array_filter($r['series'],fn($s)=>$s['source']==='TWSE_MONTHLY'&&$s['integrity']==='RAW_HASH_VERIFIED'));
                $monthly[$identity]=count($m)===1?$m[0]['observations']:0;
                $s=array_values(array_filter($r['series'],fn($s)=>$s['source']==='TWSE_DAILY'&&$s['integrity']==='RAW_HASH_VERIFIED'));
                if(count($s)!==1||isset($r['source_errors']['TWSE_DAILY'])||isset($r['source_errors']['TAIWAN_LOCAL']))
                    return ['status'=>'HOLD_DAILY_EVIDENCE','identity'=>$identity]+$flags;
                $series[]=$s[0];
            }
            [$a,$b]=$series;
            $dates=array_column($a['rows'],'date');
            $report=['cutoff_utc'=>$today,'daily_observations'=>count($dates),'monthly_observations_separate'=>$monthly,'anchor'=>$a['last_date']]+$flags;
            if($dates!==array_column($b['rows'],'date')||$a['currency']!==$b['currency']||$a['price_basis']!==$b['price_basis'])return ['status'=>'HOLD_COMPARABLE_COHORT_MISMATCH']+$report;
            if($a['last_date']<now('UTC')->subDays(7)->toDateString())return ['status'=>'HOLD_STALE_ANCHOR']+$report;
            $f=app(PointInTimeFeatureStore::class);$anchor=$a['last_date'];$snapshots=[];$prior=[];
            foreach($ids as $identity){
                $scope=DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'identity'=>$identity]);
                $current=(clone $scope)->where('decision_cutoff',$today)->pluck('id');
                if($current->count()>1)throw new \RuntimeException('II_TWSE_RESEARCH_AMBIGUOUS_SNAPSHOT');
                if($current->count()===1){
                    $s=$f->read($owner,(int)$current->first());
                    if($s['selected_source']!=='TWSE_DAILY'||$s['from']!==$from||$s['to']!==$anchor||($s['market']['anchor']['date']??null)!==$anchor||($s['market']['evidence']['rows_sha256']??null)!==hash('sha256',json_encode($series[array_search($identity,$ids,true)]['rows'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)))
                        throw new \RuntimeException('II_TWSE_RESEARCH_SCOPE_CONFLICT');
                    $snapshots[$identity]=$s;
                }
                $previous=(clone $scope)->where('decision_cutoff','<',$today)->orderByDesc('decision_cutoff')->orderByDesc('id')->first(['id']);
                if($previous)$prior[$identity]=$f->read($owner,(int)$previous->id);
            }
            // A repeated market anchor is not an independent observation, even on another UTC day.
            if(!$snapshots&&count($prior)===2&&count(array_filter($prior,fn($s)=>$s['selected_source']==='TWSE_DAILY'&&($s['market']['anchor']['date']??null)===$anchor))===2)
                return ['status'=>'UNCHANGED_MARKET_ANCHOR']+$report;
            foreach($ids as $identity){
                if(!isset($snapshots[$identity]))$snapshots[$identity]=$f->build($owner,$identity,'TWSE_DAILY',$from,$anchor,$today);
            }
            $report['snapshot_ids']=array_column(array_values($snapshots),'id');
            if(count($dates)<21)return ['status'=>'RESEARCH_SNAPSHOTS_AVAILABLE','protocol_status'=>'HOLD_INSUFFICIENT_OBSERVATIONS']+$report;
            $report['context_ids']=[];
            foreach($ids as $identity)$report['context_ids'][]=app(UnifiedPitContext::class)->build($owner,$snapshots[$identity]['id'])['id'];
            $existing=DB::table('ii_validation_protocols')->where(['user_id'=>$owner,'identity'=>$p->target])->orderByDesc('holdout_start')->orderByDesc('id')->first();
            $protocols=app(ProspectiveValidationProtocol::class);
            if($existing){
                $plan=$protocols->read($owner,(int)$existing->id);
                if($plan['source']!=='TWSE_DAILY'||$plan['benchmark_identity']!==$p->proxy)return ['status'=>'HOLD_EXISTING_PROTOCOL_SCOPE']+$report;
                // Keep previous protocol and outcome receipts immutable. A
                // disabled previous shadow policy must not be bypassed by rollover.
                if($plan['phase']==='WINDOW_ENDED_NOT_EVALUATED'){
                    $policy=DB::table('ii_shadow_continuity_policies')->where(['user_id'=>$owner,'protocol_id'=>$plan['id']])->first();
                    if($policy&&!$policy->enabled)return ['status'=>'PROSPECTIVE_COLLECTION_DISABLED','protocol_id'=>$plan['id']]+$report;
                    $report['previous_protocol_id']=$plan['id'];
                    $plan=$protocols->register($owner,$snapshots[$p->target]['id'],$snapshots[$p->proxy]['id'],now('UTC')->addDay()->toDateString(),now('UTC')->addDays(self::PROTOCOL_DAYS)->toDateString());
                }
            }else $plan=$protocols->register($owner,$snapshots[$p->target]['id'],$snapshots[$p->proxy]['id'],now('UTC')->addDay()->toDateString(),now('UTC')->addDays(self::PROTOCOL_DAYS)->toDateString());
            $report['shadow_collection']=app(ShadowResearchContinuity::class)->enrollLocalResearch($owner,$plan['id']);
            return ['status'=>'PROSPECTIVE_PROTOCOL_AVAILABLE','protocol_id'=>$plan['id'],'protocol_phase'=>$plan['phase']]+$report;
        }));
    }
}
