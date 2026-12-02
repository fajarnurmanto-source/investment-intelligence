<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

final class TaiwanLocalHistory
{
 public function read(int $owner,string $code,bool $includeProvenance=false,bool $allowPartial=false):array {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code))throw new \InvalidArgumentException('II_TAIWAN_HISTORY_SCOPE');
  $rows=[];$conflicts=[];$verified=[];$providerRows=['TWSE'=>[],'FINMIND'=>[]];$errors=[];
  // A provider is all-or-nothing: never expose a partly verified provider series.
  $recordError=function(string $provider,\Throwable $e)use(&$errors,$allowPartial){
   if(!$allowPartial)throw $e;
   $errors[$provider]=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TAIWAN_PROVIDER_UNAVAILABLE';
   \Illuminate\Support\Facades\Log::warning('II_TAIWAN_PROVIDER_REVIEW',['provider'=>$provider,'reason'=>$errors[$provider],'exception_class'=>get_class($e)]);
  };
  try{
  foreach(DB::table('ii_twse_history')->where('user_id',$owner)->where('identity',$code.'@XTAI')->orderBy('date')->cursor() as $p){
   $key=$p->archive_kind.':'.$p->archive_id;
   if(!isset($verified[$key])){
    if($p->archive_kind==='MONTHLY'){
     $a=DB::table('ii_twse_monthly_receipts')->where('user_id',$owner)->where('id',$p->archive_id)->where('code',$code)->where('status','STORED')->first();
     $raw=$a?base64_decode($a->raw_base64,true):false;
     if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw)))throw new \RuntimeException('II_TAIWAN_MONTH_INTEGRITY');
     $review=app(TwseMonthlyHistorySource::class)->normalize($raw,$code,$a->month);
     if(count($review['rows'])!==(int)$a->observations)throw new \RuntimeException('II_TAIWAN_MONTH_COUNT');
     $verified[$key]=['sha'=>$a->source_sha256,'rows'=>array_column($review['rows'],null,'date')];
    }elseif($p->archive_kind==='DAILY'){
     $a=DB::table('ii_global_price_archives')->where('user_id',$owner)->where('id',$p->archive_id)->where('source','TWSE_DAILY_OPEN_DATA')->first();
     if(!$a||!hash_equals($a->payload_sha256,hash('sha256',$a->payload)))throw new \RuntimeException('II_TAIWAN_DAILY_INTEGRITY');
     $raw=json_decode($a->payload,true,32,JSON_THROW_ON_ERROR)['raw'];
     $r=app(TwseDailySource::class)->normalize($raw);
     if(!hash_equals($a->source_sha256,$r['source_sha256'])||count($r['rows'])!==(int)$a->observations||$r['date']!==$a->last_date)throw new \RuntimeException('II_TAIWAN_DAILY_COUNT');
     $verified[$key]=['sha'=>$a->source_sha256,'rows'=>array_column(array_filter($r['rows'],fn($v)=>$v['identity']===$code.'@XTAI'),null,'date')];
    }else throw new \RuntimeException('II_TAIWAN_ARCHIVE_KIND');
   }
   $v=$verified[$key];$r=$v['rows'][$p->date]??null;
   if(!$r||!hash_equals($v['sha'],$p->source_sha256))throw new \RuntimeException('II_TAIWAN_PRICE_PROVENANCE');
   foreach(['open','high','low','close','volume'] as $f)if((float)$p->$f!==(float)$r[$f])throw new \RuntimeException('II_TAIWAN_PRICE_PARITY');
   $rows[$p->date]=array_intersect_key($r,array_flip(['date','open','high','low','close','volume']))+['provider'=>'TWSE']+($includeProvenance?['source_sha256'=>$v['sha']]:[]);
   $providerRows['TWSE'][$p->date]=$rows[$p->date];
  }
  }catch(\Throwable $e){$recordError('TWSE',$e);$rows=[];$providerRows['TWSE']=[];}
  unset($verified);
  $fallback=app(FinMindHistoryFallback::class);
  $months=0;$officialRows=$rows;
  try{
  foreach(DB::table('ii_finmind_history_receipts')->where('user_id',$owner)->where('code',$code)->where('status','STORED')->orderBy('month')->cursor() as $a){
   $raw=base64_decode($a->raw_base64,true);
   if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw))||$a->rights_reference!==FinMindHistoryFallback::RIGHTS)throw new \RuntimeException('II_FINMIND_READ_INTEGRITY');
   $alt=$fallback->normalize($raw,$code,$a->month);
   if(count($alt)!==(int)$a->observations)throw new \RuntimeException('II_FINMIND_READ_COUNT');
   $months++;
   foreach($alt as $r){
    $providerRows['FINMIND'][$r['date']]=$r+['provider'=>'FINMIND']+($includeProvenance?['source_sha256'=>$a->source_sha256]:[]);
    if(isset($rows[$r['date']])){
     foreach(['open','high','low','close','volume'] as $f)if((float)$rows[$r['date']][$f] !== (float)$r[$f]){$conflicts[]=$r['date'];break;}
    }else $rows[$r['date']]=$r+['provider'=>'FINMIND']+($includeProvenance?['source_sha256'=>$a->source_sha256]:[]);
   }
  }
  }catch(\Throwable $e){$recordError('FINMIND',$e);$rows=$officialRows;$providerRows['FINMIND']=[];$months=0;$conflicts=[];}
  foreach($providerRows as &$series){ksort($series);$series=array_values($series);}unset($series);
  ksort($rows);$rows=array_values($rows);
  $official=count(array_filter($rows,fn($r)=>$r['provider']==='TWSE'));
  $last=$rows?end($rows):null;
  $close=array_column($rows,'close');$n=count($close);
  // No technical indicator on mixed provider, unverified calendar or short series.
  $sma=$n>=20 && !$conflicts && !$errors && $official===$n?array_sum(array_slice($close,-20))/20:null;
  return ['identity'=>$code.'@XTAI','rows'=>$rows,'provider_series'=>$providerRows,'official'=>$official,'alternative'=>$n-$official,'alternative_months'=>$months,'conflicts'=>$conflicts,'last'=>$last,'sma20'=>$sma,'requests'=>0,'calendar_verified'=>false,'provider_errors'=>$errors,'partial'=>!empty($errors),'trading_authorized'=>false];
 }
}
