<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\GlobalSecurityMaster;
use App\Services\TwseDailySource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GlobalResearchWarehouseTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $u=User::factory()->create();
        $u->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        return $u;
    }

    private function raw(): string
    {
        return json_encode([['Date'=>'1140822','Code'=>'2330','Name'=>'TSMC','OpeningPrice'=>'1000','HighestPrice'=>'1020','LowestPrice'=>'990','ClosingPrice'=>'1010','TradeVolume'=>'1,000']]);
    }

    public function test_daily_snapshot_is_versioned_and_deduplicated(): void
    {
        $u=$this->owner();$s=app(GlobalResearchWarehouse::class);
        $r=$s->storeTwse($u->id,$this->raw());
        self::assertSame('2025-08-22',$r['date']);
        self::assertTrue($r['stored']);
        self::assertFalse($r['trading_authorized']);
        self::assertSame('UNCHANGED',$s->storeTwse($u->id,$this->raw())['status']);
        self::assertSame(1,DB::table('ii_global_price_archives')->count());
        self::assertSame('2330@XTAI',$s->latestTaiwan($u->id)['rows'][0]['identity']);
        DB::table('ii_global_price_archives')->update(['payload_sha256'=>str_repeat('0',64)]);
        $this->expectException(\RuntimeException::class);
        $s->latestTaiwan($u->id);
    }

    public function test_watchlist_is_idempotent_and_owner_scoped(): void
    {
        $u=$this->owner();
        $payload=json_encode(['sources'=>[],'rows'=>[['identity'=>'AAPL@XNAS','name'=>'Apple','symbol'=>'AAPL']]]);
        DB::table('ii_global_catalog_snapshots')->insert(['user_id'=>$u->id,'source_commit'=>GlobalSecurityMaster::COMMIT,'payload'=>$payload,'payload_sha256'=>hash('sha256',$payload),'row_count'=>1,'created_at'=>now()]);
        $s=app(GlobalResearchWarehouse::class);
        $s->watch($u->id,'AAPL@XNAS',true);$s->watch($u->id,'AAPL@XNAS',true);
        self::assertSame(['AAPL@XNAS'],$s->watchlist($u->id));
        $s->watch($u->id,'AAPL@XNAS',false);
        self::assertSame([],$s->watchlist($u->id));
        $this->expectException(\InvalidArgumentException::class);
        $s->watchlist(User::factory()->create()->id);
    }

    public function test_future_and_duplicate_rows_rejected(): void
    {
        $s=app(TwseDailySource::class);
        $this->expectException(\InvalidArgumentException::class);
        $s->normalize(str_replace('1140822','1990822',$this->raw()));
    }

    public function test_archive_storage_requires_separate_rights(): void
    {
        $u=$this->owner();
        $this->expectException(\InvalidArgumentException::class);
        app(GlobalResearchWarehouse::class)->storePinned($u->id,'AAPL@XNAS','invalid','');
    }
}
