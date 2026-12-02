<?php
namespace Tests\Unit;
use App\Services\SecValuationReadiness;
use PHPUnit\Framework\TestCase;
final class SecValuationReadinessTest extends TestCase {
 public function test_adjusted_price_never_admitted_and_future_or_same_day_filings_excluded():void {
  $f=['cik'=>'0000320193','origin'=>'SEC_OFFICIAL_API','filings'=>[
   ['period_end'=>'2022-09-30','filed'=>'2023-01-01','accession'=>'a'],
   ['period_end'=>'2023-09-30','filed'=>'2024-01-01','accession'=>'b'],
   ['period_end'=>'2024-09-30','filed'=>'2025-01-01','accession'=>'c']]];
  $p=['identity'=>'AAPL@XNAS','currency'=>'USD','source_price_basis'=>'split_and_dividend_adjusted','identity_verified'=>false,'calendar_verified'=>false,'insight'=>['last_date'=>'2024-01-01']];
  $r=SecValuationReadiness::assess($f,$p,'AAPL@XNAS');
  self::assertSame('2022-09-30',$r['candidate_filing']['period_end']);
  self::assertContains('PRICE_BASIS_NOT_RAW',$r['reasons']);self::assertNull($r['pe_ratio']);
  self::assertFalse($r['valuation_admitted']);self::assertSame(0,$r['requests']);
 }
 public function test_missing_inputs_do_not_generate_valuation():void {
  $r=SecValuationReadiness::assess(null,null,null);
  self::assertContains('FUNDAMENTAL_ARCHIVE_MISSING',$r['reasons']);
  self::assertContains('HISTORICAL_PRICE_MISSING',$r['reasons']);
  self::assertNull($r['candidate_filing']);self::assertFalse($r['trading_authorized']);
 }
}
