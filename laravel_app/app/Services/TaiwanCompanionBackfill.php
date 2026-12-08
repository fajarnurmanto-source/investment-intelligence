<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** One bounded UMC companion to the active TSMC historical plan.
 * Reuse the owner's existing watchlist as an additional scope gate.
 * Only months in 2009 with already verified TSMC receipts are candidates.
 * No inferred matched sessions, automatic enrollment or model admission. */
final class TaiwanCompanionBackfill
{
    public const CODE='2303';
    public const FROM='2009-01';
    public const TO='2009-12';
    public const ACCEPTED_AT='2026-12-08 12:29:56';

    public static function scope(string $code,string $month):bool{
        return $code===self::CODE&&preg_match('/^2009-(0[1-9]|1[0-2])$/D',$month)===1&&
            now('UTC')->toDateTimeString()>=self::ACCEPTED_AT;
    }
    public function enabled(int $owner):bool{
        if(!FinMindHistoryFallback::depthEnabled($owner)||!self::scope(self::CODE,self::TO))return false;
        $w=app(GlobalResearchWarehouse::class);
        if(!in_array(self::CODE.'@XTAI',$w->watchlist($owner),true))return false;
        $ids=array_column($w->latestTaiwan($owner)['rows'],'identity');
        return in_array('2330@XTAI',$ids,true)&&in_array(self::CODE.'@XTAI',$ids,true);
    }
    public function dispatchAllowed(int $owner,string $code,string $month):bool{
        if(!self::scope($code,$month)||!$this->enabled($owner))return false;
        $p=$this->plan($owner);
        return in_array($month,$p['eligible_pending_months'],true)&&
            DB::table('ii_twse_bulk_jobs')->where(['user_id'=>$owner,'code'=>$code,'month'=>$month,'status'=>'RUNNING'])->exists();
    }
    public function plan(int $owner):array{
        $base=['identity'=>self::CODE.'@XTAI','anchor_identity'=>'2330@XTAI','from'=>self::FROM,'to'=>self::TO,
            'verified_anchor_months'=>0,'verified_companion_months'=>0,'paired_receipt_months'=>0,
            'shared_observed_dates'=>0,'next_month'=>null,'eligible_pending_months'=>[],
            'scope'=>'BOUNDED_WATCHLIST_COMPANION_RECEIPT_PAIRING_NOT_MATCHED_MODEL_PANEL',
            'calendar_verified'=>false,'price_basis_verified'=>false,'historical_identity_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'queue_writes'=>0];
        if(!$this->enabled($owner))return ['status'=>'DISABLED']+$base;
        $verified=[];$fm=app(FinMindHistoryFallback::class);
        foreach(['2330',self::CODE] as $code){
            $verified[$code]=[];
            foreach(DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>$code,'status'=>'STORED'])
                ->whereBetween('month',[self::FROM,self::TO])->orderByDesc('month')->cursor() as $r){
                try{
                    if($r->updated_at>now('UTC')->toDateTimeString())throw new \RuntimeException('II_COMPANION_FUTURE_RECEIPT');
                    $verified[$code][$r->month]=array_column($fm->verifiedReceipt($r,$code,$r->month),'date');
                }catch(\Throwable){
                    return ['status'=>'HOLD_SOURCE_INTEGRITY','held_identity'=>$code.'@XTAI','held_month'=>$r->month]+$base;
                }
            }
        }
        $anchors=$verified['2330'];$companions=$verified[self::CODE];$shared=0;$paired=0;
        foreach($anchors as $month=>$dates)if(isset($companions[$month])){
            $paired++;$shared+=count(array_intersect($dates,$companions[$month]));
        }
        $base=array_replace($base,['verified_anchor_months'=>count($anchors),'verified_companion_months'=>count($companions),
            'paired_receipt_months'=>$paired,'shared_observed_dates'=>$shared]);
        $jobs=DB::table('ii_twse_bulk_jobs')->where(['user_id'=>$owner,'code'=>self::CODE])
            ->whereBetween('month',[self::FROM,self::TO])->pluck('status','month')->all();
        $pending=[];$missing=[];$held=[];
        foreach($anchors as $month=>$dates){
            if(isset($companions[$month]))continue;
            $status=$jobs[$month]??null;
            if(in_array($status,['QUEUED','RUNNING','RETRY','WAIT'],true))$pending[]=$month;
            elseif($status!==null)$held[]=$month;
            else $missing[]=$month;
        }
        if($held)return ['status'=>'HOLD_TERMINAL_COMPANION_JOB','held_months'=>$held]+$base;
        if(!$anchors)return ['status'=>'WAIT_ANCHOR_RECEIPTS']+$base;
        if(count($pending)>1)return ['status'=>'HOLD_MULTIPLE_PENDING_COMPANION_JOBS']+$base;
        if($pending)return array_replace($base,['status'=>'COMPANION_JOB_PENDING','eligible_pending_months'=>$pending]);
        if($missing)return array_replace($base,['status'=>'COMPANION_MONTH_MISSING','next_month'=>$missing[0]]);
        return ['status'=>'AVAILABLE_ANCHOR_MONTHS_PAIRED_NOT_CALENDAR_VERIFIED']+$base;
    }
}
