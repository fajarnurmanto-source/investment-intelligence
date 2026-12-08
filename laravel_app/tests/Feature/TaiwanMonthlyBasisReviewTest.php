<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{FinMindHistoryFallback,GlobalResearchWarehouse,TwseMonthlyHistorySource,TaiwanMonthlyBasisReview};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanMonthlyBasisReviewTest extends TestCase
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
    private function archives(int $owner):void{
        Http::preventStrayRequests();
        Http::fake([
            TwseMonthlyHistorySource::URL.'*'=>Http::response(['stat'=>'OK','title'=>'99年07月 2330 Fixture',
                'fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],
                'data'=>[[' 99/07/05','1000','100000','100','105','95','100','0','1'],
                    [' 99/07/06','2000','194000','97','100','95','97','0','1']]],200),
            FinMindHistoryFallback::URL.'*'=>Http::response(['status'=>200,'data'=>[
                ['date'=>'2010-07-05','stock_id'=>'2330','open'=>100,'max'=>105,'min'=>95,'close'=>100,'Trading_Volume'=>1000],
                ['date'=>'2010-07-06','stock_id'=>'2330','open'=>97,'max'=>100,'min'=>95,'close'=>97,'Trading_Volume'=>2000],
            ]],200),
        ]);
        self::assertSame('STORED',app(TwseMonthlyHistorySource::class)->run($owner,'2330','2010-07')['status']);
        self::assertSame('STORED',app(FinMindHistoryFallback::class)->run($owner,'2330','2010-07')['status']);
    }
    public function test_legacy_roc_padding_is_narrow_and_duplicate_dates_remain_rejected():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $s=app(TwseMonthlyHistorySource::class);
        $j=['stat'=>'OK','title'=>'99年07月 2330 Fixture',
            'fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],
            'data'=>[[' 99/07/05','1000','100000','100','105','95','100','0','1']]];
        $raw=json_encode($j,JSON_THROW_ON_ERROR);
        $a=$s->normalize($raw,'2330','2010-07');
        self::assertSame('2010-07-05',$a['rows'][0]['date']);
        self::assertSame(hash('sha256',$raw),$a['sha256']);
        foreach(['99/07/05','099/07/05'] as $valid){
            $v=$j;$v['data'][0][0]=$valid;
            self::assertSame($a['rows'],$s->normalize(json_encode($v,JSON_THROW_ON_ERROR),'2330','2010-07')['rows']);
        }
        foreach(['  99/07/05',' 099/07/05',"99/07/05\n",'99/7/05','<b>99/07/05</b>','99/07/32','99/08/05'] as $invalid){
            $v=$j;$v['data'][0][0]=$invalid;
            try{$s->normalize(json_encode($v,JSON_THROW_ON_ERROR),'2330','2010-07');self::fail('invalid date accepted');}
            catch(\RuntimeException $e){self::assertContains($e->getMessage(),['II_TWSE_MONTH_ROW','II_TWSE_MONTH_DATE']);}
        }
        $j['data'][]=$j['data'][0];$j['data'][1][0]='99/07/05';
        try{$s->normalize(json_encode($j,JSON_THROW_ON_ERROR),'2330','2010-07');self::fail('duplicate date accepted');}
        catch(\RuntimeException $e){self::assertSame('II_TWSE_MONTH_DATE',$e->getMessage());}
        $this->travelBack();
    }
    public function test_local_review_and_conditional_event_are_not_basis_certification():void{
        $owner=$this->owner();$s=app(TaiwanMonthlyBasisReview::class);
        self::assertSame('MISSING_LOCAL_SOURCE',$s->inspect($owner,'2330@XTAI','2010-07')['status']);
        $this->archives($owner);
        $r=$s->inspect($owner,'2330@XTAI','2010-07');
        self::assertSame('OBSERVED_OHLCV_AGREE_NOT_BASIS_CERTIFIED',$r['status']);
        self::assertSame(2,$r['comparison']['shared_dates']);
        self::assertSame(0,$r['comparison']['ohlc_difference_dates']);
        self::assertSame(0,$r['comparison']['field_difference_counts']['volume']);
        self::assertSame('CONDITIONAL_REPORTED_CASH_EVENT_ARITHMETIC',$r['event_scenario']['status']);
        self::assertEqualsWithDelta(-3,$r['event_scenario']['price_only_change_pct'],1e-12);
        self::assertEqualsWithDelta(-0.00026758,$r['event_scenario']['conditional_cash_inclusive_change_pct'],1e-10);
        self::assertFalse($r['price_basis_verified']);self::assertFalse($r['total_return_verified']);
        self::assertFalse($r['independent_corroboration_verified']);self::assertFalse($r['predictive_admitted']);
        self::assertSame($r,$s->inspect($owner,'2330@XTAI','2010-07'));
        $this->artisan('ii:historical-data taiwan-basis-review --user='.$owner.' --identity=2330@XTAI --month=2010-07')->assertExitCode(0);
        Http::assertSentCount(2);$this->travelBack();
    }
    public function test_volume_price_date_and_integrity_differences_remain_separate():void{
        $owner=$this->owner();$this->archives($owner);$s=app(TaiwanMonthlyBasisReview::class);
        $q=DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2330','month'=>'2010-07']);
        $raw=json_decode(base64_decode($q->first()->raw_base64),true);
        $save=function(array $j)use($q){
            $bytes=json_encode($j,JSON_THROW_ON_ERROR);
            $q->update(['raw_base64'=>base64_encode($bytes),'source_sha256'=>hash('sha256',$bytes),'observations'=>count($j['data'])]);
        };
        $raw['data'][1]['Trading_Volume']=1999;$save($raw);
        $r=$s->inspect($owner,'2330@XTAI','2010-07');
        self::assertSame('OBSERVED_OHLC_AGREE_VOLUME_DIFFERS',$r['status']);
        self::assertSame(1,$r['comparison']['field_difference_counts']['volume']);
        self::assertSame(0,$r['comparison']['ohlc_difference_dates']);
        $raw['data'][1]['close']=98;$save($raw);
        $r=$s->inspect($owner,'2330@XTAI','2010-07');
        self::assertSame('HOLD_REPORTED_OHLC_DIFFERENCE',$r['status']);
        self::assertSame(1,$r['comparison']['ohlc_difference_dates']);
        self::assertNull($r['event_scenario']['conditional_cash_inclusive_change_pct']);
        array_pop($raw['data']);$save($raw);
        self::assertSame('HOLD_DATE_SET_DIFFERENCE',$s->inspect($owner,'2330@XTAI','2010-07')['status']);
        $q->update(['source_sha256'=>str_repeat('0',64)]);
        self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner,'2330@XTAI','2010-07')['status']);
        Http::assertSentCount(2);$this->travelBack();
    }
}
