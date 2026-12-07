<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\SecFundamentalArchive;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class SecFundamentalArchiveTest extends TestCase {
 use RefreshDatabase;
 public function test_cli_uses_verified_runtime_bundle_when_configured():void {
  $root=sys_get_temp_dir().DIRECTORY_SEPARATOR.'ii-ca-'.bin2hex(random_bytes(8));
  mkdir($root.DIRECTORY_SEPARATOR.'certs',0700,true);
  $path=$root.DIRECTORY_SEPARATOR.'certs'.DIRECTORY_SEPARATOR.'cacert.pem';
  try {
   $fixture=str_repeat("-----BEGIN CERTIFICATE-----\n".str_repeat('A',1600)."\n-----END CERTIFICATE-----\n",80);
   file_put_contents($path,$fixture);file_put_contents(dirname($path).DIRECTORY_SEPARATOR.'cacert.metadata.json',json_encode(['sha256'=>hash('sha256',$fixture)]));
   $options=\App\Services\SecOfficialCompanyFactsService::tlsOptions($root,'cli',true);
   self::assertSame(realpath($path),$options['verify']);self::assertFalse($options['allow_redirects']);
   file_put_contents($path,'invalid');
   $this->expectException(\InvalidArgumentException::class);
   \App\Services\SecOfficialCompanyFactsService::tlsOptions($root,'cli',true);
  } finally {unlink($path);unlink(dirname($path).DIRECTORY_SEPARATOR.'cacert.metadata.json');rmdir(dirname($path));rmdir($root);}
 }
 public function test_official_archive_reuse_and_integrity():void {
  $u=User::factory()->create();$u->forceFill(['ii_research_role'=>'analyst'])->save();
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $fact=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-02-15'];
  $raw=json_encode(['cik'=>320193,'entityName'=>'Synthetic test only','facts'=>['us-gaap'=>['Revenues'=>['units'=>['USD'=>[$fact]]]]]]);
  Http::preventStrayRequests();Http::fake(['https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json'=>Http::response($raw,200,['Content-Type'=>'application/json'])]);
  $s=app(SecFundamentalArchive::class);
  $upload=$s->importRaw($u->id,'320193',$raw);
  self::assertSame('UPLOADED',$upload['status']);
  self::assertSame('ALREADY_UPLOADED',$s->importRaw($u->id,'320193',$raw)['status']);
  self::assertSame('USER_ATTESTED_SEC_JSON',$s->analysis($u->id,'320193')['origin']);
  self::assertNull($s->read($u->id,'320193',false));Http::assertNothingSent();
  $a=$s->acquire($u->id,'320193','research@example.com');
  self::assertSame('STORED',$a['status']);self::assertSame('SEC_OFFICIAL_API',$a['origin']);self::assertSame(hash('sha256',$raw),$a['source_sha256']);
  self::assertSame('ALREADY_STORED',$s->acquire($u->id,'320193','')['status']);
  self::assertFalse($s->analysis($u->id,'320193')['valuation_admitted']);Http::assertSentCount(1);
  DB::table('ii_sec_fundamental_archives')->update(['source_sha256'=>str_repeat('0',64)]);
  $this->expectException(\RuntimeException::class);$s->read($u->id,'320193');
 }

 public function test_filing_history_preserves_quarterly_versions_without_backdating_or_ytd_mix():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
  $annual=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-02-15'];
  $q=['start'=>'2025-04-01','end'=>'2025-06-30','val'=>300,'accn'=>'0000320193-25-000002','fp'=>'Q2','form'=>'10-Q','filed'=>'2025-08-01'];
  $rev=array_replace($q,['val'=>330,'accn'=>'0000320193-25-000003','form'=>'10-Q/A','filed'=>'2025-09-01']);
  $gaap=['Revenues'=>['units'=>['USD'=>[$annual,$q,$rev]]],
      'NetIncomeLoss'=>['units'=>['USD'=>[array_replace($q,['val'=>30]),array_replace($rev,['val'=>33])]]],
      'Assets'=>['units'=>['USD'=>[array_diff_key(array_replace($q,['val'=>600]),['start'=>true]),array_diff_key(array_replace($rev,['val'=>660]),['start'=>true])]]],
      'NetCashProvidedByUsedInOperatingActivities'=>['units'=>['USD'=>[array_replace($q,['start'=>'2025-01-01','val'=>80])]]]];
  $raw=json_encode(['cik'=>320193,'entityName'=>'Synthetic fixture','facts'=>['us-gaap'=>$gaap]],JSON_THROW_ON_ERROR);
  $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
  Http::preventStrayRequests();Http::fake(['https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json'=>Http::response($raw,200,['Content-Type'=>'application/json'])]);
  $s=app(SecFundamentalArchive::class);
  self::assertSame('STORED',$s->acquire($u->id,'320193','research@example.com')['status']);
  self::assertSame(1,$s->read($u->id,'320193',false)['period_count']);
  self::assertNull($s->filingHistory($u->id,'320193','2025-08-02','2025-08-02'));
  $h=$s->filingHistory($u->id,'320193','2025-09-01');
  self::assertSame('RECONSTRUCTED_FROM_LATER_ARCHIVE',$h['information_mode']);
  self::assertSame(2,$h['observations']);
  $v=$h['latest_as_filed']['QUARTER_DURATION']['row'];
  self::assertSame('300',$v['values']['revenue']);
  self::assertSame('2025-08-02',$v['available_no_earlier_than_day']);
  self::assertNull($v['values']['operating_cash_flow']);
  self::assertEqualsWithDelta(10,$v['factors']['net_margin_pct'],1e-10);
  self::assertEqualsWithDelta(5,$v['factors']['income_assets_pct'],1e-10);
  $next=$s->filingHistory($u->id,'320193','2025-09-02');
  self::assertSame(3,$next['observations']);
  self::assertSame('330',$next['latest_as_filed']['QUARTER_DURATION']['row']['values']['revenue']);
  self::assertSame(2,$next['latest_as_filed']['QUARTER_DURATION']['row']['period_version_number']);
  self::assertSame('300',$next['rows'][1]['values']['revenue']);
  self::assertSame(hash('sha256',$raw),$next['source_sha256']);
  self::assertFalse($next['publication_vintage_verified']);self::assertFalse($next['model_training_admitted']);
  $this->travel(1)->days();
  self::assertSame('LOCAL_OBSERVATION_BEFORE_FILING_CUTOFF',$s->filingHistory($u->id,'320193','2025-11-21','2025-11-21')['information_mode']);
  Http::assertSentCount(1);$this->travelBack();
 }

 public function test_reconstructed_sec_panel_does_not_backdate_filing_or_compress_price_gaps():void{
  $s=app(\App\Services\UnifiedFactorResearch::class);
  $method=new \ReflectionMethod($s,'historicalSecRows');
  $start=new \DateTimeImmutable('2024-01-01');$prices=[];
  for($i=0;$i<271;$i++)$prices[]=['date'=>$start->modify('+'.$i.' days')->format('Y-m-d'),'close'=>100+$i+($i%5),'volume'=>1000,'source_sha256'=>str_repeat('a',64)];
  $fact=['period_kind'=>'QUARTER_DURATION','period_end'=>'2023-12-31','filed'=>'2024-01-21','available_no_earlier_than_day'=>'2024-01-22','accession'=>'0000320193-24-000001','period_version_number'=>1,'factors'=>['net_margin_pct'=>10.0,'income_assets_pct'=>3.0]];
  $revision=array_replace($fact,['filed'=>'2024-01-26','available_no_earlier_than_day'=>'2024-01-27','accession'=>'0000320193-24-000002','period_version_number'=>2,'factors'=>['net_margin_pct'=>20.0,'income_assets_pct'=>4.0]]);
  $panel=$method->invoke($s,$prices,[$fact,$revision]);
  self::assertSame(50,$panel['candidate_windows']);
  self::assertNull($panel['rows'][0]['x']['quarter_margin']); // filed on anchor date
  self::assertSame(10.0,$panel['rows'][1]['x']['quarter_margin']);
  self::assertSame(20.0,$panel['rows'][2]['x']['quarter_margin']);
  self::assertSame('2024-02-01',$panel['rows'][2]['entry']);
  self::assertSame('2024-02-05',$panel['rows'][2]['end']);
  $replay=new \ReflectionMethod($s,'replayFamily');
  $f=$replay->invoke($s,$panel['rows'],[],['momentum_5','momentum_20','volatility_20']);
  self::assertGreaterThan(0,$f['matured_predictions']);
  foreach($f['records'] as $r)self::assertLessThan($r['date'].' 00:00:00',$r['last_mature_at']);
  $profit=new \ReflectionMethod($s,'historicalProfitMetrics');
  $result=$profit->invoke($s,$f,['buy_bps'=>10.0,'sell_bps'=>30.0]);
  self::assertSame(0.0,$result['methods']['CASH']['compounded_price_proxy_net_pct']);
  self::assertGreaterThan(0,$result['methods']['ALWAYS']['trades']);
  $prices[21]['volume']=0;
  $gap=$method->invoke($s,$prices,[$fact,$revision]);
  self::assertNull($gap['rows'][0]['y']);
  self::assertGreaterThan(0,$gap['skipped_feature_windows']);
  self::assertSame(1,$gap['unresolved_outcome_windows']);
 }
 public function test_historical_sec_replay_without_local_candidate_never_fetches():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  Http::preventStrayRequests();Http::fake();
  $r=app(\App\Services\UnifiedFactorResearch::class)->historicalSecRegression($u->id,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE','2024-01-01','2025-02-21','2025-12-01',['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame('MISSING_ISSUER_CANDIDATE',$r['status']);self::assertFalse($r['predictive_admitted']);self::assertSame(0,$r['requests']);Http::assertNothingSent();
 }

 public function test_historical_sec_replay_joins_verified_local_archives_without_new_requests():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
  $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
  $ref=\App\Services\OfficialMarketReferenceArchive::class;$mh=\App\Services\MarketHistoryRawPilot::class;
  $ticker=json_encode(['fields'=>['cik','name','ticker','exchange'],'data'=>[[320193,'Fixture issuer','AAPL','Nasdaq']]],JSON_THROW_ON_ERROR);
  $annual=['start'=>'2024-01-01','end'=>'2024-12-31','val'=>1000,'accn'=>'0000320193-25-000001','fp'=>'FY','form'=>'10-K','filed'=>'2025-02-15'];
  $q=['start'=>'2025-04-01','end'=>'2025-06-30','val'=>300,'accn'=>'0000320193-25-000002','fp'=>'Q2','form'=>'10-Q','filed'=>'2025-08-01'];
  $facts=json_encode(['cik'=>320193,'entityName'=>'Fixture issuer','facts'=>['us-gaap'=>[
      'Revenues'=>['units'=>['USD'=>[$annual,$q]]],
      'NetIncomeLoss'=>['units'=>['USD'=>[array_replace($q,['val'=>30])]]],
      'Assets'=>['units'=>['USD'=>[array_diff_key(array_replace($q,['val'=>600]),['start'=>true])]]]]]],JSON_THROW_ON_ERROR);
  $bars=[];$d=new \DateTimeImmutable('2025-07-01');
  while(count($bars)<80){
      if((int)$d->format('N')<=5){
          $p=100+count($bars);
          $bars[]=json_encode(['symbol'=>'AAPL','symbol_id'=>1,'is_gap'=>false,'gap_fill_method'=>0,'timestamp'=>$d->format('Y-m-d').'T00:00:00Z',
              'open'=>$p,'high'=>$p+1,'low'=>$p-1,'close'=>$p,'volume'=>1000],JSON_THROW_ON_ERROR);
      }
      $d=$d->modify('+1 day');
  }
  $raw=implode("\n",$bars)."\n";
  Http::preventStrayRequests();Http::fake([
    $ref::SEC_URL=>Http::response($ticker,200,['Content-Type'=>'application/json']),
    'https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json'=>Http::response($facts,200,['Content-Type'=>'application/json']),
    $mh::URL=>Http::response($raw,200,['Content-Type'=>'application/x-ndjson','X-Row-Count'=>'80','X-Bars-Charged'=>'0'])
  ]);
  self::assertSame('STORED',app($ref)->acquire($u->id,'SEC_TICKERS','ALL',SecFundamentalArchive::RIGHTS,'research@example.com')['status']);
  self::assertSame('STORED',app(SecFundamentalArchive::class)->acquire($u->id,'320193','research@example.com')['status']);
  self::assertSame('STORED',app($mh)->acquire($u->id)['status']);
  $this->travel(1)->days();
  $s=app(\App\Services\UnifiedFactorResearch::class);
  $r=$s->historicalSecRegression($u->id,'AAPL@XNAS','MARKET_HISTORY','2025-07-01','2025-11-19','2025-11-21',['buy_bps'=>10,'sell_bps'=>30]);
  self::assertSame('INSUFFICIENT_MATCHED_SAMPLE',$r['status']);
  self::assertSame(80,$r['price_observations']);
  self::assertSame(hash('sha256',$facts),$r['filing_source_sha256']);
  self::assertSame([hash('sha256',$raw)],$r['price_source_hashes']);
  self::assertSame('SEC:0000320193',$r['issuer_candidate']['issuer_id']);
  self::assertNull($r['panel'][0]['x']['quarter_margin']);
  self::assertSame(10.0,$r['panel'][1]['x']['quarter_margin']);
  self::assertSame(1,$r['distinct_quarter_accessions']);
  self::assertFalse($r['predictive_admitted']);
  self::assertSame($r['report_sha256'],$s->historicalSecRegression($u->id,'AAPL@XNAS','MARKET_HISTORY','2025-07-01','2025-11-19','2025-11-21',['buy_bps'=>10,'sell_bps'=>30])['report_sha256']);
  Http::assertSentCount(3);$this->travelBack();
 }

 public function test_sec_oversize_without_content_length_and_access_denial_are_contained():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-07 12:00:00','UTC'));
  $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
  // A chunked/unknown-length oversized response must be stopped by the
  // streaming byte limit, not by Content-Length or JSON validation.
  $oversize=str_repeat('x',\App\Services\SecOfficialCompanyFactsService::MAX_BYTES+1);
  Http::preventStrayRequests();Http::fake(['https://data.sec.gov/*'=>Http::sequence()
      ->push($oversize,200,['Content-Type'=>'application/json'])->push('',401)]);
  unset($oversize);
  $s=app(SecFundamentalArchive::class);
  $a=$s->acquire($u->id,'320193','research@example.com');
  self::assertSame('RETRY',$a['status']);self::assertSame('SEC_RESPONSE_SIZE',$a['reason']);
  self::assertDatabaseCount('ii_sec_fundamental_archives',0);
  self::assertSame('WAIT',$s->acquire($u->id,'789019','research@example.com')['status']);
  Http::assertSentCount(1);
  $this->travel(1)->days();$this->travel(1)->seconds();
  $b=$s->acquire($u->id,'789019','research@example.com');
  self::assertSame('ACCESS_DENIED',$b['status']);self::assertSame('SEC_HTTP_401',$b['reason']);
  self::assertSame('WAIT',$s->acquire($u->id,'320193','research@example.com')['status']);
  self::assertDatabaseCount('ii_sec_fundamental_archives',0);
  Http::assertSentCount(2);$this->travelBack();
 }
}
