<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\IssuerReferenceProfiles;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IssuerReferenceProfilesTest extends TestCase{
 use RefreshDatabase;
 public function test_twse_reported_profile_cutoff_and_source_identity():void{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $fixture=['出表日期'=>'1140203','公司代號'=>'2330','公司名稱'=>'Fixture issuer','產業別'=>'24','外國企業註冊地國'=>'－ ','營利事業統一編號'=>'12345678','上市日期'=>'19940905','董事長'=>'not in normalized profile'];
  $raw=json_encode([$fixture],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
  Http::preventStrayRequests();Http::fake([IssuerReferenceProfiles::TWSE_URL=>fn()=>Http::response($raw)]);
  $s=app(OfficialMarketReferenceArchive::class);
  self::assertSame('STORED',$s->acquire($u->id,'TWSE_ISSUER_PROFILES','ALL',IssuerReferenceProfiles::TWSE_RIGHTS)['status']);
  $p=app(IssuerReferenceProfiles::class);
  $r=$p->inspect($u->id,'2330@XTAI');
  self::assertSame('CURRENT_REPORTED_PROFILE',$r['status']);self::assertSame('24',$r['profile']['industry_code']);
  self::assertSame('12345678',$r['profile']['registration_number_reported']);self::assertNull($r['profile']['domicile_country']);
  self::assertNull($r['profile']['headquarters_country']);self::assertSame('TW',$r['profile']['listing_country']);
  self::assertFalse($r['historical_identity_verified']);self::assertSame(hash('sha256',$raw),$r['source_sha256']);
  self::assertArrayNotHasKey('董事長',$r['profile']);
  self::assertSame('MISSING',$p->inspect($u->id,'2330@XTAI',now('UTC')->toDateString())['status']);
  self::assertSame('MISSING',$p->inspect($u->id,'2331@XTAI')['status']);Http::assertSentCount(1);
  $this->expectExceptionMessage('II_ISSUER_PROFILE_DUPLICATE');IssuerReferenceProfiles::twse([$fixture,$fixture]);
 }
 public function test_sec_fields_preserve_reported_codes_without_country_inference():void{
  $p=IssuerReferenceProfiles::secFields(['sic'=>'3674','sicDescription'=>'Semiconductors','stateOfIncorporation'=>'DE','addresses'=>['business'=>['stateOrCountry'=>'CA']]]);
  self::assertSame('3674',$p['industry_code']);self::assertSame('DE',$p['incorporation_code_reported']);self::assertSame('CA',$p['business_address_code_reported']);
  self::assertNull($p['domicile_country']);self::assertNull($p['headquarters_country']);
  self::assertNull(IssuerReferenceProfiles::secFields([])['industry_code']);
 }
}
