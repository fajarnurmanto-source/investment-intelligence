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
}
