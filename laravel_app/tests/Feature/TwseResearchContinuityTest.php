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
  $first=app(\App\Services\ProspectiveValidationProtocol::class)->read($u->id,$r['protocol_id']);
  self::assertSame(364,(new \DateTimeImmutable($first['holdout_start']))->diff(new \DateTimeImmutable($first['holdout_end']))->days);
  app(\App\Services\ShadowResearchContinuity::class)->configure($u->id,$r['protocol_id'],false);
  self::assertSame('DISABLED',$s->collect($u->id)['shadow_collection']['status']);
  // Expire the first cycle, refresh a comparable local window and
  // verify disabled collection cannot be bypassed by a new protocol.
  $this->travelTo(\Carbon\CarbonImmutable::parse($first['holdout_end'].' 12:00:00','UTC')->addDays(2));
  for($i=21;$i>=1;$i--)$store->storeTwse($u->id,$fixture(now('UTC')->subDays($i)->format('Ymd')));
  $this->travel(1)->days();
  self::assertSame('PROSPECTIVE_COLLECTION_DISABLED',$s->collect($u->id)['status']);
  self::assertDatabaseCount('ii_validation_protocols',1);
  // Explicit owner reactivation is represented by the existing enabled
  // policy in this fixture (configure intentionally rejects expired windows).
  DB::table('ii_shadow_continuity_policies')->where('protocol_id',$first['id'])->update(['enabled'=>true]);
  $next=$s->collect($u->id);
  self::assertSame('PROSPECTIVE_PROTOCOL_AVAILABLE',$next['status']);
  self::assertSame($first['id'],$next['previous_protocol_id']);
  self::assertNotSame($first['id'],$next['protocol_id']);
  self::assertDatabaseCount('ii_validation_protocols',2);
  self::assertSame($next['protocol_id'],$s->collect($u->id)['protocol_id']);
  $old=app(\App\Services\ProspectiveValidationProtocol::class)->read($u->id,$first['id']);
  self::assertSame($first['protocol_sha256'],$old['protocol_sha256']);
  $series=app(\App\Services\UnifiedFactorResearch::class)->prospectiveRegression($u->id,$next['protocol_id'],true);
  self::assertSame([$first['id'],$next['protocol_id']],$series['protocol_series']);
  self::assertSame('INSUFFICIENT_MATURED_MATCHED_SAMPLE',$series['status']);
  $s->disable($u->id);self::assertSame('DISABLED',$s->collect($u->id)['status']);
  Http::assertNothingSent();
 }
}
