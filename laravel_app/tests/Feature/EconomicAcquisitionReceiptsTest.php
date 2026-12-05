<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\EconomicEventWarehouse;
use App\Services\EconomicEventContinuity;
use App\Services\EconomicAcquisitionReceipts;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EconomicAcquisitionReceiptsTest extends TestCase{
 use RefreshDatabase;
 public function test_manual_and_scheduled_entrypoints_are_distinguished_and_batch_parity_checked():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04 12:00:00','UTC'));
  $xml='<rss version="2.0"><channel><item><title>Fixture monetary notice</title><link>https://www.federalreserve.gov/newsevents/fixture.htm</link><pubDate>Mon, 03 Feb 2025 12:00:00 GMT</pubDate></item></channel></rss>';
  Http::preventStrayRequests();Http::fake([
   EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>fn()=>Http::response($xml),
   EconomicEventWarehouse::SOURCES['BLS_CPI'][0]=>fn()=>Http::response('',402),
   EconomicEventWarehouse::SOURCES['BLS_EMPLOYMENT'][0]=>fn()=>Http::response('',402)
  ]);
  $s=app(EconomicEventContinuity::class);$s->configure($u->id,true);
  $warehouse=app(EconomicEventWarehouse::class);
  self::assertSame('STORED',$warehouse->acquire($u->id,'FED_MONETARY')['status']);
  $activation=DB::table('ii_economic_continuity_policies')->where('user_id',$u->id)->value('updated_at');
  $receipts=app(EconomicAcquisitionReceipts::class);
  self::assertNull($receipts->latestScheduled($u->id,'FED_MONETARY',$activation));
  self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);
  self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);
  self::assertSame(1,DB::table('ii_economic_acquisition_receipts')->count());
  $this->travel(7)->hours();
  $this->artisan('ii:economic-continuity',['action'=>'scheduled'])->assertExitCode(0);
  $r=$receipts->latestScheduled($u->id,'FED_MONETARY',$activation);
  self::assertSame('VERIFIED_BATCH',$r['integrity']);
  self::assertSame('SCHEDULED_COMMAND',$r['entrypoint']);
  self::assertFalse($r['os_scheduler_attested']);
  self::assertSame(1,$r['observations']);self::assertSame(0,$r['inserted']);
  self::assertSame(hash('sha256',$xml),$r['feed_sha256']);
  self::assertSame(2,DB::table('ii_economic_acquisition_receipts')->count());
  self::assertSame(1,DB::table('ii_economic_event_versions')->count());
  Http::assertSentCount(4);
  DB::table('ii_temporal_observations')->where('domain','ECONOMIC')->where('observed_at',$r['observed_at'])->delete();
  self::assertSame('REVIEW_REQUIRED',$receipts->latestScheduled($u->id,'FED_MONETARY',$activation)['integrity']);
 }
}
