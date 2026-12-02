<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

final class TaiwanHistoricalScreener
{
 public function screen(int $owner,string $sort='identity',string $filter='all',int $page=1):array {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!in_array($sort,['identity','rsi_desc','volatility_asc','gap_desc'],true)||!in_array($filter,['all','above_sma20','below_sma20'],true)||$page<1||$page>1000)throw new \InvalidArgumentException('II_TAIWAN_SCREEN_SCOPE');
  // Bound work by instrument page; no network. Never silently rank the entire exchange from a partial sample.
  $official=DB::table('ii_twse_history')->where('user_id',$owner)->selectRaw('identity as instrument')->distinct();
  $alternative=DB::table('ii_finmind_history_receipts')->where('user_id',$owner)->where('status','STORED')->selectRaw("code || '@XTAI' as instrument")->distinct();
  $union=$official->union($alternative);
  $q=DB::query()->fromSub($union,'instruments')->whereRaw("length(instrument) = 9 AND instrument GLOB '[0-9][0-9][0-9][0-9]@XTAI'");
  $total=(clone $q)->count();$ids=$q->orderBy('instrument')->offset(($page-1)*25)->limit(25)->pluck('instrument');
  $rows=[];$excluded=[];$unavailable=[];
  foreach($ids as $id){
   try{
    $h=app(TaiwanLocalHistory::class)->read($owner,substr($id,0,4));
    $m=app(TaiwanHistoricalMetrics::class)->calculate($h);
    if(!$m['eligible']){$excluded[]=['identity'=>$id,'reason'=>$m['reason'],'observations'=>count($h['rows'])];continue;}
    if($filter==='above_sma20'&&$m['gap_pct']<=0||$filter==='below_sma20'&&$m['gap_pct']>=0)continue;
    $rows[]=['identity'=>$id,'date'=>$h['last']['date'],'price'=>$h['last']['close'],'observations'=>count($h['rows']),'official'=>$h['official'],'alternative'=>$h['alternative']]+$m;
   }catch(\Throwable){$unavailable[]=$id;}
  }
  usort($rows,fn($a,$b)=>match($sort){'rsi_desc'=>$b['rsi14']<=>$a['rsi14'],'volatility_asc'=>$a['volatility20']<=>$b['volatility20'],'gap_desc'=>$b['gap_pct']<=>$a['gap_pct'],default=>0}?:strcmp($a['identity'],$b['identity']));
  return ['rows'=>$rows,'excluded'=>$excluded,'unavailable'=>$unavailable,'total'=>$total,'examined'=>count($ids),'page'=>$page,'pages'=>max(1,(int)ceil($total/25)),'sort'=>$sort,'filter'=>$filter,'requests'=>0,'calendar_verified'=>false,'trading_authorized'=>false];
 }
}
