<?php

namespace Tests\Feature;

use App\Services\GlobalPinnedHistoricalReview;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalPinnedHistoricalReviewTest extends TestCase
{
    public function test_unpinned_bytes_are_rejected_without_network(): void
    {
        Http::fake();
        try {
            app(GlobalPinnedHistoricalReview::class)->review(str_repeat('x',60220),true);
            $this->fail('Expected pinned integrity rejection');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('II_GLOBAL_PINNED_SPECIMEN_REJECTED',$e->getMessage());
        }
        Http::assertNothingSent();
    }

    public function test_schema_and_coverage_fail_closed(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_CSV_COVERAGE_INVALID');
        GlobalPinnedHistoricalReview::normalize("Date,AAPL.Open,AAPL.High,AAPL.Low,AAPL.Close,AAPL.Volume,AAPL.Adjusted,dn,mavg,up,direction\n2015-02-17,10,12,9,11,100,8,0,0,0,Increasing\n");
    }

    public function test_invalid_high_is_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_CSV_OHLCV_INVALID');
        GlobalPinnedHistoricalReview::normalize("Date,AAPL.Open,AAPL.High,AAPL.Low,AAPL.Close,AAPL.Volume,AAPL.Adjusted,dn,mavg,up,direction\n2015-02-17,10,9,8,11,100,8,0,0,0,Increasing\n");
    }
}
