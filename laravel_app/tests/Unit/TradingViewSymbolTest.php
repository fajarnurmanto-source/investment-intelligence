<?php
namespace Tests\Unit;
use App\Services\TradingViewSymbol;
use PHPUnit\Framework\TestCase;
final class TradingViewSymbolTest extends TestCase
{
    public function test_conservative_mapping(): void
    {
        foreach ([['AAPL','XNAS','NASDAQ:AAPL'],['00700','XHKG','HKEX:700'],['601318','XSHG','SSE:601318'],['000001','XSHE','SZSE:000001'],['BRK.B','XNYS',null],['00000','XHKG',null],['123456','XBSE',null]] as [$code,$mic,$expected]) {
            self::assertSame($expected,TradingViewSymbol::candidate(['identity'=>$code.'@'.$mic,'symbol'=>$code,'mic'=>$mic]));
        }
        self::assertNull(TradingViewSymbol::candidate(['identity'=>'OTHER@XNAS','symbol'=>'AAPL','mic'=>'XNAS']));
    }
}
