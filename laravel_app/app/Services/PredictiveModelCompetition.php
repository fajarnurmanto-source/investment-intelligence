<?php
namespace App\Services;

use MathPHP\Statistics\Regression\Linear;

/** GAP-07 development harness. Synthetic-only by construction.
 * No external row input, feature-store training, forecasts or trading endpoint.
 * Selection, calibration and evaluation are chronological and maturity-purged. */
final class PredictiveModelCompetition
{
    public const CONTRACT='II_MODEL_COMPETITION_V1';
    private const HORIZON=5;
    private const COUNT=320;
    private const TEST_STARTS=[160,200,240,280];
    private const TEST_SIZE=40;
    private const MODELS=['ZERO','HISTORICAL_MEAN','LINEAR','RIDGE','THRESHOLD','EQUAL_ENSEMBLE'];

    public function definitions():array{
        return ['contract'=>self::CONTRACT,'models'=>self::MODELS,'scenarios'=>['signal','null','regime_shift','constant'],
            'horizon_synthetic_steps'=>self::HORIZON,'selection_metric'=>'MAE','minimum_relative_validation_improvement'=>0.05,
            'calibration'=>'SIGN_BIN_LAPLACE_PROBABILITY_AND_EMPIRICAL_ABSOLUTE_RESIDUAL_INTERVAL',
            'final_holdout_start'=>280,'input_scope'=>'INTERNAL_SYNTHETIC_ONLY','model_training_admitted'=>false,'trading_authorized'=>false];
    }
    private function hash(array $a):string{return hash('sha256',json_encode($a,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_SLASHES));}
    private function fixture(string $scenario):array{
        if(!in_array($scenario,$this->definitions()['scenarios'],true))throw new \InvalidArgumentException('II_MODEL_SCENARIO');
        $rows=[];
        for($i=0;$i<self::COUNT;$i++){
            // Deterministic independent hash streams; no global PRNG or market data.
            $u=fn(string $k)=>(hexdec(substr(hash('sha256','ii-synthetic-v1|'.$k.'|'.$i),0,8))/4294967295)*2-1;
            $x=$scenario==='constant'?0.0:$u('x');
            $noise=0.6*$u('noise');
            $y=($scenario==='null'||$scenario==='constant')?$noise:3*$x+0.65*($x>=0?1:-1)+$noise;
            if($scenario==='regime_shift'&&$i>=280)$y=-$y;
            $rows[]=['step'=>$i,'mature'=>$i+self::HORIZON,'x'=>$x,'y'=>$y];
        }
        return $rows;
    }
    private function block(array $rows,int $start,int $end,int $next):array{
        return array_values(array_filter($rows,fn($r)=>$r['step']>=$start&&$r['step']<$end&&$r['mature']<$next));
    }
    private function fit(array $train):array{
        $n=count($train);if($n<30)throw new \RuntimeException('II_MODEL_TRAIN_SAMPLE');
        $x=array_column($train,'x');$y=array_column($train,'y');$mx=array_sum($x)/$n;$my=array_sum($y)/$n;
        $ss=array_sum(array_map(fn($v)=>($v-$mx)**2,$x));
        $fit=['ZERO'=>[0.0,0.0],'HISTORICAL_MEAN'=>[$my,0.0]];
        if($ss>1e-12){
            $linear=new Linear(array_map(fn($r)=>[(float)$r['x'],(float)$r['y']],$train));
            $intercept=$linear->evaluate(0.0);$slope=$linear->evaluate(1.0)-$intercept;
            // Fixed ridge penalty in centered, standardized predictor units.
            // Sum of squares standardized to n; lambda = 0.25*n.
            $ridge=$slope/1.25;
            $fit['LINEAR']=[$intercept,$slope];$fit['RIDGE']=[$my-$ridge*$mx,$ridge];
        }
        $neg=array_values(array_filter($train,fn($r)=>$r['x']<0));$pos=array_values(array_filter($train,fn($r)=>$r['x']>=0));
        if(count($neg)>=8&&count($pos)>=8)$fit['THRESHOLD']=[array_sum(array_column($neg,'y'))/count($neg),array_sum(array_column($pos,'y'))/count($pos)];
        if(isset($fit['LINEAR'],$fit['RIDGE'],$fit['THRESHOLD']))$fit['EQUAL_ENSEMBLE']=[];
        return $fit;
    }
    private function predict(array $fit,string $name,float $x):float{
        if($name==='EQUAL_ENSEMBLE')return ($this->predict($fit,'LINEAR',$x)+$this->predict($fit,'RIDGE',$x)+$this->predict($fit,'THRESHOLD',$x))/3;
        $p=$fit[$name];$v=$name==='THRESHOLD'?$p[$x<0?0:1]:$p[0]+$p[1]*$x;
        if(!is_finite($v))throw new \RuntimeException('II_MODEL_NONFINITE');return $v;
    }
    private function mae(array $fit,string $name,array $rows):float{
        return array_sum(array_map(fn($r)=>abs($r['y']-$this->predict($fit,$name,$r['x'])),$rows))/count($rows);
    }
    private function select(array $fit,array $validation):array{
        $scores=[];foreach(array_keys($fit) as $name)$scores[$name]=$this->mae($fit,$name,$validation);
        $bestBaseline=$scores['ZERO']<=$scores['HISTORICAL_MEAN']?'ZERO':'HISTORICAL_MEAN';
        $best=$bestBaseline;
        foreach(array_keys($fit) as $name)if($scores[$name]<$scores[$best])$best=$name;
        $improvement=$scores[$bestBaseline]>1e-12?1-$scores[$best]/$scores[$bestBaseline]:0.0;
        $selected=$improvement>=0.05?$best:$bestBaseline;
        return ['selected'=>$selected,'baseline'=>$bestBaseline,'validation_mae'=>$scores,'relative_improvement'=>$improvement,
            'selection_status'=>$selected===$bestBaseline?'BASELINE_RETAINED':'CHALLENGER_SELECTED'];
    }
    private function calibrate(array $fit,string $name,array $rows):array{
        $bins=['negative'=>['n'=>0,'wins'=>0],'nonnegative'=>['n'=>0,'wins'=>0]];$res=[];
        foreach($rows as $r){
            $p=$this->predict($fit,$name,$r['x']);$key=$p<0?'negative':'nonnegative';
            $bins[$key]['n']++;$bins[$key]['wins']+=(int)($r['y']>0);$res[]=abs($r['y']-$p);
        }
        foreach($bins as &$b)$b['probability']=$b['n']>=8?($b['wins']+1)/($b['n']+2):null;
        unset($b);sort($res,SORT_NUMERIC);$n=count($res);
        $index=(int)ceil(($n+1)*0.9)-1;
        return ['bins'=>$bins,'nominal_interval_coverage'=>0.9,'radius'=>$index<$n?$res[$index]:null,'observations'=>$n,'coverage_guaranteed'=>false];
    }
    private function evaluate(array $fit,string $name,array $cal,array $rows):array{
        $predictions=[];$ae=[];$se=[];$brier=[];$hits=0;$intervalN=0;$covered=0;$active=0;$net=[0.0,0.0,0.0];
        foreach($rows as $r){
            $p=$this->predict($fit,$name,$r['x']);$prob=$cal['bins'][$p<0?'negative':'nonnegative']['probability'];$radius=$cal['radius'];
            $err=$r['y']-$p;$ae[]=abs($err);$se[]=$err**2;$hits+=(int)(($p>0)===($r['y']>0));
            if($prob!==null)$brier[]=($prob-(int)($r['y']>0))**2;
            if($radius!==null){$intervalN++;$covered+=(int)(abs($err)<=$radius);}
            // Illustrative long-or-cash diagnostic only, no compounding/tradability claim.
            $take=$prob!==null&&$prob>=0.6&&$p>0.5;
            if($take){$active++;foreach([0.0,0.2,0.5] as $k=>$cost)$net[$k]+=$r['y']-$cost;}
            $predictions[]=['step'=>$r['step'],'mature'=>$r['mature'],'prediction'=>$p,'probability_positive'=>$prob,
                'interval'=>$radius===null?null:[$p-$radius,$p+$radius],'synthetic_actual'=>$r['y'],'diagnostic_action'=>$take?'SIMULATED_LONG':'ABSTAIN'];
        }
        $n=count($rows);
        return ['observations'=>$n,'mae'=>array_sum($ae)/$n,'rmse'=>sqrt(array_sum($se)/$n),'direction_accuracy'=>$hits/$n,
            'brier'=>count($brier)?array_sum($brier)/count($brier):null,'probability_count'=>count($brier),
            'interval_coverage'=>$intervalN?$covered/$intervalN:null,'interval_count'=>$intervalN,
            'simulated_active_count'=>$active,'cost_stress_sum_pp'=>['zero'=>$net[0],'roundtrip_20bps'=>$net[1],'roundtrip_50bps'=>$net[2]],
            'predictions'=>$predictions,'sample_warning'=>'SMALL_DEPENDENT_SYNTHETIC_SAMPLE'];
    }

