<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\PointInTimeFeatureStore;
use App\Services\ProspectiveValidationProtocol;
use App\Services\ShadowResearchContinuity;
use App\Services\ShadowOutcomeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class ShadowResearchContinuityTest extends TestCase{
 use RefreshDatabase;
 private function daily(int $owner,string $date,int $price):void{
  $rows=[];
  foreach(['2330','2317'] as $code)$rows[]=['Date'=>str_replace('-','',$date),'Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>(string)$price,'HighestPrice'=>(string)($price+1),'LowestPrice'=>(string)($price-1),'ClosingPrice'=>(string)$price,'TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($owner,json_encode($rows,JSON_THROW_ON_ERROR));
 }
 public function test_opt_in_current_pair_and_exact_outcome_no_forecasts_or_backdating():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);$owner=$u->id;
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$owner,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 12:00:00','UTC'));
  for($i=0;$i<21;$i++)$this->daily($owner,(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Y-m-d'),100+$i);
  $this->travel(1)->days();$store=app(PointInTimeFeatureStore::class);
  $pair=fn($to,$day)=>array_map(fn($code)=>$store->build($owner,$code.'@XTAI','TWSE_DAILY','2025-01-01',$to,$day),['2330','2317']);
  [$a,$b]=$pair('2025-01-21','2025-02-02');
  $p=app(ProspectiveValidationProtocol::class)->register($owner,$a['id'],$b['id'],'2025-02-04','2025-03-06');$id=$p['id'];
  DB::table('ii_twse_research_plans')->insert(['user_id'=>$owner,'target'=>'2330@XTAI','proxy'=>'2317@XTAI','enabled'=>true,'created_at'=>now(),'updated_at'=>now()]);
  $s=app(ShadowResearchContinuity::class);self::assertSame('DISABLED',$s->tick($owner,$id)['status']);
  $s->configure($owner,$id,true);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-03 12:00:00','UTC'));
  $this->daily($owner,'2025-02-03',120);
  $this->travel(1)->days();[$x,$y]=$pair('2025-02-03','2025-02-04');
  $this->artisan('ii:shadow-continuity',['action'=>'scheduled'])->assertSuccessful();
  $r=app(ShadowOutcomeLedger::class)->report($owner,$id);
  self::assertSame(1,$r['issued']);self::assertSame('2025-02-11',$r['issues'][0]['planned_outcome_date']);
  self::assertSame(1,$r['paired_context_issues']);
  self::assertCount(2,$r['issues'][0]['research_contexts']);
  self::assertSame($x['id'],$r['issues'][0]['research_contexts'][0]['snapshot_id']);
  self::assertSame($y['id'],$r['issues'][0]['research_contexts'][1]['snapshot_id']);
  self::assertNull($r['issues'][0]['forecast']);self::assertSame(0,$r['actual_forecasts']);
  self::assertNull($s->tick($owner,$id)['issued_id']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-11 12:00:00','UTC'));
  $this->daily($owner,'2025-02-11',132);
  self::assertSame(0,$s->tick($owner,$id)['matured']);
  $this->travel(1)->days();$v=$s->tick($owner,$id);
  self::assertSame(1,$v['matured']);self::assertSame(0,$v['pending']);self::assertFalse($v['learning_authorized']);
  $r=app(ShadowOutcomeLedger::class)->report($owner,$id);self::assertSame(10.0,$r['outcomes'][0]['raw_close_change_pct']);
  self::assertSame(1,$r['paired_price_outcomes']);
  self::assertSame(10.0,$r['outcomes'][0]['benchmark_raw_close_change_pct']);
  self::assertSame(0.0,$r['outcomes'][0]['raw_excess_change_pp']);
  self::assertDatabaseCount('ii_pit_outcome_labels',2);
  self::assertNull($r['mae']);self::assertSame('NOT_MEASURABLE_NO_ADMITTED_PREDICTIONS',$r['drift']);
  self::assertSame([],$s->tick($owner,$id)['matured_ids']);
  $s->configure($owner,$id,false);self::assertSame('DISABLED',$s->enrollLocalResearch($owner,$id)['status']);self::assertSame('DISABLED',$s->tick($owner,$id)['status']);
  self::assertDatabaseCount('ii_shadow_decision_events',2);Http::assertNothingSent();
 }
}
