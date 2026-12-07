<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\TwseResearchContinuity;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseResearchContinuityTest extends TestCase {
 use RefreshDatabase;
 public function test_opt_in_collects_real_cutoff_fixtures_once_per_distinct_anchor():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 12:00:00','UTC'));
  $store=app(GlobalResearchWarehouse::class);
  $fixture=function(string $date){return json_encode(array_map(fn($code)=>['Date'=>$date,'Code'=>$code,'Name'=>'Fixture '.$code,'OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'],['2330','0050']),JSON_THROW_ON_ERROR);};
  $store->storeTwse($u->id,$fixture('20250131'));
  $s=app(TwseResearchContinuity::class);
  self::assertSame('DISABLED',$s->collect($u->id)['status']);
  $s->enable($u->id,'2330@XTAI','0050@XTAI');
  self::assertSame('HOLD_DAILY_EVIDENCE',$s->collect($u->id)['status']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-02 12:00:00','UTC'));
  $r=$s->collect($u->id);self::assertSame('HOLD_INSUFFICIENT_OBSERVATIONS',$r['protocol_status']);
  self::assertSame($r['snapshot_ids'],$s->collect($u->id)['snapshot_ids']);
  self::assertDatabaseCount('ii_pit_feature_snapshots',2);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-03 12:00:00','UTC'));
  self::assertSame('UNCHANGED_MARKET_ANCHOR',$s->collect($u->id)['status']);
  $store->storeTwse($u->id,$fixture('20250203'));
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04 12:00:00','UTC'));
  self::assertSame(2,$s->collect($u->id)['daily_observations']);
  self::assertDatabaseCount('ii_pit_feature_snapshots',4);
  self::assertDatabaseCount('ii_validation_protocols',0);
  // Supply a mature comparable pair; only the existing enabled plan is needed.
  for($i=0;$i<20;$i++)$store->storeTwse($u->id,$fixture((new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Ymd')));
  $store->storeTwse($u->id,$fixture('20250204'));
  $this->travel(1)->days();
  $r=$s->collect($u->id);
  self::assertSame('PROSPECTIVE_PROTOCOL_AVAILABLE',$r['status']);
  self::assertSame('ENABLED',$r['shadow_collection']['status']);
  self::assertDatabaseCount('ii_shadow_continuity_policies',1);
  app(\App\Services\ShadowResearchContinuity::class)->configure($u->id,$r['protocol_id'],false);
  self::assertSame('DISABLED',$s->collect($u->id)['shadow_collection']['status']);
  $s->disable($u->id);self::assertSame('DISABLED',$s->collect($u->id)['status']);
  Http::assertNothingSent();
 }
}
