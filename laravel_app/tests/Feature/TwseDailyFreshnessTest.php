<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\TwseAcquisitionCycle;
use App\Services\TwseDailySource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseDailyFreshnessTest extends TestCase
{
    use RefreshDatabase;

    public function test_prior_date_response_allows_one_bounded_delayed_check():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-31 09:00:00','UTC'));
        $day='20250130';$code=200;
        Http::preventStrayRequests();
        Http::fake([TwseDailySource::URL=>function()use(&$day,&$code){
            return Http::response(json_encode([['Date'=>$day,'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'101','LowestPrice'=>'99','ClosingPrice'=>'100','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR),$code);
        }]);
        $s=app(TwseAcquisitionCycle::class);
        $s->configure($u->id,true);
        $r=$s->run($u->id);
        self::assertSame('WAIT_SOURCE_DATE',$r['cycle_status']);
        self::assertFalse($r['source_date_matches_check_day']);
        self::assertNull($s->status($u->id)['completed_day']);
        self::assertSame('2025-01-30',$s->status($u->id)['last_source_date']);
        self::assertSame('WAIT',$s->run($u->id)['status']);
        Http::assertSentCount(1);
        $this->travel(30)->minutes();$day='20250131';
        $r=$s->run($u->id);
        self::assertSame('VERIFIED',$r['cycle_status']);
        self::assertTrue($r['source_date_matches_check_day']);
        self::assertSame('2025-01-31',$s->status($u->id)['completed_day']);
        self::assertSame('ALREADY_CHECKED',$s->run($u->id)['status']);
        Http::assertSentCount(2);
        self::assertDatabaseCount('ii_global_price_archives',2);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 09:00:00','UTC'));
        self::assertSame('WAIT_SOURCE_DATE',$s->run($u->id)['cycle_status']);
        $this->travel(30)->minutes();
        self::assertSame('VERIFIED_PRIOR_DATE',$s->run($u->id)['cycle_status']);
        self::assertSame('2025-02-01',$s->status($u->id)['completed_day']);
        self::assertSame('ALREADY_CHECKED',$s->run($u->id)['status']);
        Http::assertSentCount(4);
        self::assertDatabaseCount('ii_global_price_archives',2);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-02 09:00:00','UTC'));
        $code=402;
        self::assertSame('BLOCKED_COST',$s->run($u->id)['status']);
        $this->travel(2)->days();
        self::assertSame('BLOCKED_COST',$s->run($u->id)['status']);
        Http::assertSentCount(5);
    }
}
