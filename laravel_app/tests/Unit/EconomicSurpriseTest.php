<?php
namespace Tests\Unit;
use App\Services\EconomicSurprise;
use PHPUnit\Framework\TestCase;
final class EconomicSurpriseTest extends TestCase
{
    public function test_percent_difference_is_percentage_points(): void
    {
        $r=EconomicSurprise::calculate(0.3,0.5,'percent');
        self::assertEqualsWithDelta(-0.2,$r['difference'],1e-12);
        self::assertSame('percentage_points',$r['difference_unit']);
        self::assertSame('BELOW',$r['direction']);
        self::assertNull($r['market_impact']);
        self::assertFalse($r['trading_authorized']);
    }
    public function test_invalid_values_rejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        EconomicSurprise::calculate(INF,1,'percent');
    }
}
