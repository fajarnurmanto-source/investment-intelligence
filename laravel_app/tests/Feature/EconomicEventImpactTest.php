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
}
