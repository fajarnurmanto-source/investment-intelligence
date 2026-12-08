<?php
namespace App\Services;

/** Descriptive pair capacity only. Preserve the original two calendars.
 * An intersection must not silently compress one issuer's missing rows.
 * No imputation, price splicing, synthetic return, fitted model, or PIT write. */
final class TaiwanMatchedHistoricalPanel
{
    public const METHOD='II_TAIWAN_MATCHED_PANEL_V2';
    public function inspect(int $owner):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))
            throw new \InvalidArgumentException('II_MATCHED_TAIWAN_OWNER');
        $base=['contract'=>self::METHOD,'identities'=>['2330@XTAI','2303@XTAI'],
            'from'=>'2009-01-01','to'=>'2009-12-31','source'=>'FINMIND',
            'scope'=>'ALIGNED_ORIGINAL_OBSERVATION_WINDOWS_DESCRIPTIVE_CAPACITY_ONLY',
            'series'=>[],'shared_dates'=>0,'left_only_dates'=>0,'right_only_dates'=>0,
            'largest_aligned_run'=>0,'runs'=>[],'horizons'=>[],'input_sha256'=>null,
            'requests'=>0,'queue_writes'=>0,'calendar_verified'=>false,'historical_identity_verified'=>false,
            'price_basis_verified'=>false,'total_return_verified'=>false,'historical_universe_verified'=>false,
            'survivorship_bias_controlled'=>false,'independence_verified'=>false,'effective_sample_size'=>null,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
        if(!app(TaiwanCompanionBackfill::class)->enabled($owner))return ['status'=>'DISABLED']+$base;
        $reader=app(TaiwanLocalHistory::class);
        try{
            $a=$reader->currentFinMind($owner,'2330',$base['from'],$base['to'])['rows'];
            $b=$reader->currentFinMind($owner,'2303',$base['from'],$base['to'])['rows'];
        }catch(\RuntimeException|\JsonException){return ['status'=>'HOLD_SOURCE_INTEGRITY']+$base;}
        foreach(['2330@XTAI'=>$a,'2303@XTAI'=>$b] as $id=>$rows){
            $base['series'][$id]=['observations'=>count($rows),'source_hashes'=>array_values(array_unique(array_column($rows,'source_sha256'))),
                'first_date'=>$rows[0]['date']??null,'last_date'=>$rows?$rows[array_key_last($rows)]['date']:null];
        }
        if(!$a||!$b)return ['status'=>'MISSING_LOCAL_PAIR']+$base;
        $issuer=app(TaiwanIssuerDividendEvidence::class)->inspect('2330@XTAI',$base['from'],$base['to'],$a);
        $companion=app(TaiwanIssuerDividendEvidence::class)->inspect('2303@XTAI',$base['from'],$base['to'],$b);
        $base['input_sha256']=hash('sha256',json_encode([self::METHOD,$a,$b,$issuer,$companion],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
        $base['issuer_dividend_manifest_sha256']=$issuer['manifest_sha256'];
        $base['known_anchor_event_dates']=$issuer['known_event_dates'];
        $base['companion_dividend_manifest_sha256']=$companion['manifest_sha256'];
        $base['known_companion_event_dates']=$companion['known_event_dates'];
        $base['companion_reported_no_distribution_years']=$companion['reported_no_distribution_years']??[];
        $base['companion_action_review_status']=$companion['status'];
        $base['companion_full_action_coverage_verified']=false;
        $left=array_column($a,null,'date');$right=array_column($b,null,'date');
        $shared=array_keys(array_intersect_key($left,$right));sort($shared,SORT_STRING);
        $base['shared_dates']=count($shared);$base['left_only_dates']=count($a)-count($shared);$base['right_only_dates']=count($b)-count($shared);
        $all=array_keys($left+$right);sort($all,SORT_STRING);
        $runs=[];$current=[];$previous=null;$breaks=['unpaired_date'=>0,'nonpositive_volume'=>0,'gap_over_four_calendar_days'=>0];
        foreach($all as $date){
            $paired=isset($left[$date],$right[$date]);
            $valid=$paired&&min($left[$date]['volume'],$right[$date]['volume'])>0;
            if(!$valid){
                if($current)$runs[]=$current;
                $current=[];$previous=null;
                $breaks[$paired?'nonpositive_volume':'unpaired_date']++;continue;
            }
            // No exchange calendar is certified. This conservative gap
            // limit rejects long missing spans, including legitimate closures.
            if($previous!==null&&(new \DateTimeImmutable($previous))->diff(new \DateTimeImmutable($date))->days>4){
                if($current)$runs[]=$current;
                $current=[];$breaks['gap_over_four_calendar_days']++;
            }
            $current[]=$date;$previous=$date;
        }
        if($current)$runs[]=$current;
        $base['breaks']=$breaks;
        foreach($runs as $r){
            $n=count($r);$base['largest_aligned_run']=max($base['largest_aligned_run'],$n);
            $base['runs'][]=['from'=>$r[0],'to'=>$r[$n-1],'observations'=>$n];
        }
        foreach([5,10,20,60] as $h){
            $windows=0;$affected=0;$companionAffected=0;$either=0;
            foreach($runs as $r){
                $n=count($r);
                // Same 21-observation feature warmup and non-overlapping
                // outcome stride as the existing research replay.
                for($i=20;$i+$h<$n;$i+=$h){
                    $windows++;
                    $hasAnchor=false;$hasCompanion=false;
                    foreach($issuer['known_event_dates'] as $day)if($day>=$r[$i-20]&&$day<=$r[$i+$h]){$hasAnchor=true;break;}
                    foreach($companion['known_event_dates'] as $day)if($day>=$r[$i-20]&&$day<=$r[$i+$h]){$hasCompanion=true;break;}
                    $affected+=(int)$hasAnchor;$companionAffected+=(int)$hasCompanion;$either+=(int)($hasAnchor||$hasCompanion);
                }
            }
            $base['horizons'][$h]=['horizon_observations'=>$h,'aligned_candidate_windows'=>$windows,
                'known_anchor_action_affected_windows'=>$affected,'known_companion_action_affected_windows'=>$companionAffected,
                'known_either_action_affected_windows'=>$either,'other_windows_not_certified_clean'=>$windows-$either,
                'optimistic_largest_run_additional_observations_fitted'=>max(0,21+81*$h-$base['largest_aligned_run']),
                'optimistic_largest_run_additional_observations_adaptive'=>max(0,21+122*$h-$base['largest_aligned_run']),
                'minimum_distinct_training_peers'=>3,'available_other_issuers'=>1,
                'peer_model_status'=>'INSUFFICIENT_DISTINCT_PEERS'];
        }
        $report=['status'=>$shared?'ALIGNED_COVERAGE_DIAGNOSTICS_NOT_MODEL_PANEL':'NO_SHARED_OBSERVED_DATES']+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
