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

 public function test_multi_pillar_snapshot_requires_local_cutoff_and_explicit_issuer_link():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,13)->startOfDay());
  $p=['kind'=>'security_identity','subject'=>'2330@XTAI','from'=>'2025-01-01','to'=>'2025-01-31','source_url'=>'https://example.test/identity','rights_confirmed'=>true,'coverage_attested'=>true,'rows'=>[['identity'=>'2330@XTAI','security_id'=>'FIXTURE:SECURITY','issuer_id'=>'CIK:0000320193','listing_status'=>'LISTED']]];
  app(\App\Services\HistoricalMarketReferenceEvidence::class)->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
  // Synthetic identity, never an assertion that TSMC has Apple's CIK.
  $fact=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-01-15'];
  $q=['start'=>'2024-07-01','end'=>'2024-09-30','val'=>300,'accn'=>'0000320193-24-000002','fp'=>'Q3','form'=>'10-Q','filed'=>'2024-11-01'];
  $raw=json_encode(['cik'=>320193,'entityName'=>'Fixture','facts'=>['us-gaap'=>['Revenues'=>['units'=>['USD'=>[$fact,$q]]]]]]);
  $r=app(\App\Services\SecCompanyFactsNormalizationService::class)->convertRaw($raw);
  DB::table('ii_sec_fundamental_archives')->insert(['user_id'=>$u->id,'cik'=>$r['cik'],'source_sha256'=>$r['source_sha256'],'raw_base64'=>base64_encode($raw),'source_url'=>$r['source_url'],'rights_reference'=>\App\Services\SecFundamentalArchive::RIGHTS,'period_count'=>$r['period_count'],'fetched_at'=>now('UTC')]);
  app(\App\Services\TemporalEvidence::class)->record($u->id,'FUNDAMENTAL','SEC_OFFICIAL_API',$r['cik'],$r['source_sha256'],now('UTC')->format('Y-m-d H:i:s'));
  $bls='<html><body><pre>Transmission of material in this release is embargoed until 8:30 a.m. (ET) Wednesday, February 12, 2025 USDL-25-9999 CONSUMER PRICE INDEX - JANUARY 2025 The Consumer Price Index for All Urban Consumers (CPI-U) increased 0.6 percent on a seasonally adjusted basis in January, after rising 0.4 percent in December. Over the last 12 months, the all items index increased 3.1 percent before seasonal adjustment.</pre></body></html>';
  DB::table('ii_market_history_evidence')->insert(['user_id'=>$u->id,'source'=>'BLS_CPI_RELEASE','identity'=>'2025-02-12','sha256'=>hash('sha256',$bls),'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($bls),'raw_bytes'=>strlen($bls),'source_url'=>\App\Services\BlsCpiReleaseSource::url('2025-02-12'),'acquired_at'=>now('UTC')]);
  $this->daily($u->id,'2025-01-31',100);
  $s=app(PointInTimeFeatureStore::class);
  $before=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-13','2025-02-12');
  self::assertNull($before['fundamental']['values']['revenue_usd']);self::assertNull($before['macro']['values']['cpi_u_mom_sa_pct']);
  $this->travel(1)->days();
  $after=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-14','2025-02-12');
  self::assertSame(1000.0,$after['fundamental']['values']['revenue_usd']);
  self::assertSame('0000320193-25-000001',$after['fundamental']['evidence']['filing']['accession']);
  self::assertSame(0.6,$after['macro']['values']['cpi_u_mom_sa_pct']);
  self::assertSame('2025-02-12 13:30:00',$after['macro']['evidence']['published_at']);
  self::assertFalse($after['point_in_time_verified']);self::assertFalse($after['model_training_admitted']);
  $ctx=app(\App\Services\UnifiedPitContext::class);
  self::assertArrayNotHasKey('sec_filing_context',$ctx->build($u->id,$before['id']));
  $pack=$ctx->build($u->id,$after['id']);
  self::assertSame('300',$pack['sec_filing_context']['latest_as_filed']['QUARTER_DURATION']['row']['values']['revenue']);
  self::assertSame($r['source_sha256'],$pack['sec_filing_context']['source_sha256']);
  self::assertFalse($pack['sec_filing_context']['publication_vintage_verified']);
  self::assertSame($before,$s->read($u->id,$before['id']));Http::assertNothingSent();
 }
 public function test_label_refuses_revised_anchor_and_missing_session():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $this->daily($u->id,'2025-01-31',100);$this->travel(1)->days();
  $s=app(PointInTimeFeatureStore::class);
  $p=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-31','2025-02-02');
  $this->travel(2)->days();$this->daily($u->id,'2025-02-03',110);$this->daily($u->id,'2025-01-31',101);$this->travel(1)->days();
  self::assertSame('HOLD_MISSING_EXACT_SESSIONS',$s->label($u->id,$p['id'],'2025-02-02','2025-02-05')['status']);
  self::assertSame('HOLD_ANCHOR_REVISION',$s->label($u->id,$p['id'],'2025-02-03','2025-02-05')['status']);
  self::assertDatabaseCount('ii_pit_outcome_labels',0);
  Http::assertNothingSent();
 }
}
