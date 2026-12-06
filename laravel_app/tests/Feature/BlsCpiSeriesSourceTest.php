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

    public function test_documented_missing_period_is_archived_without_imputation_and_visible_at_cutoff():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-12-20 12:00:00','UTC'));
        $id='CUUR0000SA0';
        $gap=['year'=>'2025','period'=>'M10','value'=>'-','footnotes'=>[['code'=>'X','text'=>'Data unavailable due to the 2025 lapse in appropriations.']]];
        $before=['year'=>'2025','period'=>'M09','value'=>'324.800','footnotes'=>[[]]];
        $after=['year'=>'2025','period'=>'M11','value'=>'324.900','footnotes'=>[[]]];
        $make=fn($data)=>json_encode(['status'=>'REQUEST_SUCCEEDED','message'=>[],'Results'=>['series'=>[['seriesID'=>$id,'data'=>$data]]]],JSON_THROW_ON_ERROR);
        $raw=$make([$after,$gap,$before]);
        Http::preventStrayRequests();Http::fake([B::url($id)=>Http::response($raw)]);
        $s=app(ExtendedMarketHistory::class);$h=app(UnifiedHistoricalMarketData::class);
        self::assertSame('STORED',$s->acquire($u->id,B::SOURCE,$id)['status']);
        $r=$s->read($u->id,B::SOURCE,$id);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        self::assertSame(['2025-09-01','2025-11-01'],array_column($r['rows'],'date'));
        self::assertSame(['2025-10-01'],$r['excluded_dates']);
        self::assertSame('SOURCE_REPORTED_MISSING',$r['missing_observations'][0]['status']);
        self::assertSame($gap['footnotes'],$r['missing_observations'][0]['footnotes']);
        self::assertSame(3,$r['source_rows']);self::assertSame(2,$r['observations']);
        $this->travel(1)->days();
        $onlyGap=$h->crossAsset($u->id,$id,'2025-10-01','2025-10-31','2025-12-21',B::SOURCE);
        self::assertSame('NO_LOCAL_OBSERVATIONS',$onlyGap['status']);self::assertSame([],$onlyGap['rows']);
        self::assertSame(['2025-10-01'],$onlyGap['excluded_dates']);self::assertCount(1,$onlyGap['missing_observations']);
        $onlyNov=$h->crossAsset($u->id,$id,'2025-11-01','2025-11-30','2025-12-21',B::SOURCE);
        self::assertSame([],$onlyNov['missing_observations']);
        $overview=array_column($h->crossAssetOverview($u->id,'2025-12-21',['headquarters_country'=>'US'])['series'],null,'identity')[$id];
        self::assertSame('324.900',$overview['value']);self::assertCount(1,$overview['missing_observations']);
        self::assertFalse($h->crossAssetOverview($u->id,'2025-12-21')['model_training_admitted']);
        foreach([array_replace($gap,['footnotes'=>[[]]]),array_replace($gap,['value'=>'0']),array_replace($gap,['footnotes'=>[['code'=>'X']]])] as $bad){
            try{B::normalize($id,$make([$before,$bad,$after]));self::fail('Invalid missing value accepted');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_BLS_SERIES_',$e->getMessage());}
        }
        self::assertSame(0,$s->acquire($u->id,B::SOURCE,$id)['requests']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_verified_continuity_reuses_original_then_refreshes_and_preserves_cost_stop():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-12-20 12:00:00','UTC'));
        $id='CUUR0000SA0';$other='CUSR0000SA0';
        $raw=json_encode(['status'=>'REQUEST_SUCCEEDED','message'=>[],'Results'=>['series'=>[['seriesID'=>$id,'data'=>[['year'=>'2025','period'=>'M11','value'=>'324.900','footnotes'=>[[]]]]]]]],JSON_THROW_ON_ERROR);
        $revised=str_replace('324.900','324.901',$raw);
        Http::preventStrayRequests();Http::fake([B::url($id)=>Http::sequence()->push($raw)->push($revised)->push('',402)]);
        $a=app(ExtendedMarketHistory::class);$q=app(\App\Services\ExtendedHistoryQueue::class);
        $reject=function(callable $f,string $expected){
            $reason=null;try{$f();}catch(\InvalidArgumentException $e){$reason=$e->getMessage();}
            self::assertSame($expected,$reason);
        };
        $reject(fn()=>$q->activateVerified($u->id,B::SOURCE,B::RIGHTS,[$id]),'II_BLS_SERIES_PILOT_REQUIRED');
        self::assertFalse($q->status($u->id,B::SOURCE)['enabled']);
        Http::assertNothingSent();
        self::assertSame('STORED',$a->acquire($u->id,B::SOURCE,$id)['status']);
        $reject(fn()=>$q->activateVerified($u->id,B::SOURCE,B::RIGHTS,[$id,$other]),'II_BLS_SERIES_PILOT_REQUIRED');
        $reject(fn()=>$q->configure($u->id,B::SOURCE,true,B::RIGHTS),'II_BLS_VERIFIED_ACTIVATION_REQUIRED');
        $reject(fn()=>$q->activateVerified($u->id,B::SOURCE,'Incorrect rights reference',[$id]),'II_BLS_QUEUE_RIGHTS');
        self::assertSame([], $q->status($u->id,B::SOURCE)['jobs']);
        $r=$q->activateVerified($u->id,B::SOURCE,B::RIGHTS,[$id]);
        self::assertSame('VERIFIED_SCOPE_ACTIVATED',$r['status']);self::assertSame(1,$r['inserted']);self::assertSame(0,$r['requests']);
        $r=$q->tick($u->id,B::SOURCE);
        self::assertSame('ALREADY_STORED',$r['status']);self::assertSame(0,$r['requests']);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        self::assertSame('2025-12-27 12:00:00',$q->status($u->id,B::SOURCE)['next_due_at']);
        $this->travel(6)->days();
        self::assertSame('IDLE',$q->tick($u->id,B::SOURCE)['status']);
        $this->travel(1)->days();
        $r=$q->tick($u->id,B::SOURCE);
        self::assertSame('STORED',$r['status']);self::assertSame(hash('sha256',$revised),$r['source_sha256']);
        self::assertSame(hash('sha256',$raw),$a->read($u->id,B::SOURCE,$id,'2025-12-27')['source_sha256']);
        self::assertSame(hash('sha256',$revised),$a->read($u->id,B::SOURCE,$id)['source_sha256']);
        self::assertSame(2,DB::table('ii_market_history_evidence')->where('source',B::SOURCE)->count());
        $this->travel(7)->days();
        self::assertSame('BLOCKED_COST',$q->tick($u->id,B::SOURCE)['status']);
        $q->configure($u->id,B::SOURCE,false);
        self::assertSame('BLOCKED_COST',$q->activateVerified($u->id,B::SOURCE,B::RIGHTS,[$id])['status']);
        self::assertFalse($q->status($u->id,B::SOURCE)['enabled']);
        self::assertSame('BLOCKED_COST',$q->status($u->id,B::SOURCE)['provider_status']);
        self::assertSame(hash('sha256',$revised),$a->read($u->id,B::SOURCE,$id)['source_sha256']);
        Http::assertSentCount(3);$this->travelBack();
    }
}
