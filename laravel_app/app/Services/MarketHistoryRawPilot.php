<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use GuzzleHttp\Psr7\Request;

final class MarketHistoryRawPilot
{
 public const URL='https://getmarkethistory.com/api/v1/bars/stocks/us/AAPL/1d';
 public const RIGHTS='Market History Terms effective 2026-11-29 section 5; internal research and retention; no raw redistribution; https://getmarkethistory.com/docs/terms';
 public static function normalize(string $raw):array {
  if($raw===''||strlen($raw)>1048576)throw new \InvalidArgumentException('II_MH_BYTES');
  $rows=[];$symbolId=null;$previous='';
  foreach(preg_split('/\r?\n/',trim($raw)) as $line){
   $a=json_decode($line,true,16,JSON_THROW_ON_ERROR);
   if(!is_array($a)||($a['symbol']??null)!=='AAPL'||!is_int($a['symbol_id']??null)||$a['symbol_id']<=0||($a['is_gap']??null)!==false||($a['gap_fill_method']??null)!==0)throw new \InvalidArgumentException('II_MH_IDENTITY');
   $symbolId??=$a['symbol_id'];if($symbolId!==$a['symbol_id'])throw new \InvalidArgumentException('II_MH_SYMBOL_CONFLICT');
   $stamp=$a['timestamp']??null;
   if(!is_string($stamp)||!preg_match('/^(\d{4}-\d{2}-\d{2})T00:00:00Z$/D',$stamp,$m))throw new \InvalidArgumentException('II_MH_TIMESTAMP');
   $date=$m[1];$d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
   if(!$d||$d->format('Y-m-d')!==$date||$date<=$previous||$date>=gmdate('Y-m-d')||(int)$d->format('N')>5)throw new \InvalidArgumentException('II_MH_DATE');
   $previous=$date;
   foreach(['open','high','low','close','volume'] as $key){
    if(!isset($a[$key])||!(is_int($a[$key])||is_float($a[$key]))||!is_finite((float)$a[$key])||$a[$key]<0||$a[$key]>1e15)throw new \InvalidArgumentException('II_MH_NUMBER');
   }
   if(min($a['open'],$a['high'],$a['low'],$a['close'])<=0||$a['high']<max($a['open'],$a['low'],$a['close'])||$a['low']>min($a['open'],$a['close']))throw new \InvalidArgumentException('II_MH_OHLC');
   $rows[]=['date'=>$date,'open'=>$a['open'],'high'=>$a['high'],'low'=>$a['low'],'close'=>$a['close'],'volume'=>$a['volume']];
   if(count($rows)>100)throw new \InvalidArgumentException('II_MH_PREVIEW_LIMIT');
  }
  if(!$rows)throw new \InvalidArgumentException('II_MH_EMPTY');
  return ['rows'=>$rows,'symbol_id'=>$symbolId,'observations'=>count($rows),'last_date'=>$previous,'source_sha256'=>hash('sha256',$raw),'identity'=>'AAPL@XNAS','currency'=>'USD','source_price_basis'=>'unadjusted_close','identity_verified'=>false,'calendar_verified'=>false,'trading_authorized'=>false,'valuation_admitted'=>false];
 }
 private function owner(int $owner):void {if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_MH_OWNER');}
 public function read(int $owner,?string $asOf=null):?array {
  $this->owner($owner);
  $q=DB::table('ii_mh_raw_archives')->where('user_id',$owner);
  if($asOf!==null){
   if(!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_HISTORY_CUTOFF');
   $q->where('fetched_at','<',$asOf.' 00:00:00');
  }
  $a=$q->orderByDesc('fetched_at')->orderByDesc('id')->first();
  if(!$a)return null;
  if(strlen($a->raw_base64)>1398104)throw new \RuntimeException('II_MH_ARCHIVE_SIZE');
  $raw=base64_decode($a->raw_base64,true);
  if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw))||$a->source_url!==self::URL||$a->rights_reference!==self::RIGHTS)throw new \RuntimeException('II_MH_ARCHIVE_INTEGRITY');
  $r=self::normalize($raw);
  if($r['observations']!==(int)$a->observations||$r['symbol_id']!==(int)$a->symbol_id)throw new \RuntimeException('II_MH_ARCHIVE_PARITY');
  return $r+['archive_id'=>$a->id,'locally_observed_at'=>$a->fetched_at,'requests'=>0,'stored'=>true,'rights_reference'=>self::RIGHTS,'source_url'=>self::URL];
 }
 public function acquire(int $owner):array {
  $this->owner($owner);
  return Cache::lock('ii-mh-raw-pilot',120)->block(2,function()use($owner){
   $local=$this->read($owner);if($local)return $local+['status'=>'ALREADY_STORED'];
   $t=DB::table('ii_mh_raw_limits');$limit=$t->where('provider','MARKET_HISTORY')->first();
   if($limit&&$limit->status==='BLOCKED_COST')return ['status'=>'BLOCKED_COST','requests'=>0];
   if($limit&&$limit->next_attempt_at&&now('UTC')->lt(\Illuminate\Support\Carbon::parse($limit->next_attempt_at,'UTC')))return ['status'=>'WAIT','requests'=>0];
   app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',self::URL));
   $t->updateOrInsert(['provider'=>'MARKET_HISTORY'],['status'=>'PENDING','next_attempt_at'=>now('UTC')->addMinute(),'updated_at'=>now('UTC')]);
   try{
    $res=Http::connectTimeout(10)->timeout(45)->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['stream'=>true,'allow_redirects'=>false]))->get(self::URL);
    $body=$res->toPsrResponse()->getBody();
    try{
     $status=$res->status();
     if($status===402||$res->header('X-Bars-Charged')!==null&&(int)$res->header('X-Bars-Charged')>0)throw new \RuntimeException('BLOCKED_COST');
     if($status===429)throw new \RuntimeException('WAIT_QUOTA');
     if($status===403)throw new \RuntimeException('ACCESS_DENIED');
     if($status!==200||!str_contains(strtolower((string)$res->header('Content-Type')),'application/x-ndjson')||$res->header('X-Next-Cursor'))throw new \RuntimeException('RESPONSE_REJECTED');
     $raw='';while(!$body->eof()){
      $chunk=$body->read(min(65536,1048577-strlen($raw)));
      if($chunk===''&&!$body->eof())throw new \RuntimeException('RESPONSE_REJECTED');
      $raw.=$chunk;if(strlen($raw)>1048576)throw new \RuntimeException('RESPONSE_REJECTED');
     }
     $r=self::normalize($raw);
     if(!ctype_digit((string)$res->header('X-Row-Count'))||(int)$res->header('X-Row-Count')!==$r['observations'])throw new \RuntimeException('RESPONSE_REJECTED');
    }finally{$body->close();}
   }catch(\Throwable $e){
    $state=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
    DB::table('ii_mh_raw_limits')->where('provider','MARKET_HISTORY')->update(['status'=>$state,'next_attempt_at'=>$state==='BLOCKED_COST'?null:now('UTC')->addDay(),'updated_at'=>now('UTC')]);
    return ['status'=>$state,'requests'=>1,'stored'=>false,'trading_authorized'=>false];
   }
   DB::transaction(function()use($owner,$raw,$r){
    DB::table('ii_mh_raw_archives')->insertOrIgnore(['user_id'=>$owner,'source_sha256'=>$r['source_sha256'],'raw_base64'=>base64_encode($raw),'source_url'=>self::URL,'rights_reference'=>self::RIGHTS,'symbol_id'=>$r['symbol_id'],'observations'=>$r['observations'],'fetched_at'=>now('UTC')]);
    DB::table('ii_mh_raw_limits')->where('provider','MARKET_HISTORY')->update(['status'=>'STORED','updated_at'=>now('UTC')]);
   });
   return array_replace($this->read($owner),['status'=>'STORED','requests'=>1]);
  });
 }
}
