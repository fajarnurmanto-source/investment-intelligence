<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\PointInTimeFeatureStore;
use App\Services\ProspectiveValidationProtocol;
use App\Services\ShadowOutcomeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ShadowOutcomeLedgerTest extends TestCase {
    use RefreshDatabase;
    private function daily(int $owner,string $day,array $prices):void {
        $rows=[];
        foreach($prices as $code=>$price)$rows[]=['Date'=>str_replace('-','',$day),'Code'=>(string)$code,'Name'=>'Fixture '.$code,
            'OpeningPrice'=>(string)$price,'HighestPrice'=>(string)($price+1),'LowestPrice'=>(string)($price-1),'ClosingPrice'=>(string)$price,'TradeVolume'=>'1000'];
        app(GlobalResearchWarehouse::class)->storeTwse($owner,json_encode($rows,JSON_THROW_ON_ERROR));
    }
    private function setupShadowFixtures():array {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01','UTC'));
        $this->daily($u->id,'2025-01-31',['2330'=>100,'2317'=>110]);
        $this->travel(1)->days();$s=app(PointInTimeFeatureStore::class);
        $a=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-31','2025-01-31','2025-02-02');
        $b=$s->build($u->id,'2317@XTAI','TWSE_DAILY','2025-01-31','2025-01-31','2025-02-02');
        $p=app(ProspectiveValidationProtocol::class)->register($u->id,$a['id'],$b['id'],'2025-02-04','2025-03-06');
        return [$u,$p,$s,$a];
    }
    public function test_prospective_issue_then_mature_and_report_without_fabricated_forecasts():void {
        [$u,$p,$s,$a]=$this->setupShadowFixtures();$ledger=app(ShadowOutcomeLedger::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-03','UTC'));
        $this->daily($u->id,'2025-02-03',['2330'=>100]);
        $this->travel(1)->days();
        $snap=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-02-03','2025-02-03','2025-02-04');
        $issue=$ledger->issue($u->id,$p['id'],$snap['id'],'2025-02-06');
        self::assertSame('ABSTAIN',$issue['decision']);self::assertNull($issue['forecast']);self::assertFalse($issue['trading_authorized']);
        self::assertSame($issue,$ledger->issue($u->id,$p['id'],$snap['id'],'2025-02-06'));
        self::assertSame(1,$ledger->report($u->id,$p['id'])['pending']);
        try{$ledger->issue($u->id,$p['id'],$snap['id'],'2025-02-07');self::fail('Issue overwritten');}
        catch(\RuntimeException $e){self::assertSame('II_SHADOW_SCOPE_ALREADY_RECORDED',$e->getMessage());}
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-06','UTC'));
        $this->daily($u->id,'2025-02-06',['2330'=>110]);
        $this->travel(1)->days();
        $label=$s->label($u->id,$snap['id'],'2025-02-06','2025-02-07');
        self::assertSame(1,$ledger->report($u->id,$p['id'])['past_planned_date_pending']);
        $result=$ledger->mature($u->id,$p['id'],'2025-02-04',$label['id']);
        self::assertSame(10.0,$result['raw_close_change_pct']);
        self::assertNull($result['forecast_error']);self::assertNull($result['realized_strategy_return']);
        self::assertSame($result,$ledger->mature($u->id,$p['id'],'2025-02-04',$label['id']));
        $report=$ledger->report($u->id,$p['id']);
        self::assertSame(1,$report['issued']);self::assertSame(1,$report['matured']);self::assertSame(0,$report['pending']);
        self::assertSame(0,$report['actual_forecasts']);self::assertNull($report['mae']);
        self::assertSame('NOT_MEASURABLE_NO_ADMITTED_PREDICTIONS',$report['drift']);
        self::assertDatabaseCount('ii_shadow_decision_events',2);
        Http::assertNothingSent();
        DB::table('ii_shadow_decision_events')->where('id',$result['id'])->update(['payload'=>'{}']);
        $this->expectExceptionMessage('II_SHADOW_INTEGRITY');$ledger->report($u->id,$p['id']);
    }
    public function test_retrospective_issue_and_wrong_owner_rejected():void {
        [$u,$p,$s,$a]=$this->setupShadowFixtures();$ledger=app(ShadowOutcomeLedger::class);
        try{$ledger->issue($u->id,$p['id'],$a['id'],'2025-02-06');self::fail('Before window');}
        catch(\InvalidArgumentException $e){self::assertSame('II_SHADOW_ISSUE_SCOPE',$e->getMessage());}
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-04','UTC'));
        try{$ledger->issue($u->id,$p['id'],$a['id'],'2025-02-06');self::fail('Historical snapshot');}
        catch(\InvalidArgumentException $e){self::assertSame('II_SHADOW_ISSUE_SCOPE',$e->getMessage());}
        try{$ledger->mature($u->id,$p['id'],'2025-02-04',1);self::fail('No issue');}
        catch(\InvalidArgumentException $e){self::assertSame('II_SHADOW_ISSUE_MISSING',$e->getMessage());}
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->expectExceptionMessage('II_SHADOW_OWNER');$ledger->report($other->id,$p['id']);
    }
}
