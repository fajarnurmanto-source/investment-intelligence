<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,MonthlySourceRejectionEvidence,TwseMonthlyHistorySource};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class MonthlySourceRejectionEvidenceTest extends TestCase
{
    use RefreshDatabase;
    private function owner():int{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([
            ['Date'=>'20261208','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'110','LowestPrice'=>'95','ClosingPrice'=>'105','TradeVolume'=>'1000']
        ],JSON_THROW_ON_ERROR));
        return $u->id;
    }
    private function twse(string $day):string{
        return json_encode(['stat'=>'OK','title'=>'99年07月 2330 Fixture',
            'fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],
            'data'=>[[$day,'1000','100000','100','105','95','100','0','1']]],JSON_THROW_ON_ERROR);
    }
    public function test_failed_normalization_is_quarantined_reparsed_and_not_promoted():void{
        $owner=$this->owner();$raw=$this->twse('99/7/05');
        Http::preventStrayRequests();Http::fake([TwseMonthlyHistorySource::URL.'*'=>Http::response($raw,200)]);
        $a=app(TwseMonthlyHistorySource::class)->run($owner,'2330','2010-07');
        self::assertSame('RETRY',$a['status']);self::assertSame('II_TWSE_MONTH_ROW',$a['reason']);
        $s=app(MonthlySourceRejectionEvidence::class);
        $r=$s->inspect($owner,'TWSE','2330','2010-07');
        self::assertSame('LOCAL_REJECTION_DIAGNOSTICS',$r['status']);self::assertCount(1,$r['receipts']);
        self::assertSame(hash('sha256',$raw),$r['receipts'][0]['source_sha256']);
        self::assertTrue($r['receipts'][0]['raw_retained']);self::assertSame('STILL_REJECTED',$r['receipts'][0]['reparse_status']);
        self::assertFalse($r['price_archive_promoted']);self::assertSame(0,$r['requests']);
        self::assertSame('ALREADY_RECORDED',$s->record($owner,'TWSE','2330','2010-07',$raw,'II_TWSE_MONTH_ROW')['status']);
        $this->assertDatabaseCount('ii_monthly_source_rejections',1);
        self::assertSame('WAIT',app(TwseMonthlyHistorySource::class)->run($owner,'2330','2010-07')['status']);
        $this->assertDatabaseCount('ii_twse_history',0);
        $s->record($owner,'TWSE','2330','2010-07',$this->twse(' 99/07/05'),'II_TWSE_MONTH_ROW');
        $r=$s->inspect($owner,'TWSE','2330','2010-07');
        self::assertSame('NORMALIZATION_NOW_SUCCEEDS_NOT_PROMOTED',$r['receipts'][1]['reparse_status']);
        self::assertSame(1,$r['receipts'][1]['normalized_observations']);
        $this->assertDatabaseCount('ii_twse_history',0);
        $this->artisan('ii:historical-data monthly-rejections --user='.$owner.' --source=TWSE --identity=2330 --month=2010-07')->assertExitCode(0);
        DB::table(MonthlySourceRejectionEvidence::TABLE)->where('id',$r['receipts'][1]['id'])->update(['raw_base64'=>base64_encode('tampered')]);
        self::assertSame('HOLD_INTEGRITY',$s->inspect($owner,'TWSE','2330','2010-07')['receipts'][1]['reparse_status']);
        Http::assertSentCount(1);$this->travelBack();
    }
    public function test_finmind_invalid_json_digest_only_and_denial_not_retained():void{
        $owner=$this->owner();$s=app(MonthlySourceRejectionEvidence::class);
        Http::preventStrayRequests();Http::fake([
            FinMindHistoryFallback::monthlyUrl('2330','2010-07')=>Http::response('<html>invalid response</html>',200),
            FinMindHistoryFallback::monthlyUrl('2330','2010-08')=>Http::response(['status'=>403],403),
        ]);
        self::assertSame('RETRY',app(FinMindHistoryFallback::class)->run($owner,'2330','2010-07')['status']);
        $r=$s->inspect($owner,'FINMIND','2330','2010-07');
        self::assertFalse($r['receipts'][0]['raw_retained']);self::assertSame('DIGEST_ONLY',$r['receipts'][0]['reparse_status']);
        self::assertNull(DB::table(MonthlySourceRejectionEvidence::TABLE)->value('raw_base64'));
        $this->travel(1)->days();
        self::assertSame('ACCESS_DENIED',app(FinMindHistoryFallback::class)->run($owner,'2330','2010-08')['status']);
        $this->assertDatabaseCount(MonthlySourceRejectionEvidence::TABLE,1);
        self::assertSame('NO_LOCAL_REJECTIONS',$s->inspect($owner,'FINMIND','2330','2010-08')['status']);
        Http::assertSentCount(2);
        Http::assertSent(fn($request)=>$request->url()===FinMindHistoryFallback::monthlyUrl('2330','2010-08'));
        $this->travelBack();
    }
}
