<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\PointInTimeFeatureStore;
use App\Services\ScientificValidationReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ScientificValidationReadinessTest extends TestCase
{
    use RefreshDatabase;
    private function owner(): User
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests(); Http::fake();
        return $u;
    }
    private function daily(int $owner,string $day,int $close): void
    {
        app(GlobalResearchWarehouse::class)->storeTwse($owner,json_encode([['Date'=>str_replace('-','',$day),'Code'=>'2330','Name'=>'Fixture',
            'OpeningPrice'=>(string)$close,'HighestPrice'=>(string)($close+1),'LowestPrice'=>(string)($close-1),'ClosingPrice'=>(string)$close,'TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
    }
    public function test_empty_owner_scope_fails_closed_and_sends_nothing(): void
    {
        $u=$this->owner(); $s=app(ScientificValidationReadiness::class);
        $r=$s->inspect($u->id);
        self::assertSame('ABSTAIN',$r['decision']);
        self::assertSame(0,$r['inventory']['snapshots']);
        self::assertContains('NO_UNAMBIGUOUS_MATURED_COHORT',$r['blockers']);
        self::assertFalse($r['holdout_frozen']); self::assertFalse($r['model_training_admitted']);
        self::assertSame($r,$s->inspect($u->id));
        Http::assertNothingSent();
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->expectExceptionMessage('II_VALIDATION_OWNER');
        $s->inspect($other->id);
    }
    public function test_actual_store_contract_lineage_and_maturity_purge_on_synthetic_market_fixture(): void
    {
        $u=$this->owner(); $store=app(PointInTimeFeatureStore::class);
        $s=app(ScientificValidationReadiness::class);
        // Five cohorts with equal calendar horizons, actual storage operations.
        // The first four outcomes are available two days after their decision.
        // The last candidate does not admit any model or claim a frozen holdout.
        for($i=0;$i<5;$i++){
            $d=\Carbon\CarbonImmutable::parse('2025-02-02','UTC')->addDays($i*4);
            $anchor=$d->subDay();
            $this->travelTo($anchor->startOfDay());
            $this->daily($u->id,$anchor->toDateString(),100+$i);
            $this->travelTo($d->startOfDay());
            $p=$store->build($u->id,'2330@XTAI','TWSE_DAILY',$anchor->toDateString(),$anchor->toDateString(),$d->toDateString());
            $this->daily($u->id,$d->toDateString(),110+$i);
            $this->travelTo($d->addDay()->startOfDay());
            $l=$store->label($u->id,$p['id'],$d->toDateString(),$d->addDay()->toDateString());
            self::assertSame('RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN',$l['label_type']);
        }
        $r=$s->inspect($u->id);
        self::assertSame(5,$r['cohort'][0]['distinct_decision_dates']);
        self::assertCount(4,$r['folds']);
        self::assertSame('FINAL_CANDIDATE_NOT_FROZEN',$r['folds'][3]['kind']);
        self::assertCount(4,$r['folds'][3]['train_snapshot_ids']);
        self::assertSame('INSUFFICIENT_TRAIN_SAMPLE',$r['folds'][3]['status']);
        self::assertFalse($r['predictive_admitted']);
        // Simulate later creation without altering the immutable label payload.
        DB::table('ii_pit_outcome_labels')->where('id',$l['id']-1)->update(['created_at'=>'2025-02-18 00:00:00']);
        $after=$s->inspect($u->id);
        self::assertCount(3,$after['folds'][3]['train_snapshot_ids']);
        self::assertSame(1,$after['folds'][3]['purged']);
        Http::assertNothingSent();
        // Stored source hash tampering must fail closed.
        DB::table('ii_pit_outcome_labels')->where('id',$l['id'])->update(['payload'=>'{}']);
        $this->expectExceptionMessage('II_LABEL_INTEGRITY');
        $s->inspect($u->id);
    }
    public function test_synthetic_diagnostics_reuse_competition_and_never_admit_trading(): void
    {
        $s=app(ScientificValidationReadiness::class);
        $r=$s->synthetic('signal');
        self::assertCount(4,$r['folds']);
        self::assertSame('FINAL_HOLDOUT',$r['folds'][3]['kind']);
        self::assertGreaterThan(0,$r['folds'][3]['mae_skill']);
        self::assertSame('ABSTAIN',$r['decision']);
        self::assertFalse($r['trading_authorized']);
        self::assertSame('RETROSPECTIVE_SYNTHETIC_NOT_LIVE',$r['monitoring_status']);
        self::assertSame($r,$s->synthetic('signal'));
        self::assertSame('ABSTAIN',$s->synthetic('regime_shift')['decision']);
        $this->artisan('ii:validation-readiness',['action'=>'synthetic'])->assertSuccessful();
    }
}
