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

    public function test_capital_reduction_and_dividend_are_separate_cash_classes():void{
        $rows=[['date'=>'2007-09-19','close'=>20],['date'=>'2007-10-09','close'=>24],['date'=>'2008-08-08','close'=>25]];
        $actions=[['date'=>'2007-10-09','type'=>'CAPITAL_REDUCTION','new_per_old'=>.7,'cash_per_old'=>3,'currency'=>'TWD'],
            ['date'=>'2008-08-08','type'=>'COMBINED','new_per_old'=>1.1,'cash_per_old'=>1,'currency'=>'TWD']];
        $cost=['buy_bps'=>10,'sell_bps'=>30,'dividend_tax_pct'=>20];
        $r=HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$cost);
        self::assertSame('CONDITIONAL_GROSS_HOLDING_CAPITAL_TAX_UNKNOWN',$r['status']);
        self::assertEqualsWithDelta(.77,$r['share_units_at_exit'],1e-12);
        self::assertEqualsWithDelta(3,$r['gross_return_of_capital_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(.7,$r['gross_dividend_entitlement_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(.56,$r['net_dividend_entitlement_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(100*((.77*25+3.7)/20-1),$r['gross_holding_return_pct'],1e-10);
        self::assertEqualsWithDelta(100*((.77*25*.997+3.7)/20.02-1),$r['cost_adjusted_before_cash_tax_return_pct'],1e-10);
        self::assertNull($r['net_holding_return_pct']);self::assertNull($r['net_return_of_capital_per_initial_share']);
        self::assertTrue($r['capital_return_tax_assumption_missing']);
        $v=HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$cost+['capital_return_tax_pct'=>5]);
        self::assertSame('OWNER_ATTESTED_CONDITIONAL_NET_HOLDING',$v['status']);
        self::assertEqualsWithDelta(2.85,$v['net_return_of_capital_per_initial_share'],1e-12);
        self::assertEqualsWithDelta(100*((.77*25*.997+2.85+.56)/20.02-1),$v['net_holding_return_pct'],1e-10);
        self::assertFalse($v['total_return_verified']);self::assertFalse($v['trading_authorized']);
        $actions[0]['new_per_old']=1.1;
        self::assertSame('HOLD_ACTION_TERMS',HistoricalCorporateActionMath::netHolding($rows,$actions,'unadjusted_close','TWD',true,$cost)['status']);
        $this->expectException(\InvalidArgumentException::class);
        HistoricalCorporateActionMath::costs($cost+['capital_return_tax_pct'=>101]);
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

    public function test_umc_payment_year_dividend_and_capital_reduction_remain_distinct():void{
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-09 12:00:00','UTC'));
        $s=app(TaiwanIssuerDividendEvidence::class);
        $r=$s->inspect('2303@XTAI','1999-01-01','2009-12-31',[]);
        self::assertCount(10,$r['events']);self::assertSame('1999-06-22',$r['events'][0]['ex_date']);
        self::assertEqualsWithDelta(1.15,$r['events'][0]['new_per_old'],1e-12);
        self::assertSame('2008-08-08',$r['events'][9]['ex_date']);
        self::assertEqualsWithDelta(1.045,$r['events'][9]['new_per_old'],1e-12);
        self::assertEqualsWithDelta(.75,$r['events'][9]['cash_per_old'],1e-12);
        self::assertSame([2009],$r['reported_no_distribution_years']);
        self::assertSame('PAYMENT_YEAR_NOT_FISCAL_EARNINGS_YEAR',$r['distribution_year_basis']);
        self::assertSame('2007-08-07',$r['other_action_leads'][0]['reported_effective_date']);
        self::assertNull($r['other_action_leads'][0]['new_per_old']);self::assertNull($r['other_action_leads'][0]['cash_per_old']);
        self::assertFalse($r['other_action_coverage_verified']);self::assertFalse($r['full_action_coverage_verified']);
        $year=$s->inspect('2303@XTAI','2009-01-01','2009-12-31',[]);
        self::assertSame([2009],$year['reported_no_distribution_years']);self::assertSame([],$year['events']);
        self::assertSame([],$year['other_action_leads']);self::assertFalse($year['price_basis_verified']);
        self::assertFalse($year['predictive_admitted']);
        $this->travelBack();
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
