<?php

namespace App\Services;

final class TradingViewSymbol
{
    // Conservative candidate mapping; provider listing/entitlement is not verified.
    public static function candidate(array $row): ?string
    {
        $mic=$row['mic']??null;
        $code=$row['symbol']??null;
        if (!is_string($mic)||!is_string($code)||($row['identity']??null)!==$code.'@'.$mic) return null;
        $prefix=['XNAS'=>'NASDAQ','XNYS'=>'NYSE','XASE'=>'AMEX','XHKG'=>'HKEX','XSHG'=>'SSE','XSHE'=>'SZSE'][$mic]??null;
        if (!$prefix) return null;
        if ($mic==='XHKG') {
            if (!preg_match('/^[0-9]{1,5}$/D',$code)||ltrim($code,'0')==='') return null;
            $code=ltrim($code,'0');
        } elseif (in_array($mic,['XSHG','XSHE'],true)) {
            if (!preg_match('/^[0-9]{6}$/D',$code)) return null;
        } elseif (!preg_match('/^[A-Z][A-Z0-9]{0,9}$/D',$code)) return null;
        return $prefix.':'.$code;
    }
}
