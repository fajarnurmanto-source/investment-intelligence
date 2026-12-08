<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,TaiwanHistoricalUniverse,ZeroCostAcquisitionPolicy};
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanHistoricalUniverseTest extends TestCase
{
    use RefreshDatabase;
    private function owner():int{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $rows=[];foreach(['2330','2303','2317'] as $code)$rows[]=['Date'=>'20261208','Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        return $u->id;
    }
    private function archive(int $owner,string $code,array $days):void{
        $rows=[];foreach($days as $day)$rows[]=['date'=>$day,'stock_id'=>$code,'open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000];
        $raw=json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR);
        DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$owner,'code'=>$code,'month'=>'2009-12','status'=>'STORED',
            'raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),
            'source_url'=>FinMindHistoryFallback::monthlyUrl($code,'2009-12'),'rights_reference'=>FinMindHistoryFallback::RIGHTS,
            'observations'=>count($rows),'updated_at'=>now('UTC')]);
    }
    public function test_candidate_coverage_and_shared_dates_without_admission_or_queue_writes():void{
        $owner=$this->owner();$s=app(TaiwanHistoricalUniverse::class);Http::fake();
        self::assertSame('MISSING_LOCAL_ARCHIVES',$s->inspect($owner)['status']);
        $this->archive($owner,'2330',['2009-12-01','2009-12-02']);
        $this->archive($owner,'2303',['2009-12-02','2009-12-03']);
        $r=$s->inspect($owner);
        self::assertSame('PARTIAL_CANDIDATE_ARCHIVE',$r['status']);
        self::assertSame(2,$r['source_archive_candidates']);
        self::assertSame(1,$r['pairs'][0]['shared_observed_dates']);
        self::assertNull($r['pairs'][1]['shared_observed_dates']);self::assertNull($r['all_candidate_shared_dates']);
        $this->archive($owner,'2317',['2009-12-02','2009-12-04']);
        $r=$s->inspect($owner);
        self::assertSame('ALL_CANDIDATE_ARCHIVES_PRESENT_NOT_UNIVERSE_VERIFIED',$r['status']);
        self::assertSame(1,$r['all_candidate_shared_dates']);
        self::assertFalse($r['historical_universe_verified']);self::assertFalse($r['survivorship_bias_controlled']);
        self::assertFalse($r['new_production_dispatch_allowed']);self::assertFalse($r['predictive_admitted']);
        self::assertSame($r,$s->inspect($owner));self::assertFalse($r['candidates']['2303@XTAI']['production_depth_scope']);
        $this->artisan('ii:historical-data taiwan-depth-universe --user='.$owner)->assertExitCode(0);
        DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2303'])->update(['source_sha256'=>str_repeat('0',64)]);
        $r=$s->inspect($owner);self::assertSame('HOLD_CANDIDATE_REVIEW',$r['status']);
        self::assertSame('HOLD_SOURCE_INTEGRITY',$r['candidates']['2303@XTAI']['status']);
        self::assertNull($r['pairs'][0]['shared_observed_dates']);
        $this->assertDatabaseCount('ii_twse_bulk_jobs',0);Http::assertNothingSent();$this->travelBack();
    }
    public function test_early_issuer_pilot_exact_url_and_isolated_flag():void{
        $old=getenv('II_PROBE_FINMIND_UNIVERSE');$gh=getenv('GITHUB_ACTIONS');$policy=new ZeroCostAcquisitionPolicy();
        $url=FinMindHistoryFallback::monthlyUrl('2303','2009-12');
        try{
            putenv('GITHUB_ACTIONS=true');putenv('II_PROBE_FINMIND_UNIVERSE=false');
            try{$policy->assertAllowed(new Request('GET',$url));self::fail('disabled pilot');}
            catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
            putenv('II_PROBE_FINMIND_UNIVERSE=true');$policy->assertAllowed(new Request('GET',$url));
            foreach([FinMindHistoryFallback::monthlyUrl('2303','2009-11'),FinMindHistoryFallback::monthlyUrl('2317','2009-12'),$url.'&token=bad'] as $invalid){
                try{$policy->assertAllowed(new Request('GET',$invalid));self::fail('expanded scope');}
                catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
            }
            putenv('GITHUB_ACTIONS=false');self::assertFalse(FinMindHistoryFallback::universePilot('2303','2009-12'));
        }finally{
            putenv($old===false?'II_PROBE_FINMIND_UNIVERSE':'II_PROBE_FINMIND_UNIVERSE='.$old);
            putenv($gh===false?'GITHUB_ACTIONS':'GITHUB_ACTIONS='.$gh);
        }
    }
}
