<?php
namespace Tests\Unit;
use App\Services\TaiwanHistoricalMetrics;
use PHPUnit\Framework\TestCase;
final class TaiwanHistoricalMetricsTest extends TestCase {
 public function test_metrics_and_quality_gates():void {
  $rows=[];for($i=0;$i<21;$i++)$rows[]=['date'=>(new \DateTimeImmutable('2025-01-01'))->modify("+$i days")->format('Y-m-d'),'close'=>100+$i,'provider'=>'TWSE'];
  $s=new TaiwanHistoricalMetrics();$h=['rows'=>$rows,'conflicts'=>[]];
  $m=$s->calculate($h);self::assertTrue($m['eligible']);self::assertSame(110.5,$m['sma20']);self::assertSame(100.0,$m['rsi14']);self::assertGreaterThan(0,$m['volatility20']);
  $h['rows'][20]['provider']='FINMIND';self::assertSame('MIXED_OR_CONFLICT',$s->calculate($h)['reason']);
  $h['rows']=$rows;$h['rows'][20]['date']='2025-03-01';self::assertSame('DATE_GAP',$s->calculate($h)['reason']);
  $h['rows']=array_slice($rows,0,15);self::assertFalse($s->calculate($h)['eligible']);
 }
}
