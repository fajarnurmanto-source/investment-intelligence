<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class SecFundamentalArchive
{
 public const RIGHTS='SEC public disclosure; individual internal research only; no redistribution; https://www.sec.gov/search-filings/edgar-application-programming-interfaces';
 private function scope(int $owner,string $cik):string {
  if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{1,10}$/D',$cik)||(int)$cik<1)throw new \InvalidArgumentException('II_SEC_ARCHIVE_SCOPE');
  return str_pad($cik,10,'0',STR_PAD_LEFT);
 }
 public function read(int $owner,string $cik,bool $allowUpload=true,?string $asOf=null,?string $historyBefore=null):?array {
  $cik=$this->scope($owner,$cik);
  $origin='SEC_OFFICIAL_API';$table='ii_sec_fundamental_archives';
  $obs=app(TemporalEvidence::class)->latest($owner,'FUNDAMENTAL',$origin,$cik,$asOf);
  if(!$obs&&$allowUpload){
   $origin='USER_ATTESTED_SEC_JSON';$table='ii_sec_uploaded_archives';
   $obs=app(TemporalEvidence::class)->latest($owner,'FUNDAMENTAL',$origin,$cik,$asOf);
  }
  if(!$obs)return null;
  $a=DB::table($table)->where(['user_id'=>$owner,'cik'=>$cik,'source_sha256'=>$obs['content_sha256']])->first();
  if(!$a)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
  $raw=base64_decode($a->raw_base64,true);
  if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw))||$a->rights_reference!==self::RIGHTS||$a->source_url!=='https://data.sec.gov/api/xbrl/companyfacts/CIK'.$cik.'.json')throw new \RuntimeException('II_SEC_ARCHIVE_INTEGRITY');
  $r=app(SecCompanyFactsNormalizationService::class)->convertRaw($raw);
  if($r['cik']!==$cik||$r['period_count']!==(int)$a->period_count)throw new \RuntimeException('II_SEC_ARCHIVE_PARITY');
  if($asOf!==null)$r=app(SecCompanyFactsNormalizationService::class)->convertRaw($raw,$asOf);
  if($historyBefore!==null)$r['filing_history']=app(SecCompanyFactsNormalizationService::class)->convertRaw($raw,$historyBefore,true);
  return $r+['filing_cutoff'=>$asOf,'archive_id'=>$a->id,'origin'=>$origin,'stored'=>true,'requests'=>0,'rights_reference'=>$a->rights_reference,'fetched_at'=>$obs['observed_at'],'content_first_fetched_at'=>$a->fetched_at,'temporal_observation_recorded'=>(bool)$obs['recorded'],'publication_vintage_verified'=>false,'trading_authorized'=>false];
 }
 public function importRaw(int $owner,string $cik,string $raw):array {
  $cik=$this->scope($owner,$cik);
  $r=app(SecCompanyFactsNormalizationService::class)->convertRaw($raw);
  if($r['cik']!==$cik)throw new \InvalidArgumentException('II_SEC_UPLOAD_CIK_MISMATCH');
  $inserted=DB::transaction(function()use($owner,$cik,$raw,$r){
   $observed=now('UTC')->format('Y-m-d H:i:s');
   $n=DB::table('ii_sec_uploaded_archives')->insertOrIgnore(['user_id'=>$owner,'cik'=>$cik,'source_sha256'=>$r['source_sha256'],'raw_base64'=>base64_encode($raw),'source_url'=>$r['source_url'],'rights_reference'=>self::RIGHTS,'period_count'=>$r['period_count'],'fetched_at'=>$observed]);
   app(TemporalEvidence::class)->record($owner,'FUNDAMENTAL','USER_ATTESTED_SEC_JSON',$cik,$r['source_sha256'],$observed);return $n;
  });
  return ['status'=>$inserted?'UPLOADED':'ALREADY_UPLOADED','cik'=>$cik,'source_sha256'=>$r['source_sha256'],'origin'=>'USER_ATTESTED_SEC_JSON','requests'=>0,'trading_authorized'=>false];
 }
 public function acquire(int $owner,string $cik,string $contact,bool $refresh=false):array {
  $cik=$this->scope($owner,$cik);
  return Cache::lock('ii-sec-fundamental-global',90)->block(2,function()use($owner,$cik,$contact,$refresh){
   $local=$this->read($owner,$cik,false);
   if($local&&!$refresh)return $local+['status'=>'ALREADY_STORED'];
   $t=DB::table('ii_sec_fundamental_limits');
   $limit=(clone $t)->where('provider','SEC')->first();
   if($limit&&$limit->status==='BLOCKED_COST')return ['status'=>'BLOCKED_COST','requests'=>0];
   if($limit&&$limit->next_attempt_at&&now('UTC')->lt(\Illuminate\Support\Carbon::parse($limit->next_attempt_at,'UTC')))return ['status'=>'WAIT','requests'=>0,'previous_status'=>$limit->status,'next_attempt_at'=>$limit->next_attempt_at];
   if(!filter_var($contact,FILTER_VALIDATE_EMAIL)||strlen($contact)>180||preg_match('/[\r\n]/',$contact))throw new \InvalidArgumentException('II_SEC_CONTACT_REQUIRED');
   (clone $t)->updateOrInsert(['provider'=>'SEC'],['status'=>'PENDING','next_attempt_at'=>now('UTC')->addMinute(),'updated_at'=>now('UTC')]);
   try{
    $r=app(SecOfficialCompanyFactsService::class)->downloadAndNormalize($cik,$contact,true);
   }catch(\InvalidArgumentException $e){
    $msg=$e->getMessage();
    $reason=preg_match('/^(SEC_[A-Z0-9_]+):/D',$msg,$match)?$match[1]:'SEC_RESPONSE_REJECTED';
    $state=str_contains($msg,'status 402')?'BLOCKED_COST':(str_contains($msg,'SEC_HTTP_429')?'WAIT_QUOTA':((str_contains($msg,'SEC_HTTP_401')||str_contains($msg,'SEC_HTTP_403'))?'ACCESS_DENIED':'RETRY'));
    (clone $t)->where('provider','SEC')->update(['status'=>$state,'next_attempt_at'=>$state==='BLOCKED_COST'?null:now('UTC')->addDay(),'updated_at'=>now('UTC')]);
    return ['status'=>$state,'reason'=>$reason,'requests'=>1,'stored'=>false,'trading_authorized'=>false];
   }
   $raw=$r['raw'];
   if(!hash_equals($r['source_sha256'],hash('sha256',$raw))||$r['cik']!==$cik)throw new \RuntimeException('II_SEC_SOURCE_PARITY');
   DB::transaction(function()use($owner,$cik,$raw,$r,$t){
   $observed=now('UTC')->format('Y-m-d H:i:s');
   DB::table('ii_sec_fundamental_archives')->insertOrIgnore(['user_id'=>$owner,'cik'=>$cik,'source_sha256'=>$r['source_sha256'],'raw_base64'=>base64_encode($raw),'source_url'=>$r['fetch_url'],'rights_reference'=>self::RIGHTS,'period_count'=>$r['period_count'],'fetched_at'=>$observed]);
   app(TemporalEvidence::class)->record($owner,'FUNDAMENTAL','SEC_OFFICIAL_API',$cik,$r['source_sha256'],$observed);
   (clone $t)->where('provider','SEC')->update(['status'=>'STORED','updated_at'=>now('UTC')]);
   });
   return array_replace($this->read($owner,$cik,false),['status'=>'STORED','requests'=>1]);
  });
 }
 /** Separate later-archive reconstruction from actual locally available
  * observations. Cutoffs are exclusive; original filing vintage unverified. */
 public function filingHistory(int $owner,string $cik,string $filingBefore,?string $archiveAsOf=null):?array{
  $cik=$this->scope($owner,$cik);
  if(!UnifiedHistoricalMarketData::date($filingBefore)||$filingBefore>now('UTC')->toDateString()||
      ($archiveAsOf!==null&&(!UnifiedHistoricalMarketData::date($archiveAsOf)||$archiveAsOf>now('UTC')->toDateString()||$filingBefore>$archiveAsOf)))
      throw new \InvalidArgumentException('II_SEC_FILING_HISTORY_CUTOFF');
  $r=$this->read($owner,$cik,false,$archiveAsOf,$filingBefore);
  if(!$r)return null;
  $history=$r['filing_history'];
  $ratio=static fn($a,$b)=>is_numeric($a)&&is_numeric($b)&&(float)$b>0?round(100*(float)$a/(float)$b,8):null;
  $latest=[];$versions=[];
  foreach($history['rows'] as &$row){
      $v=$row['values'];$kind=$row['period_kind'];$period=$row['period_end'];
      $row['factors']=['net_margin_pct'=>$ratio($v['net_income_attributable'],$v['revenue']),
          'ocf_margin_pct'=>$ratio($v['operating_cash_flow'],$v['revenue']),
          'income_assets_pct'=>$ratio($v['net_income_attributable'],$v['total_assets']),
          'income_equity_pct'=>$ratio($v['net_income_attributable'],$v['equity_attributable'])];
      $key=$kind.':'.$period;
      $versions[$key]=($versions[$key]??0)+1;
      $row['period_version_number']=$versions[$key];
      $prior=$latest[$kind]??null;
      if($prior===null||[$period,$row['filed']]>[$prior['period_end'],$prior['filed']])
          $latest[$kind]=['period_end'=>$period,'filed'=>$row['filed'],'rows'=>[$row]];
      elseif([$period,$row['filed']]===[$prior['period_end'],$prior['filed']])$latest[$kind]['rows'][]=$row;
  }unset($row);
  $asFiled=[];
  foreach(['ANNUAL_DURATION','QUARTER_DURATION'] as $kind){
      $v=$latest[$kind]??null;
      $asFiled[$kind]=['status'=>$v===null?'MISSING':(count($v['rows'])===1?'REPORTED_FILING_RESEARCH_ONLY':'AMBIGUOUS_SAME_DAY_FILINGS'),
          'row'=>$v!==null&&count($v['rows'])===1?$v['rows'][0]:null];
  }
  $history['latest_as_filed']=$asFiled;
  return $history+['contract'=>'II_SEC_FILING_HISTORY_V1','origin'=>$r['origin'],'archive_id'=>$r['archive_id'],
      'locally_observed_at'=>$r['fetched_at'],'archive_as_of'=>$archiveAsOf,'temporal_observation_recorded'=>$r['temporal_observation_recorded'],
      'information_mode'=>$r['fetched_at']<$filingBefore.' 00:00:00'?'LOCAL_OBSERVATION_BEFORE_FILING_CUTOFF':'RECONSTRUCTED_FROM_LATER_ARCHIVE',
      'rights_reference'=>$r['rights_reference'],'quarterly_cash_flow_ytd_inferred'=>false,'historical_identity_verified'=>false,'requests'=>0];
 }
 public function analysis(int $owner,string $cik,?string $asOf=null):?array {
  $r=$this->read($owner,$cik,true,$asOf);if(!$r)return null;
  $rows=[];$previous=null;
  $ratio=fn($a,$b)=>$a!==null&&$b!==null&&(float)$b>0?round(100*(float)$a/(float)$b,4):null;
  foreach($r['periods'] as $p){
   $growth=$previous&&(int)$p['fiscal_year']===(int)$previous['fiscal_year']+1&&$p['revenue']!==null&&$previous['revenue']!==null&&(float)$previous['revenue']>0?round(100*((float)$p['revenue']/(float)$previous['revenue']-1),4):null;
   $rows[]=$p+['net_margin_pct'=>$ratio($p['net_income_attributable'],$p['revenue']),'roe_end_pct'=>$ratio($p['net_income_attributable'],$p['equity_attributable']),'roa_end_pct'=>$ratio($p['net_income_attributable'],$p['total_assets']),'revenue_growth_pct'=>$growth,'ocf_margin_pct'=>$ratio($p['operating_cash_flow'],$p['revenue'])];
   $previous=$p;
  }
  return ['cik'=>$r['cik'],'entity_name'=>$r['entity_name'],'currency'=>'USD','periods'=>$rows,'source_sha256'=>$r['source_sha256'],'source_url'=>$r['source_url'],'archive_id'=>$r['archive_id'],'origin'=>$r['origin'],'locally_observed_at'=>$r['fetched_at'],'as_of'=>$asOf,'publication_vintage_verified'=>false,'requests'=>0,'requires_user_reconciliation'=>true,'valuation_admitted'=>false,'trading_authorized'=>false];
 }
}
