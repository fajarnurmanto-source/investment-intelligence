<?php

namespace Tests\Feature;

use App\Services\GlobalHistoricalScreen;
use Tests\TestCase;
use Illuminate\Validation\ValidationException;

final class GlobalHistoricalScreenTest extends TestCase
{
    private function sample(): array
    {
        return ['available'=>3,'unavailable'=>['MISSING@XNAS'],'stored'=>false,'trading_authorized'=>false,'rows'=>[
            ['identity'=>'AAPL@XNAS','price'=>110,'sma20'=>100,'rsi14'=>75,'volatility'=>2,'state'=>'STALE'],
            ['identity'=>'00700@XHKG','price'=>105,'sma20'=>100,'rsi14'=>80,'volatility'=>1,'state'=>'STALE'],
            ['identity'=>'SAP@XETR','price'=>90,'sma20'=>100,'rsi14'=>35,'volatility'=>3,'state'=>'STALE'],
        ]];
    }

    public function test_combined_filters_preserve_coverage_and_authority(): void
    {
        $r=app(GlobalHistoricalScreen::class)->refine($this->sample(),['min_rsi'=>70,'max_volatility'=>2,'sort'=>'rsi_desc']);
        self::assertSame(['00700@XHKG','AAPL@XNAS'],array_column($r['rows'],'identity'));
        self::assertSame(3,$r['available']);
        self::assertSame(['MISSING@XNAS'],$r['unavailable']);
        self::assertFalse($r['trading_authorized']);
        self::assertFalse($r['stored']);
        self::assertSame(5.0,$r['rows'][0]['gap_pct']);
        self::assertSame([],app(GlobalHistoricalScreen::class)->refine($this->sample(),['freshness'=>'fresh'])['rows']);
        self::assertSame(['SAP@XETR'],array_column(app(GlobalHistoricalScreen::class)->refine($this->sample(),['mic'=>'XETR'])['rows'],'identity'));
    }

    public function test_inverted_rsi_bounds_are_rejected(): void
    {
        $this->expectException(ValidationException::class);
        app(GlobalHistoricalScreen::class)->refine($this->sample(),['min_rsi'=>80,'max_rsi'=>20]);
    }
}