    /** Fixed diagnostic family, not a new selection criterion. Final outcome
     * cannot change any fitted model, residual scenario or chosen candidate. */
    private function scientificDiagnostics(array $fit,string $selected,array $calibration,array $test):array{
        $stats=app(ScientificDecisionStatistics::class);
        $base=array_map(fn($r)=>abs($r['y']-$this->predict($fit,'ZERO',$r['x'])),$test);
        $family=[];$pairs=[];
        foreach(self::MODELS as $name){
            if($name==='ZERO')continue;
            if(!array_key_exists($name,$fit)){
                $family[$name]=null;$pairs[$name]=['status'=>'UNAVAILABLE_RETAINED_IN_FAMILY'];continue;
            }
            $loss=array_map(fn($r)=>abs($r['y']-$this->predict($fit,$name,$r['x'])),$test);
            $pairs[$name]=$stats->pairedSign($loss,$base);
            $family[$name]=$pairs[$name]['raw_p'];
        }
        $residuals=array_map(fn($r)=>$r['y']-$this->predict($fit,$selected,$r['x']),$calibration);
        $risk=[];
        foreach($test as $r){
            $p=$this->predict($fit,$selected,$r['x']);
            $risk[]=['step'=>$r['step'],'prediction'=>$p,'risk'=>$stats->netRisk($p,$residuals)];
        }
        return ['contract'=>ScientificDecisionStatistics::CONTRACT,'scope'=>'INTERNAL_SYNTHETIC_FINAL_FOLD_ONLY',
            'fixed_reference'=>'ZERO','family_policy'=>'ALL_FIVE_PREDECLARED_NONZERO_MODELS_NO_SELECTION_ON_HOLDOUT',
            'paired_tests'=>$pairs,'holm'=>$stats->holm($family),
            'inference_status'=>'ILLUSTRATIVE_SYNTHETIC_CONDITIONAL_NULL_NOT_MARKET_EVIDENCE',
            'risk_selected_model'=>$selected,'risk_calibration_residuals_sha256'=>$this->hash($residuals),
            'risk_scenarios'=>$risk,'drift_diagnostics'=>app(PortfolioAndDriftDiagnostics::class)->drift(
                array_values(array_map('abs',array_filter($residuals,fn($i)=>$i%(self::HORIZON+1)===0,ARRAY_FILTER_USE_KEY))),
                array_map(fn($r)=>abs($r['y']-$this->predict($fit,$selected,$r['x'])),$test)),
            'decision'=>'ABSTAIN','predictive_admitted'=>false,'trading_authorized'=>false];
    }

