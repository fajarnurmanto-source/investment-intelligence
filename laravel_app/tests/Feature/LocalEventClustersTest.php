<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\EconomicEventWarehouse;
use App\Services\LocalEventClusters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class LocalEventClustersTest extends TestCase{
 use RefreshDatabase;
 public function test_local_grouping_cutoff_direction_and_integrity():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04 12:00:00','UTC'));
  $titles=['Central bank holds policy rate at 5 percent','Central bank holds policy rate at 5 percent today','Central bank cuts policy rate at 4 percent'];
  $xml='<rss version="2.0"><channel>';
  foreach($titles as $i=>$title)$xml.='<item><title>'.$title.'</title><link>https://www.federalreserve.gov/newsevents/fixture'.$i.'.htm</link><pubDate>Tue, 04 Feb 2025 10:00:00 GMT</pubDate></item>';
  $xml.='</channel></rss>';
  Http::preventStrayRequests();Http::fake([EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>Http::response($xml)]);
  self::assertSame('STORED',app(EconomicEventWarehouse::class)->acquire($u->id,'FED_MONETARY')['status']);
  $s=app(LocalEventClusters::class);
  self::assertSame('NO_LOCAL_NOTICES',$s->report($u->id,'2025-02-04')['status']);
  $this->travel(1)->days();
  $r=$s->report($u->id,'2025-02-05');
  self::assertSame('LOCAL_HEADLINE_GROUPS_RESEARCH_ONLY',$r['status']);
  self::assertSame(3,$r['publications']);self::assertCount(2,$r['clusters']);
  self::assertSame(2,$r['clusters'][0]['publication_count']);self::assertSame(1,$r['clusters'][0]['distinct_host_count']);
  self::assertNull($r['clusters'][0]['independent_origin_count']);self::assertFalse($r['predictive_admitted']);
  self::assertSame($r,$s->report($u->id,'2025-02-05'));
  DB::table('ii_economic_event_versions')->where('title',$titles[0])->update(['title'=>'tampered']);
  self::assertSame('HOLD_EVIDENCE_REVIEW',$s->report($u->id,'2025-02-05')['status']);
  Http::assertSentCount(1);
  $other=User::factory()->create(['ii_research_role'=>'analyst']);
  $this->expectExceptionMessage('II_EVENT_CLUSTER_OWNER');$s->report($other->id,'2025-02-05');
 }
}
