<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\TemporalEvidence;
use App\Services\ExtendedMarketHistory;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\EconomicEventWarehouse;
use App\Services\SecFundamentalArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TemporalEvidenceTest extends TestCase
{
 use RefreshDatabase;
 private function owner():User {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $u;
 }
 private function timeline(int $owner,string $domain,string $source,string $subject,string $a,string $b):void {
  $s=app(TemporalEvidence::class);
  $r=$s->history($owner,$domain,$source,$subject);
  self::assertSame(3,$r['total_observations']);
  self::assertSame([$a,$b,$a],array_column($r['observations'],'content_sha256'));
  self::assertFalse($r['historical_recurrence_complete']);
  self::assertFalse($r['publication_vintage_verified']);
  self::assertSame($a,$s->latest($owner,$domain,$source,$subject,'2025-02-02')['content_sha256']);
  self::assertSame($b,$s->latest($owner,$domain,$source,$subject,'2025-02-03')['content_sha256']);
  self::assertNull($s->latest($owner,$domain,$source,$subject,'2025-02-01'));
 }
 public function test_fred_recurrence_uses_two_contents_three_observations():void {
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $a="observation_date,DGS10\n2025-01-02,4.1\n";$b="observation_date,DGS10\n2025-01-02,4.2\n";
  $url=ExtendedMarketHistory::spec('FRED','DGS10')['url'];
  Http::preventStrayRequests();Http::fake([$url=>Http::sequence()->push($a)->push($b)->push($a)]);
  $s=app(ExtendedMarketHistory::class);
  foreach([0,1,2] as $i){if($i)$this->travel(1)->days();self::assertSame('STORED',$s->acquire($u->id,'FRED','DGS10',true)['status']);}
  self::assertSame(2,DB::table('ii_market_history_evidence')->count());
  $this->timeline($u->id,'MARKET','FRED','DGS10',hash('sha256',$a),hash('sha256',$b));
  self::assertSame(4.1,$s->read($u->id,'FRED','DGS10')['rows'][0]['value']);
  self::assertSame(4.2,$s->read($u->id,'FRED','DGS10','2025-02-03')['rows'][0]['value']);
  self::assertSame('ALREADY_STORED',$s->acquire($u->id,'FRED','DGS10')['status']);
  Http::assertSentCount(3);
  self::assertSame(3,DB::table('ii_temporal_observations')->count());
 }
 public function test_official_reference_recurrence_and_cutoff():void {
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $a=json_encode(['fields'=>['cik','name','ticker','exchange'],'data'=>[[320193,'Example A','AAPL','Nasdaq']]]);
  $b=json_encode(['fields'=>['cik','name','ticker','exchange'],'data'=>[[320193,'Example B','AAPL','Nasdaq']]]);
  Http::preventStrayRequests();Http::fake([OfficialMarketReferenceArchive::SEC_URL=>Http::sequence()->push($a)->push($b)->push($a)]);
  $s=app(OfficialMarketReferenceArchive::class);
  foreach([0,1,2] as $i){if($i)$this->travel(1)->days();self::assertSame('STORED',$s->acquire($u->id,'SEC_TICKERS','ALL','Fixture personal research authorization','research@example.com',true)['status']);}
  self::assertSame(2,DB::table('ii_official_market_reference_archives')->count());
  $this->timeline($u->id,'REFERENCE','SEC_TICKERS','ALL',hash('sha256',$a),hash('sha256',$b));
  self::assertSame('Example A',$s->issuerCandidates($u->id,'AAPL@XNAS')['rows'][0]['name']);
  self::assertSame('Example B',$s->issuerCandidates($u->id,'AAPL@XNAS','2025-02-03')['rows'][0]['name']);
  Http::assertSentCount(3);
 }
 public function test_sec_uploaded_recurrence_does_not_create_official_entitlement():void {
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $make=fn($v)=>json_encode(['cik'=>320193,'entityName'=>'Fixture','facts'=>['us-gaap'=>['Revenues'=>['units'=>['USD'=>[['start'=>'2024-01-01','end'=>'2024-12-31','val'=>$v,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-01-15']]]]]]]);
  $a=$make(1000);$b=$make(2000);$s=app(SecFundamentalArchive::class);
  Http::preventStrayRequests();Http::fake();
  foreach([$a,$b,$a] as $i=>$raw){if($i)$this->travel(1)->days();$s->importRaw($u->id,'320193',$raw);}
  self::assertSame(2,DB::table('ii_sec_uploaded_archives')->count());
  $this->timeline($u->id,'FUNDAMENTAL','USER_ATTESTED_SEC_JSON','0000320193',hash('sha256',$a),hash('sha256',$b));
  self::assertSame(hash('sha256',$a),$s->read($u->id,'320193')['source_sha256']);
  self::assertSame(hash('sha256',$b),$s->read($u->id,'320193',true,'2025-02-03')['source_sha256']);
  self::assertNull($s->read($u->id,'320193',false));Http::assertNothingSent();
 }
 public function test_publication_notice_recurrence_and_cache_hit():void {
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $link='https://www.federalreserve.gov/newsevents/test.htm';
  $make=fn($title)=>'<rss version="2.0"><channel><item><title>'.$title.'</title><link>'.$link.'</link><pubDate>Mon, 01 Jan 2024 12:00:00 GMT</pubDate></item></channel></rss>';
  $a=$make('First');$b=$make('Revised');
  Http::preventStrayRequests();Http::fake([EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>Http::sequence()->push($a)->push($b)->push($a)]);
  $s=app(EconomicEventWarehouse::class);
  foreach([0,1,2] as $i){if($i)$this->travel(1)->days();self::assertSame('STORED',$s->acquire($u->id,'FED_MONETARY')['status']);}
  self::assertSame(2,DB::table('ii_economic_event_versions')->count());
  $key=hash('sha256',$link);
  $this->timeline($u->id,'ECONOMIC','FED_MONETARY',$key,EconomicEventWarehouse::parse('FED_MONETARY',$a)[0]['version_hash'],EconomicEventWarehouse::parse('FED_MONETARY',$b)[0]['version_hash']);
  self::assertSame('First',$s->event($u->id,'FED_MONETARY',$key)['event']['title']);
  self::assertSame('Revised',$s->event($u->id,'FED_MONETARY',$key,'2025-02-03')['event']['title']);
  self::assertSame('COOLDOWN',$s->acquire($u->id,'FED_MONETARY')['status']);Http::assertSentCount(3);
 }
 public function test_legacy_content_and_atomic_rollback_are_explicit():void {
  $u=$this->owner();$this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
  $s=app(TemporalEvidence::class);$raw="observation_date,DGS10\n2025-01-02,4.1\n";$sha=hash('sha256',$raw);
  $url=ExtendedMarketHistory::spec('FRED','DGS10')['url'];
  DB::table('ii_market_history_evidence')->insert(['user_id'=>$u->id,'source'=>'FRED','identity'=>'DGS10','sha256'=>$sha,'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>$url,'acquired_at'=>'2025-01-30 00:00:00']);
  $legacy=$s->latest($u->id,'MARKET','FRED','DGS10');
  self::assertSame($sha,$legacy['content_sha256']);self::assertFalse((bool)$legacy['recorded']);
  try{DB::transaction(function()use($s,$u,$sha){$s->record($u->id,'MARKET','FRED','DGS10',$sha);throw new \RuntimeException('FIXTURE_ROLLBACK');});}catch(\RuntimeException $e){self::assertSame('FIXTURE_ROLLBACK',$e->getMessage());}
  self::assertSame(0,DB::table('ii_temporal_observations')->count());
  DB::table('ii_market_history_evidence')->update(['compressed_base64'=>\App\Services\MarketHistoryCompression::encode('corrupted bytes')]);
  $this->expectExceptionMessage('II_EXTENDED_INTEGRITY');
  app(ExtendedMarketHistory::class)->read($u->id,'FRED','DGS10');
 }
 public function test_other_user_cannot_read_temporal_history():void {
  $this->owner();$other=User::factory()->create();
  $this->expectExceptionMessage('II_TEMPORAL_OWNER');
  app(TemporalEvidence::class)->history($other->id,'MARKET','FRED','DGS10');
 }
}
