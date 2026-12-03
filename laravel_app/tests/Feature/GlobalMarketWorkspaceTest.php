<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalSecurityMaster;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class GlobalMarketWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): User
    {
        $user = User::factory()->create();
        $user->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$user->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        return $user;
    }

    public function test_guest_and_other_account_cannot_access(): void
    {
        $this->get('/ii/global-market')->assertRedirect();
        $this->owner();
        $other=User::factory()->create();
        $other->forceFill(['ii_research_role'=>'analyst'])->save();
        $this->actingAs($other)->get('/ii/global-market')->assertForbidden();
    }

    public function test_external_chart_is_opt_in_and_symbol_allowlisted(): void
    {
        \Illuminate\Support\Facades\Http::fake();
        $this->actingAs($this->owner());
        $this->get('/ii/global-market?tab=chart')->assertOk()->assertSee('Grafik pasar')->assertDontSee('id="tv-chart-frame"',false);
        $this->get('/ii/global-market?tab=chart&tv_display=1&tv_symbol=IDX%3ABBCA')->assertOk()
            ->assertSee('id="tv-chart-frame"',false)->assertSee('https://s.tradingview.com/widgetembed/',false)->assertSee('IDX%3ABBCA');
        $this->get('/ii/global-market?tab=chart&tv_display=1&tv_symbol=https%3A%2F%2Fevil.invalid')->assertOk()
            ->assertSee('NASDAQ%3AAAPL')->assertDontSee('evil.invalid');
        \Illuminate\Support\Facades\Http::assertNothingSent();
    }

    public function test_chart_catalog_candidates_are_owner_scoped_and_not_live_claims(): void
    {
        $owner=$this->owner();
        $payload=json_encode(['sources'=>[],'rows'=>[['identity'=>'00700@XHKG','symbol'=>'00700','name'=>'Tencent fixture','mic'=>'XHKG','exchange_default_currency'=>'HKD','source_type'=>'stock']]],JSON_THROW_ON_ERROR);
        DB::table('ii_global_catalog_snapshots')->insert(['user_id'=>$owner->id,'source_commit'=>GlobalSecurityMaster::COMMIT,'payload'=>$payload,'payload_sha256'=>hash('sha256',$payload),'row_count'=>1,'created_at'=>now()]);
        $this->actingAs($owner)->get('/ii/global-market?tab=chart&tv_q=Tencent')->assertOk()->assertSee('HKEX:700')->assertDontSee('id="tv-chart-frame"',false);
        $this->get('/ii/global-market?tab=chart&tv_identity=00700%40XHKG&tv_display=1&tv_interval=5')->assertOk()->assertSee('HKEX%3A700')->assertSee('interval=5')->assertSee('UNKNOWN');
        $this->get('/ii/global-market?tab=chart&tv_identity=UNKNOWN%40XNAS&tv_display=1')->assertOk()->assertDontSee('id="tv-chart-frame"',false);
        DB::table('ii_global_catalog_snapshots')->update(['payload_sha256'=>str_repeat('0',64)]);
        $this->get('/ii/global-market?tab=chart&tv_identity=00700%40XHKG&tv_display=1')->assertStatus(503)->assertDontSee('id="tv-chart-frame"',false);
    }

    public function test_empty_catalog_has_no_fake_imported_count(): void
    {
        $this->actingAs($this->owner())->get('/ii/global-market')
            ->assertOk()->assertHeader('X-Content-Type-Options','nosniff')
            ->assertSee('Pasar global')->assertSee('Katalog belum tersimpan')->assertDontSee('gm-store-file')->assertDontSee('gm-acquire-identity')
            ->assertViewHas('catalog',fn($c)=>$c['rows']===0 && !$c['stored']);
        self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
    }

    public function test_workspace_navigation_separates_research_and_data_management(): void
    {
        $this->actingAs($this->owner());
        $this->get('/ii/global-market?tab=data')->assertOk()->assertSee('15.540')->assertSee('gm-store-file')->assertDontSee('gm-filter');
        $this->get('/ii/global-market?tab=history')->assertOk()->assertSee('gm-acquire-identity')->assertDontSee('gm-store-file');
        $this->get('/ii/global-market?tab=screener')->assertOk()->assertSee('gm-filter')->assertDontSee('gm-store-file');
        $this->get('/ii/global-market?tab=watchlist')->assertOk()->assertSee('Belum ada instrumen pilihan')->assertDontSee('gm-store-file');
    }

    public function test_owner_can_search_integrity_checked_catalog(): void
    {
        $owner=$this->owner();
        $payload=json_encode(['sources'=>[],'rows'=>[['identity'=>'00700@XHKG','symbol'=>'00700','name'=>'Tencent fixture','mic'=>'XHKG','exchange_default_currency'=>'HKD','source_type'=>'stock']]],JSON_THROW_ON_ERROR);
        DB::table('ii_global_catalog_snapshots')->insert(['user_id'=>$owner->id,'source_commit'=>GlobalSecurityMaster::COMMIT,'payload'=>$payload,'payload_sha256'=>hash('sha256',$payload),'row_count'=>1,'created_at'=>now()]);
        $this->actingAs($owner)->get('/ii/global-market?q=Tencent')->assertOk()->assertSee('Tencent fixture')->assertSee('00700');
        $this->get('/ii/global-market?instrument=00700%40XHKG')->assertOk()->assertSee('Tencent fixture')->assertSee('Belum diketahui')->assertViewHas('profile',fn($p)=>$p['identity']==='00700@XHKG');
        $this->get('/ii/global-market?instrument=00700')->assertNotFound();
        $this->get('/ii/global-market?q=unmatched')->assertOk()->assertSee('Tidak ditemukan instrumen');
        DB::table('ii_global_catalog_snapshots')->update(['payload_sha256'=>str_repeat('0',64)]);
        $this->get('/ii/global-market?q=Tencent')->assertStatus(503)->assertDontSee('Tencent fixture');
    }

    public function test_history_requires_rights_and_rejects_unverified_bytes(): void
    {
        $this->actingAs($this->owner());
        $this->post('/ii/global-market/history',['identity'=>'AAPL@XNAS','history'=>UploadedFile::fake()->createWithContent('prices.csv','invalid')])->assertSessionHasErrors('rights');
        $this->post('/ii/global-market/history',['identity'=>'AAPL@XNAS','history'=>UploadedFile::fake()->createWithContent('prices.csv','invalid'),'rights'=>'1'])->assertStatus(422)->assertSee('File tidak cocok');
        self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
    }

    public function test_shared_write_throttle_remains_enforced(): void
    {
        $this->actingAs($this->owner());
        for ($i=0; $i<6; $i++) {
            $this->post('/ii/global-market/history', ['identity'=>'AAPL@XNAS'])
                ->assertSessionHasErrors('history');
        }
        $this->post('/ii/global-market/preview',['q'=>'Tencent','rights'=>'1'])->assertStatus(429);
    }

    public function test_actual_local_catalog_and_history_upload_when_fixtures_supplied(): void
    {
        $root=getenv('II_WORKSPACE_FIXTURE_ROOT');
        if (!$root) $this->markTestSkipped('Dedicated actual-source acceptance only.');
        $previous=getenv('II_RUNTIME_ROOT');
        putenv('II_RUNTIME_ROOT='.$root);
        try {
            $this->actingAs($this->owner());
            $this->post('/ii/global-market/preview',['q'=>'00700@XHKG'])->assertSessionHasErrors('rights');
            $this->post('/ii/global-market/preview',['q'=>'00700@XHKG','rights'=>'1'])
                ->assertOk()->assertSee('00700')->assertSee('tidak disimpan ke database')
                ->assertViewHas('search',fn($s)=>$s['rows']===15540 && count($s['matches'])===1 && !$s['stored']);
            $manifest=json_decode(file_get_contents(resource_path('data/global-equity-history-pilot.json')),true,32,JSON_THROW_ON_ERROR);
            $total=0;
            // The two catalog POSTs share the authenticated six-per-minute throttle.
            // Advance the clock as a real researcher would wait between requests.
            $this->travel(61)->seconds();
            foreach ($manifest['series'] as $i=>$item) {
                $path=$root.'/history-'.$i.'.csv';
                self::assertFileExists($path);
                $bytes=file_get_contents($path);
                self::assertIsString($bytes);
                self::assertSame($item['blob'],\App\Services\IdxHistoricalSnapshotSource::gitBlobHash($bytes),$item['id'].' source fixture');
                $sourceSha=hash('sha256',$bytes);
                $response=$this->post('/ii/global-market/history',[
                    'identity'=>$item['id'],'history'=>new UploadedFile($path,'prices.csv','text/csv',UPLOAD_ERR_OK,true),'rights'=>'1',
                ]);
                self::assertSame(200,$response->getStatusCode(),$item['id'].' '.($response->original instanceof \Illuminate\View\View ? ($response->original->getData()['notice'] ?? '') : ''));
                $response->assertSee('Arsip berhasil diperiksa')->assertSee($item['id'])
                    ->assertViewHas('history',fn($h)=>$h['source_rows']===$item['count'] && $h['source_sha256']===$sourceSha && $h['source_blob']===$item['blob'] && !$h['stored'] && !$h['admitted'] && !$h['trading_authorized'] && $h['insight']['state']==='STALE');
                $h=$response->original->getData()['history'];
                self::assertCount(250,$h['chart']);
                foreach ($h['chart'] as $bar) {
                    self::assertArrayHasKey('open',$bar);
                    self::assertArrayHasKey('high',$bar);
                    self::assertArrayHasKey('low',$bar);
                    self::assertGreaterThanOrEqual(0,$bar['volume']);
                }
                self::assertSame($item['last'],$h['chart'][249]['date']);
                self::assertEqualsWithDelta($h['insight']['price'],$h['chart'][249]['close'],0.00005);
                self::assertEqualsWithDelta($h['insight']['sma20'],$h['chart'][249]['sma20'],0.00005);
                self::assertEqualsWithDelta($h['insight']['sma50'],$h['chart'][249]['sma50'],0.00005);
                self::assertGreaterThanOrEqual(0,$h['volatility20_pct']);
                $response->assertSee('gm-chart-svg')->assertSee('Volatilitas 20 observasi');
                $total+=$item['count'];
            }
            self::assertSame(13419,$total);
            self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
        } finally {
            $this->travelBack();
            putenv($previous===false?'II_RUNTIME_ROOT':'II_RUNTIME_ROOT='.$previous);
        }
    }

    public function test_acquisition_and_screen_use_only_pinned_sources(): void
    {
        $root=getenv('II_WORKSPACE_FIXTURE_ROOT');
        if (!$root) $this->markTestSkipped('Dedicated actual-source acceptance only.');
        $manifest=\App\Services\PinnedGlobalHistorySource::manifest();
        $responses=[];
        foreach($manifest['series'] as $i=>$item) {
            $bytes=file_get_contents($root.'/history-'.$i.'.csv');
            $responses[\App\Services\PinnedGlobalHistorySource::url($manifest,$item)]=fn()=>\Illuminate\Support\Facades\Http::response($bytes,200);
        }
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake($responses);
        $this->actingAs($this->owner());
        $this->post('/ii/global-market/acquire',['identity'=>'AAPL@XNAS'])->assertSessionHasErrors('rights');
        \Illuminate\Support\Facades\Http::assertNothingSent();
        $this->post('/ii/global-market/acquire',['identity'=>'AAPL@XNAS','rights'=>'1'])->assertOk()
            ->assertSee('gm-chart-svg')->assertViewHas('history',fn($h)=>$h['source_rows']===2718 && !$h['stored']);
        $this->travel(61)->seconds();
        try {
            $this->post('/ii/global-market/screen',['filter'=>'all','rights'=>'1'])->assertOk()
                ->assertViewHas('screen',fn($s)=>$s['available']===5 && count($s['rows'])===5 && !$s['stored'] && !$s['trading_authorized']);
            \Illuminate\Support\Facades\Http::assertSentCount(6);
            self::assertSame(0,DB::table('ii_global_catalog_snapshots')->count());
        } finally { $this->travelBack(); }
    }
    // The dedicated actual-source workflow already downloads and verifies these five
    // pinned CSVs. Measure the existing acceptance path without a second download.
    private function benchmark(string $name, callable $operation, int &$queries, float &$sqlMs): mixed
    {
        $queries=0;$sqlMs=0.0;
        $mem=memory_get_usage(false);memory_reset_peak_usage();
        $cpuBefore=getrusage();$start=hrtime(true);
        $result=$operation();
        $elapsed=(hrtime(true)-$start)/1000000;
        $cpuAfter=getrusage();
        $cpuMs=0.0;
        foreach(['utime','stime'] as $mode){
            $cpuMs+=1000*($cpuAfter['ru_'.$mode.'.tv_sec']-$cpuBefore['ru_'.$mode.'.tv_sec'])
                +($cpuAfter['ru_'.$mode.'.tv_usec']-$cpuBefore['ru_'.$mode.'.tv_usec'])/1000;
        }
        fwrite(STDOUT,'II_REAL_DATA_BENCHMARK='.json_encode([
            'operation'=>$name,'wall_ms'=>round($elapsed,3),'cpu_ms'=>round($cpuMs,3),
            'queries'=>$queries,'query_ms'=>round($sqlMs,3),
            'php_peak_bytes'=>memory_get_peak_usage(false),
            'php_peak_delta_bytes'=>max(0,memory_get_peak_usage(false)-$mem),
            'database'=>'sqlite_memory','source'=>'five_pinned_real_csvs',
            'transport'=>'local_fixture_http_fake','production'=>false
        ],JSON_THROW_ON_ERROR)."\n");
        return $result;
    }

    public function test_permanent_history_and_screen_need_no_network(): void
    {
        $root=getenv('II_WORKSPACE_FIXTURE_ROOT');
        if (!$root) $this->markTestSkipped('Dedicated actual-source acceptance only.');
        $owner=$this->owner();
        $manifest=\App\Services\PinnedGlobalHistorySource::manifest();
        $responses=[];
        foreach($manifest['series'] as $i=>$item) {
            $bytes=file_get_contents($root.'/history-'.$i.'.csv');
            $responses[\App\Services\PinnedGlobalHistorySource::url($manifest,$item)]=fn()=>\Illuminate\Support\Facades\Http::response($bytes,200);
        }
        \Illuminate\Support\Facades\Http::preventStrayRequests();
        \Illuminate\Support\Facades\Http::fake($responses);
        $queries=0;$sqlMs=0.0;
        DB::listen(function(\Illuminate\Database\Events\QueryExecuted $event)use(&$queries,&$sqlMs){
            $queries++;$sqlMs+=(float)$event->time;
        });
        $cycle=app(\App\Services\GlobalArchiveCycle::class);
        $cycle->configure($owner->id,true,'CI actual-source authorization');
        $stored=$this->benchmark('archive_ingest_13419',fn()=>$cycle->run($owner->id),$queries,$sqlMs);
        self::assertSame(13419,$stored['observations_stored']);
        self::assertSame(13419,DB::table('ii_global_history_prices')->where('user_id',$owner->id)->count());
        \Illuminate\Support\Facades\Http::assertSentCount(5);
        $this->actingAs($owner);
        $this->benchmark('aapl_verified_local_read',fn()=>$this->post('/ii/global-market/acquire',['identity'=>'AAPL@XNAS','rights'=>'1']),$queries,$sqlMs)
            ->assertOk()->assertViewHas('history',fn($h)=>$h['stored'] && $h['source_rows']===2718);
        $this->benchmark('five_series_local_screen',fn()=>$this->post('/ii/global-market/screen',['filter'=>'all','rights'=>'1']),$queries,$sqlMs)
            ->assertOk()->assertViewHas('screen',fn($s)=>$s['available']===5 && $s['stored'] && $s['local_count']===5);
        foreach(['market','history','data'] as $tab){
            for($sample=1;$sample<=3;$sample++){
                $this->benchmark('page_'.$tab.'_'.$sample,fn()=>$this->get('/ii/global-market?tab='.$tab),$queries,$sqlMs)
                    ->assertOk();
            }
        }
        $reused=$this->benchmark('archive_reuse_13419',fn()=>$cycle->run($owner->id),$queries,$sqlMs);
        self::assertSame(0,$reused['requests']);self::assertSame(5,$reused['skipped']);self::assertSame('COMPLETE',$reused['status']);
        \Illuminate\Support\Facades\Http::assertSentCount(5);
        // Actual pinned source bytes, not fabricated observations.
        $real=app(\App\Services\GlobalStoredHistoryReader::class)->read($owner->id,'AAPL@XNAS',true);
        $last=array_slice($real['rows'],-21);$day=substr($real['locally_observed_at'],0,10);
        $features=app(\App\Services\PointInTimeFeatureStore::class);
        $unavailable=$features->build($owner->id,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE',$last[0]['date'],$last[20]['date'],$day);
        self::assertNull($unavailable['market']['anchor']);
        $this->travel(1)->days();
        $cutoff=now('UTC')->toDateString();
        $f=$this->benchmark('pit_features_actual_aapl',fn()=>$features->build($owner->id,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE',$last[0]['date'],$last[20]['date'],$cutoff),$queries,$sqlMs);
        self::assertSame(21,$f['market']['evidence']['observations']);
        self::assertEqualsWithDelta(100*($last[20]['close']/$last[0]['close']-1),$f['market']['values']['close_change_20_observations_pct'],1e-7);
        self::assertEqualsWithDelta(100*($last[20]['close']/$last[15]['close']-1),$f['market']['values']['close_change_5_observations_pct'],1e-7);
        self::assertEqualsWithDelta(array_sum(array_column(array_slice($last,1),'volume'))/20,$f['market']['values']['mean_volume_20_observations'],1e-7);
        self::assertSame([$real['source_sha256']],$f['market']['evidence']['source_hashes']);
        self::assertFalse($f['model_training_admitted']);
        self::assertEqualsWithDelta(array_sum(array_map(fn($r)=>$r['close']*$r['volume'],array_slice($last,1)))/20,$f['market']['values']['mean_close_times_volume_20'],1e-5);
        $factor=$this->benchmark('factor_actual_aapl',fn()=>app(\App\Services\UnifiedFactorResearch::class)->study($owner->id,[$f['id']]),$queries,$sqlMs);
        self::assertSame($f['market']['values']['close_change_20_observations_pct'],$factor['rows'][0]['raw']['momentum_20']);
        self::assertSame($f['market']['values']['mean_close_times_volume_20'],$factor['rows'][0]['raw']['liquidity_proxy']);
        self::assertNull($factor['rows'][0]['percentiles']['momentum_20']);
        self::assertSame('INSUFFICIENT_GROUP',reset($factor['groups'])['factors']['momentum_20']['status']);
        self::assertFalse($factor['predictive_admitted']);
        self::assertSame($f['id'],$features->build($owner->id,'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE',$last[0]['date'],$last[20]['date'],$cutoff)['id']);
        \Illuminate\Support\Facades\Http::assertSentCount(5);
        // Mixed fixture: actual prices, explicitly synthetic notice. No
        // assertion that a real release occurred or caused these changes.
        $eventDate=$last[15]['date'];$link='https://www.federalreserve.gov/newsevents/ii-synthetic-ci-notice.htm';
        $pub=(new \DateTimeImmutable($eventDate.' 17:00:00',new \DateTimeZone('UTC')))->format('D, d M Y H:i:s').' GMT';
        $xml='<rss version="2.0"><channel><item><title>CI synthetic notice - not a real event</title><link>'.$link.'</link><pubDate>'.$pub.'</pubDate></item></channel></rss>';
        foreach(\App\Services\EconomicEventWarehouse::parse('FED_MONETARY',$xml) as $notice){
            DB::table('ii_economic_event_versions')->insert(['user_id'=>$owner->id,'provider'=>'FED_MONETARY','feed_sha256'=>hash('sha256',$xml),'observed_at'=>$day.' 23:00:00']+$notice);
        }
        $impact=$this->benchmark('event_impact_actual_prices_synthetic_notice',fn()=>app(\App\Services\EconomicEventImpact::class)->study($owner->id,'FED_MONETARY',hash('sha256',$link),'AAPL@XNAS','PINNED_GLOBAL_ARCHIVE',$cutoff,3),$queries,$sqlMs);
        self::assertSame('RETROSPECTIVE_REACTION_ONLY',$impact['status']);
        self::assertSame($last[14]['date'],$impact['measurement']['anchor']['date']);
        self::assertSame($last[18]['date'],$impact['measurement']['outcome']['date']);
        self::assertEqualsWithDelta(100*($last[18]['close']/$last[14]['close']-1),$impact['measurement']['raw_close_change_pct'],1e-8);
        self::assertFalse($impact['causal_attribution_verified']);self::assertFalse($impact['predictive_admitted']);
        $dossier=$this->benchmark('evidence_intelligence_linked_snapshot',fn()=>app(\App\Services\EvidenceIntelligence::class)->dossier($owner->id,[['source'=>'FED_MONETARY','subject'=>hash('sha256',$link)]],$cutoff,'AAPL@XNAS',$f['id']),$queries,$sqlMs);
        self::assertSame($f['snapshot_sha256'],$dossier['snapshot']['snapshot_sha256']);
        self::assertCount(1,$dossier['documents']);self::assertCount(4,$dossier['claims']);
        self::assertSame('NORMALIZED_NOTICE_HASH_CHECKED',$dossier['documents'][0]['integrity_status']);
        self::assertFalse($dossier['predictive_admitted']);self::assertFalse($dossier['llm_connected']);
        \Illuminate\Support\Facades\Http::assertSentCount(5);
        $this->travelBack();
        DB::table('ii_global_history_archives')->where('identity','AAPL@XNAS')->update(['source_sha256'=>str_repeat('0',64)]);
        $this->post('/ii/global-market/acquire',['identity'=>'AAPL@XNAS','rights'=>'1'])->assertStatus(503);
        \Illuminate\Support\Facades\Http::assertSentCount(5);
    }
}
