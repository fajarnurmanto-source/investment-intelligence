<?php
namespace App\Services;

final class TaiwanHistoricalMetrics
{
 public function calculate(array $history):array {
  $rows=$history['rows'];$n=count($rows);
  // Require a single official source over the entire calculation window, no unresolved overlap discrepancies.
  $window=array_slice($rows,-21);
  $result=['eligible'=>false,'reason'=>'INSUFFICIENT_HISTORY','sma20'=>null,'rsi14'=>null,'volatility20'=>null,'gap_pct'=>null];
  if(count($window)<21)return $result;
  if($history['conflicts']||count(array_filter($window,fn($r)=>$r['provider']!=='TWSE')))return array_replace($result,['reason'=>'MIXED_OR_CONFLICT']);
  $prices=array_map(fn($r)=>(float)$r['close'],$window);
  $returns=[];$gains=0.;$losses=0.;
  for($i=1;$i<21;$i++){
   if($prices[$i]<=0||$prices[$i-1]<=0)throw new \RuntimeException('II_TAIWAN_METRIC_PRICE');
   // Do not bridge long archive gaps as if they were consecutive sessions.
   $days=(new \DateTimeImmutable($window[$i-1]['date']))->diff(new \DateTimeImmutable($window[$i]['date']))->days;
   if($days<1||$days>10)return array_replace($result,['reason'=>'DATE_GAP']);
   $returns[]=log($prices[$i]/$prices[$i-1]);
   if($i>=7){$delta=$prices[$i]-$prices[$i-1];$gains+=max(0,$delta);$losses+=max(0,-$delta);}
  }
  $sma=array_sum(array_slice($prices,-20))/20;
  $mean=array_sum($returns)/20;
  $variance=array_sum(array_map(fn($v)=>($v-$mean)**2,$returns))/19;
  $rsi=$losses===0.0?($gains===0.0?50.:100.):100-100/(1+$gains/$losses);
  return ['eligible'=>true,'reason'=>'OBSERVATION_BASED','sma20'=>round($sma,4),'rsi14'=>round($rsi,2),'volatility20'=>round(100*sqrt($variance),4),'gap_pct'=>round(100*($prices[20]/$sma-1),4)];
 }
}
