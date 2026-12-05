<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class TwseAcquisitionCycle
{
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_TWSE_OWNER');
    }

    public function configure(int $owner,bool $enabled): void
    {
        $this->owner($owner);
        Cache::lock('ii-twse-cycle-'.$owner,120)->block(2,function()use($owner,$enabled){
            $this->owner($owner);
            DB::table('ii_twse_cycle_settings')->updateOrInsert(['user_id'=>$owner],['enabled'=>$enabled,'updated_at'=>now('UTC')]);
        });
    }

    /** Read-only evidence of policy state, not a claim of scheduler execution. */
    public function status(int $owner):array
    {
        $this->owner($owner);
        $p=DB::table('ii_twse_cycle_settings')->where('user_id',$owner)->first();
        return ['enabled'=>(bool)($p->enabled??false),'status'=>$p->status??'DISABLED','attempts'=>(int)($p->attempts??0),
            'next_attempt_at'=>$p->next_attempt_at??null,'completed_day'=>$p->completed_day??null,'last_source_date'=>$p->last_source_date??null,
            'updated_at'=>$p->updated_at??null,'os_scheduler_attested'=>false,'requests'=>0,'predictive_admitted'=>false];
    }

    public function run(int $owner): array
    {
        $this->owner($owner);
        return Cache::lock('ii-twse-cycle-'.$owner,120)->block(2,function()use($owner){
            $this->owner($owner);
            $p=DB::table('ii_twse_cycle_settings')->where('user_id',$owner)->first();
            if (!$p || !$p->enabled) return ['status'=>'DISABLED','requests'=>0];
            if ($p->status==='BLOCKED_COST') return ['status'=>'BLOCKED_COST','requests'=>0];
            if ($p->next_attempt_at && now('UTC')->lt(\Illuminate\Support\Carbon::parse($p->next_attempt_at,'UTC'))) return ['status'=>'WAIT','requests'=>0];
            $day=now('Asia/Taipei')->toDateString();
            if ($p->completed_day===$day) return ['status'=>'ALREADY_CHECKED','requests'=>0];
            $attempts=(int)$p->attempts+1;
            $scope=DB::table('ii_twse_cycle_settings')->where('user_id',$owner);
            $scope->update(['status'=>'PENDING','attempts'=>$attempts,'next_attempt_at'=>now('UTC')->addMinutes(min(1440,30*(2**min(6,$attempts-1)))),'updated_at'=>now('UTC')]);
            try {
                $snapshot=app(TwseDailySource::class)->acquire();
                $result=app(GlobalResearchWarehouse::class)->storeTwse($owner,$snapshot['raw']);
                // A valid archive of an earlier date is not evidence that
                // today's publication has arrived. Allow at most one extra
                // check after a first successful prior-date response, using
                // the existing lease. No assumption about exchange holidays.
                $prior=$result['date']<$day;
                $retry=$prior&&$attempts===1;
                $cycleStatus=$retry?'WAIT_SOURCE_DATE':($prior?'VERIFIED_PRIOR_DATE':'VERIFIED');
                $scope->update(['status'=>$cycleStatus,'attempts'=>$retry?$attempts:0,
                    'next_attempt_at'=>$retry?now('UTC')->addMinutes(30):null,
                    'completed_day'=>$retry?$p->completed_day:$day,
                    'last_source_date'=>$result['date'],'updated_at'=>now('UTC')]);
                return $result+['requests'=>1,'cycle_status'=>$cycleStatus,'source_date_matches_check_day'=>!$prior,'calendar_verified'=>false];
            } catch (\Throwable $e) {
                if ($e->getMessage()==='II_PAYMENT_REQUIRED') {
                    $scope->update(['status'=>'BLOCKED_COST','next_attempt_at'=>null,'updated_at'=>now('UTC')]);
                    return ['status'=>'BLOCKED_COST','requests'=>1];
                }
                if ($e->getMessage()==='II_FREE_QUOTA_EXHAUSTED') {
                    $scope->update(['status'=>'WAIT_QUOTA','next_attempt_at'=>now('UTC')->addDay(),'updated_at'=>now('UTC')]);
                    return ['status'=>'WAIT_QUOTA','requests'=>1];
                }
                $reason=$e instanceof \Illuminate\Http\Client\ConnectionException?'II_CONNECTION_FAILED':(preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TWSE_REVIEW_REQUIRED');
                $scope->update(['status'=>'RETRY','updated_at'=>now('UTC')]);
                \Illuminate\Support\Facades\Log::warning('II_TWSE_DAILY_RETRY',['reason'=>$reason,'exception_class'=>get_class($e)]);
                return ['status'=>'RETRY','reason'=>$reason,'requests'=>1];
            }
        });
    }
}
