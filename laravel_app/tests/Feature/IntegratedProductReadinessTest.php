<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\IntegratedProductReadiness;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;
final class IntegratedProductReadinessTest extends TestCase{
 use RefreshDatabase;
 public function test_owner_checkpoint_is_read_only_and_keeps_admission_closed():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    Http::preventStrayRequests();Http::fake();
    $s=app(IntegratedProductReadiness::class);$r=$s->inspect($u->id);
    self::assertCount(12,$r['gaps']);self::assertSame('HOLD_FULL_PRODUCT_ACCEPTANCE',$r['status']);
    self::assertSame(0,$r['counts']['ii_pit_feature_snapshots']);self::assertSame(0,$r['counts']['ii_pit_outcome_labels']);
    self::assertSame([],$r['probe_errors']);self::assertSame('NOT_STORED',$r['twse_profile']['status']);self::assertSame('NOT_STORED',$r['twse_income']['status']);
    self::assertFalse($r['twse_daily_cycle']['enabled']);self::assertSame('DISABLED',$r['twse_daily_cycle']['status']);self::assertSame('DISABLED',$r['twse_research_plan']['status']);
    self::assertSame('NOT_STORED',$r['twse_revenue']['status']);self::assertSame('NOT_RUN',$r['twse_revenue']['provider_status']);self::assertFalse($r['twse_revenue']['automatic_acquisition_enabled']);self::assertSame(0,$r['twse_revenue']['requests']);
    self::assertSame('NOT_STORED',$r['twse_daily_index_closes']['status']);self::assertSame('NOT_RUN',$r['twse_daily_index_closes']['provider_status']);self::assertFalse($r['twse_daily_index_closes']['benchmark_verified']);self::assertFalse($r['twse_daily_index_closes']['automatic_acquisition_enabled']);self::assertSame(0,$r['twse_daily_index_closes']['requests']);
    self::assertSame('NOT_STORED',$r['twse_material_notices']['status']);self::assertSame('NOT_RUN',$r['twse_material_notices']['provider_status']);self::assertFalse($r['twse_material_notices']['automatic_acquisition_enabled']);self::assertSame(0,$r['twse_material_notices']['requests']);
    self::assertFalse($r['queues']['TWSE_MATERIAL_NOTICES']['enabled']);
    self::assertFalse($r['queues']['TWSE_BALANCE_GENERAL']['enabled']);self::assertSame('NOT_STORED',$r['twse_balance']['status']);
    self::assertFalse($r['predictive_admitted']);self::assertFalse($r['model_training_admitted']);self::assertFalse($r['trading_authorized']);
    self::assertSame(11,count(array_filter($r['gaps'],fn($g)=>$g['status']==='OPEN')));
    $this->actingAs($u)->get(route('ii.product-readiness'))->assertOk()->assertSee('Kesiapan penelitian')->assertSee('ABSTAIN')->assertSee('GAP-12')->assertSee('Laporan laba rugi TWSE')->assertHeader('Cache-Control','no-store, private');
    $this->artisan('ii:product-readiness',['--user'=>$u->id])->assertSuccessful();
    self::assertDatabaseCount('ii_pit_feature_snapshots',0);self::assertDatabaseCount('ii_shadow_decision_events',0);
    Http::assertNothingSent();
    $other=User::factory()->create(['ii_research_role'=>'analyst']);
    $this->actingAs($other)->get(route('ii.product-readiness'))->assertForbidden();
    $this->expectExceptionMessage('II_FINAL_READINESS_OWNER');$s->inspect($other->id);
 }
}
