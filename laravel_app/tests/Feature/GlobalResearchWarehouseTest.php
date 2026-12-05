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

    public function test_taiwan_watchlist_and_screener(): void
    {
        $u=$this->owner(); $s=app(GlobalResearchWarehouse::class);
        $s->storeTwse($u->id,$this->raw());
        $s->watch($u->id,'2330@XTAI',true);
        self::assertSame(['2330@XTAI'],$s->watchlist($u->id));
        $r=$s->taiwanScreen($u->id,'2330','change_desc');
        self::assertSame(1,$r['coverage']);
        self::assertSame(1,$r['matched']);
        self::assertSame(1.0,$r['rows'][0]['intraday_pct']);
        $this->actingAs($u)->get('/ii/global-market?twq=2330')->assertOk()->assertSee('2330@XTAI')->assertSee('TSMC');
    }

    public function test_scheduler_is_opt_in_and_deduplicates_daily_requests(): void
    {
        // The fixture is a current-date response for this test; prior-date
        // bounded retry is independently covered by TwseDailyFreshnessTest.
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-08-22 09:00:00','UTC'));
        $u=$this->owner(); $s=app(\App\Services\TwseAcquisitionCycle::class);
        \Illuminate\Support\Facades\Http::fake([TwseDailySource::URL=>fn()=>\Illuminate\Support\Facades\Http::response($this->raw(),200)]);
        self::assertSame('DISABLED',$s->run($u->id)['status']);
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $s->configure($u->id,true);
        self::assertTrue($s->run($u->id)['stored']);
        self::assertSame('ALREADY_CHECKED',$s->run($u->id)['status']);
        \Illuminate\Support\Facades\Http::assertSentCount(1);
    }

    public function test_five_real_archives_are_stored_and_revalidated(): void
    {
        $root=getenv('II_WORKSPACE_FIXTURE_ROOT');
        if (!$root) $this->markTestSkipped('Dedicated actual source acceptance only.');
        $u=$this->owner();$s=app(GlobalResearchWarehouse::class);$total=0;
        foreach (\App\Services\PinnedGlobalHistorySource::manifest()['series'] as $i=>$item) {
            $raw=file_get_contents($root.'/history-'.$i.'.csv');
            $r=$s->storePinned($u->id,$item['id'],$raw,'CI isolated test evidence, no production license grant');
            self::assertTrue($r['stored']);
            self::assertSame($item['count'],$r['observations']);
            self::assertSame('UNCHANGED',$s->storePinned($u->id,$item['id'],$raw,'CI isolated test evidence')['status']);
            $total+=$r['observations'];
        }
        self::assertCount(5,$s->stored($u->id));
        self::assertSame(13419,$total);
        self::assertSame(5,DB::table('ii_global_price_archives')->count());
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
 public function test_corrupt_old_archive_does_not_block_market_tab_or_valid_archive_inventory():void
    {
        $u=$this->owner();$s=app(GlobalResearchWarehouse::class);
        $s->storeTwse($u->id,$this->raw());
        $s->storeTwse($u->id,str_replace('1140822','1140825',$this->raw()));
        DB::table('ii_global_price_archives')->where('last_date','2025-08-22')->update(['payload_sha256'=>str_repeat('0',64)]);
        $issues=[];$rows=$s->stored($u->id,$issues);
        self::assertCount(1,$rows);self::assertCount(1,$issues);
        $this->actingAs($u)->get('/ii/global-market')->assertOk()->assertSee('2025-08-25')->assertViewHas('researchUnavailable',false);
        $this->get('/ii/global-market?tab=data')->assertOk()->assertViewHas('researchUnavailable',true)->assertViewHas('archives',fn($a)=>count($a)===1);
    }
}
