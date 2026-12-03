<?php
namespace Tests\Unit;
use App\Services\MarketHistoryCompression;
use App\Services\HistoricalCorporateActionMath;
use App\Services\IssuerCountryContext;
use PHPUnit\Framework\TestCase;
final class Gap01HistoryContractsTest extends TestCase
{
 public function test_compressed_original_and_legacy_decode():void{
  $raw=str_repeat("date,price\n",1000);
  self::assertSame($raw,MarketHistoryCompression::decode(MarketHistoryCompression::encode($raw),strlen($raw)));
  self::assertSame($raw,MarketHistoryCompression::decode(base64_encode($raw),strlen($raw),'base64'));
 }
 public function test_split_does_not_create_false_loss():void{
  $r=HistoricalCorporateActionMath::transition(100,25,4,0,true);
  self::assertEqualsWithDelta(0,$r['total_return'],1e-12);
  self::assertNull(HistoricalCorporateActionMath::transition(100,25,null,null,false)['total_return']);
 }
 public function test_listing_is_not_issuer_country():void{
  $c=IssuerCountryContext::context(['TSM@XNYS'=>['headquarters_country'=>'TW','domicile_country'=>'TW']],'TSM@XNYS');
  self::assertTrue(IssuerCountryContext::matches($c,'headquarters','TW'));
  self::assertFalse(IssuerCountryContext::matches($c,'headquarters','US'));
  self::assertTrue(IssuerCountryContext::matches($c,'listing','US'));
  self::assertTrue(IssuerCountryContext::matches(IssuerCountryContext::context([],'ABC@XNYS'),'headquarters','UNKNOWN'));
 }
 public function test_sec_candidate_does_not_infer_domicile_or_listing():void{
  $raw=json_encode(['fields'=>['cik','name','ticker','exchange'],'data'=>[[1045810,'Example','EX','Nasdaq'],[1045810,'Example','EX2',null]]],JSON_THROW_ON_ERROR);
  $r=\App\Services\OfficialMarketReferenceArchive::normalize('SEC_TICKERS','ALL',$raw);
  self::assertSame('EX@XNAS',$r['rows'][0]['candidate_identity']);
  self::assertSame('SEC:0001045810',$r['rows'][0]['issuer_id']);
  self::assertNull($r['rows'][0]['issuer_country']);
  self::assertNull($r['rows'][1]['candidate_identity']);
  self::assertFalse($r['historical_identity_verified']);
 }
 public function test_twse_notices_preserve_unknown_and_future_terms():void{
  $j=[['Date'=>'1151210','Code'=>'2330','Name'=>'TSMC','Exdividend'=>'息','StockDividendRatio'=>'','SubscriptionRatio'=>'','SubscriptionPricePerShare'=>'','CashDividend'=>'7.000001','SharesOffered'=>'','SharesEmpOwner'=>'','SharesholderOwner'=>'','StockHoldingRatio'=>'']];
  $r=\App\Services\OfficialMarketReferenceArchive::normalize('TWSE_ACTION_NOTICES','ALL',json_encode($j,JSON_THROW_ON_ERROR));
  self::assertSame('2026-12-10',$r['rows'][0]['announced_ex_date']);
  self::assertSame('7.000001',$r['rows'][0]['cash_dividend_reported']);
  self::assertNull($r['rows'][0]['cash_per_old']);
  self::assertFalse($r['corporate_action_coverage_verified']);
  self::assertFalse($r['rows'][0]['executed_verified']);
 }
 public function test_delisting_does_not_infer_zero_terminal_value():void{
  $j=[['DelistingDate'=>'099/03/18','Company'=>'Example','Code'=>'3009']];
  $r=\App\Services\OfficialMarketReferenceArchive::normalize('TWSE_DELISTINGS','ALL',json_encode($j,JSON_THROW_ON_ERROR));
  self::assertSame('2010-03-18',$r['rows'][0]['effective_date']);
  self::assertNull($r['rows'][0]['consideration_cash_per_old']);
  self::assertNull($r['rows'][0]['successor_identity']);
  self::assertFalse($r['historical_identity_verified']);
 }
 public function test_sec_older_index_preserves_filing_date_not_effective_date():void{
  $j=['accessionNumber'=>['0001234567-20-000001'],'filingDate'=>['2020-01-20'],'reportDate'=>['2020-01-18'],'acceptanceDateTime'=>['2020-01-20T12:00:00Z'],'form'=>['25-NSE'],'items'=>[''],'primaryDocument'=>['form25.htm']];
  $r=\App\Services\OfficialMarketReferenceArchive::normalize('SEC_OLDER_SUBMISSIONS','0001234567-001',json_encode($j,JSON_THROW_ON_ERROR));
  self::assertSame('2020-01-20',$r['rows'][0]['filing_date']);
  self::assertSame(['REMOVAL_FILING'],$r['rows'][0]['tags']);
  self::assertNull($r['rows'][0]['effective_date']);
  self::assertNull($r['rows'][0]['consideration_cash_per_old']);
 }
}
