<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\TwseBulkBackfill;
use App\Services\TwseMonthlyHistorySource;
use App\Services\FinMindHistoryFallback;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class TwseBulkBackfillTest extends TestCase {
 use RefreshDatabase;
 public function test_durable_queue_and_external_fallback():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20250102','Code'=>'2330','Name'=>'TSMC','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000']]));
  $s=app(TwseBulkBackfill::class);
  self::assertSame(2,$s->seed($u->id,'2025-01','2025-02',1)['inserted']);
  self::assertSame(0,$s->seed($u->id,'2025-01','2025-02',1)['inserted']);
  Http::preventStrayRequests();Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::response('',402),FinMindHistoryFallback::URL.'*'=>Http::response(['status'=>200,'data'=>[['date'=>'2025-02-03','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],200)]);
  self::assertSame('DISABLED',$s->tick($u->id)['status']);
  $s->enable($u->id,true);
  self::assertSame('ALTERNATIVE_STORED',$s->tick($u->id)['status']);
  Http::assertSentCount(2);
  self::assertSame(1,(int)$s->status($u->id)['ALTERNATIVE_STORED']);
  self::assertSame(0,DB::table('ii_twse_history')->count());
  self::assertSame(1,DB::table('ii_finmind_history_receipts')->where('status','STORED')->count());
 }
 public function test_corrupt_monthly_receipt_is_not_reused_or_overwritten():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::response(['stat'=>'OK','title'=>'2025 2330 TSMC','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['114/01/02','1,000','105,000','100','110','95','105','+5','1']]],200)]);
  $s=app(TwseMonthlyHistorySource::class);
  self::assertSame('STORED',$s->run($u->id,'2330','2025-01')['status']);
  self::assertSame('ALREADY_STORED',$s->run($u->id,'2330','2025-01')['status']);
  DB::table('ii_twse_monthly_receipts')->where('user_id',$u->id)->update(['raw_base64'=>base64_encode('corrupt')]);
  $r=$s->run($u->id,'2330','2025-01');
  self::assertSame('REVIEW_REQUIRED',$r['status']);self::assertSame(0,$r['requests']);
  self::assertSame(base64_encode('corrupt'),DB::table('ii_twse_monthly_receipts')->where('user_id',$u->id)->value('raw_base64'));
  Http::assertSentCount(1);
 }
 public function test_explicit_codes_seed_only_requested_instruments_without_resetting_jobs():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $rows=[];foreach(['2330','0050','2317'] as $code)$rows[]=['Date'=>'20250102','Code'=>$code,'Name'=>'Fixture '.$code,'OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  $s=app(TwseBulkBackfill::class);
  self::assertSame(4,$s->seed($u->id,'2025-01','2025-02',10,['2330','0050'])['inserted']);
  DB::table('ii_twse_bulk_jobs')->where('code','2330')->where('month','2025-01')->update(['status'=>'NEEDS_REVIEW']);
  self::assertSame(0,$s->seed($u->id,'2025-01','2025-02',10,['2330','0050'])['inserted']);
  self::assertSame(1,DB::table('ii_twse_bulk_jobs')->where('status','NEEDS_REVIEW')->count());
  self::assertSame(['0050','2330'],DB::table('ii_twse_bulk_jobs')->distinct()->orderBy('code')->pluck('code')->all());
  try{$s->seed($u->id,'2025-01','2025-02',10,['9999']);self::fail('Unknown code accepted');}
  catch(\InvalidArgumentException $e){self::assertSame('II_BULK_SELECTED_CODES',$e->getMessage());}
  Http::assertNothingSent();
 }

 public function test_active_research_pair_priority_respects_leases_and_original_queue():void{
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-05-05 12:00:00','UTC'));
  $rows=[];foreach(['2330','0050','2317'] as $code)$rows[]=['Date'=>'20250502','Code'=>$code,'Name'=>'Fixture '.$code,'OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  $s=app(TwseBulkBackfill::class);
  $s->seed($u->id,'2025-04','2025-04',1,['2317']);
  $s->seed($u->id,'2025-04','2025-04',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('code','2330')->update(['status'=>'RETRY','next_attempt_at'=>now('UTC')->addDay(),'attempts'=>2]);
  app(\App\Services\TwseResearchContinuity::class)->enable($u->id,'2330@XTAI','0050@XTAI');
  Http::preventStrayRequests();Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::response(['stat'=>'OK','title'=>'2025 0050 Fixture','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['114/04/02','1,000','105,000','100','110','95','105','+5','1']]],200)]);
  self::assertSame('DISABLED',$s->tick($u->id)['status']);
  self::assertDatabaseCount('ii_twse_bulk_jobs',2);
  $s->enable($u->id,true);
  $r=$s->tick($u->id);
  self::assertSame('OFFICIAL_STORED',$r['status']);self::assertSame('0050',$r['code']);self::assertSame('2025-04',$r['month']);
  self::assertDatabaseCount('ii_twse_bulk_jobs',9);
  self::assertSame('RETRY',DB::table('ii_twse_bulk_jobs')->where(['code'=>'2330','month'=>'2025-04'])->value('status'));
  self::assertSame(2,(int)DB::table('ii_twse_bulk_jobs')->where(['code'=>'2330','month'=>'2025-04'])->value('attempts'));
  self::assertSame('QUEUED',DB::table('ii_twse_bulk_jobs')->where('code','2317')->value('status'));
  self::assertSame('WAIT',$s->tick($u->id)['status']);
  self::assertDatabaseCount('ii_twse_bulk_jobs',9);
  Http::assertSentCount(1);
 }

 public function test_release_calendar_enrolls_missing_months_only_in_enabled_tsmc_research_scope():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  $rows=[];foreach(['2330','0050'] as $code)$rows[]=['Date'=>'20261207','Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  app(\App\Services\TwseResearchContinuity::class)->enable($u->id,'2330@XTAI','0050@XTAI');
  $s=app(TwseBulkBackfill::class);
  $s->seed($u->id,'2026-07','2026-07',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where(['code'=>'2330','month'=>'2026-07'])->update(['status'=>'NEEDS_REVIEW','attempts'=>8]);
  Http::preventStrayRequests();Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::response(['stat'=>'OK','title'=>'2026 2330 Fixture','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['115/11/02','1,000','105,000','100','110','95','105','+5','1']]],200)]);
  self::assertSame('DISABLED',$s->tick($u->id)['status']);self::assertDatabaseCount('ii_twse_bulk_jobs',1);
  $s->enable($u->id,true);
  $v=$s->tick($u->id);
  self::assertSame('OFFICIAL_STORED',$v['status']);
  self::assertSame(24,DB::table('ii_twse_bulk_jobs')->where('code','2330')->count());
  self::assertSame(4,DB::table('ii_twse_bulk_jobs')->where('code','0050')->count());
  self::assertSame('NEEDS_REVIEW',DB::table('ii_twse_bulk_jobs')->where(['code'=>'2330','month'=>'2026-07'])->value('status'));
  self::assertSame(8,(int)DB::table('ii_twse_bulk_jobs')->where(['code'=>'2330','month'=>'2026-07'])->value('attempts'));
  Http::assertSentCount(1);$this->travelBack();
 }

 public function test_provider_access_denial_defers_other_months_without_consuming_attempts():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20261207','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
  Http::preventStrayRequests();
  $raw=['stat'=>'OK','title'=>'2025 2330 Fixture','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['114/02/03','1,000','105,000','100','110','95','105','+5','1']]];
  Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::sequence()->push('',403)->push($raw,200)]);
  $source=app(TwseMonthlyHistorySource::class);
  $denied=$source->run($u->id,'2330','2025-01');
  self::assertSame('WAIT_ACCESS',$denied['status']);self::assertSame('II_TWSE_MONTH_ACCESS_DENIED',$denied['reason']);
  $wait=$source->run($u->id,'2330','2025-02');
  self::assertSame('WAIT',$wait['status']);self::assertSame(0,$wait['requests']);
  $q=app(TwseBulkBackfill::class);$q->seed($u->id,'2025-02','2025-02',1,['2330']);$q->enable($u->id,true);
  $key=['user_id'=>$u->id,'code'=>'2330','month'=>'2025-02'];
  DB::table('ii_twse_bulk_jobs')->where($key)->update(['attempts'=>7]);
  self::assertSame('WAIT',$q->tick($u->id)['status']);
  $job=DB::table('ii_twse_bulk_jobs')->where($key)->first();
  self::assertSame(7,(int)$job->attempts);self::assertSame($wait['next_attempt_at'],$job->next_attempt_at);
  self::assertSame('IDLE',$q->tick($u->id)['status']);Http::assertSentCount(1);
  $this->travel(1)->days();$this->travel(1)->seconds();
  self::assertSame('OFFICIAL_STORED',$q->tick($u->id)['status']);
  self::assertSame(8,(int)DB::table('ii_twse_bulk_jobs')->where($key)->value('attempts'));
  self::assertSame('ALREADY_STORED',$source->run($u->id,'2330','2025-02')['status']);
  Http::assertSentCount(2);$this->travelBack();
 }
}
