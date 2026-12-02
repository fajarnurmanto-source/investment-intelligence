<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\PointInTimeFeatureStore;
use App\Services\GlobalResearchWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PointInTimeFeatureStoreTest extends TestCase {
 use RefreshDatabase;
 private function owner():User{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();return $u;
 }
 private function daily(int $owner,string $day,int $close):void{
  $raw=json_encode([['Date'=>str_replace('-','',$day),'Code'=>'2330','Name'=>'TSMC','OpeningPrice'=>(string)$close,'HighestPrice'=>(string)($close+1),'LowestPrice'=>(string)($close-1),'ClosingPrice'=>(string)$close,'TradeVolume'=>'1000']]);
  app(GlobalResearchWarehouse::class)->storeTwse($owner,$raw);
 }
 public function test_cutoff_snapshot_and_mature_label_are_immutable_and_separate():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $this->daily($u->id,'2025-01-31',100);
  $this->travel(1)->days();
  $s=app(PointInTimeFeatureStore::class);
  $p=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-02');
  self::assertSame(100.0,$p['market']['anchor']['close']);
  self::assertNull($p['market']['values']['close_change_5_observations_pct']);
  self::assertFalse($p['model_training_admitted']);self::assertNull($p['fundamental']['values']['revenue_usd']);
  self::assertSame($p['id'],$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-02')['id']);
  self::assertDatabaseCount('ii_pit_feature_snapshots',1);self::assertDatabaseCount('ii_pit_outcome_labels',0);
  try{$s->label($u->id,$p['id'],'2025-02-03','2025-02-02');self::fail('Premature label');}catch(\InvalidArgumentException $e){self::assertSame('II_LABEL_NOT_MATURE_OR_ANCHOR_MISSING',$e->getMessage());}
  $this->travel(2)->days();$this->daily($u->id,'2025-02-03',110);$this->travel(1)->days();
  $label=$s->label($u->id,$p['id'],'2025-02-03','2025-02-05');
  self::assertSame(10.0,$label['raw_close_change_pct']);self::assertFalse($label['model_training_admitted']);
  self::assertSame($label['id'],$s->label($u->id,$p['id'],'2025-02-03','2025-02-05')['id']);
  self::assertSame($p,$s->read($u->id,$p['id']));
  self::assertSame(1,$s->inventory($u->id)['labels']);
  Http::assertNothingSent();
 }
 public function test_future_observation_missing_source_and_restricted_fred_are_not_features():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,2)->startOfDay());
  $this->daily($u->id,'2025-01-31',100);
  $s=app(PointInTimeFeatureStore::class);
  $p=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-02','2025-02-12');
  self::assertNull($p['market']['anchor']);self::assertSame('NOT_YET_RELEASED',$p['macro']['status']);
  self::assertSame(0,$s->inventory($u->id)['training_admitted']);
  $this->expectExceptionMessage('II_FEATURE_SCOPE');
  $s->build($u->id,'2330@XTAI','FRED','2025-01-01','2025-01-31','2025-02-02');
 }
 public function test_snapshot_tamper_and_non_owner_rejected():void{
  $u=$this->owner();$s=app(PointInTimeFeatureStore::class);
  $p=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-02');
  $other=User::factory()->create(['ii_research_role'=>'analyst']);
  try{$s->read($other->id,$p['id']);self::fail('Non-owner read');}catch(\InvalidArgumentException $e){self::assertSame('II_FEATURE_OWNER',$e->getMessage());}
  DB::table('ii_pit_feature_snapshots')->where('id',$p['id'])->update(['payload'=>'{}']);
  $this->expectExceptionMessage('II_FEATURE_INTEGRITY');$s->read($u->id,$p['id']);
 }
}
