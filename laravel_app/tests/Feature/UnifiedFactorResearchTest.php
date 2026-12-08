<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\FactorStatistics;
use App\Services\UnifiedFactorResearch;
use App\Services\PointInTimeFeatureStore;
use App\Services\GlobalResearchWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UnifiedFactorResearchTest extends TestCase {
 use RefreshDatabase;
 public function test_ties_redundancy_and_ic_primitives():void{
  $s=app(FactorStatistics::class);
  self::assertSame(['a'=>1.0,'b'=>2.5,'c'=>2.5,'d'=>4.0],$s->ranks(['a'=>1,'b'=>2,'c'=>2,'d'=>4]));
  self::assertSame(1.0,$s->spearman([1,2,3,4,5],[2,4,6,8,10]));
  self::assertSame(-1.0,$s->spearman([1,2,3,4,5],[5,4,3,2,1]));
  self::assertNull($s->spearman([1,1,1,1,1],[1,2,3,4,5]));
  self::assertNull($s->spearman([1,2,3],[3,2,1]));
  $r=$s->summarizeIc([0.2,-0.2,null,0.6]);
  self::assertSame(3,$r['periods']);self::assertEqualsWithDelta(0.2,$r['mean_ic'],1e-9);self::assertTrue($r['weak_sample']);
 }
 private function owner():User{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();return $u;
 }
 public function test_same_cutoff_factor_study_and_no_training_admission():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $codes=['2330','2317','2303','2454','2308'];
  for($i=0;$i<21;$i++){
   $day=(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Ymd');$rows=[];
   foreach($codes as $k=>$code){
    $close=100+($k+1)*$i;
    $rows[]=['Date'=>$day,'Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>(string)$close,'HighestPrice'=>(string)($close+1),'LowestPrice'=>(string)($close-1),'ClosingPrice'=>(string)$close,'TradeVolume'=>(string)(1000*($k+1))];
   }
   app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  }
  $this->travel(1)->days();$store=app(PointInTimeFeatureStore::class);$ids=[];
  foreach($codes as $code)$ids[]=$store->build($u->id,$code.'@XTAI','TWSE_DAILY','2025-01-01','2025-01-21','2025-02-02')['id'];
  $s=app(UnifiedFactorResearch::class);$r=$s->study($u->id,$ids);$g=reset($r['groups']);$by=array_column($r['rows'],null,'identity');
  self::assertSame(5,$g['members']);self::assertSame(0.0,$by['2330@XTAI']['percentiles']['momentum_20']);
  self::assertSame(100.0,$by['2308@XTAI']['percentiles']['momentum_20']);
  self::assertNull($by['2308@XTAI']['percentiles']['value']);
  self::assertSame('HOLD_REQUIRED_EVIDENCE',$g['factors']['value']['status']);
  self::assertNotEmpty(array_filter($g['correlations'],fn($p)=>$p['redundancy_review']));
  self::assertSame($r['study_sha256'],$s->study($u->id,array_reverse($ids))['study_sha256']);
  self::assertFalse($r['model_training_admitted']);self::assertNull($s->evaluationReadiness($u->id,$ids,[])['ic']);
  self::assertGreaterThan(0,$s->study($u->id,$ids,'domicile')['unclassified']);
  Http::assertNothingSent();
  $this->expectExceptionMessage('II_FACTOR_IDS');$s->study($u->id,[$ids[0],$ids[0]]);
 }
 public function test_legacy_snapshot_stays_readable_and_unknown_fields_are_null():void{
  $u=$this->owner();$s=app(PointInTimeFeatureStore::class);
  $p=$s->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-01-21','2025-02-02');
  $v=array_diff_key($p,array_flip(['id','snapshot_sha256','created_at','requests','country_context']));
  $v['contract']=PointInTimeFeatureStore::LEGACY_CONTRACT;
  unset($v['market']['values']['mean_close_times_volume_20'],$v['fundamental']['values']['revenue_growth_pct']);
  $raw=json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
  $id=DB::table('ii_pit_feature_snapshots')->insertGetId(['user_id'=>$u->id,'identity'=>$v['identity'],'decision_cutoff'=>$v['decision_cutoff'],'contract'=>$v['contract'],'snapshot_sha256'=>hash('sha256',$raw),'payload'=>$raw,'created_at'=>now('UTC')]);
  self::assertSame('II_PIT_FEATURE_V1',$s->read($u->id,$id)['contract']);
  $r=app(UnifiedFactorResearch::class)->study($u->id,[$id]);self::assertNull($r['rows'][0]['raw']['growth']);self::assertNull($r['rows'][0]['raw']['liquidity_proxy']);
 }

 public function test_pinned_comparison_retains_missing_markets_without_network():void{
  $u=$this->owner();$s=app(UnifiedFactorResearch::class);
  $r=$s->pinnedMarketComparison($u->id,'2020-01-01','2025-08-22','2025-12-01',['buy_bps'=>10,'sell_bps'=>30]);
  self::assertCount(5,$r['instruments']);
  foreach($r['instruments'] as $x)self::assertSame('MISSING_LOCAL_ARCHIVE_AT_CUTOFF',$x['status']);
  self::assertFalse($r['predictive_admitted']);self::assertFalse($r['total_return_verified']);Http::assertNothingSent();
 }
 public function test_pinned_replay_uses_common_matured_windows_and_local_currency_only():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedInstrumentReplay');
  $a=['identity'=>'AAPL@XNAS','currency'=>'USD','source_price_basis'=>'split_and_dividend_adjusted',
      'source_sha256'=>str_repeat('a',64),'source_blob'=>str_repeat('b',40),'source_commit'=>str_repeat('c',40),'rows'=>[]];
  $d=new \DateTimeImmutable('2023-01-02');
  while(count($a['rows'])<360){
   if((int)$d->format('N')<=5){$i=count($a['rows']);$p=100+$i*.15+sin($i/4)*3;$a['rows'][]=['date'=>$d->format('Y-m-d'),'open'=>$p,'close'=>$p,'volume'=>1000];}
   $d=$d->modify('+1 day');
  }
  $r=$m->invoke($s,$a,'2023-01-02','2025-01-01',['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame('EXPLORATORY_MATCHED_REPLAY',$r['status']);self::assertGreaterThan(0,$r['matched_matured_windows']);
  self::assertSame(0.0,$r['methods']['CASH']['compounded_price_proxy_net_pct']);
  foreach($r['methods'] as $v)self::assertSame($r['matched_matured_windows'],$v['resolved_windows']);
  self::assertSame($r['matched_matured_windows'],$r['methods']['ALWAYS']['trades']);
  self::assertSame($r['methods'],$r['resolved_only_diagnostics']['methods']);
  self::assertSame($r['matched_forecast_windows'],array_sum(array_column($r['annual_diagnostics']['years'],'forecast_windows')));
  self::assertSame([],$r['coverage_diagnostics']['long_gaps']);
  self::assertFalse($r['coverage_diagnostics']['calendar_verified']);
  self::assertSame('split_and_dividend_adjusted',$r['price_basis']);self::assertFalse($r['total_return_verified']);self::assertFalse($r['trading_authorized']);
 }

 public function test_pinned_diagnostics_keep_unknown_windows_out_of_all_resolved_only_methods():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedPolicyMetrics');
  $by=['a'=>['x'=>['momentum_20'=>1.0]],'b'=>['x'=>['momentum_20'=>-1.0]],'c'=>['x'=>['momentum_20'=>1.0]]];
  $sample=[['issue_sha256'=>'a','actual'=>2.0,'predictions'=>['MEAN'=>1.0,'TECH_RIDGE'=>1.0]],
      ['issue_sha256'=>'b','actual'=>-1.0,'predictions'=>['MEAN'=>1.0,'TECH_RIDGE'=>-1.0]],
      ['issue_sha256'=>'c','actual'=>null,'predictions'=>['MEAN'=>1.0,'TECH_RIDGE'=>1.0]]];
  $costs=['buy_bps'=>10,'sell_bps'=>30];
  $strict=$m->invoke($s,$sample,$by,$costs);
  self::assertNull($strict['ALWAYS']['compounded_price_proxy_net_pct']);
  self::assertSame(1,$strict['MOMENTUM']['unresolved_active']);
  self::assertSame(0,$strict['CONTRARIAN']['unresolved_active']);
  $resolved=$m->invoke($s,array_slice($sample,0,2),$by,$costs);
  foreach($resolved as $v){self::assertSame(2,$v['resolved_windows']);self::assertSame(0,$v['unresolved_active']);}
  self::assertSame(2,$resolved['ALWAYS']['trades']);self::assertSame(1,$resolved['MOMENTUM']['trades']);
  self::assertGreaterThan(0,$resolved['MOMENTUM']['compounded_price_proxy_net_pct']);
 }

 public function test_pinned_official_closures_are_scope_and_cutoff_bound_and_do_not_hide_conflicts():void{
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  $s=app(UnifiedFactorResearch::class);
  $e=new \ReflectionMethod($s,'pinnedClosureEvidence');$g=new \ReflectionMethod($s,'pinnedGapAllowed');
  $x=$e->invoke($s,'601318@XSHG',[],null);
  self::assertTrue($g->invoke($s,'2020-01-23','2020-02-03',$x['days']));
  self::assertTrue($g->invoke($s,'2024-02-08','2024-02-19',$x['days']));
  self::assertFalse($g->invoke($s,'2024-02-07','2024-02-19',$x['days']));
  self::assertFalse($g->invoke($s,'2024-02-08','2024-02-20',$x['days']));
  $past=$e->invoke($s,'601318@XSHG',[],'2026-12-07');
  self::assertFalse($past['available_at_cutoff']);self::assertFalse($g->invoke($s,'2024-02-08','2024-02-19',$past['days']));
  $conflict=$e->invoke($s,'601318@XSHG',[['date'=>'2024-02-12']],null);
  self::assertCount(1,$conflict['conflicts']);self::assertFalse($g->invoke($s,'2024-02-08','2024-02-19',$conflict['days']));
  $jp=$e->invoke($s,'7203@XTKS',[],null);
  self::assertTrue($g->invoke($s,'2019-04-26','2019-05-07',$jp['days']));
  self::assertFalse($g->invoke($s,'2024-02-08','2024-02-19',$jp['days']));
  $this->travelBack();
 }

 public function test_pinned_nontrading_exclusions_require_zero_volume_exact_mic_and_review_cutoff():void{
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedNonTradingRows');
  $rows=[['date'=>'2017-06-05','volume'=>0,'source_sha256'=>str_repeat('a',64)],
      ['date'=>'2017-10-03','volume'=>10],['date'=>'2017-06-06','volume'=>0]];
  $r=$m->invoke($s,'SAP@XETR',$rows,null);
  self::assertCount(1,$r['excluded']);self::assertSame('2017-06-05',$r['excluded'][0]['date']);
  self::assertCount(1,$r['conflicts']);self::assertSame('2017-10-03',$r['conflicts'][0]['date']);
  self::assertSame(array_slice($rows,1),$r['rows']);
  self::assertSame($rows,$m->invoke($s,'AAPL@XNAS',$rows,null)['rows']);
  self::assertSame($rows,$m->invoke($s,'SAP@XETR',$rows,'2026-12-07')['rows']);
  self::assertSame(array_slice($rows,1),$m->invoke($s,'SAP@XETR',$rows,'2026-12-08')['rows']);
  $hk=[['date'=>'2017-08-23','volume'=>0],['date'=>'2020-12-24','volume'=>0]];
  self::assertSame([$hk[1]],$m->invoke($s,'00700@XHKG',$hk,null)['rows']);
  $hk=[['date'=>'2016-08-02','volume'=>0],['date'=>'2017-08-23','volume'=>0],['date'=>'2020-12-24','volume'=>0]];
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 17:16:43','UTC'));
  self::assertSame($hk,$m->invoke($s,'00700@XHKG',$hk,null)['rows']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 17:16:44','UTC'));
  self::assertSame([$hk[0],$hk[2]],$m->invoke($s,'00700@XHKG',$hk,null)['rows']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 17:18:53','UTC'));
  self::assertSame([$hk[0],$hk[2]],$m->invoke($s,'00700@XHKG',$hk,null)['rows']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 17:18:54','UTC'));
  $v=$m->invoke($s,'00700@XHKG',$hk,null);
  self::assertSame([$hk[2]],$v['rows']);self::assertCount(2,$v['excluded']);
  self::assertSame(0,$v['deferred_evidence_count']);
  $this->travelBack();
 }

 public function test_pinned_adaptive_selector_uses_only_prior_matured_windows_and_holds_unknown_training():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedAdaptiveReplay');
  $common=[];$by=[];$d=new \DateTimeImmutable('2020-01-01');
  for($i=0;$i<44;$i++){
    $day=$d->modify('+'.($i*7).' days')->format('Y-m-d');
    $end=$d->modify('+'.($i*7+5).' days')->format('Y-m-d');
    $id=(string)$i;
    $common[]=['date'=>$day,'issue_sha256'=>$id,'actual'=>2.0,'predictions'=>['MEAN'=>1.0,'TECH_RIDGE'=>1.0]];
    $by[$id]=['date'=>$day,'end'=>$end,'mature_at'=>$end.' 23:59:59','x'=>['momentum_20'=>1.0]];
  }
  $cost=['buy_bps'=>10,'sell_bps'=>30];
  $v=$m->invoke($s,$common,$by,$cost);
  self::assertSame(40,$v['warmup_windows']);self::assertSame(4,$v['selection_ready_windows']);
  self::assertSame(4,$v['selection_counts']['ALWAYS']);self::assertSame(4,$v['strict']['adaptive']['trades']);
  self::assertSame($v['strict']['adaptive'],$v['strict']['fixed_comparators']['ALWAYS']);
  $changed=$common;$changed[43]['actual']=-50.0;
  $r=$m->invoke($s,$changed,$by,$cost);
  self::assertSame($v['selection_sha256'],$r['selection_sha256']);
  self::assertSame($v['risk_adjusted_challenger']['selection_sha256'],$r['risk_adjusted_challenger']['selection_sha256']);
  self::assertSame($v['strict']['adaptive'],$v['risk_adjusted_challenger']['strict']);
  self::assertNotSame($v['strict']['adaptive']['compounded_price_proxy_net_pct'],$r['strict']['adaptive']['compounded_price_proxy_net_pct']);
  $changed=$common;$changed[42]['actual']=null;$by['42']['mature_at']=null;
  $r=$m->invoke($s,$changed,$by,$cost);
  self::assertSame(1,$r['held_training_unknown_windows']);self::assertSame(3,$r['selection_ready_windows']);
  self::assertSame(1,$r['strict']['adaptive']['unresolved_active']);self::assertNull($r['strict']['adaptive']['compounded_price_proxy_net_pct']);
  self::assertSame(2,$r['resolved_only']['adaptive']['resolved_windows']);self::assertFalse($r['predictive_admitted']);
  self::assertSame(3,$r['risk_adjusted_challenger']['selection_ready_windows']);
  self::assertNull($r['risk_adjusted_challenger']['strict']['compounded_price_proxy_net_pct']);
 }
 public function test_risk_adjusted_challenger_penalizes_training_drawdown_and_preserves_cash_ties():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedAdaptiveReplay');
  $common=[];$by=[];$d=new \DateTimeImmutable('2020-01-01');
  for($i=0;$i<41;$i++){
    $day=$d->modify('+'.($i*7).' days')->format('Y-m-d');
    $end=$d->modify('+'.($i*7+5).' days')->format('Y-m-d');$id=(string)$i;
    $common[]=['date'=>$day,'issue_sha256'=>$id,'actual'=>$i===0?-20.0:($i===1?30.0:0.0),'predictions'=>['MEAN'=>1.0,'TECH_RIDGE'=>1.0]];
    $by[$id]=['date'=>$day,'end'=>$end,'mature_at'=>$end.' 23:59:59','x'=>['momentum_20'=>1.0]];
  }
  $v=$m->invoke($s,$common,$by,['buy_bps'=>0,'sell_bps'=>0]);
  self::assertSame('ALWAYS',$v['decision_examples'][0]['selected_policy']);
  $r=$v['risk_adjusted_challenger'];
  self::assertSame('CASH',$r['decision_examples'][0]['selected_policy']);
  self::assertGreaterThan(0,$r['decision_examples'][0]['training_max_log_drawdown']['ALWAYS']);
  self::assertSame(0,$r['strict']['trades']);self::assertSame(0.0,$r['strict']['compounded_price_proxy_net_pct']);
 }
 public function test_pinned_buy_hold_reference_uses_one_roundtrip_and_rejects_invalid_endpoint():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedBuyAndHoldReference');
  $rows=[['date'=>'2020-01-02','close'=>100.0,'volume'=>10,'source_sha256'=>'a'],
      ['date'=>'2020-01-03','close'=>80.0,'volume'=>10,'source_sha256'=>'a'],
      ['date'=>'2020-01-06','close'=>120.0,'volume'=>10,'source_sha256'=>'b']];
  $common=[['issue_sha256'=>'a']];$by=['a'=>['entry'=>'2020-01-02','end'=>'2020-01-06']];
  $v=$m->invoke($s,$rows,$common,$by,['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame('ENDPOINT_PRICE_PROXY_ONLY',$v['status']);
  self::assertEqualsWithDelta(100*(120*.997/(100*1.001)-1),$v['net_price_proxy_pct'],1e-10);
  self::assertEqualsWithDelta(20.0,$v['observed_close_drawdown_pct'],1e-10);
  self::assertFalse($v['total_return_verified']);$rows[2]['volume']=0;
  self::assertNull($m->invoke($s,$rows,$common,$by,['buy_bps'=>10,'sell_bps'=>30])['net_price_proxy_pct']);
 }

 public function test_fixed_horizons_preserve_default_panel_and_do_not_overlap_or_reduce_minimum():void{
  $s=app(UnifiedFactorResearch::class);$panel=new \ReflectionMethod($s,'historicalSecRows');
  $study=new \ReflectionMethod($s,'pinnedHorizonDiagnostics');
  $rows=[];$d=new \DateTimeImmutable('2020-01-01');
  while(count($rows)<1000){
   if((int)$d->format('N')<=5){$i=count($rows);$price=100+$i*.02+sin($i/7)*2;
    $rows[]=['date'=>$d->format('Y-m-d'),'close'=>$price,'volume'=>100,'source_sha256'=>str_repeat('a',64)];}
   $d=$d->modify('+1 day');
  }
  self::assertSame($panel->invoke($s,$rows,[]),$panel->invoke($s,$rows,[],[],5));
  foreach([10,20,60] as $h){
   $v=$panel->invoke($s,$rows,[],[],$h);
   self::assertSame(intdiv(979,$h),$v['candidate_windows']);
   self::assertSame($rows[21]['date'],$v['rows'][0]['entry']);self::assertSame($rows[20+$h]['date'],$v['rows'][0]['end']);
   self::assertSame($rows[21+$h]['date'],$v['rows'][1]['entry']);
   self::assertEqualsWithDelta(100*($rows[20+$h]['close']/$rows[21]['close']-1),$v['rows'][0]['y'],1e-10);
  }
  $v=$study->invoke($s,$rows,[],['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame([10,20,60],array_column($v['horizons'],'horizon_observations'));
  self::assertSame('EXPLORATORY_MATCHED_REPLAY',$v['horizons'][0]['status']);
  self::assertSame('INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',$v['horizons'][1]['status']);
  self::assertSame(0,$v['horizons'][2]['forecast_windows']);
  self::assertNull($v['horizons'][2]['strict_methods']['ALWAYS']['compounded_price_proxy_net_pct']);
  self::assertSame('INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',$v['horizons'][2]['status']);
  foreach($v['horizons'] as $h){
   self::assertSame(40,$h['minimum_training']);self::assertFalse($h['predictive_admitted']);
   self::assertSame($h['adaptive_diagnostics']['ready_windows'],$h['adaptive_diagnostics']['risk_adjusted_challenger']['selection_ready_windows']);
  }
  self::assertSame(0,$v['requests']);
 }

 public function test_untrained_horizon_diagnostics_do_not_relax_model_sample_and_preserve_cost_parity():void{
  $s=app(UnifiedFactorResearch::class);$panel=new \ReflectionMethod($s,'historicalSecRows');
  $study=new \ReflectionMethod($s,'pinnedUntrainedRules');
  $rows=[];$d=new \DateTimeImmutable('2020-01-01');
  while(count($rows)<1000){
   if((int)$d->format('N')<=5){$i=count($rows);$price=100+$i*.02+sin($i/7)*2;
    $rows[]=['date'=>$d->format('Y-m-d'),'close'=>$price,'volume'=>100,'source_sha256'=>str_repeat('a',64)];}
   $d=$d->modify('+1 day');
  }
  $v=$panel->invoke($s,$rows,[],[],60);
  $r=$study->invoke($s,$v,$rows,60,['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame('INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',$r['status']);
  self::assertSame(16,$r['matured_windows']);
  self::assertSame(4881,$r['sample_capacity']['optimistic_min_observations_fitted']);
  self::assertSame(7341,$r['sample_capacity']['optimistic_min_observations_adaptive']);
  self::assertSame(3881,$r['sample_capacity']['optimistic_additional_observations_fitted']);
  foreach($r['cost_scenarios'] as $scenario){
   self::assertSame(['CASH','ALWAYS','MOMENTUM','CONTRARIAN'],array_keys($scenario['strict_methods']));
   self::assertSame(16,$scenario['strict_methods']['ALWAYS']['trades']);
   self::assertSame(0.0,$scenario['strict_methods']['CASH']['compounded_price_proxy_net_pct']);
  }
  self::assertGreaterThan($r['cost_scenarios']['STRESS_PLUS_25_BPS_EACH']['strict_methods']['ALWAYS']['compounded_price_proxy_net_pct'],
    $r['cost_scenarios']['CONFIGURED']['strict_methods']['ALWAYS']['compounded_price_proxy_net_pct']);
  $v['rows'][0]['y']=null;
  $r=$study->invoke($s,$v,$rows,60,['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame(1,$r['unknown_outcome_windows']);
  self::assertNull($r['cost_scenarios']['CONFIGURED']['strict_methods']['ALWAYS']['compounded_price_proxy_net_pct']);
  self::assertSame(15,$r['cost_scenarios']['CONFIGURED']['resolved_only_methods']['ALWAYS']['trades']);
  self::assertFalse($r['predictive_admitted']);
  self::assertTrue($study->invoke($s,$v,$rows,60,['buy_bps'=>990,'sell_bps'=>30])['stress_omitted_at_cost_limit']);
 }

 public function test_peer_panel_excludes_target_and_future_outcomes_and_separates_price_basis():void{
  $s=app(UnifiedFactorResearch::class);$m=new \ReflectionMethod($s,'pinnedPeerPanel');
  $panels=[];$d=new \DateTimeImmutable('2020-01-01');
  foreach(['A','B','C','D','RAW'] as $id){
   $rows=[];
   for($i=0;$i<24;$i++){
    $day=$d->modify('+'.($i*70).' days')->format('Y-m-d');
    $end=$d->modify('+'.($i*70+60).' days')->format('Y-m-d');
    $rows[]=['date'=>$day,'entry'=>$day,'end'=>$end,'mature_at'=>$end.' 23:59:59',
        'feature_start'=>$d->modify('+'.($i*70-20).' days')->format('Y-m-d'),
        'issue_sha256'=>$id.':'.$i,'x'=>['momentum_5'=>sin($i),'momentum_20'=>cos($i),'volatility_20'=>1.0+$i/100],
        'y'=>1.0+sin($i)];
   }
   $panels[$id]=['basis'=>$id==='RAW'?'raw':'adjusted','rows'=>$rows,'source_sha256'=>str_repeat('a',64),'candidate_windows'=>24];
  }
  $cost=['buy_bps'=>10,'sell_bps'=>30];
  $r=$m->invoke($s,$panels,60,$cost);
  self::assertSame('INSUFFICIENT_SAME_BASIS_PEERS',$r['instruments']['RAW']['status']);
  $a=$r['instruments']['A'];self::assertGreaterThan(0,$a['matured_windows']);
  self::assertSame('INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',$a['status']);
  foreach($a['audit_examples'] as $v){
   self::assertSame(['B','C','D'],$v['training_issuers']);
   self::assertLessThan($v['date'].' 00:00:00',$v['last_mature_at']);
   self::assertGreaterThanOrEqual(12,$v['disjoint_calendar_intervals']);
  }
  $changed=$panels;$changed['A']['rows'][23]['y']=99.0;
  self::assertSame($a['audit_sha256'],$m->invoke($s,$changed,60,$cost)['instruments']['A']['audit_sha256']);
  $changed=$panels;$changed['B']['rows'][23]['y']=99.0;
  self::assertSame($a['audit_sha256'],$m->invoke($s,$changed,60,$cost)['instruments']['A']['audit_sha256']);
  self::assertFalse($r['independence_verified']);self::assertNull($r['effective_sample_size']);self::assertFalse($r['predictive_admitted']);
  $purged=$m->invoke($s,$panels,60,$cost,true);
  $pa=$purged['instruments']['A'];
  self::assertGreaterThan(0,$pa['matured_windows']);
  self::assertLessThanOrEqual($a['forecast_windows'],$pa['forecast_windows']);
  foreach($pa['audit_examples'] as $v){
   self::assertLessThan($v['training_cutoff_exclusive'].' 00:00:00',$v['last_mature_at']);
   self::assertLessThan($v['date'],$v['training_cutoff_exclusive']);
  }
  // The immediately preceding peer outcome is before the target anchor
  // but inside its 20-observation feature window. Changing it cannot
  // change the final purged forecast, while the baseline is affected.
  $changed=$panels;$changed['B']['rows'][22]['y']=99.0;
  $rp=$m->invoke($s,$changed,60,$cost,true)['instruments']['A'];
  self::assertSame($pa['audit_examples'][2]['predictions'],$rp['audit_examples'][2]['predictions']);
  self::assertNotSame($a['audit_examples'][2]['predictions'],$m->invoke($s,$changed,60,$cost)['instruments']['A']['audit_examples'][2]['predictions']);
  self::assertSame('INSUFFICIENT_SAME_BASIS_PEERS',$purged['instruments']['RAW']['status']);
  self::assertNull($purged['calendar_cluster_diagnostics']['effective_sample_size']);
  self::assertSame(['adjusted'],array_keys($purged['calendar_cluster_diagnostics']['basis_groups']));
  $baseRows=[];$purgedRows=[];
  $m->invokeArgs($s,[$panels,60,$cost,false,&$baseRows]);
  $m->invokeArgs($s,[$panels,60,$cost,true,&$purgedRows]);
  $cmp=(new \ReflectionMethod($s,'matchedPeerChronology'))->invoke($s,$baseRows,$purgedRows);
  self::assertSame(count($purgedRows),$cmp['matched_windows']);
  self::assertSame(count($baseRows)-count($purgedRows),$cmp['baseline_only_windows']);
  self::assertGreaterThan(0,$cmp['matched_windows']);
  self::assertEqualsWithDelta(0,$cmp['instruments']['A']['metrics']['ZERO']['anchor_minus_purged_mae_pp'],1e-12);
  self::assertFalse($cmp['predictive_admitted']);
 }
}
