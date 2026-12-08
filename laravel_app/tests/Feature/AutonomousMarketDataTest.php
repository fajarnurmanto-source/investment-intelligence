<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\ExtendedHistoryQueue;
use App\Services\CorporateLifecycleSources;
use App\Services\ExtendedMarketHistory;
use App\Services\FinMindDatedRecovery as Dated;
use App\Services\FinMindHistoryFallback;
use App\Services\GlobalResearchWarehouse;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TaiwanMarketCoverage;
use App\Services\TwseIndexObservation;
use App\Services\TwseDailyIndexCloses;
use App\Services\TwseTradingSchedule;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class AutonomousMarketDataTest extends TestCase
{
    use RefreshDatabase;

    public function test_schedule_and_observed_gap_recovery_reuse_cutoff_and_provider_stop():void
    {
        // The shared TestCase deliberately bypasses policy for legacy HTTP fixtures.
        // This regression must exercise the actual production deny-by-default policy.
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $today=new \DateTimeImmutable('today',new \DateTimeZone('UTC'));
        // Keep fixtures inside the rolling 30-day planner on every calendar day.
        $start=$today->modify('-15 days');
        $d0=$start->format('Y-m-d');$d1=$start->modify('+1 day')->format('Y-m-d');$d2=$start->modify('+2 days')->format('Y-m-d');
        $cutoff=$today->format('Y-m-d');
        $this->travelTo(\Carbon\CarbonImmutable::instance($today->modify('-1 day')));
        foreach([$d0,$d2] as $date){
            $rows=[['Date'=>str_replace('-','',$date),'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']];
            app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        }
        $index=[];foreach([$d0,$d1,$d2] as $date)$index[]=['Date'=>sprintf('%03d%s',(int)substr($date,0,4)-1911,str_replace('-','',substr($date,5))),'OpeningIndex'=>'1000','HighestIndex'=>'1002','LowestIndex'=>'999','ClosingIndex'=>'1001'];
        $nextYear=(int)$today->format('Y')+1;$sd=$nextYear.'-01-04';$w=['日','一','二','三','四','五','六'][(int)(new \DateTimeImmutable($sd))->format('w')];
        $schedule=[['Name'=>'國曆新年開始交易日','Date'=>sprintf('%03d0104',$nextYear-1911),'Weekday'=>$w,'Description'=>'國曆新年開始交易。']];
        $id='2330:'.$d1;$url=Dated::spec($id)['url'];
        $raw=json_encode(['status'=>200,'data'=>[['date'=>$d1,'stock_id'=>'2330','open'=>101,'max'=>104,'min'=>100,'close'=>103,'Trading_Volume'=>2000]]],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([
            TwseIndexObservation::URL=>Http::response(json_encode($index,JSON_THROW_ON_ERROR)),
            TwseTradingSchedule::URL=>Http::response(json_encode($schedule,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
            $url=>Http::response($raw),
        ]);
        $archive=app(OfficialMarketReferenceArchive::class);
        self::assertSame('STORED',$archive->acquire($u->id,TwseIndexObservation::SOURCE,'ALL','')['status']);
        self::assertSame(TwseIndexObservation::RIGHTS,$archive->read($u->id,TwseIndexObservation::SOURCE,'ALL')['rights_reference']);
        self::assertSame('STORED',$archive->acquire($u->id,TwseTradingSchedule::SOURCE,'ALL',TwseTradingSchedule::RIGHTS)['status']);
        self::assertSame('SCHEDULED_TRADING',$archive->read($u->id,TwseTradingSchedule::SOURCE,'ALL')['rows'][0]['kind']);
        $this->travelBack();
        $planner=app(TaiwanMarketCoverage::class);
        $plan=$planner->inspect($u->id,'2330@XTAI',$d0,$d2,$cutoff);
        self::assertSame([$id],$plan['recovery_candidates']);
        self::assertSame('NO_LOCAL_DAILY_ARCHIVE',$plan['uncovered_observed_dates'][0]['daily_status']);
        self::assertFalse($plan['calendar_complete_verified']);self::assertSame(0,$plan['requests']);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Cakupan data dan kandidat pemulihan')->assertSee('Arsip harian belum tersedia');
        $q=app(ExtendedHistoryQueue::class);
        self::assertFalse($q->status($u->id,Dated::SOURCE)['enabled']);
        self::assertSame('DISABLED_OR_BLOCKED',$planner->seedActive($u->id)['status']);
        self::assertSame('DISABLED',$q->tick($u->id,Dated::SOURCE)['status']);
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'Recovery fixture'])->assertRedirect();
        self::assertTrue($q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS)['enabled']);
        // Explicit historical seed still works; automatic daily discovery must
        // deduplicate its candidates, not reset the durable job.
        self::assertSame(1,$q->seed($u->id,Dated::SOURCE,[$id])['inserted']);
        $automatic=$planner->seedActive($u->id);
        self::assertSame('PLANNED',$automatic['status']);
        self::assertSame(1,$automatic['identities_examined']);
        self::assertSame(0,$automatic['inserted']);
        self::assertSame(1,$automatic['already_enrolled']);
        self::assertSame(0,$automatic['candidates']);
        self::assertSame('ALREADY_PLANNED',$planner->seedActive($u->id)['status']);
        $r=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('STORED',$r['status']);self::assertSame(1,$r['requests']);self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        $local=app(ExtendedMarketHistory::class);
        self::assertNull($local->read($u->id,Dated::SOURCE,$id,$cutoff));
        self::assertTrue($local->read($u->id,Dated::SOURCE,$id)['temporal_observation_recorded']);
        self::assertSame('ALREADY_STORED',$local->acquire($u->id,Dated::SOURCE,$id)['status']);
        self::assertSame([$id],$planner->inspect($u->id,'2330@XTAI',$d0,$d2,$cutoff)['recovery_candidates']);
        $this->travel(1)->days();
        $newCutoff=now('UTC')->toDateString();
        $h=app(UnifiedHistoricalMarketData::class)->read($u->id,'2330@XTAI',$d0,$d2,$newCutoff);
        $series=array_column($h['series'],null,'source');
        self::assertSame([$d0,$d2],array_column($series['TWSE_DAILY']['rows'],'date'));
        self::assertSame([$d1],array_column($series[Dated::SOURCE]['rows'],'date'));
        self::assertSame([], $planner->inspect($u->id,'2330@XTAI',$d0,$d2,$newCutoff)['recovery_candidates']);
        self::assertSame('LOCAL_COVERAGE_EXISTS',$local->acquire($u->id,Dated::SOURCE,'2330:'.$d0)['status']);
        self::assertSame('NO_OVERLAP',$h['overlap_review']['pairs'][0]['status']);
        $action=app(UnifiedHistoricalMarketData::class)->actionReview($u->id,'2330@XTAI',$d0,$d2,$newCutoff);
        self::assertSame('HOLD_PRICE_BASIS',$action['series'][0]['status']);
        self::assertFalse($action['total_return_verified']);
        // A later official archive disagrees with the existing dated alternate.
        // Both originals remain visible, with the earlier cutoff unchanged.
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>str_replace('-','',$d1),'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'101','HighestPrice'=>'104','LowestPrice'=>'100','ClosingPrice'=>'102','TradeVolume'=>'2000']],JSON_THROW_ON_ERROR));
        $s=app(UnifiedHistoricalMarketData::class);
        self::assertSame('NO_OVERLAP',$s->read($u->id,'2330@XTAI',$d0,$d2,$newCutoff)['overlap_review']['pairs'][0]['status']);
        $this->travel(1)->days();
        $overlap=$s->read($u->id,'2330@XTAI',$d0,$d2,now('UTC')->toDateString())['overlap_review'];
        self::assertSame('REVIEW_REQUIRED',$overlap['status']);
        self::assertSame('REPORTED_VALUE_DIFFERENCE',$overlap['pairs'][0]['status']);
        self::assertSame(1,$overlap['pairs'][0]['reported_difference_dates']);
        self::assertSame(['close'],$overlap['pairs'][0]['examples'][0]['fields']);
        self::assertFalse($overlap['canonical_price_selected']);
        // UI and readers must use the same application UTC clock. The test
        // intentionally advances beyond the runner wall-clock date.
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Perbandingan konsistensi antarseri')->assertSee('Ada perbedaan nilai yang dilaporkan')->assertDontSee('Riwayat harga belum dapat diperiksa.');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.history.overlap_review.status','REVIEW_REQUIRED');
        // No new source identity or dates may bypass the exact query policy.
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));
        foreach([$url.'&token=bad',$url.'&data_id=9999',str_replace('https://','http://',$url)] as $bad){
            $denied=null;
            try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$bad));}
            catch(\RuntimeException $e){$denied=$e->getMessage();}
            self::assertSame(str_starts_with($bad,'http://')?'II_ZERO_COST_REQUEST_DENIED':'II_ZERO_COST_PROVIDER_UNVERIFIED',$denied);
        }
        try{Dated::normalize($id,str_replace($d1,$d0,$raw));self::fail('Wrong date accepted');}catch(\RuntimeException $e){self::assertSame('II_FINMIND_DATED_EXACT_DATE',$e->getMessage());}
        // Existing shared provider cost stop must prevent date requests too.
        DB::table('ii_market_history_runs')->where(['user_id'=>$u->id,'source'=>Dated::SOURCE,'identity'=>$id])->update(['status'=>'BLOCKED_COST','next_at'=>null]);
        self::assertSame('BLOCKED_COST',app(FinMindHistoryFallback::class)->run($u->id,'2330',$start->format('Y-m'))['status']);
        self::assertSame('BLOCKED_COST',$local->acquire($u->id,Dated::SOURCE,'2330:'.$d0)['status']);
        self::assertSame('ALREADY_STORED',$local->acquire($u->id,Dated::SOURCE,$id)['status']);
        Http::assertSentCount(3);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        $this->travelBack();
    }

    public function test_daily_index_closes_extend_observed_sessions_and_conflict_holds_recovery():void
    {
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $today=now('UTC')->startOfDay();
        $d0=$today->copy()->subDays(5)->toDateString();
        $d1=$today->copy()->subDays(4)->toDateString();
        $roc=fn($d)=>sprintf('%03d%s',(int)substr($d,0,4)-1911,str_replace('-','',substr($d,5)));
        $daily=[];
        foreach(['發行量加權股價指數','發行量加權股價報酬指數','臺灣50指數','臺灣50報酬指數'] as $name){
            $daily[]=['指數'=>$name,'日期'=>$roc($d1),'收盤指數'=>'1001','特殊處理註記'=>''];
        }
        $index=[
            ['Date'=>$roc($d0),'OpeningIndex'=>'1000','HighestIndex'=>'1004','LowestIndex'=>'999','ClosingIndex'=>'1001'],
            ['Date'=>$roc($d1),'OpeningIndex'=>'1000','HighestIndex'=>'1004','LowestIndex'=>'999','ClosingIndex'=>'1002'],
        ];
        Http::fake([
            TwseDailyIndexCloses::URL=>Http::response(json_encode($daily,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR)),
            TwseIndexObservation::URL=>Http::response(json_encode($index,JSON_THROW_ON_ERROR)),
        ]);
        $this->travelTo($today->copy()->subDays(2));
        $archive=app(OfficialMarketReferenceArchive::class);
        self::assertSame('STORED',$archive->acquire($u->id,TwseDailyIndexCloses::SOURCE,'ALL',TwseDailyIndexCloses::RIGHTS)['status']);
        $this->travelTo($today->copy()->subDay());
        $planner=app(TaiwanMarketCoverage::class);
        $initial=$planner->inspect($u->id,'2330@XTAI',$d0,$d1,now('UTC')->toDateString());
        self::assertSame([$d1],$initial['observed_index_dates']);
        self::assertSame(['2330:'.$d1],$initial['recovery_candidates']);
        // Seed from the first observation, then introduce a contradictory
        // source before dispatch on the same UTC day.
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>str_replace('-','',$d0),'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $q=app(ExtendedHistoryQueue::class);
        $q->seed($u->id,Dated::SOURCE,['2330:'.$d1]);
        $q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS);
        self::assertSame('STORED',$archive->acquire($u->id,TwseIndexObservation::SOURCE,'ALL',TwseIndexObservation::RIGHTS)['status']);
        $dispatch=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('REVIEW_REQUIRED',$dispatch['status']);
        self::assertSame('INDEX_VERSION_CONFLICT',$dispatch['reason']);
        self::assertSame(0,$dispatch['requests']);
        self::assertSame(1,(int)$q->status($u->id,Dated::SOURCE)['jobs']['REVIEW_REQUIRED']);
        $this->travelBack();
        $reconciled=$planner->inspect($u->id,'2330@XTAI',$d0,$d1,$today->toDateString());
        self::assertSame([$d0,$d1],$reconciled['observed_index_dates']);
        self::assertSame('INDEX_VERSION_CONFLICT',$reconciled['index_conflicts'][$d1]);
        self::assertSame([],$reconciled['recovery_candidates']);
        self::assertSame('OBSERVED_INDEX_DATE_REQUIRED',$planner->dispatchEvidence($u->id,'2330:'.$today->copy()->subDays(10)->toDateString(),true)['status']);
        self::assertSame(0,$reconciled['requests']);
        self::assertFalse($reconciled['calendar_complete_verified']);
        self::assertFalse($reconciled['predictive_admitted']);
        Http::assertSentCount(2);
    }

    public function test_listing_report_preserves_source_dates_and_never_infers_historical_identity():void
    {
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $today=now('UTC')->startOfDay();
        $this->travelTo($today->copy()->subDay());
        $date=now('UTC')->subDay()->toDateString();
        $daily=[['Date'=>str_replace('-','',$date),'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']];
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($daily,JSON_THROW_ON_ERROR));
        $row=['Code'=>'2330','Company'=>'Listing fixture','ApplicationDate'=>'1000101','CommitteeDate'=>'','ApprovedDate'=>'1000201','AgreementDate'=>'','ListingDate'=>'1000301','ApprovedListingDate'=>'1000401','Note'=>''];
        $older=array_replace($row,['Code'=>'9999','Company'=>'Incomplete fixture','ApplicationDate'=>'','ApprovedDate'=>'','ListingDate'=>'','ApprovedListingDate'=>'']);
        $raw=json_encode([$row,$older],JSON_THROW_ON_ERROR);
        $source='TWSE_LISTINGS';$rights=CorporateLifecycleSources::TWSE_RIGHTS[$source];
        Http::fake([CorporateLifecycleSources::TWSE_LISTINGS=>Http::response($raw)]);
        $archive=app(OfficialMarketReferenceArchive::class);
        $denied=null;
        try{$archive->acquire($u->id,$source,'ALL','Unverified rights cannot activate listing acquisition');}
        catch(\InvalidArgumentException $e){$denied=$e->getMessage();}
        self::assertSame('II_TWSE_LIFECYCLE_RIGHTS',$denied);
        Http::assertNothingSent();
        $q=app(ExtendedHistoryQueue::class);
        self::assertFalse($q->status($u->id,$source)['enabled']);
        $result=$archive->acquire($u->id,$source,'ALL',$rights);
        self::assertSame('STORED',$result['status']);
        self::assertSame(hash('sha256',$raw),$result['source_sha256']);
        self::assertSame('MISSING',app(CorporateLifecycleSources::class)->inspectTaiwan($u->id,'2330@XTAI',now('UTC')->toDateString())['sources'][$source]['status']);
        $this->travelBack();
        $r=app(CorporateLifecycleSources::class)->inspectTaiwan($u->id,'2330@XTAI',$today->toDateString());
        self::assertSame('SOURCE_REPORTED_ONLY',$r['sources'][$source]['status']);
        $entry=$r['sources'][$source]['rows'][0];
        self::assertSame('2011-03-01',$entry['row']['listing_date_field_reported']);
        self::assertSame('2011-04-01',$entry['row']['approved_listing_date_field_reported']);
        self::assertNull($entry['row']['effective_date']);
        self::assertFalse($entry['row']['executed_verified']);
        self::assertFalse($r['historical_identity_verified']);
        self::assertSame(hash('sha256',$raw),$entry['archive_sha256']);
        $missing=app(CorporateLifecycleSources::class)->inspectTaiwan($u->id,'9999@XTAI',$today->toDateString());
        self::assertNull($missing['sources'][$source]['rows'][0]['row']['listing_date_field_reported']);
        self::assertNull($missing['sources'][$source]['rows'][0]['row']['approved_listing_date_field_reported']);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $unauthorized=null;
        try{app(CorporateLifecycleSources::class)->inspectTaiwan($other->id,'2330@XTAI',$today->toDateString());}
        catch(\InvalidArgumentException $e){$unauthorized=$e->getMessage();}
        self::assertSame('II_LIFECYCLE_HISTORY_SCOPE',$unauthorized);
        $badDate=null;
        try{CorporateLifecycleSources::normalize($source,'ALL',[array_replace($row,['ApprovedListingDate'=>'1000230'])]);}
        catch(\RuntimeException $e){$badDate=$e->getMessage();}
        self::assertSame('II_LIFECYCLE_DATE',$badDate);
        $badQuery=null;
        try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',CorporateLifecycleSources::TWSE_LISTINGS.'?token=bad'));}
        catch(\RuntimeException $e){$badQuery=$e->getMessage();}
        self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$badQuery);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Riwayat pencatatan dan tindakan korporasi')->assertSee('2011-03-01')->assertSee('2011-04-01');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.issuer_lifecycle.sources.TWSE_LISTINGS.status','SOURCE_REPORTED_ONLY')->assertJsonPath('trading_authorized',false);
        self::assertTrue($q->configure($u->id,$source,true,$rights)['enabled']);
        Http::assertSentCount(1);
    }

    public function test_date_scoped_index_reconciles_old_versions_and_closed_schedule_before_dispatch():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-04-05 12:00:00','UTC'));
        $archive=app(OfficialMarketReferenceArchive::class);$planner=app(TaiwanMarketCoverage::class);
        $source=TwseIndexObservation::SOURCE;$rights=TwseIndexObservation::RIGHTS;
        // More than fifty later distinct originals must not hide an older
        // conflicting version for a requested date.
        $put=function(string $date,string $close)use($u,$source,$rights){
            $roc=sprintf('%03d%s',(int)substr($date,0,4)-1911,str_replace('-','',substr($date,5)));
            $raw=json_encode([['Date'=>$roc,'OpeningIndex'=>'1000','HighestIndex'=>'2000','LowestIndex'=>'900','ClosingIndex'=>$close]],JSON_THROW_ON_ERROR);
            $sha=hash('sha256',$raw);
            DB::transaction(function()use($u,$source,$rights,$raw,$sha){
                $id=DB::table('ii_official_market_reference_archives')->insertGetId(['user_id'=>$u->id,'source'=>$source,'subject'=>'ALL','sha256'=>$sha,'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>TwseIndexObservation::URL,'rights_reference'=>$rights,'acquired_at'=>now('UTC')]);
                \App\Services\TwseReferenceDateIndex::register(DB::table('ii_official_market_reference_archives')->where('id',$id)->first());
                app(\App\Services\TemporalEvidence::class)->record($u->id,'REFERENCE',$source,'ALL',$sha);
            });
        };
        $put('2025-01-03','1001');$put('2025-01-03','1002');
        $put('2025-01-06','1001');
        for($i=0;$i<55;$i++)$put('2025-03-03',(string)(1100+$i));
        $this->travel(1)->days();
        $cutoff=now('UTC')->toDateString();
        $r=$planner->inspect($u->id,'2330@XTAI','2025-01-03','2025-01-06',$cutoff);
        self::assertSame(58,$r['index_total_versions']);self::assertSame(3,$r['index_versions_examined']);
        self::assertSame('INDEX_VERSION_CONFLICT',$r['index_conflicts']['2025-01-03']);
        self::assertSame(['2330:2025-01-06'],$r['recovery_candidates']);
        self::assertSame('ELIGIBLE',$planner->dispatchEvidence($u->id,'2330:2025-01-06',true)['status']);
        $schedule=[['Name'=>'市場無交易','Date'=>'1140106','Weekday'=>'一','Description'=>'Fixture explicit non-trading date']];
        Http::preventStrayRequests();Http::fake([TwseTradingSchedule::URL=>Http::response(json_encode($schedule,JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR))]);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20250103','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $q=app(ExtendedHistoryQueue::class);$q->seed($u->id,Dated::SOURCE,['2330:2025-01-06']);
        $q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS);
        self::assertSame('STORED',$archive->acquire($u->id,TwseTradingSchedule::SOURCE,'ALL',TwseTradingSchedule::RIGHTS)['status']);
        // Same-day notice is not visible at historical cutoff but must hold
        // operational dispatch before any alternate network request.
        self::assertSame(['2330:2025-01-06'],$planner->inspect($u->id,'2330@XTAI','2025-01-03','2025-01-06',$cutoff)['recovery_candidates']);
        self::assertSame('SCHEDULED_NO_TRADING',$planner->dispatchEvidence($u->id,'2330:2025-01-06',true)['status']);
        $dispatch=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('REVIEW_REQUIRED',$dispatch['status']);self::assertSame('SCHEDULED_NO_TRADING',$dispatch['reason']);self::assertSame(0,$dispatch['requests']);
        $this->travel(1)->days();
        $r=$planner->inspect($u->id,'2330@XTAI','2025-01-03','2025-01-06',now('UTC')->toDateString());
        self::assertSame('INDEX_SCHEDULE_CONFLICT',$r['index_conflicts']['2025-01-06']);self::assertSame([],$r['recovery_candidates']);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Indeks teramati, tetapi jadwal resmi menyatakan tidak ada perdagangan');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.market_coverage.index_conflicts.2025-01-06','INDEX_SCHEDULE_CONFLICT');
        // Derived-index omission fails closed; deterministic additive rebuild
        // on this isolated test DB does not alter source originals.
        $originals=DB::table('ii_official_market_reference_archives')->orderBy('id')->get()->map(fn($a)=>(array)$a)->all();
        DB::table(\App\Services\TwseReferenceDateIndex::TABLE)->where('archive_id',$originals[0]['id'])->delete();
        self::assertSame('INDEX_REFERENCE_REVIEW',$planner->dispatchEvidence($u->id,'2330:2025-01-06',true)['status']);
        $repair=app(\App\Services\TwseReferenceDateIndex::class)->repair($u->id,$source,0,2);
        self::assertSame(1,$repair['repaired']);self::assertSame(2,$repair['checked']);self::assertNotNull($repair['next_after']);
        self::assertSame(0,app(\App\Services\TwseReferenceDateIndex::class)->repair($u->id,$source,0,2)['repaired']);
        self::assertSame('SCHEDULED_NO_TRADING',$planner->dispatchEvidence($u->id,'2330:2025-01-06',true)['status']);
        $migration=require database_path('migrations/2026_12_06_142000_create_ii_twse_reference_date_index.php');
        $migration->down();$migration->up();
        self::assertSame($originals,DB::table('ii_official_market_reference_archives')->orderBy('id')->get()->map(fn($a)=>(array)$a)->all());
        self::assertSame('SCHEDULED_NO_TRADING',$planner->dispatchEvidence($u->id,'2330:2025-01-06',true)['status']);
        self::assertFalse($r['calendar_complete_verified']);self::assertFalse($r['predictive_admitted']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_recovery_vetoes_known_identity_changes_and_missing_temporal_lineage():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $d='2025-02-03';$id='2330:'.$d;$identity='2330@XTAI';
        $raw=json_encode([['Date'=>'1140203','OpeningIndex'=>'1000','HighestIndex'=>'1020','LowestIndex'=>'990','ClosingIndex'=>'1001']],JSON_THROW_ON_ERROR);
        $source=TwseIndexObservation::SOURCE;$rights=TwseIndexObservation::RIGHTS;
        Http::preventStrayRequests();Http::fake([TwseIndexObservation::URL=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);$p=app(TaiwanMarketCoverage::class);
        self::assertSame('STORED',$a->acquire($u->id,$source,'ALL',$rights)['status']);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20250204','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $this->travel(1)->days();$cutoff=now('UTC')->toDateString();
        self::assertSame([$id],$p->inspect($u->id,$identity,$d,$d,$cutoff)['recovery_candidates']);
        $q=app(ExtendedHistoryQueue::class);$q->seed($u->id,Dated::SOURCE,[$id]);$q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS);
        $ref=app(\App\Services\HistoricalMarketReferenceEvidence::class);
        $common=['from'=>$d,'to'=>$d,'source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true,'subject'=>$identity];
        $map=$common+['kind'=>'security_identity','rows'=>[['identity'=>$identity,'security_id'=>'FIXTURE:SECURITY','issuer_id'=>'FIXTURE:ISSUER','listing_status'=>'DELISTED']]];
        $ref->import($u->id,json_encode($map,JSON_THROW_ON_ERROR));
        self::assertSame([$id],$p->inspect($u->id,$identity,$d,$d,$cutoff)['recovery_candidates']);
        self::assertSame('SECURITY_LISTING_REVIEW',$p->dispatchEvidence($u->id,$id,true)['status']);
        $result=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('REVIEW_REQUIRED',$result['status']);self::assertSame('SECURITY_LISTING_REVIEW',$result['reason']);self::assertSame(0,$result['requests']);
        $this->travel(1)->days();
        $r=$p->inspect($u->id,$identity,$d,$d,now('UTC')->toDateString());
        self::assertSame([],$r['recovery_candidates']);self::assertSame('SECURITY_LISTING_REVIEW',$r['identity_recovery_holds'][$d]['status']);
        $map['rows'][0]['listing_status']='LISTED';$ref->import($u->id,json_encode($map,JSON_THROW_ON_ERROR));
        self::assertSame('SECURITY_REFERENCE_CONFLICT',$p->dispatchEvidence($u->id,$id,true)['status']);
        // Maintenance cannot invent temporal observations or alter originals.
        $original=DB::table('ii_official_market_reference_archives')->where('source',$source)->first();
        DB::table('ii_temporal_observations')->where(['source'=>$source,'domain'=>'REFERENCE'])->delete();
        self::assertSame('INDEX_REFERENCE_REVIEW',$p->dispatchEvidence($u->id,$id,true)['status']);
        $repair=app(\App\Services\TwseReferenceDateIndex::class)->repair($u->id,$source);
        self::assertSame('REVIEW_REQUIRED',$repair['status']);self::assertSame('II_TWSE_DATE_INDEX_TEMPORAL_REQUIRED',$repair['review'][0]['reason']);
        self::assertSame((array)$original,(array)DB::table('ii_official_market_reference_archives')->where('id',$original->id)->first());
        self::assertDatabaseMissing('ii_temporal_observations',['source'=>$source,'domain'=>'REFERENCE']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_dated_reuse_requires_recorded_lineage_and_unverified_identity_is_held():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        Http::preventStrayRequests();Http::fake();
        $date='2025-02-03';$id='2330:'.$date;$unknown='9999:'.$date;
        $raw=json_encode(['status'=>200,'data'=>[['date'=>$date,'stock_id'=>'2330','open'=>101,'max'=>104,'min'=>100,'close'=>103,'Trading_Volume'=>2000]]],JSON_THROW_ON_ERROR);
        $sha=hash('sha256',$raw);
        $key=['user_id'=>$u->id,'source'=>Dated::SOURCE,'identity'=>$id];
        DB::table('ii_market_history_evidence')->insert($key+['sha256'=>$sha,'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>Dated::spec($id)['url'],'acquired_at'=>now('UTC')]);
        $archive=app(ExtendedMarketHistory::class);
        self::assertFalse($archive->read($u->id,Dated::SOURCE,$id)['temporal_observation_recorded']);
        $r=app(Dated::class)->acquire($u->id,$id);
        self::assertSame('REVIEW_REQUIRED',$r['status']);self::assertSame('II_FINMIND_DATED_LINEAGE',$r['reason']);self::assertSame(0,$r['requests']);
        $q=app(ExtendedHistoryQueue::class);
        $q->seed($u->id,Dated::SOURCE,[$id,$unknown]);$q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS);
        self::assertSame('REVIEW_REQUIRED',$q->tick($u->id,Dated::SOURCE)['status']);
        $this->travel(6)->minutes();
        $r=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('UNVERIFIED_IDENTITY',$r['status']);self::assertSame('II_FINMIND_DATED_IDENTITY_UNVERIFIED',$r['reason']);self::assertSame(0,$r['requests']);
        foreach([$id,$unknown] as $identity){
            $job=DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>Dated::SOURCE,'identity'=>$identity])->first();
            self::assertSame('REVIEW_REQUIRED',$job->status);self::assertSame(0,(int)$job->attempts);self::assertNull($job->next_at);
        }
        $this->travel(6)->minutes();
        self::assertSame('IDLE',$q->tick($u->id,Dated::SOURCE)['status']);
        self::assertSame(0,$q->seed($u->id,Dated::SOURCE,[$id,$unknown])['inserted']);
        self::assertSame(1,DB::table('ii_market_history_evidence')->where($key)->count());
        self::assertDatabaseMissing('ii_temporal_observations',['user_id'=>$u->id,'domain'=>'MARKET','source'=>Dated::SOURCE,'subject'=>$id]);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        Http::assertNothingSent();$this->travelBack();
    }

    public function test_reported_listing_boundaries_veto_recovery_even_after_later_omissions():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $a=app(OfficialMarketReferenceArchive::class);$p=app(TaiwanMarketCoverage::class);
        $identity='2330@XTAI';$date='2025-02-03';$id='2330:'.$date;
        Http::preventStrayRequests();Http::fake([TwseIndexObservation::URL=>Http::response(json_encode([['Date'=>'1140203','OpeningIndex'=>'1000','HighestIndex'=>'1020','LowestIndex'=>'990','ClosingIndex'=>'1001']],JSON_THROW_ON_ERROR))]);
        self::assertSame('STORED',$a->acquire($u->id,TwseIndexObservation::SOURCE,'ALL',TwseIndexObservation::RIGHTS)['status']);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20250204','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $this->travel(1)->days();$cutoff=now('UTC')->toDateString();
        self::assertSame([$id],$p->inspect($u->id,$identity,$date,$date,$cutoff)['recovery_candidates']);
        $q=app(ExtendedHistoryQueue::class);$q->seed($u->id,Dated::SOURCE,[$id]);$q->configure($u->id,Dated::SOURCE,true,Dated::RIGHTS);
        // Store one older reported delisting, then six distinct later
        // originals without this alias. The display's five-entry sample
        // cannot be used as the operational gate.
        $source='TWSE_DELISTINGS';$scope=['user_id'=>$u->id,'source'=>$source,'subject'=>'ALL'];
        $put=function(array $rows)use($u,$source,$scope){
            $raw=json_encode($rows,JSON_THROW_ON_ERROR);$sha=hash('sha256',$raw);
            DB::transaction(function()use($u,$source,$scope,$raw,$sha){
                DB::table('ii_official_market_reference_archives')->insert($scope+['sha256'=>$sha,'compressed_base64'=>\App\Services\MarketHistoryCompression::encode($raw),'raw_bytes'=>strlen($raw),'source_url'=>CorporateLifecycleSources::TWSE_DELISTINGS,'rights_reference'=>CorporateLifecycleSources::TWSE_RIGHTS[$source],'acquired_at'=>now('UTC')->format('Y-m-d H:i:s')]);
                app(\App\Services\TemporalEvidence::class)->record($u->id,'REFERENCE',$source,'ALL',$sha);
            });
            return $sha;
        };
        $sha=$put([['DelistingDate'=>'114/02/01','Company'=>'Fixture','Code'=>'2330']]);
        for($i=0;$i<6;$i++){$this->travel(1)->minutes();$put([['DelistingDate'=>'114/02/01','Company'=>'Other '.$i,'Code'=>'9999']]);}
        self::assertSame([$id],$p->inspect($u->id,$identity,$date,$date,$cutoff)['recovery_candidates']);
        self::assertSame('SECURITY_REPORTED_LISTING_BOUNDARY',$p->dispatchEvidence($u->id,$id,true)['status']);
        $r=$q->tick($u->id,Dated::SOURCE);
        self::assertSame('REVIEW_REQUIRED',$r['status']);self::assertSame('SECURITY_REPORTED_LISTING_BOUNDARY',$r['reason']);self::assertSame(0,$r['requests']);
        $this->travel(1)->days();
        $r=$p->inspect($u->id,$identity,$date,$date,now('UTC')->toDateString());
        self::assertSame([],$r['recovery_candidates']);
        $review=$r['identity_recovery_holds'][$date]['official_listing_review'];
        self::assertSame(7,$review['versions_examined']);self::assertSame($sha,$review['reported_boundaries'][0]['source_sha256']);self::assertFalse($review['historical_identity_verified']);
        // An unrecorded original must not silently turn into no evidence.
        DB::table('ii_temporal_observations')->where($scope+['domain'=>'REFERENCE','content_sha256'=>$sha])->delete();
        self::assertSame('SECURITY_OFFICIAL_LIFECYCLE_REVIEW',$p->dispatchEvidence($u->id,$id,true)['status']);
        self::assertSame(7,DB::table('ii_official_market_reference_archives')->where($scope)->count());
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_recovery_budget_is_fair_and_does_not_reset_existing_jobs():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        Http::preventStrayRequests();Http::fake();
        $groups=[];
        foreach(['2330','2317','2454'] as $code){
            $ids=[];
            for($i=0;$i<30;$i++)$ids[]=$code.':'.now('UTC')->subDays(30-$i)->toDateString();
            $groups[]=$ids;
        }
        $existing=array_slice($groups[0],0,25);
        $selected=TaiwanMarketCoverage::selectNewRecoveryJobs($groups,$existing);
        self::assertCount(50,$selected);
        self::assertSame([$groups[0][25],$groups[1][0],$groups[2][0]],array_slice($selected,0,3));
        self::assertSame([],array_values(array_intersect($existing,$selected)));
        $next=TaiwanMarketCoverage::selectNewRecoveryJobs($groups,array_merge($existing,$selected));
        self::assertCount(15,$next);
        self::assertCount(90,array_unique(array_merge($existing,$selected,$next)));
        $q=app(ExtendedHistoryQueue::class);
        $q->seed($u->id,Dated::SOURCE,[$existing[0]]);
        $key=['user_id'=>$u->id,'source'=>Dated::SOURCE,'identity'=>$existing[0]];
        DB::table('ii_extended_history_jobs')->where($key)->update(['status'=>'REVIEW_REQUIRED','attempts'=>3,'next_at'=>null]);
        $q->seed($u->id,Dated::SOURCE,$selected);
        self::assertSame('REVIEW_REQUIRED',DB::table('ii_extended_history_jobs')->where($key)->value('status'));
        self::assertSame(3,(int)DB::table('ii_extended_history_jobs')->where($key)->value('attempts'));
        $q->configure($u->id,Dated::SOURCE,true);
        $policy=fn()=>DB::table('ii_extended_history_policies')->where(['user_id'=>$u->id,'source'=>Dated::SOURCE]);
        self::assertSame(Dated::RIGHTS,$policy()->first()->rights_reference);
        $until=now('UTC')->addHour()->format('Y-m-d H:i:s');
        $policy()->update(['rights_reference'=>'Stale metadata fixture','next_at'=>$until]);
        self::assertSame('COOLDOWN',$q->tick($u->id,Dated::SOURCE)['status']);
        self::assertSame(Dated::RIGHTS,$policy()->first()->rights_reference);
        self::assertSame($until,$policy()->first()->next_at);
        $policy()->update(['rights_reference'=>'','status'=>'BLOCKED_COST']);
        self::assertSame('BLOCKED_COST',$q->tick($u->id,Dated::SOURCE)['status']);
        self::assertSame('',$policy()->first()->rights_reference);
        $q->configure($u->id,Dated::SOURCE,false);
        self::assertSame('DISABLED',$q->tick($u->id,Dated::SOURCE)['status']);
        self::assertSame(50,DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>Dated::SOURCE,'status'=>'QUEUED'])->count());
        Http::assertNothingSent();$this->travelBack();
    }

    public function test_autonomous_public_collection_needs_no_manual_pilot():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $q=app(ExtendedHistoryQueue::class);
        $q->configure($u->id,'TWSE_DELISTINGS',false);
        $date='2025-03-04';$src=\App\Services\SecDailyFilingIndex::class;
        $raw="Description: Master Index\nCIK|Company Name|Form Type|Date Filed|Filename\n-----\n320193|APPLE INC|10-K|2025-03-04|edgar/data/320193/0000320193-25-000001.txt\n";
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        Http::preventStrayRequests();Http::fake([
            $src::url($date)=>Http::response($raw),
            TwseIndexObservation::URL=>Http::response(json_encode([['Date'=>'1140304','OpeningIndex'=>'1000','HighestIndex'=>'1020','LowestIndex'=>'990','ClosingIndex'=>'1001']],JSON_THROW_ON_ERROR)),
        ]);
        $result=$q->enrollPublicReferences($u->id);
        self::assertGreaterThan(0,$result['inserted']);
        self::assertSame(0,$q->enrollPublicReferences($u->id)['inserted']);
        self::assertFalse($q->status($u->id,'TWSE_DELISTINGS')['enabled']);
        self::assertSame('STORED',$q->tick($u->id,TwseIndexObservation::SOURCE)['status']);
        $collector=app($src);
        self::assertSame('HOLD_SEC_CONTACT_REQUIRED',$collector->collect($u->id,'')['status']);
        self::assertSame('STORED',$collector->collect($u->id,'research@example.test')['status']);
        $archive=app(OfficialMarketReferenceArchive::class);
        $stored=$archive->read($u->id,$src::SOURCE,$date);
        self::assertSame(hash('sha256',$raw),$stored['source_sha256']);
        self::assertSame('SEC:0000320193',$stored['rows'][0]['issuer_id']);
        self::assertTrue($stored['temporal_observation_recorded']);
        self::assertNull($archive->read($u->id,$src::SOURCE,$date,'2025-03-05'));
        self::assertSame(0,$archive->acquire($u->id,$src::SOURCE,$date,'','research@example.test')['requests']);
        self::assertFalse($src::allowed(str_replace('QTR1','QTR2',$src::url($date))));
        Http::assertSentCount(2);$this->travelBack();
    }

    public function test_dividend_decisions_are_collected_without_pilot_and_do_not_imply_payment():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $source=\App\Services\TwseDividendDistributions::class;
        $row=['出表日期'=>'1141120','公司代號'=>'2330','公司名稱'=>'台積電','決議（擬議）進度'=>'董事會決議','股利年度'=>'114','股利所屬年(季)度'=>'第3季','股利所屬期間'=>'1140701~1140930','期別'=>'1','董事會（擬議）股利分派日'=>'1141110','股東會日期'=>'','股東配發-盈餘分配之現金股利(元/股)'=>'9.00000000','股東配發-法定盈餘公積發放之現金(元/股)'=>'0.0','股東配發-資本公積發放之現金(元/股)'=>'0.0'];
        $unknown=array_replace($row,['公司代號'=>'2317','股東配發-盈餘分配之現金股利(元/股)'=>'']);
        $raw=json_encode([$row,$row,$unknown],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        Http::preventStrayRequests();Http::fake([$source::URL=>Http::response($raw)]);
        $q=app(ExtendedHistoryQueue::class);$q->enrollPublicReferences($u->id);
        self::assertSame('STORED',$q->tick($u->id,$source::SOURCE)['status']);
        $s=app($source);
        $r=$s->inspect($u->id,'2330@XTAI');
        self::assertCount(1,$r['rows']);
        self::assertEqualsWithDelta(9,$r['rows'][0]['cash_per_share_reported'],1e-12);
        self::assertSame('2025-09-30',$r['rows'][0]['period_to']);
        self::assertFalse($r['rows'][0]['paid_verified']);
        self::assertNull($r['rows'][0]['payment_date']);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        self::assertNull($s->inspect($u->id,'2317@XTAI')['rows'][0]['cash_per_share_reported']);
        self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20')['status']);
        self::assertSame('ALREADY_STORED',app(OfficialMarketReferenceArchive::class)->acquire($u->id,$source::SOURCE,'ALL','')['status']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_dividend_calendar_reuses_local_notice_and_price_without_inventing_yield():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $notice=['Date'=>'1141125','Code'=>'2330','Name'=>'Fixture','Exdividend'=>'息','StockDividendRatio'=>'','SubscriptionRatio'=>'','SubscriptionPricePerShare'=>'','CashDividend'=>'7','SharesOffered'=>'','SharesEmpOwner'=>'','SharesholderOwner'=>'','StockHoldingRatio'=>''];
        $rows=[$notice,$notice,array_replace($notice,['Date'=>'1141126','CashDividend'=>'5']),array_replace($notice,['Date'=>'1141126','CashDividend'=>'6']),array_replace($notice,['Date'=>'1141127','CashDividend'=>'']),array_replace($notice,['Date'=>'1141128','Exdividend'=>'權息','StockDividendRatio'=>'0.1']),array_replace($notice,['Date'=>'1141120']),array_replace($notice,['Date'=>'1141119'])];
        $raw=json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Http::preventStrayRequests();Http::fake([CorporateLifecycleSources::TWSE_ACTIONS=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);
        self::assertSame('STORED',$a->acquire($u->id,'TWSE_ACTION_NOTICES','ALL','')['status']);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20251119','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'98','ClosingPrice'=>'100','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $this->travel(1)->days();
        $h=app(UnifiedHistoricalMarketData::class)->read($u->id,'2330@XTAI','2025-11-19','2025-11-20','2025-11-21');
        $prices=[];
        foreach($h['series'] as $p){$last=end($p['rows']);$prices[]=$p+['close'=>$last['close'],'last_source_sha256'=>$last['source_sha256']];}
        $summary=['as_of'=>'2025-11-21','series'=>$prices];
        $s=app(\App\Services\TwseDividendDistributions::class);
        $r=$s->inspect($u->id,'2330@XTAI',null,$summary);
        self::assertSame('MISSING',$r['status']); // decisions absent, calendar still available
        $calendar=$r['calendar'];
        self::assertSame('REPORTED_EX_DATE_CALENDAR',$calendar['status']);
        self::assertSame(hash('sha256',$raw),$calendar['source_sha256']);
        self::assertSame('2025-11-19',$calendar['price_reference']['date']);
        self::assertCount(4,$calendar['events']);
        [$cash,$conflict,$missing,$mixed]=$calendar['events'];
        self::assertSame('2025-11-25',$cash['ex_date_reported']);
        self::assertEqualsWithDelta(7,$cash['gross_cash_to_reference_price_pct'],1e-12);
        self::assertEqualsWithDelta(93,$cash['break_even_exit_before_costs'],1e-12);
        self::assertFalse($cash['paid_verified']);
        self::assertSame('CONFLICTING_REPORTED_AMOUNTS',$conflict['status']);
        self::assertSame('AMOUNT_NOT_AVAILABLE',$missing['status']);
        self::assertSame('MIXED_OR_NONCASH_ACTION',$mixed['status']);
        foreach([$conflict,$missing,$mixed] as $event)self::assertNull($event['gross_cash_to_reference_price_pct']);
        self::assertNull($s->inspect($u->id,'2330@XTAI')['calendar']['events'][0]['gross_cash_to_reference_price_pct']);
        self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20',$summary)['calendar']['status']);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Jadwal ex-dividend menurut pengumuman bursa')->assertSee('2025-11-25');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.dividends.calendar.events.0.ex_date_reported','2025-11-25');
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_finmind_dividend_history_automatic_enrollment_shared_gate_and_local_replay():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20251119','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'98','ClosingPrice'=>'100','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        $src=\App\Services\FinMindDividendHistory::class;
        $row=['date'=>'2019-06-30','stock_id'=>'2330','year'=>'107年','CashEarningsDistribution'=>8,'CashStatutorySurplus'=>0,'CashExDividendTradingDate'=>'2019-06-24','CashDividendPaymentDate'=>'2019-07-18','StockEarningsDistribution'=>0,'StockStatutorySurplus'=>0,'StockExDividendTradingDate'=>'','AnnouncementDate'=>'2019-06-06','AnnouncementTime'=>'15:47:30'];
        $unknown=array_replace($row,['date'=>'2020-06-24','CashEarningsDistribution'=>'','CashExDividendTradingDate'=>'2020-06-18','CashDividendPaymentDate'=>'']);
        $raw=json_encode(['status'=>200,'data'=>[$row,$row,$unknown]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $url=$src::spec('2330')['url'];
        Http::preventStrayRequests();Http::fake([$url=>Http::response($raw)]);
        $q=app(ExtendedHistoryQueue::class);$a=app(ExtendedMarketHistory::class);
        self::assertSame(1,$q->enrollDividendHistory($u->id)['inserted']);
        self::assertSame('ALREADY_ENROLLED_TODAY',$q->enrollDividendHistory($u->id)['status']);
        $result=$q->tick($u->id,$src::SOURCE);
        self::assertSame('STORED',$result['status']);self::assertSame(1,$result['requests']);
        self::assertSame('COOLDOWN',Dated::providerStop());
        $local=$a->read($u->id,$src::SOURCE,'2330');
        self::assertSame(hash('sha256',$raw),$local['source_sha256']);
        self::assertSame(2,$local['observations']);
        self::assertTrue($local['temporal_observation_recorded']);
        self::assertNull($local['rows'][0]['cash_per_share_reported']);
        self::assertNull($local['rows'][0]['payment_date_reported']);
        self::assertEqualsWithDelta(8,$local['rows'][1]['cash_per_share_reported'],1e-12);
        self::assertSame('2019-07-18',$local['rows'][1]['payment_date_reported']);
        self::assertFalse($local['rows'][1]['paid_verified']);
        self::assertNull($a->read($u->id,$src::SOURCE,'2330','2025-11-20'));
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$src::SOURCE,'2330',true)['status']);
        $this->travel(1)->days();
        $r=app(\App\Services\TwseDividendDistributions::class)->inspect($u->id,'2330@XTAI');
        self::assertSame(2,$r['historical']['observations']);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Histori distribusi dividen')->assertSee('2019-07-18');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.dividends.historical.observations',2);
        DB::table('ii_market_history_runs')->where(['user_id'=>$u->id,'source'=>$src::SOURCE,'identity'=>'2330'])->update(['status'=>'BLOCKED_COST','next_at'=>null]);
        self::assertSame('BLOCKED_COST',Dated::providerStop());
        self::assertSame('BLOCKED_COST',$a->acquire($u->id,$src::SOURCE,'2317')['status']);
        self::assertSame('ALREADY_STORED',$a->acquire($u->id,$src::SOURCE,'2330')['status']);
        self::assertFalse($src::allowed($url.'&token=bad'));
        self::assertFalse($src::allowed(str_replace('&data_id=2330','',$url)));
        try{$src::normalize('2330',json_encode(['status'=>200,'data'=>[array_replace($row,['stock_id'=>'2317'])]],JSON_THROW_ON_ERROR));self::fail('Wrong stock accepted');}catch(\RuntimeException $e){self::assertSame('II_FINMIND_DIVIDEND_IDENTITY',$e->getMessage());}
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_historical_dividend_capture_observations_and_explicit_costs():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        foreach(['20251107'=>100,'20251110'=>95,'20251111'=>96,'20251112'=>94,'20251113'=>97,'20251114'=>101] as $date=>$price){
            app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>(string)$date,'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>(string)$price,'HighestPrice'=>(string)($price+1),'LowestPrice'=>(string)($price-1),'ClosingPrice'=>(string)$price,'TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
        }
        $src=\App\Services\FinMindDividendHistory::class;
        $row=['date'=>'2025-11-15','stock_id'=>'2330','year'=>'114年','CashEarningsDistribution'=>8,'CashStatutorySurplus'=>0,'CashExDividendTradingDate'=>'2025-11-10','CashDividendPaymentDate'=>'2025-12-01','StockEarningsDistribution'=>0,'StockStatutorySurplus'=>0,'StockExDividendTradingDate'=>'','AnnouncementDate'=>'2025-10-01','AnnouncementTime'=>'15:47:30'];
        $raw=json_encode(['status'=>200,'data'=>[$row]],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        Http::preventStrayRequests();Http::fake([$src::spec('2330')['url']=>Http::response($raw)]);
        $a=app(ExtendedMarketHistory::class);
        self::assertSame('STORED',$a->acquire($u->id,$src::SOURCE,'2330')['status']);
        $s=app(\App\Services\TwseDividendDistributions::class);
        $current=$s->inspect($u->id,'2330@XTAI')['historical']['study'];
        self::assertSame('CURRENT_LOCAL_RESEARCH',$current['archive_read_mode']);
        self::assertSame('OBSERVED_WINDOW',$current['events'][0]['status']);
        self::assertSame(1,$current['summary'][0]['price_observations']);
        self::assertEqualsWithDelta(3,$current['summary'][0]['conditional_gross_return_pct']['mean'],1e-10);
        self::assertSame(0,$current['summary'][0]['conditional_net_return_pct']['count']);
        self::assertNull($current['summary'][0]['conditional_net_return_pct']['median']);
        $this->travel(1)->days();
        $study=$s->inspect($u->id,'2330@XTAI')['historical']['study'];
        $event=$study['events'][0];
        self::assertSame('OBSERVED_WINDOW',$event['status']);
        self::assertSame('TWSE_DAILY',$event['price_source']);
        self::assertSame('2025-11-07',$event['entry']['date']);
        self::assertSame([1,3,5],array_column($event['outcomes'],'observation'));
        self::assertEqualsWithDelta(-5,$event['outcomes'][0]['price_change_pct'],1e-10);
        self::assertEqualsWithDelta(3,$event['outcomes'][0]['conditional_gross_return_pct'],1e-10);
        self::assertNull($event['outcomes'][0]['conditional_net_return_pct']);
        self::assertSame('2025-11-14',$event['first_price_recovery_date']);
        self::assertSame('2025-11-10',$event['first_gross_break_even_date']);
        self::assertFalse($study['point_in_time_backtest']);self::assertFalse($study['predictive_admitted']);
        $costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>10];
        $net=$s->inspect($u->id,'2330@XTAI',null,null,$costs)['historical']['study'];
        self::assertEqualsWithDelta(100*(101*0.997+8*0.9-100*1.001)/(100*1.001),$net['events'][0]['outcomes'][2]['conditional_net_return_pct'],1e-10);
        self::assertSame('2025-11-10',$net['events'][0]['first_net_break_even_date']);
        self::assertSame(1,$net['summary'][0]['conditional_net_return_pct']['positive']);
        self::assertEqualsWithDelta(-5,$net['summary'][0]['matched_price_mean_pct'],1e-10);
        self::assertEqualsWithDelta($net['events'][0]['outcomes'][0]['conditional_net_return_pct'],$net['summary'][0]['conditional_net_return_pct']['median'],1e-10);
        $local=$a->read($u->id,$src::SOURCE,'2330');
        $reader=app(\App\Services\DividendCaptureStudy::class);
        $conflict=$local;$conflict['rows'][]=array_replace($local['rows'][0],['cash_per_share_reported'=>9]);
        $e=$reader->inspect($u->id,'2330@XTAI',$conflict,'2025-11-21',$costs)['events'][0];
        self::assertSame('MULTIPLE_REPORTED_RECORDS',$e['cash_status']);self::assertNull($e['outcomes'][0]['conditional_gross_return_pct']);self::assertNotNull($e['outcomes'][0]['price_change_pct']);
        $mixed=$local;$mixed['rows'][0]['stock_earnings_reported']=1;
        self::assertNull($reader->inspect($u->id,'2330@XTAI',$mixed,'2025-11-21')['events'][0]['outcomes'][0]['conditional_gross_return_pct']);
        self::assertSame('MISSING',$s->inspect($u->id,'2330@XTAI','2025-11-20')['historical']['status']);
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI']+$costs;
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Studi historis dividend capture')->assertSee('2025-11-14');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->assertJsonPath('evidence.dividends.historical.study.events.0.first_price_recovery_date','2025-11-14');
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_historical_model_replay_uses_only_existing_local_qualified_sample():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $model=app(\App\Services\PredictiveModelCompetition::class);
        $r=$model->runHistorical($u->id,'BBCA');
        self::assertSame('MISSING_LOCAL_ARCHIVE',$r['status']);
        $regime=$model->runRegimeReplay($u->id);
        self::assertSame('MISSING_LOCAL_ARCHIVES',$regime['status']);
        self::assertSame(\App\Services\PredictiveModelCompetition::REGIME_REPLAY_CODES,$regime['missing']);
        self::assertFalse($regime['predictive_admitted']);
        $similarity=$model->runSimilarityReplay($u->id);
        self::assertSame('MISSING_LOCAL_ARCHIVES',$similarity['status']);
        self::assertSame(\App\Services\PredictiveModelCompetition::SIMILARITY_CODES,$similarity['missing']);
        self::assertFalse($similarity['predictive_admitted']);
        $portfolio=app(\App\Services\PortfolioAndDriftDiagnostics::class)->historicalOptimization($u->id);
        self::assertSame('MISSING_LOCAL_ARCHIVES',$portfolio['status']);
        self::assertFalse($portfolio['predictive_admitted']);
        self::assertSame(0,$portfolio['requests']);
        self::assertFalse($r['predictive_admitted']);self::assertFalse($r['trading_authorized']);
        self::assertSame(0,$r['requests']);
        Http::assertNothingSent();
    }

    public function test_finmind_revenue_archive_preserves_period_and_provider_availability():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-06-15 12:00:00','UTC'));
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $src=\App\Services\FinMindRevenueHistory::class;$history=app(ExtendedMarketHistory::class);
        $make=fn($year,$month,$revenue,$created='')=>['date'=>(new \DateTimeImmutable(sprintf('%04d-%02d-01',$year,$month)))->modify('+1 month')->format('Y-m-d'),
            'stock_id'=>'2330','country'=>'Taiwan','revenue'=>$revenue,'revenue_year'=>$year,'revenue_month'=>$month,'create_time'=>$created];
        $rows=[$make(2025,4,100),$make(2026,3,120,'2026-04-21'),$make(2026,4,150,'2026-05-08'),$make(2026,5,180,'2026-06-09'),$make(2026,5,190,'2026-06-10')];
        $raw=json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([$src::spec('2330')['url']=>Http::response($raw)]);
        self::assertSame('STORED',$history->acquire($u->id,$src::SOURCE,'2330')['status']);
        self::assertSame('MISSING',app($src)->inspect($u->id,'2330','2026-06-15')['status']);
        $v=app($src)->inspect($u->id,'2330');
        self::assertSame(hash('sha256',$raw),$v['source_sha256']);
        self::assertSame(['2026-05'],$v['conflicting_periods']);
        self::assertNull($v['rows'][1]['provider_ingestion_date']);
        self::assertSame('2026-05-08',$v['rows'][2]['provider_ingestion_date']);
        self::assertNull($v['rows'][2]['official_publication_date']);
        self::assertEqualsWithDelta(25,$v['rows'][2]['mom_pct'],1e-10);
        self::assertEqualsWithDelta(50,$v['rows'][2]['yoy_pct'],1e-10);
        self::assertNull($v['rows'][1]['mom_pct']);
        self::assertFalse($v['predictive_admitted']);
        $queue=app(ExtendedHistoryQueue::class);
        self::assertSame('CONFIGURED',$queue->configure($u->id,$src::SOURCE,true)['status']);
        self::assertSame(1,$queue->seed($u->id,$src::SOURCE,['2330'])['inserted']);
        $this->travel(5)->minutes();
        self::assertSame('ALREADY_STORED',$queue->tick($u->id,$src::SOURCE)['status']);
        self::assertSame('STORED',DB::table('ii_extended_history_jobs')->where('source',$src::SOURCE)->value('status'));
        self::assertNotNull(DB::table('ii_extended_history_jobs')->where('source',$src::SOURCE)->value('next_at'));
        // A shared provider barrier applies even if the revenue job is already local.
        DB::table('ii_market_history_runs')->where('source',$src::SOURCE)->update(['next_at'=>now('UTC')->addMinutes(5)]);
        self::assertSame(0,$history->acquire($u->id,$src::SOURCE,'2330',true)['requests']);
        self::assertSame('COOLDOWN',$history->acquire($u->id,\App\Services\FinMindDividendHistory::SOURCE,'2330')['status']);
        DB::table('ii_market_history_runs')->where('source',$src::SOURCE)->update(['status'=>'BLOCKED_COST','next_at'=>null]);
        self::assertSame('BLOCKED_COST',$history->acquire($u->id,\App\Services\FinMindDividendHistory::SOURCE,'2330')['status']);
        Http::assertSentCount(1);$this->travelBack();
    }
}
