<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\PointInTimeFeatureStore;
use App\Services\ProspectiveValidationProtocol;
use App\Services\ShadowResearchContinuity;
use App\Services\ShadowOutcomeLedger;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class ShadowResearchContinuityTest extends TestCase{
 use RefreshDatabase;
 private function daily(int $owner,string $date,int $price):void{
  $rows=[];
  foreach(['2330','2317'] as $code)$rows[]=['Date'=>str_replace('-','',$date),'Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>(string)$price,'HighestPrice'=>(string)($price+1),'LowestPrice'=>(string)($price-1),'ClosingPrice'=>(string)$price,'TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($owner,json_encode($rows,JSON_THROW_ON_ERROR));
 }
 public function test_opt_in_current_pair_and_exact_outcome_no_forecasts_or_backdating():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);$owner=$u->id;
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$owner,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $src=\App\Services\FinMindDividendHistory::class;
  $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
  $div=['date'=>'2025-02-10','stock_id'=>'2330','year'=>'113年','CashEarningsDistribution'=>4,'CashStatutorySurplus'=>0,
      'CashExDividendTradingDate'=>'2025-02-07','CashDividendPaymentDate'=>'2025-03-01','StockEarningsDistribution'=>0,'StockStatutorySurplus'=>0,
      'StockExDividendTradingDate'=>'','AnnouncementDate'=>'2025-01-01','AnnouncementTime'=>'15:00:00'];
  $raw=json_encode(['status'=>200,'data'=>[$div,array_replace($div,['date'=>'2025-02-06','CashExDividendTradingDate'=>'2025-02-05','CashEarningsDistribution'=>2])]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  Http::preventStrayRequests();Http::fake([$src::spec('2330')['url']=>Http::response($raw)]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 12:00:00','UTC'));
  for($i=0;$i<21;$i++)$this->daily($owner,(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Y-m-d'),100+$i);
  $this->travel(1)->days();$store=app(PointInTimeFeatureStore::class);
  $pair=fn($to,$day)=>array_map(fn($code)=>$store->build($owner,$code.'@XTAI','TWSE_DAILY','2025-01-01',$to,$day),['2330','2317']);
  [$a,$b]=$pair('2025-01-21','2025-02-02');
  $p=app(ProspectiveValidationProtocol::class)->register($owner,$a['id'],$b['id'],'2025-02-04','2025-03-06');$id=$p['id'];
  DB::table('ii_twse_research_plans')->insert(['user_id'=>$owner,'target'=>'2330@XTAI','proxy'=>'2317@XTAI','enabled'=>true,'created_at'=>now(),'updated_at'=>now()]);
  $s=app(ShadowResearchContinuity::class);self::assertSame('DISABLED',$s->tick($owner,$id)['status']);
  $s->configure($owner,$id,true);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-03 12:00:00','UTC'));
  $this->daily($owner,'2025-02-03',120);
  $this->travel(1)->days();[$x,$y]=$pair('2025-02-03','2025-02-04');
  $this->artisan('ii:shadow-continuity',['action'=>'scheduled'])->assertSuccessful();
  $r=app(ShadowOutcomeLedger::class)->report($owner,$id);
  self::assertSame(1,$r['issued']);self::assertSame('2025-02-11',$r['issues'][0]['planned_outcome_date']);
  self::assertSame(1,$r['paired_context_issues']);
  self::assertCount(2,$r['issues'][0]['research_contexts']);
  self::assertSame($x['id'],$r['issues'][0]['research_contexts'][0]['snapshot_id']);
  self::assertSame($y['id'],$r['issues'][0]['research_contexts'][1]['snapshot_id']);
  self::assertNull($r['issues'][0]['forecast']);self::assertSame(0,$r['actual_forecasts']);
  self::assertNull($s->tick($owner,$id)['issued_id']);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-11 12:00:00','UTC'));
  $this->daily($owner,'2025-02-05',125);
  $this->daily($owner,'2025-02-11',132);
  self::assertSame(0,$s->tick($owner,$id)['matured']);
  $this->travel(1)->days();$v=$s->tick($owner,$id);
  self::assertSame(1,$v['matured']);self::assertSame(0,$v['pending']);self::assertFalse($v['learning_authorized']);
  $r=app(ShadowOutcomeLedger::class)->report($owner,$id);self::assertSame(10.0,$r['outcomes'][0]['raw_close_change_pct']);
  self::assertSame(1,$r['paired_price_outcomes']);
  self::assertSame(10.0,$r['outcomes'][0]['benchmark_raw_close_change_pct']);
  self::assertSame(0.0,$r['outcomes'][0]['raw_excess_change_pp']);
  self::assertDatabaseCount('ii_pit_outcome_labels',2);
  $replay=app(\App\Services\UnifiedFactorResearch::class)->prospectiveRegression($owner,$id);
  self::assertSame('INSUFFICIENT_MATURED_MATCHED_SAMPLE',$replay['status']);
  self::assertSame(1,$replay['nonoverlapping_issue_rows']);
  self::assertSame(0,$replay['families']['FULL']['predictions']);
  self::assertFalse($replay['predictive_admitted']);
  $costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>10];
  $f=app(\App\Services\UnifiedFactorResearch::class);
  $prior=$f->prospectiveProfit($owner,$id,'2025-02-12',$costs);
  self::assertSame('PENDING_OUTCOME_AT_CUTOFF',$prior['rows'][0]['status']);
  $this->travel(1)->days();
  $profit=$f->prospectiveProfit($owner,$id,'2025-02-13',$costs);
  $win=$profit['rows'][0];
  self::assertSame('2025-02-05',$win['target']['entry']['date']);
  self::assertEqualsWithDelta(100*(132*.997/(125*1.001)-1),$win['target']['price_only_net_pct'],1e-10);
  self::assertSame('MISSING_LOCAL_DIVIDEND_HISTORY',$win['target']['dividend_status']);
  self::assertNull($win['target']['conditional_net_pct']);
  self::assertEqualsWithDelta(0,$win['matched_price_net_excess_pp'],1e-10);
  self::assertSame(1,$profit['summary']['matched_price_net_excess_pp']['count']);
  self::assertFalse($profit['total_return_verified']);
  self::assertNull($r['mae']);self::assertSame('NOT_MEASURABLE_NO_ADMITTED_PREDICTIONS',$r['drift']);
  self::assertSame([],$s->tick($owner,$id)['matured_ids']);
  $s->configure($owner,$id,false);self::assertSame('DISABLED',$s->enrollLocalResearch($owner,$id)['status']);self::assertSame('DISABLED',$s->tick($owner,$id)['status']);
  self::assertDatabaseCount('ii_shadow_decision_events',2);Http::assertNothingSent();
  self::assertSame('STORED',app(\App\Services\ExtendedMarketHistory::class)->acquire($owner,$src::SOURCE,'2330')['status']);
  // The dividend archive arrives after the price outcome. The prior
  // cutoff still excludes it, and the original label remains immutable.
  self::assertSame('MISSING_LOCAL_DIVIDEND_HISTORY',$f->prospectiveProfit($owner,$id,'2025-02-13',$costs)['rows'][0]['target']['dividend_status']);
  $this->travel(1)->days();
  $after=$f->prospectiveProfit($owner,$id,'2025-02-14',$costs);
  $target=$after['rows'][0]['target'];
  self::assertSame('CONDITIONAL_REPORTED_CASH_SCENARIO',$target['status']);
  self::assertSame(4.0,$target['reported_cash_per_share']); // entry ex-date is ineligible
  self::assertCount(1,$target['dividend_events']);
  self::assertSame(hash('sha256',$raw),$target['dividend_source_sha256']);
  self::assertEqualsWithDelta(100*(132*.997+4*.9-125*1.001)/(125*1.001),$target['conditional_net_pct'],1e-10);
  self::assertNull($after['rows'][0]['matched_conditional_cash_net_excess_pp']);
  self::assertSame($win['target']['label_sha256'],$target['label_sha256']);
  self::assertFalse($target['payment_verified']);self::assertFalse($target['total_return_verified']);
  self::assertDatabaseCount('ii_shadow_decision_events',2);
  Http::assertSentCount(1);$this->travelBack();
 }

 public function test_factor_coverage_does_not_require_etf_fundamentals_or_assume_zero_dividend():void{
    $s=app(\App\Services\UnifiedFactorResearch::class);
    $m=new \ReflectionMethod($s,'pairedFeatures');
    $a=['decision_cutoff'=>'2025-02-04','twse_reported_factors'=>['status'=>'SOURCE_REPORTED_FACTORS_RESEARCH_ONLY',
        'values'=>['twse_operating_margin_pct'=>20,'twse_month_revenue_yoy_pct'=>15],
        'periods'=>['twse_operating_margin_pct'=>'2024-Q4','twse_month_revenue_yoy_pct'=>'2025-01']],
        'dividend_announcement_context'=>['status'=>'NO_MATCH_IN_CURRENT_SNAPSHOT','observed_at'=>'2025-02-03 12:00:00','source_sha256'=>str_repeat('a',64),'events'=>[]]];
    $v=$m->invoke($s,$a,[],'2025-02-11');
    self::assertSame(20.0,$v['target_margin']);self::assertSame(15.0,$v['target_revenue_yoy']);
    self::assertNull($v['margin_gap']);self::assertNull($v['announced_cash_ratio']);
    self::assertSame(0.0,$v['cash_notice_in_horizon']);
    $a['dividend_announcement_context']['events']=[['ex_date_reported'=>'2025-02-07','status'=>'CASH_NOTICE_ONLY','cash_per_share_reported'=>2,'gross_cash_to_reference_price_pct'=>2.0]];
    $a['dividend_announcement_context']['status']='REPORTED_EX_DATE_CALENDAR';
    self::assertSame(1.0,$m->invoke($s,$a,[],'2025-02-11')['cash_notice_in_horizon']);
    $a['dividend_announcement_context']['observed_at']='2025-01-01 12:00:00';
    self::assertNull($m->invoke($s,$a,[],'2025-02-11')['cash_notice_in_horizon']);
 }
 public function test_regularized_multivariate_solver_and_matched_maturity_replay():void{
    $s=app(\App\Services\UnifiedFactorResearch::class);
    $fit=new \ReflectionMethod($s,'regression');$rows=[];
    for($i=0;$i<48;$i++){
        $a=($i%4)-1.5;$b=(intdiv($i,4)%4)-1.5;
        $rows[]=['x'=>['a'=>$a,'b'=>$b,'duplicate'=>$a],'y'=>2+3*$a-4*$b];
    }
    $x=['a'=>1.0,'b'=>.5,'duplicate'=>1.0];
    self::assertEqualsWithDelta(3.0,$fit->invoke($s,$rows,['a','b'],$x,0.0),1e-10);
    self::assertEqualsWithDelta(2.8,$fit->invoke($s,$rows,['a','b'],$x,.25),1e-10);
    self::assertNull($fit->invoke($s,$rows,['a','duplicate'],$x,0.0));
    self::assertNotNull($fit->invoke($s,$rows,['a','duplicate'],$x,.25));
    $replay=new \ReflectionMethod($s,'replayFamily');$sample=[];
    for($i=0;$i<44;$i++){
        $d=(new \DateTimeImmutable('2024-01-01'))->modify('+'.($i*10).' days');
        $a=$i%3-1;$b=$i%5-2;$v=$i%7-3;$g=$i%11-5;
        $sample[]=['date'=>$d->format('Y-m-d'),'end'=>$d->modify('+7 days')->format('Y-m-d'),
            'mature_at'=>$d->modify('+8 days')->format('Y-m-d').' 12:00:00','issue_sha256'=>hash('sha256',(string)$i),
            'x'=>['momentum_5_gap'=>$a,'momentum_20_gap'=>$b,'volatility_gap'=>$v,'margin_gap'=>$g],'y'=>2*$a+3*$g];
    }
    // One label arrives too late for the last prediction; one factor absent.
    $sample[0]['mature_at']='2026-01-01 12:00:00';$sample[1]['x']['margin_gap']=null;
    $v=$replay->invoke($s,$sample,['margin_gap']);
    self::assertSame(43,$v['complete_feature_rows']);
    self::assertSame(2,$v['predictions']);
    self::assertSame(2,$v['matched_ablation']['RIDGE']['n']);
    self::assertGreaterThan(0,$v['matched_ablation']['RIDGE']['mae_improvement_pp']);
    self::assertSame(40,$v['records'][0]['train_count']);
    self::assertLessThan($v['records'][0]['date'].' 00:00:00',$v['records'][0]['last_mature_at']);
 }
}
