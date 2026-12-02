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
}
