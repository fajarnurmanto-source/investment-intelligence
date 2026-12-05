<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\EconomicEventWarehouse;
use App\Services\EconomicEventContinuity;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class IndependentNewsPilotTest extends TestCase{
 use RefreshDatabase;
 private function xml(string $link='https://globalvoices.org/2025/01/02/fixture/',string $author='Fixture Author'):string{
  return '<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item><title>Fixture international economic news</title><link>'.$link.'</link><pubDate>Thu, 02 Jan 2025 10:00:00 GMT</pubDate><dc:creator>'.$author.'</dc:creator><description>NOT STORED</description></item></channel></rss>';
 }
 public function test_attributed_metadata_only_and_scheduler_requires_first_stored_pilot():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  Http::preventStrayRequests();
  $source=EconomicEventWarehouse::INDEPENDENT;$url=EconomicEventWarehouse::SOURCES[$source][0];
  Http::fake([$url=>fn()=>Http::response($this->xml())]);
  $continuity=app(EconomicEventContinuity::class);
  $before=array_column($continuity->configure($u->id,true)['feeds'],null,'provider');
  self::assertFalse($before[$source]['eligible_for_schedule']);Http::assertNothingSent();
  $s=app(EconomicEventWarehouse::class);
  self::assertSame('STORED',$s->acquire($u->id,$source)['status']);
  $row=DB::table('ii_economic_event_versions')->where('provider',$source)->first();
  $p=json_decode($row->payload,true,16,JSON_THROW_ON_ERROR);
  self::assertSame('Fixture Author',$p['author']);self::assertSame('Global Voices',$p['publisher']);self::assertSame('LOCAL_HEADLINE_METADATA_ONLY_NO_TRAINING',$p['usage_scope']);
  self::assertStringNotContainsString('NOT STORED',$row->payload);
  $after=array_column($continuity->status($u->id)['feeds'],null,'provider');
  self::assertTrue($after[$source]['eligible_for_schedule']);Http::assertSentCount(1);
  foreach([$this->xml('https://blsmon1.bls.gov/2025/01/02/fixture/'),$this->xml('https://globalvoices.org/2025/01/02/fixture/','')] as $bad){
   try{EconomicEventWarehouse::parse($source,$bad);self::fail('invalid independent metadata accepted');}
   catch(\InvalidArgumentException $ex){self::assertStringStartsWith('II_ECON_',$ex->getMessage());}
  }
 }
}
