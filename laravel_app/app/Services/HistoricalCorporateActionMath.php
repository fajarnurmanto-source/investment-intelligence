<?php
namespace App\Services;

/** Zipline-inspired split adjustment, cash-aware close-to-close return.
 * Input events must be independently verified, effective on the next close date,
 * known as-of the evaluation cutoff. Cash expressed per old share; never infer it. */
final class HistoricalCorporateActionMath
{
    public static function costs(array $costs):array
    {
        $out=[];
        foreach(['buy_bps','sell_bps','dividend_tax_pct'] as $key){
            $v=$costs[$key]??null;
            if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>($key==='dividend_tax_pct'?100:1000))
                throw new \InvalidArgumentException('II_ACTION_HOLDING_COSTS');
            $out[$key]=(float)$v;
        }
        return $out;
    }

    /** One original share acquired at first raw close, sold at last raw
     * close, no dividend reinvestment. Cash entitlement valued at face
     * amount even if settlement comes later; no proof of settlement, odd-lot
     * execution, tax law, FX, liquidity or actual trades. Caller must verify
     * the complete session/action scope and unadjusted price basis. */
    public static function netHolding(array $rows,array $actions,string $basis,string $currency,bool $coverageVerified,array $costs):array
    {
        $costs=self::costs($costs);
        $base=['status'=>'HOLD_COVERAGE_OR_BASIS','currency'=>$currency,'cost_assumptions'=>$costs,
            'scope'=>'ONE_INITIAL_SHARE_CLOSE_TO_CLOSE_CASH_ENTITLEMENT_NOT_REINVESTED_FRACTIONAL_SHARE_SCENARIO',
            'share_units_at_exit'=>null,'gross_cash_entitlement_per_initial_share'=>null,
            'net_cash_entitlement_per_initial_share'=>null,'gross_holding_return_pct'=>null,'net_holding_return_pct'=>null,
            'capital_component_net_pct'=>null,'cash_component_net_pct'=>null,
            'payment_verified'=>false,'execution_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false];
        if(!$coverageVerified||$basis!=='unadjusted_close'||count($rows)<2)return $base;
        if(!preg_match('/^[A-Z]{3}$/D',$currency)||!array_is_list($rows)||!array_is_list($actions)||count($rows)>20000||count($actions)>20000)
            throw new \InvalidArgumentException('II_ACTION_HOLDING_SCOPE');
        $sessions=[];$previous='';
        foreach($rows as $r){
            if(!is_string($r['date']??null)||!UnifiedHistoricalMarketData::date($r['date'])||$r['date']<=$previous||
                !is_numeric($r['close']??null)||!is_finite((float)$r['close'])||$r['close']<=0)
                throw new \InvalidArgumentException('II_ACTION_HOLDING_PRICE');
            $sessions[$r['date']]=true;$previous=$r['date'];
        }
        $by=[];$first=$rows[0]['date'];$last=$rows[array_key_last($rows)]['date'];
        foreach($actions as $a){
            $day=$a['date']??null;
            if(!is_string($day)||!isset($sessions[$day])||isset($by[$day]))return array_replace($base,['status'=>'HOLD_ACTION_SESSION_OR_DUPLICATE']);
            $by[$day]=$a;
        }
        $shares=1.0;$cash=0.0;
        for($i=1;$i<count($rows);$i++){
            $a=$by[$rows[$i]['date']]??null;
            if(!$a)continue;
            if(!in_array($a['type']??null,['SPLIT','REVERSE_SPLIT','BONUS','STOCK_DIVIDEND','CASH_DIVIDEND','COMBINED'],true))
                return array_replace($base,['status'=>'HOLD_UNSUPPORTED_ACTION']);
            $ratio=$a['new_per_old']??null;$amount=$a['cash_per_old']??null;
            if(!is_numeric($ratio)||!is_finite((float)$ratio)||$ratio<=0||
                !is_numeric($amount)||!is_finite((float)$amount)||$amount<0)
                return array_replace($base,['status'=>'HOLD_ACTION_TERMS']);
            $consistent=match($a['type']){
                'SPLIT','BONUS','STOCK_DIVIDEND'=>$ratio>1&&$amount==0,
                'REVERSE_SPLIT'=>$ratio<1&&$amount==0,
                'CASH_DIVIDEND'=>$ratio==1&&$amount>0,
                'COMBINED'=>$ratio!=1&&$amount>0,
            };
            if(!$consistent)return array_replace($base,['status'=>'HOLD_ACTION_TERMS']);
            if($amount>0&&($a['currency']??null)!==$currency)return array_replace($base,['status'=>'HOLD_CASH_CURRENCY']);
            // Cash is per OLD share: account for it before changing units.
            $cash+=$shares*$amount;$shares*=$ratio;
            if(!is_finite($cash)||!is_finite($shares)||$shares<=0)return array_replace($base,['status'=>'HOLD_NUMERICAL_RANGE']);
        }
        $entry=(float)$rows[0]['close'];$exit=(float)$rows[array_key_last($rows)]['close'];
        $outlay=$entry*(1+$costs['buy_bps']/10000);$grossSale=$shares*$exit;
        $sale=$grossSale*(1-$costs['sell_bps']/10000);$netCash=$cash*(1-$costs['dividend_tax_pct']/100);
        $capital=100*($sale-$outlay)/$outlay;$income=100*$netCash/$outlay;
        $gross=100*(($grossSale+$cash)/$entry-1);$net=$capital+$income;
        foreach([$grossSale,$sale,$netCash,$capital,$income,$gross,$net] as $v)
            if(!is_finite($v))return array_replace($base,['status'=>'HOLD_NUMERICAL_RANGE']);
        return array_replace($base,['status'=>'OWNER_ATTESTED_CONDITIONAL_NET_HOLDING','entry_date'=>$first,'exit_date'=>$last,
            'entry_close'=>$entry,'exit_close'=>$exit,'share_units_at_exit'=>$shares,
            'gross_cash_entitlement_per_initial_share'=>$cash,'net_cash_entitlement_per_initial_share'=>$netCash,
            'gross_holding_return_pct'=>$gross,'net_holding_return_pct'=>$net,
            'capital_component_net_pct'=>$capital,'cash_component_net_pct'=>$income]);
    }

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
