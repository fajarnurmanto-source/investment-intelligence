<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\EconomicEventContinuity;
use App\Services\EconomicEventWarehouse;
use App\Services\ExtendedHistoryQueue;
use App\Services\ExtendedMarketHistory;
use App\Services\SecFundamentalArchive;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UnifiedAutonomousAcquisitionTest extends TestCase{
 use RefreshDatabase;
 private function owner():int{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    return $u->id;
 }
 public function test_sec_queue_requires_known_cik_and_uses_verified_local_before_refresh():void{
    $owner=$this->owner();
    $old=getenv('II_SEC_CONTACT');
    putenv('II_SEC_CONTACT=research@example.com');
    try{
      $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
      $fact=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-02-15'];
      $raw=json_encode(['cik'=>320193,'entityName'=>'Synthetic test only','facts'=>['us-gaap'=>['Revenues'=>['units'=>['USD'=>[$fact]]]]]],JSON_THROW_ON_ERROR);
      Http::preventStrayRequests();
      Http::fake(['https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json'=>fn()=>Http::response($raw,200,['Content-Type'=>'application/json'])]);
      $s=app(ExtendedHistoryQueue::class);
      try{$s->seed($owner,'SEC_FACTS',['9999999999']);self::fail('unknown CIK accepted');}
      catch(\InvalidArgumentException $e){self::assertSame('II_SEC_QUEUE_UNVERIFIED_CIK',$e->getMessage());}
      $archive=app(SecFundamentalArchive::class);
      $archive->importRaw($owner,'320193',$raw);
      self::assertSame(1,$s->seed($owner,'SEC_FACTS',['320193'])['inserted']);
      self::assertSame(0,$s->seed($owner,'SEC_FACTS',['320193'])['inserted']);
      self::assertSame('DISABLED',$s->tick($owner,'SEC_FACTS')['status']);Http::assertNothingSent();
      $s->configure($owner,'SEC_FACTS',true,SecFundamentalArchive::RIGHTS);
      self::assertSame('STORED',$s->tick($owner,'SEC_FACTS')['status']);
      self::assertSame('STORED',DB::table('ii_extended_history_jobs')->where('source','SEC_FACTS')->value('status'));
      Http::assertSentCount(1);
      self::assertSame('COOLDOWN',$s->tick($owner,'SEC_FACTS')['status']);
      $this->travel(8)->days();
      self::assertSame('STORED',$s->tick($owner,'SEC_FACTS')['status']);
      self::assertSame(1,DB::table('ii_sec_fundamental_archives')->count());
      Http::assertSentCount(2);
    }finally{if($old===false)putenv('II_SEC_CONTACT');else putenv('II_SEC_CONTACT='.$old);}
 }
 public function test_bea_requires_initial_pilot_and_preserves_provider_scope():void{
    $owner=$this->owner();
    $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
    $url=EconomicEventWarehouse::SOURCES[EconomicEventWarehouse::BEA][0];
    $raw='<rss version="2.0"><channel><item><title>Fixture gross domestic product</title><link>https://www.bea.gov/news/2025/fixture</link><pubDate>Mon, 03 Feb 2025 10:00:00 GMT</pubDate></item></channel></rss>';
    Http::preventStrayRequests();Http::fake([$url=>fn()=>Http::response($raw)]);
    $s=app(EconomicEventContinuity::class);
    $feeds=array_column($s->configure($owner,true)['feeds'],null,'provider');
    self::assertFalse($feeds[EconomicEventWarehouse::BEA]['eligible_for_schedule']);Http::assertNothingSent();
    $this->artisan('ii:economic-events',['action'=>'acquire','--user'=>$owner,'--source'=>EconomicEventWarehouse::BEA])->assertExitCode(0);
    $feeds=array_column($s->status($owner)['feeds'],null,'provider');
    self::assertTrue($feeds[EconomicEventWarehouse::BEA]['eligible_for_schedule']);
    $p=json_decode(DB::table('ii_economic_event_versions')->where('provider',EconomicEventWarehouse::BEA)->value('payload'),true,16,JSON_THROW_ON_ERROR);
    self::assertNull($p['actual']);self::assertNull($p['consensus']);Http::assertSentCount(1);
    try{EconomicEventWarehouse::parse(EconomicEventWarehouse::BEA,str_replace('www.bea.gov','www.bls.gov',$raw));self::fail('cross-provider URL accepted');}
    catch(\InvalidArgumentException $e){self::assertSame('II_ECON_ITEM',$e->getMessage());}
 }
 public function test_historical_provider_cost_stop_is_not_bypassed_by_switching_series():void{
    $owner=$this->owner();
    DB::table('ii_market_history_runs')->insert(['user_id'=>$owner,'source'=>'FRED','identity'=>'DGS10','status'=>'BLOCKED_COST','next_at'=>null]);
    Http::preventStrayRequests();Http::fake([]);
    $r=app(ExtendedMarketHistory::class)->acquire($owner,'FRED','DCOILWTICO');
    self::assertSame('BLOCKED_COST',$r['status']);self::assertSame(0,$r['requests']);Http::assertNothingSent();
 }
}
