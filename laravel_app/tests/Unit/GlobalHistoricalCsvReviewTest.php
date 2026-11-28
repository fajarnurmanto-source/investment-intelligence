<?php

namespace Tests\Unit;

use App\Services\GlobalHistoricalCsvReview;
use PHPUnit\Framework\TestCase;

final class GlobalHistoricalCsvReviewTest extends TestCase
{
    private const HEADER="datetime,open,high,low,close,volume\n";

    public function test_preserves_weekend_and_fractional_volume(): void
    {
        $r=GlobalHistoricalCsvReview::normalize(self::HEADER."2024-05-19T00:00:00+00:00,10,12,9,11,100.5\n");
        $this->assertSame(1,$r['weekend_rows']);
        $this->assertSame(1,$r['fractional_volume_rows']);
        $this->assertSame(100.5,$r['rows'][0]['volume']);
        $this->assertSame('2024-05-19',$r['rows'][0]['date']);
    }

    public function test_duplicate_dates_fail_closed(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_HISTORY_DATE_REJECTED');
        GlobalHistoricalCsvReview::normalize(self::HEADER.str_repeat("2024-05-19T00:00:00+00:00,10,12,9,11,100\n",2));
    }

    public function test_invalid_ohlcv_is_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_HISTORY_OHLCV_REJECTED');
        GlobalHistoricalCsvReview::normalize(self::HEADER."2024-05-19T00:00:00+00:00,10,9,8,11,100\n");
    }

    public function test_unpinned_bytes_are_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_HISTORY_INTEGRITY_REJECTED');
        (new GlobalHistoricalCsvReview)->review(str_repeat('x',54672));
    }
}
