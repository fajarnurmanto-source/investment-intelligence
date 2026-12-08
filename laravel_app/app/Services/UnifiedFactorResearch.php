<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Deterministic research transformations of immutable PIT snapshots.
 * Offline exploratory regression replay only; no admitted model, live signal or order. */
final class UnifiedFactorResearch
{
    public const CONTRACT='II_FACTOR_V1';
    private const MINIMUM=5;
    public function definitions():array{
        return ['contract'=>self::CONTRACT,'factors'=>[
            'momentum_5'=>['pillar'=>'market','field'=>'close_change_5_observations_pct','direction'=>1],
            'momentum_20'=>['pillar'=>'market','field'=>'close_change_20_observations_pct','direction'=>1],
            'low_volatility'=>['pillar'=>'market','field'=>'volatility_20_observations_pct','direction'=>-1],
            'liquidity_proxy'=>['pillar'=>'market','field'=>'mean_close_times_volume_20','direction'=>1],
            'quality_margin'=>['pillar'=>'fundamental','field'=>'net_margin_pct','direction'=>1],
            'quality_roa'=>['pillar'=>'fundamental','field'=>'roa_end_pct','direction'=>1],
            'growth'=>['pillar'=>'fundamental','field'=>'revenue_growth_pct','direction'=>1],
            'quality_roe'=>['pillar'=>'supplemental_fundamental','field'=>'roe_end_pct','direction'=>1],
            'cashflow_margin'=>['pillar'=>'supplemental_fundamental','field'=>'ocf_margin_pct','direction'=>1],
            'cash_assets'=>['pillar'=>'supplemental_fundamental','field'=>'cash_to_assets_pct','direction'=>1],
            'equity_assets'=>['pillar'=>'supplemental_fundamental','field'=>'equity_to_assets_pct','direction'=>1],
            'twse_gross_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_gross_margin_pct','direction'=>1],
            'twse_operating_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_operating_margin_pct','direction'=>1],
            'twse_net_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_net_margin_pct','direction'=>1],
            'twse_liabilities_assets'=>['pillar'=>'twse_reported_factors','field'=>'twse_liabilities_assets_pct','direction'=>-1],
            'twse_current_ratio'=>['pillar'=>'twse_reported_factors','field'=>'twse_current_assets_liabilities_pct','direction'=>1],
            'twse_month_revenue_yoy'=>['pillar'=>'twse_reported_factors','field'=>'twse_month_revenue_yoy_pct','direction'=>1],
            'twse_month_revenue_mom'=>['pillar'=>'twse_reported_factors','field'=>'twse_month_revenue_mom_pct','direction'=>1],
            'twse_cumulative_revenue_yoy'=>['pillar'=>'twse_reported_factors','field'=>'twse_cumulative_revenue_yoy_pct','direction'=>1],
            'value'=>['pillar'=>'fundamental','field'=>null,'direction'=>1,'hold'=>'PRICE_SHARE_CLASS_FX_ACTION_LINK_REQUIRED']
        ],'normalization'=>'MIDRANK_PERCENTILE_0_TO_100','minimum_group'=>self::MINIMUM,'model_training_admitted'=>false];
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FACTOR_OWNER');
    }
    private function snapshots(int $owner,array $ids):array{
        $this->owner($owner);
        if(!$ids||count($ids)>500||count(array_unique($ids))!==count($ids))throw new \InvalidArgumentException('II_FACTOR_IDS');
        $rows=[];$cutoff=null;$seen=[];
        foreach($ids as $id){
            if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_IDS');
            $p=app(PointInTimeFeatureStore::class)->read($owner,$id);
            if($cutoff!==null&&$cutoff!==$p['decision_cutoff'])throw new \InvalidArgumentException('II_FACTOR_MIXED_CUTOFF');
            if(isset($seen[$p['identity']]))throw new \InvalidArgumentException('II_FACTOR_DUPLICATE_IDENTITY');
            $seen[$p['identity']]=true;$cutoff=$p['decision_cutoff'];$rows[$p['identity']]=$p;
        }
        ksort($rows,SORT_STRING);return $rows;
    }
    private function group(array $p,string $basis,?array $context=null):?string{
        $m=$p['market']['evidence']??null;
        if(!$m||($p['market']['anchor']['date']??null)!==$p['to']||!preg_match('/^[a-f0-9]{64}$/D',(string)($m['observation_dates_sha256']??'')))return null;
        // Same source, currency, price basis, exchange and exact date window.
        // Never normalize reported lots/shares across different exchanges.
        $parts=[$p['selected_source'],$m['currency'],$m['price_basis'],substr(strrchr($p['identity'],'@'),1),$p['from'],$p['to'],$m['observations'],$m['first_date'],$m['observation_dates_sha256']];
        if($basis==='reported_industry'){
            $v=$context['issuer_profile']??null;$profile=$v['profile']??null;
            $scheme=$profile['industry_scheme']??null;$code=$profile['industry_code']??null;
            if(($v['status']??null)!=='CURRENT_REPORTED_PROFILE'||!in_array($scheme,['SEC_SIC','TWSE_INDUSTRY'],true)||!is_string($code)||!preg_match('/^[0-9]{2,4}$/D',$code)||!is_string($v['locally_observed_at']??null)||$v['locally_observed_at']>=$p['decision_cutoff'].' 00:00:00'||!preg_match('/^[a-f0-9]{64}$/D',(string)($v['source_sha256']??'')))return null;
            $parts[]=$scheme;$parts[]=$code;
        }elseif($basis!=='exchange'){
            $c=$p['country_context']??[];
            $code=$c[$basis.'_country']??null;
            if(!is_string($code)||!IssuerCountryContext::validCode($code)||empty($c['sources'])||empty($c['observed_on'])||$c['observed_on']>=$p['decision_cutoff']||in_array($c['source_status']??'UNKNOWN',['UNKNOWN','CONFLICT_REVIEW'],true))return null;
            $parts[]=$code;
        }
        return implode('|',$parts);
    }
    public function study(int $owner,array $ids,string $basis='exchange',array $contextIds=[]):array{
        if(!in_array($basis,['exchange','domicile','headquarters','reported_industry'],true))throw new \InvalidArgumentException('II_FACTOR_GROUP_BASIS');
        return DB::transaction(function()use($owner,$ids,$basis,$contextIds){
            $snapshots=$this->snapshots($owner,$ids);$defs=$this->definitions()['factors'];$rows=[];$groups=[];
            if(!array_is_list($contextIds)||count($contextIds)>count($ids)||count(array_unique($contextIds))!==count($contextIds))throw new \InvalidArgumentException('II_FACTOR_CONTEXT_IDS');
            $contexts=[];$byId=array_column(array_values($snapshots),null,'id');
            foreach($contextIds as $id){
                if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_CONTEXT_IDS');
                $v=app(UnifiedPitContext::class)->read($owner,$id);$sid=$v['snapshot_id'];
                if(!isset($byId[$sid])||isset($contexts[$sid])||$v['snapshot_sha256']!==$byId[$sid]['snapshot_sha256'])throw new \InvalidArgumentException('II_FACTOR_CONTEXT_SCOPE');
                $contexts[$sid]=$v;
            }
            foreach($snapshots as $identity=>$p){
                $context=$contexts[$p['id']]??null;$g=$this->group($p,$basis,$context);$raw=[];$scores=[];$periods=[];
                foreach($defs as $name=>$d){
                    $v=$d['field']===null?null:($d['pillar']==='supplemental_fundamental'?((($context['supplemental_fundamental']['status']??null)==='RESEARCH_ONLY_ATTESTED_ISSUER')?($context['supplemental_fundamental']['values'][$d['field']]??null):null):($p[$d['pillar']]['values'][$d['field']]??null));
                    if($d['pillar']==='twse_reported_factors'){
                        $tw=$context['twse_reported_factors']??null;
                        $v=($tw['status']??null)==='SOURCE_REPORTED_FACTORS_RESEARCH_ONLY'?($tw['values'][$d['field']]??null):null;
                        $periods[$name]=$tw['periods'][$d['field']]??null;
                        if($periods[$name]===null)$v=null;
                    }
                    $raw[$name]=(is_int($v)||is_float($v))&&is_finite((float)$v)?$v:null;$scores[$name]=null;
                }
                $rows[$identity]=['identity'=>$identity,'snapshot_id'=>$p['id'],'snapshot_sha256'=>$p['snapshot_sha256'],'group'=>$g,'context_sha256'=>$context['context_sha256']??null,'raw'=>$raw,'reported_factor_periods'=>$periods,'percentiles'=>$scores,'country_context'=>$p['country_context']??null,'issues'=>$p['issues']];
                if($g!==null)$groups[$g][]=$identity;
            }
            ksort($groups);$diagnostics=[];$stats=app(FactorStatistics::class);
            foreach($groups as $g=>$members){
                $factors=[];$pairs=[];$arrays=[];
                foreach($defs as $name=>$d){
                    $v=[];
                    foreach($members as $id)if($rows[$id]['raw'][$name]!==null)$v[$id]=$rows[$id]['raw'][$name]*$d['direction'];
                    $n=count($v);$status=$d['field']===null?'HOLD_REQUIRED_EVIDENCE':($n<self::MINIMUM?'INSUFFICIENT_GROUP':(max($v)===min($v)?'CONSTANT':'RESEARCH_ONLY'));
                    if($d['pillar']==='twse_reported_factors'&&$n){
                        $periods=array_unique(array_map(fn($id)=>$rows[$id]['reported_factor_periods'][$name]??null,array_keys($v)));
                        if(count($periods)!==1||in_array(null,$periods,true))$status='MIXED_REPORTED_PERIODS';
                    }
                    if($status==='RESEARCH_ONLY'){
                        foreach($stats->ranks($v) as $id=>$rank)$rows[$id]['percentiles'][$name]=round(100*($rank-1)/($n-1),8);
                        $arrays[$name]=$v;
                    }
                    $factors[$name]=['status'=>$status,'observed'=>$n,'missing'=>count($members)-$n,'coverage'=>round($n/count($members),8)];
                }
                $names=array_keys($arrays);
                for($i=0;$i<count($names);$i++)for($j=$i+1;$j<count($names);$j++){
                    $a=$names[$i];$b=$names[$j];$r=$stats->spearman($arrays[$a],$arrays[$b],self::MINIMUM);
                    $pairs[]=['a'=>$a,'b'=>$b,'spearman'=>$r,'paired'=>count(array_intersect_key($arrays[$a],$arrays[$b])),'redundancy_review'=>$r!==null&&abs($r)>=0.85];
                }
                $diagnostics[$g]=['members'=>count($members),'factors'=>$factors,'correlations'=>$pairs];
            }
            $result=['contract'=>self::CONTRACT,'decision_cutoff'=>reset($snapshots)['decision_cutoff'],'basis'=>$basis,'rows'=>array_values($rows),'groups'=>$diagnostics,'unclassified'=>count(array_filter($rows,fn($r)=>$r['group']===null)),'issuer_independence_verified'=>false,'sector_status'=>$basis==='reported_industry'&&$groups?'SOURCE_REPORTED_INDUSTRY_GROUPS_ONLY':'HOLD_NO_PIT_SECTOR_EVIDENCE','factor_selection'=>'NOT_PERFORMED','status'=>'RESEARCH_ONLY','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
            return $result+['study_sha256'=>hash('sha256',json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)),'requests'=>0];
        });
    }

    // Fixed research family. Compare technical-only to added factors on
    // the exact same eligible rows, not on different complete-case cohorts.
    public const REPLAY_FAMILIES=[
        'TECHNICAL'=>[],
        'TARGET_FUNDAMENTAL'=>['target_margin','target_revenue_yoy'],
        'DIVIDEND_NOTICE'=>['cash_notice_in_horizon'],
        'FUNDAMENTAL'=>['margin_gap','revenue_yoy_gap'],
        'MACRO'=>['us_10y','usd_twd'],
        'DIVIDEND'=>['announced_cash_ratio'],
        'FULL'=>['margin_gap','revenue_yoy_gap','us_10y','usd_twd','announced_cash_ratio']
    ];
    private const BASE_FEATURES=['momentum_5_gap','momentum_20_gap','volatility_gap'];
    private const MIN_TRAIN=40;

    private function finite(mixed $v):?float{
        return (is_int($v)||is_float($v))&&is_finite((float)$v)?(float)$v:null;
    }
    private function difference(mixed $a,mixed $b):?float{
        $a=$this->finite($a);$b=$this->finite($b);
        return $a===null||$b===null?null:$this->finite($a-$b);
    }
    private function pairedFeatures(array $a,array $b,string $end):array{
        $f=[];
        foreach(['momentum_5_gap'=>'close_change_5_observations_pct','momentum_20_gap'=>'close_change_20_observations_pct','volatility_gap'=>'volatility_20_observations_pct'] as $k=>$v)
            $f[$k]=$this->difference($a['market']['values'][$v]??null,$b['market']['values'][$v]??null);
        foreach(['margin_gap'=>'twse_operating_margin_pct','revenue_yoy_gap'=>'twse_month_revenue_yoy_pct'] as $k=>$v){
            $aa=$a['twse_reported_factors']??[];$bb=$b['twse_reported_factors']??[];
            $period=$aa['periods'][$v]??null;
            $f[$k]=$period!==null&&$period===($bb['periods'][$v]??null)&&
                ($aa['status']??null)==='SOURCE_REPORTED_FACTORS_RESEARCH_ONLY'&&($bb['status']??null)==='SOURCE_REPORTED_FACTORS_RESEARCH_ONLY'
                ?$this->difference($aa['values'][$v]??null,$bb['values'][$v]??null):null;
        }
        // An instrument proxy may be an ETF with no comparable corporate
        // statement. Keep target-only levels distinct from relative factors.
        $tw=$a['twse_reported_factors']??[];
        foreach(['target_margin'=>'twse_operating_margin_pct','target_revenue_yoy'=>'twse_month_revenue_yoy_pct'] as $k=>$v)
            $f[$k]=($tw['status']??null)==='SOURCE_REPORTED_FACTORS_RESEARCH_ONLY'&&isset($tw['periods'][$v])?$this->finite($tw['values'][$v]??null):null;
        foreach(['us_10y'=>'DGS10','usd_twd'=>'DEXTAUS'] as $k=>$v){
            $m=$a['cross_asset_context']['series'][$v]??[];
            $f[$k]=($m['status']??null)==='LOCALLY_OBSERVED_REVISED_SERIES'&&($m['age_days']??PHP_INT_MAX)<=14?$this->finite($m['value']??null):null;
        }
        // A missing schedule is not a zero dividend. Only a single clear
        // announced cash event within the planned horizon is represented.
        $events=array_values(array_filter($a['dividend_announcement_context']['events']??[],fn($x)=>$x['ex_date_reported']<=$end));
        $f['announced_cash_ratio']=count($events)===1&&$events[0]['status']==='CASH_NOTICE_ONLY'
            ?$this->finite($events[0]['gross_cash_to_reference_price_pct']??null):null;
        // This is an observation about the archived notice snapshot, not
        // a claim of no dividend. Unknown/stale/conflicting remains missing.
        $cal=$a['dividend_announcement_context']??[];
        $stamp=$cal['observed_at']??null;$cutoff=$a['decision_cutoff']??null;
        $f['cash_notice_in_horizon']=null;
        if(is_string($stamp)&&is_string($cutoff)&&UnifiedHistoricalMarketData::date(substr($stamp,0,10))&&
            UnifiedHistoricalMarketData::date($cutoff)&&$stamp<$cutoff.' 00:00:00'&&
            (new \DateTimeImmutable(substr($stamp,0,10)))->diff(new \DateTimeImmutable($cutoff))->days<=7&&
            preg_match('/^[a-f0-9]{64}$/D',(string)($cal['source_sha256']??''))&&
            in_array($cal['status']??null,['REPORTED_EX_DATE_CALENDAR','NO_MATCH_IN_CURRENT_SNAPSHOT'],true)){
            if(!$events)$f['cash_notice_in_horizon']=0.0;
            elseif(count($events)===1&&$events[0]['status']==='CASH_NOTICE_ONLY'&&($events[0]['cash_per_share_reported']??0)>0)
                $f['cash_notice_in_horizon']=1.0;
        }
        return $f;
    }

    /** Small standardized least-squares solver, unpenalized intercept.
     * Ridge lambda=0.25*n fixed in standardized units. OLS reports
     * unavailable at numerical rank deficiency rather than fake estimates. */
    private function regression(array $rows,array $fields,array $x,float $penalty):?float{
        $n=count($rows);if($n<self::MIN_TRAIN)return null;
        $meanY=array_sum(array_column($rows,'y'))/$n;
        $columns=[];$z=[];
        foreach($fields as $field){
            $col=array_map(fn($r)=>$r['x'][$field],$rows);
            $mu=array_sum($col)/$n;$sd=sqrt(array_sum(array_map(fn($v)=>($v-$mu)**2,$col))/$n);
            if($sd<=1e-10)continue; // constant in training, never learn from test
            $columns[]=array_map(fn($v)=>($v-$mu)/$sd,$col);
            $z[]=($x[$field]-$mu)/$sd;
        }
        $p=count($columns);if(!$p)return $meanY;
        $a=[];
        for($i=0;$i<$p;$i++){
            $a[$i]=[];
            for($j=0;$j<$p;$j++){
                $sum=0.0;for($k=0;$k<$n;$k++)$sum+=$columns[$i][$k]*$columns[$j][$k];
                $a[$i][$j]=$sum/$n+($i===$j?$penalty:0.0);
            }
            $sum=0.0;for($k=0;$k<$n;$k++)$sum+=$columns[$i][$k]*($rows[$k]['y']-$meanY);
            $a[$i][$p]=$sum/$n;
        }
        for($i=0;$i<$p;$i++){
            $pivot=$i;for($j=$i+1;$j<$p;$j++)if(abs($a[$j][$i])>abs($a[$pivot][$i]))$pivot=$j;
            if(abs($a[$pivot][$i])<1e-10)return null;
            [$a[$i],$a[$pivot]]=[$a[$pivot],$a[$i]];
            $d=$a[$i][$i];for($j=$i;$j<=$p;$j++)$a[$i][$j]/=$d;
            for($k=0;$k<$p;$k++)if($k!==$i){
                $d=$a[$k][$i];for($j=$i;$j<=$p;$j++)$a[$k][$j]-=$d*$a[$i][$j];
            }
        }
        $prediction=$meanY;foreach($z as $i=>$v)$prediction+=$v*$a[$i][$p];
        return $this->finite($prediction);
    }

    private function replayFamily(array $rows,array $extra,array $baseFields=self::BASE_FEATURES):array{
        $fields=array_merge($baseFields,$extra);
        $complete=fn($r)=>!array_filter($fields,fn($f)=>$this->finite($r['x'][$f]??null)===null);
        $coverage=count(array_filter($rows,$complete));$records=[];$skipped=['missing_features'=>0,'insufficient_training'=>0];
        $models=['ZERO','MEAN','TECH_OLS','TECH_RIDGE','EXTENDED_OLS','EXTENDED_RIDGE'];
        foreach($rows as $r){
            if(!$complete($r)){$skipped['missing_features']++;continue;}
            $train=array_values(array_filter($rows,fn($v)=>$complete($v)&&$this->finite($v['y'])!==null&&
                $v['date']<$r['date']&&$v['end']<$r['date']&&is_string($v['mature_at'])&&$v['mature_at']<$r['date'].' 00:00:00'));
            if(count($train)<self::MIN_TRAIN){$skipped['insufficient_training']++;continue;}
            $pred=['ZERO'=>0.0,'MEAN'=>array_sum(array_column($train,'y'))/count($train),
                'TECH_OLS'=>$this->regression($train,$baseFields,$r['x'],0.0),
                'TECH_RIDGE'=>$this->regression($train,$baseFields,$r['x'],.25),
                'EXTENDED_OLS'=>$this->regression($train,$fields,$r['x'],0.0),
                'EXTENDED_RIDGE'=>$this->regression($train,$fields,$r['x'],.25)];
            $records[]=['date'=>$r['date'],'issue_sha256'=>$r['issue_sha256'],'train_count'=>count($train),
                'last_mature_at'=>max(array_column($train,'mature_at')),'predictions'=>$pred,'actual'=>$r['y']];
        }
        $metrics=[];$matched=[];
        // Strict common sample for ridge ablation; an unavailable OLS
        // challenger must not discard otherwise useful matched ridge pairs.
        $common=array_values(array_filter($records,fn($r)=>$this->finite($r['actual'])!==null));
        foreach($models as $m){
            $v=array_values(array_filter($common,fn($r)=>$r['predictions'][$m]!==null));
            $metrics[$m]=['n'=>count($v),'mae_pp'=>$v?array_sum(array_map(fn($r)=>abs($r['actual']-$r['predictions'][$m]),$v))/count($v):null];
        }
        foreach(['OLS','RIDGE'] as $m){
            $v=array_values(array_filter($common,fn($r)=>$r['predictions']['TECH_'.$m]!==null&&$r['predictions']['EXTENDED_'.$m]!==null));
            $matched[$m]=['n'=>count($v),'mae_improvement_pp'=>$v?array_sum(array_map(fn($r)=>abs($r['actual']-$r['predictions']['TECH_'.$m])-abs($r['actual']-$r['predictions']['EXTENDED_'.$m]),$v))/count($v):null];
        }
        return ['fields'=>$fields,'complete_feature_rows'=>$coverage,'skipped'=>$skipped,'predictions'=>count($records),
            'matured_predictions'=>count($common),'metrics'=>$metrics,'matched_ablation'=>$matched,'records'=>$records];
    }

    /** Read-only research replay of already sealed prospective samples.
     * Not a total-return backtest: target is observed price change minus proxy.
     * Existing registered competition code is not changed. */
    public function prospectiveRegression(int $owner,int $protocol,bool $series=false):array{
        $this->owner($owner);
        $protocols=app(ProspectiveValidationProtocol::class);$selected=$protocols->read($owner,$protocol);
        $ids=[$protocol];$excluded=[];
        if($series){
            $ids=[];$lastEnd=null;
            $candidates=DB::table('ii_validation_protocols')->where(['user_id'=>$owner,'identity'=>$selected['identity']])
                ->where('holdout_start','<=',$selected['holdout_start'])->orderBy('holdout_start')->orderBy('id')->pluck('id');
            foreach($candidates as $id){
                $p=$protocols->read($owner,(int)$id);
                foreach(['identity','benchmark_identity','source','currency','price_basis','outcome_rule'] as $key){
                    if($p[$key]!==$selected[$key]){ $excluded[(int)$id]='INCOMPATIBLE_SCOPE';continue 2; }
                }
                if($lastEnd!==null&&$p['holdout_start']<=$lastEnd)throw new \RuntimeException('II_FACTOR_OVERLAPPING_PROTOCOLS');
                $ids[]=(int)$id;$lastEnd=$p['holdout_end'];
            }
        }
        $issues=[];$outcomes=[];$ledgerHashes=[];
        foreach($ids as $id){
            $ledger=app(ShadowOutcomeLedger::class)->report($owner,$id);
            $ledgerHashes[$id]=$ledger['report_sha256'];
            foreach($ledger['issues'] as $i){
                // Legacy manually issued windows can have another horizon.
                $days=(new \DateTimeImmutable($i['decision_cutoff']))->diff(new \DateTimeImmutable($i['planned_outcome_date']))->days;
                if($days!==7)continue;
                if(isset($issues[$i['decision_cutoff']]))throw new \RuntimeException('II_FACTOR_DUPLICATE_DECISION');
                $issues[$i['decision_cutoff']]=$i;
            }
            foreach($ledger['outcomes'] as $o)if(isset($issues[$o['decision_cutoff']]))$outcomes[$o['decision_cutoff']]=$o;
        }
        $issues=array_values($issues);usort($issues,fn($a,$b)=>strcmp($a['decision_cutoff'],$b['decision_cutoff']));
        $rows=[];$lastEnd=null;$overlap=0;
        foreach($issues as $i){
            if(!isset($i['research_contexts']))continue;
            // Greedy calendar windows fixed from issue dates alone,
            // independent of future results and factor availability.
            if($lastEnd!==null&&$i['decision_cutoff']<=$lastEnd){$overlap++;continue;}
            $lastEnd=$i['planned_outcome_date'];
            [$a,$b]=array_map(fn($v)=>app(UnifiedPitContext::class)->read($owner,$v['context_id']),$i['research_contexts']);
            $o=$outcomes[$i['decision_cutoff']]??null;
            $rows[]=['date'=>$i['decision_cutoff'],'end'=>$lastEnd,'x'=>$this->pairedFeatures($a,$b,$lastEnd),
                'issue_sha256'=>$i['event_sha256'],'y'=>$o['raw_excess_change_pp']??null,'mature_at'=>$o['recorded_at']??null];
        }
        $families=[];foreach(self::REPLAY_FAMILIES as $key=>$extra)$families[$key]=$this->replayFamily($rows,$extra);
        $result=['contract'=>'II_PROSPECTIVE_FACTOR_REGRESSION_V1','protocol_id'=>$protocol,'protocol_series'=>$ids,'excluded_protocols'=>$excluded,'ledger_hashes'=>$ledgerHashes,'ledger_sha256'=>$series?null:$ledgerHashes[$protocol],
            'status'=>count(array_filter($families,fn($f)=>$f['matured_predictions']>0))?'EXPLORATORY_PRICE_RELATIVE_REPLAY':'INSUFFICIENT_MATURED_MATCHED_SAMPLE',
            'target'=>'RAW_CLOSE_CHANGE_MINUS_PROXY_NOT_TOTAL_RETURN','minimum_training'=>self::MIN_TRAIN,'ridge_penalty_standardized'=>.25,
            'nonoverlapping_issue_rows'=>count($rows),'overlapping_issues_skipped'=>$overlap,'families'=>$families,
            'original_release_vintage_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,
            'decision'=>'ABSTAIN','requests'=>0];
        return $result+['report_sha256'=>hash('sha256',json_encode($result,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }


    private const HISTORICAL_TECH=['momentum_5','momentum_20','volatility_20'];
    private const HISTORICAL_SEC_FAMILIES=[
        'TECHNICAL'=>[],
        'QUARTER_QUALITY'=>['quarter_margin','quarter_income_assets'],
        'ANNUAL_QUALITY'=>['annual_margin','annual_cashflow_margin'],
        'FULL'=>['quarter_margin','quarter_income_assets','annual_margin','annual_cashflow_margin']
    ];

    /** Select as-filed versions from the same verified original, with
     * conservative date-only availability. Never select by eventual return. */
    private function historicalFilingAt(array $history,string $date,string $kind,int $maxAge):?array{
        $best=[];$order=null;
        foreach($history as $r){
            if($r['period_kind']!==$kind||$r['filed']>=$date||$r['available_no_earlier_than_day']>$date||$r['period_end']>=$date)continue;
            if((new \DateTimeImmutable($r['period_end']))->diff(new \DateTimeImmutable($date))->days>$maxAge)continue;
            $key=[$r['period_end'],$r['filed']];
            if($order===null||$key>$order){$order=$key;$best=[$r];}
            elseif($key===$order)$best[]=$r;
        }
        return count($best)===1?$best[0]:null;
    }
    /** Reconstructed panel on a single source's observed dates. A later
     * archive is not original vintage. Next close is a price proxy, not a fill. */
    private function historicalSecRows(array $prices,array $filings,array $closedDays=[],int $horizon=5):array{
        if(!in_array($horizon,[5,10,20,60],true))throw new \InvalidArgumentException('II_HISTORICAL_REPLAY_HORIZON');
        $rows=[];$n=count($prices);$skipped=0;$unresolved=0;
        $valid=function(int $lo,int $hi)use($prices,$closedDays):bool{
            for($j=$lo;$j<=$hi;$j++){
                if($prices[$j]['volume']<=0||$prices[$j]['close']<=0)return false;
                if($j>$lo&&!$this->pinnedGapAllowed($prices[$j-1]['date'],$prices[$j]['date'],$closedDays))return false;
            }
            return true;
        };
        for($i=20;$i+$horizon<$n;$i+=$horizon){
            if(!$valid($i-20,$i)){$skipped++;continue;}
            $date=$prices[$i]['date'];$end=$prices[$i+$horizon]['date'];$entry=$prices[$i+1]['date'];
            $changes=[];for($j=$i-19;$j<=$i;$j++)$changes[]=100*($prices[$j]['close']/$prices[$j-1]['close']-1);
            $mu=array_sum($changes)/20;
            $q=$this->historicalFilingAt($filings,$date,'QUARTER_DURATION',180);
            $a=$this->historicalFilingAt($filings,$date,'ANNUAL_DURATION',550);
            $x=['momentum_5'=>100*($prices[$i]['close']/$prices[$i-5]['close']-1),
                'momentum_20'=>100*($prices[$i]['close']/$prices[$i-20]['close']-1),
                'volatility_20'=>sqrt(array_sum(array_map(fn($r)=>($r-$mu)**2,$changes))/19),
                'quarter_margin'=>$this->finite($q['factors']['net_margin_pct']??null),
                'quarter_income_assets'=>$this->finite($q['factors']['income_assets_pct']??null),
                'annual_margin'=>$this->finite($a['factors']['net_margin_pct']??null),
                'annual_cashflow_margin'=>$this->finite($a['factors']['ocf_margin_pct']??null)];
            $known=$valid($i,$i+$horizon);if(!$known)$unresolved++;
            $lineage=['anchor'=>$prices[$i]['source_sha256'],'entry'=>$prices[$i+1]['source_sha256'],'exit'=>$prices[$i+$horizon]['source_sha256'],
                'quarter'=>$q?array_intersect_key($q,array_flip(['accession','filed','period_end','period_version_number'])):null,
                'annual'=>$a?array_intersect_key($a,array_flip(['accession','filed','period_end','period_version_number'])):null];
            // Only synthetic chronology for reconstructed outcomes. Do not
            // write these into the prospective ledger or PIT feature store.
            $rows[]=['date'=>$date,'feature_start'=>$prices[$i-20]['date'],'entry'=>$entry,'end'=>$end,'x'=>$x,'lineage'=>$lineage,
                'issue_sha256'=>hash('sha256',json_encode([$date,$entry,$end,$x,$lineage],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)),
                'y'=>$known?100*($prices[$i+$horizon]['close']/$prices[$i+1]['close']-1):null,
                'mature_at'=>$known?$end.' 23:59:59':null];
        }
        return ['rows'=>$rows,'skipped_feature_windows'=>$skipped,'unresolved_outcome_windows'=>$unresolved,
            'candidate_windows'=>max(0,intdiv(max(0,$n-21),$horizon))];
    }
    private function historicalProfitMetrics(array $family,array $costs):array{
        $records=$family['records'];$methods=['CASH','ALWAYS','MEAN','TECH_OLS','TECH_RIDGE','EXTENDED_OLS','EXTENDED_RIDGE'];
        $threshold=100*((1+$costs['buy_bps']/10000)/(1-$costs['sell_bps']/10000)-1);
        $out=[];
        foreach($methods as $m){
            $capital=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$unknown=0;$unavailable=0;$resolved=0;
            foreach($records as $r){
                $pred=$r['predictions'][$m]??null;
                if(!in_array($m,['CASH','ALWAYS'],true)&&$pred===null)$unavailable++;
                $take=$m==='ALWAYS'||($m!=='CASH'&&$pred!==null&&$pred>$threshold);
                if($r['actual']===null){if($take)$unknown++;continue;}
                $resolved++;
                if($take){
                    $net=(1+$r['actual']/100)*(1-$costs['sell_bps']/10000)/(1+$costs['buy_bps']/10000)-1;
                    $capital*=1+$net;$trades++;$wins+=(int)($net>0);
                }
                $peak=max($peak,$capital);$dd=max($dd,100*(1-$capital/$peak));
            }
            $out[$m]=['resolved_windows'=>$resolved,'unavailable_forecasts'=>$unavailable,'trades'=>$trades,'wins'=>$wins,'unresolved_active'=>$unknown,
                'compounded_price_proxy_net_pct'=>$resolved&&!$unknown?100*($capital-1):null,
                'window_close_drawdown_pct'=>$resolved&&!$unknown?$dd:null];
        }
        return ['break_even_pct'=>$threshold,'methods'=>$out,'scope'=>'MATCHED_FAMILY_WINDOWS_NULL_FORECAST_MEANS_CASH'];
    }

    /** No external requests or archive writes. Use existing SEC issuer
     * discovery to link the current candidate, not to assert historical ID. */
    public function historicalSecRegression(int $owner,string $identity,string $source,string $from,string $to,string $archiveAsOf,array $costs):array{
        $this->owner($owner);
        if(!preg_match('/^[A-Z0-9.\-]{1,16}@(XNAS|XNYS|XASE)$/D',$identity)||
            !in_array($source,['PINNED_GLOBAL_ARCHIVE','MARKET_HISTORY'],true)||
            !UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||!UnifiedHistoricalMarketData::date($archiveAsOf)||
            $from>$to||$to>=$archiveAsOf||$archiveAsOf>now('UTC')->toDateString()||
            (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>3660)throw new \InvalidArgumentException('II_SEC_REGRESSION_SCOPE');
        foreach(['buy_bps','sell_bps'] as $k){
            $v=$costs[$k]??null;
            if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>1000)throw new \InvalidArgumentException('II_SEC_REGRESSION_COSTS');
            $costs[$k]=(float)$v;
        }
        $costs=array_intersect_key($costs,array_flip(['buy_bps','sell_bps']));
        $base=['contract'=>'II_SEC_HISTORICAL_FACTOR_REPLAY_V1','identity'=>$identity,'source'=>$source,'from'=>$from,'to'=>$to,
            'archive_as_of'=>$archiveAsOf,'cost_assumptions'=>$costs,'status'=>'MISSING_ISSUER_CANDIDATE',
            'target'=>'NEXT_OBSERVED_CLOSE_TO_FIFTH_OBSERVED_CLOSE_PRICE_PROXY','horizon_observations'=>5,
            'filing_availability'=>'FILED_DATE_STRICTLY_BEFORE_ANCHOR','maturity_mode'=>'RECONSTRUCTED_END_DAY_NOT_ACTUAL_OBSERVATION',
            'information_mode'=>'RECONSTRUCTED_FROM_LATER_ARCHIVES','minimum_training'=>self::MIN_TRAIN,'families'=>[],
            'original_release_vintage_verified'=>false,'historical_identity_verified'=>false,'calendar_verified'=>false,
            'price_adjustment_verified'=>false,'execution_verified'=>false,'dividends_added'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN','requests'=>0];
        $candidate=app(OfficialMarketReferenceArchive::class)->issuerCandidates($owner,$identity,$archiveAsOf);
        if($candidate['status']!=='CURRENT_CANDIDATE'||count($candidate['rows'])!==1)return $base;
        $row=$candidate['rows'][0];
        if(!preg_match('/^SEC:([0-9]{10})$/D',$row['issuer_id'],$m))throw new \RuntimeException('II_SEC_REGRESSION_ISSUER');
        $base['issuer_candidate']=$row;$base['issuer_source_sha256']=$candidate['source_sha256'];$base['issuer_observed_at']=$candidate['acquired_at'];
        $h=app(SecFundamentalArchive::class)->filingHistory($owner,$m[1],$archiveAsOf,$archiveAsOf);
        if(!$h)return array_replace($base,['status'=>'MISSING_LOCAL_FILING_ARCHIVE']);
        $base['filing_source_sha256']=$h['source_sha256'];$base['filing_observed_at']=$h['locally_observed_at'];
        $base['filing_observations']=$h['observations'];$base['filing_conflicts_excluded']=$h['excluded_conflicting_groups'];
        $p=app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$archiveAsOf);
        $series=array_values(array_filter($p['series'],fn($v)=>$v['source']===$source&&$v['integrity']==='RAW_HASH_VERIFIED'&&$v['currency']==='USD'));
        if(count($series)!==1)return array_replace($base,['status'=>isset($p['source_errors'][$source])?'PRICE_REVIEW_REQUIRED':'MISSING_LOCAL_PRICE_ARCHIVE']);
        $v=$series[0];
        $base['price_basis']=$v['price_basis'];$base['price_observed_at']=$v['locally_observed_at'];$base['price_source_hashes']=array_values(array_unique(array_column($v['rows'],'source_sha256')));
        $panel=$this->historicalSecRows($v['rows'],$h['rows']);
        $families=[];
        foreach(self::HISTORICAL_SEC_FAMILIES as $name=>$fields){
            $f=$this->replayFamily($panel['rows'],$fields,self::HISTORICAL_TECH);
            $f['price_proxy_profit']=$this->historicalProfitMetrics($f,$costs);
            $families[$name]=$f;
        }
        $report=array_replace($base,['status'=>count(array_filter($families,fn($f)=>$f['matured_predictions']>0))?'EXPLORATORY_SEC_PRICE_PROXY_REPLAY':'INSUFFICIENT_MATCHED_SAMPLE',
            'price_observations'=>count($v['rows']),'first_price_date'=>$v['first_date'],'last_price_date'=>$v['last_date'],
            'candidate_windows'=>$panel['candidate_windows'],'skipped_feature_windows'=>$panel['skipped_feature_windows'],'unresolved_outcome_windows'=>$panel['unresolved_outcome_windows'],
            'distinct_quarter_accessions'=>count(array_unique(array_filter(array_map(fn($r)=>$r['lineage']['quarter']['accession']??null,$panel['rows'])))),
            'distinct_annual_accessions'=>count(array_unique(array_filter(array_map(fn($r)=>$r['lineage']['annual']['accession']??null,$panel['rows'])))),
            'panel'=>$panel['rows'],'families'=>$families,'limitations'=>'CURRENT_ISSUER_CANDIDATE_LATER_ARCHIVES_NOT_ORIGINAL_VINTAGE_CLOSE_PROXY_NO_ACTUAL_EXECUTION']);
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }

    /** Pinned multi-market research, using the same chronological regression
     * and non-overlapping price windows as the SEC replay. No acquisition. */
    /** Reuse the existing chronological technical and rule research on
     * one independently verified monthly FinMind series. Current archive
     * reconstruction never creates a historical PIT snapshot or signal. */
    public function taiwanFinMindReplay(int $owner,string $from,string $to,array $costs):array{
        $this->owner($owner);
        $costs=$this->pinnedReplayScope($from,$to,$costs,10227);
        if($from<'1999-01-01')throw new \InvalidArgumentException('II_FINMIND_REPLAY_SCOPE');
        $identity=FinMindHistoryFallback::DEPTH_CODE.'@XTAI';
        $base=['contract'=>'II_FINMIND_DEPTH_REPLAY_V1','identity'=>$identity,'source'=>'FINMIND','from'=>$from,'to'=>$to,
            'price_basis'=>'SOURCE_REPORTED_ADJUSTMENT_NOT_VERIFIED','cost_assumptions'=>$costs,
            'scope'=>'SINGLE_SOURCE_RETROSPECTIVE_PRICE_PROXY_NO_PIT_NO_PRICE_SPLICE',
            'calendar_verified'=>false,'historical_identity_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        try{$read=app(TaiwanLocalHistory::class)->currentFinMind($owner,FinMindHistoryFallback::DEPTH_CODE,$from,$to);}
        catch(\RuntimeException $e){return ['status'=>'HOLD_ARCHIVE_REVIEW','observations'=>0,'reason'=>'II_FINMIND_REPLAY_INTEGRITY']+$base;}
        $rows=$read['rows'];
        $base+=['evaluated_at'=>$read['evaluated_at'],'locally_observed_at'=>$read['locally_observed_at'],
            'observations'=>count($rows),'first_date'=>$rows[0]['date']??null,'last_date'=>$rows?$rows[array_key_last($rows)]['date']:null,
            'source_hashes'=>array_values(array_unique(array_column($rows,'source_sha256')))];
        if(!$rows)return ['status'=>'MISSING_LOCAL_ARCHIVE','historical_depth_plan'=>null]+$base;
        // Stable data/method/cost identity, independent of evaluation time.
        // Not a persisted cache or automatic retraining receipt. The exact
        // archive is still verified on every current read.
        $issuer=app(TaiwanIssuerDividendEvidence::class);
        $issuerEvents=$issuer->inspect($identity,$from,$to,$rows);
        $calendar=app(FinMindTradingCalendar::class)->researchReference($owner);
        $calendarIdentity=array_diff_key($calendar,['rows'=>true]);
        $base['research_calendar_reference']=$calendarIdentity;
        $base['research_input_sha256']=hash('sha256',json_encode(['II_FINMIND_DEPTH_REPLAY_INPUT_V3',
            $identity,$from,$to,$costs,$rows,$issuerEvents,$calendarIdentity],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        // No relaxation for unknown exchange closures; gaps and nonpositive
        // volume remain explicit holds. No inferred corporate actions.
        $panel=$this->historicalSecRows($rows,[]);
        $fixed=$this->pinnedUntrainedRules($panel,$rows,5,$costs);
        $horizons=$this->pinnedHorizonDiagnostics($rows,[],$costs);
        $depth=app(HistoricalDepthPlanner::class)->plan($identity,$base['price_basis'],$base['first_date'],$base['last_date'],
            array_merge([$fixed],array_column($horizons['horizons'],'fixed_rule_research')));
        $actionWindows=[];$calendarWindows=[];
        foreach([5,10,20,60] as $h){
            $windows=$h===5?$panel:$this->historicalSecRows($rows,[],[],$h);
            $actionWindows[$h]=$issuer->windowDiagnostics($windows['rows'],$issuerEvents['known_event_dates']);
            $calendarWindows[$h]=FinMindTradingCalendar::researchWindows($calendar,$rows,$issuerEvents['known_event_dates'],$windows['rows']);
        }
        $report=['status'=>'EXPLORATORY_ARCHIVE_REPLAY','fixed_rule_research'=>$fixed,'horizon_diagnostics'=>$horizons,
            'historical_depth_plan'=>$depth,'issuer_dividend_evidence'=>$issuerEvents,
            'known_action_window_diagnostics'=>$actionWindows,'calendar_window_diagnostics'=>$calendarWindows]+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }

    public function pinnedMarketComparison(int $owner,string $from,string $to,string $asOf,array $costs):array{
        $this->owner($owner);
        $costs=$this->pinnedReplayScope($from,$to,$costs);
        if(!UnifiedHistoricalMarketData::date($asOf)||$to>=$asOf||$asOf>now('UTC')->toDateString())throw new \InvalidArgumentException('II_PINNED_REPLAY_CUTOFF');
        $reports=[];$archives=[];
        foreach(PinnedGlobalHistorySource::manifest()['series'] as $spec){
            $id=$spec['id'];
            try{$archive=app(GlobalStoredHistoryReader::class)->read($owner,$id,true,$asOf);}
            catch(\RuntimeException $e){$reports[$id]=['status'=>'SOURCE_REVIEW_REQUIRED'];continue;}
            catch(\InvalidArgumentException $e){$reports[$id]=['status'=>'SOURCE_REVIEW_REQUIRED'];continue;}
            if($archive)$archives[$id]=$archive;
            $reports[$id]=$archive?$this->pinnedInstrumentReplay($archive,$from,$to,$costs,$asOf)+['locally_observed_at'=>$archive['locally_observed_at']]:['status'=>'MISSING_LOCAL_ARCHIVE_AT_CUTOFF'];
        }
        $report=['contract'=>'II_PINNED_MARKET_COMPARISON_V1','from'=>$from,'to'=>$to,'archive_as_of'=>$asOf,'cost_assumptions'=>$costs,
            'instruments'=>$reports,'cross_sectional_research'=>$this->pinnedCrossSectionalResearch($archives,$from,$to,$costs,$asOf),
            'scope'=>'INDEPENDENT_LOCAL_CURRENCY_PRICE_PROXY_REPLAYS_NO_CROSS_MARKET_PORTFOLIO',
            'information_mode'=>'LATER_ARCHIVE_RECONSTRUCTION_NOT_PIT','historical_identity_verified'=>false,'calendar_verified'=>false,
            'total_return_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }

    /** Offline acceptance of exact pinned public bytes already acquired by
     * the existing diagnostic job. Same engine as the local archive reader. */
    public function reviewPinnedReplay(string $identity,string $raw,string $from,string $to,array $costs):array{
        $costs=$this->pinnedReplayScope($from,$to,$costs);
        $a=app(GlobalEquityHistoryReview::class)->review($identity,$raw,true,true);
        return $this->pinnedInstrumentReplay($a,$from,$to,$costs)+['archive_mode'=>'PINNED_RAW_DIAGNOSTIC_NOT_LOCALLY_STORED'];
    }

    /** Exact pinned bytes only, no external request or archive write. */
    public function reviewPinnedPanel(array $rawByIdentity,string $from,string $to,array $costs):array{
        $costs=$this->pinnedReplayScope($from,$to,$costs);
        $allowed=array_column(PinnedGlobalHistorySource::manifest()['series'],'id');
        if(count($rawByIdentity)>count($allowed))throw new \InvalidArgumentException('II_PINNED_PANEL_SCOPE');
        $archives=[];
        foreach($rawByIdentity as $identity=>$raw){
            if(!in_array($identity,$allowed,true)||!is_string($raw))throw new \InvalidArgumentException('II_PINNED_PANEL_SCOPE');
            $archives[$identity]=app(GlobalEquityHistoryReview::class)->review($identity,$raw,true,true);
        }
        return $this->pinnedCrossSectionalResearch($archives,$from,$to,$costs,null)+['archive_mode'=>'PINNED_RAW_DIAGNOSTIC_NOT_LOCALLY_STORED'];
    }

    /** Leave-one-issuer-out experimental transfer. Separate raw and adjusted
     * bases; train only on peer outcomes ending before the target anchor.
     * Forty rows is a numerical fit floor, NOT forty independent outcomes.
     * The calendar interval packing count is a conservative overlap proxy,
     * not effective sample size or a statistical independence certificate. */
    private function pinnedCrossSectionalResearch(array $archives,string $from,string $to,array $costs,?string $asOf):array{
        $studies=[];$coverage=[];
        ksort($archives,SORT_STRING);
        foreach([20,60] as $horizon){
            $panels=[];
            foreach($archives as $id=>$a){
                $rows=[];
                foreach($a['rows'] as $v)if($v['date']>=$from&&$v['date']<=$to)$rows[]=$v+['source_sha256'=>$a['source_sha256']];
                $nonTrading=$this->pinnedNonTradingRows($id,$rows,$asOf);
                $rows=$nonTrading['rows'];
                $closures=$this->pinnedClosureEvidence($id,$rows,$asOf);
                foreach($nonTrading['excluded'] as $v)$closures['days'][$v['date']]=true;
                $panel=$this->historicalSecRows($rows,[],$closures['days'],$horizon);
                $panels[$id]=['basis'=>$a['source_price_basis'],'rows'=>$panel['rows'],'source_sha256'=>$a['source_sha256'],
                    'candidate_windows'=>$panel['candidate_windows']];
            }
            $baselineRows=[];$purgedRows=[];
            $baseline=$this->pinnedPeerPanel($panels,$horizon,$costs,false,$baselineRows);
            $purged=$this->pinnedPeerPanel($panels,$horizon,$costs,true,$purgedRows);
            $studies[]=$baseline+['purged_feature_window_challenger'=>$purged,
                'matched_chronology_comparison'=>$this->matchedPeerChronology($baselineRows,$purgedRows)];
        }
        return ['contract'=>'II_PINNED_CROSS_SECTIONAL_V1','scope'=>'POST_HOC_LEAVE_ONE_ISSUER_OUT_CHRONOLOGICAL_PEER_RESEARCH',
            'from'=>$from,'to'=>$to,'archive_as_of'=>$asOf,'studies'=>$studies,
            'source_count'=>count($archives),'missing_pinned_identities'=>array_values(array_diff(array_column(PinnedGlobalHistorySource::manifest()['series'],'id'),array_keys($archives))),
            'calendar_verified'=>false,'historical_identity_verified'=>false,'original_vintage_verified'=>false,
            'total_return_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Compare training chronology only on identical matured target windows.
     * Never compare unmatched aggregate MAE or choose a winner from this
     * reused test. Preserve per-issuer and basis separation. */
    private function matchedPeerChronology(array $baseline,array $purged):array{
        $lookup=[];$groups=[];$matched=0;
        foreach($baseline as $v){
            $key=$v['identity'].':'.$v['issue_sha256'];
            if(isset($lookup[$key]))throw new \RuntimeException('II_PEER_MATCH_DUPLICATE');
            $lookup[$key]=$v;
        }
        foreach($purged as $v){
            $key=$v['identity'].':'.$v['issue_sha256'];$a=$lookup[$key]??null;
            if(!$a||$a['basis']!==$v['basis']||$a['date']!==$v['date']||$a['end']!==$v['end']||
                $a['actual']!==$v['actual'])throw new \RuntimeException('II_PEER_MATCH_SCOPE');
            unset($lookup[$key]);$matched++;
            $g=&$groups[$v['identity']];
            if(!isset($g))$g=['price_basis'=>$v['basis'],'matched_windows'=>0,'loss_sums'=>[]];
            $g['matched_windows']++;
            foreach(['ZERO','MEAN','TECH_RIDGE'] as $m){
                $g['loss_sums'][$m]['baseline']=($g['loss_sums'][$m]['baseline']??0.0)+abs($v['actual']-$a['predictions'][$m]);
                $g['loss_sums'][$m]['purged']=($g['loss_sums'][$m]['purged']??0.0)+abs($v['actual']-$v['predictions'][$m]);
            }
            unset($g);
        }
        ksort($groups,SORT_STRING);
        foreach($groups as &$g){
            $g['metrics']=[];
            foreach($g['loss_sums'] as $m=>$v){
                $a=$v['baseline']/$g['matched_windows'];$b=$v['purged']/$g['matched_windows'];
                $g['metrics'][$m]=['anchor_maturity_mae_pp'=>$a,'feature_purged_mae_pp'=>$b,'anchor_minus_purged_mae_pp'=>$a-$b];
            }
            unset($g['loss_sums']);
        }unset($g);
        return ['contract'=>'II_MATCHED_PEER_CHRONOLOGY_V1','status'=>$matched?'MATCHED_EXPLORATORY_ONLY':'NO_MATCHED_OUTCOMES',
            'baseline_matured_windows'=>count($baseline),'purged_matured_windows'=>count($purged),'matched_windows'=>$matched,
            'baseline_only_windows'=>count($lookup),'instruments'=>$groups,
            'scope'=>'IDENTICAL_TARGET_WINDOWS_REUSED_HOLDOUT_NO_MODEL_SELECTION',
            'predictive_admitted'=>false,'trading_authorized'=>false];
    }

    private function pinnedPeerPanel(array $panels,int $horizon,array $costs,bool $purgeFeatureWindow=false,?array &$matchedRows=null):array{
        $reports=[];$pool=[];$paired=[];
        $fields=self::HISTORICAL_TECH;
        foreach($panels as $id=>$p)foreach($p['rows'] as $v)$pool[]=$v+['identity'=>$id,'basis'=>$p['basis']];
        // Interval scheduling by earliest finish maximizes the number of
        // globally disjoint closed anchor-to-outcome intervals.
        $blocks=static function(array $sample):int{
            usort($sample,fn($a,$b)=>strcmp($a['end'],$b['end'])?:strcmp($a['date'],$b['date'])?:strcmp($a['identity'],$b['identity']));
            $end='';$n=0;
            foreach($sample as $v)if($v['date']>$end){$n++;$end=$v['end'];}
            return $n;
        };
        foreach($panels as $id=>$p){
            $peers=array_values(array_filter(array_keys($panels),fn($other)=>$other!==$id&&$panels[$other]['basis']===$p['basis']));
            $by=array_column($p['rows'],null,'issue_sha256');
            $records=[];$audit=[];$skipped=0;$minBlocks=null;$maxBlocks=0;
            foreach($p['rows'] as $v){
                $cutoff=$purgeFeatureWindow?($v['feature_start']??null):$v['date'];
                if(!is_string($cutoff)||!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>$v['date']){
                    $skipped++;continue;
                }
                $train=array_values(array_filter($pool,fn($t)=>in_array($t['identity'],$peers,true)&&
                    $this->finite($t['y'])!==null&&$t['date']<$cutoff&&$t['end']<$cutoff&&
                    is_string($t['mature_at'])&&$t['mature_at']<$cutoff.' 00:00:00'&&
                    !array_filter($fields,fn($f)=>$this->finite($t['x'][$f]??null)===null)));
                $contributors=array_values(array_unique(array_column($train,'identity')));sort($contributors,SORT_STRING);
                $b=$blocks($train);
                // Exploratory alternative only; no reduction in the existing
                // per-issuer 40-window rule, no independent sample claim.
                if(count($train)<self::MIN_TRAIN||count($contributors)<3||$b<12){$skipped++;continue;}
                $ridge=$this->regression($train,$fields,$v['x'],.25);
                if($ridge===null){$skipped++;continue;}
                $mean=array_sum(array_column($train,'y'))/count($train);
                $minBlocks=min($minBlocks??$b,$b);$maxBlocks=max($maxBlocks,$b);
                $records[]=['date'=>$v['date'],'issue_sha256'=>$v['issue_sha256'],'actual'=>$v['y'],
                    'predictions'=>['ZERO'=>0.0,'MEAN'=>$mean,'TECH_RIDGE'=>$ridge]];
                $audit[]=['date'=>$v['date'],'training_cutoff_exclusive'=>$cutoff,'issue_sha256'=>$v['issue_sha256'],'training_rows'=>count($train),
                    'training_issuers'=>$contributors,'disjoint_calendar_intervals'=>$b,
                    'last_mature_at'=>max(array_column($train,'mature_at')),
                    'training_sha256'=>hash('sha256',json_encode(array_map(fn($t)=>[$t['identity'],$t['issue_sha256'],$t['y'],$t['mature_at']],$train),JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)),
                    'predictions'=>['MEAN'=>$mean,'TECH_RIDGE'=>$ridge]];
            }
            $resolved=array_values(array_filter($records,fn($v)=>$v['actual']!==null));
            foreach($resolved as $v){
                $x=$by[$v['issue_sha256']];
                $paired[]=['identity'=>$id,'basis'=>$p['basis'],'issue_sha256'=>$v['issue_sha256'],'date'=>$v['date'],'end'=>$x['end'],
                    'actual'=>$v['actual'],'predictions'=>$v['predictions']];
            }
            $metrics=[];
            foreach(['ZERO','MEAN','TECH_RIDGE'] as $name)$metrics[$name]=['n'=>count($resolved),
                'mae_pp'=>$resolved?array_sum(array_map(fn($v)=>abs($v['actual']-$v['predictions'][$name]),$resolved))/count($resolved):null];
            $reports[$id]=['price_basis'=>$p['basis'],'source_sha256'=>$p['source_sha256'],'same_basis_peer_ids'=>$peers,
                'candidate_windows'=>$p['candidate_windows'],'valid_feature_windows'=>count($p['rows']),
                'status'=>count($peers)<3?'INSUFFICIENT_SAME_BASIS_PEERS':(count($resolved)<self::MIN_TRAIN?'INSUFFICIENT_MATCHED_EVALUATION_SAMPLE':'EXPLORATORY_MATCHED_REPLAY'),
                'skipped_training_or_fit_windows'=>$skipped,'forecast_windows'=>count($records),'matured_windows'=>count($resolved),
                'unresolved_outcomes'=>count($records)-count($resolved),'min_training_disjoint_calendar_intervals'=>$minBlocks,
                'max_training_disjoint_calendar_intervals'=>$maxBlocks,
                'forecast_metrics'=>$metrics,'strict_methods'=>$this->pinnedPolicyMetrics($records,$by,$costs),
                'resolved_only_methods'=>$this->pinnedPolicyMetrics($resolved,$by,$costs),
                'audit_sha256'=>hash('sha256',json_encode($audit,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)),
                'audit_examples'=>array_slice($audit,-3),'predictive_admitted'=>false];
        }
        if($matchedRows!==null)$matchedRows=$paired;
        return ['horizon_observations'=>$horizon,'training_min_rows'=>self::MIN_TRAIN,'training_min_distinct_peers'=>3,
            'exploratory_min_disjoint_calendar_intervals'=>12,'minimum_matched_evaluation'=>self::MIN_TRAIN,
            'independence_verified'=>false,'effective_sample_size'=>null,'target_issuer_excluded_from_training'=>true,
            'training_boundary'=>$purgeFeatureWindow?'OUTCOME_MATURITY_STRICTLY_BEFORE_TARGET_FEATURE_START':'OUTCOME_MATURITY_STRICTLY_BEFORE_TARGET_ANCHOR',
            'calendar_cluster_diagnostics'=>app(PairedCalendarResearchDiagnostics::class)->summarize($paired),
            'instruments'=>$reports,'predictive_admitted'=>false,'trading_authorized'=>false];
    }

    private function pinnedReplayScope(string $from,string $to,array $costs,int $maxDays=3660):array{
        if(!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||$to>=now('UTC')->toDateString()||
            (new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>$maxDays)throw new \InvalidArgumentException('II_PINNED_REPLAY_SCOPE');
        foreach(['buy_bps','sell_bps'] as $k){
            $v=$costs[$k]??null;
            if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>1000)throw new \InvalidArgumentException('II_PINNED_REPLAY_COSTS');
            $costs[$k]=(float)$v;
        }
        return array_intersect_key($costs,array_flip(['buy_bps','sell_bps']));
    }

    /** Apply only reviewed closure facts, not a synthesized session calendar.
     * Existing observed rows inside a closure are conflicting evidence; do
     * not drop them or use that closure to waive gaps. */
    private function pinnedClosureEvidence(string $identity,array $prices,?string $asOf):array{
        $raw=file_get_contents(resource_path('data/pinned-exchange-closures-v1.json'));
        $manifest=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $mic=substr(strrchr($identity,'@'),1);
        $days=[];$used=[];$conflicts=[];$observed=array_fill_keys(array_column($prices,'date'),true);
        $available=$asOf===null?now('UTC')->toDateString()>=$manifest['reviewed_on']:$asOf>$manifest['reviewed_on'];
        if($available)foreach($manifest['rows'] as $r){
            if($r['mic']!==$mic)continue;
            if(!UnifiedHistoricalMarketData::date($r['from'])||!UnifiedHistoricalMarketData::date($r['to'])||$r['from']>$r['to']||
                (new \DateTimeImmutable($r['from']))->diff(new \DateTimeImmutable($r['to']))->days>30)throw new \RuntimeException('II_PINNED_CLOSURE_SCOPE');
            $interval=[];$conflict=false;
            for($d=new \DateTimeImmutable($r['from']);$d->format('Y-m-d')<=$r['to'];$d=$d->modify('+1 day')){
                $day=$d->format('Y-m-d');$interval[$day]=true;
                if(isset($observed[$day]))$conflict=true;
            }
            if($conflict){$conflicts[]=$r;continue;}
            $days+=$interval;$used[]=$r;
        }
        return ['days'=>$days,'sources'=>$used,'conflicts'=>$conflicts,'manifest_sha256'=>hash('sha256',$raw),
            'reviewed_on'=>$manifest['reviewed_on'],'available_at_cutoff'=>$available];
    }

    private function pinnedGapAllowed(string $from,string $to,array $closedDays):bool{
        if($from>=$to)return false;
        $a=new \DateTimeImmutable($from);$b=new \DateTimeImmutable($to);
        $gap=$a->diff($b)->days;
        if($gap<=7)return true;
        if($gap>31)return false;
        for($d=$a->modify('+1 day');$d<$b;$d=$d->modify('+1 day')){
            if((int)$d->format('N')>=6)continue;
            if(!isset($closedDays[$d->format('Y-m-d')]))return false;
        }
        return true;
    }

    /** Only exact, reviewed full-day closures can exclude a zero-volume
     * placeholder from a derived replay. Original archive remains untouched.
     * Never discard a positive-volume row or assume a half day was closed. */
    private function pinnedNonTradingRows(string $identity,array $rows,?string $asOf):array{
        $raw=file_get_contents(resource_path('data/pinned-nontrading-zero-volume-v2.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!=='II_PINNED_NONTRADING_ZERO_VOLUME_V2'||count($m['rows'])>400||
            ($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf)))
            throw new \RuntimeException('II_PINNED_NONTRADING_SCOPE');
        $mic=substr(strrchr($identity,'@'),1);
        $now=now('UTC')->format('Y-m-d\\TH:i:s\\Z');
        $boundary=$asOf===null?$now:$asOf.'T00:00:00Z';
        $lookup=[];$removed=[];$conflicts=[];$kept=[];$seen=[];$available=false;$deferred=0;
        foreach($m['rows'] as $v){
            $ts=$v['reviewed_at_utc']??null;
            $parsed=is_string($ts)?\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z',$ts,new \DateTimeZone('UTC')):false;
            if(!$parsed||$parsed->format('Y-m-d\\TH:i:s\\Z')!==$ts||
                !UnifiedHistoricalMarketData::date($v['date'])||empty($v['sources']))
                throw new \RuntimeException('II_PINNED_NONTRADING_SCOPE');
            $key=$v['mic'].':'.$v['date'];
            if(isset($seen[$key]))throw new \RuntimeException('II_PINNED_NONTRADING_SCOPE');
            $seen[$key]=true;
            // Current observations include the exact verified timestamp;
            // a historical date cutoff stays exclusive midnight UTC.
            $eligible=$ts<=$now&&($asOf===null?$ts<=$boundary:$ts<$boundary);
            $available=$available||$eligible;
            if($v['mic']!==$mic)continue;
            if(!$eligible){$deferred++;continue;}
            $lookup[$v['date']]=$v;
        }
        foreach($rows as $r){
            $e=$lookup[$r['date']]??null;
            if($e&&$r['volume']==0){
                $removed[]=$e+['source_sha256'=>$r['source_sha256']??null,'status'=>'EXCLUDED_REPORTED_ZERO_ON_REVIEWED_FULL_DAY_CLOSURE'];
                continue;
            }
            if($e)$conflicts[]=$e+['status'=>'POSITIVE_OR_NONZERO_VOLUME_CONFLICT'];
            $kept[]=$r;
        }
        return ['rows'=>$kept,'excluded'=>$removed,'conflicts'=>$conflicts,'manifest_sha256'=>hash('sha256',$raw),
            'reviewed_on'=>$m['reviewed_on'],'review_timezone'=>$m['review_timezone'],'available_at_cutoff'=>$available,
            'eligible_evidence_count'=>count($lookup),'deferred_evidence_count'=>$deferred,
            'observation_boundary_mode'=>$asOf===null?'CURRENT_UTC_INSTANT_INCLUSIVE':'UTC_MIDNIGHT_EXCLUSIVE'];
    }

    private function pinnedInstrumentReplay(array $archive,string $from,string $to,array $costs,?string $asOf=null,bool $reconcileNonTrading=true):array{
        $rows=[];
        foreach($archive['rows'] as $r)if($r['date']>=$from&&$r['date']<=$to)$rows[]=$r+['source_sha256'=>$archive['source_sha256']];
        $rawCount=count($rows);
        $nonTrading=$this->pinnedNonTradingRows($archive['identity'],$rows,$asOf);
        // Keep the prior exact methodology available as an embedded baseline.
        $baseline=null;
        if($reconcileNonTrading&&$nonTrading['excluded']){
            $prior=$this->pinnedInstrumentReplay($archive,$from,$to,$costs,$asOf,false);
            $baseline=array_intersect_key($prior,array_flip(['observations','candidate_windows','skipped_feature_windows','matched_matured_windows','matched_forecast_windows','methods','forecast_metrics']));
            $rows=$nonTrading['rows'];
        }
        $closures=$this->pinnedClosureEvidence($archive['identity'],$rows,$asOf);
        if($reconcileNonTrading)foreach($nonTrading['excluded'] as $v)$closures['days'][$v['date']]=true;
        $panel=$this->historicalSecRows($rows,[],$closures['days']);
        $family=$this->replayFamily($panel['rows'],[],self::HISTORICAL_TECH);
        $by=array_column($panel['rows'],null,'issue_sha256');
        // All compared rules use the same mature ridge/mean forecast windows.
        // Retain missing outcomes and separate OLS availability in diagnostics.
        $common=array_values(array_filter($family['records'],fn($r)=>$this->finite($r['predictions']['MEAN'])!==null&&$this->finite($r['predictions']['TECH_RIDGE'])!==null));
        $threshold=100*((1+$costs['buy_bps']/10000)/(1-$costs['sell_bps']/10000)-1);
        $methods=$this->pinnedPolicyMetrics($common,$by,$costs);
        $adaptive=$this->pinnedAdaptiveReplay($common,$by,$costs);
        // An explicitly incomplete-case diagnostic is not a continuous
        // portfolio trajectory. All policies exclude the SAME unknown
        // outcome windows, without retraining or changing any decisions.
        $resolved=array_values(array_filter($common,fn($r)=>$r['actual']!==null));
        $years=[];
        foreach($common as $r)$years[substr($r['date'],0,4)][]=$r;
        $annual=[];
        foreach($years as $year=>$sample){
            $known=array_values(array_filter($sample,fn($r)=>$r['actual']!==null));
            $annual[]=['anchor_year'=>(string)$year,'forecast_windows'=>count($sample),'resolved_windows'=>count($known),
                'strict_methods'=>$this->pinnedPolicyMetrics($sample,$by,$costs),
                'resolved_only_methods'=>$this->pinnedPolicyMetrics($known,$by,$costs)];
        }
        $gaps=[];$zeroVolume=[];
        foreach($rows as $i=>$r){
            if($r['volume']<=0)$zeroVolume[]=$r['date'];
            if($i===0)continue;
            $previous=$rows[$i-1]['date'];
            $days=(new \DateTimeImmutable($previous))->diff(new \DateTimeImmutable($r['date']))->days;
            if($days>7)$gaps[]=['previous_observation'=>$previous,'next_observation'=>$r['date'],'elapsed_calendar_days'=>$days,
                'status'=>$this->pinnedGapAllowed($previous,$r['date'],$closures['days'])?'EXPLAINED_BY_REVIEWED_CLOSURE':'UNEXPLAINED_LONG_GAP_NOT_VERIFIED_MISSING_SESSIONS'];
        }
        $unknownWindows=[];
        foreach($common as $r)if($r['actual']===null){
            $w=$by[$r['issue_sha256']];
            $unknownWindows[]=['anchor'=>$w['date'],'entry'=>$w['entry'],'end'=>$w['end'],
                'issue_sha256'=>$r['issue_sha256'],'status'=>'UNRESOLVED_OUTCOME_WINDOW'];
        }
        $horizons=$reconcileNonTrading?$this->pinnedHorizonDiagnostics($rows,$closures['days'],$costs):null;
        $fixed=$this->pinnedUntrainedRules($panel,$rows,5,$costs);
        $depth=$reconcileNonTrading?app(HistoricalDepthPlanner::class)->plan($archive['identity'],$archive['source_price_basis'],
            $rows[0]['date']??null,$rows?$rows[array_key_last($rows)]['date']:null,
            array_merge([$fixed],array_column($horizons['horizons'],'fixed_rule_research'))):null;
        return ['status'=>$common?'EXPLORATORY_MATCHED_REPLAY':'INSUFFICIENT_MATCHED_SAMPLE','identity'=>$archive['identity'],
            'currency'=>$archive['currency'],'price_basis'=>$archive['source_price_basis'],'source_sha256'=>$archive['source_sha256'],
            'source_blob'=>$archive['source_blob'],'source_commit'=>$archive['source_commit'],'observations'=>count($rows),
            'raw_observations'=>$rawCount,'replay_variant'=>!$reconcileNonTrading?'PRIOR_LONG_GAP_ONLY':($nonTrading['available_at_cutoff']?'REVIEWED_NONTRADING_ZERO_EXCLUSION_V2':'PRIOR_LONG_GAP_ONLY_REVIEW_DEFERRED'),
            'prior_methodology_baseline'=>$baseline,
            'from'=>$from,'to'=>$to,'cost_assumptions'=>$costs,'break_even_pct'=>$threshold,
            'candidate_windows'=>$panel['candidate_windows'],'skipped_feature_windows'=>$panel['skipped_feature_windows'],
            'unresolved_outcome_windows'=>$panel['unresolved_outcome_windows'],'minimum_training'=>self::MIN_TRAIN,
            'matched_forecast_windows'=>count($common),'matched_matured_windows'=>count(array_filter($common,fn($r)=>$r['actual']!==null)),
            'forecast_metrics'=>$family['metrics'],'methods'=>$methods,
            'adaptive_diagnostics'=>$adaptive,
            'buy_and_hold_reference'=>$this->pinnedBuyAndHoldReference($rows,$common,$by,$costs),
            'horizon_diagnostics'=>$horizons,
            'fixed_rule_research'=>$fixed,'historical_depth_plan'=>$depth,
            'resolved_only_diagnostics'=>['scope'=>'COMMON_OBSERVED_OUTCOMES_ONLY_NOT_CONTINUOUS_PERFORMANCE',
                'excluded_unknown_outcomes'=>count($common)-count($resolved),
                'methods'=>$this->pinnedPolicyMetrics($resolved,$by,$costs)],
            'annual_diagnostics'=>['scope'=>'ANCHOR_YEAR_PARTITION_OF_FIXED_FORECASTS_NO_REFIT_NO_SELECTION','years'=>$annual],
            'coverage_diagnostics'=>['long_gaps'=>$gaps,'zero_volume_dates'=>$zeroVolume,'unresolved_forecast_windows'=>$unknownWindows,
                'closure_evidence'=>array_diff_key($closures,['days'=>true]),
                'nontrading_zero_evidence'=>array_replace(array_diff_key($nonTrading,['rows'=>true]),
                    ['excluded'=>$reconcileNonTrading?$nonTrading['excluded']:[]]),
                'calendar_verified'=>false,'gaps_confirmed_missing_sessions'=>false],
            'target'=>'NEXT_OBSERVED_CLOSE_TO_FIFTH_OBSERVED_CLOSE_PRICE_PROXY',
            'scope'=>'INDEPENDENT_LOCAL_CURRENCY_NO_FX_NO_ADDED_DIVIDENDS_NO_MODEL_SELECTION',
            'original_vintage_verified'=>false,'historical_identity_verified'=>false,'calendar_verified'=>false,
            'execution_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Fixed alternative horizons, independent panels and training.
     * Do not rank horizons by terminal wealth: their eligible dates, cash
     * exposure, effective costs and training sample sizes differ. */
    private function pinnedHorizonDiagnostics(array $rows,array $closedDays,array $costs):array{
        $out=[];
        foreach([10,20,60] as $horizon){
            $panel=$this->historicalSecRows($rows,[],$closedDays,$horizon);
            $family=$this->replayFamily($panel['rows'],[],self::HISTORICAL_TECH);
            $by=array_column($panel['rows'],null,'issue_sha256');
            $common=array_values(array_filter($family['records'],fn($r)=>$this->finite($r['predictions']['MEAN'])!==null&&$this->finite($r['predictions']['TECH_RIDGE'])!==null));
            $resolved=array_values(array_filter($common,fn($r)=>$r['actual']!==null));
            $status=count($resolved)>=self::MIN_TRAIN?'EXPLORATORY_MATCHED_REPLAY':'INSUFFICIENT_MATCHED_EVALUATION_SAMPLE';
            $a=$this->pinnedAdaptiveReplay($common,$by,$costs);
            $out[]=['horizon_observations'=>$horizon,'status'=>$status,
                'target'=>'NEXT_OBSERVED_CLOSE_TO_HORIZON_OBSERVED_CLOSE_PRICE_PROXY',
                'candidate_windows'=>$panel['candidate_windows'],'skipped_feature_windows'=>$panel['skipped_feature_windows'],
                'unresolved_outcome_windows'=>$panel['unresolved_outcome_windows'],
                'minimum_training'=>self::MIN_TRAIN,'minimum_matched_evaluation'=>self::MIN_TRAIN,
                'forecast_windows'=>count($common),'matured_windows'=>count($resolved),
                'first_anchor'=>$common[0]['date']??null,'last_anchor'=>$common?$common[array_key_last($common)]['date']:null,
                'forecast_metrics'=>$family['metrics'],
                'fixed_rule_research'=>$this->pinnedUntrainedRules($panel,$rows,$horizon,$costs),
                'strict_methods'=>$this->pinnedPolicyMetrics($common,$by,$costs),
                'resolved_only_methods'=>$this->pinnedPolicyMetrics($resolved,$by,$costs),
                'adaptive_diagnostics'=>['ready_windows'=>$a['selection_ready_windows'],'warmup_windows'=>$a['warmup_windows'],
                    'held_training_unknown_windows'=>$a['held_training_unknown_windows'],
                    'status'=>$a['strict']['adaptive']['resolved_windows']>=self::MIN_TRAIN?'EXPLORATORY_MATCHED_REPLAY':'INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',
                    'selection_sha256'=>$a['selection_sha256'],'strict'=>$a['strict'],'resolved_only'=>$a['resolved_only'],
                    'risk_adjusted_challenger'=>$a['risk_adjusted_challenger']],
                'buy_and_hold_reference'=>$this->pinnedBuyAndHoldReference($rows,$common,$by,$costs),
                'predictive_admitted'=>false,'trading_authorized'=>false];
        }
        return ['contract'=>'II_PINNED_FIXED_HORIZONS_V1','scope'=>'SEPARATE_NONOVERLAPPING_PANELS_POST_HOC_EXPLORATION_NO_HORIZON_SELECTION',
            'baseline_horizon_observations'=>5,'cost_assumptions'=>$costs,'horizons'=>$out,'calendar_verified'=>false,
            'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Independent deterministic rules need no fitted forecast. Evaluate
     * every valid feature window, not just the post-training model sample.
     * Do not reinterpret these records as model forecasts or evidence of
     * predictive admission. Preserve strict nulls and common observed sample. */
    private function pinnedUntrainedRules(array $panel,array $prices,int $horizon,array $costs):array{
        $by=array_column($panel['rows'],null,'issue_sha256');
        $records=array_map(fn($r)=>['date'=>$r['date'],'issue_sha256'=>$r['issue_sha256'],'actual'=>$r['y'],'predictions'=>[]],$panel['rows']);
        $resolved=array_values(array_filter($records,fn($r)=>$r['actual']!==null));
        $names=['CASH','ALWAYS','MOMENTUM','CONTRARIAN'];
        $scenarios=['ZERO_COST_DIAGNOSTIC'=>['buy_bps'=>0.0,'sell_bps'=>0.0],'CONFIGURED'=>$costs];
        if($costs['buy_bps']<=975&&$costs['sell_bps']<=975)
            $scenarios['STRESS_PLUS_25_BPS_EACH']=['buy_bps'=>$costs['buy_bps']+25.0,'sell_bps'=>$costs['sell_bps']+25.0];
        $out=[];
        foreach($scenarios as $name=>$scenario)$out[$name]=['cost_assumptions'=>$scenario,
            'strict_methods'=>$this->pinnedPolicyMetrics($records,$by,$scenario,$names),
            'resolved_only_methods'=>$this->pinnedPolicyMetrics($resolved,$by,$scenario,$names),
            'buy_and_hold_reference'=>$this->pinnedBuyAndHoldReference($prices,$records,$by,$scenario)];
        // Adjacent nonoverlapping anchors share the previous end date;
        // strict prior maturity means one extra candidate before prediction.
        // These are optimistic observation lower bounds, not acquisition
        // promises. Invalid features/outcomes increase the requirement.
        $min=self::MIN_TRAIN;
        $forecastWindows=2*$min+1;
        $adaptiveWindows=3*$min+2;
        $n=count($prices);
        return ['contract'=>'II_PINNED_UNTRAINED_RULES_V1',
            'scope'=>'DETERMINISTIC_RULES_NO_MODEL_TRAINING_DIFFERENT_SAMPLE_FROM_FORECASTS',
            'status'=>count($resolved)>=$min?'EXPLORATORY_MATCHED_RULE_SAMPLE':'INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',
            'horizon_observations'=>$horizon,'eligible_windows'=>count($records),'matured_windows'=>count($resolved),
            'unknown_outcome_windows'=>count($records)-count($resolved),'minimum_matched_evaluation'=>$min,
            'first_anchor'=>$records[0]['date']??null,'last_anchor'=>$records?$records[array_key_last($records)]['date']:null,
            'cost_scenarios'=>$out,'stress_omitted_at_cost_limit'=>!isset($scenarios['STRESS_PLUS_25_BPS_EACH']),
            'sample_capacity'=>['available_observations'=>$n,'candidate_windows'=>$panel['candidate_windows'],
                'minimum_candidate_windows_for_fitted_evaluation'=>$forecastWindows,
                'minimum_candidate_windows_for_adaptive_evaluation'=>$adaptiveWindows,
                'optimistic_min_observations_fitted'=>21+$horizon*$forecastWindows,
                'optimistic_min_observations_adaptive'=>21+$horizon*$adaptiveWindows,
                'optimistic_additional_observations_fitted'=>max(0,21+$horizon*$forecastWindows-$n),
                'optimistic_additional_observations_adaptive'=>max(0,21+$horizon*$adaptiveWindows-$n),
                'assumption'=>'ALL_FEATURES_AND_OUTCOMES_VALID_STRICT_PRIOR_MATURITY_NO_OVERLAP'],
            'calendar_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Separate continuous holding proxy, not a matched repeated-trade
     * comparator. Entry is the first forecast-ready window's next close;
     * exit is the last forecast-ready window's planned close. No execution
     * or action/FX verification, and no dividend additions to adjusted data. */
    private function pinnedBuyAndHoldReference(array $rows,array $common,array $by,array $costs):array{
        $base=['scope'=>'CONTINUOUS_CLOSE_TO_CLOSE_PROXY_DIFFERENT_EXPOSURE_NOT_MATCHED_TRADES',
            'status'=>'INSUFFICIENT_FORECAST_WINDOWS','entry_date'=>null,'exit_date'=>null,
            'entry_close'=>null,'exit_close'=>null,'net_price_proxy_pct'=>null,'observed_close_drawdown_pct'=>null,
            'zero_volume_observations'=>null,'calendar_verified'=>false,'execution_verified'=>false,
            'total_return_verified'=>false,'dividends_added'=>false];
        if(!$common)return $base;
        $first=$by[$common[0]['issue_sha256']]['entry'];$last=$by[$common[array_key_last($common)]['issue_sha256']]['end'];
        $sample=array_values(array_filter($rows,fn($v)=>$v['date']>=$first&&$v['date']<=$last));
        if(!$sample||$sample[0]['date']!==$first||$sample[array_key_last($sample)]['date']!==$last||
            $sample[0]['volume']<=0||$sample[array_key_last($sample)]['volume']<=0||
            $sample[0]['close']<=0||$sample[array_key_last($sample)]['close']<=0)
            return array_replace($base,['status'=>'HOLD_INVALID_ENDPOINT','entry_date'=>$first,'exit_date'=>$last]);
        $entry=$sample[0]['close'];$exit=$sample[array_key_last($sample)]['close'];$peak=$entry;$dd=0.0;$zero=0;
        foreach($sample as $v){
            if($v['close']<=0)throw new \RuntimeException('II_PINNED_HOLD_PRICE');
            if($v['volume']<=0){$zero++;continue;}
            $peak=max($peak,$v['close']);$dd=max($dd,100*(1-$v['close']/$peak));
        }
        return array_replace($base,['status'=>'ENDPOINT_PRICE_PROXY_ONLY','entry_date'=>$first,'exit_date'=>$last,
            'entry_close'=>$entry,'exit_close'=>$exit,'entry_source_sha256'=>$sample[0]['source_sha256'],
            'exit_source_sha256'=>$sample[array_key_last($sample)]['source_sha256'],
            'net_price_proxy_pct'=>100*($exit*(1-$costs['sell_bps']/10000)/($entry*(1+$costs['buy_bps']/10000))-1),
            'observed_close_drawdown_pct'=>$dd,'zero_volume_observations'=>$zero,'observed_rows'=>count($sample)]);
    }

    /** Fixed prequential policy selector. Each choice uses only the previous
     * 40 matured forecast windows, with no tuning on this retrospective sample.
     * Select by net log wealth; cash wins ties and nonpositive scores.
     * Unknown prior outcomes cannot be silently skipped to complete training:
     * they block selection until outside the trailing 40 elapsed windows. */
    private function pinnedAdaptiveReplay(array $common,array $by,array $costs):array{
        $lookback=40;
        $names=['CASH','ALWAYS','MOMENTUM','CONTRARIAN','MEAN','TECH_RIDGE'];
        $threshold=100*((1+$costs['buy_bps']/10000)/(1-$costs['sell_bps']/10000)-1);
        $take=static function(string $name,array $r,array $x)use($threshold):bool{
            return match($name){
                'CASH'=>false,'ALWAYS'=>true,'MOMENTUM'=>$x['momentum_20']>0,
                'CONTRARIAN'=>$x['momentum_20']<0,
                'MEAN','TECH_RIDGE'=>$r['predictions'][$name]>$threshold
            };
        };
        $decisions=[];$counts=array_fill_keys($names,0);$warmup=0;$held=0;$ready=[];
        $riskDecisions=[];$riskCounts=array_fill_keys($names,0);$riskReady=[];
        $chronology=[];
        foreach($common as $r){
            $w=$by[$r['issue_sha256']];
            if($chronology&&$r['date']<=end($chronology)['date'])throw new \RuntimeException('II_PINNED_ADAPTIVE_CHRONOLOGY');
            // Use the planned end even for unknown outcomes; never take the
            // current actual or its future maturity into policy selection.
            $elapsed=array_slice(array_values(array_filter($chronology,fn($v)=>$by[$v['issue_sha256']]['end']<$r['date'])),-$lookback);
            $chronology[]=$r;
            if(count($elapsed)<$lookback){$warmup++;continue;}
            if(count(array_filter($elapsed,fn($v)=>$this->finite($v['actual'])===null||
                !is_string($by[$v['issue_sha256']]['mature_at']??null)||
                $by[$v['issue_sha256']]['mature_at']>=$r['date'].' 00:00:00'))){$held++;continue;}
            $scores=array_fill_keys($names,0.0);$peaks=$scores;$drawdowns=$scores;
            foreach($elapsed as $v){
                $net=(1+$v['actual']/100)*(1-$costs['sell_bps']/10000)/(1+$costs['buy_bps']/10000);
                if($net<=0||!is_finite($net))throw new \RuntimeException('II_PINNED_ADAPTIVE_RETURN');
                foreach($names as $name){
                    if($take($name,$v,$by[$v['issue_sha256']]['x']))$scores[$name]+=log($net);
                    $peaks[$name]=max($peaks[$name],$scores[$name]);
                    $drawdowns[$name]=max($drawdowns[$name],$peaks[$name]-$scores[$name]);
                }
            }
            $selected='CASH';
            foreach($names as $name)if($scores[$name]>$scores[$selected]+1e-12)$selected=$name;
            $active=$take($selected,$r,$w['x']);
            $counts[$selected]++;
            $decision=['date'=>$r['date'],'issue_sha256'=>$r['issue_sha256'],'selected_policy'=>$selected,'take'=>$active,
                'training_count'=>count($elapsed),'training_last_mature_at'=>max(array_map(fn($v)=>$by[$v['issue_sha256']]['mature_at'],$elapsed)),
                'training_log_wealth'=>$scores];
            $decisions[]=$decision;
            $ready[]=$r+['adaptive_take'=>$active];
            // Separate fixed challenger: penalize maximum log-wealth
            // drawdown with unit weight; no fit or change to the V1 choice.
            $riskScores=[];$riskSelected='CASH';
            foreach($names as $name)$riskScores[$name]=$scores[$name]-$drawdowns[$name];
            foreach($names as $name)if($riskScores[$name]>$riskScores[$riskSelected]+1e-12)$riskSelected=$name;
            $riskActive=$take($riskSelected,$r,$w['x']);$riskCounts[$riskSelected]++;
            $riskDecisions[]=array_replace($decision,['selected_policy'=>$riskSelected,'take'=>$riskActive,
                'training_max_log_drawdown'=>$drawdowns,'training_risk_scores'=>$riskScores]);
            $riskReady[]=$r+['adaptive_take'=>$riskActive];
        }
        $metrics=function(array $sample) use ($costs):array {
            $eq=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$unknown=0;$resolved=0;
            foreach($sample as $r){
                if($r['actual']===null){$unknown+=(int)$r['adaptive_take'];continue;}
                $resolved++;
                if($r['adaptive_take']){
                    $net=(1+$r['actual']/100)*(1-$costs['sell_bps']/10000)/(1+$costs['buy_bps']/10000);
                    $eq*=$net;$trades++;$wins+=(int)($net>1);
                }
                $peak=max($peak,$eq);$dd=max($dd,100*(1-$eq/$peak));
            }
            return ['resolved_windows'=>$resolved,'trades'=>$trades,'wins'=>$wins,'unresolved_active'=>$unknown,
                'compounded_price_proxy_net_pct'=>$resolved&&!$unknown?100*($eq-1):null,
                'window_close_drawdown_pct'=>$resolved&&!$unknown?$dd:null];
        };
        $resolved=array_values(array_filter($ready,fn($v)=>$v['actual']!==null));
        $riskResolved=array_values(array_filter($riskReady,fn($v)=>$v['actual']!==null));
        return ['contract'=>'II_PINNED_ADAPTIVE_POLICY_V1','lookback_elapsed_windows'=>$lookback,
            'scope'=>'FIXED_PREQUENTIAL_SELECTOR_RECONSTRUCTED_HISTORY_NOT_PROSPECTIVE_VALIDATION',
            'warmup_windows'=>$warmup,'held_training_unknown_windows'=>$held,'selection_counts'=>$counts,'selection_ready_windows'=>count($ready),
            'selection_sha256'=>hash('sha256',json_encode($decisions,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)),
            'strict'=>['adaptive'=>$metrics($ready),'fixed_comparators'=>$this->pinnedPolicyMetrics($ready,$by,$costs)],
            'resolved_only'=>['adaptive'=>$metrics($resolved),'fixed_comparators'=>$this->pinnedPolicyMetrics($resolved,$by,$costs)],
            'decision_examples'=>array_slice($decisions,-5),
            'risk_adjusted_challenger'=>['contract'=>'II_PINNED_ADAPTIVE_LOG_DRAWDOWN_V1',
                'score'=>'TRAINING_NET_LOG_WEALTH_MINUS_MAX_LOG_DRAWDOWN','drawdown_penalty_weight'=>1.0,
                'scope'=>'SAME_READY_WINDOWS_FIXED_PARAMETER_POST_HOC_CHALLENGER_NOT_UNTOUCHED_TEST',
                'selection_counts'=>$riskCounts,'selection_ready_windows'=>count($riskReady),
                'selection_sha256'=>hash('sha256',json_encode($riskDecisions,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION)),
                'strict'=>$metrics($riskReady),'resolved_only'=>$metrics($riskResolved),
                'decision_examples'=>array_slice($riskDecisions,-5),'predictive_admitted'=>false,'trading_authorized'=>false],
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    /** Shared policy evaluation, retaining strict unknown-outcome guards. */
    private function pinnedPolicyMetrics(array $common,array $by,array $costs,array $names=['CASH','ALWAYS','MOMENTUM','CONTRARIAN','MEAN','TECH_RIDGE']):array{
        $threshold=100*((1+$costs['buy_bps']/10000)/(1-$costs['sell_bps']/10000)-1);
        $methods=[];
        foreach($names as $name){
            $eq=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$missing=0;$resolved=0;
            foreach($common as $r){
                $trend=$by[$r['issue_sha256']]['x']['momentum_20'];
                $take=match($name){
                    'CASH'=>false,'ALWAYS'=>true,'MOMENTUM'=>$trend>0,'CONTRARIAN'=>$trend<0,
                    'MEAN','TECH_RIDGE'=>$r['predictions'][$name]>$threshold
                };
                if($r['actual']===null){$missing+=(int)$take;continue;}
                $resolved++;
                if($take){
                    $net=(1+$r['actual']/100)*(1-$costs['sell_bps']/10000)/(1+$costs['buy_bps']/10000)-1;
                    $eq*=1+$net;$trades++;$wins+=(int)($net>0);
                }
                $peak=max($peak,$eq);$dd=max($dd,100*(1-$eq/$peak));
            }
            $methods[$name]=['resolved_windows'=>$resolved,'trades'=>$trades,'wins'=>$wins,'unresolved_active'=>$missing,
                'compounded_price_proxy_net_pct'=>$resolved&&!$missing?100*($eq-1):null,
                'window_close_drawdown_pct'=>$resolved&&!$missing?$dd:null];
        }
        return $methods;
    }

    /** Evaluate post-decision price and conditional reported cash for both
     * instruments using the immutable paired ledger. No labels are rewritten. */
    public function prospectiveProfit(int $owner,int $protocol,string $asOf,array $costs):array{
        $this->owner($owner);
        if(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())throw new \InvalidArgumentException('II_DIVIDEND_OUTCOME_CUTOFF');
        foreach(['buy_bps','sell_bps','dividend_tax_pct'] as $k){
            $v=$costs[$k]??null;
            if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>($k==='dividend_tax_pct'?100:1000))throw new \InvalidArgumentException('II_DIVIDEND_STUDY_COSTS');
            $costs[$k]=(float)$v;
        }
        $costs=array_intersect_key($costs,array_flip(['buy_bps','sell_bps','dividend_tax_pct']));
        $r=app(ShadowOutcomeLedger::class)->report($owner,$protocol);
        $issues=array_column($r['issues'],null,'decision_cutoff');$out=[];$lastEnd=null;$skipped=0;
        foreach($issues as $day=>$i){
            if(!isset($i['research_contexts'])||$i['recorded_at']>=$asOf.' 00:00:00')continue;
            if($lastEnd!==null&&$day<=$lastEnd){$skipped++;continue;}
            $lastEnd=$i['planned_outcome_date'];
            $out[$day]=['decision_cutoff'=>$day,'issue_sha256'=>$i['event_sha256'],'planned_outcome_date'=>$lastEnd,'status'=>'PENDING_OUTCOME_AT_CUTOFF',
                'target'=>null,'proxy'=>null,'matched_price_net_excess_pp'=>null,'matched_conditional_cash_net_excess_pp'=>null];
        }
        $study=app(DividendCaptureStudy::class);
        foreach($r['outcomes'] as $o){
            $day=$o['decision_cutoff'];
            if(!isset($out[$day])||!isset($o['benchmark_label_id'])||$o['recorded_at']>=$asOf.' 00:00:00')continue;
            $a=$study->outcomeWindow($owner,$o['label_id'],$asOf,$costs);
            $b=$study->outcomeWindow($owner,$o['benchmark_label_id'],$asOf,$costs);
            $v=array_replace($out[$day],['status'=>'EXECUTION_SCENARIOS','target'=>$a,'proxy'=>$b,'outcome_sha256'=>$o['event_sha256']]);
            if($a['entry']&&$b['entry']&&$a['entry']['date']===$b['entry']['date']&&$a['exit']['date']===$b['exit']['date']&&$a['currency']===$b['currency']&&$a['price_basis']===$b['price_basis']){
                if($a['price_only_net_pct']!==null&&$b['price_only_net_pct']!==null)$v['matched_price_net_excess_pp']=$a['price_only_net_pct']-$b['price_only_net_pct'];
                if($a['conditional_net_pct']!==null&&$b['conditional_net_pct']!==null)$v['matched_conditional_cash_net_excess_pp']=$a['conditional_net_pct']-$b['conditional_net_pct'];
            }
            $out[$day]=$v;
        }
        $rows=array_values($out);$summary=[];
        foreach(['matched_price_net_excess_pp','matched_conditional_cash_net_excess_pp'] as $key){
            $v=array_values(array_filter(array_column($rows,$key),fn($x)=>$x!==null));
            $summary[$key]=['count'=>count($v),'mean'=>$v?array_sum($v)/count($v):null,'positive'=>count(array_filter($v,fn($x)=>$x>0))];
        }
        $report=['contract'=>'II_PROSPECTIVE_PROFIT_SCENARIOS_V1','protocol_id'=>$protocol,'ledger_sha256'=>$r['report_sha256'],'as_of'=>$asOf,
            'cost_assumptions'=>$costs,'status'=>'RESEARCH_ONLY','nonoverlapping_windows'=>count($rows),'overlapping_windows_skipped'=>$skipped,
            'rows'=>$rows,'summary'=>$summary,'actual_strategy_return_verified'=>false,'total_return_verified'=>false,
            'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN','requests'=>0];
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }

    /** Validate exact matured label linkage, but do not compute predictive IC
     * from data that have not passed scientific and rights admission. */
    public function evaluationReadiness(int $owner,array $ids,array $labels):array{
        $snapshots=$this->snapshots($owner,$ids);
        if(count($labels)>500||count(array_unique($labels))!==count($labels))throw new \InvalidArgumentException('II_FACTOR_LABEL_IDS');
        $byId=array_column(array_values($snapshots),null,'id');$linked=[];$outcome=null;
        foreach($labels as $id){
            if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_LABEL_IDS');
            $l=app(PointInTimeFeatureStore::class)->readLabel($owner,$id);$sid=$l['snapshot_id'];
            if(!isset($byId[$sid])||isset($linked[$sid])||($outcome!==null&&$outcome!==$l['outcome_date']))throw new \InvalidArgumentException('II_FACTOR_LABEL_SCOPE');
            $outcome=$l['outcome_date'];$linked[$sid]=$id;
        }
        return ['status'=>'HOLD_SCIENTIFIC_ADMISSION','snapshots'=>count($snapshots),'matched_labels'=>count($linked),'outcome_date'=>$outcome,'ic'=>null,'reason'=>'NO_ADMITTED_TOTAL_RETURN_LABELS_OR_FEATURES','model_training_admitted'=>false,'requests'=>0];
    }
}
