<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{CorporateLifecycleSources,GlobalResearchWarehouse,OfficialMarketReferenceArchive,TaiwanHistoricalLifecycleUniverse};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanHistoricalLifecycleUniverseTest extends TestCase
{
    use RefreshDatabase;
    public function test_delisted_candidate_not_in_current_snapshot_and_exclusive_observation_cutoff():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([
            ['Date'=>'20261208','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000']
        ],JSON_THROW_ON_ERROR));
        $s=app(TaiwanHistoricalLifecycleUniverse::class);
        self::assertSame('MISSING_LOCAL_DELISTING_ARCHIVES',$s->inspect($u->id)['status']);
        $raw=json_encode([
            ['DelistingDate'=>'98/07/15','Company'=>'Fixture Former','Code'=>'9998'],
            ['DelistingDate'=>'98/07/15','Company'=>'Fixture Former','Code'=>'9998'],
            ['DelistingDate'=>'101/01/02','Company'=>'Fixture Later','Code'=>'9997']
        ],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([CorporateLifecycleSources::TWSE_DELISTINGS=>Http::response($raw,200)]);
        $a=app(OfficialMarketReferenceArchive::class)->acquire($u->id,'TWSE_DELISTINGS','ALL',CorporateLifecycleSources::TWSE_RIGHTS['TWSE_DELISTINGS']);
        self::assertSame('STORED',$a['status']);
        $r=$s->inspect($u->id);
        self::assertSame('REPORTED_DELISTING_CANDIDATES_ONLY',$r['status']);
        self::assertSame(1,$r['candidate_count']);self::assertSame(1,$r['distinct_originals_examined']);
        self::assertSame('9998@XTAI',$r['candidates'][0]['identity']);
        self::assertSame('2009-07-15',$r['candidates'][0]['reported_delisting_date']);
        self::assertFalse($r['candidates'][0]['current_snapshot_member']);
        self::assertNull($r['candidates'][0]['terminal_cash_per_old']);self::assertNull($r['candidates'][0]['successor_identity']);
        self::assertFalse($r['historical_universe_verified']);self::assertFalse($r['survivorship_bias_controlled']);self::assertFalse($r['new_dispatch_allowed']);
        self::assertSame(hash('sha256',$raw),$r['candidates'][0]['originals'][0]['source_sha256']);
        self::assertSame('MISSING_LOCAL_DELISTING_ARCHIVES',$s->inspect($u->id,'1999-01-01','2009-12-31','2026-12-09')['status']);
        $this->travel(1)->days();
        $pit=$s->inspect($u->id,'1999-01-01','2009-12-31','2026-12-10');
        self::assertSame(1,$pit['candidate_count']);self::assertNull($pit['candidates'][0]['current_snapshot_member']);
        self::assertSame('NO_MATCH_IN_EXAMINED_ARCHIVES_NOT_NO_DELISTINGS',$s->inspect($u->id,'1999-01-01','2000-12-31')['status']);
        $this->artisan('ii:historical-data taiwan-lifecycle-universe --user='.$u->id)->assertExitCode(0);
        Http::assertSentCount(1);
        $this->assertDatabaseCount('ii_twse_bulk_jobs',0);
        DB::table('ii_official_market_reference_archives')->where('source','TWSE_DELISTINGS')->update(['rights_reference'=>'invalid']);
        self::assertSame('HOLD_SOURCE_REVIEW',$s->inspect($u->id)['status']);
        $this->travelBack();
    }
}
