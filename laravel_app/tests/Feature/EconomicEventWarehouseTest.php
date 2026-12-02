<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\EconomicEventWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class EconomicEventWarehouseTest extends TestCase
{
 use RefreshDatabase;
 public function test_acquire_and_cooldown_and_local_read():void {
  $user=User::factory()->create();$user->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$user->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $url=EconomicEventWarehouse::SOURCES['FED_MONETARY'][0];
  $xml='<rss version="2.0"><channel><item><title>Test release</title><link>https://www.federalreserve.gov/newsevents/test.htm</link><pubDate>Mon, 01 Jan 2024 12:00:00 GMT</pubDate></item></channel></rss>';
  Http::preventStrayRequests();Http::fake([$url=>Http::response($xml,200)]);
  $s=app(EconomicEventWarehouse::class);
  self::assertSame('STORED',$s->acquire($user->id,'FED_MONETARY')['status']);
  self::assertSame('COOLDOWN',$s->acquire($user->id,'FED_MONETARY')['status']);
  $read=$s->read($user->id);self::assertCount(1,$read['events']);
  self::assertNull(json_decode($read['events'][0]->payload,true)['consensus']);
  Http::assertSentCount(1);
  $this->travel(7)->hours();
  self::assertSame(0,$s->acquire($user->id,'FED_MONETARY')['inserted']);
  self::assertCount(1,$s->read($user->id)['events']);
 }
 public function test_dtd_rejected():void {
  $this->expectException(\InvalidArgumentException::class);
  EconomicEventWarehouse::parse('FED_MONETARY','<!DOCTYPE rss [<!ENTITY x SYSTEM "file:///etc/passwd">]><rss/>');
 }
}
