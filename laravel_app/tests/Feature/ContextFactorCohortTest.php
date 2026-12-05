<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\IssuerReferenceProfiles;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\PointInTimeFeatureStore;
use App\Services\UnifiedPitContext;
use App\Services\UnifiedFactorResearch;
use App\Services\ScientificValidationReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ContextFactorCohortTest extends TestCase{
 use RefreshDatabase;
 public function test_industry_groups_require_explicit_same_snapshot_context_and_preserve_admission_hold():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 12:00:00','UTC'));
    $codes=['2330','2317','2303','2454','2308'];$profiles=[];
    foreach($codes as $code)$profiles[]=['出表日期'=>'1140201','公司代號'=>$code,'公司名稱'=>'Fixture issuer','產業別'=>'24','外國企業註冊地國'=>'－','營利事業統一編號'=>'12345678','上市日期'=>'19940905'];
    Http::preventStrayRequests();Http::fake([IssuerReferenceProfiles::TWSE_URL=>fn()=>Http::response(json_encode($profiles,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE))]);
    self::assertSame('STORED',app(OfficialMarketReferenceArchive::class)->acquire($u->id,'TWSE_ISSUER_PROFILES','ALL',IssuerReferenceProfiles::TWSE_RIGHTS)['status']);
    for($i=0;$i<21;$i++){
        $day=(new \DateTimeImmutable('2025-01-01'))->modify('+'.$i.' days')->format('Ymd');$rows=[];
        foreach($codes as $k=>$code){
            $close=100+($k+1)*$i;
            $rows[]=['Date'=>$day,'Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>(string)$close,'HighestPrice'=>(string)($close+1),'LowestPrice'=>(string)($close-1),'ClosingPrice'=>(string)$close,'TradeVolume'=>'1000'];
        }
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
    }
    $this->travel(1)->days();$store=app(PointInTimeFeatureStore::class);$ctx=app(UnifiedPitContext::class);$ids=[];$contexts=[];
    foreach($codes as $code){
        $p=$store->build($u->id,$code.'@XTAI','TWSE_DAILY','2025-01-01','2025-01-21','2025-02-02');
        $ids[]=$p['id'];$contexts[]=$ctx->build($u->id,$p['id'])['id'];
    }
    $s=app(UnifiedFactorResearch::class);
    self::assertSame(5,$s->study($u->id,$ids,'reported_industry')['unclassified']);
    $r=$s->study($u->id,$ids,'reported_industry',$contexts);
    self::assertSame(0,$r['unclassified']);self::assertSame('SOURCE_REPORTED_INDUSTRY_GROUPS_ONLY',$r['sector_status']);
    self::assertCount(1,$r['groups']);$g=reset($r['groups']);self::assertSame(5,$g['members']);
    $by=array_column($r['rows'],null,'identity');
    self::assertSame(0.0,$by['2330@XTAI']['percentiles']['momentum_20']);
    self::assertSame(100.0,$by['2308@XTAI']['percentiles']['momentum_20']);
    self::assertNull($by['2308@XTAI']['raw']['quality_roe']);self::assertNotNull($by['2308@XTAI']['context_sha256']);
    self::assertSame($r['study_sha256'],$s->study($u->id,array_reverse($ids),'reported_industry',array_reverse($contexts))['study_sha256']);
    self::assertFalse($r['model_training_admitted']);self::assertFalse($r['predictive_admitted']);
    $cohort=app(ScientificValidationReadiness::class)->inspect($u->id,[$ids[0],$ids[1]]);
    self::assertSame('EXPLICIT_NONREPRESENTATIVE_COHORT',$cohort['selection_scope']);
    self::assertSame(2,$cohort['selected_snapshot_count']);self::assertSame(0,$cohort['selected_label_count']);
    self::assertSame('HOLD_REAL_DATA_ADMISSION',$cohort['status']);self::assertFalse($cohort['holdout_frozen']);
    self::assertSame([], $cohort['folds']);Http::assertSentCount(1);
    $this->expectExceptionMessage('II_FACTOR_CONTEXT_SCOPE');$s->study($u->id,[$ids[0]],'reported_industry',[$contexts[1]]);
 }
 public function test_explicit_cohort_rejects_foreign_or_missing_snapshot():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->artisan('ii:validation-readiness',['action'=>'inspect','--user'=>$u->id,'--snapshots'=>'1,,2'])->expectsOutput('II_VALIDATION_SELECTION')->assertExitCode(1);
    $this->artisan('ii:validation-readiness',['action'=>'inspect','--user'=>$u->id,'--snapshots'=>'999999'])->expectsOutput('II_VALIDATION_SELECTION_SCOPE')->assertExitCode(1);
    $this->expectExceptionMessage('II_VALIDATION_SELECTION_SCOPE');
    app(ScientificValidationReadiness::class)->inspect($u->id,[999999]);
 }
}
