<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,HistoricalDepthPlanner,TwseBulkBackfill,TwseResearchContinuity,ZeroCostAcquisitionPolicy};
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanHistoricalDepthBackfillTest extends TestCase
{
 use RefreshDatabase;
 private function setupOwner():int{
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $rows=[];foreach(['2330','0050','2303'] as $code)$rows[]=['Date'=>'20261208','Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000'];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  return $u->id;
 }
 private function receipt(int $owner,string $month,bool $corrupt=false):void{
  $raw=json_encode(['status'=>200,'data'=>[['date'=>$month.'-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],JSON_THROW_ON_ERROR);
  DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$owner,'code'=>'2330','month'=>$month,'status'=>'STORED',
   'raw_base64'=>base64_encode($raw),'source_sha256'=>$corrupt?str_repeat('0',64):hash('sha256',$raw),
   'source_url'=>FinMindHistoryFallback::monthlyUrl('2330',$month),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'observations'=>1,'updated_at'=>now('UTC')->subDay()]);
 }
 public function test_combined_distribution_mark_uses_exact_observed_pair_and_explicit_costs():void{
  $owner=$this->setupOwner();Http::preventStrayRequests();Http::fake();
  $s=app(\App\Services\TaiwanReviewedDistributionScenario::class);$costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>0];
  self::assertSame('MISSING_LOCAL_ARCHIVE',$s->inspect($owner,$costs)['status']);
  $store=function(array $rows)use($owner){
   $raw=json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR);
   DB::table('ii_finmind_history_receipts')->updateOrInsert(['user_id'=>$owner,'code'=>'2330','month'=>'2009-07'],[
    'status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),
    'source_url'=>FinMindHistoryFallback::monthlyUrl('2330','2009-07'),'rights_reference'=>FinMindHistoryFallback::RIGHTS,
    'observations'=>count($rows),'updated_at'=>now('UTC')->subDay()]);
  };
  $a=['date'=>'2009-07-14','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>100,'Trading_Volume'=>1000];
  $b=['date'=>'2009-07-15','stock_id'=>'2330','open'=>96,'max'=>100,'min'=>95,'close'=>96,'Trading_Volume'=>1000];
  $store([$b]);self::assertSame('HOLD_EVENT_OBSERVED_DATE_PAIR',$s->inspect($owner,$costs)['status']);
  // The live runner was still Dec8 UTC while the local review was Dec9 WIB.
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 21:41:01','UTC'));
  $store([$a,$b]);$r=$s->inspect($owner,$costs);
  self::assertSame('2026-12-08',$r['date_reviewed_on']);
  self::assertSame('CONDITIONAL_COMBINED_DISTRIBUTION_MARK_CALCULATED',$r['status']);
  self::assertSame('2009-08-11',$r['reported_distribution_date']);
  self::assertEqualsWithDelta(-4,$r['result']['price_only_change_pct'],1e-12);
  $q=1.00499982072;$d=2.99989241;
  self::assertEqualsWithDelta(100*(96*$q+$d-100)/100,$r['result']['gross_entitlement_mark_change_pct'],1e-10);
  self::assertEqualsWithDelta(100*(96*$q*.997+$d-100.1)/100.1,$r['result']['hypothetical_net_equivalent_mark_change_pct'],1e-10);
  self::assertEqualsWithDelta((100-$d)/$q,$r['result']['theoretical_ex_right_reference_before_tick_rounding'],1e-10);
  self::assertEqualsWithDelta(100*(96*.997-100.1)/100.1,$r['result']['cost_matched_price_only_net_change_pct'],1e-10);
  self::assertEqualsWithDelta(100*(96*.997*($q-1)+$d)/100.1,$r['result']['conditional_entitlement_increment_pp'],1e-10);
  self::assertEqualsWithDelta(100.1/.997,$r['result']['price_only_break_even_exit_close'],1e-10);
  self::assertEqualsWithDelta((100.1-$d)/($q*.997),$r['result']['conditional_entitlement_break_even_exit_close'],1e-10);
  $taxed=$s->inspect($owner,['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>20]);
  self::assertEqualsWithDelta((100.1-$d*.8)/($q*.997),$taxed['result']['conditional_entitlement_break_even_exit_close'],1e-10);
  self::assertEqualsWithDelta($r['result']['cost_matched_price_only_net_change_pct'],$taxed['result']['cost_matched_price_only_net_change_pct'],1e-10);
  self::assertNotSame($r['report_sha256'],$taxed['report_sha256']);
  self::assertFalse($r['result']['cash_or_stock_received_on_ex_date_assumed']);self::assertFalse($r['stock_delivery_verified']);
  self::assertFalse($r['price_basis_verified']);self::assertFalse($r['total_return_verified']);self::assertFalse($r['predictive_admitted']);
  self::assertSame($r,$s->inspect($owner,$costs));
  $this->artisan('ii:historical-data taiwan-distribution-scenario --user='.$owner.' --buy-bps=10 --sell-bps=30 --dividend-tax-pct=0')->assertExitCode(0);
  $b['Trading_Volume']=0;$store([$a,$b]);self::assertSame('HOLD_EVENT_OBSERVED_DATE_PAIR',$s->inspect($owner,$costs)['status']);
  DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2330','month'=>'2009-07'])->update(['source_sha256'=>str_repeat('0',64)]);
  self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner,$costs)['status']);
  Http::assertNothingSent();$this->travelBack();
 }
 public function test_exact_distribution_reference_reuses_archive_and_preserves_basis_uncertainty():void{
  $owner=$this->setupOwner();
  app()->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $class=\App\Services\FinMindDistributionReference::class;$source=$class::SOURCE;$id=$class::ID;$url=$class::spec($id)['url'];
  $s=app($class);$archive=app(\App\Services\ExtendedMarketHistory::class);
  $event=['date'=>'2009-07-15','stock_id'=>'2330','before_price'=>100,'after_price'=>96.5,
    'stock_and_cache_dividend'=>3.5,'stock_or_cache_dividend'=>'權息','max_price'=>103,
    'min_price'=>90,'open_price'=>96.5,'reference_price'=>96.5];
  $raw=json_encode(['status'=>200,'data'=>[$event]],JSON_THROW_ON_ERROR);
  Http::preventStrayRequests();Http::fake([$url=>Http::response($raw,200)]);
  self::assertSame('MISSING_LOCAL_REFERENCE',$s->inspect($owner)['status']);
  $a=$archive->acquire($owner,$source,$id);self::assertSame('STORED',$a['status']);
  self::assertSame(1,$a['requests']);self::assertSame(1,$a['observations']);
  self::assertSame('COOLDOWN',\App\Services\FinMindDatedRecovery::providerStop());
  $r=$s->inspect($owner,100.0,96.51);
  self::assertSame('REPORTED_PREVIOUS_CLOSE_AGREES_NOT_BASIS_CERTIFIED',$r['status']);
  self::assertSame(0.0,$r['previous_close_difference']);
  self::assertEqualsWithDelta(-.01,$r['reference_minus_unrounded_formula'],1e-10);
  self::assertFalse($r['reference_is_traded_close']);self::assertFalse($r['price_basis_verified']);
  self::assertSame('HOLD_REPORTED_PREVIOUS_CLOSE_DIFFERENCE',$s->inspect($owner,99.0,96.51)['status']);
  self::assertNull($archive->read($owner,$source,$id,'2026-12-09'));
  $reuse=$archive->acquire($owner,$source,$id);self::assertSame('ALREADY_STORED',$reuse['status']);self::assertSame(0,$reuse['requests']);
  foreach([$url.'&token=x',str_replace('2330','2303',$url),str_replace('2009-07-15','2009-07-16',$url)] as $bad){
   try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$bad));self::fail('unqualified reference URL');}
   catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  }
  $bad=$event;$bad['date']='2009-07-16';
  try{$class::normalize($id,json_encode(['status'=>200,'data'=>[$bad]],JSON_THROW_ON_ERROR));self::fail('wrong event');}
  catch(\RuntimeException $e){self::assertSame('II_FINMIND_REFERENCE_IDENTITY_DATE',$e->getMessage());}
  DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$id])->update(['source_url'=>$url.'&unexpected=1']);
  self::assertSame('HOLD_REFERENCE_INTEGRITY',$s->inspect($owner)['status']);
  Http::assertSentCount(1);$this->travelBack();
 }
 public function test_distribution_acquisition_lease_and_terminal_archive_read_are_distinct():void{
  $owner=$this->setupOwner();
  app()->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $bulk=app(TwseBulkBackfill::class);$research=app(TwseResearchContinuity::class);
  $bulk->enable($owner,true);$research->enable($owner,'2330@XTAI','0050@XTAI');
  $key=['user_id'=>$owner,'code'=>'2330','month'=>'2009-07'];
  DB::table('ii_twse_bulk_jobs')->insert($key+['status'=>'RUNNING','updated_at'=>now('UTC')]);
  $url=FinMindHistoryFallback::monthlyUrl('2330','2009-07');
  $a=['date'=>'2009-07-14','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>100,'Trading_Volume'=>1000];
  $b=['date'=>'2009-07-15','stock_id'=>'2330','open'=>96,'max'=>100,'min'=>95,'close'=>96,'Trading_Volume'=>1000];
  Http::preventStrayRequests();Http::fake([$url=>Http::response(['status'=>200,'data'=>[$a,$b]],200)]);
  $fm=app(FinMindHistoryFallback::class);
  $first=$fm->run($owner,'2330','2009-07');
  self::assertSame('STORED',$first['status']);self::assertSame(1,$first['requests']);
  $reuse=$fm->run($owner,'2330','2009-07');
  self::assertSame('ALREADY_STORED',$reuse['status']);self::assertSame(0,$reuse['requests']);
  self::assertSame($first['observations'],$reuse['observations']);
  DB::table('ii_twse_bulk_jobs')->where($key)->update(['status'=>'ALTERNATIVE_STORED','updated_at'=>now('UTC')]);
  try{$fm->run($owner,'2330','2009-07');self::fail('terminal job must not authorize acquisition');}
  catch(\InvalidArgumentException $e){self::assertSame('II_FINMIND_SCOPE',$e->getMessage());}
  try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));self::fail('terminal transport not authorized');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  $research->disable($owner);$bulk->enable($owner,false);
  $reader=app(\App\Services\TaiwanLocalHistory::class);
  $local=$reader->currentFinMind($owner,'2330','2009-07-01','2009-07-31');
  $costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>0];
  $s=app(\App\Services\TaiwanReviewedDistributionScenario::class);$r=$s->inspect($owner,$costs);
  self::assertSame('CONDITIONAL_COMBINED_DISTRIBUTION_MARK_CALCULATED',$r['status']);
  self::assertSame($first['observations'],count($local['rows']));
  self::assertSame(array_values(array_unique(array_column($local['rows'],'source_sha256'))),$r['source_hashes']);
  self::assertSame($r,$s->inspect($owner,$costs));self::assertSame(0,$r['requests']);
  self::assertFalse($r['total_return_verified']);self::assertFalse($r['trading_authorized']);
  self::assertSame(2,count($reader->read($owner,'2330',true)['provider_series']['FINMIND']));
  DB::table('ii_finmind_history_receipts')->where($key)->update(['source_url'=>$url.'&unexpected=1']);
  $partial=$reader->read($owner,'2330',true,true);
  self::assertSame('II_FINMIND_READ_INTEGRITY',$partial['provider_errors']['FINMIND']);
  self::assertSame([],$partial['provider_series']['FINMIND']);
  self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner,$costs)['status']);
  Http::assertSentCount(1);$this->travelBack();
 }
 public function test_scheduled_feedback_reuses_exact_manifest_and_records_coverage_change():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);
  $f=app(\App\Services\TaiwanDepthResearchFeedback::class);
  Http::preventStrayRequests();Http::fake();
  self::assertSame('DISABLED',$f->refresh($owner)['status']);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  self::assertSame('MISSING_LOCAL_ARCHIVE',$f->refresh($owner)['status']);
  $this->receipt($owner,'2009-12');
  self::assertSame('RESEARCH_RECALCULATION_REQUIRED',$f->status($owner)['status']);
  $this->artisan('ii:twse-research scheduled')->assertExitCode(0);
  $a=$f->status($owner);
  self::assertSame('CURRENT_RESEARCH_RECEIPT',$a['status']);self::assertSame(1,$a['receipt']['observations']);
  self::assertNull($a['receipt']['coverage_delta']);
  self::assertCount(11,$a['receipt']['issuer_dividend_evidence']['known_event_dates']);
  self::assertSame($a['receipt']['scope']['issuer_dividend_manifest_sha256'],$a['receipt']['issuer_dividend_evidence']['manifest_sha256']);
  self::assertCount(4,$a['receipt']['known_action_window_diagnostics']);
  self::assertFalse($a['receipt']['issuer_dividend_evidence']['full_action_coverage_verified']);
  $this->travel(1)->minutes();
  $b=$f->refresh($owner);self::assertSame('UNCHANGED_RESEARCH_INPUT',$b['status']);
  self::assertSame($a['receipt_id'],$b['receipt_id']);self::assertFalse($b['replayed']);
  $this->assertDatabaseCount('ii_taiwan_depth_research_receipts',1);
  $this->receipt($owner,'2009-11');
  self::assertSame('RESEARCH_RECALCULATION_REQUIRED',$f->status($owner)['status']);
  $c=$f->refresh($owner);self::assertSame('RESEARCH_RECEIPT_STORED',$c['status']);self::assertTrue($c['replayed']);
  self::assertSame(2,$c['receipt']['observations']);
  self::assertSame(1,$c['receipt']['coverage_delta']['observations_delta']);
  self::assertSame(1,$c['receipt']['coverage_delta']['largest_run_observations_delta']);
  self::assertSame(-1,$c['receipt']['coverage_delta']['horizons'][60]['additional_observations_adaptive_delta']);
  self::assertSame($a['receipt_id'],$c['receipt']['coverage_delta']['prior_receipt_id']);
  self::assertFalse($c['predictive_admitted']);self::assertFalse($c['trading_authorized']);
  $this->assertDatabaseCount('ii_taiwan_depth_research_receipts',2);
  self::assertSame('MISSING_LOCAL_CALENDAR',$c['receipt']['scope']['research_calendar_reference']['status']);
  $calendar=\App\Services\FinMindTradingCalendar::class;
  $url=$calendar::spec($calendar::ID)['url'];
  Http::fake([$url=>Http::response(['status'=>200,'data'=>[['date'=>'2009-11-02'],['date'=>'2009-12-02']]],200)]);
  $aCal=app(\App\Services\ExtendedMarketHistory::class)->acquire($owner,$calendar::SOURCE,$calendar::ID);
  self::assertSame('STORED',$aCal['status']);
  self::assertSame('RESEARCH_RECALCULATION_REQUIRED',$f->status($owner)['status']);
  $new=$f->refresh($owner);
  self::assertSame('RESEARCH_RECEIPT_STORED',$new['status']);
  self::assertSame($aCal['source_sha256'],$new['receipt']['scope']['research_calendar_reference']['source_sha256']);
  self::assertNotSame($c['receipt']['research_input_sha256'],$new['receipt']['research_input_sha256']);
  self::assertSame('RETROSPECTIVE_SESSION_SCREEN_NOT_MODEL_ADMISSION',$new['receipt']['calendar_window_diagnostics'][5]['status']);
  $this->assertDatabaseCount('ii_taiwan_depth_research_receipts',3);
  self::assertSame('UNCHANGED_RESEARCH_INPUT',$f->refresh($owner)['status']);
  DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$calendar::SOURCE,'identity'=>$calendar::ID])->update(['source_url'=>$url.'&bad=1']);
  self::assertSame('HOLD_CALENDAR_REVIEW',$f->status($owner)['status']);
  self::assertSame('HOLD_CALENDAR_REVIEW',$f->refresh($owner)['status']);
  DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$calendar::SOURCE,'identity'=>$calendar::ID])->update(['source_url'=>$url]);
  $c=$new;
  DB::table('ii_taiwan_depth_research_receipts')->where('id',$c['receipt_id'])->update(['payload'=>'{}']);
  self::assertSame('HOLD_RECEIPT_INTEGRITY',$f->status($owner)['status']);
  self::assertSame('HOLD_RECEIPT_INTEGRITY',$f->refresh($owner)['status']);
  $this->assertDatabaseCount('ii_taiwan_depth_research_receipts',3);
  DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'month'=>'2009-11'])->update(['source_sha256'=>str_repeat('0',64)]);
  self::assertSame('HOLD_ARCHIVE_REVIEW',$f->refresh($owner)['status']);
  app(TwseResearchContinuity::class)->disable($owner);
  self::assertSame('DISABLED',$f->refresh($owner)['status']);
  Http::assertSentCount(1);$this->travelBack();
 }
 public function test_bounded_companion_matches_verified_anchor_and_respects_watchlist_removal():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);$w=app(GlobalResearchWarehouse::class);
  $c=app(\App\Services\TaiwanCompanionBackfill::class);$policy=new ZeroCostAcquisitionPolicy();
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12');$this->receipt($owner,'2008-12');
  self::assertSame('DISABLED',$c->plan($owner)['status']);
  $w->watch($owner,'2303@XTAI',true);
  self::assertSame('2009-12',$c->plan($owner)['next_month']);
  $url=FinMindHistoryFallback::monthlyUrl('2303','2009-12');
  try{$policy->assertAllowed(new Request('GET',$url));self::fail('unqueued companion');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  $q->seed($owner,'2026-08','2026-11',2,['2330','0050']);
  $q->seed($owner,'2024-12','2026-11',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->update(['status'=>'OFFICIAL_STORED']);
  Http::preventStrayRequests();Http::fake([$url=>Http::response(['status'=>200,'data'=>[
   ['date'=>'2009-12-02','stock_id'=>'2303','open'=>10,'max'=>11,'min'=>9,'close'=>10,'Trading_Volume'=>1000]
  ]],200)]);
  $r=$q->tick($owner);self::assertSame('2303',$r['code']);self::assertSame('2009-12',$r['month']);
  self::assertSame('ALTERNATIVE_STORED',$r['status']);self::assertSame(1,$r['requests']);
  $p=$c->plan($owner);self::assertSame(1,$p['paired_receipt_months']);self::assertSame(1,$p['shared_observed_dates']);
  self::assertSame('AVAILABLE_ANCHOR_MONTHS_PAIRED_NOT_CALENDAR_VERIFIED',$p['status']);
  self::assertFalse($p['price_basis_verified']);self::assertFalse($p['predictive_admitted']);
  $this->receipt($owner,'2009-11');
  self::assertSame('2009-11',$c->plan($owner)['next_month']);
  DB::table('ii_twse_bulk_jobs')->insert(['user_id'=>$owner,'code'=>'2303','month'=>'2009-11','status'=>'RUNNING','updated_at'=>now()]);
  self::assertTrue($c->dispatchAllowed($owner,'2303','2009-11'));
  $w->watch($owner,'2303@XTAI',false);
  self::assertFalse($c->dispatchAllowed($owner,'2303','2009-11'));
  self::assertSame('DISABLED',$c->plan($owner)['status']);
  self::assertFalse($c->dispatchAllowed($owner,'2303','2008-12'));
  Http::assertSentCount(1);$this->travelBack();
 }
 public function test_accepted_umc_event_months_use_existing_queue_and_stop_after_pair():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);$w=app(GlobalResearchWarehouse::class);
  $event=app(\App\Services\UmcCapitalReductionBackfill::class);
  $policy=new ZeroCostAcquisitionPolicy();app()->instance(ZeroCostAcquisitionPolicy::class,$policy);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12');
  $key=['user_id'=>$owner,'code'=>'2303','month'=>'2009-12'];
  $raw=json_encode(['status'=>200,'data'=>[['date'=>'2009-12-02','stock_id'=>'2303','open'=>10,'max'=>11,'min'=>9,'close'=>10,'Trading_Volume'=>1000]]],JSON_THROW_ON_ERROR);
  DB::table('ii_finmind_history_receipts')->insert($key+['status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),
   'source_url'=>FinMindHistoryFallback::monthlyUrl('2303','2009-12'),'rights_reference'=>FinMindHistoryFallback::RIGHTS,'observations'=>1,'updated_at'=>now('UTC')->subDay()]);
  self::assertSame('DISABLED',$event->plan($owner)['status']);
  $w->watch($owner,'2303@XTAI',true);
  self::assertSame('2007-09',$event->plan($owner)['next_month']);
  $sep=FinMindHistoryFallback::monthlyUrl('2303','2007-09');$oct=FinMindHistoryFallback::monthlyUrl('2303','2007-10');
  try{$policy->assertAllowed(new Request('GET',$sep));self::fail('unqueued event');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  $q->seed($owner,'2026-08','2026-11',2,['2330','0050']);
  $q->seed($owner,'2024-12','2026-11',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->update(['status'=>'OFFICIAL_STORED']);
  $row=static fn($date,$close)=>['date'=>$date,'stock_id'=>'2303','open'=>$close,'max'=>$close,'min'=>$close,'close'=>$close,'Trading_Volume'=>1000];
  Http::preventStrayRequests();Http::fake([$sep=>Http::response(['status'=>200,'data'=>[$row('2007-09-19',19.2)]],200),
   $oct=>Http::response(['status'=>200,'data'=>[$row('2007-10-09',23.45)]],200)]);
  $r=$q->tick($owner);self::assertSame('2007-09',$r['month']);self::assertSame('ALTERNATIVE_STORED',$r['status']);
  self::assertSame(1,$r['requests']);self::assertSame('2007-10',$event->plan($owner)['next_month']);
  $this->travel(61)->seconds();
  $r=$q->tick($owner);self::assertSame('2007-10',$r['month']);self::assertSame('ALTERNATIVE_STORED',$r['status']);
  self::assertSame(1,$r['requests']);
  $p=$event->plan($owner);self::assertSame('EVENT_ARCHIVES_PRESENT_NOT_RETURN_CERTIFIED',$p['status']);
  self::assertSame(['2007-09','2007-10'],$p['verified_months']);
  self::assertCount(2,$p['source_hashes']);self::assertFalse($p['total_return_verified']);
  self::assertSame(2,DB::table('ii_twse_bulk_jobs')->where(['user_id'=>$owner,'code'=>'2303'])->whereIn('month',['2007-09','2007-10'])->count());
  $r=app(\App\Services\UmcReviewedCapitalReduction::class)->inspect($owner);
  self::assertSame('CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_CALCULATED',$r['status']);
  self::assertEqualsWithDelta(.9212941848958378,$r['result']['hypothetical_gross_entitlement_return_pct'],1e-10);
  self::assertSame(0,$r['requests']);
  try{$policy->assertAllowed(new Request('GET',$sep));self::fail('terminal event lease');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2303','month'=>'2007-10'])->update(['source_sha256'=>str_repeat('0',64)]);
  self::assertSame('HOLD_SOURCE_INTEGRITY',$event->plan($owner)['status']);
  $w->watch($owner,'2303@XTAI',false);self::assertSame('DISABLED',$event->plan($owner)['status']);
  Http::assertSentCount(2);$this->travelBack();
 }
 public function test_bounded_missing_interval_seed_and_source_only_dispatch():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);$planner=app(HistoricalDepthPlanner::class);
  Http::preventStrayRequests();Http::fake([FinMindHistoryFallback::URL.'*'=>Http::response(['status'=>200,'data'=>[['date'=>'2009-11-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],200)]);
  self::assertSame('DISABLED',$planner->taiwanArchivePlan($owner)['status']);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12');
  $p=$planner->taiwanArchivePlan($owner);
  self::assertSame(['2009-11','2009-10','2009-09','2009-08','2009-07','2009-06'],$p['next_months']);
  self::assertSame([['from'=>'1999-01','to'=>'2009-11']],$p['missing_intervals']);
  self::assertSame(1,$p['source_observations_verified']);self::assertSame(0,$p['requests']);
  // Existing recent/calendar jobs are intentionally served first.
  $q->seed($owner,'2026-08','2026-11',2,['2330','0050']);
  $q->seed($owner,'2024-12','2026-11',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->update(['status'=>'OFFICIAL_STORED']);
  $r=$q->tick($owner);self::assertSame('ALTERNATIVE_STORED',$r['status']);self::assertSame('2009-11',$r['month']);
  self::assertSame(1,$r['requests']);Http::assertSentCount(1);
  self::assertSame(6,DB::table('ii_twse_bulk_jobs')->where('month','<','2010-01')->count());
  self::assertSame(0,DB::table('ii_twse_history')->where('date','<','2010-01-01')->count());
  $p=$planner->taiwanArchivePlan($owner);self::assertSame(2,$p['source_receipts_verified']);self::assertSame([],$p['next_months']);
  self::assertSame('JOBS_PENDING',$p['status']);
  app(TwseResearchContinuity::class)->disable($owner);
  self::assertSame('IDLE',$q->tick($owner)['status']);Http::assertSentCount(1);
  $this->travelBack();
 }
 public function test_gap_bridge_priority_and_stable_manifest():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);$s=app(HistoricalDepthPlanner::class);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  foreach(['2009-12','2009-09','2009-08','2009-06','2009-05'] as $month)$this->receipt($owner,$month);
  $p=$s->taiwanArchivePlan($owner);
  self::assertSame('2009-07',$p['next_months'][0]);
  self::assertSame(2,$p['receipt_continuity']['largest_run_observations']);
  self::assertSame(2,$p['receipt_continuity']['ranked_candidates'][0]['potential_bridge_gain_known_observations']);
  self::assertSame(3,count($p['receipt_continuity']['segments']));
  self::assertSame($p['archive_manifest_sha256'],$s->taiwanArchivePlan($owner)['archive_manifest_sha256']);
  $q->seed($owner,'2026-08','2026-11',2,['2330','0050']);
  $q->seed($owner,'2024-12','2026-11',1,['2330']);
  DB::table('ii_twse_bulk_jobs')->where('user_id',$owner)->update(['status'=>'OFFICIAL_STORED']);
  Http::preventStrayRequests();Http::fake([FinMindHistoryFallback::URL.'*'=>Http::response(['status'=>200,'data'=>[['date'=>'2009-07-02','stock_id'=>'2330','open'=>100,'max'=>110,'min'=>95,'close'=>105,'Trading_Volume'=>1000]]],200)]);
  $a=$q->tick($owner);
  self::assertSame('2009-07',$a['month']);self::assertSame('ALTERNATIVE_STORED',$a['status']);
  Http::assertSentCount(1);
  $b=$s->taiwanArchivePlan($owner);
  self::assertSame(5,$b['receipt_continuity']['largest_run_observations']);
  self::assertSame(2,count($b['receipt_continuity']['segments']));
  self::assertNotSame($p['archive_manifest_sha256'],$b['archive_manifest_sha256']);
  self::assertSame(7336,$b['receipt_continuity']['optimistic_largest_run_capacity'][3]['optimistic_additional_observations_adaptive']);
  self::assertFalse($b['calendar_verified']);self::assertFalse($b['predictive_admitted']);
  $this->travelBack();
 }
 public function test_single_source_replay_reads_earlier_archive_and_retains_non_admission():void{
  $owner=$this->setupOwner();Http::fake();
  $s=app(\App\Services\UnifiedFactorResearch::class);$cost=['buy_bps'=>10,'sell_bps'=>30];
  self::assertSame('MISSING_LOCAL_ARCHIVE',$s->taiwanFinMindReplay($owner,'1999-01-01','2009-12-31',$cost)['status']);
  $this->receipt($owner,'1999-01');$this->receipt($owner,'2009-12');
  $r=$s->taiwanFinMindReplay($owner,'1999-01-01','2009-12-31',$cost);
  self::assertSame('EXPLORATORY_ARCHIVE_REPLAY',$r['status']);self::assertSame(2,$r['observations']);
  self::assertSame('1999-01-02',$r['first_date']);self::assertSame('2009-12-02',$r['last_date']);
  self::assertSame(2,count($r['source_hashes']));self::assertSame(60,$r['historical_depth_plan']['priority_horizon_observations']);
  $this->travel(1)->minutes();
  self::assertSame($r['research_input_sha256'],$s->taiwanFinMindReplay($owner,'1999-01-01','2009-12-31',$cost)['research_input_sha256']);
  self::assertNotSame($r['research_input_sha256'],$s->taiwanFinMindReplay($owner,'1999-01-01','2009-12-31',['buy_bps'=>11,'sell_bps'=>30])['research_input_sha256']);
  self::assertSame(7339,$r['historical_depth_plan']['horizons'][0]['additional_observations_adaptive']);
  self::assertFalse($r['predictive_admitted']);self::assertFalse($r['total_return_verified']);self::assertSame(0,$r['requests']);
  self::assertSame('INSUFFICIENT_MATCHED_EVALUATION_SAMPLE',$r['fixed_rule_research']['status']);
  DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'month'=>'1999-01'])->update(['source_sha256'=>str_repeat('f',64)]);
  self::assertSame('HOLD_ARCHIVE_REVIEW',$s->taiwanFinMindReplay($owner,'1999-01-01','2009-12-31',$cost)['status']);
  Http::assertNothingSent();$this->travelBack();
 }
 public function test_corrupt_and_terminal_months_pause_plan_and_exact_policy_scope():void{
  $owner=$this->setupOwner();$q=app(TwseBulkBackfill::class);
  $q->enable($owner,true);app(TwseResearchContinuity::class)->enable($owner,'2330@XTAI','0050@XTAI');
  $this->receipt($owner,'2009-12',true);
  $p=app(HistoricalDepthPlanner::class)->taiwanArchivePlan($owner);
  self::assertSame('HOLD_ARCHIVE_REVIEW',$p['status']);self::assertSame(['2009-12'],$p['corrupt_months']);self::assertSame([],$p['next_months']);
  $policy=new ZeroCostAcquisitionPolicy();
  $url=FinMindHistoryFallback::monthlyUrl('2330','2009-11');
  try{$policy->assertAllowed(new Request('GET',$url));self::fail('unqueued dispatch');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  DB::table('ii_twse_bulk_jobs')->insert(['user_id'=>$owner,'code'=>'2330','month'=>'2009-11','status'=>'RUNNING','updated_at'=>now()]);
  $policy->assertAllowed(new Request('GET',$url));
  foreach([FinMindHistoryFallback::monthlyUrl('2317','2009-11'),FinMindHistoryFallback::monthlyUrl('2330','1998-12'),$url.'&token=bad'] as $invalid){
   try{$policy->assertAllowed(new Request('GET',$invalid));self::fail('expanded scope accepted');}
   catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  }
  $this->travelBack();
 }
}
