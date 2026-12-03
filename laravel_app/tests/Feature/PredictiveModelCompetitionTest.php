<?php
namespace Tests\Feature;

use App\Services\PredictiveModelCompetition;
use App\Models\User;
use App\Services\PointInTimeFeatureStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PredictiveModelCompetitionTest extends TestCase
{
    use RefreshDatabase;
    public function test_signal_competition_purges_label_maturity_and_is_reproducible():void{
        Http::preventStrayRequests();Http::fake();
        $s=app(PredictiveModelCompetition::class);$r=$s->runSynthetic();
        self::assertSame($r['report_sha256'],$s->runSynthetic()['report_sha256']);
        self::assertCount(4,$r['folds']);self::assertSame('ABSTAIN',$r['decision']);
        foreach($r['folds'] as $f){
            self::assertLessThan($f['validation_start'],$f['train_last_mature']);
            self::assertLessThan($f['calibration_start'],$f['validation_last_mature']);
            self::assertLessThan($f['test_start'],$f['calibration_last_mature']);
            self::assertSame('CHALLENGER_SELECTED',$f['selection']['selection_status']);
            self::assertLessThan($f['baseline_test']['mae'],$f['test']['mae']);
            $previous=-1;
            foreach($f['test']['predictions'] as $p){
                self::assertGreaterThan($previous,$p['step']);$previous=$p['mature'];
                if($p['probability_positive']!==null){self::assertGreaterThan(0,$p['probability_positive']);self::assertLessThan(1,$p['probability_positive']);}
            }
        }
        self::assertSame('FINAL_HOLDOUT',$r['folds'][3]['kind']);
        self::assertFalse($r['predictive_admitted']);Http::assertNothingSent();
        fwrite(STDOUT,'II_MODEL_SYNTHETIC_RECEIPT='.json_encode(['folds'=>count($r['folds']),'final_selected'=>$r['folds'][3]['selection']['selected'],'final_mae'=>$r['folds'][3]['test']['mae'],'baseline_mae'=>$r['folds'][3]['baseline_test']['mae'],'final_brier'=>$r['folds'][3]['test']['brier'],'final_coverage'=>$r['folds'][3]['test']['interval_coverage'],'decision'=>$r['decision'],'input_scope'=>$r['input_scope']],JSON_THROW_ON_ERROR)."\n");
    }
    public function test_final_holdout_perturbation_cannot_change_frozen_selection():void{
        $s=app(PredictiveModelCompetition::class);$a=$s->runSynthetic('signal');$b=$s->runSynthetic('regime_shift');
        self::assertNotSame($a['fixture_sha256'],$b['fixture_sha256']);
        $x=$a['folds'][3];$y=$b['folds'][3];
        self::assertSame($x['frozen_before_test_sha256'],$y['frozen_before_test_sha256']);
        self::assertSame(array_column($x['test']['predictions'],'prediction'),array_column($y['test']['predictions'],'prediction'));
        self::assertSame(array_column($x['test']['predictions'],'probability_positive'),array_column($y['test']['predictions'],'probability_positive'));
        self::assertGreaterThan($x['test']['mae'],$y['test']['mae']);
        self::assertSame('SYNTHETIC_NOT_ABOVE_BASELINE',$b['final_holdout_status']);
    }
    public function test_constant_and_null_scenarios_abstain():void{
        $s=app(PredictiveModelCompetition::class);$r=$s->runSynthetic('constant');
        foreach($r['folds'] as $f){self::assertSame('BASELINE_RETAINED',$f['selection']['selection_status']);self::assertArrayNotHasKey('LINEAR',$f['selection']['validation_mae']);}
        self::assertSame('ABSTAIN',$s->runSynthetic('null')['decision']);
        $this->expectExceptionMessage('II_MODEL_SCENARIO');$s->runSynthetic('production');
    }
    public function test_existing_feature_store_is_not_a_training_bypass():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $p=app(PointInTimeFeatureStore::class)->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-21','2025-02-02');
        $r=app(PredictiveModelCompetition::class)->readiness($u->id,[$p['id']],[]);
        self::assertSame('HOLD_REAL_DATA_ADMISSION',$r['status']);self::assertFalse($r['model_training_admitted']);self::assertSame('ABSTAIN',$r['decision']);
    }
}
