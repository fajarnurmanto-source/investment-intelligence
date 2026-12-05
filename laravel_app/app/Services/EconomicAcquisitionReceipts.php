<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** A successful observation batch and its invocation path, not OS-level attestation. */
final class EconomicAcquisitionReceipts
{
    public function latestScheduled(int $owner,string $provider,?string $activation):?array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!isset(EconomicEventWarehouse::SOURCES[$provider]))throw new \InvalidArgumentException('II_ECON_RECEIPT_SCOPE');
        if($activation===null)return null;
        $row=DB::table('ii_economic_acquisition_receipts')->where([
            'user_id'=>$owner,'provider'=>$provider,'entrypoint'=>'SCHEDULED_COMMAND'
        ])->where('observed_at','>=',$activation)->orderByDesc('observed_at')->orderByDesc('id')->first();
        if(!$row)return null;
        $matches=DB::table('ii_temporal_observations as o')->join('ii_economic_event_versions as v',function($join){
            $join->on('o.user_id','=','v.user_id')->on('o.source','=','v.provider')->on('o.subject','=','v.event_key')->on('o.content_sha256','=','v.version_hash');
        })->where(['o.user_id'=>$owner,'o.domain'=>'ECONOMIC','o.source'=>$provider,'o.context_sha256'=>$row->feed_sha256,'o.observed_at'=>$row->observed_at])->select('o.id','v.payload','v.version_hash')->limit(201)->get();
        $valid=$row->observations>=1&&$row->observations<=200&&$row->inserted>=0&&$row->inserted<=$row->observations
            &&preg_match('/^[a-f0-9]{64}$/D',$row->feed_sha256)&&$matches->count()===$row->observations
            &&$matches->pluck('id')->unique()->count()===$row->observations
            &&$matches->every(fn($v)=>hash_equals($v->version_hash,hash('sha256',$v->payload)));
        return ['entrypoint'=>$row->entrypoint,'observed_at'=>$row->observed_at,'feed_sha256'=>$row->feed_sha256,'observations'=>(int)$row->observations,'inserted'=>(int)$row->inserted,
            'integrity'=>$valid?'VERIFIED_BATCH':'REVIEW_REQUIRED','os_scheduler_attested'=>false,'predictive_admitted'=>false,'requests'=>0];
    }
}
