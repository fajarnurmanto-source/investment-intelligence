<?php
namespace Tests\Feature;
use App\Services\PortfolioAndDriftDiagnostics;
use App\Services\PredictiveModelCompetition;
use Tests\TestCase;

final class PortfolioAndDriftDiagnosticsTest extends TestCase {
    public function test_frozen_grid_weights_and_cost_stress_are_independent_of_holdout():void {
        $s=app(PortfolioAndDriftDiagnostics::class);
        $a=$s->portfolio('stable');$b=$s->portfolio('adverse_holdout');
        self::assertSame($a['frozen_before_holdout_sha256'],$b['frozen_before_holdout_sha256']);
        self::assertNotSame($a['holdout_sha256'],$b['holdout_sha256']);
        self::assertSame(33,$a['candidate_count']);
        $w=$a['selected_calibration']['weights_pct'];
        self::assertSame(100,array_sum($w));self::assertGreaterThanOrEqual(20,$w['CASH']);
        self::assertLessThanOrEqual(50,$w['A']);self::assertLessThanOrEqual(50,$w['B']);
        self::assertGreaterThan(0,$w['A']+$w['B']);
        self::assertLessThanOrEqual(1.5+1e-12,$a['selected_calibration']['es90_loss_pp']);
        self::assertSame($w,$b['held_out_cost_scenarios'][2]['weights_pct']);
        $gross=$a['held_out_cost_scenarios'][0];$net=$a['held_out_cost_scenarios'][2];
        self::assertEqualsWithDelta(($w['A']+$w['B'])/100*0.5,$net['cost_pp'],1e-12);
        self::assertEqualsWithDelta($gross['mean_net_pp']-$net['cost_pp'],$net['mean_net_pp'],1e-12);
        self::assertLessThan($net['mean_net_pp'],$b['held_out_cost_scenarios'][2]['mean_net_pp']);
        self::assertSame('ABSTAIN',$a['decision']);self::assertFalse($a['trading_authorized']);
        self::assertSame($a,$s->portfolio('stable'));
        $cash=$s->portfolio('cash_only');
        self::assertSame(['A'=>0,'B'=>0,'CASH'=>100],$cash['selected_calibration']['weights_pct']);
    }
    public function test_drift_requires_samples_and_never_authorizes_automatic_learning():void {
        $s=app(PortfolioAndDriftDiagnostics::class);
        self::assertSame('INSUFFICIENT_COMPARABLE_OUTCOMES',$s->drift([1.0],[2.0])['status']);
        $stable=$s->drift(array_fill(0,30,1.0),array_fill(0,30,1.1));
        self::assertSame('NO_HEURISTIC_ALERT',$stable['status']);
        $alert=$s->drift(array_fill(0,30,1.0),array_fill(0,30,1.8));
        self::assertSame('DEGRADATION_REVIEW_REQUIRED',$alert['status']);
        self::assertSame('HOLD_PROMOTION_REVIEW_DATA_AND_MODEL',$alert['action']);
        self::assertFalse($alert['training_authorized']);self::assertFalse($alert['promotion_authorized']);
        $zero=$s->drift(array_fill(0,30,0.0),array_fill(0,30,0.5));
        self::assertNull($zero['relative_increase']);self::assertSame('DEGRADATION_REVIEW_REQUIRED',$zero['status']);
        $this->expectExceptionMessage('II_DRIFT_VALUE');$s->drift([INF],[1]);
    }
    public function test_competition_reports_insufficient_final_sample_instead_of_claiming_no_drift():void {
        $r=app(PredictiveModelCompetition::class)->runSynthetic('regime_shift');
        $d=$r['scientific_diagnostics']['drift_diagnostics'];
        self::assertSame(6,$d['recent_n']);
        self::assertSame('INSUFFICIENT_COMPARABLE_OUTCOMES',$d['status']);
        self::assertFalse($d['promotion_authorized']);
        $this->artisan('ii:portfolio-diagnostics')->assertSuccessful();
    }
}