    public function runSynthetic(string $scenario='signal'):array{
        $rows=$this->fixture($scenario);$folds=[];$scientific=null;
        foreach(self::TEST_STARTS as $testStart){
            $validationStart=$testStart-80;$calibrationStart=$testStart-40;
            $train=$this->block($rows,0,$validationStart,$validationStart);
            $validation=$this->block($rows,$validationStart,$calibrationStart,$calibrationStart);
            $calibration=$this->block($rows,$calibrationStart,$testStart,$testStart);
            $test=$this->block($rows,$testStart,$testStart+self::TEST_SIZE,self::COUNT);
            // Disjoint outcome windows: anchor spacing > horizon; end purge at each fold.
            $test=array_values(array_filter($test,fn($r)=>$r['mature']<$testStart+self::TEST_SIZE&&($r['step']-$testStart)%(self::HORIZON+1)===0));
            $fit=$this->fit($train);$selection=$this->select($fit,$validation);
            $name=$selection['selected'];$baseline=$selection['baseline'];
            $cal=$this->calibrate($fit,$name,$calibration);$baseCal=$this->calibrate($fit,$baseline,$calibration);
            $frozen=['fit'=>$fit,'selection'=>$selection,'calibration'=>$cal,'baseline_calibration'=>$baseCal];
            $result=$this->evaluate($fit,$name,$cal,$test);$base=$this->evaluate($fit,$baseline,$baseCal,$test);
            $folds[]=['kind'=>$testStart===280?'FINAL_HOLDOUT':'WALK_FORWARD','test_start'=>$testStart,
                'train_count'=>count($train),'train_last_mature'=>end($train)['mature'],'validation_start'=>$validationStart,'validation_count'=>count($validation),'validation_last_mature'=>end($validation)['mature'],
                'calibration_start'=>$calibrationStart,'calibration_count'=>count($calibration),'calibration_last_mature'=>end($calibration)['mature'],
                'frozen_before_test_sha256'=>$this->hash($frozen),'selection'=>$selection,'calibration'=>$cal,
                'test'=>$result,'baseline_test'=>$base,'test_mae_skill'=>$base['mae']>1e-12?1-$result['mae']/$base['mae']:null];
            if($testStart===280)$scientific=$this->scientificDiagnostics($fit,$name,$calibration,$test);
        }
        $final=end($folds);
        $report=['contract'=>self::CONTRACT,'scenario'=>$scenario,'input_scope'=>'INTERNAL_SYNTHETIC_ONLY','fixture_sha256'=>$this->hash($rows),'folds'=>$folds,'scientific_diagnostics'=>$scientific,
            'final_holdout_status'=>$final['test_mae_skill']!==null&&$final['test_mae_skill']>0?'SYNTHETIC_ABOVE_BASELINE':'SYNTHETIC_NOT_ABOVE_BASELINE',
            'decision'=>'ABSTAIN','reason'=>'NO_ADMITTED_REAL_FEATURES_AND_TOTAL_RETURN_LABELS','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $report+['report_sha256'=>$this->hash($report)];
    }
    public function readiness(int $owner,array $snapshots,array $labels):array{
        $r=app(UnifiedFactorResearch::class)->evaluationReadiness($owner,$snapshots,$labels);
        return ['contract'=>self::CONTRACT,'status'=>'HOLD_REAL_DATA_ADMISSION','factor_readiness'=>$r,'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
