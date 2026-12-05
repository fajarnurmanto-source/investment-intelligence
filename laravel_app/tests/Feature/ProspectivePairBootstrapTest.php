<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalResearchWarehouse;
use App\Services\ProspectivePairBootstrap;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class ProspectivePairBootstrapTest extends TestCase
{
    use RefreshDatabase;
    public function test_current_comparable_pair_preview_and_idempotent_store():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $this->travelTo(now('UTC')->setDate(2025,2,1)->startOfDay());
        $s=app(ProspectivePairBootstrap::class);
        self::assertSame('HOLD_MISSING_EXACT_SOURCE',$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY',true)['status']);
        for($i=1;$i<=21;$i++){
            $d=sprintf('202501%02d',$i+10);
            $rows=[];
            foreach(['2330','2317'] as $code)$rows[]=['Date'=>$d,'Code'=>$code,'Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'101','LowestPrice'=>'99','ClosingPrice'=>'100','TradeVolume'=>'1000'];
            app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        }
        self::assertSame('HOLD_MISSING_EXACT_SOURCE',$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY')['status']);
        $this->travel(1)->days();
        $p=$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY');
        self::assertSame('READY_RESEARCH_PAIR_PREVIEW',$p['status']);
        self::assertSame(21,$p['observations']);self::assertSame('2025-01-31',$p['to']);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);self::assertDatabaseCount('ii_pit_context_packages',0);
        $r=$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY',true);
        self::assertSame('STORED_RESEARCH_PAIR',$r['status']);
        self::assertFalse($r['benchmark_verified']);self::assertFalse($r['protocol_registered']);self::assertFalse($r['predictive_admitted']);
        self::assertSame($r,$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY',true));
        self::assertDatabaseCount('ii_pit_feature_snapshots',2);self::assertDatabaseCount('ii_pit_context_packages',2);
        self::assertDatabaseCount('ii_validation_protocols',0);self::assertDatabaseCount('ii_pit_outcome_labels',0);
        $this->artisan('ii:prospective-pair',['target'=>'2330@XTAI','benchmark'=>'2317@XTAI','--user'=>$u->id])->assertSuccessful();
        $continuity=app(\App\Services\TwseResearchContinuity::class);
        $continuity->enable($u->id,'2330@XTAI','2317@XTAI');
        $collected=$continuity->collect($u->id);
        self::assertSame('PROSPECTIVE_PROTOCOL_AVAILABLE',$collected['status']);
        self::assertSame(array_column(array_values($r['pairs']),'snapshot_id'),$collected['snapshot_ids']);
        self::assertSame(array_column(array_values($r['pairs']),'context_id'),$collected['context_ids']);
        self::assertDatabaseCount('ii_pit_feature_snapshots',2);
        self::assertDatabaseCount('ii_pit_context_packages',2);
        self::assertDatabaseCount('ii_validation_protocols',1);
        $this->travel(8)->days();
        self::assertSame('HOLD_STALE_ANCHOR',$s->run($u->id,'2330@XTAI','2317@XTAI','TWSE_DAILY',true)['status']);
        self::assertDatabaseCount('ii_pit_feature_snapshots',2);
        Http::assertNothingSent();
    }
}
