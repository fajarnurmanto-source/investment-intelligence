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
}
