<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\CorporateLifecycleSources;
use App\Services\ExtendedHistoryQueue;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseLifecycleContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_verified_pilots_enable_bounded_distinct_cadences_and_preserve_prior_notices():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-05 12:00:00','UTC'));
        $notice=['Date'=>'1151208','Code'=>'00400A','Name'=>'Fixture ETF','Exdividend'=>'息','StockDividendRatio'=>'','SubscriptionRatio'=>'','SubscriptionPricePerShare'=>'','CashDividend'=>'0.060000','SharesOffered'=>'','SharesEmpOwner'=>'','SharesholderOwner'=>'','StockHoldingRatio'=>''];
        $actions=[$notice];$delist=[['DelistingDate'=>'115/11/18','Company'=>'Fixture company','Code'=>'1589']];
        $json=fn($rows)=>json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $status=200;
        Http::preventStrayRequests();Http::fake([
            CorporateLifecycleSources::TWSE_ACTIONS=>function()use(&$actions,&$status,$json){return Http::response($json($actions),$status);},
            CorporateLifecycleSources::TWSE_DELISTINGS=>function()use(&$delist,$json){return Http::response($json($delist));},
        ]);
        $a=app(OfficialMarketReferenceArchive::class);$q=app(ExtendedHistoryQueue::class);
        $s='TWSE_ACTION_NOTICES';$d='TWSE_DELISTINGS';
        $rights=CorporateLifecycleSources::TWSE_RIGHTS[$s];$dr=CorporateLifecycleSources::TWSE_RIGHTS[$d];
        try{$q->seed($u->id,$s);self::fail('Pilot required');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REFERENCE_PILOT_REQUIRED',$e->getMessage());}
        Http::assertNothingSent();
        $first=$a->acquire($u->id,$s,'ALL',$rights);
        self::assertSame('STORED',$first['status']);
        self::assertSame('STORED',$a->acquire($u->id,$d,'ALL',$dr)['status']);
        try{$a->acquire($u->id,$s,'ALL',$rights,'',true);self::fail('Activation required');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_LIFECYCLE_PILOT_SCOPE',$e->getMessage());}
        try{$q->configure($u->id,$s,true,'incorrect rights reference');self::fail('Exact rights required');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REFERENCE_RIGHTS_MISMATCH',$e->getMessage());}
        foreach([$s=>$rights,$d=>$dr] as $source=>$r){
            self::assertSame(1,$q->seed($u->id,$source)['inserted']);
            self::assertTrue($q->configure($u->id,$source,true,$r)['enabled']);
            self::assertSame('ALREADY_STORED',$q->tick($u->id,$source)['status']);
        }
        Http::assertSentCount(2);
        $this->travel(1)->days();$actions=[];
        $empty=$q->tick($u->id,$s);
        self::assertSame('STORED',$empty['status']);
        self::assertSame(0,$empty['observations']);
        self::assertSame('IDLE',$q->tick($u->id,$d)['status']);
        $h=$a->lifecycleHistory($u->id,$s,'ALL','00400A@XTAI');
        self::assertSame(2,$h['total_observations']);
        self::assertSame([],$h['versions'][0]['rows']);
        self::assertSame($first['source_sha256'],$h['versions'][1]['source_sha256']);
        self::assertFalse($h['versions'][1]['rows'][0]['executed_verified']);
        self::assertNull($h['versions'][1]['rows'][0]['cash_per_old']);
        self::assertFalse($h['corporate_action_coverage_verified']);
        self::assertFalse($h['historical_identity_verified']);
        $prior=$a->lifecycleHistory($u->id,$s,'ALL','00400A@XTAI','2026-12-06');
        self::assertSame(1,$prior['total_observations']);
        Http::assertSentCount(3);
        $this->travel(1)->days();$actions=[$notice];
        self::assertSame('STORED',$q->tick($u->id,$s)['status']);
        Http::assertSentCount(4);
        $this->travel(5)->days();$status=402;
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$s)['status']);
        self::assertSame('BLOCKED_COST',$q->status($u->id,$s)['provider_status']);
        self::assertSame('STORED',$q->tick($u->id,$d)['status']);
        self::assertSame($first['source_sha256'],$a->read($u->id,$s,'ALL')['source_sha256']);
        Http::assertSentCount(6);
        $this->travel(7)->days();
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$s)['status']);
        Http::assertSentCount(6);
    }
}
