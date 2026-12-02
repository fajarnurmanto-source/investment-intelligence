<?php
namespace Tests\Feature;

use App\Models\User;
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
        $this->expectExceptionMessage('II_EXTENDED_INTEGRITY');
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
}
