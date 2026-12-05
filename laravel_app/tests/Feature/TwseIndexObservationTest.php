<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseIndexObservation;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseIndexObservationTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_pilot_replays_market_price_index_without_admission_or_refresh():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
        // Captured shape and sample values from official public JSON inspected Dec 5;
        // HTTP is mocked, so this test is not local production acquisition evidence.
        $rows=[['Date'=>'1151201','OpeningIndex'=>'41118.57','HighestIndex'=>'42291.20','LowestIndex'=>'41118.57','ClosingIndex'=>'41540.04'],['Date'=>'1151202','OpeningIndex'=>'42262.38','HighestIndex'=>'42655.36','LowestIndex'=>'40884.15','ClosingIndex'=>'41252.01']];
        $raw=json_encode($rows,JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();
        Http::fake([TwseIndexObservation::URL=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);$s=TwseIndexObservation::SOURCE;$rights=TwseIndexObservation::RIGHTS;
        foreach([['incorrect rights reference',false],[$rights,true]] as [$r,$refresh]){
            try{$a->acquire($u->id,$s,'ALL',$r,'',$refresh);self::fail('Exact manual pilot required');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_INDEX_OPEN_PILOT_SCOPE',$e->getMessage());}
        }
        Http::assertNothingSent();
        $pilot=$a->acquire($u->id,$s,'ALL',$rights);
        self::assertSame('STORED',$pilot['status']);self::assertSame(2,$pilot['observations']);
        self::assertSame(hash('sha256',$raw),$pilot['source_sha256']);
        $local=$a->read($u->id,$s,'ALL');
        self::assertSame($pilot['source_sha256'],$local['source_sha256']);
        self::assertSame($rights,$local['rights_reference']);
        self::assertTrue($local['temporal_observation_recorded']);
        self::assertSame('2026-12-01',$local['rows'][0]['date']);
        self::assertSame('TAIEX_PRICE',$local['rows'][0]['index']);
        self::assertSame('PRICE_INDEX_POINTS',$local['rows'][0]['basis']);
        self::assertSame('41540.04',$local['rows'][0]['values']['close']);
        self::assertFalse($local['predictive_admitted']);self::assertFalse($local['calendar_complete_verified']);self::assertFalse($local['trading_authorized']);
        self::assertSame(0,$local['requests']);self::assertNull($a->read($u->id,$s,'ALL','2026-12-05'));
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$s,'ALL',$rights)['status']);
        Http::assertSentCount(1);
        foreach([[$rows[0],$rows[0]],[array_replace($rows[0],['Date'=>'1151130']),$rows[1]],[array_replace($rows[0],['Date'=>'1151206'])],[array_replace($rows[0],['HighestIndex'=>'1'])],[array_replace($rows[0],['ClosingIndex'=>'0'])],[array_replace($rows[0],['OpeningIndex'=>'4e4'])]] as $invalid){
            try{TwseIndexObservation::normalize($invalid);self::fail('Invalid price-index rows accepted');}catch(\RuntimeException $e){self::assertStringStartsWith('II_TWSE_INDEX_OPEN_',$e->getMessage());}
        }
    }
}
