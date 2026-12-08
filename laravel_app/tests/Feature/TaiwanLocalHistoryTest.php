<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\FinMindHistoryFallback;
use App\Services\TaiwanLocalHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class TaiwanLocalHistoryTest extends TestCase {
 use RefreshDatabase;
 public function test_alternative_archive_read_is_local_and_integrity_checked():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $raw=json_encode(['status'=>200,'data'=>[['date'=>'2025-01-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]]);
  DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$u->id,'code'=>'2330','month'=>'2025-01','status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'source_url'=>FinMindHistoryFallback::monthlyUrl('2330','2025-01'),'observations'=>1,'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $r=app(TaiwanLocalHistory::class)->read($u->id,'2330');
  self::assertSame(1,$r['alternative']);self::assertSame(0,$r['official']);self::assertSame('FINMIND',$r['last']['provider']);self::assertNull($r['sma20']);Http::assertNothingSent();
  // A correctly hashed legacy receipt without its exact locator is not
  // admissible; never synthesize provenance from the code/month.
  $url=FinMindHistoryFallback::monthlyUrl('2330','2025-01');
  foreach([null,$url.'&token=unexpected',FinMindHistoryFallback::monthlyUrl('2303','2025-01')] as $bad){
   DB::table('ii_finmind_history_receipts')->update(['source_url'=>$bad]);
   $partial=app(TaiwanLocalHistory::class)->read($u->id,'2330',true,true);
   self::assertSame('II_FINMIND_READ_INTEGRITY',$partial['provider_errors']['FINMIND']);
   self::assertSame([],$partial['rows']);
  }
  DB::table('ii_finmind_history_receipts')->update(['source_url'=>$url]);
  self::assertSame(1,app(TaiwanLocalHistory::class)->read($u->id,'2330')['alternative']);
  DB::table('ii_finmind_history_receipts')->update(['source_sha256'=>str_repeat('0',64)]);
  $partial=app(TaiwanLocalHistory::class)->read($u->id,'2330',true,true);
  self::assertTrue($partial['partial']);self::assertSame('II_FINMIND_READ_INTEGRITY',$partial['provider_errors']['FINMIND']);self::assertSame([],$partial['rows']);
  Http::assertNothingSent();
  $this->expectException(\RuntimeException::class);
  app(TaiwanLocalHistory::class)->read($u->id,'2330');
 }
 public function test_provider_failure_isolation_preserves_only_the_intact_series():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $tw=\App\Services\TwseMonthlyHistorySource::class;
  Http::preventStrayRequests();Http::fake([$tw::URL.'*'=>Http::response(['stat'=>'OK','title'=>'2025 2330 TSMC','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['114/01/02','1,000','105,000','100','110','95','105','+5','1']]],200)]);
  self::assertSame('STORED',app($tw)->run($u->id,'2330','2025-01')['status']);
  $raw=json_encode(['status'=>200,'data'=>[['date'=>'2025-01-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]]);
  DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$u->id,'code'=>'2330','month'=>'2025-01','status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'source_url'=>FinMindHistoryFallback::monthlyUrl('2330','2025-01'),'observations'=>1,'updated_at'=>now()]);
  $s=app(\App\Services\UnifiedHistoricalMarketData::class);
  DB::table('ii_finmind_history_receipts')->update(['source_sha256'=>str_repeat('0',64)]);
  $r=$s->read($u->id,'2330@XTAI','2025-01-01','2025-01-31');
  self::assertSame(['TWSE'],array_column($r['series'],'source'));
  self::assertSame('II_FINMIND_READ_INTEGRITY',$r['source_errors']['FINMIND']);
  DB::table('ii_finmind_history_receipts')->update(['source_sha256'=>hash('sha256',$raw)]);
  DB::table('ii_twse_monthly_receipts')->update(['source_sha256'=>str_repeat('0',64)]);
  $r=$s->read($u->id,'2330@XTAI','2025-01-01','2025-01-31');
  self::assertSame(['FINMIND'],array_column($r['series'],'source'));
  self::assertSame('II_TAIWAN_MONTH_INTEGRITY',$r['source_errors']['TWSE']);
  self::assertTrue($r['partial']);self::assertFalse($r['predictive_admitted']);
  Http::assertSentCount(1);
 }
}
