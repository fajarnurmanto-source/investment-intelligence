<?php
namespace App\Services;

/** Zipline-inspired split adjustment, cash-aware close-to-close return.
 * Input events must be independently verified, effective on the next close date,
 * known as-of the evaluation cutoff. Cash expressed per old share; never infer it. */
final class HistoricalCorporateActionMath
{
    public static function transition(float $previousRaw,float $currentRaw,?float $newPerOld,?float $cashPerOld,bool $coverageVerified,bool $unsupportedAction=false):array
    {
        if(!is_finite($previousRaw)||!is_finite($currentRaw)||$previousRaw<=0||$currentRaw<=0)throw new \InvalidArgumentException('II_ACTION_PRICE');
        if(!$coverageVerified||$unsupportedAction||$newPerOld===null||$cashPerOld===null)return ['status'=>'HOLD','split_adjusted_previous'=>null,'total_return'=>null,'trading_authorized'=>false];
        if(!is_finite($newPerOld)||!is_finite($cashPerOld)||$newPerOld<=0||$cashPerOld<0)throw new \InvalidArgumentException('II_ACTION_VALUE');
        $adjusted=$previousRaw/$newPerOld;
        $gross=($currentRaw*$newPerOld+$cashPerOld)/$previousRaw;
        if(!is_finite($adjusted)||!is_finite($gross)||$adjusted<=0||$gross<=0)throw new \InvalidArgumentException('II_ACTION_RANGE');
        return ['status'=>'CALCULATED_FROM_VERIFIED_INPUTS','split_adjusted_previous'=>$adjusted,'total_return'=>$gross-1,'split_adjustment_factor'=>1/$newPerOld,'trading_authorized'=>false];
    }
}
