<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\{FinMindHistoryFallback,TaiwanHistoricalEntitlementHolding};
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\{DB,Http};
use Tests\TestCase;

final class TaiwanHistoricalEntitlementHoldingTest extends TestCase
{
    use RefreshDatabase;
    private function owner():int{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        return $u->id;
    }
    private function store(int $owner,string $code,string $month,array $days):void{
        $rows=[];
        foreach($days as $day=>$close)$rows[]=['date'=>$month.'-'.sprintf('%02d',$day),'stock_id'=>$code,
            'open'=>$close,'max'=>$close,'min'=>$close,'close'=>$close,'Trading_Volume'=>1000];
        $raw=json_encode(['status'=>200,'data'=>$rows],JSON_THROW_ON_ERROR);
        DB::table('ii_finmind_history_receipts')->updateOrInsert(['user_id'=>$owner,'code'=>$code,'month'=>$month],
            ['status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>hash('sha256',$raw),
            'source_url'=>FinMindHistoryFallback::monthlyUrl($code,$month),'rights_reference'=>FinMindHistoryFallback::RIGHTS,
            'observations'=>count($rows),'updated_at'=>now('UTC')->subDay()]);
    }
    public function test_multi_event_holding_compounds_units_without_reinvesting_cash_and_holds_gaps():void{
        $owner=$this->owner();$s=app(TaiwanHistoricalEntitlementHolding::class);
        $costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>20];
        $from='2008-07-15';$to='2009-07-15';$id='2330@XTAI';
        $this->store($owner,'2330','2008-07',[15=>100,16=>96]);
        $this->store($owner,'2330','2009-07',[14=>81,15=>80]);
        $r=$s->inspect($owner,$id,$from,$to,$costs);
        self::assertSame('HOLD_MONTHLY_RECEIPT_GAPS',$r['status']);
        self::assertCount(11,$r['missing_receipt_months']);self::assertNull($r['result']);
        for($d=new \DateTimeImmutable('2008-08-01');$d->format('Y-m')<'2009-07';$d=$d->modify('+1 month'))
            $this->store($owner,'2330',$d->format('Y-m'),[2=>90]);
        $this->store($owner,'2330','2008-07',[15=>100]);
        $r=$s->inspect($owner,$id,$from,$to,$costs);
        self::assertSame('HOLD_KNOWN_EVENT_OBSERVATIONS',$r['status']);
        self::assertSame(['2008-07-16'],$r['missing_event_dates']);
        $this->store($owner,'2330','2008-07',[15=>100,16=>96]);
        $r=$s->inspect($owner,$id,$from,$to,$costs);
        self::assertSame('CONDITIONAL_KNOWN_DISTRIBUTIONS_HOLDING_CALCULATED',$r['status']);
        self::assertSame(2,$r['result']['known_event_count']);
        $q1=1.00504178823;$q2=1.00499982072;$cash=3.0250729+$q1*2.99989241;
        self::assertEqualsWithDelta($q1*$q2,$r['result']['share_units_at_exit'],1e-12);
        self::assertEqualsWithDelta($cash,$r['result']['gross_cash_entitlement_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(100*(80*$q1*$q2*.997+$cash*.8-100.1)/100.1,$r['result']['hypothetical_net_entitlement_return_pct'],1e-10);
        self::assertFalse($r['price_basis_verified']);self::assertFalse($r['total_return_verified']);self::assertFalse($r['predictive_admitted']);
        self::assertSame($r,$s->inspect($owner,$id,$from,$to,$costs));
        $this->artisan('ii:historical-data taiwan-entitlement-holding --user='.$owner.' --identity='.$id.' --from='.$from.' --to='.$to.' --buy-bps=10 --sell-bps=30 --dividend-tax-pct=20')->assertExitCode(0);
        self::assertSame('HOLD_EXACT_ENTRY_EXIT_OBSERVATIONS',$s->inspect($owner,$id,'2008-07-14',$to,$costs)['status']);
        $entry=$s->inspect($owner,$id,'2008-07-16',$to,$costs);
        self::assertSame(['2008-07-16'],$entry['excluded_entry_date_events']);
        self::assertSame(1,$entry['result']['known_event_count']);
        Http::assertNothingSent();$this->travelBack();
    }
    public function test_reviewed_capital_reduction_is_gross_only_and_requires_exact_prices():void{
        $owner=$this->owner();$s=app(\App\Services\UmcReviewedCapitalReduction::class);
        $r=$s->inspect($owner);self::assertSame('HOLD_EXACT_CONVERSION_PRICE_PAIR',$r['status']);
        self::assertSame(13212826883,$r['facts']['reported_old_issued_shares']-$r['facts']['reported_cancelled_shares']);
        self::assertSame('2007-08-07',$r['facts']['reported_effective_date']);
        self::assertSame('2007-10-09',$r['facts']['announced_conversion_date']);
        $this->store($owner,'2303','2007-09',[19=>20,20=>20]);
        $this->store($owner,'2303','2007-10',[9=>24]);
        $r=$s->inspect($owner);self::assertSame('HOLD_ANNOUNCED_SUSPENSION_CONFLICT',$r['status']);
        self::assertSame(['2007-09-20'],$r['unexpected_positive_volume_dates']);self::assertNull($r['result']);
        $this->store($owner,'2303','2007-09',[19=>20]);
        $r=$s->inspect($owner);
        self::assertSame('CONDITIONAL_CAPITAL_REDUCTION_GROSS_MARK_CALCULATED',$r['status']);
        self::assertEqualsWithDelta(.69716643,$r['result']['conditional_new_units_per_old'],1e-12);
        self::assertEqualsWithDelta(3.0283357,$r['result']['derived_gross_return_of_capital_per_old'],1e-12);
        self::assertEqualsWithDelta(100*((24*.69716643+3.0283357)/20-1),$r['result']['hypothetical_gross_entitlement_return_pct'],1e-10);
        self::assertNull($r['result']['hypothetical_net_return_pct']);self::assertNull($r['result']['tax_assumption']);
        self::assertFalse($r['price_basis_verified']);self::assertFalse($r['total_return_verified']);
        self::assertFalse($r['trading_authorized']);self::assertSame($r,$s->inspect($owner));
        $this->artisan('ii:historical-data umc-capital-reduction --user='.$owner)->assertExitCode(0);
        DB::table('ii_finmind_history_receipts')->where(['user_id'=>$owner,'code'=>'2303','month'=>'2007-09'])->update(['source_sha256'=>str_repeat('0',64)]);
        self::assertSame('HOLD_SOURCE_INTEGRITY',$s->inspect($owner)['status']);
        Http::assertNothingSent();$this->travelBack();
    }
    public function test_known_other_action_and_absent_distribution_are_not_zero_return():void{
        $owner=$this->owner();$s=app(TaiwanHistoricalEntitlementHolding::class);$costs=['buy_bps'=>0,'sell_bps'=>0,'dividend_tax_pct'=>0];
        $this->store($owner,'2303','2007-08',[6=>20,7=>19,8=>18]);
        $r=$s->inspect($owner,'2303@XTAI','2007-08-06','2007-08-08',$costs);
        self::assertSame('HOLD_UNRESOLVED_OTHER_ACTION',$r['status']);self::assertNull($r['result']);
        // Holding begins after the legal effective date but crosses
        // the announced trading conversion: do not miss the action.
        $this->store($owner,'2303','2007-09',[19=>20]);
        $this->store($owner,'2303','2007-10',[9=>24,10=>25]);
        $r=$s->inspect($owner,'2303@XTAI','2007-09-19','2007-10-09',$costs);
        self::assertSame('CONDITIONAL_MIXED_ACTION_GROSS_HOLDING_CAPITAL_TAX_UNKNOWN',$r['status']);
        self::assertNull($r['result']['hypothetical_net_entitlement_return_pct']);
        self::assertNull($r['result']['conditional_entitlement_increment_pp']);
        self::assertEqualsWithDelta(100*((24*.69716643+3.0283357)/20-1),$r['result']['hypothetical_gross_entitlement_return_pct'],1e-10);
        self::assertSame('2007-10-09',$r['other_action_leads'][0]['reviewed_conversion_context']['announced_conversion_date']);
        self::assertTrue($r['result']['capital_return_tax_assumption_missing']);
        self::assertFalse($r['total_return_verified']);
        self::assertSame('HOLD_UNRESOLVED_OTHER_ACTION',$s->inspect($owner,'2303@XTAI','2007-09-19','2007-10-08',$costs)['status']);
        $this->store($owner,'2303','2009-10',[1=>20,2=>21]);
        $r=$s->inspect($owner,'2303@XTAI','2009-10-01','2009-10-02',$costs);
        self::assertSame('HOLD_NO_REVIEWED_EVENT_IN_HOLDING',$r['status']);self::assertNull($r['result']);
        Http::assertNothingSent();$this->travelBack();
    }
}
