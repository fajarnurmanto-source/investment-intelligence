<?php
namespace Tests\Feature;

use App\Services\ScientificDecisionStatistics;
use App\Services\PredictiveModelCompetition;
use Tests\TestCase;

final class ScientificDecisionStatisticsTest extends TestCase {
    public function test_holm_fixed_family_retains_unavailable_and_monotonic_adjustment():void {
        $s=app(ScientificDecisionStatistics::class);
        $r=$s->holm(['A'=>0.01,'B'=>0.011,'C'=>0.04,'D'=>null]);
        self::assertSame(4,$r['family_size']);
        self::assertEqualsWithDelta(0.04,$r['tests']['A']['adjusted_p'],1e-12);
        self::assertEqualsWithDelta(0.04,$r['tests']['B']['adjusted_p'],1e-12);
        self::assertEqualsWithDelta(0.08,$r['tests']['C']['adjusted_p'],1e-12);
        self::assertNull($r['tests']['D']['adjusted_p']);
        self::assertTrue($r['tests']['B']['reject_at_0_05']);
        self::assertFalse($r['tests']['C']['reject_at_0_05']);
    }
    public function test_exact_sign_tail_and_ties():void {
        $s=app(ScientificDecisionStatistics::class);
        $a=$s->pairedSign([0,0,0,0,0,0],[1,1,1,1,1,1]);
        self::assertSame(6,$a['wins']);
        self::assertEqualsWithDelta(1/64,$a['raw_p'],1e-12);
        $b=$s->pairedSign([0,1,2,3,4],[1,2,3,2,4]);
        self::assertSame(3,$b['wins']);self::assertSame(1,$b['losses']);self::assertSame(1,$b['ties']);
        self::assertEqualsWithDelta(5/16,$b['raw_p'],1e-12);
        self::assertNull($s->pairedSign([1],[1])['raw_p']);
    }
    public function test_fractional_empirical_tail_and_cost_stress():void {
        $s=app(ScientificDecisionStatistics::class);
        self::assertSame('INSUFFICIENT_CALIBRATION_SCENARIOS',$s->netRisk(1.0,[0.0])['status']);
        $res=array_merge([-5.0,-4.0,-3.0,-2.0],array_fill(0,31,1.0));
        $r=$s->netRisk(1.0,$res);
        $base=$r['cost_scenarios'][0];$stress=$r['cost_scenarios'][2];
        // 35 observations: worst 3.5 losses = 4,3,2,0.5*1.
        self::assertEqualsWithDelta(9.5/3.5,$base['expected_shortfall_90_loss_pp'],1e-12);
        self::assertEqualsWithDelta($base['mean_net_pp']-0.5,$stress['mean_net_pp'],1e-12);
        self::assertEqualsWithDelta($base['expected_shortfall_90_loss_pp']+0.5,$stress['expected_shortfall_90_loss_pp'],1e-12);
        self::assertEqualsWithDelta(4/35,$base['empirical_loss_fraction'],1e-12);
        self::assertSame('ABSTAIN',$r['decision']);
        $this->expectExceptionMessage('II_STATS_RISK_VALUE');$s->netRisk(0.0,[NAN]);
    }
    public function test_existing_competition_uses_fixed_family_and_holdout_outcome_cannot_change_risk():void {
        $s=app(PredictiveModelCompetition::class);
        $a=$s->runSynthetic('signal')['scientific_diagnostics'];
        $b=$s->runSynthetic('regime_shift')['scientific_diagnostics'];
        self::assertSame(5,$a['holm']['family_size']);
        self::assertSame('ZERO',$a['fixed_reference']);
        self::assertSame($a['risk_selected_model'],$b['risk_selected_model']);
        self::assertSame($a['risk_calibration_residuals_sha256'],$b['risk_calibration_residuals_sha256']);
        self::assertSame($a['risk_scenarios'],$b['risk_scenarios']);
        self::assertCount(6,$a['risk_scenarios']);
        self::assertSame('ABSTAIN',$a['decision']);
        self::assertFalse($a['predictive_admitted']);
        $c=$s->runSynthetic('constant')['scientific_diagnostics'];
        self::assertSame(5,$c['holm']['family_size']);
        self::assertNull($c['holm']['tests']['LINEAR']['adjusted_p']);
    }
}
