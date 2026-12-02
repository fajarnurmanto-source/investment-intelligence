<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\MarketHistoryRawPilot;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class MarketHistoryRawPilotTest extends TestCase {
 use RefreshDatabase;
 public function test_keyless_archive_and_offline_reuse():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $raw=json_encode(['symbol'=>'AAPL','symbol_id'=>41,'timestamp'=>'2025-01-02T00:00:00Z','open'=>100,'high'=>102,'low'=>99,'close'=>101,'volume'=>10000,'is_gap'=>false,'gap_fill_method'=>0])."\n";
  Http::preventStrayRequests();Http::fake([MarketHistoryRawPilot::URL=>Http::response($raw,200,['Content-Type'=>'application/x-ndjson','X-Row-Count'=>'1'])]);
  $s=app(MarketHistoryRawPilot::class);$a=$s->acquire($u->id);
  self::assertSame('STORED',$a['status']);self::assertSame(hash('sha256',$raw),$a['source_sha256']);
  self::assertFalse($a['valuation_admitted']);self::assertSame('ALREADY_STORED',$s->acquire($u->id)['status']);Http::assertSentCount(1);
  DB::table('ii_mh_raw_archives')->update(['source_sha256'=>str_repeat('0',64)]);
  $this->expectException(\RuntimeException::class);$s->read($u->id);
 }
}
