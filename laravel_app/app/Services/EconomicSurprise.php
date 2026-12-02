<?php
namespace App\Services;

final class EconomicSurprise
{
    public static function calculate(float $actual, float $consensus, string $unit): array
    {
        if (!is_finite($actual) || !is_finite($consensus) || !in_array($unit,['percent','index','count','currency'],true)) {
            throw new \InvalidArgumentException('II_ECONOMIC_SURPRISE_INPUT');
        }
        $difference=$actual-$consensus;
        if (!is_finite($difference)) throw new \InvalidArgumentException('II_ECONOMIC_SURPRISE_INPUT');
        return ['actual'=>$actual,'consensus'=>$consensus,'difference'=>$difference,
            'difference_unit'=>$unit==='percent'?'percentage_points':$unit,
            'direction'=>$difference>0?'ABOVE':($difference<0?'BELOW':'IN_LINE'),
            'market_impact'=>null,'trading_authorized'=>false];
    }
}
