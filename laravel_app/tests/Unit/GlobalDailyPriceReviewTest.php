<?php

namespace Tests\Unit;

use App\Services\GlobalDailyPriceReview;
use PHPUnit\Framework\TestCase;

final class GlobalDailyPriceReviewTest extends TestCase
{
    private function row(string $utc='2025-01-03T21:00:00Z'): array
    {
        return ['t'=>(new \DateTimeImmutable($utc))->getTimestamp()*1000,
            'o'=>100,'h'=>110,'l'=>90,'c'=>105,'v'=>1200];
    }

    private function payload(array $rows): string
    {
        return json_encode(['code'=>0,'data'=>$rows],JSON_THROW_ON_ERROR);
    }

    public function test_sort_and_preserve_exchange_local_date_and_uncertainty(): void
    {
        $raw=$this->payload([$this->row(),$this->row('2025-01-03T01:00:00Z')]);
        $r=(new GlobalDailyPriceReview)->normalizeItick($raw,'AAPL@XNAS','US',true);
        $this->assertSame(['2025-01-02','2025-01-03'],array_column($r['rows'],'date'));
        $this->assertSame(105.0,$r['rows'][0]['close']);
        $this->assertSame('USD',$r['currency']);
        $this->assertSame(hash('sha256',$raw),$r['source_sha256']);
        foreach (['identity_verified','interval_verified','calendar_verified','timestamp_semantics_verified',
            'rights_established','stored','admitted','trading_authorized'] as $flag) {
            $this->assertFalse($r[$flag]);
        }
        $this->assertSame('UNKNOWN',$r['price_adjustment']);
    }

    public function test_hong_kong_metadata_is_separate(): void
    {
        $r=(new GlobalDailyPriceReview)->normalizeItick($this->payload([$this->row()]),'0700@XHKG','HK',true);
        $this->assertSame('HKD',$r['currency']);
        $this->assertSame('Asia/Hong_Kong',$r['timezone']);
        $this->assertSame('0700@XHKG',$r['identity']);
    }

    public function test_duplicate_local_dates_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_DATE_INVALID_OR_DUPLICATE');
        (new GlobalDailyPriceReview)->normalizeItick($this->payload([$this->row(),$this->row()]),'AAPL@XNAS','US',true);
    }

    public function test_invalid_ohlcv_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_OHLCV_INVALID');
        (new GlobalDailyPriceReview)->normalizeItick($this->payload([array_replace($this->row(),['h'=>99])]),'AAPL@XNAS','US',true);
    }

    public function test_wrong_region_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_REGION_MISMATCH');
        (new GlobalDailyPriceReview)->normalizeItick($this->payload([$this->row()]),'AAPL@XNAS','HK',true);
    }

    public function test_confirmation_required(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_REVIEW_INPUT_INVALID');
        (new GlobalDailyPriceReview)->normalizeItick($this->payload([$this->row()]),'AAPL@XNAS','US',false);
    }
}
