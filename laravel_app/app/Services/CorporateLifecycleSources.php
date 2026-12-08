<?php
namespace App\Services;

/** Source-specific adapters. Announced terms are not verified execution;
 * SEC filing metadata are discovery leads, not parsed transaction terms. */
final class CorporateLifecycleSources
{
 public const TWSE_ACTIONS='https://openapi.twse.com.tw/v1/exchangeReport/TWT48U_ALL';
 public const TWSE_DELISTINGS='https://openapi.twse.com.tw/v1/company/suspendListingCsvAndHtml';
 public const TWSE_LISTINGS='https://openapi.twse.com.tw/v1/company/newlisting';
 public const TWSE_RIGHTS=[
  'TWSE_ACTION_NOTICES'=>'TWSE listed securities ex-dividend and ex-rights notices, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/89748',
  'TWSE_DELISTINGS'=>'TWSE delisted company records, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/dataset/11543',
  'TWSE_LISTINGS'=>'TWSE recently listed companies, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/en/datasets/11542',
 ];
 public const SOURCES=['TWSE_ACTION_NOTICES','TWSE_DELISTINGS','TWSE_LISTINGS','SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS'];
 public static function url(string $source,string $subject):?string{
  return match(true){
   $source==='TWSE_ACTION_NOTICES'&&$subject==='ALL'=>self::TWSE_ACTIONS,
   $source==='TWSE_DELISTINGS'&&$subject==='ALL'=>self::TWSE_DELISTINGS,
   $source==='TWSE_LISTINGS'&&$subject==='ALL'=>self::TWSE_LISTINGS,
   $source==='SEC_SUBMISSIONS'&&preg_match('/^[0-9]{10}$/D',$subject)&&(int)$subject>0=>'https://data.sec.gov/submissions/CIK'.$subject.'.json',
   $source==='SEC_OLDER_SUBMISSIONS'&&preg_match('/^([0-9]{10})-([0-9]{3,6})$/D',$subject,$m)&&(int)$m[1]>0=>'https://data.sec.gov/submissions/CIK'.$m[1].'-submissions-'.$m[2].'.json',
   default=>null
  };
 }
 private static function day(mixed $v):string{
  if(!is_string($v)||!UnifiedHistoricalMarketData::date($v))throw new \RuntimeException('II_LIFECYCLE_DATE');
  return $v;
 }
 private static function roc(mixed $v,bool $slash):string{
  $pattern=$slash?'/^([0-9]{2,3})\/([0-9]{2})\/([0-9]{2})$/D':'/^([0-9]{3})([0-9]{2})([0-9]{2})$/D';
  if(!is_string($v)||!preg_match($pattern,$v,$m))throw new \RuntimeException('II_LIFECYCLE_ROC');
  return self::day(sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]));
 }
 /** Keep both separately named source fields; neither verifies execution. */
 private static function listingDateField(mixed $v):?string{
  if($v==='')return null;
  if(!is_string($v)||!preg_match('/^([0-9]{2,3})([0-9]{2})([0-9]{2})$/D',$v,$m))throw new \RuntimeException('II_LIFECYCLE_LISTING_DATE');
  return self::day(sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]));
 }
 private static function text(mixed $v,int $max=500):string{
  if(!is_string($v)||strlen($v)>$max||!preg_match('//u',$v))throw new \RuntimeException('II_LIFECYCLE_TEXT');
  return trim($v);
 }
 private static function decimal(mixed $v):?string{
  $v=self::text($v,100);
  if($v===''||in_array($v,['尚未公告','--','N/A'],true))return null;
  $v=str_replace(',','',$v);
  if(!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$v)||!is_finite((float)$v)||(float)$v>1e15)throw new \RuntimeException('II_LIFECYCLE_DECIMAL');
  return $v; // preserve source decimal precision
 }
 private static function code(mixed $v):string{
  if(!is_string($v)||!preg_match('/^[A-Z0-9]{2,16}$/D',$v))throw new \RuntimeException('II_LIFECYCLE_CODE');
  return $v.'@XTAI';
 }
 public static function normalize(string $source,string $subject,array $j):array{
  if(self::url($source,$subject)===null)throw new \InvalidArgumentException('II_LIFECYCLE_SCOPE');
  if($source==='SEC_SUBMISSIONS')return self::sec($subject,$j);
  if($source==='SEC_OLDER_SUBMISSIONS')return self::filings(substr($subject,0,10),$j);
  if(!array_is_list($j)||count($j)>20000)throw new \RuntimeException('II_LIFECYCLE_SCHEMA');
  $rows=[];$seen=[];
  foreach($j as $r){
   if(!is_array($r))throw new \RuntimeException('II_LIFECYCLE_ROW');
   if($source==='TWSE_DELISTINGS'){
    foreach(['DelistingDate','Company','Code'] as $f)if(!array_key_exists($f,$r))throw new \RuntimeException('II_LIFECYCLE_SCHEMA');
    $row=['kind'=>'DELISTING_REPORTED','effective_date'=>self::roc($r['DelistingDate'],true),'candidate_identity'=>self::code($r['Code']),'name'=>self::text($r['Company']),'consideration_cash_per_old'=>null,'consideration_currency'=>null,'successor_identity'=>null,'historical_security_id'=>null,'executed_verified'=>false];
   }elseif($source==='TWSE_LISTINGS'){
    foreach(['Code','Company','ApplicationDate','CommitteeDate','ApprovedDate','AgreementDate','ListingDate','ApprovedListingDate','Note'] as $f)if(!array_key_exists($f,$r))throw new \RuntimeException('II_LIFECYCLE_LISTING_SCHEMA');
    $row=['kind'=>'LISTING_RECORD_REPORTED','candidate_identity'=>self::code($r['Code']),'name'=>self::text($r['Company']),
      'application_date_reported'=>self::listingDateField($r['ApplicationDate']),
      'committee_date_reported'=>self::listingDateField($r['CommitteeDate']),
      'approved_date_reported'=>self::listingDateField($r['ApprovedDate']),
      'agreement_date_reported'=>self::listingDateField($r['AgreementDate']),
      'listing_date_field_reported'=>self::listingDateField($r['ListingDate']),
      'approved_listing_date_field_reported'=>self::listingDateField($r['ApprovedListingDate']),
      'note'=>self::text($r['Note'],2000),'effective_date'=>null,'historical_security_id'=>null,'executed_verified'=>false];
   }else{
    foreach(['Date','Code','Name','Exdividend','StockDividendRatio','SubscriptionRatio','SubscriptionPricePerShare','CashDividend','SharesOffered','SharesEmpOwner','SharesholderOwner','StockHoldingRatio'] as $f)if(!array_key_exists($f,$r))throw new \RuntimeException('II_LIFECYCLE_SCHEMA');
    $type=match($r['Exdividend']){'息'=>'DIVIDEND_NOTICE','權'=>'RIGHTS_NOTICE','權息'=>'COMBINED_NOTICE',default=>throw new \RuntimeException('II_LIFECYCLE_NOTICE_TYPE')};
    $row=['kind'=>$type,'announced_ex_date'=>self::roc($r['Date'],false),'candidate_identity'=>self::code($r['Code']),'name'=>self::text($r['Name']),'cash_dividend_reported'=>self::decimal($r['CashDividend']),'stock_dividend_ratio_reported'=>self::decimal($r['StockDividendRatio']),'subscription_ratio_reported'=>self::decimal($r['SubscriptionRatio']),'subscription_price_reported'=>self::decimal($r['SubscriptionPricePerShare']),'currency'=>'TWD','executed_verified'=>false,'new_per_old'=>null,'cash_per_old'=>null];
   }
   if($row['name']==='')throw new \RuntimeException('II_LIFECYCLE_NAME');
   $key=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
   if(!isset($seen[$key])){$seen[$key]=true;$rows[]=$row;}
  }
  return $rows;
 }
 /** Bounded owner-local lifecycle evidence; never infer historical identity,
  * listing intervals, terminal consideration or executed corporate actions. */
 public function inspectTaiwan(int $owner,string $identity,string $asOf):array{
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())throw new \InvalidArgumentException('II_LIFECYCLE_HISTORY_SCOPE');
  $archive=app(OfficialMarketReferenceArchive::class);$sources=[];
  foreach(self::TWSE_RIGHTS as $source=>$rights){
   $base=['source_url'=>self::url($source,'ALL'),'status'=>'MISSING','total_observations'=>0,'versions_examined'=>0,'matched_distinct_rows'=>0,'rows'=>[]];
   try{
    $history=$archive->lifecycleHistory($owner,$source,'ALL',$identity,$asOf);
    $base['total_observations']=$history['total_observations'];
    $base['versions_examined']=count($history['versions']);
    $seen=[];$rows=[];
    foreach($history['versions'] as $version){
     if($version['rights_reference']!==$rights||!$version['temporal_observation_recorded'])throw new \RuntimeException('II_LIFECYCLE_LINEAGE');
     foreach($version['rows'] as $row){
      $sha=hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));
      if(isset($seen[$sha]))continue;
      $seen[$sha]=true;
      if(count($rows)<5)$rows[]=['row'=>$row,'row_sha256'=>$sha,'archive_sha256'=>$version['source_sha256'],'observed_at'=>$version['acquired_at']];
     }
    }
    $base['matched_distinct_rows']=count($seen);
    $base['rows']=$rows;
    $base['status']=$rows?'SOURCE_REPORTED_ONLY':($base['total_observations']?'NO_MATCH_IN_BOUNDED_SAMPLE':'MISSING');
   }catch(\Throwable $e){
    $base['status']='REVIEW_REQUIRED';
    $base['reason']=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_LIFECYCLE_REVIEW_REQUIRED';
   }
   $sources[$source]=$base;
  }
  return ['identity'=>$identity,'as_of'=>$asOf,'sources'=>$sources,'historical_identity_verified'=>false,'corporate_action_coverage_verified'=>false,'total_return_verified'=>false,'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
 }
 /** Operational review of all distinct locally observed listing/delisting
  * originals, not a certification of listing intervals. Later listing fields
  * and earlier delisting reports can make an alias historically ambiguous.
  * An empty or absent source cannot certify continuous listing. */
 public function taiwanListingReview(int $owner,string $identity,string $from,string $to,?string $asOf):array{
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}@XTAI$/D',$identity)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$to>=$asOf)))throw new \InvalidArgumentException('II_LIFECYCLE_HISTORY_SCOPE');
  return \Illuminate\Support\Facades\DB::transaction(function()use($owner,$identity,$from,$to,$asOf){
   $base=['status'=>'SOURCE_REPORTED_CONTEXT_ONLY','versions_examined'=>0,'reported_boundaries'=>[],'source_errors'=>[],'historical_identity_verified'=>false,'continuous_listing_verified'=>false,'requests'=>0];
   $bytes=0;
   foreach(['TWSE_LISTINGS','TWSE_DELISTINGS'] as $source){
    try{
     $scope=['user_id'=>$owner,'source'=>$source,'subject'=>'ALL'];
     $originals=\Illuminate\Support\Facades\DB::table('ii_official_market_reference_archives')->where($scope);
     $events=\Illuminate\Support\Facades\DB::table('ii_temporal_observations')->where($scope+['domain'=>'REFERENCE']);
     if($asOf!==null){$originals->where('acquired_at','<',$asOf.' 00:00:00');$events->where('observed_at','<',$asOf.' 00:00:00');}
     $meta=$originals->orderBy('id')->limit(101)->get(['id','sha256','raw_bytes','acquired_at']);
     $observations=$events->select('content_sha256')->selectRaw('MIN(observed_at) as first_observed_at')->groupBy('content_sha256')->limit(101)->get()->keyBy('content_sha256');
     if($meta->count()>100||$observations->count()>100)throw new \RuntimeException('II_LIFECYCLE_VERSION_LIMIT');
     if($meta->count()!==$observations->count())throw new \RuntimeException('II_LIFECYCLE_TEMPORAL_PARITY');
     foreach($meta as $m){
      $obs=$observations->get($m->sha256);
      if(!$obs||$obs->first_observed_at!==$m->acquired_at)throw new \RuntimeException('II_LIFECYCLE_TEMPORAL_PARITY');
      $bytes+=(int)$m->raw_bytes;
      if((int)$m->raw_bytes<1||$bytes>20000000)throw new \RuntimeException('II_LIFECYCLE_BYTE_LIMIT');
      $a=\Illuminate\Support\Facades\DB::table('ii_official_market_reference_archives')->where($scope+['id'=>$m->id,'sha256'=>$m->sha256])->first();
      if(!$a||$a->source_url!==self::url($source,'ALL')||$a->rights_reference!==self::TWSE_RIGHTS[$source])throw new \RuntimeException('II_LIFECYCLE_LINEAGE');
      $raw=MarketHistoryCompression::decode($a->compressed_base64,OfficialMarketReferenceArchive::MAX_BYTES);
      if(strlen($raw)!==(int)$m->raw_bytes||!hash_equals($m->sha256,hash('sha256',$raw)))throw new \RuntimeException('II_LIFECYCLE_INTEGRITY');
      $rows=OfficialMarketReferenceArchive::normalize($source,'ALL',$raw)['rows'];
      $base['versions_examined']++;
      foreach($rows as $row){
       if($row['candidate_identity']!==$identity)continue;
       $date=$source==='TWSE_LISTINGS'?$row['listing_date_field_reported']:$row['effective_date'];
       // Only the reported listing date, never approval or application.
       // Retain boundary evidence even if a later archive omits the row.
       if($date===null||($source==='TWSE_LISTINGS'&&$date<$from)||($source==='TWSE_DELISTINGS'&&$date>$to))continue;
       $key=$source.':'.$date.':'.$m->sha256;
       $base['reported_boundaries'][$key]=['source'=>$source,'reported_date'=>$date,'source_sha256'=>$m->sha256,'observed_at'=>$obs->first_observed_at];
       if(count($base['reported_boundaries'])>2000)throw new \RuntimeException('II_LIFECYCLE_BOUNDARY_LIMIT');
      }
     }
    }catch(\Throwable $e){
     $base['source_errors'][$source]=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_LIFECYCLE_REVIEW_REQUIRED';
    }
   }
   $base['reported_boundaries']=array_values($base['reported_boundaries']);
   if($base['source_errors'])$base['status']='SOURCE_REVIEW_REQUIRED';
   elseif($base['reported_boundaries'])$base['status']='REPORTED_BOUNDARY_REVIEW';
   return $base;
  });
 }

 /** A reported date is a veto for isolated recovery only, not proof of
  * an executed event or permanent identity. No inferred relisting. */
 public static function listingReviewForDate(array $review,string $date):array{
  $boundaries=array_values(array_filter($review['reported_boundaries'],fn($r)=>$r['source']==='TWSE_LISTINGS'?$r['reported_date']>=$date:$r['reported_date']<=$date));
  return ['status'=>$review['source_errors']?'SECURITY_OFFICIAL_LIFECYCLE_REVIEW':($boundaries?'SECURITY_REPORTED_LISTING_BOUNDARY':'ELIGIBLE_RESEARCH_ONLY'),'reported_boundaries'=>$boundaries,'source_errors'=>$review['source_errors'],'versions_examined'=>$review['versions_examined'],'historical_identity_verified'=>false,'requests'=>0];
 }
 private static function sec(string $cik,array $j):array{
  if(!isset($j['cik'])||(!is_int($j['cik'])&&!is_string($j['cik']))||!preg_match('/^[0-9]{1,10}$/D',(string)$j['cik'])||str_pad((string)$j['cik'],10,'0',STR_PAD_LEFT)!==$cik)throw new \RuntimeException('II_LIFECYCLE_CIK');
  $issuer='SEC:'.$cik;$name=self::text($j['name']??null);if($name==='')throw new \RuntimeException('II_LIFECYCLE_NAME');
  $rows=[['kind'=>'CURRENT_ISSUER_PROFILE','issuer_id'=>$issuer,'name'=>$name,'ticker_candidates'=>[],'exchange_candidates'=>[],'historical_security_id'=>null]];
  $rows[0]+=IssuerReferenceProfiles::secFields($j);
  foreach(['tickers'=>'ticker_candidates','exchanges'=>'exchange_candidates'] as $k=>$out){
   if(!is_array($j[$k]??null)||!array_is_list($j[$k])||count($j[$k])>500)throw new \RuntimeException('II_LIFECYCLE_SEC_PROFILE');
   foreach($j[$k] as $v)$rows[0][$out][]=self::text($v,100);
  }
  if(!is_array($j['formerNames']??null)||!array_is_list($j['formerNames'])||count($j['formerNames'])>2000)throw new \RuntimeException('II_LIFECYCLE_FORMER_NAMES');
  foreach($j['formerNames'] as $v){
   if(!is_array($v))throw new \RuntimeException('II_LIFECYCLE_FORMER_NAMES');
   $from=self::day(substr(self::text($v['from']??null,40),0,10));$to=self::day(substr(self::text($v['to']??null,40),0,10));
   if($from>$to)throw new \RuntimeException('II_LIFECYCLE_FORMER_RANGE');
   $rows[]=['kind'=>'FORMER_ISSUER_NAME','issuer_id'=>$issuer,'name'=>self::text($v['name']??null),'reported_from'=>$from,'reported_to'=>$to,'historical_security_id'=>null];
  }
  $f=$j['filings']['recent']??null;
  if(!is_array($f))throw new \RuntimeException('II_LIFECYCLE_FILINGS');
  array_push($rows,...self::filings($cik,$f));
  $older=$j['filings']['files']??null;
  if(!is_array($older)||!array_is_list($older)||count($older)>5000)throw new \RuntimeException('II_LIFECYCLE_OLDER');
  foreach($older as $v){
   if(!is_array($v)||!is_string($v['name']??null)||!preg_match('/^CIK'.preg_quote($cik,'/').'-submissions-[0-9]{3,6}\.json$/D',$v['name']))throw new \RuntimeException('II_LIFECYCLE_OLDER');
   $from=self::day($v['filingFrom']??null);$to=self::day($v['filingTo']??null);if($from>$to)throw new \RuntimeException('II_LIFECYCLE_OLDER');
   $rows[]=['kind'=>'OLDER_FILING_INDEX_CANDIDATE','issuer_id'=>$issuer,'reported_from'=>$from,'reported_to'=>$to,'source_url'=>'https://data.sec.gov/submissions/'.$v['name'],'acquired'=>false];
  }
  return $rows;
 }
 private static function filings(string $cik,array $f):array{
  $issuer='SEC:'.$cik;$rows=[];
  $keys=['accessionNumber','filingDate','reportDate','acceptanceDateTime','form','items','primaryDocument'];$n=null;
  foreach($keys as $k){
   if(!is_array($f[$k]??null)||!array_is_list($f[$k])||count($f[$k])>30000||($n!==null&&count($f[$k])!==$n))throw new \RuntimeException('II_LIFECYCLE_FILINGS');
   $n=count($f[$k]);
  }
  for($i=0;$i<$n;$i++){
   $form=self::text($f['form'][$i],40);$items=self::text($f['items'][$i],500);$codes=preg_split('/\s*,\s*/',$items,-1,PREG_SPLIT_NO_EMPTY);
   $tags=[];
   if(in_array($form,['25','25-NSE','25/A','25-NSE/A'],true))$tags[]='REMOVAL_FILING';
   if(in_array($form,['15-12B','15-12G','15-15D','15-12B/A','15-12G/A','15-15D/A'],true))$tags[]='DEREGISTRATION_FILING';
   if(in_array($form,['8-K','8-K/A'],true)){
    foreach(['2.01'=>'ACQUISITION_OR_DISPOSITION','3.01'=>'LISTING_NOTICE','3.03'=>'SECURITY_RIGHTS_CHANGE','5.01'=>'CONTROL_CHANGE','5.03'=>'CHARTER_CHANGE'] as $code=>$tag)if(in_array($code,$codes,true))$tags[]=$tag;
   }
   if(in_array($form,['S-4','S-4/A','F-4','F-4/A'],true))$tags[]='REGISTRATION_TRANSACTION_CANDIDATE';
   if(!$tags)continue;
   $accession=self::text($f['accessionNumber'][$i],30);$doc=self::text($f['primaryDocument'][$i],200);
   if(!preg_match('/^[0-9]{10}-[0-9]{2}-[0-9]{6}$/D',$accession)||!preg_match('/^[A-Za-z0-9][A-Za-z0-9_.-]{0,199}$/D',$doc)||str_contains($doc,'..'))throw new \RuntimeException('II_LIFECYCLE_SEC_DOCUMENT');
   $filed=self::day($f['filingDate'][$i]);$report=$f['reportDate'][$i]===''?null:self::day($f['reportDate'][$i]);
   $accepted=self::text($f['acceptanceDateTime'][$i],50);
   $rows[]=['kind'=>'FILING_CANDIDATE','issuer_id'=>$issuer,'form'=>$form,'tags'=>$tags,'accession'=>$accession,'filing_date'=>$filed,'report_date'=>$report,'acceptance_reported'=>$accepted,'document_url'=>'https://www.sec.gov/Archives/edgar/data/'.(int)$cik.'/'.str_replace('-','',$accession).'/'.$doc,'effective_date'=>null,'successor_identity'=>null,'consideration_cash_per_old'=>null,'executed_verified'=>false];
  }
  return $rows;
 }

}
