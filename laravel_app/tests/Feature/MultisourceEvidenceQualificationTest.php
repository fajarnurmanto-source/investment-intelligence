<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\NewsSourceDiscovery;
use App\Services\NewsCandidateQualification;
use App\Services\ZeroCostAcquisitionPolicy;
use App\Services\EconomicEventWarehouse;
use App\Services\LocalEventClusters;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class MultisourceEvidenceQualificationTest extends TestCase{
 use RefreshDatabase;
 private function owner():int{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $u->id;
 }
 public function test_cross_publisher_matches_are_review_cues_not_confirmed_claims():void{
  $owner=$this->owner();
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04 12:00:00','UTC'));
  $title='Central bank holds policy rate at 5 percent today';
  $rss=fn($title,$link,$author='')=>'<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item><title>'.$title.'</title><link>'.$link.'</link><pubDate>Tue, 04 Feb 2025 10:00:00 GMT</pubDate><dc:creator>'.$author.'</dc:creator></item></channel></rss>';
  Http::preventStrayRequests();Http::fake([
   EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>fn()=>Http::response($rss($title,'https://www.federalreserve.gov/newsevents/fixture.htm')),
   EconomicEventWarehouse::SOURCES['GLOBAL_VOICES'][0]=>fn()=>Http::response($rss($title,'https://globalvoices.org/2025/02/04/fixture/','Fixture Author')),
   EconomicEventWarehouse::SOURCES['BLS_CPI'][0]=>fn()=>Http::response($rss('Central bank cuts policy rate at 4 percent today','https://www.bls.gov/fixture.htm'))
  ]);
  $w=app(EconomicEventWarehouse::class);
  foreach(['FED_MONETARY','GLOBAL_VOICES','BLS_CPI'] as $p)self::assertSame('STORED',$w->acquire($owner,$p)['status']);
  $s=app(LocalEventClusters::class);
  self::assertSame('NO_LOCAL_NOTICES',$s->report($owner,'2025-02-04')['status']);
  $this->travel(1)->days();
  $r=$s->report($owner,'2025-02-05');
  self::assertCount(2,$r['clusters']);
  $c=$r['clusters'][0];self::assertSame(2,$c['publisher_family_count']);
  self::assertSame('MULTI_PUBLISHER_HEADLINE_MATCH_REVIEW',$c['corroboration_status']);
  self::assertFalse($c['claim_confirmed']);self::assertFalse($c['origin_independence_verified']);
  self::assertNull($c['independent_origin_count']);self::assertFalse($r['predictive_admitted']);
  Http::assertSentCount(3);
 }
 public function test_qualification_does_not_fetch_or_admit_discovered_links():void{
  $owner=$this->owner();
  $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $html='<html><a href="https://globalvoices.org/feed/">Main feed</a><a href="/-/world/east-asia/indonesia/">Indonesia</a><a href="/-/world/east-asia/japan/feed/">Japan RSS</a></html>';
  Http::preventStrayRequests();Http::fake([NewsSourceDiscovery::DIRECTORY=>fn()=>Http::response($html)]);
  $d=app(NewsSourceDiscovery::class);$d->configure($owner,true);
  self::assertSame('STORED',$d->tick($owner)['status']);
  $r=app(NewsCandidateQualification::class)->inspect($owner);
  self::assertSame('LOCAL_QUALIFICATION_COMPLETE',$r['status']);
  self::assertSame(3,$r['candidate_count']);
  self::assertSame(1,$r['decisions']['CATEGORY_NOT_FEED']);
  self::assertSame(1,$r['decisions']['HOLD_ENDPOINT_RIGHTS_AND_COST_REVIEW']);
  self::assertSame(1,$r['decisions']['HOLD_REAL_DATA_QUALIFICATION']);
  self::assertFalse($r['new_acquisition_authorized']);Http::assertSentCount(1);
 }
}
