<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Local-only source status: distinguish last successful archive from last run. */
final class EcbSourceHealth
{
    public function inspect(int $owner):array {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_ECB_HEALTH_OWNER');
        $out=[];
        $jobs=DB::table('ii_extended_history_jobs')->where(['user_id'=>$owner,'source'=>EcbReferenceRates::SOURCE])->get(['identity','status','next_at'])->keyBy('identity');
        foreach(EcbReferenceRates::CURRENCIES as $id){
            $run=DB::table('ii_market_history_runs')->where(['user_id'=>$owner,'source'=>EcbReferenceRates::SOURCE,'identity'=>$id])->first();
            $r=['identity'=>$id,'units'=>$id.' per EUR','state'=>'NOT_STORED','last_run'=>$run?->status,'next_at'=>$run?->next_at,'latest_date'=>null,'value'=>null,'observed_at'=>null,'observations'=>0,'source_sha256'=>null,'source_url'=>EcbReferenceRates::url($id),'country'=>EcbReferenceRates::COUNTRIES[$id],'queue_status'=>$jobs->get($id)?->status??'NOT_QUEUED','queue_next_at'=>$jobs->get($id)?->next_at,'expanded_scope'=>!in_array($id,EcbReferenceRates::BASE_CURRENCIES,true),'pilot_observed'=>false];
            try{
                $a=app(ExtendedMarketHistory::class)->read($owner,EcbReferenceRates::SOURCE,$id);
                if($a){
                    $last=$a['rows'][array_key_last($a['rows'])];
                    $r=array_replace($r,['state'=>$last['date']<now('UTC')->subDays(7)->toDateString()?'STALE_REFERENCE':'RECENT_REFERENCE','latest_date'=>$last['date'],'value'=>$last['value'],'observed_at'=>$a['acquired_at'],'observations'=>$a['observations'],'source_sha256'=>$a['source_sha256'],'pilot_observed'=>$a['temporal_observation_recorded']===true]);
                }
            }catch(\Throwable){$r['state']='REVIEW_REQUIRED';}
            $out[]=$r;
        }
        return ['series'=>$out,'queue'=>app(ExtendedHistoryQueue::class)->status($owner,EcbReferenceRates::SOURCE),'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
