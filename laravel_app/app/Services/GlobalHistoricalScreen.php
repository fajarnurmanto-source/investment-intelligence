<?php

namespace App\Services;

final class GlobalHistoricalScreen
{
    public const RULES = [
        'country_basis'=>['nullable','in:headquarters,domicile,listing'],
        'country'=>['nullable','string','regex:/^(ALL|UNKNOWN|[A-Z]{2})$/D'],
        'mic'=>['nullable','string','regex:/^[A-Z0-9]{4}$/D'],
        'min_rsi'=>['nullable','numeric','between:0,100'],
        'max_rsi'=>['nullable','numeric','between:0,100'],
        'max_volatility'=>['nullable','numeric','between:0,100'],
        'sort'=>['nullable','in:identity,rsi_desc,volatility_asc,gap_desc'],
        'freshness'=>['nullable','in:all,stale,fresh'],
    ];

    public function refine(array $screen,array $criteria,?int $owner=null): array
    {
        $criteria=validator($criteria,self::RULES)->validate();
        if (isset($criteria['min_rsi'],$criteria['max_rsi']) && $criteria['min_rsi']>$criteria['max_rsi']) {
            throw \Illuminate\Validation\ValidationException::withMessages(['min_rsi'=>'Batas bawah RSI melebihi batas atas.']);
        }
        $basis=$criteria['country_basis']??'headquarters';$country=$criteria['country']??'ALL';
        if(!IssuerCountryContext::validFilter($basis,$country))throw \Illuminate\Validation\ValidationException::withMessages(['country'=>'Negara tidak valid.']);
        $profiles=$owner!==null?app(IssuerCountryContext::class)->profiles($owner):[];
        $rows=[];
        foreach ($screen['rows'] as $row) {
            $context=IssuerCountryContext::context($profiles,$row['identity']);
            if(!IssuerCountryContext::matches($context,$basis,$country))continue;
            if($owner!==null)$row['country_context']=$context;
            $mic=substr(strrchr($row['identity'],'@'),1);
            if (isset($criteria['mic']) && $mic!==$criteria['mic']) continue;
            if (isset($criteria['min_rsi']) && $row['rsi14']<$criteria['min_rsi']) continue;
            if (isset($criteria['max_rsi']) && $row['rsi14']>$criteria['max_rsi']) continue;
            if (isset($criteria['max_volatility']) && $row['volatility']>$criteria['max_volatility']) continue;
            $freshness=$criteria['freshness']??'all';
            if ($freshness==='fresh' && $row['state']==='STALE') continue;
            if ($freshness==='stale' && $row['state']!=='STALE') continue;
            $row['gap_pct']=round(100*($row['price']/$row['sma20']-1),4);
            $rows[]=$row;
        }
        $sort=$criteria['sort']??'identity';
        usort($rows,static fn($a,$b)=>match($sort){
            'rsi_desc'=>$b['rsi14']<=>$a['rsi14'],
            'volatility_asc'=>$a['volatility']<=>$b['volatility'],
            'gap_desc'=>$b['gap_pct']<=>$a['gap_pct'],
            default=>0,
        } ?: strcmp($a['identity'],$b['identity']));
        return array_replace($screen,['rows'=>$rows,'criteria'=>$criteria]);
    }
}
