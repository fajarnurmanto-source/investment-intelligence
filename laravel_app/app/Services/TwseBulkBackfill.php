<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class TwseBulkBackfill
{
 private function owner(int $owner): void {if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_TWSE_OWNER');}
 public function seed(int $owner,string $from,string $to,int $limit=10,?array $selected=null): array {
  $this->owner($owner);
  foreach([$from,$to] as $m)if(!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$m)||$m<'2010-01'||$m>=now('Asia/Taipei')->format('Y-m'))throw new \InvalidArgumentException('II_BULK_RANGE');
  if($from>$to||$limit<1||$limit>2000)throw new \InvalidArgumentException('II_BULK_RANGE');
  $snapshot=app(GlobalResearchWarehouse::class)->latestTaiwan($owner);
  $codes=[];foreach($snapshot['rows'] as $r)if(preg_match('/^([0-9]{4})@XTAI$/D',$r['identity'],$m))$codes[]=$m[1];
  $watch=app(GlobalResearchWarehouse::class)->watchlist($owner);
  usort($codes,fn($a,$b)=>(int)in_array($b.'@XTAI',$watch,true)<=>(int)in_array($a.'@XTAI',$watch,true) ?: strcmp($a,$b));
  if($selected!==null){
   if(!array_is_list($selected)||count($selected)<1||count($selected)>50||count(array_unique($selected))!==count($selected))throw new \InvalidArgumentException('II_BULK_SELECTED_CODES');
   foreach($selected as $code)if(!is_string($code)||!preg_match('/^[0-9]{4}$/D',$code)||!in_array($code,$codes,true))throw new \InvalidArgumentException('II_BULK_SELECTED_CODES');
   $codes=$selected;
  }else $codes=array_slice($codes,0,$limit);
  $inserted=0;$batch=[];
  for($m=new \DateTimeImmutable($to.'-01');$m->format('Y-m')>=$from;$m=$m->modify('-1 month')){
   foreach($codes as $code){
    $batch[]=['user_id'=>$owner,'code'=>$code,'month'=>$m->format('Y-m'),'status'=>'QUEUED','updated_at'=>now('UTC')];
    if(count($batch)>=100){$inserted+=DB::table('ii_twse_bulk_jobs')->insertOrIgnore($batch);$batch=[];}
   }
  }
  if($batch)$inserted+=DB::table('ii_twse_bulk_jobs')->insertOrIgnore($batch);
  return ['status'=>'SEEDED','instruments'=>count($codes),'inserted'=>$inserted,'requests'=>0];
 }
 public function enable(int $owner,bool $enabled):void {
  $this->owner($owner);DB::table('ii_twse_bulk_settings')->updateOrInsert(['user_id'=>$owner],['enabled'=>$enabled,'updated_at'=>now('UTC')]);
 }
 public function status(int $owner):array{
  $this->owner($owner);return DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->selectRaw('status, count(*) as count')->groupBy('status')->pluck('count','status')->all();
 }
 /** Bounded priority for an already opted-in research plan. No changes to
  * completed jobs, existing receipt rights, retry leases or provider limits. */
 private function researchScope(int $owner):?array {
  $p=DB::table('ii_twse_research_plans')->where(['user_id'=>$owner,'enabled'=>true])->first();
  if(!$p||$p->target===$p->proxy||!preg_match('/^([0-9]{4})@XTAI$/D',$p->target,$a)||!preg_match('/^([0-9]{4})@XTAI$/D',$p->proxy,$b))return null;
  $to=now('Asia/Taipei')->startOfMonth()->subMonth()->format('Y-m');
  $from=now('Asia/Taipei')->startOfMonth()->subMonths(4)->format('Y-m');
  $codes=[$a[1],$b[1]];
  $existing=DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->whereIn('code',$codes)->whereBetween('month',[$from,$to])->count();
  if($existing<8){
   try{$this->seed($owner,$from,$to,2,$codes);}
   catch(\InvalidArgumentException $e){
    if($e->getMessage()!=='II_BULK_SELECTED_CODES')throw $e;
    // Current discovery no longer establishes both codes; do not add jobs.
    return null;
   }
  }
  $releaseMonths=null;
  if($a[1]==='2330'){
   $scope=EconomicEventImpact::revenueCalendarScope();
   if($scope['identity']===$p->target&&now('UTC')->toDateString()>=$scope['reviewed_on']){
    $start=$scope['from'];$end=min($scope['to'],$to);
    if($start<=$end){
     $count=DB::table('ii_twse_bulk_jobs')->where(['user_id'=>$owner,'code'=>$a[1]])->whereBetween('month',[$start,$end])->count();
     $need=(new \DateTimeImmutable($start.'-01'))->diff(new \DateTimeImmutable($end.'-01'));
     if($count<$need->y*12+$need->m+1){
      try{$this->seed($owner,$start,$end,1,[$a[1]]);}
      catch(\InvalidArgumentException $e){
       if($e->getMessage()!=='II_BULK_SELECTED_CODES')throw $e;
       return null;
      }
     }
     $releaseMonths=[$start,$end];
    }
   }
  }
  return ['codes'=>$codes,'from'=>$from,'to'=>$to,'release_months'=>$releaseMonths];
 }
 public function tick(int $owner):array {
  $this->owner($owner);
  return Cache::lock('ii-twse-bulk-'.$owner,180)->block(2,function()use($owner){
   if(!DB::table('ii_twse_bulk_settings')->where('user_id',$owner)->value('enabled'))return ['status'=>'DISABLED','requests'=>0];
   $priority=$this->researchScope($owner);
   // Preserve the existing recent research pair and release-calendar
   // priorities. Only plan older history once those due jobs are served.
   $depthActive=$priority!==null&&$priority['codes'][0]===FinMindHistoryFallback::DEPTH_CODE&&
    FinMindHistoryFallback::depthEnabled($owner)&&FinMindHistoryFallback::depthScope('2330','2009-12');
   $depthPriority=[];$companionMonths=[];$reductionMonths=[];
   if($depthActive){
    $recent=DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->whereIn('status',['QUEUED','RETRY','RUNNING','WAIT'])
      ->where(fn($q)=>$q->whereNull('next_attempt_at')->orWhere('next_attempt_at','<=',now('UTC')))
      ->where(function($q)use($priority){
       $q->where(fn($x)=>$x->whereIn('code',$priority['codes'])->whereBetween('month',[$priority['from'],$priority['to']]));
       if($priority['release_months']!==null)$q->orWhere(fn($x)=>$x->where('code','2330')->whereBetween('month',$priority['release_months']));
      })->exists();
    if(!$recent){
     $plan=app(HistoricalDepthPlanner::class)->taiwanArchivePlan($owner);
     $depthPriority=$plan['priority_months']??[];
     if($plan['status']==='MISSING_INTERVALS'&&!FinMindDatedRecovery::providerStop()){
      foreach($plan['next_months'] as $month)DB::table('ii_twse_bulk_jobs')->insertOrIgnore([
       'user_id'=>$owner,'code'=>FinMindHistoryFallback::DEPTH_CODE,'month'=>$month,'status'=>'QUEUED','updated_at'=>now('UTC')]);
     }
     // On integrity/terminal hold, pause the entire earlier-history slice.
     if(in_array($plan['status'],['HOLD_ARCHIVE_REVIEW','HOLD_CURRENT_IDENTITY','DISABLED'],true))$depthActive=false;
     if($depthActive&&!FinMindDatedRecovery::providerStop()){
      $companion=app(TaiwanCompanionBackfill::class)->plan($owner);
      if($companion['status']==='COMPANION_MONTH_MISSING'){
       DB::table('ii_twse_bulk_jobs')->insertOrIgnore(['user_id'=>$owner,'code'=>TaiwanCompanionBackfill::CODE,'month'=>$companion['next_month'],'status'=>'QUEUED','updated_at'=>now('UTC')]);
       $companion=app(TaiwanCompanionBackfill::class)->plan($owner);
      }
      $companionMonths=$companion['eligible_pending_months'];
      // After currently available companion pairs, acquire the two
      // accepted UMC event months using one outstanding job at a time.
      if(!$companionMonths&&$companion['status']==='AVAILABLE_ANCHOR_MONTHS_PAIRED_NOT_CALENDAR_VERIFIED'){
       $event=app(UmcCapitalReductionBackfill::class)->plan($owner);
       if($event['status']==='EVENT_MONTH_MISSING'){
        DB::table('ii_twse_bulk_jobs')->insertOrIgnore(['user_id'=>$owner,'code'=>UmcCapitalReductionBackfill::CODE,'month'=>$event['next_month'],'status'=>'QUEUED','updated_at'=>now('UTC')]);
        $event=app(UmcCapitalReductionBackfill::class)->plan($owner);
       }
       $reductionMonths=$event['eligible_pending_months'];
      }
     }
    }
   }
   if($depthActive&&FinMindDatedRecovery::providerStop()){$depthActive=false;$companionMonths=[];$reductionMonths=[];}
   $jobs=DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->whereIn('status',['QUEUED','RETRY','RUNNING','WAIT'])->where(fn($q)=>$q->whereNull('next_attempt_at')->orWhere('next_attempt_at','<=',now('UTC')));
   $jobs->where(function($q)use($depthActive,$companionMonths,$reductionMonths){
    $q->where('month','>=','2010-01');
    if($depthActive)$q->orWhere(fn($x)=>$x->where('code',FinMindHistoryFallback::DEPTH_CODE)->whereBetween('month',[FinMindHistoryFallback::DEPTH_FROM,FinMindHistoryFallback::DEPTH_TO]));
    if($companionMonths)$q->orWhere(fn($x)=>$x->where('code',TaiwanCompanionBackfill::CODE)->whereIn('month',$companionMonths));
    if($reductionMonths)$q->orWhere(fn($x)=>$x->where('code',UmcCapitalReductionBackfill::CODE)->whereIn('month',$reductionMonths));
   });
   if($priority!==null)$jobs->orderByRaw('CASE WHEN code IN (?, ?) AND month BETWEEN ? AND ? THEN 0 ELSE 1 END',[$priority['codes'][0],$priority['codes'][1],$priority['from'],$priority['to']]);
   if($priority!==null&&$priority['release_months']!==null)$jobs->orderByRaw('CASE WHEN code = ? AND month BETWEEN ? AND ? THEN 0 ELSE 1 END',['2330',...$priority['release_months']]);
   if($companionMonths||$reductionMonths)$jobs->orderByRaw("CASE WHEN code = '2303' AND month < '2010-01' THEN 0 ELSE 1 END");
   if($depthActive){
    $jobs->orderByRaw("CASE WHEN code = '2330' AND month < '2010-01' THEN 0 ELSE 1 END");
    if($depthPriority){
     $cases=[];foreach($depthPriority as $i=>$month)$cases[]='WHEN ? THEN '.(int)$i;
     $jobs->orderByRaw("CASE WHEN code = '2330' AND month < '2010-01' THEN CASE month ".implode(' ',$cases)." ELSE 6 END ELSE 6 END",$depthPriority);
    }
   }
   $j=$jobs->orderByDesc('month')->orderBy('id')->first();
   if(!$j)return ['status'=>'IDLE','requests'=>0];
   $t=DB::table('ii_twse_bulk_jobs')->where('id',$j->id);
   $t->update(['status'=>'RUNNING','attempts'=>$j->attempts+1,'next_attempt_at'=>now('UTC')->addMinutes(5),'updated_at'=>now('UTC')]);
   $early=$j->month<'2010-01';
   if($early){
    // Do not route pre-2010 jobs through the official post-2010 adapter.
    try{$r=app(FinMindHistoryFallback::class)->run($owner,$j->code,$j->month);}
    catch(\InvalidArgumentException|\RuntimeException $e){$r=['status'=>'REVIEW_REQUIRED','requests'=>0,'reason'=>'II_FINMIND_DEPTH_SCOPE_OR_INTEGRITY'];}
   }else $r=app(TwseMonthlyHistorySource::class)->run($owner,$j->code,$j->month);
   $requests=$r['requests'];$status=$r['status'];$reason=$r['reason']??$status;
   if($early){
    $status=match($status){
      'STORED','ALREADY_STORED'=>'ALTERNATIVE_STORED',
      'WAIT','WAIT_QUOTA','ACCESS_DENIED','BLOCKED_COST'=>'WAIT',
      'REVIEW_REQUIRED','UNVERIFIED_IDENTITY'=>'NEEDS_REVIEW',
      default=>'RETRY'};
   }elseif(in_array($status,['STORED','ALREADY_STORED'],true))$status='OFFICIAL_STORED';
   elseif(in_array($status,['BLOCKED_COST','WAIT_QUOTA','WAIT_ACCESS'],true)||($status==='RETRY'&&in_array($reason,['II_CONNECTION_FAILED','II_TWSE_MONTH_HTTP'],true))){
    $f=app(FinMindHistoryFallback::class)->run($owner,$j->code,$j->month);
    $requests+=$f['requests'];
    $status=in_array($f['status'],['STORED','ALREADY_STORED'],true)?'ALTERNATIVE_STORED':'RETRY';
    $reason=$f['status'];
   }elseif($status==='REVIEW_REQUIRED')$status='NEEDS_REVIEW';
   elseif($status==='WAIT')$status='WAIT';
   else $status='RETRY';
   // A deferral or local cache hit is not an exhausted network attempt.
   // Retain the provisional increment only for actual requests (or an
   // interrupted RUNNING lease, whose result is not known).
   $attempts=$j->attempts+(int)($requests>0);
   if($status==='RETRY'&&$attempts>=8)$status='NEEDS_REVIEW';
   $next=in_array($status,['OFFICIAL_STORED','ALTERNATIVE_STORED','NEEDS_REVIEW'],true)?null:now('UTC')->addMinutes($status==='WAIT'?2:1440)->toDateTimeString();
   if($early&&$status==='WAIT'&&in_array($reason,['BLOCKED_COST','ACCESS_DENIED','WAIT_QUOTA'],true))$next=now('UTC')->addDay()->toDateTimeString();
   if($status==='WAIT'&&isset($r['next_attempt_at']))$next=max($next,(string)$r['next_attempt_at']);
   $t->update(['status'=>$status,'attempts'=>$attempts,'last_reason'=>$reason,'next_attempt_at'=>$next,'updated_at'=>now('UTC')]);
   return ['status'=>$status,'code'=>$j->code,'month'=>$j->month,'requests'=>$requests,'trading_authorized'=>false];
  });
 }
}
