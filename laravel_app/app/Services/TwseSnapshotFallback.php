<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

final class TwseSnapshotFallback
{
    public function acquire(int $owner): array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_TWSE_OWNER');
        $policy=DB::table('ii_twse_cycle_settings')->where('user_id',$owner)->first();
        $reason=null;
        if ($policy && $policy->status==='BLOCKED_COST') $reason='BLOCKED_COST';
        elseif ($policy && $policy->status==='WAIT_QUOTA' && $policy->next_attempt_at && now('UTC')->lt(\Illuminate\Support\Carbon::parse($policy->next_attempt_at,'UTC'))) $reason='WAIT_QUOTA';
        if ($reason===null) {
            try {
                $snapshot=app(TwseDailySource::class)->acquire();
                return app(GlobalResearchWarehouse::class)->storeTwse($owner,$snapshot['raw'])+['fallback'=>false];
            } catch (\Throwable $e) {
                $reason=match($e->getMessage()){
                    'II_PAYMENT_REQUIRED'=>'BLOCKED_COST',
                    'II_FREE_QUOTA_EXHAUSTED'=>'WAIT_QUOTA',
                    default=>'SOURCE_UNAVAILABLE',
                };
                if (in_array($reason,['BLOCKED_COST','WAIT_QUOTA'],true)) {
                    DB::table('ii_twse_cycle_settings')->updateOrInsert(['user_id'=>$owner],[
                        'status'=>$reason,'next_attempt_at'=>$reason==='WAIT_QUOTA'?now('UTC')->addDay():null,'updated_at'=>now('UTC')]);
                }
            }
        }
        $local=app(GlobalResearchWarehouse::class)->latestTaiwan($owner);
        return ['status'=>$local['date']?'LOCAL_FALLBACK':'UNAVAILABLE','reason'=>$reason,'fallback'=>true,'date'=>$local['date'],'age_days'=>$local['age_days'],'observations'=>count($local['rows']),'stored'=>(bool)$local['date'],'trading_authorized'=>false];
    }
}
