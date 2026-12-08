<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Official-source observations, NOT certified historical listing intervals or
 * complete exchange calendars. No retroactive inference, no paid endpoints. */
final class OfficialMarketReferenceArchive
{
 public const SEC_URL='https://www.sec.gov/files/company_tickers_exchange.json';
 public const TWSE_URL='https://www.twse.com.tw/rwd/zh/TAIEX/MI_5MINS_HIST';
 public const MAX_BYTES=5000000;
 private function owner(int $owner):void{
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_OWNER');
 }
 public static function spec(string $source,string $subject):string{
  if($source===SecDailyFilingIndex::SOURCE)return SecDailyFilingIndex::url($subject);
  if($source===OpenFigiPairSource::SOURCE){OpenFigiPairSource::spec($subject);return OpenFigiPairSource::URL;}
  if($source===GleifIsinIssuerSource::SOURCE)return GleifIsinIssuerSource::url($subject);
  if($source==='SEC_TICKERS'&&$subject==='ALL')return self::SEC_URL;
  if($source==='TWSE_ISSUER_PROFILES'&&$subject==='ALL')return IssuerReferenceProfiles::TWSE_URL;
  if($source===TwseIncomeEvidence::SOURCE&&$subject==='ALL')return TwseIncomeEvidence::URL;
  if($source===TwseBalanceEvidence::SOURCE&&$subject==='ALL')return TwseBalanceEvidence::URL;
  if($source===TwseMonthlyRevenueEvidence::SOURCE&&$subject==='ALL')return TwseMonthlyRevenueEvidence::URL;
  if($source===TwseDividendDistributions::SOURCE&&$subject==='ALL')return TwseDividendDistributions::URL;
  if($source===TwseIndexObservation::SOURCE&&$subject==='ALL')return TwseIndexObservation::URL;
  if($source===TwseDailyIndexCloses::SOURCE&&$subject==='ALL')return TwseDailyIndexCloses::URL;
  if($source===TwseTradingSchedule::SOURCE&&$subject==='ALL')return TwseTradingSchedule::URL;
  if($source===TwseMaterialNotices::SOURCE&&$subject==='ALL')return TwseMaterialNotices::URL;
  if(($url=CorporateLifecycleSources::url($source,$subject))!==null)return $url;
  if($source==='TWSE_INDEX_SESSIONS'&&preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$subject)&&$subject>='2010-01'&&$subject<now('Asia/Taipei')->format('Y-m'))
   return self::TWSE_URL.'?date='.str_replace('-','',$subject).'01&response=json';
  throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_SCOPE');
 }
 public static function normalize(string $source,string $subject,string $raw):array{
  self::spec($source,$subject);
  if($raw===''||strlen($raw)>self::MAX_BYTES)throw new \RuntimeException('II_OFFICIAL_REFERENCE_BYTES');
  if($source===SecDailyFilingIndex::SOURCE){
   $rows=SecDailyFilingIndex::normalize($subject,$raw);
   return ['source'=>$source,'subject'=>$subject,'rows'=>$rows,'observations'=>count($rows),'source_sha256'=>hash('sha256',$raw),'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
  }
  $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);$rows=[];
  if(!is_array($j))throw new \RuntimeException('II_OFFICIAL_REFERENCE_JSON');
  if($source===OpenFigiPairSource::SOURCE){
   $rows=OpenFigiPairSource::normalize($subject,$j);
  }elseif($source===GleifIsinIssuerSource::SOURCE){
   $rows=GleifIsinIssuerSource::normalize($subject,$j);
  }elseif($source===TwseIncomeEvidence::SOURCE){
   $rows=TwseIncomeEvidence::normalize($j);
  }elseif($source===TwseBalanceEvidence::SOURCE){
   $rows=TwseBalanceEvidence::normalize($j);
  }elseif($source===TwseDividendDistributions::SOURCE){
   $rows=TwseDividendDistributions::normalize($j);
  }elseif($source===TwseMonthlyRevenueEvidence::SOURCE){
   $rows=TwseMonthlyRevenueEvidence::normalize($j);
  }elseif($source===TwseIndexObservation::SOURCE){
   $rows=TwseIndexObservation::normalize($j);
  }elseif($source===TwseDailyIndexCloses::SOURCE){
   $rows=TwseDailyIndexCloses::normalize($j);
  }elseif($source===TwseTradingSchedule::SOURCE){
   $rows=TwseTradingSchedule::normalize($j);
  }elseif($source===TwseMaterialNotices::SOURCE){
   $rows=TwseMaterialNotices::normalize($j);
  }elseif($source==='TWSE_ISSUER_PROFILES'){
   $rows=IssuerReferenceProfiles::twse($j);
  }elseif(in_array($source,CorporateLifecycleSources::SOURCES,true)){
   $rows=CorporateLifecycleSources::normalize($source,$subject,$j);
  }elseif($source==='SEC_TICKERS'){
   if(($j['fields']??null)!==['cik','name','ticker','exchange']||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>30000)throw new \RuntimeException('II_SEC_TICKER_SCHEMA');
   $seen=[];
   foreach($j['data'] as $r){
    if(!is_array($r)||!array_is_list($r)||count($r)!==4||(!is_int($r[0])&&!is_string($r[0]))||!preg_match('/^[0-9]{1,10}$/D',(string)$r[0])||(int)$r[0]<1||!is_string($r[1])||trim($r[1])===''||strlen($r[1])>500||!is_string($r[2])||!preg_match('/^[A-Z0-9.\-]{1,32}$/Di',$r[2])||($r[3]!==null&&(!is_string($r[3])||strlen($r[3])>100)))throw new \RuntimeException('II_SEC_TICKER_ROW');
    $cik=str_pad((string)$r[0],10,'0',STR_PAD_LEFT);$ticker=strtoupper($r[2]);
    $mic=match(strtolower((string)$r[3])){'nasdaq'=>'XNAS','nyse'=>'XNYS','nyse american'=>'XASE',default=>null};
    $k=json_encode([$cik,$ticker,$r[3]],JSON_THROW_ON_ERROR);
    if(isset($seen[$k]))continue;$seen[$k]=true;
    $rows[]=['issuer_id'=>'SEC:'.$cik,'name'=>$r[1],'ticker'=>$ticker,'exchange_reported'=>$r[3],'candidate_identity'=>$mic===null?null:$ticker.'@'.$mic,'listing_status'=>'UNKNOWN','issuer_country'=>null];
   }
  }else{
   if(($j['stat']??null)!=='OK'||($j['date']??null)!==str_replace('-','',$subject).'01'||($j['fields']??null)!==['日期','開盤指數','最高指數','最低指數','收盤指數']||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>31)throw new \RuntimeException('II_TWSE_INDEX_SCHEMA');
   $previous='';
   foreach($j['data'] as $r){
    if(!is_array($r)||!array_is_list($r)||count($r)!==5||!is_string($r[0])||!preg_match('/^([0-9]{2,3})\/([0-9]{2})\/([0-9]{2})$/D',$r[0],$m))throw new \RuntimeException('II_TWSE_INDEX_ROW');
    $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
    if(!UnifiedHistoricalMarketData::date($d)||substr($d,0,7)!==$subject||$d<=$previous)throw new \RuntimeException('II_TWSE_INDEX_DATE');
    $previous=$d;$v=[];
    foreach(array_slice($r,1) as $a){
     if(!is_string($a)&&!is_int($a)&&!is_float($a))throw new \RuntimeException('II_TWSE_INDEX_VALUE');
     $n=str_replace(',','',(string)$a);
     if(!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$n)||!is_finite((float)$n)||(float)$n<=0)throw new \RuntimeException('II_TWSE_INDEX_VALUE');
     $v[]=(float)$n;
    }
    if($v[1]<max($v[0],$v[2],$v[3])||$v[2]>min($v[0],$v[3]))throw new \RuntimeException('II_TWSE_INDEX_OHLC');
    $rows[]=['date'=>$d,'open'=>$v[0],'high'=>$v[1],'low'=>$v[2],'close'=>$v[3]];
   }
  }
  if(!$rows&&!in_array($source,['TWSE_ACTION_NOTICES','TWSE_DELISTINGS','SEC_OLDER_SUBMISSIONS',TwseMaterialNotices::SOURCE,GleifIsinIssuerSource::SOURCE,OpenFigiPairSource::SOURCE],true))throw new \RuntimeException('II_OFFICIAL_REFERENCE_EMPTY');
  return ['source'=>$source,'subject'=>$subject,'rows'=>$rows,'observations'=>count($rows),'source_sha256'=>hash('sha256',$raw),'historical_identity_verified'=>false,'calendar_complete_verified'=>false,'corporate_action_coverage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
 }
 public function read(int $owner,string $source,string $subject,?string $asOf=null):?array{
  $this->owner($owner);$url=self::spec($source,$subject);
  $obs=app(TemporalEvidence::class)->latest($owner,'REFERENCE',$source,$subject,$asOf);
  if(!$obs)return null;
  $a=DB::table('ii_official_market_reference_archives')->where(['user_id'=>$owner,'source'=>$source,'subject'=>$subject,'sha256'=>$obs['content_sha256']])->first();
  if(!$a)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
  $raw=MarketHistoryCompression::decode($a->compressed_base64,self::MAX_BYTES);
  if(strlen($raw)!==(int)$a->raw_bytes||!hash_equals($a->sha256,hash('sha256',$raw))||$a->source_url!==$url||trim($a->rights_reference)==='')throw new \RuntimeException('II_OFFICIAL_REFERENCE_INTEGRITY');
  if($source==='TWSE_LISTINGS'&&$a->rights_reference!==CorporateLifecycleSources::TWSE_RIGHTS[$source])throw new \RuntimeException('II_LIFECYCLE_LINEAGE');
  if($source===OpenFigiPairSource::SOURCE&&$a->rights_reference!==OpenFigiPairSource::RIGHTS)throw new \RuntimeException('II_OPENFIGI_LINEAGE');
  if($source===GleifIsinIssuerSource::SOURCE&&$a->rights_reference!==GleifIsinIssuerSource::RIGHTS)throw new \RuntimeException('II_GLEIF_LINEAGE');
  return self::normalize($source,$subject,$raw)+['acquired_at'=>$obs['observed_at'],'content_first_acquired_at'=>$a->acquired_at,'temporal_observation_recorded'=>(bool)$obs['recorded'],'source_url'=>$url,'rights_reference'=>$a->rights_reference,'requests'=>0,'status'=>'OFFICIAL_SOURCE_OBSERVATION'];
 }
 public function acquire(int $owner,string $source,string $subject,string $rights,string $contact='',bool $refresh=false):array{
  $this->owner($owner);$url=self::spec($source,$subject);$rights=trim($rights);
  if($rights==='')$rights=ExtendedHistoryQueue::knownRights($source)??'';
  if(strlen($rights)<20||strlen($rights)>500)throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_RIGHTS');
  if($source===SecDailyFilingIndex::SOURCE&&$rights!==SecDailyFilingIndex::RIGHTS)throw new \InvalidArgumentException('II_SEC_DAILY_INDEX_RIGHTS');
  if($source===OpenFigiPairSource::SOURCE&&$rights!==OpenFigiPairSource::RIGHTS)throw new \InvalidArgumentException('II_OPENFIGI_PILOT_SCOPE');
  if($source===GleifIsinIssuerSource::SOURCE&&$rights!==GleifIsinIssuerSource::RIGHTS)throw new \InvalidArgumentException('II_GLEIF_PILOT_SCOPE');
  if($source==='TWSE_LISTINGS'&&$rights!==CorporateLifecycleSources::TWSE_RIGHTS[$source])throw new \InvalidArgumentException('II_TWSE_LIFECYCLE_RIGHTS');
  if($refresh&&isset(CorporateLifecycleSources::TWSE_RIGHTS[$source])&&$rights!==CorporateLifecycleSources::TWSE_RIGHTS[$source])throw new \InvalidArgumentException('II_TWSE_LIFECYCLE_RIGHTS');
  if($source===TwseBalanceEvidence::SOURCE&&$rights!==TwseBalanceEvidence::RIGHTS)throw new \InvalidArgumentException('II_TWSE_BALANCE_PILOT_SCOPE');
  if($source===TwseDailyIndexCloses::SOURCE&&$rights!==TwseDailyIndexCloses::RIGHTS)throw new \InvalidArgumentException('II_TWSE_INDEX_CLOSE_PILOT_SCOPE');
  if($source===TwseIndexObservation::SOURCE&&$rights!==TwseIndexObservation::RIGHTS)throw new \InvalidArgumentException('II_TWSE_INDEX_OPEN_PILOT_SCOPE');
  if($source===TwseTradingSchedule::SOURCE&&$rights!==TwseTradingSchedule::RIGHTS)throw new \InvalidArgumentException('II_TWSE_SCHEDULE_POLICY');
  if($source===TwseMaterialNotices::SOURCE&&$rights!==TwseMaterialNotices::RIGHTS)throw new \InvalidArgumentException('II_TWSE_NOTICE_PILOT_SCOPE');
  if($source===TwseDividendDistributions::SOURCE&&$rights!==TwseDividendDistributions::RIGHTS)throw new \InvalidArgumentException('II_TWSE_DIVIDEND_RIGHTS');
  if($source===TwseMonthlyRevenueEvidence::SOURCE&&$rights!==TwseMonthlyRevenueEvidence::RIGHTS)throw new \InvalidArgumentException('II_TWSE_REVENUE_PILOT_SCOPE');
  if(in_array($source,['SEC_TICKERS','SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS',SecDailyFilingIndex::SOURCE],true)&&(!filter_var($contact,FILTER_VALIDATE_EMAIL)||strlen($contact)>180||preg_match('/[\r\n]/',$contact)))throw new \InvalidArgumentException('II_SEC_CONTACT');
  if($source==='SEC_OLDER_SUBMISSIONS'){
   $parent=$this->read($owner,'SEC_SUBMISSIONS',substr($subject,0,10));
   if(!$parent||!in_array($url,array_column(array_filter($parent['rows'],fn($v)=>$v['kind']==='OLDER_FILING_INDEX_CANDIDATE'),'source_url'),true))throw new \InvalidArgumentException('II_SEC_OLDER_NOT_DISCOVERED');
  }
  return Cache::lock('ii-official-market-reference-'.$source,120)->block(2,function()use($owner,$source,$subject,$url,$rights,$contact,$refresh){
   $this->owner($owner);
   $q=DB::table('ii_official_market_reference_runs')->where('source',$source);$old=$q->first();
   if($old&&$old->status==='BLOCKED_COST')return ['status'=>'BLOCKED_COST','requests'=>0];
   $local=$this->read($owner,$source,$subject);
   if($refresh&&in_array($source,ExtendedHistoryQueue::IDENTITY_SOURCES,true)){
    $policy=DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>$source,'enabled'=>true,'rights_reference'=>$rights])->first();
    $job=DB::table('ii_extended_history_jobs')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$subject])->whereIn('status',['QUEUED','PENDING','STORED','RETRY'])->exists();
    if(!$policy||$policy->status==='BLOCKED_COST'||!$job||!$local||!$local['temporal_observation_recorded']||$local['rights_reference']!==$rights)throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_REFRESH_SCOPE');
    if($local['acquired_at']>now('UTC')->subDays(ExtendedHistoryQueue::IDENTITY_INTERVAL_DAYS)->format('Y-m-d H:i:s'))return ['status'=>'ALREADY_STORED','observations'=>$local['observations'],'source_sha256'=>$local['source_sha256'],'requests'=>0];
   }
   $lifecycle=isset(CorporateLifecycleSources::TWSE_RIGHTS[$source]);
   $notices=$source===TwseMaterialNotices::SOURCE;
   if(($source===TwseDividendDistributions::SOURCE||$source===TwseMonthlyRevenueEvidence::SOURCE||$source===TwseBalanceEvidence::SOURCE||$source===TwseIndexObservation::SOURCE||$source===TwseDailyIndexCloses::SOURCE||$lifecycle||$notices||$source===TwseTradingSchedule::SOURCE)&&$refresh){
    $policy=DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>$source,'enabled'=>true,'rights_reference'=>$rights])->first();
    if(!$policy||!$local||!($local['temporal_observation_recorded']??false)||(!$lifecycle&&!$notices&&$local['observations']<1)||$local['rights_reference']!==$rights)throw new \InvalidArgumentException(match($source){TwseDailyIndexCloses::SOURCE=>'II_TWSE_INDEX_CLOSE_PILOT_SCOPE',TwseIndexObservation::SOURCE=>'II_TWSE_INDEX_OPEN_PILOT_SCOPE',TwseBalanceEvidence::SOURCE=>'II_TWSE_BALANCE_PILOT_SCOPE',TwseMonthlyRevenueEvidence::SOURCE=>'II_TWSE_REVENUE_PILOT_SCOPE',default=>'II_TWSE_LIFECYCLE_PILOT_SCOPE'});
    if($local['acquired_at']>now('UTC')->subDays(ExtendedHistoryQueue::referenceIntervalDays($source))->format('Y-m-d H:i:s'))return ['status'=>'ALREADY_STORED','observations'=>$local['observations'],'source_sha256'=>$local['source_sha256'],'requests'=>0];
   }
   if($local&&!$refresh)return ['status'=>'ALREADY_STORED','observations'=>$local['observations'],'source_sha256'=>$local['source_sha256'],'requests'=>0];
   if($old&&$old->next_at&&$old->next_at>now('UTC')->format('Y-m-d H:i:s'))return ['status'=>'COOLDOWN','requests'=>0];
   DB::table('ii_official_market_reference_runs')->updateOrInsert(['source'=>$source],['status'=>'PENDING','next_at'=>now('UTC')->addHours(6)]);
   $stage='TRANSPORT';
   try{
    $headers=['Accept'=>$source===SecDailyFilingIndex::SOURCE?'text/plain':'application/json'];
    if(in_array($source,['SEC_TICKERS','SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS',SecDailyFilingIndex::SOURCE],true))$headers['User-Agent']='Investment Intelligence Research '.$contact;
    $raw=$source===OpenFigiPairSource::SOURCE?app(GlobalProviderTransport::class)->publicOpenFigiPair($subject):app(GlobalProviderTransport::class)->publicBytes($url,self::MAX_BYTES,$headers);
    $stage='NORMALIZATION';
    $r=self::normalize($source,$subject,$raw);
    $stage='PERSISTENCE';
    DB::transaction(function()use($owner,$source,$subject,$url,$rights,$raw,$r,$q){
     $observed=now('UTC')->format('Y-m-d H:i:s');
     DB::table('ii_official_market_reference_archives')->insertOrIgnore(['user_id'=>$owner,'source'=>$source,'subject'=>$subject,'sha256'=>$r['source_sha256'],'compressed_base64'=>MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$url,'rights_reference'=>$rights,'acquired_at'=>$observed]);
     if(in_array($source,TwseReferenceDateIndex::SOURCES,true)){
      $original=DB::table('ii_official_market_reference_archives')->where(['user_id'=>$owner,'source'=>$source,'subject'=>$subject,'sha256'=>$r['source_sha256']])->first();
      if(!$original)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
      TwseReferenceDateIndex::register($original);
     }
     app(TemporalEvidence::class)->record($owner,'REFERENCE',$source,$subject,$r['source_sha256'],$observed);
     $q->update(['status'=>'STORED','next_at'=>now('UTC')->addMinutes(5)]);
    });
    return ['status'=>'STORED','observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'requests'=>1,'predictive_admitted'=>false];
   }catch(\Throwable $e){
    $s=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
    $next=$s==='BLOCKED_COST'?null:now('UTC')->addDay()->format('Y-m-d H:i:s');
    $q->update(['status'=>$s,'next_at'=>$next]);
    // Do not return/log arbitrary exception text, raw payloads, contact or credentials.
    $known=['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED','II_PUBLIC_TRANSPORT_HTTP','II_PUBLIC_TRANSPORT_SIZE','II_PUBLIC_TRANSPORT_TIMEOUT','II_PUBLIC_TRANSPORT_READ','II_PUBLIC_TRANSPORT_EMPTY','II_PUBLIC_TRANSPORT_HEADER','II_PUBLIC_TRANSPORT_BOUND','II_ZERO_COST_REQUEST_DENIED','II_ZERO_COST_PROVIDER_UNVERIFIED','II_OFFICIAL_REFERENCE_BYTES','II_OFFICIAL_REFERENCE_JSON','II_OFFICIAL_REFERENCE_EMPTY','II_TWSE_REVENUE_SCHEMA','II_TWSE_REVENUE_SCOPE','II_TWSE_REVENUE_DATE','II_TWSE_REVENUE_DUPLICATE','II_TWSE_REVENUE_DECIMAL','II_TWSE_REVENUE_MISSING_AMOUNT','II_TWSE_INDEX_OPEN_SCHEMA','II_TWSE_INDEX_OPEN_DATE','II_TWSE_INDEX_OPEN_VALUE','II_TWSE_INDEX_OPEN_OHLC','II_TWSE_INDEX_CLOSE_SCHEMA','II_TWSE_INDEX_CLOSE_DATE','II_TWSE_INDEX_CLOSE_VALUE','II_TWSE_INDEX_CLOSE_DUPLICATE','II_TWSE_INDEX_CLOSE_SPECIAL_REVIEW','II_TWSE_INDEX_CLOSE_MISSING_TARGET','II_TWSE_NOTICE_SCHEMA','II_TWSE_NOTICE_DATE','II_TWSE_NOTICE_TIME','II_TWSE_NOTICE_IDENTITY','II_TWSE_NOTICE_TEXT','II_TWSE_SCHEDULE_SCHEMA','II_TWSE_SCHEDULE_ROW','II_TWSE_SCHEDULE_DATE','II_TWSE_SCHEDULE_WEEKDAY','II_LIFECYCLE_LISTING_SCHEMA','II_LIFECYCLE_LISTING_DATE'];
    $reason=match(true){
     $e instanceof \Illuminate\Http\Client\ConnectionException=>'II_CONNECTION_FAILED',
     $e instanceof \JsonException=>'II_OFFICIAL_REFERENCE_JSON',
     in_array($e->getMessage(),$known,true)||preg_match('/^II_(GLEIF|OPENFIGI)_[A-Z0-9_]{1,80}$/D',$e->getMessage())=>$e->getMessage(),
     default=>'II_OFFICIAL_REFERENCE_REVIEW_REQUIRED'
    };
    \Illuminate\Support\Facades\Log::warning('II_OFFICIAL_REFERENCE_ATTEMPT_FAILED',['source'=>$source,'stage'=>$stage,'reason'=>$reason,'status'=>$s,'next_at'=>$next]);
    return ['status'=>$s,'failure_stage'=>$stage,'reason'=>$reason,'next_at'=>$next,'requests'=>1,'local_available'=>$local!==null,'predictive_admitted'=>false];
   }
  });
 }
 /** Versioned source observations; never collapse corrected or disappearing notices. */
 public function lifecycleHistory(int $owner,string $source,string $subject,?string $identity=null,?string $asOf=null,int $page=1):array{
  $this->owner($owner);$url=self::spec($source,$subject);
  if(!in_array($source,CorporateLifecycleSources::SOURCES,true)||$page<1||$page>10000||($identity!==null&&(in_array($source,['SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS'],true)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)))||($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf)))throw new \InvalidArgumentException('II_LIFECYCLE_HISTORY_SCOPE');
  return $this->referenceHistory($owner,$source,$subject,$identity,$asOf,$page);
 }
 /** Bounded, source-reported income versions; not original filing vintages. */
 public function incomeHistory(int $owner,string $identity,?string $asOf=null,int $page=1):array{
  $this->owner($owner);
  if(!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||$page<1||$page>10000||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_INCOME_HISTORY_SCOPE');
  $r=$this->referenceHistory($owner,TwseIncomeEvidence::SOURCE,'ALL',$identity,$asOf,$page);
  return $r+['identity'=>$identity,'as_of'=>$asOf,'original_filing_vintage_verified'=>false,'ttm_verified'=>false,'model_training_admitted'=>false];
 }
 /** Preserve locally observed balance versions, not certified filing vintages. */
 public function balanceHistory(int $owner,string $identity,?string $asOf=null,int $page=1):array{
  $this->owner($owner);
  if(!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||$page<1||$page>10000||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_BALANCE_HISTORY_SCOPE');
  $r=$this->referenceHistory($owner,TwseBalanceEvidence::SOURCE,'ALL',$identity,$asOf,$page);
  return $r+['identity'=>$identity,'as_of'=>$asOf,'original_filing_vintage_verified'=>false,'valuation_admitted'=>false,'model_training_admitted'=>false];
 }
 /** Preserve source snapshots across monthly rollover; never infer complete sessions. */
 public function indexHistory(int $owner,?string $asOf=null,int $page=1):array{
  $this->owner($owner);
  if($page<1||$page>10000||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_INDEX_HISTORY_SCOPE');
  return $this->referenceHistory($owner,TwseIndexObservation::SOURCE,'ALL',null,$asOf,$page)+['index'=>'TAIEX_PRICE','basis'=>'PRICE_INDEX_POINTS','as_of'=>$asOf,'calendar_complete_verified'=>false,'benchmark_verified'=>false,'total_return_verified'=>false,'model_training_admitted'=>false];
 }
 public function dailyIndexHistory(int $owner,?string $asOf=null,int $page=1):array{
  $this->owner($owner);
  if($page<1||$page>10000||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_INDEX_HISTORY_SCOPE');
  return $this->referenceHistory($owner,TwseDailyIndexCloses::SOURCE,'ALL',null,$asOf,$page)+['as_of'=>$asOf,'calendar_complete_verified'=>false,'benchmark_verified'=>false,'security_total_return_verified'=>false,'model_training_admitted'=>false];
 }
 public function materialNoticeHistory(int $owner,?string $asOf=null,int $page=1):array{
  $this->owner($owner);
  if($page<1||$page>10000||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_NOTICE_SCOPE');
  return $this->referenceHistory($owner,TwseMaterialNotices::SOURCE,'ALL',null,$asOf,$page);
 }
 private function referenceHistory(int $owner,string $source,string $subject,?string $identity,?string $asOf,int $page):array{
  $url=self::spec($source,$subject);
  $history=app(TemporalEvidence::class)->history($owner,'REFERENCE',$source,$subject,$asOf,$page,5);
  $total=$history['total_observations'];$versions=[];
  foreach($history['observations'] as $obs){
   $a=DB::table('ii_official_market_reference_archives')->where(['user_id'=>$owner,'source'=>$source,'subject'=>$subject,'sha256'=>$obs['content_sha256']])->first();
   if(!$a)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
   $raw=MarketHistoryCompression::decode($a->compressed_base64,self::MAX_BYTES);
   if(strlen($raw)!==(int)$a->raw_bytes||!hash_equals($a->sha256,hash('sha256',$raw))||$a->source_url!==$url||trim($a->rights_reference)==='')throw new \RuntimeException('II_OFFICIAL_REFERENCE_INTEGRITY');
   if($source==='TWSE_LISTINGS'&&$a->rights_reference!==CorporateLifecycleSources::TWSE_RIGHTS[$source])throw new \RuntimeException('II_LIFECYCLE_LINEAGE');
   if($source===TwseMaterialNotices::SOURCE&&$a->rights_reference!==TwseMaterialNotices::RIGHTS)throw new \RuntimeException('II_TWSE_NOTICE_LINEAGE');
   if($source===TwseDailyIndexCloses::SOURCE&&$a->rights_reference!==TwseDailyIndexCloses::RIGHTS)throw new \RuntimeException('II_TWSE_INDEX_CLOSE_RIGHTS');
   if($source===TwseIndexObservation::SOURCE&&$a->rights_reference!==TwseIndexObservation::RIGHTS)throw new \RuntimeException('II_TWSE_INDEX_HISTORY_RIGHTS');
   if($source===TwseBalanceEvidence::SOURCE&&$a->rights_reference!==TwseBalanceEvidence::RIGHTS)throw new \RuntimeException('II_TWSE_BALANCE_HISTORY_RIGHTS');
   $r=self::normalize($source,$subject,$raw);
   $rows=$identity===null?$r['rows']:array_values(array_filter($r['rows'],fn($v)=>(in_array($source,[TwseIncomeEvidence::SOURCE,TwseBalanceEvidence::SOURCE],true)?($v['identity']??null):($v['candidate_identity']??null))===$identity));
   $versions[]=['acquired_at'=>$obs['observed_at'],'content_first_acquired_at'=>$a->acquired_at,'temporal_observation_recorded'=>(bool)$obs['recorded'],'source_sha256'=>$a->sha256,'source_url'=>$url,'rights_reference'=>$a->rights_reference,'rows'=>$rows,'observations'=>count($rows)];
  }
  return ['status'=>$total?'SOURCE_OBSERVATIONS_ONLY':'MISSING','versions'=>$versions,'total_versions'=>$total,'total_observations'=>$total,'historical_recurrence_complete'=>false,'page'=>$page,'corporate_action_coverage_verified'=>false,'historical_identity_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
 }
 /** A current SEC map is a discovery aid; ambiguous aliases stay ambiguous. */
 public function issuerCandidates(int $owner,string $identity,?string $asOf=null):array{
  $this->owner($owner);
  if(!preg_match('/^[A-Z0-9.\-]{1,32}@[A-Z0-9]{4}$/D',$identity))throw new \InvalidArgumentException('II_OFFICIAL_REFERENCE_IDENTITY');
  $r=$this->read($owner,'SEC_TICKERS','ALL',$asOf);
  $rows=$r?array_values(array_filter($r['rows'],fn($v)=>$v['candidate_identity']===$identity)):[];
  return ['status'=>!$r?'MISSING':(count($rows)===1?'CURRENT_CANDIDATE':(count($rows)>1?'AMBIGUOUS':'NO_MATCH')),'rows'=>$rows,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'historical_identity_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
 }
 /** Observed exchange index dates corroborate actual market activity, not
  * absence of sessions or security-specific continuous trading. */
 public function compareTaiwanMonth(int $owner,string $month,?string $asOf=null):array{
  $this->owner($owner);$r=$this->read($owner,'TWSE_INDEX_SESSIONS',$month,$asOf);
  if(!$r)return ['status'=>'MISSING','requests'=>0,'calendar_complete_verified'=>false];
  $from=$month.'-01';$to=(new \DateTimeImmutable($from))->format('Y-m-t');
  $dates=array_column($r['rows'],'date');
  $fixture=$asOf===null?app(HistoricalReferenceArchive::class)->calendar($owner,'XTAI',$from,$to):null;
  $f=$fixture&&$fixture['range_covered']?array_column($fixture['sessions'],'date'):null;
  return ['status'=>$f===null?'OFFICIAL_OBSERVED_SESSIONS':($f===$dates?'OBSERVED_AGREEMENT':'SESSION_DISAGREEMENT'),'observed_dates'=>$dates,'fixture_only'=>$f===null?null:array_values(array_diff($f,$dates)),'official_only'=>$f===null?null:array_values(array_diff($dates,$f)),'source_sha256'=>$r['source_sha256'],'acquired_at'=>$r['acquired_at'],'calendar_complete_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
 }
}
