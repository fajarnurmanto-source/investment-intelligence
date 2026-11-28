<?php

namespace Tests\Feature;

use App\Services\GlobalMarketPilot;
use App\Services\SecOfficialCompanyFactsService;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalMarketPilotTest extends TestCase
{
    public function test_catalog_preserves_provider_cost_gate(): void
    {
        Http::fake();
        $this->app->instance(ZeroCostAcquisitionPolicy::class, new ZeroCostAcquisitionPolicy);
        $r=app(GlobalMarketPilot::class)->catalog();
        $this->assertSame('USD',$r['instruments']['AAPL@XNAS']['currency']);
        $this->assertSame('IDR',$r['instruments']['BBCA@XIDX']['currency']);
        $this->assertSame('BLOCKED_COST_UNVERIFIED',$r['provider_policy']['twelve_data']);
        $this->assertFalse($r['admitted']);
        Http::assertNothingSent();
        $this->expectExceptionMessage('II_ZERO_COST_PROVIDER_UNVERIFIED');
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET','https://api.twelvedata.com/time_series'));
    }

    public function test_confirmation_required_before_fetch(): void
    {
        Http::fake();
        try {
            app(GlobalMarketPilot::class)->fundamentals('AAPL@XNAS','research@example.org',false);
            $this->fail('Confirmation gate did not reject');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('II_GLOBAL_CONFIRMATION_REQUIRED',$e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_unsupported_sec_identity_is_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_SEC_PILOT_UNSUPPORTED');
        app(GlobalMarketPilot::class)->fundamentals('BBCA@XIDX','research@example.org',true);
    }

    public function test_existing_sec_connector_is_reused_without_storage_claim(): void
    {
        $mock=\Mockery::mock(SecOfficialCompanyFactsService::class);
        $mock->shouldReceive('downloadAndNormalize')->once()->with('0000320193','research@example.org')->andReturn([
            'fetch_url'=>'https://data.sec.gov/api/xbrl/companyfacts/CIK0000320193.json',
            'source_sha256'=>str_repeat('a',64),'fetched_at'=>'2026-01-01T00:00:00Z',
            'cik'=>'0000320193','entity_name'=>'Synthetic fixture','period_count'=>1,
            'periods'=>[['fiscal_year'=>2025,'revenue'=>'100']],
        ]);
        $this->app->instance(SecOfficialCompanyFactsService::class,$mock);
        $r=app(GlobalMarketPilot::class)->fundamentals('AAPL@XNAS','research@example.org',true);
        $this->assertSame('AAPL@XNAS',$r['identity']);
        $this->assertSame('PILOT_CIK_MATCH_ONLY',$r['identity_status']);
        $this->assertSame(1,$r['period_count']);
        $this->assertTrue($r['requires_user_reconciliation']);
        $this->assertFalse($r['stored']);
        $this->assertFalse($r['admitted']);
        $this->assertFalse($r['trading_authorized']);
    }
}
