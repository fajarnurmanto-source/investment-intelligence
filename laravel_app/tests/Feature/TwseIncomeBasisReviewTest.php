<?php
namespace Tests\Feature;

use App\Services\TwseIncomeBasisReview;
use Tests\TestCase;

final class TwseIncomeBasisReviewTest extends TestCase
{
    public function test_exact_review_is_current_only_and_does_not_generalize():void
    {
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-06 00:00:00','UTC'));
        $registry=json_decode(file_get_contents(resource_path('data/twse-reviewed-income-basis.json')),true,16,JSON_THROW_ON_ERROR);
        $r=$registry['reviews'][0];
        $e=['status'=>'SOURCE_REPORTED_PERIOD_RESEARCH_ONLY','identity'=>$r['identity'],'source_sha256'=>$r['source_sha256'],'current_profile_sha256'=>$r['current_profile_sha256'],'as_of'=>null,
            'row'=>array_intersect_key($r,array_flip(['report_date','fiscal_year_reported','quarter_reported','values']))];
        $s=app(TwseIncomeBasisReview::class);
        $v=$s->inspect($e);
        self::assertSame('SCOPED_ISSUER_REPORT_CROSSCHECK_RESEARCH_ONLY',$v['status']);
        self::assertSame('TWD',$v['review']['currency']);
        self::assertSame(1000,$v['review']['monetary_scale']);
        self::assertSame(1,$v['review']['eps_scale']);
        self::assertSame('YEAR_TO_DATE',$v['review']['period_basis']);
        self::assertSame('2026-01-01',$v['review']['period_start']);
        self::assertSame('2026-09-30',$v['review']['period_end']);
        foreach(['document_locally_archived','period_basis_generalized','ttm_verified','original_filing_vintage_verified','historical_identity_verified','model_training_admitted','predictive_admitted','trading_authorized'] as $key)self::assertFalse($v[$key]);
        self::assertSame(0,$v['requests']);
        foreach(['identity','source_sha256','current_profile_sha256'] as $key){
            $changed=$e;$changed[$key]='other';self::assertSame('HOLD_NO_EXACT_VERSION_REVIEW',$s->inspect($changed)['status']);
        }
        $changed=$e;$changed['row']['values']['revenue_reported']='3898726975.00';
        self::assertSame('HOLD_REVIEW_VALUE_MISMATCH',$s->inspect($changed)['status']);
        $changed=$e;$changed['row']['quarter_reported']=2;
        self::assertSame('HOLD_REVIEW_VALUE_MISMATCH',$s->inspect($changed)['status']);
        $changed=$e;$changed['as_of']='2026-12-06';
        self::assertSame('HOLD_REVIEW_NOT_PIT_ADMITTED',$s->inspect($changed)['status']);
        $changed=$e;$changed['status']='MISSING';
        self::assertSame('HOLD_SOURCE_EVIDENCE',$s->inspect($changed)['status']);
        $this->travelTo(\Carbon\CarbonImmutable::parse('2026-12-04 00:00:00','UTC'));
        self::assertSame('HOLD_REVIEW_DATE',$s->inspect($e)['status']);
    }
}
