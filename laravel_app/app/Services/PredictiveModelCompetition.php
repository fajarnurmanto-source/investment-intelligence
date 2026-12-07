<?php
namespace App\Services;

use MathPHP\Statistics\Regression\Linear;

/** GAP-07 development harness. Existing synthetic competition and a fixed
 * pinned-source historical research replay. No live forecasts, unrestricted
 * training input or trading endpoint. Chronological, maturity-purged evaluation. */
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
    /** Frozen research specimen: no model/threshold selection on test results.
     * This is a chronological reconstructed historical experiment, not proof
     * of original data vintage, adjusted total return or prospective skill.
     * Uses the existing verified local archive and MathPHP regression. */
    public function runHistorical(int $owner,string $code):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!in_array($code,['BBCA','BBRI','BMRI','TLKM'],true))throw new \InvalidArgumentException('II_MODEL_HISTORICAL_SCOPE');
        $base=['contract'=>'II_HISTORICAL_OLS_REPLAY_V1','identity'=>$code.'@XIDX','source_commit'=>IdxHistoricalSnapshotSource::COMMIT,
            'source_blob'=>IdxHistoricalSnapshotSource::BLOBS[$code],'source'=>'IDX_FULL_ARCHIVE','feature'=>'TRAILING_5_CLOSE_RETURN_PCT',
            'initial_training_start'=>'2022-01-01','test_start'=>'2024-01-01','test_end'=>'2025-02-21',
            'horizon_observations'=>5,'anchor_stride'=>5,'buy_bps'=>10,'sell_bps'=>30,'dividends_included'=>false,
            'execution'=>'NEXT_OPEN_TO_FIFTH_CLOSE_LONG_OR_CASH','status'=>'MISSING_LOCAL_ARCHIVE','records'=>[],
            'point_in_time_vintage_verified'=>false,'calendar_verified'=>false,'corporate_actions_verified'=>false,
            'historical_identity_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $data=app(ExtendedMarketHistory::class)->read($owner,'IDX',$code);
        if(!$data)return $base;
        $base['source_sha256']=$data['source_sha256'];$base['observed_at']=$data['acquired_at'];
        // Do not silently compress an invalid source date out of the fixed
        // specimen. No forward filling or synthetic price construction.
        foreach($data['excluded_dates'] as $date)if($date>='2022-01-01'&&$date<='2025-02-21')return array_replace($base,['status'=>'SOURCE_ROW_GAPS']);
        $rows=array_values(array_filter($data['rows'],fn($r)=>$r['date']>='2022-01-01'&&$r['date']<='2025-02-21'));
        if(count($rows)!==756||$rows[0]['date']!=='2022-01-03'||end($rows)['date']!=='2025-02-21')return array_replace($base,['status'=>'SOURCE_SCOPE_MISMATCH']);
        $first=null;foreach($rows as $i=>$row)if($row['date']>='2024-01-01'){$first=$i;break;}
        if($first===null)return array_replace($base,['status'=>'NO_TEST_WINDOW']);
        $stable=static function(int $a,int $b)use($rows):bool{
            $shares=$rows[$a]['listed_shares'];
            for($i=$a;$i<=$b;$i++)if($rows[$i]['listed_shares']!==$shares||$rows[$i]['volume']<=0)return false;
            return true;
        };
        $feature=static fn(int $i)=>$i>=5&&$stable($i-5,$i)?100*($rows[$i]['close']/$rows[$i-5]['close']-1):null;
        $target=static fn(int $i)=>100*($rows[$i+5]['close']/$rows[$i+1]['open']-1);
        $net=static fn(int $i)=>100*($rows[$i+5]['close']*0.997/($rows[$i+1]['open']*1.001)-1);
        $threshold=100*(1.001/0.997-1);
        $records=[];$skipped=['feature'=>0,'training'=>0,'outcome'=>0];
        for($i=$first;$i+5<count($rows);$i+=5){
            $x=$feature($i);
            if($x===null){$skipped['feature']++;continue;}
            $train=[];$lastMature=null;
            for($j=5;$j+5<$i;$j++){
                $v=$feature($j);
                if($v===null||!$stable($j,$j+5))continue;
                $train[]=['x'=>$v,'y'=>$target($j)];
                $lastMature=$rows[$j+5]['date'];
            }
            if(count($train)<100){$skipped['training']++;continue;}
            $fit=$this->fit($train);
            if(!isset($fit['LINEAR'])){$skipped['training']++;continue;}
            $prediction=$this->predict($fit,'LINEAR',$x);
            $mean=$this->predict($fit,'HISTORICAL_MEAN',$x);
            $record=['signal_date'=>$rows[$i]['date'],'entry_date'=>$rows[$i+1]['date'],'exit_date'=>$rows[$i+5]['date'],
                'train_count'=>count($train),'train_last_mature'=>$lastMature,'feature_pct'=>$x,'prediction_pct'=>$prediction,
                'historical_mean_pct'=>$mean,'simulated_signal'=>$prediction>$threshold?'SIMULATED_BUY':'CASH',
                'mean_signal'=>$mean>$threshold?'SIMULATED_BUY':'CASH'];
            // The outcome is inspected only after the forecast is fixed.
            // A later share-basis break is a missing outcome, not a
            // retrospectively cancelled prediction.
            if(!$stable($i,$i+5)){
                $skipped['outcome']++;$records[]=$record+['outcome_status'=>'UNRESOLVED','actual_pct'=>null,'net_pct'=>null];continue;
            }
            $records[]=$record+['outcome_status'=>'OBSERVED_RAW_CLOSE','actual_pct'=>$target($i),'net_pct'=>$net($i)];
        }
        $resolved=array_values(array_filter($records,fn($r)=>$r['actual_pct']!==null));
        $n=count($resolved);
        $stats=static function(callable $choose)use($resolved,$skipped):array{
            $capital=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$sum=0.0;
            foreach($resolved as $r){
                if($choose($r)){$trades++;$wins+=(int)($r['net_pct']>0);$sum+=$r['net_pct'];$capital*=1+$r['net_pct']/100;}
                $peak=max($peak,$capital);$dd=max($dd,100*(1-$capital/$peak));
            }
            return ['trades'=>$trades,'positive'=>$wins,'compounded_net_pct'=>$skipped['outcome']?null:100*($capital-1),
                'trade_close_drawdown_pct'=>$skipped['outcome']?null:$dd,'mean_net_pct'=>$trades?$sum/$trades:null];
        };
        $avg=static fn(callable $f)=>$n?array_sum(array_map($f,$resolved))/$n:null;
        $mae=$avg(fn($r)=>abs($r['prediction_pct']-$r['actual_pct']));
        $zero=$avg(fn($r)=>abs($r['actual_pct']));
        $meanMae=$avg(fn($r)=>abs($r['historical_mean_pct']-$r['actual_pct']));
        $report=array_replace($base,['status'=>'RECONSTRUCTED_RESEARCH_REPLAY','source_rows'=>$data['source_rows'],'sample_rows'=>count($rows),
            'records'=>$records,'resolved_predictions'=>$n,'skipped'=>$skipped,'roundtrip_break_even_pct'=>$threshold,
            'mae_pct'=>$mae,'zero_mae_pct'=>$zero,'historical_mean_mae_pct'=>$meanMae,
            'direction_accuracy'=>$avg(fn($r)=>(int)(($r['prediction_pct']>0)===($r['actual_pct']>0))),
            'ols'=>$stats(fn($r)=>$r['simulated_signal']==='SIMULATED_BUY'),
            'historical_mean'=>$stats(fn($r)=>$r['mean_signal']==='SIMULATED_BUY'),
            'always_trade'=>$stats(fn($r)=>true),'cash_return_pct'=>0.0,
            'decision'=>'ABSTAIN','reason'=>'EXPLORATORY_FIXED_SAMPLE_NOT_PROSPECTIVELY_VALIDATED']);
        return $report+['report_sha256'=>$this->hash($report)];
    }

    public const REGIME_REPLAY_CODES=['ASII','ANTM','ICBP','UNTR','KLBF','INDF'];
    public const REGIME_METHODS=['CASH','MEAN','OLS5','OLS20','TREND','REVERSAL'];

    /** Research only: fixed cohort, expanding fits, prequential selection
     * with same-regime matured outcomes. Reuses existing archive and OLS. */
    public function runRegimeReplay(int $owner,bool $portfolioInputs=false):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_MODEL_HISTORICAL_SCOPE');
        $base=['contract'=>'II_REGIME_REPLAY_V1','status'=>'MISSING_LOCAL_ARCHIVES','cohort'=>self::REGIME_REPLAY_CODES,
            'source_commit'=>IdxHistoricalSnapshotSource::COMMIT,'source_hashes'=>[],'missing'=>[],
            'training_start'=>'2022-01-01','selector_start'=>'2023-01-01','evaluation_start'=>'2024-01-01','evaluation_end'=>'2025-02-21',
            'horizon_observations'=>5,'buy_bps'=>10,'sell_bps'=>30,'volatility_threshold_pct'=>2,
            'regime_definition'=>'SIGN_20_CLOSE_RETURN_AND_SAMPLE_SD_20_DAILY_RETURNS','methods'=>self::REGIME_METHODS,
            'self_min_prior_windows'=>8,'cross_min_prior_windows'=>24,'cross_min_other_issuers'=>3,
            'point_in_time_vintage_verified'=>false,'calendar_verified'=>false,'corporate_actions_verified'=>false,
            'dividends_included'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $archives=[];foreach(self::REGIME_REPLAY_CODES as $code){
            $data=app(ExtendedMarketHistory::class)->read($owner,'IDX',$code);
            if(!$data){$base['missing'][]=$code;continue;}
            $base['source_hashes'][$code]=$data['source_sha256'];$archives[$code]=$data;
        }
        if($base['missing'])return $base;
        $all=[];$threshold=100*(1.001/0.997-1);$skips=[];$hold=[];
        foreach($archives as $code=>$data){
            foreach($data['excluded_dates'] as $date)if($date>='2022-01-01'&&$date<='2025-02-21')return array_replace($base,['status'=>'SOURCE_ROW_GAPS','affected'=>$code]);
            $rows=array_values(array_filter($data['rows'],fn($r)=>$r['date']>='2022-01-01'&&$r['date']<='2025-02-21'));
            if(count($rows)!==756||$rows[0]['date']!=='2022-01-03'||end($rows)['date']!=='2025-02-21'||min(array_column($rows,'volume'))<=0)return array_replace($base,['status'=>'SOURCE_SCOPE_MISMATCH','affected'=>$code]);
            $stable=static function(int $a,int $b)use($rows):bool{
                for($i=$a;$i<=$b;$i++)if($rows[$i]['listed_shares']!==$rows[$a]['listed_shares'])return false;
                return true;
            };
            $features=[];
            foreach($rows as $i=>$row){
                $features[$i]=null;
                if($i<20||!$stable($i-20,$i))continue;
                $m5=100*($row['close']/$rows[$i-5]['close']-1);$m20=100*($row['close']/$rows[$i-20]['close']-1);
                $rr=[];for($j=$i-19;$j<=$i;$j++)$rr[]=100*($rows[$j]['close']/$rows[$j-1]['close']-1);
                $avg=array_sum($rr)/20;$vol=sqrt(array_sum(array_map(fn($x)=>($x-$avg)**2,$rr))/19);
                $features[$i]=['m5'=>$m5,'m20'=>$m20,'vol'=>$vol,'regime'=>($m20>=0?'UP':'DOWN').'_'.($vol>=2?'HIGH':'LOW')];
                if($portfolioInputs){$vv=array_column(array_slice($rows,$i-19,20),'volume');$features[$i]['volume']=log((array_sum(array_slice($vv,-5))/5)/(array_sum($vv)/20));}
            }
            $target=static fn(int $i)=>100*($rows[$i+5]['close']/$rows[$i+1]['open']-1);
            $net=static fn(int $i)=>100*($rows[$i+5]['close']*0.997/($rows[$i+1]['open']*1.001)-1);
            $skips[$code]=0;
            foreach([['2023-01-01','2023-12-31'],['2024-01-01','2025-02-21']] as [$start,$end]){
                $first=null;foreach($rows as $i=>$row)if($row['date']>=$start){$first=$i;break;}
                if($first===null)continue;
                if($portfolioInputs&&$start==='2024-01-01'){
                    $last=$first+5*intdiv(count($rows)-1-$first,5);
                    $hold[$code]=['entry'=>$rows[$first+1]['date'],'exit'=>$rows[$last]['date'],
                        'gross_ratio'=>$stable($first,$last)?$rows[$last]['close']/$rows[$first+1]['open']:null];
                }
                for($i=$first;$i+5<count($rows)&&$rows[$i+5]['date']<=$end;$i+=5){
                    $f=$features[$i];if(!$f){$skips[$code]++;continue;}
                    $train5=[];$train20=[];$trainVol=[];$trainVolume=[];$lastMature=null;
                    for($j=20;$j+5<$i;$j++){
                        if(!$features[$j]||!$stable($j,$j+5))continue;
                        $y=$target($j);$train5[]=['x'=>$features[$j]['m5'],'y'=>$y];$train20[]=['x'=>$features[$j]['m20'],'y'=>$y];$lastMature=$rows[$j+5]['date'];
                        if($portfolioInputs){$trainVol[]=['x'=>$features[$j]['vol'],'y'=>$y];$trainVolume[]=['x'=>$features[$j]['volume'],'y'=>$y];}
                    }
                    if(count($train5)<100){$skips[$code]++;continue;}
                    $fit5=$this->fit($train5);$fit20=$this->fit($train20);
                    $mean=$this->predict($fit5,'HISTORICAL_MEAN',$f['m5']);
                    $signals=['CASH'=>false,'MEAN'=>$mean>$threshold,
                        'OLS5'=>$this->predict($fit5,isset($fit5['LINEAR'])?'LINEAR':'HISTORICAL_MEAN',$f['m5'])>$threshold,
                        'OLS20'=>$this->predict($fit20,isset($fit20['LINEAR'])?'LINEAR':'HISTORICAL_MEAN',$f['m20'])>$threshold,
                        'TREND'=>$f['m20']>0&&$f['m5']>0,'REVERSAL'=>$f['m5']<0];
                    $record=['symbol'=>$code,'date'=>$rows[$i]['date'],'entry'=>$rows[$i+1]['date'],'exit'=>$rows[$i+5]['date'],
                        'train_last_mature'=>$lastMature,'regime'=>$f['regime'],'features'=>$f,'signals'=>$signals,
                        'net'=>$stable($i,$i+5)?$net($i):null,'test'=>$start==='2024-01-01'];
                    if($portfolioInputs&&$record['test']){
                        $components=[];
                        foreach(['M5'=>[$fit5,$f['m5']],'M20'=>[$fit20,$f['m20']],'VOL'=>[$this->fit($trainVol),$f['vol']],'VOLUME'=>[$this->fit($trainVolume),$f['volume']]] as $key=>[$fit,$value])
                            $components[$key]=$this->predict($fit,isset($fit['LINEAR'])?'LINEAR':'HISTORICAL_MEAN',$value);
                        $pred=['OLS5'=>$components['M5'],'FULL'=>array_sum($components)/4];
                        foreach($components as $key=>$v)$pred['NO_'.$key]=(array_sum($components)-$v)/3;
                        $record['forecasts']=$pred;$record['actual']=$record['net']===null?null:$target($i);
                    }
                    $all[]=$record;
                }
            }
        }
        // Independent selector for each target; cross-issuer transfer
        // excludes the target's own past and weights each peer equally.
        // A peer's outcome must have matured strictly before the signal.
        $select=static function(array $x,bool $cross)use($all):array{
            $peers=[];$n=0;$latest=null;
            foreach($all as $p){
                if($p['exit']>=$x['date']||$p['regime']!==$x['regime']||$p['net']===null||($cross?$p['symbol']===$x['symbol']:$p['symbol']!==$x['symbol']))continue;
                $peers[$p['symbol']][]=$p;$n++;$latest=$latest===null?$p['exit']:max($latest,$p['exit']);
            }
            $scores=array_fill_keys(self::REGIME_METHODS,0.0);$chosen='CASH';
            if($n>=($cross?24:8)&&count($peers)>=($cross?3:1)){
                foreach(self::REGIME_METHODS as $m){
                    foreach($peers as $group)$scores[$m]+=array_sum(array_map(fn($p)=>$p['signals'][$m]?$p['net']:0.0,$group))/count($group)/count($peers);
                    if($scores[$m]>$scores[$chosen]+1e-12)$chosen=$m;
                }
            }
            return ['chosen'=>$chosen,'prior_windows'=>$n,'peer_issuers'=>array_keys($peers),'latest_mature'=>$latest,'scores'=>$scores];
        };
        $test=[];foreach($all as $x)if($x['test']){
            $x['self']=$select($x,false);$x['cross']=$select($x,true);$test[]=$x;
        }
        $methods=array_merge(self::REGIME_METHODS,['SELF','CROSS','ALWAYS']);
        $take=static fn($x,$m)=>match($m){'SELF'=>$x['signals'][$x['self']['chosen']],'CROSS'=>$x['signals'][$x['cross']['chosen']],'ALWAYS'=>true,default=>$x['signals'][$m]};
        $stats=static function(array $xs,string $m)use($take):array{
            $capital=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$unresolved=0;
            foreach($xs as $x){
                if($x['net']===null){$unresolved++;continue;}
                if($take($x,$m)){$capital*=1+$x['net']/100;$trades++;$wins+=(int)($x['net']>0);}
                $peak=max($peak,$capital);$dd=max($dd,100*(1-$capital/$peak));
            }
            return ['return_pct'=>$unresolved?null:100*($capital-1),'trade_close_drawdown_pct'=>$unresolved?null:$dd,'trades'=>$trades,'wins'=>$wins,'unresolved'=>$unresolved];
        };
        $byIssuer=[];$overall=[];
        foreach(self::REGIME_REPLAY_CODES as $code){
            $xs=array_values(array_filter($test,fn($x)=>$x['symbol']===$code));$byIssuer[$code]=['windows'=>count($xs),'methods'=>[]];
            foreach($methods as $m)$byIssuer[$code]['methods'][$m]=$stats($xs,$m);
        }
        foreach($methods as $m){
            $v=array_map(fn($x)=>$x['methods'][$m],$byIssuer);
            $ret=array_column($v,'return_pct');
            $overall[$m]=['equal_initial_capital_return_pct'=>in_array(null,$ret,true)?null:array_sum($ret)/count($v),
                'trades'=>array_sum(array_column($v,'trades')),'wins'=>array_sum(array_column($v,'wins'))];
        }
        $regimes=[];
        foreach(['UP_LOW','UP_HIGH','DOWN_LOW','DOWN_HIGH'] as $regime){
            $xs=array_values(array_filter($test,fn($x)=>$x['regime']===$regime&&$x['net']!==null));
            $regimes[$regime]=['windows'=>count($xs),'mean_net_per_opportunity_pct'=>[]];
            foreach($methods as $m)$regimes[$regime]['mean_net_per_opportunity_pct'][$m]=$xs?array_sum(array_map(fn($x)=>$take($x,$m)?$x['net']:0.0,$xs))/count($xs):null;
        }
        $r=array_replace($base,['status'=>'RECONSTRUCTED_REGIME_REPLAY','records'=>$test,'windows'=>count($test),'skipped_features_or_training'=>$skips,
            'by_issuer'=>$byIssuer,'overall'=>$overall,'regimes'=>$regimes,'decision'=>'ABSTAIN',
            'reason'=>'EXPLORATORY_COHORT_AND_REGIME_TRANSFER_NOT_PROSPECTIVELY_VALIDATED']);
        if($portfolioInputs)$r['buy_hold_inputs']=$hold;
        return $r+['report_sha256'=>$this->hash($r)];
    }

    public const SIMILARITY_CODES=['PGAS','PTBA','MEDC','SMGR','EXCL','TOWR'];
    public const SIMILARITY_METHODS=['CASH','MEAN','OLS5','ENSEMBLE','KNN'];
    /** Fixed additional chronological specimen. Invalid source rows retain
     * their date slots; no price imputation, bridging or hindsight cancellation.
     * Similarity distances use only matured training features. */
    public function runSimilarityReplay(int $owner):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_MODEL_HISTORICAL_SCOPE');
        $base=['contract'=>'II_SIMILARITY_REPLAY_V1','status'=>'MISSING_LOCAL_ARCHIVES','cohort'=>self::SIMILARITY_CODES,
            'source_commit'=>IdxHistoricalSnapshotSource::COMMIT,'source_hashes'=>[],'missing'=>[],
            'training_start'=>'2019-07-29','selector_start'=>'2020-07-01','evaluation_start'=>'2021-01-01','evaluation_end'=>'2021-12-31',
            'features'=>['RETURN_5','RETURN_20','SD_DAILY_RETURN_20','LOG_VOLUME_MEAN_5_TO_20'],
            'methods'=>self::SIMILARITY_METHODS,'horizon_observations'=>5,'buy_bps'=>10,'sell_bps'=>30,
            'knn_neighbors'=>20,'selector_neighbors'=>12,'minimum_training'=>100,
            'point_in_time_vintage_verified'=>false,'calendar_verified'=>false,'corporate_actions_verified'=>false,
            'dividends_included'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $archives=[];
        foreach(self::SIMILARITY_CODES as $code){
            $a=app(ExtendedMarketHistory::class)->read($owner,'IDX',$code);
            if(!$a){$base['missing'][]=$code;continue;}
            $archives[$code]=$a;$base['source_hashes'][$code]=$a['source_sha256'];
        }
        if($base['missing'])return $base;
        $avg=static fn(array $v)=>$v?array_sum($v)/count($v):null;
        $methods=array_merge(self::SIMILARITY_METHODS,['ADAPTIVE','ALWAYS']);
        $by=[];$records=[];$threshold=100*(1.001/0.997-1);
        foreach($archives as $code=>$a){
            $slots=[];
            foreach($a['rows'] as $row)if($row['date']<='2021-12-31')$slots[$row['date']]=$row;
            foreach($a['excluded_dates'] as $date)if($date<='2021-12-31'){
                if(isset($slots[$date]))throw new \RuntimeException('II_SIMILARITY_DATE_CONFLICT');
                $slots[$date]=['date'=>$date];
            }
            ksort($slots);$rows=array_values($slots);
            if(count($rows)!==599||$rows[0]['date']!=='2019-07-29')return array_replace($base,['status'=>'SOURCE_SCOPE_MISMATCH','affected'=>$code]);
            $valid=static fn($r)=>isset($r['open'],$r['close'],$r['volume'],$r['listed_shares'])&&$r['volume']>0;
            $stable=static function(int $a,int $b)use($rows,$valid):bool{
                if(!$valid($rows[$a]))return false;
                for($j=$a;$j<=$b;$j++)if(!$valid($rows[$j])||$rows[$j]['listed_shares']!==$rows[$a]['listed_shares'])return false;
                return true;
            };
            $features=[];
            foreach($rows as $i=>$row){
                $features[$i]=null;
                if($i<20||!$stable($i-20,$i))continue;
                $rr=[];$volumes=[];
                for($j=$i-19;$j<=$i;$j++){
                    $rr[]=100*($rows[$j]['close']/$rows[$j-1]['close']-1);$volumes[]=$rows[$j]['volume'];
                }
                $mu=$avg($rr);
                $features[$i]=[100*($row['close']/$rows[$i-5]['close']-1),100*($row['close']/$rows[$i-20]['close']-1),
                    sqrt(array_sum(array_map(fn($x)=>($x-$mu)**2,$rr))/19),log($avg(array_slice($volumes,-5))/$avg($volumes))];
            }
            $target=static fn(int $i)=>100*($rows[$i+5]['close']/$rows[$i+1]['open']-1);
            $net=static fn(int $i)=>100*($rows[$i+5]['close']*0.997/($rows[$i+1]['open']*1.001)-1);
            $history=[];$test=[];$anchors=0;$skipped=['selector'=>0,'test'=>0];
            foreach([['2020-07-01','2020-12-31',false],['2021-01-01','2021-12-31',true]] as [$start,$end,$isTest]){
                $first=null;foreach($rows as $j=>$row)if($row['date']>=$start){$first=$j;break;}
                if($first===null)continue;
                for($i=$first;$i+5<count($rows)&&$rows[$i+5]['date']<=$end;$i+=5){
                    if($isTest)$anchors++;
                    $phase=$isTest?'test':'selector';$f=$features[$i];
                    if(!$f){$skipped[$phase]++;continue;}
                    $tr=[];
                    for($j=20;$j+5<$i;$j++)if($features[$j]&&$stable($j,$j+5))$tr[]=['j'=>$j,'f'=>$features[$j],'y'=>$target($j)];
                    if(count($tr)<100){$skipped[$phase]++;continue;}
                    $my=$avg(array_column($tr,'y'));$sd=[];$pred=[];
                    foreach([0,1,2,3] as $k){
                        $train=array_map(fn($p)=>['x'=>$p['f'][$k],'y'=>$p['y']],$tr);
                        $mx=$avg(array_column($train,'x'));
                        $sd[$k]=sqrt($avg(array_map(fn($p)=>($p['x']-$mx)**2,$train)));
                        $fit=$this->fit($train);
                        $pred[]=$this->predict($fit,isset($fit['LINEAR'])?'LINEAR':'HISTORICAL_MEAN',$f[$k]);
                    }
                    $dist=static function(array $x)use($sd,$f):float{
                        $d=0.0;foreach($x as $k=>$v)if($sd[$k]>1e-12)$d+=(($v-$f[$k])/$sd[$k])**2;return $d;
                    };
                    $near=[];
                    foreach($tr as $p)if(($p['j']-20)%5===0)$near[]=$p+['distance'=>$dist($p['f'])];
                    usort($near,fn($a,$b)=>($a['distance']<=>$b['distance'])?:($a['j']<=>$b['j']));
                    $near=array_slice($near,0,20);
                    $p=['CASH'=>0.0,'MEAN'=>$my,'OLS5'=>$pred[0],'ENSEMBLE'=>$avg($pred),'KNN'=>count($near)===20?$avg(array_column($near,'y')):null];
                    $signals=[];foreach($p as $m=>$v)$signals[$m]=$m!=='CASH'&&$v!==null&&$v>$threshold;
                    $peers=[];
                    foreach($history as $h)if($h['exit']<$rows[$i]['date']&&$h['net']!==null)$peers[]=$h+['distance'=>$dist($h['f'])];
                    usort($peers,fn($a,$b)=>($a['distance']<=>$b['distance'])?:strcmp($a['date'],$b['date']));
                    $peers=array_slice($peers,0,12);$scores=['CASH'=>0.0];$selected='CASH';
                    if(count($peers)===12)foreach(self::SIMILARITY_METHODS as $m){
                        $scores[$m]=$avg(array_map(fn($x)=>$x['signals'][$m]?$x['net']:0.0,$peers));
                        if($scores[$m]>$scores[$selected]+1e-12)$selected=$m;
                    }
                    $x=['symbol'=>$code,'date'=>$rows[$i]['date'],'entry'=>$rows[$i+1]['date'],'exit'=>$rows[$i+5]['date'],
                        'train_last_mature'=>$rows[end($tr)['j']+5]['date'],'f'=>$f,'predictions'=>$p,'signals'=>$signals,'selected'=>$selected,
                        'selector_scores'=>$scores,'selector_dates'=>array_column($peers,'date'),'selector_latest_mature'=>$peers?max(array_column($peers,'exit')):null,
                        'knn_neighbor_count'=>count($near),'net'=>$stable($i,$i+5)?$net($i):null];
                    $history[]=$x;if($isTest)$test[]=$x;
                }
            }
            $by[$code]=['anchors'=>$anchors,'predictions'=>count($test),'resolved'=>count(array_filter($test,fn($x)=>$x['net']!==null)),
                'invalid_source_rows'=>count(array_filter($rows,fn($r)=>!$valid($r))),'skipped'=>$skipped,'selector_history'=>count($history)-count($test),'methods'=>[]];
            foreach($methods as $m){
                $capital=1.0;$trades=0;$wins=0;$missing=0;$opportunities=[];
                foreach($test as $x){
                    $take=match($m){'ADAPTIVE'=>$x['signals'][$x['selected']],'ALWAYS'=>true,default=>$x['signals'][$m]};
                    if($x['net']===null){if($take)$missing++;continue;}
                    if($take){$capital*=1+$x['net']/100;$trades++;$wins+=(int)($x['net']>0);}
                    $opportunities[]=$take?$x['net']:0.0;
                }
                $ret=$opportunities?100*($capital-1):null;
                $by[$code]['methods'][$m]=['resolved_only_return_pct'=>$ret,'mean_net_per_resolved_opportunity_pct'=>$avg($opportunities),
                    'trades'=>$trades,'wins'=>$wins,'unresolved_active'=>$missing,'simulated_return_pct'=>$missing?null:$ret];
            }
            $records=array_merge($records,$test);
        }
        $overall=[];foreach($methods as $m){
            $v=array_map(fn($x)=>$x['methods'][$m],$by);
            $ret=array_column($v,'simulated_return_pct');$resolved=array_column($v,'resolved_only_return_pct');
            $overall[$m]=['equal_initial_capital_return_pct'=>in_array(null,$ret,true)?null:$avg($ret),
                'resolved_only_equal_initial_capital_pct'=>in_array(null,$resolved,true)?null:$avg($resolved),
                'trades'=>array_sum(array_column($v,'trades')),'wins'=>array_sum(array_column($v,'wins')),'unresolved_active'=>array_sum(array_column($v,'unresolved_active'))];
        }
        $r=array_replace($base,['status'=>'RECONSTRUCTED_SIMILARITY_REPLAY','anchors'=>array_sum(array_column($by,'anchors')),
            'predictions'=>count($records),'resolved'=>array_sum(array_column($by,'resolved')),'by_issuer'=>$by,'overall'=>$overall,'records'=>$records,
            'decision'=>'ABSTAIN','reason'=>'EXPLORATORY_HISTORICAL_REPLAY_WITH_SOURCE_GAPS_NOT_PROSPECTIVELY_VALIDATED']);
        return $r+['report_sha256'=>$this->hash($r)];
    }
    public function readiness(int $owner,array $snapshots,array $labels):array{
        $r=app(UnifiedFactorResearch::class)->evaluationReadiness($owner,$snapshots,$labels);
        return ['contract'=>self::CONTRACT,'status'=>'HOLD_REAL_DATA_ADMISSION','factor_readiness'=>$r,'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
