<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\IssuerReferenceProfiles;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\PointInTimeFeatureStore;
use App\Services\TwseIncomeEvidence;
use App\Services\UnifiedPitContext;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseIncomeEvidenceTest extends TestCase{
 use RefreshDatabase;
 public function test_exact_source_current_profile_cutoff_and_immutable_context():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
    $p=['出表日期'=>'1141120','公司代號'=>'2330','公司名稱'=>'台積電','產業別'=>'24','外國企業註冊地國'=>'－','營利事業統一編號'=>'12345678','上市日期'=>'19940905'];
    $r=['出表日期'=>'1141120','年度'=>'114','季別'=>'3','公司代號'=>'2330','公司名稱'=>'台積電','營業收入'=>'100000.00','營業成本'=>'40000.00','營業毛利（毛損）'=>'60000.00','營業利益（損失）'=>'50000.00','本期淨利（淨損）'=>'40000.00','淨利（淨損）歸屬於母公司業主'=>'39000.00','基本每股盈餘（元）'=>''];
    $json=fn($v)=>json_encode([$v],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    Http::preventStrayRequests();Http::fake([IssuerReferenceProfiles::TWSE_URL=>fn()=>Http::response($json($p)),TwseIncomeEvidence::URL=>fn()=>Http::response($json($r))]);
    $a=app(OfficialMarketReferenceArchive::class);
    self::assertSame('STORED',$a->acquire($u->id,'TWSE_ISSUER_PROFILES','ALL',IssuerReferenceProfiles::TWSE_RIGHTS)['status']);
    self::assertSame('STORED',$a->acquire($u->id,TwseIncomeEvidence::SOURCE,'ALL',TwseIncomeEvidence::RIGHTS)['status']);
    $s=app(TwseIncomeEvidence::class);
    self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20')['status']);
    $this->travel(1)->days();
    $v=$s->inspect($u->id,'2330@XTAI','2025-11-21');
    self::assertSame('SOURCE_REPORTED_PERIOD_RESEARCH_ONLY',$v['status']);
    self::assertSame('100000.00',$v['row']['values']['revenue_reported']);self::assertNull($v['row']['values']['basic_eps_reported']);
    self::assertSame(3,$v['row']['quarter_reported']);self::assertSame(2025,$v['row']['fiscal_year_reported']);
    self::assertSame(hash('sha256',$json($r)),$v['source_sha256']);
    self::assertFalse($v['ttm_verified']);self::assertFalse($v['model_training_admitted']);
    $p=app(PointInTimeFeatureStore::class)->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-01','2025-11-20','2025-11-21');
    $ctx=app(UnifiedPitContext::class)->build($u->id,$p['id']);
    self::assertSame($v,$ctx['twse_income_evidence']);self::assertFalse($ctx['predictive_admitted']);
    self::assertSame('HOLD',$ctx['supplemental_fundamental']['status']);
    self::assertSame(0,\Illuminate\Support\Facades\Artisan::call('ii:twse-income',['identity'=>'2330@XTAI','--user'=>$u->id]));
    $output=\Illuminate\Support\Facades\Artisan::output();
    self::assertMatchesRegularExpression('/\A[\x09\x0a\x0d\x20-\x7e]+\z/D',$output);
    self::assertSame('台積電',json_decode($output,true,32,JSON_THROW_ON_ERROR)['row']['company_name_reported']);
    Http::assertSentCount(2);
    $this->expectExceptionMessage('II_TWSE_INCOME_DUPLICATE');TwseIncomeEvidence::normalize([$r,$r]);
 }

 public function test_version_history_preserves_reported_period_revisions_without_vintage_claims():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
    $r=['出表日期'=>'1141120','年度'=>'114','季別'=>'3','公司代號'=>'2330','公司名稱'=>'Fixture issuer','營業收入'=>'100000.00','營業成本'=>'40000.00','營業毛利（毛損）'=>'60000.00','營業利益（損失）'=>'50000.00','本期淨利（淨損）'=>'40000.00','淨利（淨損）歸屬於母公司業主'=>'39000.00','基本每股盈餘（元）'=>''];
    Http::preventStrayRequests();
    Http::fake([TwseIncomeEvidence::URL=>function()use(&$r){return Http::response(json_encode([$r],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE));}]);
    $a=app(OfficialMarketReferenceArchive::class);
    $first=$a->acquire($u->id,TwseIncomeEvidence::SOURCE,'ALL',TwseIncomeEvidence::RIGHTS);
    self::assertSame('STORED',$first['status']);
    $this->travel(1)->days();
    $r['出表日期']='1141121';$r['營業收入']='100001.00';
    $second=$a->acquire($u->id,TwseIncomeEvidence::SOURCE,'ALL',TwseIncomeEvidence::RIGHTS,'',true);
    self::assertSame('STORED',$second['status']);
    $this->travel(1)->days();
    $old=$a->incomeHistory($u->id,'2330@XTAI','2025-11-21');
    self::assertSame(1,$old['total_observations']);self::assertSame($first['source_sha256'],$old['versions'][0]['source_sha256']);
    $all=$a->incomeHistory($u->id,'2330@XTAI','2025-11-22');
    self::assertSame(2,$all['total_observations']);self::assertSame($second['source_sha256'],$all['versions'][0]['source_sha256']);
    self::assertSame('100001.00',$all['versions'][0]['rows'][0]['values']['revenue_reported']);
    self::assertSame('100000.00',$all['versions'][1]['rows'][0]['values']['revenue_reported']);
    self::assertSame(3,$all['versions'][0]['rows'][0]['quarter_reported']);
    self::assertSame(TwseIncomeEvidence::RIGHTS,$all['versions'][0]['rights_reference']);
    self::assertFalse($all['original_filing_vintage_verified']);self::assertFalse($all['model_training_admitted']);self::assertFalse($all['predictive_admitted']);
    self::assertSame([],$a->incomeHistory($u->id,'2330@XTAI',null,2)['versions']);
    self::assertSame([],$a->incomeHistory($u->id,'9999@XTAI')['versions'][0]['rows']);
    $this->artisan('ii:twse-income',['identity'=>'2330@XTAI','--user'=>$u->id,'--history'=>true])->assertSuccessful();
    Http::assertSentCount(2);
    $other=User::factory()->create(['ii_research_role'=>'analyst']);
    $this->expectExceptionMessage('II_OFFICIAL_REFERENCE_OWNER');$a->incomeHistory($other->id,'2330@XTAI');
 }
}
