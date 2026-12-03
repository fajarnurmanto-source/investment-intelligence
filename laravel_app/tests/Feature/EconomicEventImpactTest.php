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
}
