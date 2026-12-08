<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,TaiwanMatchedHistoricalPanel,TwseBulkBackfill,TwseResearchContinuity};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanMatchedHistoricalPanelTest extends TestCase
{
    use RefreshDatabase;
    private function owner():int{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $rows=[];foreach(['2330','2303','0050'] as $code)$rows[]=['Date'=>'20261208','Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        app(TwseBulkBackfill::class)->enable($u->id,true);
        app(TwseResearchContinuity::class)->enable($u->id,'2330@XTAI','0050@XTAI');
        return $u->id;
    }
    private function store(int $owner,string $code,array $dates,?string $zero=null):void{
        $groups=[];
        foreach($dates as $day)$groups[substr($day,0,7)][]=['date'=>$day,'stock_id'=>$code,'open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>$day===$zero?0:1000];
        foreach($groups as $month=>$rows){
            $raw=json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR);
            DB::table('ii_finmind_history_receipts')->updateOrInsert(['user_id'=>$owner,'code'=>$code,'month'=>$month],[
                'status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),
                'source_url'=>FinMindHistoryFallback::monthlyUrl($code,$month),'rights_reference'=>FinMindHistoryFallback::RIGHTS,
                'observations'=>count($rows),'updated_at'=>now('UTC')->toDateTimeString()]);
        }
    }
    public function test_policy_date_only_timezone_embargo_and_distinct_instruments():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $s=app(\App\Services\ReviewedMonetaryPolicyContext::class);
        self::assertSame([],$s->at('2009-09-24')['records']);
        $oct=$s->at('2009-10-01');
        self::assertCount(2,$oct['records']);
        self::assertSame('CBC_TW',$oct['records'][0]['authority']);
        self::assertSame('DISCOUNT_RATE',$oct['records'][0]['instrument']);self::assertSame(1.25,$oct['records'][0]['lower_pct']);
        self::assertSame('FED_FUNDS_TARGET_RANGE',$oct['records'][1]['instrument']);
        self::assertSame(0,$oct['records'][1]['lower_pct']);self::assertSame(.25,$oct['records'][1]['upper_pct']);
        self::assertSame('2009-09-23',$s->at('2009-11-05')['records'][1]['release_date']);
        self::assertSame('2009-11-04',$s->at('2009-11-06')['records'][1]['release_date']);
        self::assertSame('2009-09-24',$s->at('2009-12-24')['records'][0]['release_date']);
        self::assertSame('2009-12-24',$s->at('2009-12-25')['records'][0]['release_date']);
        self::assertFalse($oct['publication_vintage_verified']);self::assertFalse($oct['policy_history_complete']);self::assertFalse($oct['predictive_admitted']);
        $this->travelBack();
    }

    public function test_fixed_cpi_baselines_do_not_use_future_or_revised_targets():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $c=app(\App\Services\ReviewedCpiVintageContext::class);
        self::assertSame(0,$c->baseline('2009-10-15')['matured_targets']);
        self::assertNull($c->baseline('2009-10-15')['mean_absolute_error_pp']);
        $a=$c->baseline('2009-11-18');
        self::assertSame(1,$a['matured_targets']);
        $b=$c->baseline('2009-12-31');
        self::assertSame(2,$b['matured_targets']);
        self::assertSame(.4,$b['rows'][0]['previous_initial_baseline_pct']);
        self::assertSame(.2,$b['rows'][0]['actual_initial_pct']);
        self::assertSame(.2,$b['rows'][1]['previous_initial_baseline_pct']);
        self::assertSame(.3,$b['rows'][1]['actual_initial_pct']);
        self::assertEqualsWithDelta(.15,$b['mean_absolute_error_pp']['previous_initial'],1e-12);
        self::assertEqualsWithDelta(.25,$b['mean_absolute_error_pp']['zero'],1e-12);
        self::assertSame($b['rows'],$c->baseline('2010-02-20')['rows']);
        self::assertNull($b['consensus']);self::assertNull($b['surprise_pp']);
        self::assertFalse($b['statistical_skill_verified']);self::assertFalse($b['predictive_admitted']);
        $this->travelBack();
    }

    public function test_same_standard_annual_attribution_and_issuer_guidance_chronology():void{
        $owner=$this->owner();Http::preventStrayRequests();Http::fake();
        $s=app(\App\Services\ReviewedTaiwanSecAnnualPair::class);
        self::assertSame([],$s->at('2009-12-31')['records']);
        self::assertSame([],$s->at('2010-04-16')['records']);
        self::assertCount(1,$s->at('2010-04-17')['records']);
        self::assertNull($s->at('2010-05-01')['reported_ratios_pct']);
        $r=$s->at('2010-05-02');
        self::assertSame('REPORTED_ANNUAL_METRICS_RECONCILED',$r['status']);
        self::assertTrue($r['same_reported_standard']);self::assertTrue($r['same_metric_attribution']);
        self::assertFalse($r['identical_accounting_policies_verified']);
        self::assertEqualsWithDelta(100*1671/91390,$r['reported_ratios_pct']['2303@XTAI']['group_net_income_to_consolidated_revenue_pct'],1e-10);
        self::assertEqualsWithDelta(100*3874/91390,$r['reported_ratios_pct']['2303@XTAI']['parent_attributable_income_to_consolidated_revenue_pct'],1e-10);
        self::assertFalse($r['historical_feature_admitted']);
        $g=app(\App\Services\ReviewedIssuerGuidance::class);
        $q1='2009-03-31';$q4='2009-12-31';
        self::assertSame([],$g->at('2009-01-22')['periods']);
        self::assertSame(35000,$g->at('2009-03-10')['periods'][$q1]['latest_reviewed']['high']);
        $b=$g->at('2009-03-11')['periods'][$q1];
        self::assertSame(38000,$b['latest_reviewed']['high']);self::assertEquals(3500,$b['midpoint_revision']);
        self::assertNull($g->at('2009-04-30')['periods'][$q1]['actual']);
        self::assertEquals(2500,$g->at('2009-05-01')['periods'][$q1]['actual_minus_midpoint']);
        self::assertNull($g->at('2009-12-31')['periods'][$q4]['actual']);
        $q=$g->at('2010-01-29');self::assertSame('ABOVE',$q['periods'][$q4]['actual_vs_range']);
        self::assertEquals(1090,$q['periods'][$q4]['actual_minus_midpoint']);
        self::assertNull($q['market_consensus']);self::assertNull($q['consensus_surprise']);self::assertFalse($q['model_training_admitted']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        $this->store($owner,'2330',['2009-10-01','2009-10-02']);
        $this->store($owner,'2303',['2009-10-01','2009-10-02']);
        $context=app(\App\Services\TaiwanHistoricalResearchContext::class)->inspect($owner);
        self::assertSame($r,$context['accounting_reconciliation']['sec_annual_pair_after_both_filings']);
        self::assertSame($q,$context['issuer_guidance']['after_q4_result']);
        self::assertSame(0,$context['feature_eligibility']['horizons'][5]['eligible_training_windows']);
        Http::assertNothingSent();$this->travelBack();
    }

    public function test_annual_scope_reconciliation_and_consensus_rights_hold():void{
        $owner=$this->owner();Http::preventStrayRequests();Http::fake();
        $s=app(\App\Services\ReviewedTaiwanAccountingReconciliation::class);
        self::assertSame([],$s->at('2009-12-31')['records']);
        self::assertSame([],$s->at('2010-02-09')['records']);
        self::assertCount(1,$s->at('2010-02-10')['records']);
        self::assertCount(1,$s->at('2010-05-01')['records']);
        $r=$s->at('2010-05-02');
        self::assertSame('SAME_FISCAL_PERIOD_CONSOLIDATION_ONLY',$r['status']);
        self::assertTrue($r['same_period_consolidation_currency']);
        self::assertSame(91390,$r['records']['2303@XTAI']['revenue_twd_million']);
        self::assertSame(3874,$r['records']['2303@XTAI']['parent_income_twd_million']);
        self::assertSame(1671,$r['records']['2303@XTAI']['total_group_income_twd_million']);
        self::assertFalse($r['same_accounting_standard_verified']);self::assertFalse($r['same_income_attribution_verified']);
        self::assertNull($r['comparative_net_margin_pct']);self::assertFalse($r['model_training_admitted']);
        self::assertSame('HOLD_DIFFERENT_CONSOLIDATION_SCOPE',$r['quarter_basis_review']['status']);
        $c=app(\App\Services\HistoricalConsensusSourceReview::class)->inspect();
        self::assertSame('HOLD_FORECAST_DATA_RIGHTS',$c['status']);self::assertCount(2,$c['source_leads']);
        self::assertSame(0,$c['forecast_values_imported']);self::assertNull($c['consensus_pct']);self::assertNull($c['surprise_pp']);
        self::assertFalse($c['new_acquisition_authorized']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        $this->store($owner,'2330',['2009-10-01','2009-10-02']);
        $this->store($owner,'2303',['2009-10-01','2009-10-02']);
        $context=app(\App\Services\TaiwanHistoricalResearchContext::class)->inspect($owner);
        self::assertSame([],$context['accounting_reconciliation']['historical_panel_end']['records']);
        self::assertSame($c,$context['consensus_source_review']);
        self::assertSame(0,$context['feature_eligibility']['horizons'][5]['eligible_training_windows']);
        Http::assertNothingSent();$this->travelBack();
    }

    public function test_reviewed_cpi_revision_and_exact_window_eligibility():void{
        $owner=$this->owner();Http::preventStrayRequests();Http::fake();
        $cpi=app(\App\Services\ReviewedCpiVintageContext::class);
        self::assertNull($cpi->at('2009-11-18','2009-10')['latest']);
        $a=$cpi->at('2009-11-19','2009-10');
        self::assertSame(.3,$a['latest']['mom_sa_pct']);self::assertNull($a['mom_revision_pp']);
        self::assertSame('2009-11-18 13:30:00',$a['latest']['published_at_utc']);
        self::assertSame(.3,$cpi->at('2010-02-19','2009-10')['latest']['mom_sa_pct']);
        $b=$cpi->at('2010-02-20','2009-10');
        self::assertSame(.2,$b['latest']['mom_sa_pct']);self::assertSame(-.1,$b['mom_revision_pp']);
        self::assertCount(2,$b['versions']);self::assertSame('2010-07-16',$b['latest']['later_reissue_reported']);
        self::assertNull($b['surprise_pp']);self::assertFalse($b['original_publication_vintage_verified']);
        $s=app(\App\Services\TaiwanHistoricalResearchContext::class);
        $monthly=fn($d)=>array_values(array_filter($s->releaseContext($d)['records'],fn($v)=>$v['kind']==='MONTHLY_REVENUE'))[0];
        self::assertSame('2009-10-31',$monthly('2009-12-10')['period_end']);
        self::assertSame(30320,$monthly('2009-12-11')['revenue_twd_million']);
        self::assertSame(31550,$monthly('2010-01-09')['revenue_twd_million']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        $dates=[];
        for($d=new \DateTimeImmutable('2009-10-01');$d<new \DateTimeImmutable('2009-12-01');$d=$d->modify('+1 day'))
            if((int)$d->format('N')<=5)$dates[]=$d->format('Y-m-d');
        $this->store($owner,'2330',$dates);$this->store($owner,'2303',$dates);
        $r=$s->inspect($owner);$h=$r['feature_eligibility']['horizons'][5];
        self::assertSame(intdiv(count($dates)-21,5),$h['candidate_windows']);
        self::assertGreaterThan(0,$h['all_three_context_families_windows']);
        self::assertSame(0,$h['same_period_reported_accounting_basis_windows']);
        self::assertSame(0,$h['admitted_feature_windows']);self::assertSame(0,$h['admitted_total_return_labels']);
        self::assertSame(0,$h['eligible_training_windows']);self::assertSame('HOLD_FEATURE_ADMISSION',$r['feature_eligibility']['status']);
        self::assertSame($r,$s->inspect($owner));Http::assertNothingSent();$this->travelBack();
    }

    public function test_context_uses_strict_reported_release_date_and_macro_never_admitted():void{
        $owner=$this->owner();Http::preventStrayRequests();Http::fake();
        $s=app(\App\Services\TaiwanHistoricalResearchContext::class);
        self::assertSame('DISABLED',$s->inspect($owner)['status']);
        $before=$s->releaseContext('2009-10-09');
        self::assertCount(2,$before['records']);self::assertSame('2009-08-31',$before['records'][0]['period_end']);
        self::assertSame(1,$before['same_day_excluded']);
        $after=$s->releaseContext('2009-10-12');
        self::assertSame('2009-09-30',$after['records'][0]['period_end']);self::assertSame(28940,$after['records'][0]['revenue_twd_million']);
        $q=$s->releaseContext('2009-10-30');
        self::assertCount(3,$q['records']);
        $quarters=array_values(array_filter($q['records'],fn($r)=>$r['kind']==='QUARTER_RESULT'));
        self::assertSame(['UNCONSOLIDATED','CONSOLIDATED'],array_column($quarters,'basis'));
        self::assertFalse($q['cross_issuer_accounting_basis_compatible']);
        self::assertFalse($q['original_publication_vintage_verified']);
        self::assertSame('2009-09-30',array_values(array_filter($s->releaseContext('2009-11-10')['records'],fn($r)=>$r['kind']==='MONTHLY_REVENUE'))[0]['period_end']);
        self::assertSame('2009-10-31',array_values(array_filter($s->releaseContext('2009-11-11')['records'],fn($r)=>$r['kind']==='MONTHLY_REVENUE'))[0]['period_end']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        $dates=['2009-10-09','2009-10-12','2009-10-28','2009-10-29','2009-10-30'];
        $this->store($owner,'2330',$dates);$this->store($owner,'2303',$dates);
        DB::transaction(fn()=>app(\App\Services\ExtendedMarketHistory::class)->storeMacroObservation($owner,'FEDFUNDS',
            "observation_date,FEDFUNDS\n2009-10-01,0.12\n2009-11-01,0.12\n"));
        $r=$s->inspect($owner);
        self::assertSame('CONTEXT_COVERAGE_RESEARCH_ONLY',$r['status']);self::assertSame(5,$r['aligned_anchor_dates']);
        self::assertSame(2,$r['fundamental']['both_issuers_any_reported_release_context']);
        self::assertSame(5,$r['monetary_policy']['both_authorities_last_reviewed_decisions']);
        self::assertSame(0,$r['fundamental']['locally_observed_before_historical_anchor']);
        self::assertSame(1,$r['macro']['FEDFUNDS']['matching_anchor_dates_or_months']);
        self::assertSame(0,$r['macro']['FEDFUNDS']['eligible_historical_feature_dates']);
        self::assertSame('NO_LOCAL_SERIES',$r['macro']['DEXTAUS']['status']);
        self::assertFalse($r['model_training_admitted']);self::assertSame($r,$s->inspect($owner));
        $this->artisan('ii:historical-data taiwan-historical-context --user='.$owner)->assertExitCode(0);
        Http::assertNothingSent();$this->travelBack();
    }
    public function test_independent_panel_receipt_reuse_and_companion_only_change():void{
        $owner=$this->owner();Http::fake();app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        $f=app(\App\Services\TaiwanMatchedPanelFeedback::class);$depth=app(\App\Services\TaiwanDepthResearchFeedback::class);
        self::assertSame('MISSING_LOCAL_PAIR',$f->refresh($owner)['status']);
        $this->store($owner,'2330',['2009-10-01','2009-10-02']);
        $this->store($owner,'2303',['2009-10-01']);
        $this->artisan('ii:twse-research scheduled')->assertExitCode(0);
        $a=$f->status($owner);$d=$depth->status($owner);
        self::assertSame('CURRENT_PANEL_RECEIPT',$a['status']);self::assertSame('CURRENT_RESEARCH_RECEIPT',$d['status']);
        self::assertNotSame($a['receipt_id'],$d['receipt_id']);self::assertSame(1,$a['receipt']['panel']['shared_dates']);
        self::assertSame('UNCHANGED_PANEL_INPUT',$f->refresh($owner)['status']);
        $this->assertDatabaseCount(\App\Services\TaiwanDepthResearchFeedback::TABLE,2);
        $this->store($owner,'2303',['2009-10-01','2009-10-02']);
        self::assertSame('PANEL_RECEIPT_REQUIRED',$f->status($owner)['status']);
        $b=$f->refresh($owner);self::assertSame('PANEL_RECEIPT_STORED',$b['status']);
        self::assertSame(1,$b['receipt']['coverage_delta']['shared_dates_delta']);
        self::assertSame($a['receipt_id'],$b['receipt']['coverage_delta']['prior_receipt_id']);
        self::assertSame($d['receipt_id'],$depth->status($owner)['receipt_id']);
        self::assertFalse($b['predictive_admitted']);self::assertFalse($b['trading_authorized']);
        $this->assertDatabaseCount(\App\Services\TaiwanDepthResearchFeedback::TABLE,3);
        DB::table(\App\Services\TaiwanDepthResearchFeedback::TABLE)->where('id',$b['receipt_id'])->update(['payload'=>'{}']);
        self::assertSame('HOLD_RECEIPT_INTEGRITY',$f->status($owner)['status']);
        self::assertSame('HOLD_RECEIPT_INTEGRITY',$f->refresh($owner)['status']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',false);
        self::assertSame('DISABLED',$f->refresh($owner)['status']);
        Http::assertNothingSent();$this->travelBack();
    }
    public function test_missing_issuer_row_splits_original_sequence_and_never_compresses_it():void{
        $owner=$this->owner();Http::fake();$s=app(TaiwanMatchedHistoricalPanel::class);
        self::assertSame('DISABLED',$s->inspect($owner)['status']);
        app(GlobalResearchWarehouse::class)->watch($owner,'2303@XTAI',true);
        self::assertSame('MISSING_LOCAL_PAIR',$s->inspect($owner)['status']);
        $dates=[];
        for($d=new \DateTimeImmutable('2009-07-01');$d<new \DateTimeImmutable('2009-09-01');$d=$d->modify('+1 day'))
            if((int)$d->format('N')<=5)$dates[]=$d->format('Y-m-d');
        $this->store($owner,'2330',$dates);
        $this->store($owner,'2303',array_values(array_diff($dates,[$dates[20]])));
        $a=$s->inspect($owner);
        self::assertSame(count($dates)-1,$a['shared_dates']);self::assertSame(1,$a['left_only_dates']);
        self::assertSame(1,$a['breaks']['unpaired_date']);self::assertCount(2,$a['runs']);
        self::assertSame(0,$a['horizons'][5]['aligned_candidate_windows']);
        self::assertSame('INSUFFICIENT_DISTINCT_PEERS',$a['horizons'][5]['peer_model_status']);
        self::assertFalse($a['model_training_admitted']);self::assertNull($a['effective_sample_size']);
        $this->store($owner,'2303',$dates);
        $b=$s->inspect($owner);self::assertSame(count($dates),$b['shared_dates']);
        self::assertSame(count($dates),$b['largest_aligned_run']);
        self::assertSame(intdiv(count($dates)-21,5),$b['horizons'][5]['aligned_candidate_windows']);
        self::assertGreaterThan(0,$b['horizons'][5]['known_anchor_action_affected_windows']);
        self::assertSame([2009],$b['companion_reported_no_distribution_years']);
        self::assertFalse($b['companion_full_action_coverage_verified']);
        self::assertSame(0,$b['horizons'][5]['known_companion_action_affected_windows']);
        self::assertSame($b['horizons'][5]['known_anchor_action_affected_windows'],$b['horizons'][5]['known_either_action_affected_windows']);
        self::assertNotSame($a['input_sha256'],$b['input_sha256']);
        self::assertSame($b,$s->inspect($owner));self::assertFalse($b['price_basis_verified']);
        $this->store($owner,'2303',$dates,$dates[20]);
        $c=$s->inspect($owner);self::assertSame(1,$c['breaks']['nonpositive_volume']);
        self::assertSame(0,$c['horizons'][5]['aligned_candidate_windows']);
        $this->artisan('ii:historical-data taiwan-matched-panel --user='.$owner)->assertExitCode(0);
        DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2303','month'=>'2009-07'])->update(['source_sha256'=>str_repeat('0',64)]);
        self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner)['status']);
        Http::assertNothingSent();$this->travelBack();
    }
}
