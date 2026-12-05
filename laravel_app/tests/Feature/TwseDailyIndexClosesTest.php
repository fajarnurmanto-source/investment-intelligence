<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseDailyIndexCloses;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseDailyIndexClosesTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_four_indices_replay_and_no_unqualified_refresh():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
        // Official Dec 4 sample fields and closes, mocked transport, not production acceptance.
        $rows=[];
        foreach(['發行量加權股價指數'=>'40963.46','發行量加權股價報酬指數'=>'94731.26','臺灣50指數'=>'38491.75','臺灣50報酬指數'=>'89056.57','寶島股價指數'=>'45101.17'] as $n=>$v)
            $rows[]=['日期'=>'1151204','指數'=>$n,'收盤指數'=>$v,'特殊處理註記'=>''];
        $raw=json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Http::preventStrayRequests();Http::fake([TwseDailyIndexCloses::URL=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);$s=TwseDailyIndexCloses::SOURCE;$rights=TwseDailyIndexCloses::RIGHTS;
        foreach([['incorrect rights reference',false],[$rights,true]] as [$r,$refresh]){
            try{$a->acquire($u->id,$s,'ALL',$r,'',$refresh);self::fail('Exact pilot required');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_INDEX_CLOSE_PILOT_SCOPE',$e->getMessage());}
        }
        Http::assertNothingSent();
        $p=$a->acquire($u->id,$s,'ALL',$rights);
        self::assertSame('STORED',$p['status']);self::assertSame(4,$p['observations']);self::assertSame(hash('sha256',$raw),$p['source_sha256']);
        $r=$a->read($u->id,$s,'ALL');$by=array_column($r['rows'],null,'index');
        self::assertSame('40963.46',$by['TAIEX_PRICE']['close']);
        self::assertSame('94731.26',$by['TAIEX_TOTAL_RETURN']['close']);
        self::assertSame('38491.75',$by['TAIWAN50_PRICE']['close']);
        self::assertSame('89056.57',$by['TAIWAN50_TOTAL_RETURN']['close']);
        self::assertSame('TOTAL_RETURN_INDEX_POINTS',$by['TAIEX_TOTAL_RETURN']['basis']);
        self::assertSame('PRICE_INDEX_POINTS',$by['TAIEX_PRICE']['basis']);
        self::assertSame('2026-12-04',$by['TAIWAN50_PRICE']['date']);
        self::assertSame($rights,$r['rights_reference']);self::assertTrue($r['temporal_observation_recorded']);
        self::assertSame($p['source_sha256'],$r['source_sha256']);self::assertSame(0,$r['requests']);
        self::assertFalse($r['predictive_admitted']);self::assertFalse($r['calendar_complete_verified']);self::assertFalse($r['trading_authorized']);
        self::assertNull($a->read($u->id,$s,'ALL','2026-12-05'));
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$s,'ALL',$rights)['status']);
        Http::assertSentCount(1);
        foreach([array_slice($rows,1),array_merge($rows,[$rows[0]]),array_replace($rows,[0=>array_replace($rows[0],['日期'=>'1151206'])]),array_replace($rows,[0=>array_replace($rows[0],['日期'=>'1151203'])]),array_replace($rows,[0=>array_replace($rows[0],['收盤指數'=>'0'])]),array_replace($rows,[0=>array_replace($rows[0],['特殊處理註記'=>'review'])])] as $bad){
            try{TwseDailyIndexCloses::normalize($bad);self::fail('Malformed selected cohort accepted');}catch(\RuntimeException $e){self::assertStringStartsWith('II_TWSE_INDEX_CLOSE_',$e->getMessage());}
        }
    }
}
