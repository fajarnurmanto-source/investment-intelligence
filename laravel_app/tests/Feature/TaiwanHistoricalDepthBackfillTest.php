<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,HistoricalDepthPlanner,TwseBulkBackfill,TwseResearchContinuity,ZeroCostAcquisitionPolicy};
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanHistoricalDepthBackfillTest extends TestCase
{
 use RefreshDatabase;
 private function setupOwner():int{
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $rows=[];foreach(['2330','0050'] as $code)$rows[]=['Date'=>'20261208','Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  return $u->id;
 }
 private function receipt(int $owner,string $month,bool $corrupt=false):void{
  $raw=json_encode(['status'=>200,'data'=>[['date'=>$month.'-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],JSON_THROW_ON_ERROR);
  DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$owner,'code'=>'2330','month'=>$month,'status'=>'STORED',
   'raw_base64'=>base64_encode($raw),'source_sha256'=>$corrupt?str_repeat('0',64):hash('sha256',$raw),
   'source_url'=>FinMindHistoryFallback::monthlyUrl('2330',$month),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'observations'=>1,'updated_at'=>now('UTC')->subDay()]);
 }
 public function test_bounded_missing_interval_seed_and_source_only_dispatch():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);$planner=app(HistoricalDepthPlanner::class);
  Http::preventStrayRequests();Http::fake([FinMindHistoryFallback::URL.'*'=>Http::response(['status'=>200,'data'=>[['date'=>'2009-11-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],200)]);
  self::assertSame('DISABLED',$planner->taiwanArchivePlan($owner)['status']);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12');
  $p=$planner->taiwanArchivePlan($owner);
  self::assertSame(['2009-11','2009-10','2009-09','2009-08','2009-07','2009-06'],$p['next_months']);
  self::assertSame([['from'=>'1999-01','to'=>'2009-11']],$p['missing_intervals']);
  self::assertSame(1,$p['source_observations_verified']);self::assertSame(0,$p['requests']);
  // Existing recent/calendar jobs are intentionally served first.
  $q->seed($owner,'2026-08','2026-11',2,['2330','0050']);
  $q->seed($owner,'2024-12','2026-11',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->update(['status'=>'OFFICIAL_STORED']);
  $r=$q->tick($owner);self::assertSame('ALTERNATIVE_STORED',$r['status']);self::assertSame('2009-11',$r['month']);
  self::assertSame(1,$r['requests']);Http::assertSentCount(1);
  self::assertSame(6,DB::table('ii_twse_bulk_jobs')->where('month','<','2010-01')->count());
  self::assertSame(0,DB::table('ii_twse_history')->where('date','<','2010-01-01')->count());
  $p=$planner->taiwanArchivePlan($owner);self::assertSame(2,$p['source_receipts_verified']);self::assertSame([],$p['next_months']);
  self::assertSame('JOBS_PENDING',$p['status']);
  app(TwseResearchContinuity::class)->disable($owner);
  self::assertSame('IDLE',$q->tick($owner)['status']);Http::assertSentCount(1);
  $this->travelBack();
 }
 public function test_corrupt_and_terminal_months_pause_plan_and_exact_policy_scope():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12',true);
  $p=app(HistoricalDepthPlanner::class)->taiwanArchivePlan($owner);
  self::assertSame('HOLD_ARCHIVE_REVIEW',$p['status']);self::assertSame(['2009-12'],$p['corrupt_months']);self::assertSame([],$p['next_months']);
  $policy=new ZeroCostAcquisitionPolicy();
  $url=FinMindHistoryFallback::monthlyUrl('2330','2009-11');
  try{$policy->assertAllowed(new Request('GET',$url));self::fail('unqueued dispatch');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  DB::table('ii_twse_bulk_jobs')->insert(['user_id'=>$owner,'code'=>'2330','month'=>'2009-11','status'=>'RUNNING','updated_at'=>now()]);
  $policy->assertAllowed(new Request('GET',$url));
  foreach([FinMindHistoryFallback::monthlyUrl('2317','2009-11'),FinMindHistoryFallback::monthlyUrl('2330','1998-12'),$url.'&token=bad'] as $invalid){
   try{$policy->assertAllowed(new Request('GET',$invalid));self::fail('expanded scope accepted');}
   catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  }
  $this->travelBack();
 }
}
