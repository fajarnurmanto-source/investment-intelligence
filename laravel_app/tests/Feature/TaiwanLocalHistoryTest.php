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
  DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$u->id,'code'=>'2330','month'=>'2025-01','status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'observations'=>1,'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $r=app(TaiwanLocalHistory::class)->read($u->id,'2330');
  self::assertSame(1,$r['alternative']);self::assertSame(0,$r['official']);self::assertSame('FINMIND',$r['last']['provider']);self::assertNull($r['sma20']);Http::assertNothingSent();
  DB::table('ii_finmind_history_receipts')->update(['source_sha256'=>str_repeat('0',64)]);
  $partial=app(TaiwanLocalHistory::class)->read($u->id,'2330',true,true);
  self::assertTrue($partial['partial']);self::assertSame('II_FINMIND_READ_INTEGRITY',$partial['provider_errors']['FINMIND']);self::assertSame([],$partial['rows']);
  $this->expectException(\RuntimeException::class);
  app(TaiwanLocalHistory::class)->read($u->id,'2330');
 }
}
