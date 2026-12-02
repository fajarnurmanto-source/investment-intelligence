<?php

namespace Tests\Feature;

use App\Events\EconomicDataUpdated;
use App\Models\User;
use App\Services\FredIngestionService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class FredPipelineTest extends TestCase
{
    use RefreshDatabase;

    public function test_real_data_contract_normalizes_persists_and_reports(): void
    {
        Event::fake([EconomicDataUpdated::class]);
        Cache::flush();
        Http::fake([
            'fred.stlouisfed.org/*' => Http::response($this->cpiCsv(), 200, ['Content-Type' => 'text/csv']),
        ]);

        $run = app(FredIngestionService::class)->ingest('CPIAUCSL');
        $this->assertSame('SUCCEEDED', $run->status);
        $this->assertSame(13, $run->records_written);
        $this->assertDatabaseCount('ii_economic_observations', 13);
        $this->assertDatabaseHas('ii_economic_observations', [
            'series_id' => 'CPIAUCSL',
            'observed_on' => '2026-01-01 00:00:00',
            'quality_status' => 'VALID',
        ]);
        Event::assertDispatched(EconomicDataUpdated::class);

        $user = User::factory()->create();
        $user->forceFill(['ii_research_role' => 'analyst'])->save();
        $this->actingAs($user)->get('/ii/macro')->assertOk()->assertSee('Inflasi YoY')->assertSee('CPIAUCSL');
        $this->get('/ii/macro')->assertOk()
            ->assertSee('Unduhan belum diizinkan')
            ->assertDontSee('Unduh CSV pribadi');
        $this->actingAs($user)->get('/ii/macro/report/rights')->assertOk()
            ->assertJsonPath('status', 'DENIED')
            ->assertJsonPath('issues.0', 'CPIAUCSL:RIGHTS_REVIEW_REQUIRED');
        $this->get('/ii/macro/report.csv')->assertForbidden();
        $this->assertDatabaseCount('ii_lineage_nodes', 0);

        // This is a synthetic CI-only policy receipt. Deployment MUST obtain
        // a genuine, scoped rights review before setting this configuration.
        Storage::fake('local');
        Storage::disk('local')->put('ii-rights-reviews/ci-synthetic-receipt.txt', 'synthetic-ci-only-rights-review');
        config()->set('ii.fred.report_rights.CPIAUCSL', [
            'status' => 'REVIEWED_ALLOWED',
            'scope' => 'LOCAL_PERSONAL_NONCOMMERCIAL_CSV',
            'receipt_sha256' => hash('sha256', 'synthetic-ci-only-rights-review'),
            'receipt_file' => 'ci-synthetic-receipt.txt',
            'source_owner' => 'U.S. Bureau of Labor Statistics',
        ]);
        $this->get('/ii/macro')->assertOk()
            ->assertSee('Unduh CSV pribadi')
            ->assertDontSee('Unduhan belum diizinkan');
        $response = $this->get('/ii/macro/report.csv')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')
            ->assertHeader('X-II-Rights-Scope', 'LOCAL_PERSONAL_NONCOMMERCIAL_CSV');
        $nodeId = $response->headers->get('X-II-Lineage-Node');
        $this->assertNotEmpty($nodeId);
        $this->assertSame(hash('sha256', $response->getContent()),
            $response->headers->get('X-II-Content-SHA256'));
        $registry = app(\App\Services\LocalLineageRegistry::class);
        $this->assertTrue($registry->verifyTrace($user->id, $nodeId));
        $this->assertCount(2, $registry->trace($user->id, $nodeId)['nodes']);
        $this->assertFalse($registry->allows($user->id, $nodeId, 'cloud'));
        // Removing/changing the actual local review evidence revokes future
        // downloads even though the old immutable report claim remains.
        Storage::disk('local')->put('ii-rights-reviews/ci-synthetic-receipt.txt', 'tampered-review');
        $this->get('/ii/macro/report/rights')->assertOk()
            ->assertJsonPath('status', 'DENIED')
            ->assertJsonPath('issues.0', 'CPIAUCSL:RIGHTS_REVIEW_REQUIRED');
        $this->get('/ii/macro/report.csv')->assertForbidden();
        $this->assertDatabaseCount('ii_lineage_nodes', 2);
    }

    public function test_macro_rights_preflight_rejects_spoofed_source_and_invalid_review_receipt(): void
    {
        Event::fake([EconomicDataUpdated::class]);
        Cache::flush();
        Http::fake([
            'fred.stlouisfed.org/*' => Http::response($this->cpiCsv(), 200, ['Content-Type' => 'text/csv']),
        ]);
        app(FredIngestionService::class)->ingest('CPIAUCSL');
        $user = User::factory()->create();
        $user->forceFill(['ii_research_role' => 'analyst'])->save();
        $this->actingAs($user);

        config()->set('ii.fred.report_rights.CPIAUCSL', [
            'status' => 'REVIEWED_ALLOWED',
            'scope' => 'COMMERCIAL_REDISTRIBUTION', // explicitly not authorized
            'receipt_sha256' => hash('sha256', 'fake-ci-receipt'),
            'receipt_file' => 'invalid-scope-receipt.txt',
            'source_owner' => 'U.S. Bureau of Labor Statistics',
        ]);
        $this->get('/ii/macro/report.csv')->assertForbidden();
        $this->assertDatabaseCount('ii_lineage_nodes', 0);

        Storage::fake('local');
        Storage::disk('local')->put('ii-rights-reviews/invalid-scope-receipt.txt', 'fake-ci-receipt');
        config()->set('ii.fred.report_rights.CPIAUCSL.scope', 'LOCAL_PERSONAL_NONCOMMERCIAL_CSV');
        \App\Models\EconomicObservation::query()->where('series_id', 'CPIAUCSL')
            ->orderByDesc('observed_on')->firstOrFail()->update([
                'source_url' => 'https://fred.stlouisfed.org.evil.example/graph/fredgraph.csv',
            ]);
        Cache::flush();
        $this->get('/ii/macro/report/rights')->assertOk()
            ->assertJsonPath('issues.0', 'CPIAUCSL:UNTRUSTED_SOURCE_URL');
        $this->get('/ii/macro/report.csv')->assertForbidden();
        $this->assertDatabaseCount('ii_lineage_nodes', 0);
    }

    public function test_macro_report_rejects_modified_ingestion_receipt_even_with_policy_approval(): void
    {
        Event::fake([EconomicDataUpdated::class]);
        Cache::flush();
        Http::fake([
            'fred.stlouisfed.org/*' => Http::response($this->cpiCsv(), 200, ['Content-Type' => 'text/csv']),
        ]);
        $run = app(FredIngestionService::class)->ingest('CPIAUCSL');
        Storage::fake('local');
        Storage::disk('local')->put('ii-rights-reviews/ci-ingest-review.txt', 'test-not-a-real-review');
        config()->set('ii.fred.report_rights.CPIAUCSL', [
            'status' => 'REVIEWED_ALLOWED',
            'scope' => 'LOCAL_PERSONAL_NONCOMMERCIAL_CSV',
            'receipt_sha256' => hash('sha256', 'test-not-a-real-review'),
            'receipt_file' => 'ci-ingest-review.txt',
            'source_owner' => 'U.S. Bureau of Labor Statistics',
        ]);
        $user = User::factory()->create();
        $user->forceFill(['ii_research_role' => 'analyst'])->save();
        $this->actingAs($user);
        \App\Models\IngestionRun::query()->whereKey($run->id)
            ->update(['response_sha256' => hash('sha256', 'mismatched-receipt')]);
        $this->get('/ii/macro/report/rights')->assertOk()
            ->assertJsonPath('status', 'DENIED')
            ->assertJsonPath('issues.0', 'CPIAUCSL:INGESTION_RECEIPT_MISMATCH');
        $this->get('/ii/macro/report.csv')->assertForbidden();
        $this->assertDatabaseCount('ii_lineage_nodes', 0);
    }

    public function test_failed_source_is_recorded_without_observations(): void
    {
        Http::fake(['fred.stlouisfed.org/*' => Http::response('unavailable', 503)]);
        try {
            app(FredIngestionService::class)->ingest('FEDFUNDS');
            $this->fail('Expected ingestion failure.');
        } catch (\RuntimeException) {
            $this->assertDatabaseHas('ii_ingestion_runs', ['series_id' => 'FEDFUNDS', 'status' => 'FAILED']);
            $this->assertDatabaseCount('ii_economic_observations', 0);
        }
    }

    public function test_macro_projection_and_temporal_original_share_one_request():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        app(\App\Services\MarketFeedSettings::class)->initializeOwner($u->id);
        Event::fake([EconomicDataUpdated::class]);
        $a=$this->cpiCsv();$b=str_replace('2026-01-01,315','2026-01-01,316',$a);
        Http::preventStrayRequests();Http::fake(['fred.stlouisfed.org/*'=>Http::sequence()->push($a)->push($b)->push($a)]);
        $s=app(FredIngestionService::class);
        foreach([0,1,2] as $i){if($i)$this->travel(1)->days();$run=$s->ingest('CPIAUCSL');$this->assertSame('SUCCEEDED',$run->status);}
        $this->assertDatabaseCount('ii_market_history_evidence',2);
        $this->assertDatabaseCount('ii_economic_observations',13);
        $this->assertDatabaseHas('ii_economic_observations',['series_id'=>'CPIAUCSL','observed_on'=>'2026-01-01 00:00:00','value'=>315,'raw_checksum'=>hash('sha256',$a)]);
        $r=app(\App\Services\TemporalEvidence::class)->history($u->id,'MARKET','FRED','CPIAUCSL');
        $this->assertSame([hash('sha256',$a),hash('sha256',$b),hash('sha256',$a)],array_column($r['observations'],'content_sha256'));
        $this->assertFalse($r['publication_vintage_verified']);Http::assertSentCount(3);
    }

    private function cpiCsv(): string
    {
        return "observation_date,CPIAUCSL\n"
            ."2025-01-01,300\n2025-02-01,301\n2025-03-01,302\n2025-04-01,303\n"
            ."2025-05-01,304\n2025-06-01,305\n2025-07-01,306\n2025-08-01,307\n"
            ."2025-09-01,308\n2025-10-01,309\n2025-11-01,310\n2025-12-01,311\n"
            ."2026-01-01,315\n";
    }
}
