<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\ExtendedHistoryQueue;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseIncomeEvidence;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseReferenceContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_income_queue_requires_verified_pilot_and_matching_rights_then_refreshes_without_resetting_cost_stop():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
        $source=TwseIncomeEvidence::SOURCE;
        $rights=TwseIncomeEvidence::RIGHTS;
        $q=app(ExtendedHistoryQueue::class);
        $row=['出表日期'=>'1141120','年度'=>'114','季別'=>'3','公司代號'=>'2330','公司名稱'=>'Fixture issuer','營業收入'=>'100000.00','營業成本'=>'40000.00','營業毛利（毛損）'=>'60000.00','營業利益（損失）'=>'50000.00','本期淨利（淨損）'=>'40000.00','淨利（淨損）歸屬於母公司業主'=>'39000.00','基本每股盈餘（元）'=>''];
        $status=200;
        Http::preventStrayRequests();
        Http::fake([TwseIncomeEvidence::URL=>function()use(&$row,&$status){return Http::response(json_encode([$row],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE),$status);}]);
        self::assertSame('DISABLED',$q->tick($u->id,$source)['status']);
        try{$q->seed($u->id,$source);self::fail('Seed must require verified pilot');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REFERENCE_PILOT_REQUIRED',$e->getMessage());}
        Http::assertNothingSent();
        $archive=app(OfficialMarketReferenceArchive::class);
        $first=$archive->acquire($u->id,$source,'ALL',$rights);
        self::assertSame('STORED',$first['status']);
        self::assertSame(1,$q->seed($u->id,$source)['inserted']);
        self::assertSame(0,$q->seed($u->id,$source)['inserted']);
        try{$q->configure($u->id,$source,true,'Different reviewed rights reference');self::fail('Rights must match pilot');}catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_REFERENCE_RIGHTS_MISMATCH',$e->getMessage());}
        self::assertSame('DISABLED',$q->tick($u->id,$source)['status']);
        self::assertTrue($q->configure($u->id,$source,true,$rights)['enabled']);
        self::assertSame('ALREADY_STORED',$q->tick($u->id,$source)['status']);
        Http::assertSentCount(1);
        $this->travel(7)->days();
        $row['出表日期']='1141127';$row['營業收入']='100001.00';
        $second=$q->tick($u->id,$source);
        self::assertSame('STORED',$second['status']);
        self::assertNotSame($first['source_sha256'],$second['source_sha256']);
        self::assertFalse($second['predictive_admitted']);
        self::assertSame(2,$archive->incomeHistory($u->id,'2330@XTAI')['total_observations']);
        Http::assertSentCount(2);
        $this->travel(7)->days();
        $status=402;
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$source)['status']);
        self::assertSame('BLOCKED_COST',$q->status($u->id,$source)['provider_status']);
        $q->configure($u->id,$source,false);
        $q->configure($u->id,$source,true,$rights);
        self::assertSame('BLOCKED_COST',$q->tick($u->id,$source)['status']);
        self::assertSame($second['source_sha256'],$archive->read($u->id,$source,'ALL')['source_sha256']);
        Http::assertSentCount(3);
    }
}
