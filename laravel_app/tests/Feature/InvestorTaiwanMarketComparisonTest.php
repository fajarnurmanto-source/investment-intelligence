<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\InvestorTaiwanMarketComparison;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseIndexObservation;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InvestorTaiwanMarketComparisonTest extends TestCase
{
    use RefreshDatabase;

    public function test_exact_dates_cutoff_lineage_and_read_only_investor_display():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $today=new \DateTimeImmutable('today',new \DateTimeZone('UTC'));
        $start=$today->modify('first day of previous month');
        $observed=$today->modify('-1 day');
        $this->travelTo(\Carbon\CarbonImmutable::instance($observed));
        $index=[];
        Http::preventStrayRequests();
        for($i=0;$i<4;$i++){
            $day=$start->modify("+$i days");$v=1000+10*$i;
            $index[]=['Date'=>sprintf('%03d%s',(int)$day->format('Y')-1911,$day->format('md')),'OpeningIndex'=>(string)$v,'HighestIndex'=>(string)($v+1),'LowestIndex'=>(string)($v-1),'ClosingIndex'=>(string)$v];
            $rows=[];
            foreach(['2330'=>100+2*$i,'2317'=>100+$i] as $code=>$p){
                if((string)$code==='2317'&&$i===1)continue;
                $rows[]=['Date'=>$day->format('Ymd'),'Code'=>(string)$code,'Name'=>'Fixture','OpeningPrice'=>(string)$p,'HighestPrice'=>(string)($p+1),'LowestPrice'=>(string)($p-1),'ClosingPrice'=>(string)$p,'TradeVolume'=>'1000'];
            }
            // A malformed issuer row must be distinguishable from an absent issuer.
            if($i===1)$rows[]=['Date'=>$day->format('Ymd'),'Code'=>'9999','Name'=>'Excluded fixture','OpeningPrice'=>'--','HighestPrice'=>'--','LowestPrice'=>'--','ClosingPrice'=>'--','TradeVolume'=>'0'];
            app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        }
        // Simulated source shape only, not real market or calendar acceptance.
        $raw=json_encode($index,JSON_THROW_ON_ERROR);
        Http::fake([TwseIndexObservation::URL=>Http::response($raw)]);
        self::assertSame('STORED',app(OfficialMarketReferenceArchive::class)->acquire($u->id,TwseIndexObservation::SOURCE,'ALL',TwseIndexObservation::RIGHTS)['status']);
        $this->travelBack();
        $cutoff=$today->format('Y-m-d');
        $read=app(UnifiedHistoricalMarketData::class);$s=app(InvestorTaiwanMarketComparison::class);
        $h=$read->read($u->id,'2330@XTAI',$start->format('Y-m-d'),$observed->format('Y-m-d'),$cutoff);
        $r=$s->inspect($u->id,$h);
        self::assertSame('DESCRIPTIVE_PRICE_COMPARISON_ONLY',$r['status']);
        self::assertSame(hash('sha256',$raw),$r['index_evidence']['source_sha256']);
        $m=$r['comparisons'][0]['measurement'];
        self::assertSame(4,$m['matched_observations']);
        self::assertEqualsWithDelta(6.0,$m['stock_close_change_pct'],1e-9);
        self::assertEqualsWithDelta(3.0,$m['index_close_change_pct'],1e-9);
        self::assertEqualsWithDelta(3.0,$m['difference_pp'],1e-9);
        foreach(['calendar_complete_verified','benchmark_verified','security_total_return_verified','predictive_admitted','model_training_admitted','trading_authorized'] as $flag)self::assertFalse($r[$flag]);
        self::assertSame(0,$r['requests']);
        $gap=$s->inspect($u->id,$read->read($u->id,'2317@XTAI',$start->format('Y-m-d'),$observed->format('Y-m-d'),$cutoff));
        self::assertSame('HOLD_UNMATCHED_OBSERVED_DATES',$gap['comparisons'][0]['status']);
        self::assertNull($gap['comparisons'][0]['measurement']);
        self::assertSame('ISSUER_NOT_IN_DAILY_SOURCE',$gap['comparisons'][0]['daily_gap_diagnosis'][0]['status']);
        $diagnostic=app(\App\Services\TaiwanLocalHistory::class);
        self::assertSame('NO_LOCAL_DAILY_ARCHIVE',$diagnostic->diagnoseDailyDate($u->id,'2330',$start->modify('+5 days')->format('Y-m-d'),$cutoff)['status']);
        self::assertSame('OBSERVED_AFTER_CUTOFF',$diagnostic->diagnoseDailyDate($u->id,'2330',$start->format('Y-m-d'),$observed->format('Y-m-d'))['status']);
        self::assertSame('VALID_ROW_AVAILABLE',$diagnostic->diagnoseDailyDate($u->id,'2330',$start->format('Y-m-d'),$cutoff)['status']);
        $excludedDate=$start->modify('+1 day')->format('Y-m-d');
        $excluded=$diagnostic->diagnoseDailyDate($u->id,'9999',$excludedDate,$cutoff);
        self::assertSame('ROW_EXCLUDED_BY_VALIDATION',$excluded['status']);
        $this->artisan('ii:twse-daily-diagnosis',['code'=>'9999','--user'=>$u->id,'--date'=>$excludedDate,'--as-of'=>$cutoff])
            ->expectsOutput(json_encode($excluded,JSON_PRETTY_PRINT|JSON_THROW_ON_ERROR))->assertExitCode(0);
        $this->artisan('ii:twse-daily-diagnosis',['code'=>'9999','--user'=>$u->id,'--date'=>$cutoff,'--as-of'=>$cutoff])
            ->expectsOutput('II_TAIWAN_DAILY_DIAGNOSIS_FAILED')->assertExitCode(1);


        $prior=$s->inspect($u->id,$read->read($u->id,'2330@XTAI',$start->format('Y-m-d'),$observed->modify('-1 day')->format('Y-m-d'),$observed->format('Y-m-d')));
        self::assertSame('HOLD_NO_INDEX_AT_CUTOFF',$prior['status']);
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()
            ->assertSee('Perbandingan dengan indeks pasar Taiwan')->assertSee('6,00%')->assertSee('3,00 poin persentase')->assertSee('bukan abnormal return')
            ->assertViewHas('detail',fn($d)=>$d['market_comparison']['status']==='DESCRIPTIVE_PRICE_COMPARISON_ONLY'&&$d['market_comparison']['predictive_admitted']===false);
        Http::assertSentCount(1);
        $other=User::factory()->create();
        $this->expectExceptionMessage('II_INVESTOR_COMPARISON_OWNER');
        $s->inspect($other->id,$h);
    }
}
