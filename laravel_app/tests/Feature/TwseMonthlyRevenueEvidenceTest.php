<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\IssuerReferenceProfiles;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseMonthlyRevenueEvidence;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseMonthlyRevenueEvidenceTest extends TestCase
{
    use RefreshDatabase;
    private function owner():User{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        Http::preventStrayRequests();
        // The shared fixture harness substitutes a permissive transport policy.
        // This source qualification must exercise the real production allowlist.
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        return $u;
    }
    private function fixture():array{
        return ['出表日期'=>'1141120','資料年月'=>'11410','公司代號'=>'2330','公司名稱'=>'台積電','產業別'=>'半導體業',
            '營業收入-當月營收'=>'100000','營業收入-上月營收'=>'90000','營業收入-去年當月營收'=>'80000',
            '營業收入-上月比較增減(%)'=>'14.658949962741477','營業收入-去年同月增減(%)'=>'59.709757600700904',
            '累計營業收入-當月累計營收'=>'900000','累計營業收入-去年累計營收'=>'800000','累計營業收入-前期比較增減(%)'=>'43.29045540365918','備註'=>''];
    }
    public function test_exact_pilot_archive_profile_and_cutoff_no_extra_requests():void{
        $u=$this->owner();
        $p=['出表日期'=>'1141120','公司代號'=>'2330','公司名稱'=>'台積電','產業別'=>'24','外國企業註冊地國'=>'－','營利事業統一編號'=>'12345678','上市日期'=>'19940905'];
        $raw=json_encode([$this->fixture()],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $updated=$this->fixture();$updated['出表日期']='1141129';$updated['營業收入-當月營收']='100100';
        $newRaw=json_encode([$updated],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Http::fake([IssuerReferenceProfiles::TWSE_URL=>Http::response(json_encode([$p],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE)),TwseMonthlyRevenueEvidence::URL=>Http::sequence()->push($raw)->push($newRaw)]);
        $a=app(OfficialMarketReferenceArchive::class);$s=app(TwseMonthlyRevenueEvidence::class);
        $source=TwseMonthlyRevenueEvidence::SOURCE;$rights=TwseMonthlyRevenueEvidence::RIGHTS;
        foreach([['not the reviewed rights reference',false],[$rights,true]] as [$r,$refresh]){
            try{$a->acquire($u->id,$source,'ALL',$r,'',$refresh);self::fail('Unqualified pilot');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REVENUE_PILOT_SCOPE',$e->getMessage());}
        }
        Http::assertNothingSent();
        self::assertSame('STORED',$a->acquire($u->id,'TWSE_ISSUER_PROFILES','ALL',IssuerReferenceProfiles::TWSE_RIGHTS)['status']);
        $receipt=$a->acquire($u->id,$source,'ALL',$rights);
        self::assertSame('STORED',$receipt['status']);
        self::assertSame(hash('sha256',$raw),$receipt['source_sha256']);
        self::assertSame(1,$receipt['observations']);
        self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20')['status']);
        $this->travel(1)->days();
        $v=$s->inspect($u->id,'2330@XTAI','2025-11-21');
        self::assertSame('SOURCE_REPORTED_MONTH_RESEARCH_ONLY',$v['status']);
        self::assertSame('2025-10',$v['row']['month_reported']);
        self::assertSame('2025-11-20',$v['row']['report_date']);
        self::assertSame('100000',$v['row']['values']['monthly_revenue_reported']);
        self::assertSame('14.658949962741477',$v['row']['values']['month_change_pct_reported']);
        self::assertSame('59.709757600700904',$v['row']['values']['year_change_pct_reported']);
        self::assertSame('43.29045540365918',$v['row']['values']['cumulative_change_pct_reported']);
        self::assertSame(hash('sha256',$raw),$v['source_sha256']);
        $store=app(\App\Services\PointInTimeFeatureStore::class);$context=app(\App\Services\UnifiedPitContext::class);
        $early=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-01','2025-11-19','2025-11-20');
        self::assertArrayNotHasKey('twse_revenue_evidence',$context->build($u->id,$early['id']));
        $snapshot=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-01','2025-11-20','2025-11-21');
        $pack=$context->build($u->id,$snapshot['id']);
        self::assertSame($v,$pack['twse_revenue_evidence']);
        self::assertEqualsWithDelta(59.709757600700904,$pack['twse_reported_factors']['values']['twse_month_revenue_yoy_pct'],1e-10);
        self::assertSame('2025-10',$pack['twse_reported_factors']['periods']['twse_month_revenue_yoy_pct']);
        self::assertSame($v['source_sha256'],$pack['twse_reported_factors']['evidence']['twse_month_revenue_yoy_pct']['source_sha256']);
        $study=app(\App\Services\UnifiedFactorResearch::class)->study($u->id,[$snapshot['id']],'exchange',[$pack['id']]);
        self::assertEqualsWithDelta(59.709757600700904,$study['rows'][0]['raw']['twse_month_revenue_yoy'],1e-10);
        self::assertFalse($study['predictive_admitted']);
        foreach(['historical_identity_verified','original_filing_vintage_verified','historical_coverage_verified','ttm_verified','valuation_admitted','model_training_admitted','predictive_admitted','trading_authorized'] as $flag)self::assertFalse($v[$flag]);
        self::assertTrue($a->read($u->id,$source,'ALL')['temporal_observation_recorded']);
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$source,'ALL',$rights)['status']);
        $this->artisan('ii:twse-revenue',['identity'=>'2330@XTAI','--user'=>$u->id])->assertSuccessful();
        Http::assertSentCount(2);
        // Existing single-owner scheduler can refresh the known public source
        // after its normal interval, without another rights entry.
        $queue=app(\App\Services\ExtendedHistoryQueue::class);
        $queue->enrollPublicReferences($u->id);
        self::assertSame('ALREADY_STORED',$queue->tick($u->id,$source)['status']);
        Http::assertSentCount(2);
        $this->travel(8)->days();
        self::assertSame('STORED',$queue->tick($u->id,$source)['status']);
        self::assertSame(hash('sha256',$newRaw),$a->read($u->id,$source,'ALL')['source_sha256']);
        self::assertSame(hash('sha256',$raw),$a->read($u->id,$source,'ALL','2025-11-29')['source_sha256']);
        self::assertSame($pack,$context->build($u->id,$snapshot['id']));
        self::assertSame(2,DB::table('ii_official_market_reference_archives')->where(['user_id'=>$u->id,'source'=>$source])->count());
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$source,'ALL','')['status']);
        Http::assertSentCount(3);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->expectExceptionMessage('II_TWSE_REVENUE_SCOPE');$s->inspect($other->id,'2330@XTAI');
    }
    public function test_malformed_response_is_not_archived_and_cooldown_is_respected():void{
        $u=$this->owner();$a=app(OfficialMarketReferenceArchive::class);
        Http::fake([TwseMonthlyRevenueEvidence::URL=>Http::response('[{"資料年月":"11410"}]')]);
        $failure=$a->acquire($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL',TwseMonthlyRevenueEvidence::RIGHTS);
        self::assertSame('RETRY',$failure['status']);
        self::assertSame('NORMALIZATION',$failure['failure_stage']);
        self::assertSame('II_TWSE_REVENUE_SCHEMA',$failure['reason']);
        self::assertSame('2025-11-21 12:00:00',$failure['next_at']);
        self::assertSame($failure['next_at'],DB::table('ii_official_market_reference_runs')->where('source',TwseMonthlyRevenueEvidence::SOURCE)->first()->next_at);
        self::assertNull($a->read($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL'));
        self::assertSame('COOLDOWN',$a->acquire($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL',TwseMonthlyRevenueEvidence::RIGHTS)['status']);
        Http::assertSentCount(1);
    }
    public function test_payment_required_is_sticky_and_exact_endpoint_only():void{
        $u=$this->owner();$a=app(OfficialMarketReferenceArchive::class);
        $policy=app(ZeroCostAcquisitionPolicy::class);
        $policy->assertAllowed(new Request('GET',TwseMonthlyRevenueEvidence::URL));
        foreach([new Request('POST',TwseMonthlyRevenueEvidence::URL),new Request('GET',TwseMonthlyRevenueEvidence::URL.'?date=202511'),new Request('GET',TwseMonthlyRevenueEvidence::URL,['Authorization'=>'Bearer fixture'])] as $request){
            $rejection=null;
            try{$policy->assertAllowed($request);}catch(\RuntimeException $e){$rejection=$e->getMessage();}
            self::assertNotNull($rejection,'Unexpected transport scope: '.$request->getMethod().' '.$request->getUri());
            self::assertStringStartsWith('II_ZERO_COST_',$rejection);
        }
        Http::fake([TwseMonthlyRevenueEvidence::URL=>Http::response('',402)]);
        $failure=$a->acquire($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL',TwseMonthlyRevenueEvidence::RIGHTS);
        self::assertSame('BLOCKED_COST',$failure['status']);
        self::assertSame('TRANSPORT',$failure['failure_stage']);
        self::assertSame('BLOCKED_COST',$failure['reason']);
        self::assertNull($failure['next_at']);
        self::assertSame($failure['next_at'],DB::table('ii_official_market_reference_runs')->where('source',TwseMonthlyRevenueEvidence::SOURCE)->first()->next_at);
        $this->travel(2)->days();
        self::assertSame('BLOCKED_COST',$a->acquire($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL',TwseMonthlyRevenueEvidence::RIGHTS)['status']);
        self::assertNull($a->read($u->id,TwseMonthlyRevenueEvidence::SOURCE,'ALL'));
        Http::assertSentCount(1);
    }
    public function test_dates_duplicates_and_invalid_amounts_fail_closed():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $r=$this->fixture();
        foreach([['資料年月','11411','II_TWSE_REVENUE_DATE'],['出表日期','1141131','II_TWSE_REVENUE_DATE'],['營業收入-當月營收','1e6','II_TWSE_REVENUE_DECIMAL'],['營業收入-當月營收','1.123456789','II_TWSE_REVENUE_DECIMAL'],['營業收入-上月比較增減(%)','1.'.str_repeat('2',33),'II_TWSE_REVENUE_DECIMAL'],['營業收入-上月比較增減(%)','1e-6','II_TWSE_REVENUE_DECIMAL'],['營業收入-當月營收','','II_TWSE_REVENUE_MISSING_AMOUNT']] as [$key,$value,$reason]){
            $v=$r;$v[$key]=$value;
            try{TwseMonthlyRevenueEvidence::normalize([$v]);self::fail('Invalid row');}catch(\RuntimeException $e){self::assertSame($reason,$e->getMessage());}
        }
        $this->expectExceptionMessage('II_TWSE_REVENUE_DUPLICATE');TwseMonthlyRevenueEvidence::normalize([$r,$r]);
    }
}
