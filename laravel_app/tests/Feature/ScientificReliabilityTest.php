<?php
namespace Tests\Feature;

use App\Services\ScientificDecisionStatistics;
use App\Services\ScientificValidationReadiness;
use Tests\TestCase;

final class ScientificReliabilityTest extends TestCase{
 public function test_fixed_bins_missing_and_probability_boundaries():void{
    $s=app(ScientificDecisionStatistics::class);
    $v=$s->reliability([['probability'=>0.0,'positive'=>false],['probability'=>0.2,'positive'=>true],['probability'=>1.0,'positive'=>true],['probability'=>null,'positive'=>false]]);
    self::assertSame(3,$v['observations']);self::assertSame(1,$v['missing_probabilities']);
    self::assertEqualsWithDelta(0.64/3,$v['brier'],1e-12);self::assertEqualsWithDelta(0.8/3,$v['weighted_absolute_bin_gap'],1e-12);
    self::assertSame(1,$v['bins'][0]['observations']);self::assertSame(1,$v['bins'][1]['observations']);self::assertSame(1,$v['bins'][4]['observations']);
    self::assertNull($v['bins'][2]['observed_positive_fraction']);self::assertFalse($v['calibration_verified']);
    self::assertSame('INSUFFICIENT_CALIBRATION_SAMPLE',$v['status']);
    self::assertNull($s->reliability([])['brier']);
    $this->expectExceptionMessage('II_STATS_CALIBRATION_VALUE');$s->reliability([['probability'=>1.01,'positive'=>false]]);
 }
 public function test_existing_synthetic_competition_reliability_matches_brier_and_is_never_admitted():void{
    $r=app(ScientificValidationReadiness::class)->synthetic('signal');
    foreach($r['folds'] as $f){
        self::assertEqualsWithDelta($f['brier'],$f['reliability']['brier'],1e-12);
        self::assertFalse($f['reliability']['calibration_verified']);
        self::assertSame($f['observations'],$f['reliability']['observations']+$f['reliability']['missing_probabilities']);
    }
    self::assertFalse($r['predictive_admitted']);self::assertFalse($r['model_training_admitted']);
 }
}
