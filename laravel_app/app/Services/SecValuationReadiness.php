<?php
namespace App\Services;

/** Read-only bridge. Never turns adjusted historical prices into raw valuation inputs. */
final class SecValuationReadiness
{
 // Pilot mapping only; not an independently verified security-master link.
 private const PILOT=['0000320193'=>'AAPL@XNAS'];
 public function inspect(int $owner,string $cik):array {
  $fund=app(SecFundamentalArchive::class)->read($owner,$cik);
  $cik=str_pad($cik,10,'0',STR_PAD_LEFT);
  $identity=self::PILOT[$cik]??null;
  $price=$identity?app(GlobalStoredHistoryReader::class)->read($owner,$identity):null;
  return self::assess($fund,$price,$identity);
 }
 public static function assess(?array $fund,?array $price,?string $identity):array {
  $reasons=[];
  if(!$identity)$reasons[]='IDENTITY_MAPPING_MISSING';
  if(!$fund)$reasons[]='FUNDAMENTAL_ARCHIVE_MISSING';
  elseif(($fund['origin']??null)!=='SEC_OFFICIAL_API')$reasons[]='SOURCE_USER_ATTESTED';
  if(!$price)$reasons[]='HISTORICAL_PRICE_MISSING';
  $date=$price['insight']['last_date']??null;
  $basis=$price['source_price_basis']??null;
  if($price){
   if(($price['identity']??null)!==$identity||!($price['identity_verified']??false))$reasons[]='PRICE_IDENTITY_UNVERIFIED';
   if(($price['currency']??null)!=='USD')$reasons[]='CURRENCY_MISMATCH';
   if(!in_array($basis,['unadjusted','unadjusted_close'],true))$reasons[]='PRICE_BASIS_NOT_RAW';
   if(!($price['calendar_verified']??false))$reasons[]='PRICE_CALENDAR_UNVERIFIED';
  }
  $filings=$fund['filings']??[];$period=null;
  foreach($filings as $f){
   if(!is_string($date)||!is_string($f['filed']??null)||!is_string($f['period_end']??null))continue;
   // Filing-day close is not safe without an intraday publication timestamp.
   $valid=static function(string $d):bool{$p=\DateTimeImmutable::createFromFormat('!Y-m-d',$d);return $p&&$p->format('Y-m-d')===$d;};
   if(!$valid($date)||!$valid($f['filed'])||!$valid($f['period_end'])||$f['filed']<$f['period_end']||$f['filed']>=$date)continue;
   if(!$period||$f['period_end']>$period['period_end'])$period=$f;
  }
  if(!$period)$reasons[]='NO_PERIOD_WITH_VERIFIED_PRIOR_FILING_DATE';
  // Current archive normalizes latest accession per year, not complete PIT vintage history.
  $reasons[]='POINT_IN_TIME_VINTAGE_RECONCILIATION_REQUIRED';
  $reasons[]='ISSUER_IDENTITY_RECONCILIATION_REQUIRED';
  $reasons[]='SHARE_BASIS_AND_NUMERIC_REVIEW_REQUIRED';
  return ['identity'=>$identity,'cik'=>$fund['cik']??null,'fundamental_origin'=>$fund['origin']??null,
   'fundamental_sha256'=>$fund['source_sha256']??null,'price_sha256'=>$price['source_sha256']??null,
   'price_date'=>$date,'price_basis'=>$basis,'candidate_filing'=>$period,
   'status'=>'HOLD','reasons'=>array_values(array_unique($reasons)),'pe_ratio'=>null,'pbv_ratio'=>null,'ev_ebitda_ratio'=>null,
   'valuation_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
 }
}
