<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\IssuerReferenceProfiles;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseBalanceEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseBalanceEvidenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_catalog_schema_strict_pilot_and_cutoff():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $p=['出表日期'=>'1141120','公司代號'=>'2330','公司名稱'=>'台積電','產業別'=>'24','外國企業註冊地國'=>'－','營利事業統一編號'=>'12345678','上市日期'=>'19940905'];
        $r=['出表日期'=>'1141120','年度'=>'114','季別'=>'3','公司代號'=>'2330','公司名稱'=>'台積電','流動資產'=>'600.00','非流動資產'=>'400.00','資產總計'=>'1000.00','流動負債'=>'200.00','非流動負債'=>'100.00','負債總計'=>'300.00','歸屬於母公司業主之權益合計'=>'690.00','權益總計'=>'700.00','每股參考淨值'=>''];
        $json=fn($v)=>json_encode([$v],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Http::preventStrayRequests();Http::fake([IssuerReferenceProfiles::TWSE_URL=>fn()=>Http::response($json($p)),TwseBalanceEvidence::URL=>fn()=>Http::response($json($r))]);
        $a=app(OfficialMarketReferenceArchive::class);$s=app(TwseBalanceEvidence::class);
        try{$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL','different rights reference, not approved');self::fail('Expected rights rejection');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_BALANCE_PILOT_SCOPE',$e->getMessage());}
        Http::assertNothingSent();
        self::assertSame('STORED',$a->acquire($u->id,'TWSE_ISSUER_PROFILES','ALL',IssuerReferenceProfiles::TWSE_RIGHTS)['status']);
        self::assertSame('STORED',$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL',TwseBalanceEvidence::RIGHTS)['status']);
        self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20')['status']);
        $this->travel(1)->days();
        $v=$s->inspect($u->id,'2330@XTAI','2025-11-21');
        self::assertSame('SOURCE_REPORTED_BALANCE_RESEARCH_ONLY',$v['status']);
        self::assertSame('1000.00',$v['row']['values']['total_assets_reported']);
        self::assertNull($v['row']['values']['book_value_per_share_reported']);
        self::assertSame('SOURCE_REPORTED_UNITS_NOT_VERIFIED',$v['row']['amount_basis']);
        self::assertSame(hash('sha256',$json($r)),$v['source_sha256']);
        self::assertFalse($v['valuation_admitted']);self::assertFalse($v['model_training_admitted']);
        $snapshot=app(\App\Services\PointInTimeFeatureStore::class)->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-01','2025-11-20','2025-11-21');
        $context=app(\App\Services\UnifiedPitContext::class)->build($u->id,$snapshot['id']);
        self::assertSame($v,$context['twse_balance_evidence']);
        self::assertEqualsWithDelta(30,$context['twse_reported_factors']['values']['twse_liabilities_assets_pct'],1e-10);
        self::assertEqualsWithDelta(300,$context['twse_reported_factors']['values']['twse_current_assets_liabilities_pct'],1e-10);
        self::assertSame('2025-Q3',$context['twse_reported_factors']['periods']['twse_liabilities_assets_pct']);
        self::assertFalse($context['model_training_admitted']);
        self::assertFalse($context['predictive_admitted']);
        self::assertArrayNotHasKey('basis_review',$context['twse_balance_evidence']);
        self::assertSame($context,app(\App\Services\UnifiedPitContext::class)->read($u->id,$context['id']));
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL',TwseBalanceEvidence::RIGHTS)['status']);
        try{$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL',TwseBalanceEvidence::RIGHTS,'',true);self::fail('Expected refresh rejection');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_BALANCE_PILOT_SCOPE',$e->getMessage());}
        self::assertSame(0,\Illuminate\Support\Facades\Artisan::call('ii:twse-balance',['identity'=>'2330@XTAI','--user'=>$u->id]));
    $output=\Illuminate\Support\Facades\Artisan::output();
    self::assertMatchesRegularExpression('/\A[\x09\x0a\x0d\x20-\x7e]+\z/D',$output);
    self::assertSame('台積電',json_decode($output,true,32,JSON_THROW_ON_ERROR)['row']['company_name_reported']);
        Http::assertSentCount(2);
        $this->expectExceptionMessage('II_TWSE_INCOME_DUPLICATE');TwseBalanceEvidence::normalize([$r,$r]);
    }

    public function test_schema_failure_cannot_store_unverified_bytes():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake([TwseBalanceEvidence::URL=>Http::response('[{"年度":"115"}]',200)]);
        $a=app(OfficialMarketReferenceArchive::class);
        self::assertSame('RETRY',$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL',TwseBalanceEvidence::RIGHTS)['status']);
        self::assertNull($a->read($u->id,TwseBalanceEvidence::SOURCE,'ALL'));
        self::assertSame('COOLDOWN',$a->acquire($u->id,TwseBalanceEvidence::SOURCE,'ALL',TwseBalanceEvidence::RIGHTS)['status']);
        Http::assertSentCount(1);
    }

    public function test_verified_balance_pilot_can_be_enabled_for_bounded_continuity():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $r=['出表日期'=>'1141120','年度'=>'114','季別'=>'3','公司代號'=>'2330','公司名稱'=>'Fixture issuer','流動資產'=>'600.00','非流動資產'=>'400.00','資產總計'=>'1000.00','流動負債'=>'200.00','非流動負債'=>'100.00','負債總計'=>'300.00','歸屬於母公司業主之權益合計'=>'690.00','權益總計'=>'700.00','每股參考淨值'=>''];
        $status=200;
        Http::preventStrayRequests();Http::fake([TwseBalanceEvidence::URL=>function()use(&$r,&$status){return Http::response(json_encode([$r],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$status);}]);
        $a=app(OfficialMarketReferenceArchive::class);
        $q=app(\App\Services\ExtendedHistoryQueue::class);
        $source=TwseBalanceEvidence::SOURCE;$rights=TwseBalanceEvidence::RIGHTS;
        try{$q->seed($u->id,$source);self::fail('Missing pilot must not seed');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REFERENCE_PILOT_REQUIRED',$e->getMessage());}
        Http::assertNothingSent();
        $first=$a->acquire($u->id,$source,'ALL',$rights);
        self::assertSame('STORED',$first['status']);
        $q->seed($u->id,$source);
        self::assertTrue($q->configure($u->id,$source,true,$rights)['enabled']);
        self::assertSame('ALREADY_STORED',$q->tick($u->id,$source)['status']);
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$source,'ALL',$rights,'',true)['status']);
        Http::assertSentCount(1);
        $this->travel(7)->days();$r['出表日期']='1141127';$r['資產總計']='1001.00';
        $second=$q->tick($u->id,$source);
        self::assertSame('STORED',$second['status']);self::assertNotSame($first['source_sha256'],$second['source_sha256']);
        Http::assertSentCount(2);
        $this->travel(7)->days();$status=402;
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$source)['status']);
        self::assertSame('BLOCKED_COST',$q->status($u->id,$source)['provider_status']);
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$source)['status']);
        self::assertSame($second['source_sha256'],$a->read($u->id,$source,'ALL')['source_sha256']);
        Http::assertSentCount(3);
        // Both locally observed versions remain available; no new request.
        $old=$a->balanceHistory($u->id,'2330@XTAI','2025-11-27');
        self::assertSame(1,$old['total_observations']);
        self::assertSame($first['source_sha256'],$old['versions'][0]['source_sha256']);
        $all=$a->balanceHistory($u->id,'2330@XTAI');
        self::assertSame(2,$all['total_observations']);
        self::assertSame($second['source_sha256'],$all['versions'][0]['source_sha256']);
        self::assertSame('1001.00',$all['versions'][0]['rows'][0]['values']['total_assets_reported']);
        self::assertSame('1000.00',$all['versions'][1]['rows'][0]['values']['total_assets_reported']);
        self::assertSame($rights,$all['versions'][0]['rights_reference']);
        foreach(['historical_identity_verified','original_filing_vintage_verified','valuation_admitted','model_training_admitted','predictive_admitted','trading_authorized'] as $flag)self::assertFalse($all[$flag]);
        self::assertSame([],$a->balanceHistory($u->id,'9999@XTAI')['versions'][0]['rows']);
        self::assertSame([],$a->balanceHistory($u->id,'2330@XTAI',null,2)['versions']);
        $this->artisan('ii:twse-balance',['identity'=>'2330@XTAI','--user'=>$u->id,'--history'=>true])->assertSuccessful();
        $this->artisan('ii:twse-balance',['identity'=>'2330@XTAI','--user'=>$u->id,'--history'=>true,'--basis'=>true])->assertExitCode(1);
        Http::assertSentCount(3);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->expectExceptionMessage('II_OFFICIAL_REFERENCE_OWNER');$a->balanceHistory($other->id,'2330@XTAI');
    }
}
