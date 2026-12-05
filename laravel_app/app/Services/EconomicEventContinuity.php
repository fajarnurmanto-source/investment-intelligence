<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Opt-in durable coordinator for already reviewed fixed RSS feeds.
 * The warehouse owns all network, validation, cooldown and cost-stop logic. */
final class EconomicEventContinuity
{
    private function owner(int $owner):void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_ECON_CONTINUITY_OWNER');
    }
    private function lock(int $owner){return Cache::lock('ii-econ-continuity-'.$owner,180);}
    public function configure(int $owner,bool $enabled):array{
        $this->owner($owner);
        return $this->lock($owner)->block(2,function()use($owner,$enabled){
            $this->owner($owner);
            DB::table('ii_economic_continuity_policies')->updateOrInsert(['user_id'=>$owner],['enabled'=>$enabled,'updated_at'=>now('UTC')]);
            return $this->status($owner);
        });
    }
    public function status(int $owner):array{
        $this->owner($owner);
        $policy=DB::table('ii_economic_continuity_policies')->where('user_id',$owner)->first();
        $feeds=[];
        foreach(EconomicEventWarehouse::SOURCES as $provider=>$spec){
            $run=DB::table('ii_economic_feed_runs')->where(['user_id'=>$owner,'provider'=>$provider])->first();
            $blocked=DB::table('ii_economic_feed_runs')->where('provider',$provider)->where('status','BLOCKED_COST')->exists();
            $versions=DB::table('ii_economic_event_versions')->where(['user_id'=>$owner,'provider'=>$provider]);
            $feeds[]=['provider'=>$provider,'category'=>$spec[1],'last_run'=>$run?->status,'cost_stop'=>$blocked,
                'next_at'=>$run?->next_at,'last_reason'=>$run?->last_reason,'consecutive_failures'=>(int)($run?->consecutive_failures??0),
                // Only explicitly attempted BEA pilots may retry, after existing cooldown.
                'pilot_retry_eligible'=>$provider===EconomicEventWarehouse::BEA&&$run!==null&&$run->status==='RETRY'&&(int)$run->consecutive_failures<3&&!(clone $versions)->exists(),
                'eligible_for_schedule'=>!in_array($provider,EconomicEventWarehouse::PILOT_SOURCES,true)||(clone $versions)->exists(),'stored_versions'=>$versions->count(),'latest_publication'=>$versions->max('published_at'),
                'latest_first_observation'=>$versions->max('observed_at'),
                'latest_scheduled_receipt'=>app(EconomicAcquisitionReceipts::class)->latestScheduled($owner,$provider,$policy?->updated_at)];
        }
        return ['status'=>$policy&&$policy->enabled?'ENABLED':'DISABLED','feeds'=>$feeds,'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    public function tick(int $owner,string $entrypoint='CONTINUITY_MANUAL'):array{
        $this->owner($owner);
        if(!in_array($entrypoint,['CONTINUITY_MANUAL','SCHEDULED_COMMAND'],true))throw new \InvalidArgumentException('II_ECON_ENTRYPOINT');
        return $this->lock($owner)->block(2,function()use($owner,$entrypoint){
            $state=$this->status($owner);
            $flags=['predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
            if($state['status']!=='ENABLED')return ['status'=>'DISABLED','requests'=>0]+$flags;
            $now=now('UTC')->format('Y-m-d H:i:s');
            $due=array_values(array_filter($state['feeds'],fn($f)=>($f['eligible_for_schedule']||$f['pilot_retry_eligible'])&&!$f['cost_stop']&&($f['next_at']===null||$f['next_at']<=$now)));
            usort($due,fn($a,$b)=>strcmp($a['next_at']??'',$b['next_at']??'')?:strcmp($a['provider'],$b['provider']));
            if(!$due)return ['status'=>'NO_ELIGIBLE_FEED','requests'=>0]+$flags;
            // One eligible provider per tick; no retry/fallback bypass of warehouse policy.
            return app(EconomicEventWarehouse::class)->acquire($owner,$due[0]['provider'],$entrypoint)+$flags;
        });
    }
}
