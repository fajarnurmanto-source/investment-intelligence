<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{ExtendedMarketHistory,FinMindHistoryFallback,FinMindTradingCalendar,FinMindDatedRecovery,ZeroCostAcquisitionPolicy};
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class FinMindTradingCalendarTest extends TestCase
{
    use RefreshDatabase;
    public function test_bounded_calendar_archive_and_suspension_comparison():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);$owner=$u->id;
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$owner,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        app()->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $s=app(FinMindTradingCalendar::class);$h=app(ExtendedMarketHistory::class);
        $source=FinMindTradingCalendar::SOURCE;$id=FinMindTradingCalendar::ID;$url=FinMindTradingCalendar::spec($id)['url'];
        $from='2007-09-19';$to='2007-10-09';
        $dates=['1999-01-05',$from,'2007-09-20','2007-10-08',$to,'2009-12-31'];
        $raw=json_encode(['status'=>200,'data'=>array_map(fn($d)=>['date'=>$d],array_reverse($dates))],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([$url=>Http::response($raw,200)]);
        self::assertSame('MISSING_LOCAL_CALENDAR',$s->inspect($owner,'2303@XTAI',$from,$to)['status']);
        $a=$h->acquire($owner,$source,$id);
        self::assertSame('STORED',$a['status']);self::assertSame(1,$a['requests']);self::assertSame(6,$a['observations']);
        self::assertSame('COOLDOWN',FinMindDatedRecovery::providerStop());
        self::assertSame(0,$h->acquire($owner,$source,$id)['requests']);
        self::assertNull($h->read($owner,$source,$id,'2026-12-09'));
        $r=$s->inspect($owner,'2303@XTAI',$from,$to);
        self::assertSame('CALENDAR_ONLY_MISSING_LOCAL_PRICES',$r['status']);
        self::assertSame(['2007-09-20','2007-10-08'],$r['comparison']['reported_market_dates_during_announced_security_suspension']);
        self::assertSame([$from,$to],$r['comparison']['reported_market_dates_without_positive_price']);
        foreach(['2007-09'=>$from,'2007-10'=>$to] as $month=>$day){
            $bytes=json_encode(['status'=>200,'data'=>[['date'=>$day,'stock_id'=>'2303','open'=>20,'max'=>20,'min'=>20,'close'=>20,'Trading_Volume'=>1000]]],JSON_THROW_ON_ERROR);
            DB::table('ii_finmind_history_receipts')->insert(['user_id'=>$owner,'code'=>'2303','month'=>$month,'status'=>'STORED',
                'source_url'=>FinMindHistoryFallback::monthlyUrl('2303',$month),'rights_reference'=>FinMindHistoryFallback::RIGHTS,
                'raw_base64'=>base64_encode($bytes),'source_sha256'=>hash('sha256',$bytes),'observations'=>1,'updated_at'=>now('UTC')]);
        }
        $r=$s->inspect($owner,'2303@XTAI',$from,$to);
        self::assertSame('OBSERVED_DATE_AGREEMENT_NOT_CALENDAR_CERTIFIED',$r['status']);
        self::assertSame([],$r['comparison']['reported_market_dates_without_positive_price']);
        self::assertFalse($r['calendar_complete_verified']);self::assertFalse($r['total_return_verified']);
        self::assertSame($r,$s->inspect($owner,'2303@XTAI',$from,$to));
        $this->artisan('ii:historical-data taiwan-calendar-review --user='.$owner.' --identity=2303@XTAI --from='.$from.' --to='.$to)->assertExitCode(0);
        foreach([$url.'&token=x',str_replace('2009-12-31','2010-01-01',$url)] as $bad){
            try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$bad));self::fail('expanded calendar URL');}
            catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
        }
        DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$id])->update(['source_url'=>$url.'&bad=1']);
        self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner,'2303@XTAI',$from,$to)['status']);
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_research_windows_detect_short_gaps_and_weekend_sessions_without_admission():void{
        $days=['2007-09-26','2007-09-27','2007-09-28','2007-09-29','2007-10-01','2007-10-02'];
        $ref=['status'=>'SOURCE_REPORTED_CALENDAR','source_sha256'=>str_repeat('a',64),
            'first_date'=>$days[0],'last_date'=>$days[5],'rows'=>array_map(fn($d)=>['date'=>$d],$days)];
        $prices=array_map(fn($d)=>['date'=>$d,'volume'=>100,'close'=>20],$days);
        $w=[['feature_start'=>$days[0],'end'=>$days[5],'y'=>1.0]];
        $r=FinMindTradingCalendar::researchWindows($ref,$prices,[],$w);
        self::assertSame(1,$r['calendar_and_known_action_screened_matured_windows']);
        self::assertFalse($r['predictive_admitted']);
        $r=FinMindTradingCalendar::researchWindows($ref,$prices,[$days[3]],$w);
        self::assertSame(1,$r['known_action_windows']);self::assertSame(0,$r['calendar_and_known_action_screened_matured_windows']);
        unset($prices[3]);$prices=array_values($prices);
        $r=FinMindTradingCalendar::researchWindows($ref,$prices,[],$w);
        self::assertSame(1,$r['missing_reported_session_windows']);self::assertSame(0,$r['date_matched_windows']);
        $prices[2]['volume']=0;$prices[2]['date']='2007-09-30';
        $r=FinMindTradingCalendar::researchWindows($ref,$prices,[],$w);
        self::assertSame(1,$r['unexpected_price_date_windows']);self::assertSame(1,$r['nonpositive_volume_windows']);
        $w[0]['feature_start']='2007-09-25';
        self::assertSame(1,FinMindTradingCalendar::researchWindows($ref,$prices,[],$w)['outside_observed_calendar_span']);
    }
    public function test_calendar_rows_and_comparison_never_infer_closures():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $days=['2007-09-19','2007-09-20','2007-10-09'];$calendar=array_map(fn($d)=>['date'=>$d],$days);
        $p=[['date'=>'2007-09-19','volume'=>1],['date'=>'2007-09-20','volume'=>1],
            ['date'=>'2007-09-21','volume'=>1],['date'=>'2007-10-09','volume'=>0]];
        $c=FinMindTradingCalendar::compare('2303@XTAI','2007-09-19','2007-10-09',$calendar,$p,
            [['date'=>'2007-09-19'],['date'=>'2007-09-21'],['date'=>'2007-10-09']]);
        self::assertSame(['2007-09-20','2007-09-21'],$c['positive_prices_during_announced_suspension']);
        self::assertSame(['2007-09-21'],$c['positive_price_dates_not_in_reported_calendar']);
        self::assertSame(['2007-10-09'],$c['zero_volume_price_dates']);
        self::assertSame(['2007-09-21'],$c['fixture_only_dates']);
        self::assertSame(['2007-09-20'],$c['provider_only_dates']);
        self::assertFalse($c['calendar_complete_verified']);
        foreach([[['date'=>'2007-09-19'],['date'=>'2007-09-19']],[['date'=>'2010-01-01']],[['date'=>'2007-02-30']]] as $rows){
            try{FinMindTradingCalendar::normalize(FinMindTradingCalendar::ID,json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR));self::fail('invalid date list');}
            catch(\RuntimeException $e){self::assertSame('II_FINMIND_CALENDAR_DATE',$e->getMessage());}
        }
        $this->travelBack();
    }
}
