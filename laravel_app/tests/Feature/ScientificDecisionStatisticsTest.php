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
    public function test_paired_moving_blocks_are_deterministic_and_preserve_constant_difference():void {
        $s=app(ScientificDecisionStatistics::class);$quarters=[];
        for($i=0;$i<16;$i++)$quarters[]=['outcome_quarter'=>(2020+intdiv($i,4)).'-Q'.($i%4+1),
            'zero_minus_ridge_mae_pp'=>2.0,'mean_minus_ridge_mae_pp'=>-1.0];
        $r=$s->pairedQuarterBlocks($quarters);
        self::assertSame('DESCRIPTIVE_BLOCK_RESAMPLING_ONLY',$r['status']);
        self::assertSame($r,$s->pairedQuarterBlocks($quarters));
        self::assertSame([2,4],array_column($r['scenarios'],'block_length_quarters'));
        foreach($r['scenarios'] as $v){
            self::assertSame(2.0,$v['metrics']['zero_minus_ridge_mae_pp']['resample_q025_pp']);
            self::assertSame(-1.0,$v['metrics']['mean_minus_ridge_mae_pp']['resample_q975_pp']);
            self::assertSame('ALL_CENTRAL_RESAMPLES_NEGATIVE',$v['metrics']['mean_minus_ridge_mae_pp']['sign_sensitivity']);
            self::assertSame(1.0,(float)$v['metrics']['zero_minus_ridge_mae_pp']['positive_resample_fraction']);
            self::assertSame(64,strlen($v['draw_indices_sha256']));
        }
        self::assertNull($r['confidence_interval']);self::assertNull($r['p_value']);self::assertNull($r['effective_sample_size']);
        self::assertFalse($r['predictive_admitted']);
        self::assertSame('INSUFFICIENT_QUARTERS',$s->pairedQuarterBlocks(array_slice($quarters,0,11))['status']);
        $missing=$quarters;unset($missing[8]);$gap=$s->pairedQuarterBlocks(array_values($missing));
        self::assertSame('HOLD_NONCONTIGUOUS_QUARTERS',$gap['status']);self::assertSame([],$gap['scenarios']);
        foreach($quarters as $i=>&$q){$q['zero_minus_ridge_mae_pp']=(float)($i%3-1);$q['mean_minus_ridge_mae_pp']=2*$q['zero_minus_ridge_mae_pp'];}unset($q);
        $r=$s->pairedQuarterBlocks($quarters);
        foreach($r['scenarios'] as $v){
            // identical sampled indices and monotone transform imply exact quantile scaling.
            foreach(['resample_q025_pp','resample_median_pp','resample_q975_pp'] as $k)
                self::assertEqualsWithDelta(2*$v['metrics']['zero_minus_ridge_mae_pp'][$k],$v['metrics']['mean_minus_ridge_mae_pp'][$k],1e-12);
        }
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
