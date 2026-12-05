<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\NewsSourceDiscovery;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class NewsSourceDiscoveryTest extends TestCase{
 use RefreshDatabase;
 public function test_directory_only_discovery_no_candidate_fetch_and_persistent_cost_stop():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $html='<!DOCTYPE html><html><body><a href="https://globalvoices.org/-/world/east-asia/indonesia/">Indonesia</a><a href="/-/world/east-asia/indonesia/">Duplicate</a><a href="https://globalvoices.org/-/world/east-asia/japan/feed/">Japan RSS</a><a href="http://127.0.0.1/feed/">private</a><a href="https://globalvoices.org.evil.example/feed/">host</a><a href="https://globalvoices.org/-/world/../feed/">traversal</a><a href="https://globalvoices.org/-/world/east-asia/taiwan/?token=x">query</a></body></html>';
  Http::preventStrayRequests();Http::fake([NewsSourceDiscovery::DIRECTORY=>Http::sequence()->push($html)->push('',402)]);
  $s=app(NewsSourceDiscovery::class);
  self::assertSame('DISABLED',$s->tick($u->id)['status']);Http::assertNothingSent();
  $s->configure($u->id,true);
  self::assertSame('STORED',$s->tick($u->id)['status']);
  $r=$s->status($u->id);
  self::assertSame(2,$r['candidate_count']);self::assertSame('METADATA_HASH_VERIFIED',$r['integrity']);
  self::assertFalse($r['candidate_fetch_authorized']);self::assertSame('COOLDOWN',$s->tick($u->id)['status']);
  foreach($r['candidates'] as $candidate){
    self::assertFalse($candidate['fetch_authorized']);
    try{(new ZeroCostAcquisitionPolicy())->assertAllowed(new \GuzzleHttp\Psr7\Request('GET',$candidate['url']));self::fail('Candidate automatically admitted');}
    catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  }
  Http::assertSentCount(1);
  $this->travel(8)->days();
  self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);
  $s->configure($u->id,false);$s->configure($u->id,true);
  $this->travel(2)->days();self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);Http::assertSentCount(2);
  self::assertSame(2,$s->status($u->id)['candidate_count']);
  DB::table('ii_news_discovery_snapshots')->update(['payload'=>'[]']);
  $this->expectExceptionMessage('II_DISCOVERY_INTEGRITY');$s->status($u->id);
 }
}
