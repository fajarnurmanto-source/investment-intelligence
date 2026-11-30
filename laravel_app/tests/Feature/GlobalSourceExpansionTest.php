<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\TwseDailySource;
use App\Services\TwseHistoricalBackfill;
use App\Services\TwseSnapshotFallback;
use App\Services\FreeResearchSourceRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalSourceExpansionTest extends TestCase
{
    use RefreshDatabase;
    public function test_local_backfill_and_fallback(): void
    {
        $u=User::factory()->create();
        $u->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        foreach(['20250102','20250103'] as $date){
            $raw=json_encode([['Date'=>$date,'Code'=>'2330','Name'=>'TSMC','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR);
            app(GlobalResearchWarehouse::class)->storeTwse($u->id,$raw);
        }
        Http::preventStrayRequests();
        Http::fake([TwseDailySource::URL=>Http::response('',402)]);
        $s=app(TwseHistoricalBackfill::class);
        self::assertSame(2,$s->run($u->id)['inserted']);
        self::assertSame(0,$s->run($u->id)['inserted']);
        self::assertCount(2,$s->history($u->id,'2330@XTAI'));
        Http::assertNothingSent();
        $f=app(TwseSnapshotFallback::class);
        self::assertSame('LOCAL_FALLBACK',$f->acquire($u->id)['status']);
        self::assertSame('BLOCKED_COST',$f->acquire($u->id)['reason']);
        Http::assertSentCount(1);
        self::assertCount(2,app(FreeResearchSourceRegistry::class)->eligible('XTAI','monthly_history'));
    }
}
