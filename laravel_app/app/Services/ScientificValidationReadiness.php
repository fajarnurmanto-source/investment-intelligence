<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Shared GAP10-12 preflight: real stored lineage and timing, not a new model.
 * No fitting, market recommendations, holdout claims or external requests. */
final class ScientificValidationReadiness
{
    public const CONTRACT = 'II_VALIDATION_READINESS_V1';
    private const LIMIT = 500;
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_VALIDATION_OWNER');
        }
    }
    private function seal(array $report): array
    {
        return $report + ['report_sha256' => hash('sha256', json_encode($report, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION))];
    }
    public function inspect(int $owner,?array $selectedIds=null): array
    {
        $this->owner($owner);
        if($selectedIds!==null){
            if(!array_is_list($selectedIds)||!$selectedIds||count($selectedIds)>self::LIMIT||count(array_unique($selectedIds))!==count($selectedIds))throw new \InvalidArgumentException('II_VALIDATION_SELECTION');
            foreach($selectedIds as $id)if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_VALIDATION_SELECTION');
            sort($selectedIds,SORT_NUMERIC);
        }
        return DB::transaction(function () use ($owner,$selectedIds) {
            $store = app(PointInTimeFeatureStore::class);
            $inventory = $store->inventory($owner);
            $report = ['contract'=>self::CONTRACT,'inventory'=>$inventory,'status'=>'HOLD_REAL_DATA_ADMISSION',
                'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,
                'trading_authorized'=>false,'requests'=>0,'holdout_frozen'=>false,'outcome_monitoring'=>'HOLD_NO_ADMITTED_PREDICTION_LEDGER',
                'execution_cost_status'=>'HOLD_NO_VERIFIED_COST_LIQUIDITY_OR_EXECUTION_EVIDENCE'];
            $snapshotQuery=DB::table('ii_pit_feature_snapshots')->where('user_id',$owner);
            $labelQuery=DB::table('ii_pit_outcome_labels')->where('user_id',$owner);
            if($selectedIds!==null){
                $snapshotQuery->whereIn('id',$selectedIds);$labelQuery->whereIn('snapshot_id',$selectedIds);
                if((clone $snapshotQuery)->count()!==count($selectedIds))throw new \InvalidArgumentException('II_VALIDATION_SELECTION_SCOPE');
            }
            $report['selection_scope']=$selectedIds===null?'ALL_LOCAL_BOUNDED':'EXPLICIT_NONREPRESENTATIVE_COHORT';
            $report['selected_snapshot_ids']=$selectedIds;
            $report['selected_snapshot_count']=(clone $snapshotQuery)->count();
            $report['selected_label_count']=(clone $labelQuery)->count();
            if ($report['selected_snapshot_count'] > self::LIMIT || $report['selected_label_count'] > self::LIMIT) {
                return $this->seal($report + ['blockers'=>['COHORT_EXCEEDS_BOUNDED_AUDIT_REQUIRES_EXPLICIT_SELECTION'],'cohort'=>null,'folds'=>[]]);
            }
            $snapshots = []; $labels = []; $scope = []; $groups = [];
            $blocked = ['PIT_VINTAGES_AND_IDENTITY_NOT_ADMITTED','TOTAL_RETURN_AND_CORPORATE_ACTIONS_UNVERIFIED',
                'MODEL_DATA_RIGHTS_UNVERIFIED','SURVIVORSHIP_AND_BENCHMARK_UNVERIFIED','MULTIPLE_TEST_CORRECTION_NOT_PERFORMED',
                'FINAL_HOLDOUT_NOT_PREREGISTERED'];
            foreach ($snapshotQuery->orderBy('id')->pluck('id') as $id) {
                $p = $store->read($owner,(int)$id);
                $snapshots[$p['id']] = $p;
                $scope[$p['identity'].'|'.$p['decision_cutoff']][] = $p['id'];
            }
            foreach ($labelQuery->orderBy('id')->get(['id','created_at']) as $record) {
                $l = $store->readLabel($owner,(int)$record->id);
                $l['created_at'] = $record->created_at;
                $labels[$l['snapshot_id']][] = $l;
            }
            $exclusions = ['missing_anchor'=>0,'ambiguous_snapshot'=>0,'missing_label'=>0,'ambiguous_label'=>0,'timing_or_basis'=>0];
            foreach ($snapshots as $p) {
                $key=$p['identity'].'|'.$p['decision_cutoff'];
                if (count($scope[$key])!==1 || ($selectedIds!==null && DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'identity'=>$p['identity'],'decision_cutoff'=>$p['decision_cutoff']])->count()!==1)) { $exclusions['ambiguous_snapshot']++; continue; }
                $m=$p['market']['evidence']??null; $a=$p['market']['anchor']??null;
                if (!$m || !$a || $a['date']!==$p['to']) { $exclusions['missing_anchor']++; continue; }
                $ls=$labels[$p['id']]??[];
                if (!$ls) { $exclusions['missing_label']++; continue; }
                if (count($ls)!==1) { $exclusions['ambiguous_label']++; continue; }
                $l=$ls[0]; $d=$p['decision_cutoff'];
                if ($l['identity']!==$p['identity'] || $l['decision_cutoff']!==$d || $l['source']!==$p['selected_source']
                    || $l['label_type']!=='RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN' || $l['outcome_date']<$d
                    || $l['observation_cutoff']<=$l['outcome_date'] || $l['observation_cutoff']>now('UTC')->toDateString()
                    || !is_string($l['created_at']) || !preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$l['created_at'])
                    || $l['created_at']<$l['observation_cutoff'].' 00:00:00' || $l['created_at']>now('UTC')->format('Y-m-d H:i:s')) {
                    $exclusions['timing_or_basis']++; continue;
                }
                // Group by source, market, currency, basis and calendar horizon.
                // Calendar days are NOT an assertion of exact trading sessions.
                $days=(new \DateTimeImmutable($d))->diff(new \DateTimeImmutable($l['outcome_date']))->days;
                $g=implode('|',[$p['identity'],$p['selected_source'],$m['currency'],$m['price_basis'],$days]);
                $groups[$g][$d]=['snapshot_id'=>$p['id'],'snapshot_sha256'=>$p['snapshot_sha256'],
                    'label_id'=>$l['id'],'label_sha256'=>$l['label_sha256'],'outcome_date'=>$l['outcome_date'],
                    'observation_cutoff'=>$l['observation_cutoff'],'label_created_at'=>(string)$l['created_at']];
            }
            ksort($groups,SORT_STRING); $cohorts=[]; $folds=[];
            foreach ($groups as $g=>$dates) {
                ksort($dates,SORT_STRING); $keys=array_keys($dates); $n=count($keys);
                $cohorts[]=['scope'=>$g,'distinct_decision_dates'=>$n,'first'=>$keys[0],'last'=>$keys[$n-1],
                    'metadata_sha256'=>hash('sha256',json_encode($dates,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES))];
                if ($n<5) continue;
                // Four expanding chronological candidates; last date reserved as
                // a candidate only, NEVER described as an untouched holdout.
                foreach (array_slice($keys,-4) as $i=>$test) {
                    $train=[]; $purged=0;
                    foreach ($dates as $d=>$row) {
                        if ($d >= $test) break;
                        if ($row['outcome_date'] >= $test || $row['observation_cutoff'] >= $test
                            || $row['label_created_at'] >= $test.' 00:00:00') { $purged++; continue; }
                        $train[]=$row['snapshot_id'];
                    }
                    $folds[]=['scope'=>$g,'kind'=>$i===3?'FINAL_CANDIDATE_NOT_FROZEN':'WALK_FORWARD_CANDIDATE',
                        'test_cutoff'=>$test,'test_snapshot_id'=>$dates[$test]['snapshot_id'],'train_snapshot_ids'=>$train,
                        'purged'=>$purged,'status'=>count($train)>=30?'TIMING_CANDIDATE_ONLY':'INSUFFICIENT_TRAIN_SAMPLE'];
                }
            }
            if (!$cohorts) $blocked[]='NO_UNAMBIGUOUS_MATURED_COHORT';
            if (!$folds) $blocked[]='INSUFFICIENT_DISTINCT_DECISION_DATES';
            return $this->seal($report+['blockers'=>$blocked,'exclusions'=>$exclusions,'cohort'=>$cohorts,'folds'=>$folds]);
        });
    }
    /** Reuse the existing competition output for diagnostic decision and monitoring
     * summaries. These are fictional results, not an admitted portfolio or ledger. */
    public function synthetic(string $scenario): array
    {
        $r=app(PredictiveModelCompetition::class)->runSynthetic($scenario);
        $rows=[];
        foreach ($r['folds'] as $fold) {
            $t=$fold['test']; $b=$fold['baseline_test'];
            $rows[]=['kind'=>$fold['kind'],'test_start'=>$fold['test_start'],'observations'=>$t['observations'],
                'model'=>$fold['selection']['selected'],'baseline'=>$fold['selection']['baseline'],
                'mae'=>$t['mae'],'baseline_mae'=>$b['mae'],'mae_skill'=>$fold['test_mae_skill'],
                'brier'=>$t['brier'],'interval_coverage'=>$t['interval_coverage'],
                'active'=>$t['simulated_active_count'],'cost_stress_sum_pp'=>$t['cost_stress_sum_pp'],
                'frozen_before_test_sha256'=>$fold['frozen_before_test_sha256']];
        }
        return $this->seal(['contract'=>self::CONTRACT,'status'=>'SYNTHETIC_DIAGNOSTICS_ONLY','scenario'=>$scenario,
            'competition_report_sha256'=>$r['report_sha256'],'folds'=>$rows,'decision'=>'ABSTAIN',
            'monitoring_status'=>'RETROSPECTIVE_SYNTHETIC_NOT_LIVE','multiple_testing_status'=>'SYNTHETIC_FIXED_FAMILY_HOLM_ONLY',
            'scientific_diagnostics'=>$r['scientific_diagnostics'],
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0]);
    }
}
