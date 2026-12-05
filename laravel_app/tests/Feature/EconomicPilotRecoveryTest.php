<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\EconomicEventWarehouse;
use App\Services\EconomicEventContinuity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EconomicPilotRecoveryTest extends TestCase{
 use RefreshDatabase;
 public function test_bea_attempted_pilot_retries_after_cooldown_then_contains_repeated_failure():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2026-01-02 12:00:00','UTC'));
    $s=app(EconomicEventContinuity::class);
    $s->configure($u->id,true);
    foreach(['BLS_CPI','BLS_EMPLOYMENT','FED_MONETARY'] as $p){
        DB::table('ii_economic_feed_runs')->insert(['user_id'=>$u->id,'provider'=>$p,'status'=>'BLOCKED_COST','inserted'=>0,'next_at'=>now('UTC')->addDay()]);
    }
    $bea=EconomicEventWarehouse::BEA;
    $url=EconomicEventWarehouse::SOURCES[$bea][0];
    Http::preventStrayRequests();Http::fake([$url=>fn()=>Http::response('<html>not RSS</html>')]);
    self::assertSame('NO_ELIGIBLE_FEED',$s->tick($u->id)['status']);Http::assertNothingSent();
    $r=app(EconomicEventWarehouse::class)->acquire($u->id,$bea);
    self::assertSame('RETRY',$r['status']);self::assertSame('II_ECON_XML',$r['reason']);
    $f=array_column($s->status($u->id)['feeds'],null,'provider')[$bea];
    self::assertFalse($f['eligible_for_schedule']);self::assertTrue($f['pilot_retry_eligible']);
    self::assertSame(1,$f['consecutive_failures']);self::assertSame('NO_ELIGIBLE_FEED',$s->tick($u->id)['status']);
    $this->travel(25)->hours();self::assertSame('RETRY',$s->tick($u->id)['status']);
    $this->travel(25)->hours();self::assertSame('RETRY',$s->tick($u->id)['status']);
    $this->travel(25)->hours();self::assertSame('NO_ELIGIBLE_FEED',$s->tick($u->id)['status']);
    self::assertFalse(array_column($s->status($u->id)['feeds'],null,'provider')[$bea]['pilot_retry_eligible']);
    Http::assertSentCount(3);
    self::assertSame(0,DB::table('ii_economic_event_versions')->count());
 }
 public function test_legacy_retry_can_recover_without_backdated_failure_count():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $bea=EconomicEventWarehouse::BEA;
    $s=app(EconomicEventContinuity::class);$s->configure($u->id,true);
    foreach(['BLS_CPI','BLS_EMPLOYMENT','FED_MONETARY'] as $p){
        DB::table('ii_economic_feed_runs')->insert(['user_id'=>$u->id,'provider'=>$p,'status'=>'BLOCKED_COST','inserted'=>0,'next_at'=>now('UTC')->addDay()]);
    }
    DB::table('ii_economic_feed_runs')->insert(['user_id'=>$u->id,'provider'=>$bea,'status'=>'RETRY','inserted'=>0,'next_at'=>now('UTC')->subMinute()]);
    $xml='<rss version="2.0"><channel><item><title>Fixture GDP notice</title><link>https://www.bea.gov/news/2025/fixture</link><pubDate>Mon, 03 Feb 2025 10:00:00 GMT</pubDate></item></channel></rss>';
    Http::preventStrayRequests();Http::fake([EconomicEventWarehouse::SOURCES[$bea][0]=>fn()=>Http::response($xml)]);
    self::assertSame('STORED',$s->tick($u->id,'SCHEDULED_COMMAND')['status']);
    $f=array_column($s->status($u->id)['feeds'],null,'provider')[$bea];
    self::assertTrue($f['eligible_for_schedule']);self::assertFalse($f['pilot_retry_eligible']);
    self::assertSame(0,$f['consecutive_failures']);self::assertNull($f['last_reason']);
    self::assertSame('VERIFIED_BATCH',$f['latest_scheduled_receipt']['integrity']);Http::assertSentCount(1);
 }
}
