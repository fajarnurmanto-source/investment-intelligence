<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\PortfolioAndDriftDiagnostics;
use App\Services\ScientificDecisionStatistics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class RiskConstrainedDecisionTest extends TestCase{
 use RefreshDatabase;
 public function test_empirical_net_gain_is_not_one_minus_loss_when_break_even_exists():void{
    $r=app(ScientificDecisionStatistics::class)->netRisk(0.0,array_merge(array_fill(0,10,-1.0),array_fill(0,10,0.0),array_fill(0,10,1.0)));
    $a=$r['cost_scenarios'][0];$b=$r['cost_scenarios'][2];
    self::assertEqualsWithDelta(1/3,$a['empirical_gain_fraction'],1e-12);
    self::assertEqualsWithDelta(1/3,$a['empirical_break_even_fraction'],1e-12);
    self::assertEqualsWithDelta(1/3,$a['empirical_loss_fraction'],1e-12);
    self::assertEqualsWithDelta(1.0,$a['var90_loss_pp'],1e-12);
    self::assertEqualsWithDelta(1.5,$b['var90_loss_pp'],1e-12);
    self::assertEqualsWithDelta(2/3,$b['empirical_loss_fraction'],1e-12);
 }
 public function test_frozen_decisions_do_not_use_holdout_actuals_and_respect_cost_risk_constraints():void{
    $s=app(PortfolioAndDriftDiagnostics::class);
    $a=$s->decisionReview('signal');$b=$s->decisionReview('regime_shift');
    self::assertSame($a['frozen_decision_sha256'],$b['frozen_decision_sha256']);
    self::assertSame($a['decisions'],$b['decisions']);
    self::assertNotSame($a['outcome_sha256'],$b['outcome_sha256']);
    self::assertCount(6,$a['decisions']);
    self::assertGreaterThan(0,$a['active_observations']);
    foreach($a['decisions'] as $i=>$r){
        self::assertContains($r['exposure_pct'],[0,25,50]);self::assertSame(100,$r['exposure_pct']+$r['cash_pct']);
        self::assertLessThanOrEqual(1.5+1e-12,$r['stress_es90_loss_pp']);
        if($r['exposure_pct']>0){
            self::assertGreaterThan(0,$r['objective_pp']);
            self::assertGreaterThanOrEqual(0.6,$r['stress_empirical_gain_fraction']);
        }
        $o=$a['outcomes'][$i];
        self::assertSame($r['step'],$o['step']);
        self::assertEqualsWithDelta($r['exposure_pct']/100*0.5,$o['net_scenarios_pp'][0]-$o['net_scenarios_pp'][50],1e-12);
    }
    self::assertFalse($a['predictive_admitted']);self::assertSame('ABSTAIN',$a['decision']);
    self::assertSame($a,$s->decisionReview('signal'));
    $this->artisan('ii:decision-research',['action'=>'synthetic'])->assertSuccessful();
 }
 public function test_real_readiness_never_produces_unadmitted_weights_or_profit():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    Http::preventStrayRequests();Http::fake();
    $s=app(PortfolioAndDriftDiagnostics::class);$r=$s->decisionReadiness($u->id);
    self::assertSame('HOLD_REAL_DECISION_ADMISSION',$r['status']);
    self::assertNull($r['portfolio_weights']);self::assertNull($r['expected_net_return']);
    self::assertNull($r['risk_distribution']);self::assertNull($r['probability_net_gain']);
    self::assertContains('NO_VERIFIED_NET_EXPECTED_RETURN_DISTRIBUTION',$r['blockers']);
    self::assertFalse($r['model_training_admitted']);self::assertFalse($r['trading_authorized']);
    $this->artisan('ii:decision-research',['action'=>'readiness','--user'=>$u->id])->assertSuccessful();
    Http::assertNothingSent();
 }
}
