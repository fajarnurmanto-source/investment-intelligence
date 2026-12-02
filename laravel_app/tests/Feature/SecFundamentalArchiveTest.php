<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\SecFundamentalArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class SecFundamentalArchiveTest extends TestCase {
 use RefreshDatabase;
 public function test_official_archive_reuse_and_integrity():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $fact=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-02-15'];
  $raw=json_encode(['cik'=>320193,'entityName'=>'Synthetic test only','facts'=>['us-gaap'=>['Revenues'=>['units'=>['USD'=>[$fact]]]]]]);
  Http::preventStrayRequests();Http::fake(['https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json'=>Http::response($raw,200,['Content-Type'=>'application/json'])]);
  $s=app(SecFundamentalArchive::class);
  $a=$s->acquire($u->id,'320193','research@example.com');
  self::assertSame('STORED',$a['status']);self::assertSame(hash('sha256',$raw),$a['source_sha256']);
  self::assertSame('ALREADY_STORED',$s->acquire($u->id,'320193','')['status']);
  self::assertFalse($s->analysis($u->id,'320193')['valuation_admitted']);Http::assertSentCount(1);
  DB::table('ii_sec_fundamental_archives')->update(['source_sha256'=>str_repeat('0',64)]);
  $this->expectException(\RuntimeException::class);$s->read($u->id,'320193');
 }
}
