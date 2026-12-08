<?php
namespace App\Services;

/** Bounded retrospective context, never a feature store or model input.
 * Separate reported release date, period end and modern review date.
 * FRED snapshots are restricted research display only, not release vintages. */
final class TaiwanHistoricalResearchContext
{
    public const METHOD='II_TAIWAN_HISTORICAL_CONTEXT_V6';
    private const MACRO=['DEXTAUS'=>'DAILY','DGS10'=>'DAILY','DCOILWTICO'=>'DAILY','CPIAUCSL'=>'MONTHLY','FEDFUNDS'=>'MONTHLY'];
    private function manifest():array{
        $raw=file_get_contents(resource_path('data/taiwan-reviewed-fundamental-releases-2009-v2.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!=='II_TAIWAN_REVIEWED_FUNDAMENTAL_RELEASES_2009_V2'||!UnifiedHistoricalMarketData::date($m['reviewed_on'])||count($m['rows'])!==10)
            throw new \RuntimeException('II_CONTEXT_MANIFEST');
        $seen=[];
        foreach($m['rows'] as $v){
            if(!in_array($v['identity'],['2330@XTAI','2303@XTAI'],true)||
                !in_array($v['kind'],['MONTHLY_REVENUE','QUARTER_RESULT','ANNUAL_RESULT'],true)||
                !in_array($v['basis'],['CONSOLIDATED','UNCONSOLIDATED','ISSUER_REPORTED_UNSPECIFIED_CONSOLIDATION'],true)||
                !in_array($v['source_kind'],['ISSUER_RELEASE_PAGE','LATER_SEC_EXHIBIT_REPORTING_ANNOUNCEMENT_DATE'],true)||
                !UnifiedHistoricalMarketData::date($v['period_end'])||!UnifiedHistoricalMarketData::date($v['reported_release_date'])||
                $v['period_end']>=$v['reported_release_date']||$v['reported_release_date']>$m['reviewed_on']||
                !preg_match('#^https://(?:pr\.tsmc\.com|www\.umc\.com|www\.sec\.gov)/#D',$v['source_url']))
                throw new \RuntimeException('II_CONTEXT_FACT');
            foreach(['revenue_twd_million','net_income_twd_million','revenue_yoy_pct'] as $k)
                if($v[$k]!==null&&(!is_numeric($v[$k])||!is_finite((float)$v[$k])))throw new \RuntimeException('II_CONTEXT_NUMBER');
            if($v['revenue_twd_million']<=0)throw new \RuntimeException('II_CONTEXT_NUMBER');
            $key=$v['identity'].':'.$v['kind'].':'.$v['period_end'].':'.$v['reported_release_date'];
            if(isset($seen[$key]))throw new \RuntimeException('II_CONTEXT_DUPLICATE');
            $seen[$key]=true;
        }
        return $m+['manifest_sha256'=>hash('sha256',$raw)];
    }
    /** Strict previous-date selection, never use same-day report without time.
     * Annual/quarter/month are separate families. No assumed publication date. */
    public function releaseContext(string $anchor):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2010-12-31')
            throw new \InvalidArgumentException('II_CONTEXT_ANCHOR');
        $m=$this->manifest();$out=[];$excluded=0;$sameDay=0;
        if(now('UTC')->toDateString()>=$m['reviewed_on']){
            foreach($m['rows'] as $v){
                if($v['reported_release_date']>=$anchor){$excluded++;$sameDay+=(int)($v['reported_release_date']===$anchor);continue;}
                $key=$v['identity'].':'.$v['kind'];
                if(!isset($out[$key])||[$v['period_end'],$v['reported_release_date']]>[$out[$key]['period_end'],$out[$key]['reported_release_date']])
                    $out[$key]=$v;
            }
        }
        ksort($out,SORT_STRING);
        return ['anchor'=>$anchor,'manifest_sha256'=>$m['manifest_sha256'],'reviewed_on'=>$m['reviewed_on'],
            'records'=>array_values($out),'future_or_same_day_excluded'=>$excluded,'same_day_excluded'=>$sameDay,
            'scope'=>'RECONSTRUCTED_REPORTED_RELEASE_DATE_CONTEXT_NOT_ORIGINAL_PUBLICATION_VINTAGE',
            'local_observation_before_anchor_verified'=>false,'original_publication_vintage_verified'=>false,
            'cross_issuer_accounting_basis_compatible'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    /** Count exact aligned original-sequence research windows. Context
     * coverage is separate from feature eligibility and training admission. */
    private function windowCoverage(array $p,array $dates,array $context):array{
        $out=['status'=>'HOLD_FEATURE_ADMISSION','scope'=>'EXACT_ALIGNED_CANDIDATE_WINDOWS_NOT_ADMITTED_MODEL_COHORT',
            'horizons'=>[],'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,
            'blockers'=>['HISTORICAL_IDENTITY_UNVERIFIED','PRICE_BASIS_UNVERIFIED','CALENDAR_UNVERIFIED',
                'CORPORATE_ACTION_COVERAGE_UNVERIFIED','ORIGINAL_PUBLICATION_VINTAGES_UNVERIFIED',
                'MODEL_DATA_RIGHTS_NOT_ADMITTED','SURVIVORSHIP_UNCONTROLLED','INSUFFICIENT_DISTINCT_PEERS',
                'TOTAL_RETURN_UNVERIFIED','CONSENSUS_UNVERIFIED']];
        foreach([5,10,20,60] as $h){
            $n=0;$both=0;$quarterPair=0;$sameBasis=0;$policies=0;$cpi=0;$all=0;$action=0;
            foreach($p['runs'] as $run){
                $ds=array_values(array_filter($dates,fn($d)=>$d>=$run['from']&&$d<=$run['to']));
                if(count($ds)!==$run['observations'])throw new \RuntimeException('II_CONTEXT_RUN_PARITY');
                for($i=20;$i+$h<count($ds);$i+=$h){
                    $n++;$v=$context[$ds[$i]];$ids=[];$quarters=[];
                    foreach($v['fundamental']['records'] as $r){
                        $ids[$r['identity']]=true;
                        if($r['kind']==='QUARTER_RESULT')$quarters[$r['identity']]=$r;
                    }
                    $hasBoth=count($ids)===2;$hasPolicy=count($v['policy']['records'])===2;$hasCpi=$v['cpi']['latest']!==null;
                    $both+=(int)$hasBoth;$policies+=(int)$hasPolicy;$cpi+=(int)$hasCpi;
                    $all+=(int)($hasBoth&&$hasPolicy&&$hasCpi);
                    if(count($quarters)===2){
                        $quarterPair++;$a=$quarters['2330@XTAI'];$b=$quarters['2303@XTAI'];
                        $sameBasis+=(int)($a['period_end']===$b['period_end']&&$a['basis']===$b['basis']);
                    }
                    foreach(array_merge($p['known_anchor_event_dates'],$p['known_companion_event_dates']) as $d)
                        if($d>=$ds[$i-20]&&$d<=$ds[$i+$h]){$action++;break;}
                }
            }
            $expected=$p['horizons'][$h];
            if($n!==$expected['aligned_candidate_windows']||$action!==$expected['known_either_action_affected_windows'])
                throw new \RuntimeException('II_CONTEXT_WINDOW_PARITY');
            $out['horizons'][$h]=['horizon_observations'=>$h,'candidate_windows'=>$n,'both_issuer_release_context_windows'=>$both,
                'both_quarter_result_windows'=>$quarterPair,'same_period_reported_accounting_basis_windows'=>$sameBasis,
                'both_policy_context_windows'=>$policies,'reviewed_cpi_context_windows'=>$cpi,
                'all_three_context_families_windows'=>$all,'known_action_affected_windows'=>$action,
                'admitted_feature_windows'=>0,'admitted_total_return_labels'=>0,'eligible_training_windows'=>0];
        }
        return $out;
    }

    public function inspect(int $owner):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_CONTEXT_OWNER');
        $p=app(TaiwanMatchedHistoricalPanel::class)->inspect($owner);
        $base=['contract'=>self::METHOD,'panel_status'=>$p['status'],'panel_input_sha256'=>$p['input_sha256'],
            'scope'=>'DESCRIPTIVE_CONTEXT_COVERAGE_NOT_FEATURES_OR_CAUSALITY','aligned_anchor_dates'=>0,
            'fundamental'=>[],'macro'=>[],'monetary_policy'=>[],'economic_vintage'=>[],'accounting_reconciliation'=>[],'consensus_source_review'=>[],'issuer_guidance'=>[],'feature_eligibility'=>[],'release_examples'=>[],'requests'=>0,'writes'=>0,
            'original_publication_vintage_verified'=>false,'historical_identity_verified'=>false,
            'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        if(!in_array($p['status'],['ALIGNED_COVERAGE_DIAGNOSTICS_NOT_MODEL_PANEL','NO_SHARED_OBSERVED_DATES'],true))
            return ['status'=>$p['status']]+$base;
        $reader=app(TaiwanLocalHistory::class);
        $a=$reader->currentFinMind($owner,'2330','2009-01-01','2009-12-31')['rows'];
        $b=$reader->currentFinMind($owner,'2303','2009-01-01','2009-12-31')['rows'];
        $left=array_column($a,null,'date');$right=array_column($b,null,'date');
        $dates=[];
        // Only positive-volume dates belonging to reported aligned runs.
        foreach(array_keys(array_intersect_key($left,$right)) as $d){
            if(min($left[$d]['volume'],$right[$d]['volume'])<=0)continue;
            foreach($p['runs'] as $r)if($d>=$r['from']&&$d<=$r['to']){$dates[]=$d;break;}
        }
        sort($dates,SORT_STRING);$base['aligned_anchor_dates']=count($dates);
        $m=$this->manifest();$base['release_manifest_sha256']=$m['manifest_sha256'];
        $counts=[];$both=0;
        foreach($dates as $date){
            $r=$this->releaseContext($date);$ids=[];
            foreach($r['records'] as $v){
                $key=$v['identity'].':'.$v['kind'];$counts[$key]=($counts[$key]??0)+1;$ids[$v['identity']]=true;
            }
            if(count($ids)===2)$both++;
        }
        $base['fundamental']=['anchor_counts_by_issuer_and_family'=>$counts,'both_issuers_any_reported_release_context'=>$both,
            'locally_observed_before_historical_anchor'=>0,'accounting_basis_compatible'=>false,
            'missing_context_not_zero'=>true,'scope'=>'COUNTS_OF_REPORTED_RELEASE_DATE_ELIGIBILITY_NOT_ADMITTED_FEATURES'];
        foreach(['2009-10-09','2009-10-12','2009-10-29','2009-10-30','2009-11-10','2009-11-11'] as $date)
            $base['release_examples'][$date]=$this->releaseContext($date);
        $policy=app(ReviewedMonetaryPolicyContext::class);$policyCounts=[];$bothPolicy=0;
        foreach($dates as $date){
            $v=$policy->at($date);
            foreach($v['records'] as $record)$policyCounts[$record['authority']]=($policyCounts[$record['authority']]??0)+1;
            if(count($v['records'])===2)$bothPolicy++;
        }
        $base['monetary_policy']=['anchor_counts_by_authority'=>$policyCounts,'both_authorities_last_reviewed_decisions'=>$bothPolicy,
            'october_start_example'=>$policy->at('2009-10-01'),'november_before_us_date_elapsed'=>$policy->at('2009-11-05'),
            'november_after_us_date_elapsed'=>$policy->at('2009-11-06'),
            'scope'=>'DATE_ONLY_RELEASE_CONTEXT_NOT_EFFECTIVE_RATE_OR_COMPLETE_POLICY_SERIES','model_training_admitted'=>false];
        $cpi=app(ReviewedCpiVintageContext::class);$cpiDates=0;$contextByDate=[];
        foreach($dates as $date){
            $cv=$cpi->at($date);$cpiDates+=(int)($cv['latest']!==null);
            $contextByDate[$date]=['fundamental'=>$this->releaseContext($date),'policy'=>$policy->at($date),'cpi'=>$cv];
        }
        $base['economic_vintage']=['anchors_with_reviewed_cpi_release'=>$cpiDates,
            'october_period_before_revision'=>$cpi->at('2009-11-19','2009-10'),
            'october_period_after_revision'=>$cpi->at('2010-02-20','2009-10'),
            'first_release_baseline'=>$cpi->baseline('2009-12-31'),
            'consensus_verified'=>false,'scope'=>'SELECTED_RECONSTRUCTED_RELEASES_AND_REVISIONS_NOT_PIT_FEATURES'];
        $base['feature_eligibility']=$this->windowCoverage($p,$dates,$contextByDate);
        $accounting=app(ReviewedTaiwanAccountingReconciliation::class);
        $base['accounting_reconciliation']=['historical_panel_end'=>$accounting->at('2009-12-31'),
            'before_sec_source_day_elapsed'=>$accounting->at('2010-05-01'),
            'after_sec_source_day_elapsed'=>$accounting->at('2010-05-02'),
            'scope'=>'SEPARATE_FISCAL_YEAR_REVIEW_NOT_QUARTER_FEATURES'];
        $base['consensus_source_review']=app(HistoricalConsensusSourceReview::class)->inspect();
        $secPair=app(ReviewedTaiwanSecAnnualPair::class);
        $base['accounting_reconciliation']['sec_annual_pair_at_panel_end']=$secPair->at('2009-12-31');
        $base['accounting_reconciliation']['sec_annual_pair_after_both_filings']=$secPair->at('2010-05-02');
        $guidance=app(ReviewedIssuerGuidance::class);
        $base['issuer_guidance']=['at_panel_end'=>$guidance->at('2009-12-31'),
            'after_q4_result'=>$guidance->at('2010-01-29'),
            'scope'=>'RECONSTRUCTED_ISSUER_GUIDANCE_NOT_MARKET_CONSENSUS'];
        foreach(self::MACRO as $id=>$frequency){
            $item=['source'=>'FRED','identity'=>$id,'frequency'=>$frequency,'status'=>'NO_LOCAL_SERIES',
                'source_sha256'=>null,'locally_observed_at'=>null,'observations_in_2009'=>0,'matching_anchor_dates_or_months'=>0,
                'eligible_historical_feature_dates'=>0,'scope'=>'RESTRICTED_RESEARCH_DISPLAY_ONLY_NO_RELEASE_VINTAGE'];
            try{
                $r=app(UnifiedHistoricalMarketData::class)->crossAsset($owner,$id,'2009-01-01','2009-12-31');
                $item['status']=$r['status'];$item['source_sha256']=$r['source_sha256']??null;$item['locally_observed_at']=$r['acquired_at']??null;
                $item['observations_in_2009']=count($r['rows']);
                $map=fn($d)=>$frequency==='MONTHLY'?substr($d,0,7):$d;
                $item['matching_anchor_dates_or_months']=count(array_intersect(array_unique(array_map($map,$dates)),
                    array_unique(array_map($map,array_column($r['rows'],'date')))));
                // Never equate observation period or later archive with historical availability.
            }catch(\Throwable){$item['status']='HOLD_SOURCE_REVIEW';}
            $base['macro'][$id]=$item;
        }
        if(app(TaiwanMatchedHistoricalPanel::class)->inspect($owner)!==$p)return ['status'=>'PANEL_INPUT_CHANGED_RETRY_LATER']+array_replace($base,['fundamental'=>[],'macro'=>[],'monetary_policy'=>[],'economic_vintage'=>[],'accounting_reconciliation'=>[],'consensus_source_review'=>[],'issuer_guidance'=>[],'feature_eligibility'=>[],'release_examples'=>[]]);
        $report=['status'=>'CONTEXT_COVERAGE_RESEARCH_ONLY']+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
