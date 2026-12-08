<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Read-only owner-local acceptance checkpoint, not certification or a new engine. */
final class IntegratedProductReadiness
{
    public function inspect(int $owner):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FINAL_READINESS_OWNER');
        $errors=[];
        $probe=function(string $key,callable $fn)use(&$errors){
            try{return $fn();}catch(\Throwable $e){$errors[$key]='REVIEW_REQUIRED';return null;}
        };
        $counts=[];
        foreach(['ii_global_history_prices','ii_twse_history','ii_idx_evidence_batches','ii_official_market_reference_archives',
            'ii_sec_fundamental_archives','ii_sec_uploaded_archives','ii_economic_event_versions','ii_temporal_observations',
            'ii_pit_feature_snapshots','ii_pit_context_packages','ii_pit_outcome_labels','ii_validation_protocols','ii_shadow_decision_events'] as $table){
            $counts[$table]=$probe($table,fn()=>DB::table($table)->where('user_id',$owner)->count());
        }
        $queues=[];
        foreach(array_merge(['IDX','FRED','ECB_EXR',BlsCpiSeriesSource::SOURCE,'SEC_FACTS',FinMindDatedRecovery::SOURCE],ExtendedHistoryQueue::REFERENCE_SOURCES,ExtendedHistoryQueue::IDENTITY_SOURCES) as $s)$queues[$s]=$probe('queue_'.$s,fn()=>app(ExtendedHistoryQueue::class)->status($owner,$s));
        $twseCycle=$probe('twse_daily_cycle',fn()=>app(TwseAcquisitionCycle::class)->status($owner));
        $twsePlan=$probe('twse_research_plan',fn()=>app(TwseResearchContinuity::class)->status($owner));
        $depth=$probe('taiwan_historical_depth',fn()=>app(HistoricalDepthPlanner::class)->taiwanArchivePlan($owner));
        $universe=$probe('taiwan_depth_universe',function()use($owner){
            $u=app(TaiwanHistoricalUniverse::class)->inspect($owner);
            return array_intersect_key($u,array_flip(['status','candidate_count','source_archive_candidates','all_candidate_shared_dates','historical_universe_verified','new_production_dispatch_allowed','delisting_discovery']));
        });
        $matched=$probe('taiwan_matched_panel',function()use($owner){
            $p=app(TaiwanMatchedHistoricalPanel::class)->inspect($owner);
            return array_intersect_key($p,array_flip(['status','shared_dates','largest_aligned_run','horizons','input_sha256','predictive_admitted']));
        });
        $historicalContext=$probe('taiwan_historical_context',function()use($owner){
            $r=app(TaiwanHistoricalResearchContext::class)->inspect($owner);
            return array_intersect_key($r,array_flip(['status','aligned_anchor_dates','fundamental','macro','monetary_policy','economic_vintage','accounting_reconciliation','consensus_source_review','issuer_guidance','feature_eligibility','report_sha256','predictive_admitted']));
        });
        $panelFeedback=$probe('taiwan_panel_feedback',function()use($owner){
            $r=app(TaiwanMatchedPanelFeedback::class)->status($owner);
            return array_intersect_key($r,array_flip(['status','receipt_id','requests','predictive_admitted']));
        });
        $distributionScenario=$probe('taiwan_distribution_scenario',function()use($owner){
            $r=app(TaiwanReviewedDistributionScenario::class)->inspect($owner,['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>0]);
            return array_intersect_key($r,array_flip(['status','observations','report_sha256','total_return_verified','requests']));
        });
        $feedback=$probe('taiwan_depth_feedback',fn()=>app(TaiwanDepthResearchFeedback::class)->status($owner));
        $contact=filter_var((string)getenv('II_SEC_CONTACT'),FILTER_VALIDATE_EMAIL)!==false;
        $news=$probe('news',function()use($owner){
            $r=app(NewsCandidateQualification::class)->inspect($owner);
            return array_intersect_key($r,array_flip(['status','directory_observed_at','candidate_count','decisions','new_acquisition_authorized']));
        });
        $feeds=$probe('feeds',function()use($owner){
            $r=app(EconomicEventContinuity::class)->status($owner);
            return ['status'=>$r['status'],'feeds'=>array_map(fn($f)=>array_intersect_key($f,array_flip(['provider','last_run','cost_stop','next_at','last_reason','consecutive_failures','pilot_retry_eligible','eligible_for_schedule','stored_versions','latest_scheduled_receipt'])),$r['feeds'])];
        });
        $profile=$probe('twse_profile',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,'TWSE_ISSUER_PROFILES','ALL');
            return $r?['status'=>'SOURCE_HASH_CHECKED','observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'acquired_at'=>$r['acquired_at']]:['status'=>'NOT_STORED','observations'=>0];
        });
        $income=$probe('twse_income',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,TwseIncomeEvidence::SOURCE,'ALL');
            return $r?['status'=>'SOURCE_HASH_CHECKED','observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'acquired_at'=>$r['acquired_at']]:['status'=>'NOT_STORED','observations'=>0];
        });
        $balance=$probe('twse_balance',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,TwseBalanceEvidence::SOURCE,'ALL');
            return $r?['status'=>'SOURCE_HASH_CHECKED','observations'=>$r['observations'],'source_sha256'=>$r['source_sha256'],'acquired_at'=>$r['acquired_at']]:['status'=>'NOT_STORED','observations'=>0];
        });
        $revenue=$probe('twse_revenue',function()use($owner){
            $source=TwseMonthlyRevenueEvidence::SOURCE;
            $run=DB::table('ii_official_market_reference_runs')->where('source',$source)->first();
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,$source,'ALL');
            if($r&&$r['rights_reference']!==TwseMonthlyRevenueEvidence::RIGHTS)throw new \RuntimeException('II_TWSE_REVENUE_RIGHTS');
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,
                'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,
                'provider_status'=>$run->status??'NOT_RUN','next_at'=>$run->next_at??null,
                'automatic_acquisition_enabled'=>false,'model_training_admitted'=>false,'requests'=>0];
        });
        $taiex=$probe('taiex_price_index',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,TwseIndexObservation::SOURCE,'ALL');
            if($r&&$r['rights_reference']!==TwseIndexObservation::RIGHTS)throw new \RuntimeException('II_TWSE_INDEX_HISTORY_RIGHTS');
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'basis'=>'PRICE_INDEX_POINTS','benchmark_verified'=>false,'total_return_verified'=>false,'requests'=>0];
        });
        $indexCloses=$probe('twse_daily_index_closes',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,TwseDailyIndexCloses::SOURCE,'ALL');
            if($r&&$r['rights_reference']!==TwseDailyIndexCloses::RIGHTS)throw new \RuntimeException('II_TWSE_INDEX_CLOSE_RIGHTS');
            $run=DB::table('ii_official_market_reference_runs')->where('source',TwseDailyIndexCloses::SOURCE)->first();
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'source_date'=>$r['rows'][0]['date']??null,'provider_status'=>$run->status??'NOT_RUN','next_at'=>$run->next_at??null,'automatic_acquisition_enabled'=>(bool)DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>TwseDailyIndexCloses::SOURCE])->value('enabled'),'benchmark_verified'=>false,'security_total_return_verified'=>false,'requests'=>0];
        });
        $material=$probe('twse_material_notices',function()use($owner){
            $source=TwseMaterialNotices::SOURCE;
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,$source,'ALL');
            if($r&&$r['rights_reference']!==TwseMaterialNotices::RIGHTS)throw new \RuntimeException('II_TWSE_NOTICE_LINEAGE');
            $run=DB::table('ii_official_market_reference_runs')->where('source',$source)->first();
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'provider_status'=>$run->status??'NOT_RUN','next_at'=>$run->next_at??null,'automatic_acquisition_enabled'=>(bool)DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>$source])->value('enabled'),'requests'=>0];
        });
        $schedule=$probe('twse_trading_schedule',function()use($owner){
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,TwseTradingSchedule::SOURCE,'ALL');
            if($r&&($r['rights_reference']!==TwseTradingSchedule::RIGHTS||!$r['temporal_observation_recorded']))throw new \RuntimeException('II_TWSE_SCHEDULE_LINEAGE');
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'calendar_complete_verified'=>false,'requests'=>0];
        });
        $listings=$probe('twse_listings',function()use($owner){
            $source='TWSE_LISTINGS';
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,$source,'ALL');
            if($r&&($r['rights_reference']!==CorporateLifecycleSources::TWSE_RIGHTS[$source]||!$r['temporal_observation_recorded']))throw new \RuntimeException('II_LIFECYCLE_LINEAGE');
            return ['status'=>$r?'SOURCE_HASH_CHECKED':'NOT_STORED','observations'=>$r['observations']??0,'source_sha256'=>$r['source_sha256']??null,'acquired_at'=>$r['acquired_at']??null,'automatic_acquisition_enabled'=>(bool)DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>$source])->value('enabled'),'historical_identity_verified'=>false,'requests'=>0];
        });
        $crossAssets=$probe('cross_asset_coverage',function()use($owner){
            $report=app(UnifiedHistoricalMarketData::class)->crossAssetOverview($owner,now('UTC')->toDateString());
            foreach($report['series'] as &$series)unset($series['value']);
            unset($series);
            return $report;
        });
        $caseMonitor=$probe('case_monitor',fn()=>app(InvestorCaseMonitorContinuity::class)->status($owner));
        $validation=$probe('validation',function()use($owner){
            $r=app(ScientificValidationReadiness::class)->inspect($owner);
            return ['status'=>$r['status'],'report_sha256'=>$r['report_sha256'],'blockers'=>$r['blockers'],'fold_candidates'=>count($r['folds']),'holdout_frozen'=>$r['holdout_frozen']];
        });
        $protocols=[];
        $ids=$probe('protocol_inventory',fn()=>DB::table('ii_validation_protocols')->where('user_id',$owner)->orderByDesc('id')->limit(5)->pluck('id')->all());
        foreach($ids??[] as $id)$protocols[]=$probe('protocol_'.$id,function()use($owner,$id){
            $r=app(ShadowResearchContinuity::class)->status($owner,(int)$id);
            return ['protocol_id'=>(int)$id,'status'=>$r['status'],'audit'=>$r['audit'],'actual_forecasts'=>0];
        });
        // Inventory is not proof of integrity, source coverage, or scientific admission.
        // Never promote a GAP based solely on counts, fixture tests or elapsed calendar days.
        $gaps=[
            ['id'=>'GAP-01','name'=>'Data pasar historis','status'=>'OPEN','remaining'=>'Cakupan global, sesi, identitas historis, corporate action, total return dan fallback terverifikasi.'],
            ['id'=>'GAP-02','name'=>'Fundamental emiten','status'=>'OPEN','remaining'=>$contact?'Akuisisi resmi, laporan kuartal/TTM, vintages dan basis valuasi.':'Kontak SEC sah belum tersedia pada proses ini; akuisisi resmi, laporan kuartal/TTM, vintages dan valuasi belum lengkap.'],
            ['id'=>'GAP-03','name'=>'Ekonomi dan berita','status'=>'OPEN','remaining'=>'Cakupan berita independen, data actual/consensus/revisi dan kontinuitas sumber nyata.'],
            ['id'=>'GAP-04','name'=>'Point-in-Time','status'=>'OPEN','remaining'=>'Pembuktian vintage, availability dan identitas historis; observasi lokal tidak sama dengan waktu publikasi.'],
            ['id'=>'GAP-05','name'=>'Feature store','status'=>'OPEN','remaining'=>'Feature dan label total return dengan hak penggunaan serta bukti lintas pilar.'],
            ['id'=>'GAP-06','name'=>'Penelitian faktor','status'=>'OPEN','remaining'=>'IC/rank IC, kuantil, stabilitas dan ablation pada kohort nyata yang memenuhi syarat.'],
            ['id'=>'GAP-07','name'=>'Kompetisi model','status'=>'OPEN','remaining'=>'Pelatihan dan kompetisi out-of-sample pada data nyata yang memenuhi syarat.'],
            ['id'=>'GAP-08','name'=>'Dampak kejadian','status'=>'OPEN','remaining'=>'Sesi, abnormal return, keterkaitan emiten dan confound terverifikasi.'],
            ['id'=>'GAP-09','name'=>'AI evidence intelligence','status'=>'SCOPED_ACCEPTANCE_DOCUMENTED','remaining'=>'Penerimaan inti Gemini terdokumentasi pada master roadmap; bukan bukti generalisasi atau izin prediksi.'],
            ['id'=>'GAP-10','name'=>'Validasi ilmiah','status'=>'OPEN','remaining'=>'Holdout model nyata, biaya, benchmark, survivorship, multiple testing dan kalibrasi.'],
            ['id'=>'GAP-11','name'=>'Optimasi keputusan','status'=>'OPEN','remaining'=>'Distribusi expected net return, likuiditas, biaya dan risiko portofolio nyata.'],
            ['id'=>'GAP-12','name'=>'Outcome learning','status'=>'OPEN','remaining'=>'Outcome prospektif, prediksi nyata yang memenuhi syarat, kalibrasi, drift dan kontrol promosi model.']
        ];
        $r=['contract'=>'II_INTEGRATED_PRODUCT_READINESS_V1','status'=>'HOLD_FULL_PRODUCT_ACCEPTANCE',
            'inspection_scope'=>'LOCAL_READ_ONLY_COUNTS_AND_BOUNDED_PROBES_NOT_HOST_ATTESTATION','observed_at'=>now('UTC')->format('Y-m-d H:i:s'),
            'counts'=>$counts,'queues'=>$queues,'sec_contact_configured_in_process'=>$contact,'news'=>$news,'economic'=>$feeds,
            'twse_daily_cycle'=>$twseCycle,'twse_research_plan'=>$twsePlan,'taiwan_historical_depth'=>$depth,'taiwan_depth_feedback'=>$feedback,'taiwan_distribution_scenario'=>$distributionScenario,'taiwan_depth_universe'=>$universe,'taiwan_matched_panel'=>$matched,'taiwan_panel_feedback'=>$panelFeedback,'taiwan_historical_context'=>$historicalContext,'twse_profile'=>$profile,'twse_income'=>$income,'twse_balance'=>$balance,'twse_revenue'=>$revenue,'taiex_price_index'=>$taiex,'twse_daily_index_closes'=>$indexCloses,'twse_material_notices'=>$material,'twse_trading_schedule'=>$schedule,'twse_listings'=>$listings,'cross_asset_coverage'=>$crossAssets,'case_monitor'=>$caseMonitor,'validation'=>$validation,'recent_protocols_max5'=>$protocols,'probe_errors'=>$errors,'gaps'=>$gaps,
            'decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $r+['report_sha256'=>hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
