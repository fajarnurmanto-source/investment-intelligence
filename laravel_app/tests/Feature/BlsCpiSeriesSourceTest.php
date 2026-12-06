<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\BlsCpiSeriesSource as B;
use App\Services\ExtendedMarketHistory;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class BlsCpiSeriesSourceTest extends TestCase
{
    use RefreshDatabase;
    public function test_bounded_public_api_original_cutoff_and_provider_stop():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $id='CUUR0000SA0';$url=B::url($id);
        $raw=json_encode(['status'=>'REQUEST_SUCCEEDED','message'=>[],'Results'=>['series'=>[['seriesID'=>$id,'data'=>[
            ['year'=>'2025','period'=>'M02','value'=>'319.082','footnotes'=>[['code'=>'P','text'=>'Fixture note']]],
            ['year'=>'2025','period'=>'M01','value'=>'317.671','footnotes'=>[[]]],
            ['year'=>'2024','period'=>'M13','value'=>'313.689','footnotes'=>[[]]],
        ]]]]],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([$url=>Http::sequence()->push($raw,200)->push('',402)]);
        $s=app(ExtendedMarketHistory::class);$h=app(UnifiedHistoricalMarketData::class);
        self::assertSame('STORED',$s->acquire($u->id,B::SOURCE,$id)['status']);
        $r=$s->read($u->id,B::SOURCE,$id);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        self::assertSame(['2025-01-01','2025-02-01'],array_column($r['rows'],'date'));
        self::assertSame('319.082',$r['rows'][1]['value']);self::assertSame('SOURCE_FOOTNOTE_PRESENT',$r['rows'][1]['observation_status']);
        self::assertSame(1,$r['excluded_annual_observations']);self::assertFalse($r['publication_vintage_verified']);
        self::assertNull($s->read($u->id,B::SOURCE,$id,'2025-03-05'));
        self::assertSame(0,$s->acquire($u->id,B::SOURCE,$id)['requests']);
        self::assertSame('NO_LOCAL_RELEASE',$h->releaseVintage($u->id,'2025-02-12','2025-03-06')['status']);
        $this->travel(1)->days();
        $r=$h->crossAsset($u->id,$id,'2025-01-01','2025-02-28','2025-03-06',B::SOURCE);
        self::assertSame(2,$r['observations']);self::assertFalse($r['historical_vintage_verified']);
        $overview=$h->crossAssetOverview($u->id,'2025-03-06',['headquarters_country'=>'US']);
        $row=array_column($overview['series'],null,'identity')[$id];
        self::assertSame('LOCAL_REFERENCE_ONLY',$row['status']);self::assertSame('319.082',$row['value']);
        $policy=app(ZeroCostAcquisitionPolicy::class);
        $policy->assertAllowed(new Request('GET',$url));
        foreach([$url.'?registrationkey=bad',B::BASE.'OTHER',str_replace('https://','http://',$url)] as $bad){
            try{$policy->assertAllowed(new Request('GET',$bad));self::fail('Unexpected allow');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_ZERO_COST_',$e->getMessage());}
        }
        foreach([str_replace($id,'CUSR0000SA0',$raw),str_replace('"M01"','"M02"',$raw),str_replace('"317.671"','"-"',$raw),str_replace('"M02"','"M03"',$raw)] as $bad){
            try{B::normalize($id,$bad);self::fail('Invalid series accepted');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_BLS_SERIES_',$e->getMessage());}
        }
        self::assertSame('BLOCKED_COST',$s->acquire($u->id,B::SOURCE,$id,true)['status']);
        $this->travel(2)->days();
        self::assertSame('BLOCKED_COST',$s->acquire($u->id,B::SOURCE,'CUSR0000SA0')['status']);
        self::assertSame(hash('sha256',$raw),$s->read($u->id,B::SOURCE,$id)['source_sha256']);
        Http::assertSentCount(2);
        $this->travelBack();
    }
}
