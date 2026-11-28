<?php
namespace Tests\Unit;
use App\Services\GlobalEquityHistoryReview;
use PHPUnit\Framework\TestCase;
final class GlobalEquityHistoryReviewTest extends TestCase
{
    private const HEADER="date,symbol,open,high,low,close,volume,amount,vwap,currency,price_basis,adjustment_factor,normalized_adj_close,source,has_ohlcv,quality_flag\n";
    private const SPEC=['sym'=>'JP7203','cur'=>'JPY','basis'=>'split_and_dividend_adjusted','sources'=>['yahoo_chart_online']];
    private function row(string $low='1002.5500488281251',string $symbol='JP7203'): string
    {
        return "2015-09-01,$symbol,1020.3095418021084,1028.0434468723834,$low,1002.550048828125,49383000,,,JPY,split_and_dividend_adjusted,0.716107177734375,1002.550048828125,yahoo_chart_online,true,\n";
    }
    public function test_roundoff_is_counted_without_rewriting_price(): void
    {
        $r=GlobalEquityHistoryReview::normalize(self::HEADER.$this->row(),self::SPEC);
        self::assertSame(1,$r['precision_rows']);
        self::assertSame(1002.5500488281251,$r['rows'][0]['low']);
    }
    public function test_material_ohlcv_error_is_rejected(): void
    {
        $this->expectExceptionMessage('II_EQUITY_HISTORY_OHLCV');
        GlobalEquityHistoryReview::normalize(self::HEADER.$this->row('1010'),self::SPEC);
    }
    public function test_identity_mismatch_is_rejected(): void
    {
        $this->expectExceptionMessage('II_EQUITY_HISTORY_ROW');
        GlobalEquityHistoryReview::normalize(self::HEADER.$this->row('1002','WRONG'),self::SPEC);
    }
    public function test_duplicate_date_is_rejected(): void
    {
        $this->expectExceptionMessage('II_EQUITY_HISTORY_DATE');
        GlobalEquityHistoryReview::normalize(self::HEADER.$this->row().$this->row(),self::SPEC);
    }
}
