<?php
namespace Tests\Feature;

use App\Services\HistoricalDepthPlanner;
use App\Services\FreeResearchSourceRegistry;
use App\Services\FinMindHistoryFallback;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class HistoricalDepthPlannerTest extends TestCase
{
    use \Illuminate\Foundation\Testing\RefreshDatabase;
    private function study(int $h,int $n):array {
        return ['horizon_observations'=>$h,'matured_windows'=>16,'unknown_outcome_windows'=>1,
            'sample_capacity'=>['available_observations'=>$n,'optimistic_min_observations_fitted'=>21+81*$h,
                'optimistic_min_observations_adaptive'=>21+122*$h,
                'optimistic_additional_observations_fitted'=>max(0,21+81*$h-$n),
                'optimistic_additional_observations_adaptive'=>max(0,21+122*$h-$n)]];
    }
    public function test_depth_plan_uses_nested_horizon_deficits_without_dispatch():void {
        Http::fake();
        $p=app(HistoricalDepthPlanner::class);
        $r=$p->plan('2330@XTAI','raw','2010-01-04','2025-01-03',[$this->study(5,1000),$this->study(60,1000)]);
        self::assertSame(60,$r['priority_horizon_observations']);
        self::assertSame(3881,$r['horizons'][0]['additional_observations_fitted']);
        self::assertSame(6341,$r['horizons'][0]['additional_observations_adaptive']);
        self::assertSame(['pinned_global','finmind_pre2010_candidate','twse_close_pre2010_candidate'],array_column($r['source_candidates'],'id'));
        self::assertSame([false,false,false],array_column($r['source_candidates'],'dispatch_allowed'));
        self::assertSame([],app(FreeResearchSourceRegistry::class)->eligible('XTAI','historical_depth_candidate'));
        $g=$p->plan('AAPL@XNAS','adjusted','2010-01-04','2025-01-03',[$this->study(60,1000)]);
        self::assertSame(['pinned_global'],array_column($g['source_candidates'],'id'));
        $ok=$p->plan('AAPL@XNAS','adjusted','1990-01-01','2025-01-03',[$this->study(60,8000)]);
        self::assertSame('NO_OPTIMISTIC_DEPTH_DEFICIT_NOT_VALIDATION',$ok['status']);
        self::assertSame([],$ok['source_candidates']);self::assertFalse($ok['predictive_admitted']);
        self::assertSame(0,$r['requests']);self::assertSame(0,$r['queue_writes']);Http::assertNothingSent();
    }
    public function test_pre2010_pilot_does_not_allow_arbitrary_history_or_normal_runtime():void {
        $old=getenv('II_PROBE_FINMIND_PRE2010');$github=getenv('GITHUB_ACTIONS');
        $url=FinMindHistoryFallback::URL.'?dataset=TaiwanStockPrice&data_id=2330&start_date=2009-12-01&end_date=2009-12-31';
        $policy=new ZeroCostAcquisitionPolicy();
        try{
            putenv('GITHUB_ACTIONS=true');putenv('II_PROBE_FINMIND_PRE2010=false');
            self::assertFalse(FinMindHistoryFallback::pre2010Pilot('2330','2009-12'));
            try{$policy->assertAllowed(new Request('GET',$url));self::fail('scope accepted');}
            catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
            putenv('II_PROBE_FINMIND_PRE2010=true');
            self::assertTrue(FinMindHistoryFallback::pre2010Pilot('2330','2009-12'));
            self::assertFalse(FinMindHistoryFallback::pre2010Pilot('2317','2009-12'));
            self::assertFalse(FinMindHistoryFallback::pre2010Pilot('2330','2009-11'));
            $policy->assertAllowed(new Request('GET',$url));
            foreach([str_replace('2330','2317',$url),str_replace('2009-12','2009-11',$url),$url.'&token=x'] as $invalid){
                try{$policy->assertAllowed(new Request('GET',$invalid));self::fail('scope accepted');}
                catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
            }
            putenv('GITHUB_ACTIONS=false');
            self::assertFalse(FinMindHistoryFallback::pre2010Pilot('2330','2009-12'));
        }finally{
            putenv($old===false?'II_PROBE_FINMIND_PRE2010':'II_PROBE_FINMIND_PRE2010='.$old);
            putenv($github===false?'GITHUB_ACTIONS':'GITHUB_ACTIONS='.$github);
        }
    }
}
