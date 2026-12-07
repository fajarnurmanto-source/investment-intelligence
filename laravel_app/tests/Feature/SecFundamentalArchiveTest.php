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
}
