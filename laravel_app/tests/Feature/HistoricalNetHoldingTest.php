<?php
namespace Tests\Feature;

use App\Services\HistoricalCorporateActionMath;
use App\Services\TaiwanIssuerDividendEvidence;
use Tests\TestCase;

final class HistoricalNetHoldingTest extends TestCase
{
    public function test_split_then_dividend_without_reinvestment_and_with_costs():void{
        $rows=[['date'=>'2009-07-14','close'=>100],['date'=>'2009-07-15','close'=>49],['date'=>'2009-07-16','close'=>48]];
        $actions=[['date'=>'2009-07-15','type'=>'SPLIT','new_per_old'=>2,'cash_per_old'=>0],
            ['date'=>'2009-07-16','type'=>'CASH_DIVIDEND','new_per_old'=>1,'cash_per_old'=>2,'currency'=>'TWD']];
        $costs=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>20];
        $r=HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$costs);
        self::assertSame('OWNER_ATTESTED_CONDITIONAL_NET_HOLDING',$r['status']);
        self::assertSame(2.0,$r['share_units_at_exit']);self::assertSame(4.0,$r['gross_cash_entitlement_per_initial_share']);
        self::assertEqualsWithDelta(3.2,$r['net_cash_entitlement_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(100*(96*.997+3.2-100.1)/100.1,$r['net_holding_return_pct'],1e-12);
        self::assertEqualsWithDelta($r['capital_component_net_pct']+$r['cash_component_net_pct'],$r['net_holding_return_pct'],1e-12);
        self::assertFalse($r['total_return_verified']);self::assertFalse($r['payment_verified']);
        foreach(['split_and_dividend_adjusted','SOURCE_REPORTED_UNVERIFIED'] as $basis)
            self::assertNull(HistoricalCorporateActionMath::netHolding($rows,$actions,$basis,'TWD',true,$costs)['net_holding_return_pct']);
        self::assertNull(HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',false,$costs)['net_holding_return_pct']);
        $actions[1]['currency']='USD';
        self::assertSame('HOLD_CASH_CURRENCY',HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$costs)['status']);
        $actions[1]['type']='RIGHTS';
        self::assertSame('HOLD_UNSUPPORTED_ACTION',HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$costs)['status']);
    }

    public function test_combined_event_cash_per_old_share_and_entry_exclusion():void{
        $rows=[['date'=>'2009-07-14','close'=>100],['date'=>'2009-07-15','close'=>80]];
        $actions=[['date'=>'2009-07-14','type'=>'CASH_DIVIDEND','new_per_old'=>1,'cash_per_old'=>20,'currency'=>'TWD'],
            ['date'=>'2009-07-15','type'=>'COMBINED','new_per_old'=>1.2,'cash_per_old'=>4,'currency'=>'TWD']];
        $r=HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,['buy_bps'=>0,'sell_bps'=>0,'dividend_tax_pct'=>0]);
        self::assertSame(4.0,$r['gross_cash_entitlement_per_initial_share']);
        self::assertEqualsWithDelta(1.2,$r['share_units_at_exit'],1e-12);
        self::assertEqualsWithDelta(0,$r['net_holding_return_pct'],1e-12);
    }

    public function test_known_event_window_overlap_retains_unknown_coverage_and_maturity():void{
        $s=app(TaiwanIssuerDividendEvidence::class);
        $windows=[
            ['feature_start'=>'2009-07-10','date'=>'2009-07-15','end'=>'2009-07-21','y'=>1.0],
            ['feature_start'=>'2009-07-09','date'=>'2009-07-14','end'=>'2009-07-16','y'=>null],
            ['feature_start'=>'2009-07-16','date'=>'2009-07-21','end'=>'2009-07-23','y'=>0.0],
        ];
        $r=$s->windowDiagnostics($windows,['2009-07-15']);
        self::assertSame(3,$r['candidate_feature_windows']);self::assertSame(2,$r['known_action_affected_windows']);
        self::assertSame(1,$r['affected_feature_windows']);self::assertSame(1,$r['affected_outcome_windows']);
        self::assertSame(1,$r['affected_matured_windows']);self::assertSame(1,$r['affected_unresolved_windows']);
        self::assertSame(1,$r['other_windows']);self::assertFalse($r['action_coverage_verified']);
        self::assertFalse($r['predictive_admitted']);
    }

    public function test_reviewed_issuer_events_preserve_separate_share_and_cash_terms():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 00:00:00','UTC'));
        $s=app(TaiwanIssuerDividendEvidence::class);
        $r=$s->inspect('2330@XTAI','1999-01-01','2009-12-31',[]);
        self::assertCount(11,$r['events']);self::assertSame('1999-06-15',$r['events'][0]['ex_date']);
        self::assertEqualsWithDelta(1.23,$r['events'][0]['new_per_old'],1e-12);
        self::assertSame(0,$r['events'][0]['cash_per_old']);
        self::assertEqualsWithDelta(1.00499982072,$r['events'][10]['new_per_old'],1e-12);
        self::assertEqualsWithDelta(2.99989241,$r['events'][10]['cash_per_old'],1e-12);
        self::assertFalse($r['full_action_coverage_verified']);self::assertFalse($r['price_basis_verified']);
        self::assertSame('NO_REVIEWED_EVENT_IN_RANGE_NOT_ZERO_DISTRIBUTION',$s->inspect('2330@XTAI','2009-11-01','2009-11-30',[])['status']);
        $this->travelBack();
    }
}
