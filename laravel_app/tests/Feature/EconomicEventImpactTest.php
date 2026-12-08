<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\EconomicEventImpact;
use App\Services\EconomicEventWarehouse;
use App\Services\GlobalResearchWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EconomicEventImpactTest extends TestCase {
 use RefreshDatabase;
 private function owner():User {
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $u;
 }
 public function test_cutoff_window_benchmark_and_deterministic_hash():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,3,1)->startOfDay());
  $event='https://www.federalreserve.gov/newsevents/fixture.htm';
  $xml='<rss version="2.0"><channel><item><title>Fixture monetary notice</title><link>'.$event.'</link><pubDate>Fri, 14 Feb 2025 22:00:00 GMT</pubDate></item></channel></rss>';
  Http::preventStrayRequests();Http::fake([EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>Http::response($xml)]);
  self::assertSame('STORED',app(EconomicEventWarehouse::class)->acquire($u->id,'FED_MONETARY')['status']);
  for($i=0;$i<46;$i++){
   $date=(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Ymd');
   $rows=[];
   foreach(['2330'=>100+$i*2,'2317'=>100+$i] as $code=>$v){
    $rows[]=['Date'=>$date,'Code'=>(string)$code,'Name'=>'Fixture','OpeningPrice'=>(string)$v,'HighestPrice'=>(string)($v+1),'LowestPrice'=>(string)($v-1),'ClosingPrice'=>(string)$v,'TradeVolume'=>'1000'];
   }
   app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  }
  // 22:00 UTC Feb 14 is Feb 15 in Taipei. Supply three later observations.
  foreach([16=>['2330'=>200,'2317'=>150],17=>['2330'=>202,'2317'=>151],18=>['2330'=>204,'2317'=>152]] as $day=>$prices){
   $rows=[];foreach($prices as $code=>$v)$rows[]=['Date'=>'202502'.$day,'Code'=>(string)$code,'Name'=>'Fixture','OpeningPrice'=>(string)$v,'HighestPrice'=>(string)($v+1),'LowestPrice'=>(string)($v-1),'ClosingPrice'=>(string)$v,'TradeVolume'=>'1000'];
   app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
  }
  $s=app(EconomicEventImpact::class);$key=hash('sha256',$event);
  self::assertSame('HOLD_NO_EVENT_AT_CUTOFF',$s->study($u->id,'FED_MONETARY',$key,'2330@XTAI','TWSE_DAILY','2025-03-01')['status']);
  $this->travel(1)->days();
  $r=$s->study($u->id,'FED_MONETARY',$key,'2330@XTAI','TWSE_DAILY','2025-03-02',3,'2317@XTAI','TWSE_DAILY');
  self::assertSame('RETROSPECTIVE_REACTION_ONLY',$r['status']);self::assertSame('2025-02-15',$r['event_local_date']);
  self::assertSame('2025-02-14',$r['measurement']['anchor']['date']);self::assertSame('2025-02-18',$r['measurement']['outcome']['date']);
  self::assertEqualsWithDelta(100*(204/188-1),$r['measurement']['raw_close_change_pct'],1e-8);
  self::assertEqualsWithDelta(100*(204/188-152/144),$r['comparison']['benchmark_relative_change_pp'],1e-8);
  self::assertNotNull($r['comparison']['pre_event_beta']);self::assertNull($r['comparison']['market_model_abnormal_return']);
  self::assertNull($r['event']['surprise']);self::assertFalse($r['predictive_admitted']);self::assertFalse($r['measurement']['event_observed_before_event_day']);
  self::assertSame($r['report_sha256'],$s->study($u->id,'FED_MONETARY',$key,'2330@XTAI','TWSE_DAILY','2025-03-02',3,'2317@XTAI','TWSE_DAILY')['report_sha256']);
  self::assertSame('HOLD_INCOMPARABLE_BENCHMARK',$s->study($u->id,'FED_MONETARY',$key,'2330@XTAI','TWSE_DAILY','2025-03-02',3,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE')['comparison']['status']);
  Http::assertSentCount(1);
 }
 public function test_missing_source_and_non_owner_fail_closed():void{
  $u=$this->owner();$s=app(EconomicEventImpact::class);
  self::assertSame('HOLD_NO_EVENT_AT_CUTOFF',$s->study($u->id,'FED_MONETARY',str_repeat('a',64),'2330@XTAI','TWSE_DAILY','2025-03-02')['status']);
  $other=User::factory()->create();
  $this->expectExceptionMessage('II_IMPACT_OWNER');$s->study($other->id,'FED_MONETARY',str_repeat('a',64),'2330@XTAI','TWSE_DAILY','2025-03-02');
 }

 public function test_release_and_filing_evidence_do_not_invent_surprise_or_issuer_link():void{
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,3,1)->startOfDay());
  $raw='<html><body><pre>Transmission of material in this release is embargoed until 8:30 a.m. (ET) Wednesday, February 12, 2025 USDL-25-9999 CONSUMER PRICE INDEX - JANUARY 2025 The Consumer Price Index for All Urban Consumers (CPI-U) increased 0.6 percent on a seasonally adjusted basis in January, after rising 0.4 percent in December. Over the last 12 months, the all items index increased 3.1 percent before seasonal adjustment.</pre></body></html>';
  $d='2025-02-12';
  DB::table('ii_market_history_evidence')->insert(['user_id'=>$u->id,'source'=>'BLS_CPI_RELEASE','identity'=>$d,'sha256'=>hash('sha256',$raw),'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>\App\Services\BlsCpiReleaseSource::url($d),'acquired_at'=>now('UTC')]);
  $subject='0000320193-001';$accession='0000320193-25-000001';
  $raw=json_encode(['accessionNumber'=>[$accession],'filingDate'=>['2025-02-14'],'reportDate'=>['2025-02-13'],'acceptanceDateTime'=>['2025-02-14T18:30:00Z'],'form'=>['8-K'],'items'=>['2.01'],'primaryDocument'=>['fixture.htm']],JSON_THROW_ON_ERROR);
  DB::table('ii_official_market_reference_archives')->insert(['user_id'=>$u->id,'source'=>'SEC_OLDER_SUBMISSIONS','subject'=>$subject,'sha256'=>hash('sha256',$raw),'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>\App\Services\OfficialMarketReferenceArchive::spec('SEC_OLDER_SUBMISSIONS',$subject),'rights_reference'=>'Fixture research only','acquired_at'=>now('UTC')]);
  $this->travel(1)->days();Http::preventStrayRequests();Http::fake();
  $s=app(EconomicEventImpact::class);
  $r=$s->study($u->id,'BLS_CPI_RELEASE',$d,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE','2025-03-02');
  self::assertSame('HOLD_NO_PRICE_SERIES',$r['status']);self::assertSame('2025-02-12 13:30:00',$r['event']['published_at']);
  self::assertSame(0.6,$r['event']['actual']['cpi_u_mom_sa_pct']);self::assertNull($r['event']['consensus']);self::assertNull($r['event']['surprise']);
  $r=$s->study($u->id,'SEC_OLDER_SUBMISSIONS',$subject,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE','2025-03-02',3,null,null,$accession);
  self::assertSame('HOLD_ISSUER_LINK',$r['status']);self::assertSame('SEC:0000320193',$r['event']['issuer_id']);
  self::assertSame('FILING_METADATA_CANDIDATE',$r['event']['kind']);self::assertFalse($r['causal_attribution_verified']);
  Http::assertNothingSent();
 }

 public function test_material_notice_exact_archive_cutoff_issuer_and_reaction():void{
  $u=$this->owner();
  $this->travelTo(now('UTC')->setDate(2025,3,1)->startOfDay());
  $row=['出表日期'=>'1140215','發言日期'=>'1140215','發言時間'=>'94432','公司代號'=>'2330','公司名稱'=>'Fixture','主旨 '=>'Issuer material fixture','符合條款'=>'第51款','事實發生日'=>'1140214','說明'=>'Synthetic evidence only'];
  $raw=json_encode([$row],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
  $source=\App\Services\TwseMaterialNotices::SOURCE;
  Http::preventStrayRequests();Http::fake([\App\Services\TwseMaterialNotices::URL=>Http::response($raw)]);
  $archive=app(\App\Services\OfficialMarketReferenceArchive::class);
  $pilot=$archive->acquire($u->id,$source,'ALL',\App\Services\TwseMaterialNotices::RIGHTS);
  self::assertSame('STORED',$pilot['status']);
  $sha=$pilot['source_sha256'];
  $notice=$archive->read($u->id,$source,'ALL')['rows'][0]['notice_sha256'];
  $s=app(EconomicEventImpact::class);
  self::assertSame('HOLD_NO_EVENT_AT_CUTOFF',$s->study($u->id,$source,$sha,'2330@XTAI','TWSE_DAILY','2025-03-01',3,accession:$notice)['status']);
  for($i=0;$i<46;$i++){
   $date=(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Ymd');
   $v=100+2*$i;
   app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>$date,'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>(string)$v,'HighestPrice'=>(string)($v+1),'LowestPrice'=>(string)($v-1),'ClosingPrice'=>(string)$v,'TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
  }
  $this->travel(1)->days();
  $cutoff='2025-03-02';
  $r=$s->study($u->id,$source,$sha,'2330@XTAI','TWSE_DAILY',$cutoff,3,accession:$notice);
  self::assertSame('HOLD_INSUFFICIENT_WINDOW',$r['status']);self::assertNull($r['measurement']);
  self::assertSame('SOURCE_REPORTED_CODE_ONLY',$r['issuer_mapping_status']);
  self::assertSame('2025-02-15',$r['event_local_date']);
  self::assertSame('2025-02-14',$r['event']['fact_date_reported']);
  self::assertSame('HOLD_ISSUER_LINK',$s->study($u->id,$source,$sha,'2317@XTAI','TWSE_DAILY',$cutoff,3,accession:$notice)['status']);
  self::assertSame('HOLD_NO_EVENT_AT_CUTOFF',$s->study($u->id,$source,$sha,'2330@XTAI','TWSE_DAILY',$cutoff,3,accession:str_repeat('a',64))['status']);
  foreach([16=>200,17=>202,18=>204] as $day=>$v)app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'202502'.$day,'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>(string)$v,'HighestPrice'=>(string)($v+1),'LowestPrice'=>(string)($v-1),'ClosingPrice'=>(string)$v,'TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
  $this->travel(1)->days();
  $r=$s->study($u->id,$source,$sha,'2330@XTAI','TWSE_DAILY','2025-03-03',3,accession:$notice);
  self::assertSame('RETROSPECTIVE_REACTION_ONLY',$r['status']);
  self::assertEqualsWithDelta(100*(204/188-1),$r['measurement']['raw_close_change_pct'],1e-8);
  self::assertSame($notice,$r['event']['sha256']);self::assertSame($sha,$r['event']['archive_sha256']);
  self::assertFalse($r['causal_attribution_verified']);self::assertFalse($r['predictive_admitted']);
  $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
  $selection=$source.':'.$sha.':'.$notice;
  $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()
     ->assertSee('Lokasi bursa')->assertSee('Issuer material fixture')
     ->assertSee('Tampilkan kembali daftar kandidat')->assertSee('Navigasi bukti emiten')->assertSee('Periksa reaksi harga untuk pengumuman ini')
     ->assertSee('class="notice-text"',false)->assertSee('href="#reaction"',false)
     ->assertSee('id="candidate-list"',false)->assertDontSee('id="candidate-list" open',false)
     ->assertViewHas('detail',fn($d)=>$d['history']['as_of']==='2025-03-03'&&isset($d['reaction_events'][$selection],$d['reaction_sources']['TWSE_DAILY']));
  $scope+=['event'=>$selection,'price_source'=>'TWSE_DAILY'];
  $this->get(route('ii.investor',$scope))->assertOk()->assertSee('TWSE · Issuer material fixture')
     ->assertViewHas('detail',fn($d)=>$d['reaction']['status']==='RETROSPECTIVE_REACTION_ONLY'&&$d['reaction']['event']['sha256']===$notice);
  $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.reaction.event.archive_sha256',$sha);
  Http::assertSentCount(1);
 }

 public function test_revenue_release_replay_uses_only_post_publication_open_and_fifth_close():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  Http::preventStrayRequests();Http::fake();
  $s=app(EconomicEventImpact::class);$cost=['buy_bps'=>10,'sell_bps'=>30];
  self::assertSame('HOLD_RELEASE_REVIEW_NOT_AVAILABLE_AT_CUTOFF',$s->revenueReleaseStudy($u->id,'2026-12-07',$cost)['status']);
  $r=$s->revenueReleaseStudy($u->id,'2026-12-08',$cost);
  self::assertSame('HOLD_MISSING_LOCAL_PRICE_WINDOWS',$r['status']);self::assertCount(4,$r['rows']);
  self::assertNull($r['summary']['compounded_net_price_pct']);self::assertFalse($r['predictive_admitted']);
  self::assertSame($r['report_sha256'],$s->revenueReleaseStudy($u->id,'2026-12-08',$cost)['report_sha256']);
  $f=new \ReflectionMethod($s,'revenueWindow');$rows=[];
  // Manually transcribed official TWSE September observation dates and OHLC
  // endpoints, not a raw archive acceptance or invented source hash.
  foreach([['2026-09-10',2445,2450],['2026-09-11',2430,2410],['2026-09-14',2385,2380],
      ['2026-09-15',2405,2385],['2026-09-16',2375,2380],['2026-09-17',2405,2425]] as [$date,$open,$close])
      $rows[]=['date'=>$date,'open'=>$open,'close'=>$close,'volume'=>1,'source_sha256'=>'FIXTURE_ONLY'];
  $v=$f->invoke($s,$rows,'2026-09-10',$cost);
  self::assertSame('2026-09-11',$v['entry']['date']);self::assertSame('2026-09-17',$v['exit']['date']);
  self::assertEqualsWithDelta(-0.6045394934283799,$v['net_price_return_pct'],1e-10);
  $rows[3]['volume']=0;self::assertNull($f->invoke($s,$rows,'2026-09-10',$cost));
  self::assertFalse($v['dividends_included']);Http::assertNothingSent();$this->travelBack();
 }

 public function test_full_calendar_keeps_all_releases_and_never_selects_by_future_return():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-08 12:00:00','UTC'));
  Http::preventStrayRequests();Http::fake();$s=app(EconomicEventImpact::class);$cost=['buy_bps'=>10,'sell_bps'=>30];
  $r=$s->revenueReleaseStudy($u->id,'2026-12-08',$cost,true);
  self::assertCount(22,$r['rows']);self::assertSame('2025-01',$r['rows'][0]['period']);self::assertSame('2026-10',end($r['rows'])['period']);
  self::assertSame('2026-07-13',$r['rows'][17]['publication_date']);
  self::assertEqualsWithDelta(37.8,$r['rows'][17]['yoy_acceleration_pp'],1e-10);
  self::assertNull($r['summary']['compounded_net_price_pct']);self::assertSame(0,$r['policy_comparison']['eligible_opportunities']);
  self::assertSame(['identity'=>'2330@XTAI','reviewed_on'=>'2026-12-07','from'=>'2024-12','to'=>'2026-12'],EconomicEventImpact::revenueCalendarScope());
  self::assertSame(0,$r['coverage_summary']['paired_feature_and_outcome_ready']);
  self::assertSame(0,$r['rows'][0]['coverage']['pre_observations']);self::assertSame(21,$r['rows'][0]['coverage']['pre_minimum']);
  self::assertContains('2025-01',$r['rows'][0]['coverage']['months_without_rows']);
  self::assertFalse($r['rows'][0]['coverage']['session_completeness_verified']);
  $m=new \ReflectionMethod($s,'revenuePolicies');
  $a=['pre_event_features'=>['momentum_20_pct'=>2.0],'yoy_acceleration_pp'=>1.0,'yoy_pct'=>20.0,'measurement'=>['net_price_return_pct'=>5.0]];
  $v=$m->invoke($s,[$a,array_replace($a,['measurement'=>null]),array_replace($a,['yoy_acceleration_pp'=>-1.0,'measurement'=>['net_price_return_pct'=>-2.0]])]);
  self::assertSame(3,$v['eligible_opportunities']);self::assertNull($v['methods']['ACCELERATION_AND_MOMENTUM']['net_price_return_pct']);
  self::assertSame(1,$v['methods']['ACCELERATION_AND_MOMENTUM']['unresolved_active']);
  self::assertSame(0.0,$v['methods']['CASH']['net_price_return_pct']);Http::assertNothingSent();$this->travelBack();
 }

 public function test_calendar_distinguishes_partial_local_archive_from_complete_matched_sample():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
  $raw=['stat'=>'OK','title'=>'2026 2330 Fixture','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[]];
  foreach([14,15,16,17,20] as $day)$raw['data'][]=['115/07/'.$day,'1,000','100000','100','110','95','105','+5','1'];
  Http::preventStrayRequests();Http::fake([\App\Services\TwseMonthlyHistorySource::URL.'*'=>Http::response($raw,200)]);
  self::assertSame('STORED',app(\App\Services\TwseMonthlyHistorySource::class)->run($u->id,'2330','2026-07')['status']);
  $service=app(EconomicEventImpact::class);$cost=['buy_bps'=>10,'sell_bps'=>30];
  self::assertSame('HOLD_RELEASE_REVIEW_NOT_AVAILABLE_AT_CUTOFF',$service->revenueReleaseStudy($u->id,'2026-12-07',$cost,true)['status']);
  $current=$service->currentRevenueCalendar($u->id,$cost);
  self::assertSame('CURRENT_ARCHIVE_RETROSPECTIVE_NOT_PIT',$current['information_mode']);self::assertNull($current['as_of']);
  self::assertSame('2026-12-07 12:00:00',$current['evaluated_at']);
  self::assertSame(1,$current['coverage_summary']['post_window_ready']);
  self::assertFalse($current['predictive_admitted']);self::assertFalse($current['model_training_admitted']);
  self::assertSame('2026-12-07 12:00:00',$current['rows'][17]['measurement']['entry']['locally_observed_at']);
  $this->travel(1)->days();
  $v=$service->revenueReleaseStudy($u->id,'2026-12-08',$cost,true);
  self::assertSame($current['rows'][17]['measurement'],$v['rows'][17]['measurement']);
  $j=$v['rows'][17];self::assertSame('2026-07-13',$j['publication_date']);
  self::assertSame('RETROSPECTIVE_PRICE_SCENARIO',$j['status']);self::assertSame(5,$j['coverage']['post_observations']);
  self::assertSame(0,$j['coverage']['pre_observations']);self::assertNull($j['pre_event_features']);
  self::assertContains('2026-06',$j['coverage']['months_without_rows']);
  self::assertSame(1,$v['coverage_summary']['post_window_ready']);self::assertSame(0,$v['coverage_summary']['paired_feature_and_outcome_ready']);
  self::assertNull($v['summary']['compounded_net_price_pct']);self::assertFalse($v['predictive_admitted']);
  Http::assertSentCount(1);$this->travelBack();
 }

 public function test_revenue_cash_scenario_excludes_entry_ex_date_and_never_imputes_zero():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
  $raw=['stat'=>'OK','title'=>'2026 2330 Fixture','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[]];
  foreach([14,15,16,17,20] as $day)$raw['data'][]=['115/07/'.$day,'1,000','100000','100','110','95','105','+5','1'];
  $div=['stock_id'=>'2330','date'=>'2026-07-21','year'=>'2026','CashEarningsDistribution'=>5,'CashStatutorySurplus'=>0,
      'CashExDividendTradingDate'=>'2026-07-16','CashDividendPaymentDate'=>'2026-08-01','StockEarningsDistribution'=>0,'StockStatutorySurplus'=>0];
  $entryEx=array_replace($div,['date'=>'2026-07-15','CashExDividendTradingDate'=>'2026-07-14','CashEarningsDistribution'=>100]);
  Http::preventStrayRequests();Http::fake([
      \App\Services\TwseMonthlyHistorySource::URL.'*'=>Http::response($raw,200),
      \App\Services\FinMindDividendHistory::spec('2330')['url']=>Http::response(['status'=>200,'data'=>[$div,$entryEx]],200)
  ]);
  self::assertSame('STORED',app(\App\Services\TwseMonthlyHistorySource::class)->run($u->id,'2330','2026-07')['status']);
  self::assertSame('STORED',app(\App\Services\ExtendedMarketHistory::class)->acquire($u->id,\App\Services\FinMindDividendHistory::SOURCE,'2330')['status']);
  $cost=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>20];
  $s=app(EconomicEventImpact::class);$r=$s->currentRevenueCalendar($u->id,$cost);
  $v=$r['rows'][17]['conditional_cash_scenario'];
  self::assertSame('REPORTED_CASH_EVENTS',$v['dividend_status']);self::assertSame(5.0,$v['reported_cash_per_share']);
  self::assertCount(1,$v['dividend_events']);
  self::assertEqualsWithDelta(100*(105*.997+4-100*1.001)/(100*1.001),$v['conditional_net_pct'],1e-10);
  self::assertSame(1,$r['conditional_cash_summary']['conditional_cash_windows']);self::assertNull($r['conditional_cash_summary']['compounded_total_return_pct']);
  self::assertFalse($r['dividends_included']);self::assertFalse($v['payment_verified']);self::assertFalse($v['total_return_verified']);
  $w=app(\App\Services\DividendCaptureStudy::class);
  $none=$w->cashWindow($u->id,'2330@XTAI',['date'=>'2026-07-17','open'=>100],['date'=>'2026-07-20','close'=>105],'SOURCE_REPORTED_UNVERIFIED','TWD',null,$cost);
  self::assertSame('NO_MATCH_IN_OBSERVED_HISTORY',$none['dividend_status']);self::assertNull($none['reported_cash_per_share']);self::assertNull($none['conditional_net_pct']);
  Http::assertSentCount(2);$this->travelBack();
 }

 public function test_reviewed_lunar_new_year_closure_does_not_waive_unexplained_weekday_gaps():void{
  $s=app(EconomicEventImpact::class);$cost=['buy_bps'=>10,'sell_bps'=>30];
  $closures=[['from'=>'2026-02-12','to'=>'2026-02-20']];
  $rows=[];
  foreach(['2026-02-11','2026-02-23','2026-02-24','2026-02-25','2026-02-26'] as $date)
      $rows[]=['date'=>$date,'open'=>100,'close'=>105,'volume'=>100,'source_sha256'=>str_repeat('a',64)];
  self::assertNull($s->revenueWindow($rows,'2026-02-10',$cost));
  $v=$s->revenueWindow($rows,'2026-02-10',$cost,$closures);
  self::assertSame('2026-02-11',$v['entry']['date']);self::assertSame('2026-02-26',$v['exit']['date']);
  $bad=$rows;$bad[1]['date']='2026-02-24';$bad[2]['date']='2026-02-25';$bad[3]['date']='2026-02-26';$bad[4]['date']='2026-02-27';
  self::assertNull($s->revenueWindow($bad,'2026-02-10',$cost,$closures));
  $bad=$rows;$bad[2]['volume']=0;
  self::assertNull($s->revenueWindow($bad,'2026-02-10',$cost,$closures));
  $pre=[];
  for($d=new \DateTimeImmutable('2026-01-26');$d->format('Y-m-d')<'2026-03-10';$d=$d->modify('+1 day')){
      $date=$d->format('Y-m-d');
      if((int)$d->format('N')>=6||($date>='2026-02-12'&&$date<='2026-02-20'))continue;
      $pre[]=['date'=>$date,'close'=>100+count($pre),'volume'=>100,'source_sha256'=>str_repeat('a',64)];
  }
  $m=new \ReflectionMethod($s,'revenuePreFeatures');
  self::assertNull($m->invoke($s,$pre,'2026-03-10',[]));
  self::assertNotNull($m->invoke($s,$pre,'2026-03-10',$closures));
 }

 public function test_revenue_cost_sensitivity_keeps_identical_decisions_and_unresolved_outcomes():void{
  $s=app(EconomicEventImpact::class);$m=new \ReflectionMethod($s,'revenueCostSensitivity');
  $a=['pre_event_features'=>['momentum_20_pct'=>2.0],'yoy_acceleration_pp'=>1.0,'yoy_pct'=>20.0,
      'measurement'=>['entry'=>['open'=>100.0],'exit'=>['close'=>100.5],'net_price_return_pct'=>0.0]];
  $b=array_replace($a,['yoy_acceleration_pp'=>-1.0,'pre_event_features'=>['momentum_20_pct'=>-2.0]]);
  $c=['buy_bps'=>10.0,'sell_bps'=>30.0];
  $v=$m->invoke($s,[$a,$b],$c)['scenarios'];
  foreach($v as $scenario){
      self::assertSame(2,$scenario['comparison']['eligible_opportunities']);
      self::assertSame(1,$scenario['comparison']['methods']['POSITIVE_MOMENTUM']['trades']);
      self::assertSame(0.0,$scenario['comparison']['methods']['CASH']['net_price_return_pct']);
  }
  self::assertEqualsWithDelta(0.5,$v['ZERO_COST_DIAGNOSTIC']['comparison']['methods']['POSITIVE_MOMENTUM']['net_price_return_pct'],1e-10);
  self::assertGreaterThan(0,$v['CONFIGURED']['comparison']['methods']['POSITIVE_MOMENTUM']['net_price_return_pct']);
  self::assertLessThan(0,$v['STRESS_PLUS_25_BPS_EACH']['comparison']['methods']['POSITIVE_MOMENTUM']['net_price_return_pct']);
  $unresolved=$m->invoke($s,[$a,array_replace($a,['measurement'=>null])],$c);
  foreach($unresolved['scenarios'] as $scenario){
      self::assertSame(1,$scenario['comparison']['methods']['ALWAYS']['unresolved_active']);
      self::assertNull($scenario['comparison']['methods']['ALWAYS']['net_price_return_pct']);
  }
  self::assertTrue($m->invoke($s,[$a],['buy_bps'=>990,'sell_bps'=>30])['stress_omitted_at_cost_limit']);
  self::assertFalse($unresolved['predictive_admitted']);
 }
}
