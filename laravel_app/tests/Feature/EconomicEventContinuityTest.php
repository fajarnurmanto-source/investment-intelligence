<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\EconomicEventContinuity;
use App\Services\EconomicEventWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EconomicEventContinuityTest extends TestCase{
 use RefreshDatabase;
 public function test_opt_in_one_due_feed_per_tick_and_persistent_cost_stop():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();
  $xml='<rss version="2.0"><channel><item><title>Fixture monetary notice</title><link>https://www.federalreserve.gov/newsevents/fixture.htm</link><pubDate>Mon, 01 Jan 2024 12:00:00 GMT</pubDate></item></channel></rss>';
  Http::fake([
   EconomicEventWarehouse::SOURCES['BLS_CPI'][0]=>Http::response('',402),
   EconomicEventWarehouse::SOURCES['BLS_EMPLOYMENT'][0]=>Http::response('',429),
   EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>fn()=>Http::response($xml,200)
  ]);
  $s=app(EconomicEventContinuity::class);
  self::assertSame('DISABLED',$s->tick($u->id)['status']);Http::assertNothingSent();
  $s->configure($u->id,true);
  self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);Http::assertSentCount(1);
  self::assertSame('WAIT_QUOTA',$s->tick($u->id)['status']);Http::assertSentCount(2);
  self::assertSame('STORED',$s->tick($u->id)['status']);Http::assertSentCount(3);
  self::assertSame('NO_ELIGIBLE_FEED',$s->tick($u->id)['status']);
  self::assertSame(1,DB::table('ii_economic_event_versions')->count());
  self::assertSame('ENABLED',$s->status($u->id)['status']);Http::assertSentCount(3);
  $s->configure($u->id,false);$this->travel(2)->days();
  self::assertSame('DISABLED',$s->tick($u->id)['status']);
  $s->configure($u->id,true);
  $second=$s->tick($u->id);
  self::assertSame('FED_MONETARY',$second['provider']);
  self::assertSame('STORED',$second['status']);
  self::assertSame(0,$second['inserted']);
  self::assertSame('BLOCKED_COST',DB::table('ii_economic_feed_runs')->where('provider','BLS_CPI')->value('status'));
  self::assertSame(1,DB::table('ii_economic_event_versions')->count());
  Http::assertSentCount(4);
  $other=User::factory()->create(['ii_research_role'=>'analyst']);
  $this->expectExceptionMessage('II_ECON_CONTINUITY_OWNER');$s->configure($other->id,true);
 }
}
