<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\BulkMarketArchive;
use App\Services\MarketHistoryCompression;
use App\Services\ExtendedHistoryQueue;
use App\Services\ExtendedMarketHistory;
use App\Services\HistoricalMarketReferenceEvidence;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UnifiedFoundationEvidenceTest extends TestCase
{
    use RefreshDatabase;

    private function owner():User
    {
        $u=User::factory()->create();
        $u->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        return $u;
    }

    public function test_extended_queue_is_disabled_until_authorized_and_stops_on_payment():void
    {
        $u=$this->owner();$queue=app(ExtendedHistoryQueue::class);
        $ids=array_keys(ExtendedMarketHistory::FRED);sort($ids,SORT_STRING);
        $first=$ids[0];$url=ExtendedMarketHistory::spec('FRED',$first)['url'];
        Http::preventStrayRequests();Http::fake([$url=>Http::response('',402)]);
        self::assertSame(5,$queue->seed($u->id,'FRED')['inserted']);
        self::assertSame(0,$queue->seed($u->id,'FRED')['inserted']);
        self::assertSame('DISABLED',$queue->tick($u->id,'FRED')['status']);
        Http::assertNothingSent();
        $queue->configure($u->id,'FRED',true,'Owner fixture authorization for individual research');
        self::assertSame('BLOCKED_COST',$queue->tick($u->id,'FRED')['status']);
        self::assertSame('BLOCKED_COST',$queue->status($u->id,'FRED')['provider_status']);
        $this->travel(3)->days();
        self::assertSame(0,$queue->tick($u->id,'FRED')['requests']);
        Http::assertSentCount(1);
    }

    public function test_fred_original_reuse_exclusions_and_cutoff_are_explicit():void
    {
        $u=$this->owner();$history=app(ExtendedMarketHistory::class);
        $url=ExtendedMarketHistory::spec('FRED','DGS10')['url'];
        $raw="observation_date,DGS10\n2025-01-02,4.1\n2025-01-03,.\n2025-01-06,4.2\n";
        Http::preventStrayRequests();Http::fake([$url=>Http::response($raw,200)]);
        $r=$history->acquire($u->id,'FRED','DGS10');
        self::assertSame('STORED',$r['status']);self::assertSame(2,$r['observations']);
        self::assertSame(1,$r['excluded']);
        self::assertSame('ALREADY_STORED',$history->acquire($u->id,'FRED','DGS10')['status']);
        $read=$history->read($u->id,'FRED','DGS10');
        self::assertSame(['2025-01-03'],$read['excluded_dates']);
        self::assertFalse($read['pit_verified']);self::assertFalse($read['predictive_admitted']);
        self::assertNull($history->read($u->id,'FRED','DGS10','2025-01-07'));
        self::assertCount(1,$history->inventory($u->id));
        Http::assertSentCount(1);
        DB::table('ii_market_history_evidence')->where('user_id',$u->id)->update(['sha256'=>str_repeat('0',64)]);
        $this->expectExceptionMessage('II_TEMPORAL_CONTENT_MISSING');
        $history->read($u->id,'FRED','DGS10');
    }

    public function test_attested_actions_never_create_predictive_admission_and_conflict_holds():void
    {
        $u=$this->owner();$s=app(HistoricalMarketReferenceEvidence::class);
        $common=['from'=>'2025-01-02','to'=>'2025-01-03','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $calendar=$common+['kind'=>'calendar','subject'=>'XNAS','rows'=>[['date'=>'2025-01-02'],['date'=>'2025-01-03']]];
        $actions=$common+['kind'=>'actions','subject'=>'AAPL@XNAS','rows'=>[['date'=>'2025-01-03','type'=>'SPLIT','new_per_old'=>4,'cash_per_old'=>0]]];
        $prices=[['date'=>'2025-01-02','close'=>100],['date'=>'2025-01-03','close'=>25]];
        self::assertSame('HOLD_MISSING_OR_CONFLICTING_COVERAGE',$s->returns($u->id,'AAPL@XNAS',$prices)['status']);
        foreach([$calendar,$actions] as $p){
            $raw=json_encode($p,JSON_THROW_ON_ERROR);
            self::assertSame(1,$s->import($u->id,$raw)['inserted']);
            self::assertSame(0,$s->import($u->id,$raw)['inserted']);
        }
        $r=$s->returns($u->id,'AAPL@XNAS',$prices);
        self::assertSame('OWNER_ATTESTED_RESEARCH_ONLY',$r['status']);
        self::assertEqualsWithDelta(0,$r['rows'][0]['total_return'],1e-12);
        self::assertFalse($r['predictive_admitted']);self::assertFalse($r['trading_authorized']);
        $actions['rows'][0]['new_per_old']=2;
        $s->import($u->id,json_encode($actions,JSON_THROW_ON_ERROR));
        self::assertSame('CONFLICT',$s->covering($u->id,'actions','AAPL@XNAS','2025-01-02','2025-01-03')['status']);
        self::assertSame('HOLD_MISSING_OR_CONFLICTING_COVERAGE',$s->returns($u->id,'AAPL@XNAS',$prices)['status']);
    }
    public function test_bulk_seed_and_corrupt_archive_quarantine_do_not_block_next_candidate():void
    {
        $u=$this->owner();$s=app(BulkMarketArchive::class);
        $spec=BulkMarketArchive::spec('sp500/AAPL');
        $next=BulkMarketArchive::spec('hsi/HK0700');
        Http::preventStrayRequests();Http::fake([$next['url']=>Http::response('',402)]);
        self::assertSame('DISABLED',$s->tick($u->id)['status']);
        $s->seed($u->id,'sp500');
        self::assertSame(0,$s->seed($u->id,'sp500')['inserted']);
        self::assertSame(count(BulkMarketArchive::group('sp500')),$s->candidates($u->id,'sp500')['total']);
        // Keep only two explicitly selected jobs in the disposable test database.
        DB::table('ii_bulk_market_jobs')->where('user_id',$u->id)->delete();
        foreach([$spec,$next] as $item)DB::table('ii_bulk_market_jobs')->insert([
            'user_id'=>$u->id,'source_commit'=>BulkMarketArchive::COMMIT,'candidate'=>$item['candidate'],'status'=>'QUEUED','attempts'=>0
        ]);
        DB::table('ii_bulk_market_archives')->insert([
            'user_id'=>$u->id,'source_commit'=>BulkMarketArchive::COMMIT,'blob'=>$spec['blob'],
            'sha256'=>str_repeat('0',64),'raw_base64'=>MarketHistoryCompression::encode('corrupt fixture'),
            'encoding'=>'gzip_base64','rights_reference'=>'Fixture individual research authorization','acquired_at'=>now('UTC')
        ]);
        $s->configure($u->id,true,'Fixture individual research authorization');
        self::assertSame('REVIEW_REQUIRED',$s->tick($u->id)['status']);
        Http::assertNothingSent();
        self::assertSame(1,$s->status($u->id)['unique_archives']);
        self::assertSame('BLOCKED_COST',$s->tick($u->id)['status']);
        self::assertSame(1,(int)$s->status($u->id)['jobs']['BLOCKED_COST']);
        $this->travel(3)->days();
        self::assertSame(0,$s->tick($u->id)['requests']);
        Http::assertSentCount(1);
    }

    public function test_actual_pinned_bulk_archive_is_reused_without_network():void
    {
        $root=getenv('II_WORKSPACE_FIXTURE_ROOT');
        if(!$root)$this->markTestSkipped('Dedicated pinned-source acceptance only.');
        $u=$this->owner();$s=app(BulkMarketArchive::class);
        $spec=BulkMarketArchive::spec('sp500/AAPL');
        $raw=file_get_contents($root.'/history-0.csv');
        self::assertSame($spec['bytes'],strlen($raw));
        self::assertSame($spec['blob'],\App\Services\IdxHistoricalSnapshotSource::gitBlobHash($raw));
        Http::preventStrayRequests();Http::fake([$spec['url']=>Http::response($raw,200)]);
        $s->configure($u->id,true,'CI pinned fixture scope, no production permission grant');
        DB::table('ii_bulk_market_jobs')->insert(['user_id'=>$u->id,'source_commit'=>BulkMarketArchive::COMMIT,'candidate'=>$spec['candidate'],'status'=>'QUEUED','attempts'=>0]);
        self::assertSame('STORED',$s->tick($u->id)['status']);
        $r=$s->read($u->id,$spec['candidate']);
        self::assertSame(2718,$r['observations']);self::assertFalse($r['predictive_admitted']);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        $observed=substr($r['locally_observed_at'],0,10);
        $after=(new \DateTimeImmutable($observed))->modify('+1 day')->format('Y-m-d');
        $unified=app(\App\Services\UnifiedHistoricalMarketData::class);
        self::assertSame('NO_LOCAL_SERIES',$unified->candidate($u->id,$spec['candidate'],'2025-01-01','2025-08-22',$observed)['status']);
        $bounded=$unified->candidate($u->id,$spec['candidate'],'2025-01-01','2025-08-22',$after);
        self::assertGreaterThan(0,$bounded['observations']);
        self::assertSame('LOCAL_OBSERVATION_CUTOFF_ONLY',$bounded['information_mode']);
        self::assertFalse($bounded['predictive_admitted']);
        $ref=app(HistoricalMarketReferenceEvidence::class);
        $common=['from'=>'2025-01-01','to'=>'2025-08-22','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $identity=$common+['kind'=>'identity','subject'=>$spec['candidate'],'rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'FIXTURE:APPLE','listing_status'=>'LISTED']]];
        $security=$common+['kind'=>'security_identity','subject'=>'AAPL@XNAS','rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'FIXTURE:APPLE','security_id'=>'FIXTURE:SECURITY','listing_status'=>'LISTED']]];
        $lifecycle=$common+['kind'=>'lifecycle','subject'=>'AAPL@XNAS','rows'=>[]];
        self::assertSame([],$unified->linkedBulk($u->id,'AAPL@XNAS',$common['from'],$common['to'],$after)['candidates']);
        foreach([$identity,$security] as $p)$ref->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        self::assertSame('HOLD_IDENTITY_OR_LIFECYCLE',$unified->linkedBulk($u->id,'AAPL@XNAS',$common['from'],$common['to'],$after)['candidates'][0]['status']);
        $ref->import($u->id,json_encode($lifecycle,JSON_THROW_ON_ERROR));
        $linked=$unified->linkedBulk($u->id,'AAPL@XNAS',$common['from'],$common['to'],$after);
        self::assertSame('OWNER_ATTESTED_LINK_RESEARCH_ONLY',$linked['candidates'][0]['status']);
        self::assertSame($bounded['observations'],$linked['candidates'][0]['observations']);
        self::assertSame(hash('sha256',$raw),$linked['candidates'][0]['source_sha256']);
        self::assertFalse($linked['historical_identity_verified']);
        $identity['rows'][0]['issuer_id']='FIXTURE:OTHER';$ref->import($u->id,json_encode($identity,JSON_THROW_ON_ERROR));
        self::assertSame('HOLD_IDENTITY_OR_LIFECYCLE',$unified->linkedBulk($u->id,'AAPL@XNAS',$common['from'],$common['to'],$after)['candidates'][0]['status']);
        DB::table('ii_bulk_market_jobs')->where('user_id',$u->id)->update(['status'=>'QUEUED','next_at'=>null]);
        $this->travel(6)->minutes();
        self::assertSame(0,$s->tick($u->id)['requests']);
        self::assertSame(1,$s->status($u->id)['unique_archives']);Http::assertSentCount(1);
    }
    public function test_security_alias_does_not_establish_continuity_and_conflicting_interval_holds():void
    {
        $u=$this->owner();$s=app(HistoricalMarketReferenceEvidence::class);
        $p=['kind'=>'security_identity','subject'=>'AAPL@XNAS','from'=>'2025-01-02','to'=>'2025-01-03','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true,'rows'=>[['identity'=>'AAPL@XNAS','security_id'=>'FIXTURE:SECURITY1','issuer_id'=>'FIXTURE:ISSUER1','listing_status'=>'LISTED']]];
        $s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        $r=$s->securityContext($u->id,'AAPL@XNAS','2025-01-02','2025-01-03');
        self::assertSame('FIXTURE:SECURITY1',$r['security_id']);self::assertSame('FIXTURE:ISSUER1',$r['issuer_id']);
        self::assertFalse($r['historical_identity_verified']);self::assertFalse($r['predictive_admitted']);
        self::assertNull($s->securityContext($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-04')['security_id']);
        $p['from']='2025-01-03';$p['rows'][0]['security_id']='FIXTURE:SECURITY2';
        $s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        $r=$s->securityContext($u->id,'AAPL@XNAS','2025-01-02','2025-01-03');
        self::assertSame('CONFLICT',$r['status']);self::assertNull($r['security_id']);
    }

    public function test_equity_cutoff_excludes_later_local_observations_and_never_claims_vintage():void
    {
        $u=$this->owner();$s=app(\App\Services\UnifiedHistoricalMarketData::class);
        $raw=json_encode(['symbol'=>'AAPL','symbol_id'=>41,'timestamp'=>'2025-01-02T00:00:00Z','open'=>100,'high'=>102,'low'=>99,'close'=>101,'volume'=>10000,'is_gap'=>false,'gap_fill_method'=>0])."\n";
        DB::table('ii_mh_raw_archives')->insert(['user_id'=>$u->id,'source_sha256'=>hash('sha256',$raw),'raw_base64'=>base64_encode($raw),'source_url'=>\App\Services\MarketHistoryRawPilot::URL,'rights_reference'=>\App\Services\MarketHistoryRawPilot::RIGHTS,'symbol_id'=>41,'observations'=>1,'fetched_at'=>'2025-01-04 12:00:00']);
        Http::preventStrayRequests();Http::fake();
        $r=$s->read($u->id,'AAPL@XNAS','2025-01-01','2025-01-02','2025-01-04');
        self::assertSame([],$r['series']);
        $r=$s->read($u->id,'AAPL@XNAS','2025-01-01','2025-01-02','2025-01-05');
        self::assertCount(1,$r['series']);self::assertSame('LOCAL_OBSERVATION_CUTOFF_ONLY',$r['information_mode']);
        self::assertFalse($r['series'][0]['pit_verified']);self::assertFalse($r['predictive_admitted']);
        $tw=$s->read($u->id,'2330@XTAI','2025-01-01','2025-01-02','2025-01-05');
        self::assertSame([],$tw['series']);self::assertFalse($tw['predictive_admitted']);
        Http::assertNothingSent();
    }

    public function test_action_review_gates_raw_basis_lifecycle_currency_and_complete_transitions():void
    {
        $u=$this->owner();$ref=app(HistoricalMarketReferenceEvidence::class);
        $s=app(\App\Services\UnifiedHistoricalMarketData::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
        $raw='';
        foreach([['2025-01-02',100],['2025-01-03',25]] as [$date,$price])$raw.=json_encode(['symbol'=>'AAPL','symbol_id'=>41,'timestamp'=>$date.'T00:00:00Z','open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>10000,'is_gap'=>false,'gap_fill_method'=>0])."\n";
        DB::table('ii_mh_raw_archives')->insert(['user_id'=>$u->id,'source_sha256'=>hash('sha256',$raw),'raw_base64'=>base64_encode($raw),'source_url'=>\App\Services\MarketHistoryRawPilot::URL,'rights_reference'=>\App\Services\MarketHistoryRawPilot::RIGHTS,'symbol_id'=>41,'observations'=>2,'fetched_at'=>'2025-01-05 12:00:00']);
        $common=['from'=>'2025-01-02','to'=>'2025-01-03','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $calendar=$common+['kind'=>'calendar','subject'=>'XNAS','rows'=>[['date'=>'2025-01-02'],['date'=>'2025-01-03']]];
        $actions=$common+['kind'=>'actions','subject'=>'AAPL@XNAS','rows'=>[['date'=>'2025-01-03','type'=>'SPLIT','new_per_old'=>4,'cash_per_old'=>0]]];
        $security=$common+['kind'=>'security_identity','subject'=>'AAPL@XNAS','rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'FIXTURE:APPLE','security_id'=>'FIXTURE:SECURITY','listing_status'=>'LISTED']]];
        $lifecycle=$common+['kind'=>'lifecycle','subject'=>'AAPL@XNAS','rows'=>[]];
        Http::fake();
        $history=$s->read($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06');
        self::assertSame('HOLD_IDENTITY_OR_LIFECYCLE',$s->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06')['series'][0]['status']);
        foreach([$calendar,$actions,$security] as $p)$ref->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        self::assertSame('HOLD_IDENTITY_OR_LIFECYCLE',$s->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06')['series'][0]['status']);
        $ref->import($u->id,json_encode($lifecycle,JSON_THROW_ON_ERROR));
        $r=$s->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06');
        self::assertSame('OWNER_ATTESTED_RESEARCH_ONLY',$r['series'][0]['status']);
        self::assertEqualsWithDelta(0,$r['series'][0]['owner_attested_compounded_return'],1e-12);
        self::assertFalse($r['total_return_verified']);
        self::assertFalse($r['predictive_admitted']);
        // A caller cannot submit a fabricated price array or choose its
        // integrity/basis metadata. The old array-shaped API must fail.
        $unknown=$history;$unknown['series'][0]['price_basis']='SOURCE_REPORTED_UNVERIFIED';
        try{$s->actionReview($u->id,$unknown,'2025-01-02','2025-01-03','2025-01-06');self::fail('Unverified caller array accepted');}
        catch(\TypeError){self::assertTrue(true);}
        $combined=$s->read($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06',true);
        self::assertSame($r,$combined['action_review']);
        $actions['rows'][0]['new_per_old']=2;$ref->import($u->id,json_encode($actions,JSON_THROW_ON_ERROR));
        self::assertSame('HOLD_MISSING_OR_CONFLICTING_COVERAGE',$s->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06')['series'][0]['status']);
        self::assertNull($s->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-06')['series'][0]['owner_attested_compounded_return']);
        Http::assertNothingSent();
        $this->travelBack();
    }

    public function test_reverse_link_index_scales_and_missing_index_fails_closed():void
    {
        $u=$this->owner();$ref=app(HistoricalMarketReferenceEvidence::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-09-01 12:00:00','UTC'));
        $common=['from'=>'2025-01-01','to'=>'2025-08-22','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $other=$common+['kind'=>'identity','subject'=>'hsi/HK0700','rows'=>[['identity'=>'0700@XHKG','issuer_id'=>'FIXTURE:OTHER','listing_status'=>'LISTED']]];
        for($i=0;$i<105;$i++){
            $other['source_url']='https://example.test/reference/'.$i;
            $ref->import($u->id,json_encode($other,JSON_THROW_ON_ERROR));
        }
        $target=$common+['kind'=>'identity','subject'=>'sp500/AAPL','rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'FIXTURE:APPLE','listing_status'=>'LISTED']]];
        $raw=json_encode($target,JSON_THROW_ON_ERROR);
        $ref->import($u->id,$raw);
        $read=fn()=>$ref->bulkLinks($u->id,'AAPL@XNAS',$common['from'],$common['to'],'2025-09-02');
        $r=$read();
        self::assertSame('ATTESTED_CANDIDATES_ONLY',$r['status']);
        self::assertSame(1,$r['examined']);
        self::assertTrue($r['candidates'][0]['mapping_matches']);
        self::assertSame(106,DB::table('ii_bulk_reference_link_index')->count());
        $id=DB::table('ii_market_reference_evidence')->where('sha256',hash('sha256',$raw))->value('id');
        DB::table('ii_bulk_reference_link_index')->where('reference_id',$id)->delete();
        self::assertSame('HOLD_MAPPING_INDEX_INCOMPLETE',$read()['status']);
        self::assertSame(0,$ref->import($u->id,$raw)['inserted']);
        self::assertTrue($read()['candidates'][0]['mapping_matches']);
        // Exercise the additive migration's deterministic rebuild on the
        // disposable SQLite test database, never against production.
        $migration=require database_path('migrations/2026_12_06_110000_create_ii_bulk_reference_link_index.php');
        $original=DB::table('ii_market_reference_evidence')->where('id',$id)->first();
        $migration->down();$migration->up();
        self::assertSame(106,DB::table('ii_bulk_reference_link_index')->count());
        self::assertSame((array)$original,(array)DB::table('ii_market_reference_evidence')->where('id',$id)->first());
        self::assertSame('ATTESTED_CANDIDATES_ONLY',$read()['status']);
        self::assertSame('NO_ATTESTED_LINK',$ref->bulkLinks($u->id,'AAPL@XNAS',$common['from'],$common['to'],'2025-09-01')['status']);
        $this->travelBack();
    }

    public function test_reference_intervals_compose_only_complete_consistent_attestations():void
    {
        $u=$this->owner();$s=app(HistoricalMarketReferenceEvidence::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-02-01 12:00:00','UTC'));
        $common=['kind'=>'calendar','subject'=>'XNAS','source_url'=>'https://example.test/calendar','rights_confirmed'=>true,'coverage_attested'=>true];
        $a=$common+['from'=>'2025-01-02','to'=>'2025-01-05','rows'=>[['date'=>'2025-01-02'],['date'=>'2025-01-03']]];
        $b=$common+['from'=>'2025-01-07','to'=>'2025-01-08','rows'=>[['date'=>'2025-01-07'],['date'=>'2025-01-08']]];
        foreach([$a,$b] as $p)$s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        $read=fn($cutoff='2025-02-02')=>$s->covering($u->id,'calendar','XNAS','2025-01-02','2025-01-08',$cutoff);
        self::assertSame('MISSING',$read('2025-02-01')['status']);
        self::assertSame('PARTIAL_COVERAGE',$read()['status']);self::assertNull($read()['rows']);
        $bridge=$common+['from'=>'2025-01-03','to'=>'2025-01-06','rows'=>[['date'=>'2025-01-03'],['date'=>'2025-01-06']]];
        $s->import($u->id,json_encode($bridge,JSON_THROW_ON_ERROR));
        $r=$read();self::assertSame('OWNER_ATTESTED_REFERENCE',$r['status']);
        self::assertSame(['2025-01-02','2025-01-03','2025-01-06','2025-01-07','2025-01-08'],array_column($r['rows'],'date'));
        self::assertTrue($r['coverage_complete']);self::assertSame(1,$r['coverage_segments']);self::assertCount(3,$r['sources']);self::assertFalse($r['independent_verification']);
        $bridge['rows']=[['date'=>'2025-01-06']];
        $s->import($u->id,json_encode($bridge,JSON_THROW_ON_ERROR));
        self::assertSame('CONFLICT',$read()['status']);self::assertNull($read()['rows']);
        // Adjacent identity attestations with changed security IDs must not
        // promote a ticker across a lifecycle transition.
        $p=['kind'=>'security_identity','subject'=>'AAPL@XNAS','source_url'=>'https://example.test/identity','rights_confirmed'=>true,'coverage_attested'=>true,'from'=>'2025-01-02','to'=>'2025-01-05','rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'FIXTURE:APPLE','security_id'=>'FIXTURE:ONE','listing_status'=>'LISTED']]];
        $s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        $p['from']='2025-01-06';$p['to']='2025-01-08';$s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        self::assertSame('FIXTURE:ONE',$s->securityContext($u->id,'AAPL@XNAS','2025-01-02','2025-01-08')['security_id']);
        $p['rows'][0]['security_id']='FIXTURE:TWO';$s->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        self::assertNull($s->securityContext($u->id,'AAPL@XNAS','2025-01-02','2025-01-08')['security_id']);
        $this->travelBack();
    }

    public function test_cash_action_requires_currency_and_ordered_valid_price_rows():void
    {
        $u=$this->owner();$r=app(HistoricalMarketReferenceEvidence::class);$h=app(\App\Services\UnifiedHistoricalMarketData::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-08 12:00:00','UTC'));
        $raw='';
        foreach([['2025-01-02',100],['2025-01-03',98],['2025-01-06',100],['2025-01-07',98]] as [$date,$price])$raw.=json_encode(['symbol'=>'AAPL','symbol_id'=>41,'timestamp'=>$date.'T00:00:00Z','open'=>$price,'high'=>$price,'low'=>$price,'close'=>$price,'volume'=>10000,'is_gap'=>false,'gap_fill_method'=>0],JSON_THROW_ON_ERROR)."\n";
        DB::table('ii_mh_raw_archives')->insert(['user_id'=>$u->id,'source_sha256'=>hash('sha256',$raw),'raw_base64'=>base64_encode($raw),'source_url'=>\App\Services\MarketHistoryRawPilot::URL,'rights_reference'=>\App\Services\MarketHistoryRawPilot::RIGHTS,'symbol_id'=>41,'observations'=>4,'fetched_at'=>'2025-01-08 12:00:00']);
        $common=['from'=>'2025-01-02','to'=>'2025-01-03','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $packages=[
            $common+['kind'=>'calendar','subject'=>'XNAS','rows'=>[['date'=>'2025-01-02'],['date'=>'2025-01-03']]],
            $common+['kind'=>'security_identity','subject'=>'AAPL@XNAS','rows'=>[['identity'=>'AAPL@XNAS','issuer_id'=>'LEI:529900D6BF99LW9R2E68','security_id'=>'ISIN:US0378331005','listing_status'=>'LISTED']]],
            $common+['kind'=>'lifecycle','subject'=>'AAPL@XNAS','rows'=>[]],
            $common+['kind'=>'actions','subject'=>'AAPL@XNAS','rows'=>[['date'=>'2025-01-03','type'=>'CASH_DIVIDEND','new_per_old'=>1,'cash_per_old'=>2,'currency'=>'USD']]],
        ];
        foreach($packages as $p){
            $r->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
            $second=array_replace($p,['from'=>'2025-01-06','to'=>'2025-01-07']);
            if($p['kind']==='calendar')$second['rows']=[['date'=>'2025-01-06'],['date'=>'2025-01-07']];
            if($p['kind']==='actions')$second['rows']=[['date'=>'2025-01-07','type'=>'CASH_DIVIDEND','new_per_old'=>1,'cash_per_old'=>2,'currency'=>'EUR']];
            $r->import($u->id,json_encode($second,JSON_THROW_ON_ERROR));
        }
        $g=\App\Services\GleifIsinIssuerSource::class;
        $lei='HWUPKR0MPOU8FGXBT394';
        $response=json_encode(['meta'=>['pagination'=>['total'=>1]],'data'=>[['type'=>'lei-records','id'=>$lei,'attributes'=>['lei'=>$lei,'entity'=>['legalName'=>['name'=>'Fixture Apple'],'jurisdiction'=>'US-CA','status'=>'ACTIVE'],'registration'=>['status'=>'ISSUED']]]],'links'=>['next'=>null]],JSON_THROW_ON_ERROR);
        $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
        Http::preventStrayRequests();
        Http::fake([$g::url('US0378331005')=>Http::response($response)]);
        $history=$h->read($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-09');
        $review=$h->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-09');
        self::assertSame('OWNER_ATTESTED_RESEARCH_ONLY',$review['series'][0]['status']);
        self::assertEqualsWithDelta(0,$review['series'][0]['owner_attested_compounded_return'],1e-12);
        self::assertFalse($review['total_return_verified']);
        $wrong=$h->actionReview($u->id,'AAPL@XNAS','2025-01-06','2025-01-07','2025-01-09');
        self::assertSame('HOLD_CASH_CURRENCY',$wrong['series'][0]['status']);
        self::assertNull($wrong['series'][0]['owner_attested_compounded_return']);
        $prices=$history['series'][0]['rows'];
        foreach([array_reverse($prices),[$prices[0],$prices[0]],[$prices[0],array_replace($prices[1],['close'=>'invalid'])],[$prices[0],array_replace($prices[1],['close'=>0])]] as $bad){
            $reason=null;
            try{$r->returns($u->id,'AAPL@XNAS',$bad);}catch(\InvalidArgumentException $e){$reason=$e->getMessage();}
            self::assertSame('II_REFERENCE_RETURN_ROW',$reason);
        }
        // A newer source-reported issuer mismatch vetoes the calculation,
        // without changing an earlier cutoff or asserting historical falsity.
        $this->travel(2)->days();
        Http::assertNothingSent();
        self::assertSame('STORED',app(\App\Services\OfficialMarketReferenceArchive::class)->acquire($u->id,$g::SOURCE,'US0378331005',$g::RIGHTS)['status']);
        self::assertSame('OWNER_ATTESTED_RESEARCH_ONLY',$h->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-09')['series'][0]['status']);
        $this->travel(1)->days();
        $held=$h->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-11')['series'][0];
        self::assertSame('HOLD_ISSUER_RELATION_REVIEW',$held['status']);
        self::assertSame('ATTESTED_ISSUER_DISAGREEMENT',$held['isin_issuer_evidence']['status']);
        self::assertNull($held['owner_attested_compounded_return']);
        Http::assertSentCount(1);
        // Corrupt the stored original after a successful read. The public
        // scoped action API must re-read and fail closed, never trust the old array.
        DB::table('ii_mh_raw_archives')->where('user_id',$u->id)->update(['raw_base64'=>base64_encode($raw.'corruption')]);
        $corrupt=$h->actionReview($u->id,'AAPL@XNAS','2025-01-02','2025-01-03','2025-01-09');
        self::assertSame('SOURCE_REVIEW_REQUIRED',$corrupt['status']);
        self::assertSame('II_MH_ARCHIVE_INTEGRITY',$corrupt['source_errors']['MARKET_HISTORY']);
        self::assertSame([],$corrupt['series']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_provider_deferral_does_not_spend_attempt_or_delay_a_day():void
    {
        $u=$this->owner();$q=app(ExtendedHistoryQueue::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $q->seed($u->id,'FRED');
        $q->configure($u->id,'FRED',true,'Owner fixture authorization for individual research');
        $id=DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'FRED'])->orderBy('id')->value('identity');
        $until='2025-03-05 12:17:00';
        DB::table('ii_market_history_runs')->insert(['user_id'=>$u->id,'source'=>'FRED','identity'=>$id,'status'=>'WAIT_QUOTA','next_at'=>$until]);
        Http::preventStrayRequests();Http::fake();
        self::assertSame($until,$q->status($u->id,'FRED')['provider_network_not_before']);
        $r=$q->tick($u->id,'FRED');
        self::assertSame('COOLDOWN',$r['status']);self::assertSame(0,$r['requests']);self::assertSame($until,$r['next_at']);
        $job=DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'FRED','identity'=>$id])->first();
        self::assertSame(0,(int)$job->attempts);self::assertSame($until,$job->next_at);
        self::assertSame($until,$q->status($u->id,'FRED')['network_not_before']);
        Http::assertNothingSent();
        $this->travel(18)->minutes();
        self::assertNull($q->status($u->id,'FRED')['provider_network_not_before']);
        self::assertNull($q->status($u->id,'FRED')['network_not_before']);
        $this->travelBack();
    }

    public function test_reconciliation_row_budget_fails_closed_without_erasing_originals():void
    {
        $u=$this->owner();$s=app(HistoricalMarketReferenceEvidence::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $rows=[];$day=new \DateTimeImmutable('1960-01-01');
        for($i=0;$i<20000;$i++){$rows[]=['date'=>$day->format('Y-m-d')];$day=$day->modify('+1 day');}
        $package=['kind'=>'calendar','subject'=>'XNAS','from'=>$rows[0]['date'],'to'=>end($rows)['date'],'rights_confirmed'=>true,'coverage_attested'=>true,'rows'=>$rows];
        foreach([1,2,3] as $i)$s->import($u->id,json_encode($package+['source_url'=>'https://example.test/calendar/'.$i],JSON_THROW_ON_ERROR));
        try{$s->covering($u->id,'calendar','XNAS',$package['from'],$package['to']);self::fail('Row budget silently truncated');}
        catch(\RuntimeException $e){self::assertSame('II_REFERENCE_RECONCILIATION_ROW_LIMIT',$e->getMessage());}
        $r=$s->covering($u->id,'calendar','XNAS',$package['from'],$rows[1]['date']);
        self::assertSame('OWNER_ATTESTED_REFERENCE',$r['status']);self::assertCount(2,$r['rows']);self::assertCount(3,$r['sources']);
        self::assertSame(3,DB::table('ii_market_reference_evidence')->where(['user_id'=>$u->id,'kind'=>'calendar'])->count());
        $this->travelBack();
    }

    public function test_corporate_action_type_must_match_economic_terms():void
    {
        $u=$this->owner();$s=app(HistoricalMarketReferenceEvidence::class);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-08 12:00:00','UTC'));
        Http::fake();
        $common=['kind'=>'actions','subject'=>'AAPL@XNAS','from'=>'2025-01-02','to'=>'2025-01-03','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true];
        $pack=fn($type,$ratio,$cash)=>$common+['rows'=>[['date'=>'2025-01-03','type'=>$type,'new_per_old'=>$ratio,'cash_per_old'=>$cash]]];
        foreach([['SPLIT',0.5,0],['SPLIT',1,0],['SPLIT',2,1],['REVERSE_SPLIT',2,0],['REVERSE_SPLIT',0.5,1],['BONUS',1,0],['STOCK_DIVIDEND',0.1,0],['COMBINED',1,2],['COMBINED',2,0]] as [$type,$ratio,$cash]){
            $error=null;
            try{$s->import($u->id,json_encode($pack($type,$ratio,$cash),JSON_THROW_ON_ERROR));}
            catch(\InvalidArgumentException $e){$error=$e->getMessage();}
            self::assertSame('II_REFERENCE_ACTION_TERMS',$error);
        }
        self::assertDatabaseCount('ii_market_reference_evidence',0);
        foreach([['SPLIT',4,0],['REVERSE_SPLIT',0.25,0],['BONUS',1.5,0],['STOCK_DIVIDEND',1.1,0],['CASH_DIVIDEND',1,2],['COMBINED',2,2]] as [$type,$ratio,$cash]){
            HistoricalMarketReferenceEvidence::validate($pack($type,$ratio,$cash));
        }
        // Existing contradictory originals must fail closed on read, not
        // be rewritten or silently reclassified after a code upgrade.
        $bad=json_encode($pack('SPLIT',0.5,0),JSON_THROW_ON_ERROR);
        DB::table('ii_market_reference_evidence')->insert(['user_id'=>$u->id,'kind'=>'actions','subject'=>'AAPL@XNAS','sha256'=>hash('sha256',$bad),'from_date'=>$common['from'],'to_date'=>$common['to'],'payload'=>$bad,'observed_at'=>now('UTC')]);
        $error=null;
        try{$s->covering($u->id,'actions','AAPL@XNAS',$common['from'],$common['to'],'2025-01-09');}
        catch(\InvalidArgumentException $e){$error=$e->getMessage();}
        self::assertSame('II_REFERENCE_ACTION_TERMS',$error);
        self::assertSame($bad,DB::table('ii_market_reference_evidence')->value('payload'));
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        Http::assertNothingSent();$this->travelBack();
    }
}
