<?php
namespace Tests\Feature;

use App\Services\InvestorReviewedFinancials;
use App\Services\TwseIncomeEvidence;
use App\Services\TwseBalanceEvidence;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InvestorReviewedFinancialsTest extends TestCase
{
    public function test_exact_reviewed_basis_ratios_and_fail_closed_versions():void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-06 00:00:00','UTC'));
        Http::preventStrayRequests();Http::fake();
        $ir=json_decode(file_get_contents(resource_path('data/twse-reviewed-income-basis.json')),true,16,JSON_THROW_ON_ERROR)['reviews'][0];
        $br=json_decode(file_get_contents(resource_path('data/twse-reviewed-balance-basis.json')),true,16,JSON_THROW_ON_ERROR)['reviews'][0];
        // Registry-derived fixture, not a claim of local acquisition in this test.
        $evidence=static function(array $review,array $values,string $status,string $rights):array{
            return array_intersect_key($review,array_flip(['identity','source_sha256','current_profile_sha256']))+[
                'status'=>$status,'rights_reference'=>$rights,'as_of'=>null,'row'=>array_intersect_key($review,array_flip(['report_date','fiscal_year_reported','quarter_reported']))+['values'=>$values],
            ];
        };
        $income=$evidence($ir,$ir['values'],'SOURCE_REPORTED_PERIOD_RESEARCH_ONLY',TwseIncomeEvidence::RIGHTS);
        $balance=$evidence($br,$br['verified_values']+$br['unverified_values'],'SOURCE_REPORTED_BALANCE_RESEARCH_ONLY',TwseBalanceEvidence::RIGHTS);
        $s=app(InvestorReviewedFinancials::class);
        $r=$s->inspect($income,$balance);
        self::assertSame('REVIEWED_DESCRIPTIVE_RATIOS_ONLY',$r['status']);
        self::assertSame('2026-01-01',$r['period_start']);
        self::assertSame('2026-09-30',$r['period_end']);
        self::assertEqualsWithDelta(100*2603984766/3898726974,$r['ratios']['gross_margin_pct'],1e-9);
        self::assertEqualsWithDelta(100*2302013957/3898726974,$r['ratios']['operating_margin_pct'],1e-9);
        self::assertEqualsWithDelta(100*2042923054/3898726974,$r['ratios']['net_margin_pct'],1e-9);
        self::assertEqualsWithDelta(5084925495/1967745043,$r['ratios']['current_ratio'],1e-9);
        self::assertEqualsWithDelta(100*3009660084/10052887514,$r['ratios']['liabilities_to_assets_pct'],1e-9);
        foreach(['valuation_admitted','ttm_verified','predictive_admitted','model_training_admitted','trading_authorized'] as $flag)self::assertFalse($r[$flag]);
        $invalid=[];
        $changed=$income;$changed['source_sha256']=str_repeat('0',64);$invalid[]=[$changed,$balance];
        $changed=$income;$changed['row']['values']['revenue_reported']='0.00';$invalid[]=[$changed,$balance];
        $changed=$balance;$changed['current_profile_sha256']=str_repeat('0',64);$invalid[]=[$income,$changed];
        $changed=$balance;$changed['rights_reference']='Different rights';$invalid[]=[$income,$changed];
        $changed=$income;$changed['as_of']='2026-12-06';$invalid[]=[$changed,$balance];
        $invalid[]=[$income,[]];
        foreach($invalid as [$i,$b]){
            $hold=$s->inspect($i,$b);
            self::assertSame('HOLD_EXACT_FINANCIAL_BASIS',$hold['status']);
            self::assertSame([],$hold['ratios']);
        }
        Http::assertNothingSent();
    }
}
