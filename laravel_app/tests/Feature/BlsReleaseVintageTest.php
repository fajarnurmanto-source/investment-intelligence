<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\BlsCpiReleaseSource;
use App\Services\ExtendedMarketHistory;
use App\Services\UnifiedHistoricalMarketData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BlsReleaseVintageTest extends TestCase {
 use RefreshDatabase;
 private function owner():User {
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $u;
 }
 public function test_exact_release_scope_cutoff_and_local_reuse():void {
  $u=$this->owner();$d='2025-02-12';$url=BlsCpiReleaseSource::url($d);
  $raw='<html><body><pre>Transmission of material in this release is embargoed until 8:30 a.m. (ET) Wednesday, February 12, 2025 USDL-25-9999 CONSUMER PRICE INDEX - JANUARY 2025 The Consumer Price Index for All Urban Consumers (CPI-U) increased 0.6 percent on a seasonally adjusted basis in January, after rising 0.4 percent in December. Over the last 12 months, the all items index increased 3.1 percent before seasonal adjustment.</pre></body></html>';
  Http::preventStrayRequests();Http::fake([$url=>Http::response($raw,200)]);
  $s=app(ExtendedMarketHistory::class);$h=app(UnifiedHistoricalMarketData::class);
  self::assertSame('STORED',$s->acquire($u->id,'BLS_CPI_RELEASE',$d)['status']);
  self::assertSame('ALREADY_STORED',$s->acquire($u->id,'BLS_CPI_RELEASE',$d)['status']);
  self::assertSame('NOT_YET_RELEASED',$h->releaseVintage($u->id,$d,$d)['status']);
  $r=$h->releaseVintage($u->id,$d,'2025-02-13');
  self::assertSame('RESEARCH_ONLY',$r['status']);self::assertSame(0.6,$r['rows'][0]['cpi_u_mom_sa_pct']);
  self::assertSame('2025-02-12 13:30:00',$r['rows'][0]['published_at']);
  self::assertFalse($r['publication_vintage_verified']);self::assertFalse($r['predictive_admitted']);
  self::assertSame('NO_LOCAL_RELEASE',$h->releaseVintage($u->id,'2025-03-12','2025-03-13')['status']);
  Http::assertSentCount(1);
  $this->expectExceptionMessage('II_BLS_RELEASE_IDENTITY');
  BlsCpiReleaseSource::normalize('2025-03-12',$raw);
 }
 public function test_publication_archive_cost_stop_applies_to_other_dates():void {
  $u=$this->owner();$d='2025-02-12';Http::preventStrayRequests();Http::fake([BlsCpiReleaseSource::url($d)=>Http::response('',402)]);
  $s=app(ExtendedMarketHistory::class);
  self::assertSame('BLOCKED_COST',$s->acquire($u->id,'BLS_CPI_RELEASE',$d)['status']);
  $this->travel(3)->days();
  self::assertSame(0,$s->acquire($u->id,'BLS_CPI_RELEASE','2025-03-12')['requests']);
  Http::assertSentCount(1);
 }
}
