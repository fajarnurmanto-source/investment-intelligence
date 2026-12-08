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
   // Same bounded original and exact locator requirements as source-specific reads.
   if(!is_string($a->raw_base64)||strlen($a->raw_base64)>1398104||
      $a->source_url!==FinMindHistoryFallback::monthlyUrl($code,$a->month))throw new \RuntimeException('II_FINMIND_READ_INTEGRITY');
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

 /** Reconstruct cutoff views from original receipts, never from the mutable
  * derived TWSE price table. Monthly and daily sources remain separate. */
 public function at(int $owner,string $code,string $from,string $to,string $asOf):array {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||!UnifiedHistoricalMarketData::date($asOf)||$from>$to||$to>=$asOf)throw new \InvalidArgumentException('II_TAIWAN_HISTORY_SCOPE');
  $out=[];$errors=[];$cutoff=$asOf.' 00:00:00';
  $attempt=function(string $provider,callable $read)use(&$out,&$errors){
   try{$out[$provider]=$read();}
   catch(\Throwable $e){$errors[$provider]=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TAIWAN_PROVIDER_UNAVAILABLE';\Illuminate\Support\Facades\Log::warning('II_TAIWAN_CUTOFF_REVIEW',['provider'=>$provider,'reason'=>$errors[$provider]]);}
  };
  foreach(['TWSE_MONTHLY'=>'ii_twse_monthly_receipts','FINMIND'=>'ii_finmind_history_receipts'] as $provider=>$table){
   $attempt($provider,function()use($owner,$code,$from,$to,$cutoff,$provider,$table){
    return $this->monthlyRange($owner,$code,$from,$to,$cutoff,$provider,$table,false);
   });
  }
  $attempt('TWSE_DAILY',function()use($owner,$code,$from,$to,$asOf){
   $rows=[];$observed=null;
   $dates=DB::table('ii_global_price_archives')->where(['user_id'=>$owner,'source'=>'TWSE_DAILY_OPEN_DATA','identity'=>'MARKET@XTAI'])->whereBetween('last_date',[$from,$to])->distinct()->orderBy('last_date')->pluck('last_date');
   foreach($dates as $date){
    $obs=app(TemporalEvidence::class)->latest($owner,'MARKET','TWSE_DAILY_OPEN_DATA',$date,$asOf);
    if(!$obs)continue;
    $a=DB::table('ii_global_price_archives')->where(['user_id'=>$owner,'source'=>'TWSE_DAILY_OPEN_DATA','identity'=>'MARKET@XTAI','last_date'=>$date,'source_sha256'=>$obs['content_sha256']])->first();
    if(!$a||$a->rights_reference!==TwseDailySource::RIGHTS||!hash_equals($a->payload_sha256,hash('sha256',$a->payload)))throw new \RuntimeException('II_TAIWAN_DAILY_INTEGRITY');
    $r=app(TwseDailySource::class)->normalize(json_decode($a->payload,true,32,JSON_THROW_ON_ERROR)['raw']);
    if(!hash_equals($a->source_sha256,$r['source_sha256'])||$r['date']!==$date||count($r['rows'])!==(int)$a->observations)throw new \RuntimeException('II_TAIWAN_DAILY_COUNT');
    foreach($r['rows'] as $v)if($v['identity']===$code.'@XTAI'){
     $rows[]=$v+['source_sha256'=>$a->source_sha256,'locally_observed_at'=>$obs['observed_at']];$observed=max($observed??'',$obs['observed_at']);break;
    }
   }
   return ['rows'=>$rows,'locally_observed_at'=>$observed];
  });
  return ['provider_series'=>$out,'provider_errors'=>$errors,'partial'=>!empty($errors),'publication_vintage_verified'=>false,'requests'=>0,'predictive_admitted'=>false];
 }

 /** Current retrospective archive, separate from date-exclusive PIT views.
  * Use the actual observation timestamp, never a fabricated next-day cutoff. */
 public function currentMonthly(int $owner,string $code,string $from,string $to):array{
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||$to>=now('UTC')->toDateString())throw new \InvalidArgumentException('II_TAIWAN_CURRENT_SCOPE');
  $observed=now('UTC')->toDateTimeString();
  return $this->monthlyRange($owner,$code,$from,$to,$observed,'TWSE_MONTHLY','ii_twse_monthly_receipts',true)+['evaluated_at'=>$observed,'requests'=>0];
 }
 /** Current source-specific retrospective read, not a PIT reconstruction. */
 public function currentFinMind(int $owner,string $code,string $from,string $to):array{
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||$to>=now('UTC')->toDateString()||$from<'1999-01-01')throw new \InvalidArgumentException('II_TAIWAN_CURRENT_SCOPE');
  $observed=now('UTC')->toDateTimeString();
  return $this->monthlyRange($owner,$code,$from,$to,$observed,'FINMIND','ii_finmind_history_receipts',true)+['evaluated_at'=>$observed,'requests'=>0];
 }
 private function monthlyRange(int $owner,string $code,string $from,string $to,string $cutoff,string $provider,string $table,bool $inclusive):array{
    $rows=[];$observed=null;
    foreach(DB::table($table)->where(['user_id'=>$owner,'code'=>$code,'status'=>'STORED'])->whereBetween('month',[substr($from,0,7),substr($to,0,7)])->where('updated_at',$inclusive?'<=':'<',$cutoff)->orderBy('month')->cursor() as $a){
     $tw=$provider==='TWSE_MONTHLY';
     $expected=$tw?TwseMonthlyHistorySource::URL.'?date='.str_replace('-','',$a->month).'01&stockNo='.$code.'&response=json':FinMindHistoryFallback::URL.'?dataset=TaiwanStockPrice&data_id='.$code.'&start_date='.$a->month.'-01&end_date='.(new \DateTimeImmutable($a->month.'-01'))->format('Y-m-t');
     if(!is_string($a->raw_base64)||strlen($a->raw_base64)>1398104||$a->rights_reference!==($tw?TwseMonthlyHistorySource::RIGHTS:FinMindHistoryFallback::RIGHTS)||$a->source_url!==$expected)throw new \RuntimeException('II_TAIWAN_CUTOFF_INTEGRITY');
     $raw=base64_decode($a->raw_base64,true);
     if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw)))throw new \RuntimeException('II_TAIWAN_CUTOFF_INTEGRITY');
     $v=$tw?app(TwseMonthlyHistorySource::class)->normalize($raw,$code,$a->month)['rows']:app(FinMindHistoryFallback::class)->normalize($raw,$code,$a->month);
     if(count($v)!==(int)$a->observations)throw new \RuntimeException('II_TAIWAN_CUTOFF_COUNT');
     foreach($v as $r)if($r['date']>=$from&&$r['date']<=$to){$rows[$r['date']]=$r+['source_sha256'=>$a->source_sha256,'locally_observed_at'=>$a->updated_at];$observed=max($observed??'',$a->updated_at);}
    }
    ksort($rows);return ['rows'=>array_values($rows),'locally_observed_at'=>$observed];
 }

 /** Diagnose a single observed-index date without acquisition or changing cutoff. */
 public function diagnoseDailyDate(int $owner,string $code,string $date,string $asOf):array {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!UnifiedHistoricalMarketData::date($date)||!UnifiedHistoricalMarketData::date($asOf)||$date>=$asOf||$asOf>now('UTC')->toDateString())throw new \InvalidArgumentException('II_TAIWAN_DAILY_DIAGNOSIS_SCOPE');
  $scope=['user_id'=>$owner,'source'=>'TWSE_DAILY_OPEN_DATA','identity'=>'MARKET@XTAI','last_date'=>$date];
  $base=['date'=>$date,'status'=>'REVIEW_REQUIRED','source_sha256'=>null,'observed_at'=>null,'requests'=>0];
  try{
   $obs=app(TemporalEvidence::class)->latest($owner,'MARKET','TWSE_DAILY_OPEN_DATA',$date,$asOf);
   if(!$obs){
    $latest=app(TemporalEvidence::class)->latest($owner,'MARKET','TWSE_DAILY_OPEN_DATA',$date);
    if($latest)return array_replace($base,['status'=>'OBSERVED_AFTER_CUTOFF','observed_at'=>$latest['observed_at']]);
    // An existing archive without temporal lineage is not an absent archive.
    if(DB::table('ii_global_price_archives')->where($scope)->exists())return $base;
    return array_replace($base,['status'=>'NO_LOCAL_DAILY_ARCHIVE']);
   }
   $a=DB::table('ii_global_price_archives')->where($scope+['source_sha256'=>$obs['content_sha256']])->first();
   if(!$a||$a->rights_reference!==TwseDailySource::RIGHTS||!hash_equals($a->payload_sha256,hash('sha256',$a->payload)))throw new \RuntimeException('II_TAIWAN_DAILY_INTEGRITY');
   $raw=json_decode($a->payload,true,32,JSON_THROW_ON_ERROR)['raw'];
   $r=app(TwseDailySource::class)->normalize($raw);
   if(!hash_equals($a->source_sha256,$r['source_sha256'])||$r['date']!==$date||count($r['rows'])!==(int)$a->observations)throw new \RuntimeException('II_TAIWAN_DAILY_COUNT');
   $sourceRows=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
   $present=in_array($code,array_column($sourceRows,'Code'),true);
   $valid=in_array($code.'@XTAI',array_column($r['rows'],'identity'),true);
   return array_replace($base,['status'=>$valid?'VALID_ROW_AVAILABLE':($present?'ROW_EXCLUDED_BY_VALIDATION':'ISSUER_NOT_IN_DAILY_SOURCE'),'source_sha256'=>$a->source_sha256,'observed_at'=>$obs['observed_at']]);
  }catch(\Throwable){return $base;}
 }
}
