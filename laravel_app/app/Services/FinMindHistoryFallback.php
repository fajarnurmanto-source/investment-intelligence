<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Psr7\Request;

final class FinMindHistoryFallback
{
 public const URL='https://api.finmindtrade.com/api/v4/data';
 public const RIGHTS='FinMind free non-commercial individual research; processed from TWSE/TPEx; https://finmind.github.io/en/Disclaimer/ ; no redistribution';
 // Exact, isolated pilot only. Never expand the production range from a
 // provider's advertised start date or the current issuer snapshot alone.
 public static function pre2010Pilot(string $code,string $month):bool {
  return $code==='2330'&&$month==='2009-12'&&app()->environment('testing')&&
   getenv('GITHUB_ACTIONS')==='true'&&getenv('II_PROBE_FINMIND_PRE2010')==='true';
 }
 public function normalize(string $raw,string $code,string $month): array {
  if(strlen($raw)>1048576) throw new \RuntimeException('II_FINMIND_SIZE');
  $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
  if(($j['status']??null)!==200||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>31) throw new \RuntimeException('II_FINMIND_SCHEMA');
  $out=[];$seen=[];
  foreach($j['data'] as $r){
   $d=$r['date']??null;
   if(($r['stock_id']??null)!==$code||!is_string($d)||!preg_match('/^([0-9]{4})-([0-9]{2})-([0-9]{2})$/D',$d,$m)||substr($d,0,7)!==$month||!checkdate((int)$m[2],(int)$m[3],(int)$m[1])||isset($seen[$d])) throw new \RuntimeException('II_FINMIND_IDENTITY_DATE');
   $seen[$d]=true;$v=[];
   foreach(['open'=>'open','max'=>'high','min'=>'low','close'=>'close','Trading_Volume'=>'volume'] as $k=>$dest){
    $n=$r[$k]??null;
    if(!is_numeric($n)||!is_finite((float)$n)||(float)$n<0||(float)$n>1e15) throw new \RuntimeException('II_FINMIND_NUMBER');
    $v[$dest]=(float)$n;
   }
   if(min($v['open'],$v['high'],$v['low'],$v['close'])<=0||$v['high']<max($v['open'],$v['low'],$v['close'])||$v['low']>min($v['open'],$v['close'])||floor($v['volume'])!==$v['volume']) continue;
   $out[]=['date'=>$d]+$v;
  }
  if(!$out) throw new \RuntimeException('II_FINMIND_EMPTY');
  return $out;
 }
 public function run(int $owner,string $code,string $month): array {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||($month<'2010-01'&&!self::pre2010Pilot($code,$month))||$month>=now('Asia/Taipei')->format('Y-m')) throw new \InvalidArgumentException('II_FINMIND_SCOPE');
  // Require TWSE membership evidenced by the official local snapshot. Never infer exchange from code alone.
  $snapshot=app(GlobalResearchWarehouse::class)->latestTaiwan($owner);
  if(!in_array($code.'@XTAI',array_column($snapshot['rows'],'identity'),true)) return ['status'=>'UNVERIFIED_IDENTITY','requests'=>0];
  return Cache::lock('ii-finmind-history-global',90)->block(2,function()use($owner,$code,$month){
   $key=['user_id'=>$owner,'code'=>$code,'month'=>$month];$t=DB::table('ii_finmind_history_receipts');
   $old=(clone $t)->where($key)->first();
   if($old&&$old->status==='STORED'){
    $raw=base64_decode($old->raw_base64,true);
    if($raw===false||!hash_equals($old->source_sha256,hash('sha256',$raw))||count($this->normalize($raw,$code,$month))!==(int)$old->observations) throw new \RuntimeException('II_FINMIND_INTEGRITY');
    return ['status'=>'ALREADY_STORED','requests'=>0,'observations'=>(int)$old->observations];
   }
   $sharedStop=FinMindDatedRecovery::providerStop();
   if($sharedStop)return ['status'=>$sharedStop==='BLOCKED_COST'?'BLOCKED_COST':'WAIT','requests'=>0];
   if((clone $t)->where('next_attempt_at','>',now('UTC'))->where(fn($q)=>$q->whereIn('status',['PENDING','STORED','WAIT_QUOTA'])->orWhere(fn($s)=>$s->where($key)))->exists()) return ['status'=>'WAIT','requests'=>0];
   $end=(new \DateTimeImmutable($month.'-01'))->format('Y-m-t');
   $url=self::URL.'?dataset=TaiwanStockPrice&data_id='.$code.'&start_date='.$month.'-01&end_date='.$end;
   app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));
   (clone $t)->updateOrInsert($key,['status'=>'PENDING','next_attempt_at'=>now('UTC')->addMinute(),'updated_at'=>now('UTC')]);
   try{
    $response=Http::connectTimeout(5)->timeout(20)->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]))->get($url);
    $stream=$response->toPsrResponse()->getBody();
    try{
     if(in_array($response->status(),[402,403],true)) throw new \RuntimeException('II_FINMIND_COST');
     if($response->status()===429) throw new \RuntimeException('II_FINMIND_QUOTA');
     if($response->status()!==200) throw new \RuntimeException('II_FINMIND_HTTP');
     $raw='';while(!$stream->eof()){ $chunk=$stream->read(65536);if($chunk===''&&!$stream->eof())throw new \RuntimeException('II_FINMIND_READ');$raw.=$chunk;if(strlen($raw)>1048576)throw new \RuntimeException('II_FINMIND_SIZE'); }
    }finally{$stream->close();}
    $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
    if(in_array($j['status']??null,[402,403,400],true)) throw new \RuntimeException('II_FINMIND_COST');
    if(($j['status']??null)===429)throw new \RuntimeException('II_FINMIND_QUOTA');
    $rows=$this->normalize($raw,$code,$month);
    // Separate archive: never promote alternative prices into the official TWSE table.
    (clone $t)->where($key)->update(['status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),'source_url'=>$url,'rights_reference'=>self::RIGHTS,'observations'=>count($rows),'updated_at'=>now('UTC')]);
    return ['status'=>'STORED','requests'=>1,'observations'=>count($rows),'provider'=>'FINMIND','official'=>false,'trading_authorized'=>false];
   }catch(\Throwable $e){
    $status=match($e->getMessage()){'II_FINMIND_COST'=>'BLOCKED_COST','II_FINMIND_QUOTA'=>'WAIT_QUOTA',default=>'RETRY'};
    (clone $t)->where($key)->update(['status'=>$status,'next_attempt_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay(),'updated_at'=>now('UTC')]);
    return ['status'=>$status,'requests'=>1];
   }
  });
 }
}
