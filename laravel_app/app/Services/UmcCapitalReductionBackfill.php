<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Two accepted UMC event months only, using the existing owner-local bulk
 * queue. No general UMC history expansion, no new scheduler or model admission. */
final class UmcCapitalReductionBackfill
{
    public const CODE='2303';
    public const MONTHS=['2007-09','2007-10'];
    public const ACCEPTED_AT='2026-12-08 22:58:11';

    public static function scope(string $code,string $month):bool{
        return $code===self::CODE&&in_array($month,self::MONTHS,true)&&now('UTC')->toDateTimeString()>=self::ACCEPTED_AT;
    }

    public function plan(int $owner):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_UMC_REDUCTION_OWNER');
        $base=['identity'=>'2303@XTAI','scope'=>'TWO_ACCEPTED_CONVERSION_MONTHS_ONLY',
            'months'=>self::MONTHS,'verified_months'=>[],'missing_months'=>[],'pending_months'=>[],
            'next_month'=>null,'eligible_pending_months'=>[],'source_hashes'=>[],
            'price_basis_verified'=>false,'calendar_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'queue_writes'=>0];
        $companion=app(TaiwanCompanionBackfill::class);
        if(!self::scope(self::CODE,self::MONTHS[0])||!$companion->enabled($owner))return ['status'=>'DISABLED']+$base;
        $paired=$companion->plan($owner);
        if($paired['status']!=='AVAILABLE_ANCHOR_MONTHS_PAIRED_NOT_CALENDAR_VERIFIED'||$paired['paired_receipt_months']<1)
            return ['status'=>'WAIT_VERIFIED_COMPANION_PAIR']+$base;
        $fm=app(FinMindHistoryFallback::class);
        $scope=['user_id'=>$owner,'code'=>self::CODE];
        $jobs=DB::table('ii_twse_bulk_jobs')->where($scope)->whereIn('month',self::MONTHS)->pluck('status','month')->all();
        $receipts=DB::table('ii_finmind_history_receipts')->where($scope)->whereIn('month',self::MONTHS)->get()->keyBy('month');
        foreach(self::MONTHS as $month){
            $r=$receipts->get($month);$status=$jobs[$month]??null;
            if($r&&$r->status==='STORED'){
                try{
                    if(!is_string($r->updated_at)||$r->updated_at>now('UTC')->toDateTimeString())
                        throw new \RuntimeException('II_UMC_REDUCTION_FUTURE_RECEIPT');
                    $fm->verifiedReceipt($r,self::CODE,$month);
                }catch(\Throwable){return array_replace($base,['status'=>'HOLD_SOURCE_INTEGRITY','held_month'=>$month]);}
                $base['verified_months'][]=$month;$base['source_hashes'][$month]=$r->source_sha256;
                // Recover an interrupted queue transition by verified local reuse.
                if(in_array($status,['QUEUED','RUNNING','RETRY','WAIT'],true))$base['pending_months'][]=$month;
                elseif($status!==null&&$status!=='ALTERNATIVE_STORED')
                    return array_replace($base,['status'=>'HOLD_TERMINAL_EVENT_JOB','held_month'=>$month]);
                continue;
            }
            // A prior malformed response or cost/rights denial requires review,
            // not automatic repeat of this special qualification.
            if($r&&in_array($r->status,['RETRY','BLOCKED_COST','ACCESS_DENIED','WAIT_QUOTA'],true))
                return array_replace($base,['status'=>'HOLD_EVENT_PROVIDER_REVIEW','held_month'=>$month,'provider_status'=>$r->status]);
            $base['missing_months'][]=$month;
            if(in_array($status,['QUEUED','RUNNING','RETRY','WAIT'],true))$base['pending_months'][]=$month;
            elseif($status!==null)return array_replace($base,['status'=>'HOLD_TERMINAL_EVENT_JOB','held_month'=>$month]);
        }
        if(count($base['pending_months'])>1)return ['status'=>'HOLD_MULTIPLE_EVENT_JOBS']+$base;
        if($base['pending_months'])return array_replace($base,['status'=>'EVENT_JOB_PENDING','eligible_pending_months'=>$base['pending_months']]);
        if($base['missing_months'])return array_replace($base,['status'=>'EVENT_MONTH_MISSING','next_month'=>$base['missing_months'][0]]);
        return ['status'=>'EVENT_ARCHIVES_PRESENT_NOT_RETURN_CERTIFIED']+$base;
    }

    public function dispatchAllowed(int $owner,string $code,string $month):bool{
        if(!self::scope($code,$month)||!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))return false;
        $p=$this->plan($owner);
        return in_array($month,$p['eligible_pending_months'],true)&&
            DB::table('ii_twse_bulk_jobs')->where(['user_id'=>$owner,'code'=>$code,'month'=>$month,'status'=>'RUNNING'])->exists();
    }
}
