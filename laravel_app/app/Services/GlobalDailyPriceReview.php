<?php

namespace App\Services;

/** Offline review only: provider identity, rights, price basis and calendar remain unverified. */
final class GlobalDailyPriceReview
{
    private const MARKETS = [
        'XNAS'=>['US','USD','America/New_York'],
        'XNYS'=>['US','USD','America/New_York'],
        'XHKG'=>['HK','HKD','Asia/Hong_Kong'],
        'XTKS'=>['JP','JPY','Asia/Tokyo'],
        'XSES'=>['SG','SGD','Asia/Singapore'],
    ];

    public function normalizeItick(string $raw, string $identity, string $declaredRegion, bool $reviewConfirmed): array
    {
        if (!$reviewConfirmed || strlen($raw)>5*1024*1024 || $raw==='') {
            throw new \InvalidArgumentException('II_GLOBAL_REVIEW_INPUT_INVALID');
        }
        if (!preg_match('/^([A-Z0-9.\\-]{1,16})@([A-Z0-9]{4})$/D',$identity,$parts)
            || !isset(self::MARKETS[$parts[2]]) || str_starts_with($parts[1],'DEMO')) {
            throw new \InvalidArgumentException('II_GLOBAL_IDENTITY_INVALID');
        }
        [$region,$currency,$timezone]=self::MARKETS[$parts[2]];
        if ($region!==$declaredRegion) {
            throw new \InvalidArgumentException('II_GLOBAL_REGION_MISMATCH');
        }
        $body=json_decode($raw,true,32,JSON_THROW_ON_ERROR|JSON_BIGINT_AS_STRING);
        if (!is_array($body) || ($body['code']??null)!==0 || !is_array($body['data']??null)
            || !array_is_list($body['data']) || count($body['data'])<1 || count($body['data'])>2000) {
            throw new \InvalidArgumentException('II_GLOBAL_PROVIDER_PAYLOAD_INVALID');
        }
        $rows=[];
        $zone=new \DateTimeZone($timezone);
        $today=(new \DateTimeImmutable('now',$zone))->format('Y-m-d');
        foreach ($body['data'] as $row) {
            if (!is_array($row) || !is_int($row['t']??null) || $row['t']<946684800000 || $row['t']>4102444800000) {
                throw new \InvalidArgumentException('II_GLOBAL_TIMESTAMP_INVALID');
            }
            $date=(new \DateTimeImmutable('@'.intdiv($row['t'],1000)))->setTimezone($zone)->format('Y-m-d');
            if ($date >= $today || isset($rows[$date])) {
                throw new \InvalidArgumentException('II_GLOBAL_DATE_INVALID_OR_DUPLICATE');
            }
            $values=[];
            foreach (['o','h','l','c','v'] as $field) {
                $v=$row[$field]??null;
                if ((!is_int($v)&&!is_float($v)&&!is_string($v)) || !is_numeric($v)
                    || !is_finite((float)$v) || (float)$v<0 || (float)$v>1e15) {
                    throw new \InvalidArgumentException('II_GLOBAL_NUMERIC_INVALID');
                }
                $values[$field]=(float)$v;
            }
            if (min($values['o'],$values['h'],$values['l'],$values['c'])<=0
                || $values['h']<max($values['o'],$values['c'],$values['l'])
                || $values['l']>min($values['o'],$values['c'])
                || floor($values['v'])!==$values['v']) {
                throw new \InvalidArgumentException('II_GLOBAL_OHLCV_INVALID');
            }
            $rows[$date]=['date'=>$date,'timestamp_ms'=>$row['t'],'open'=>$values['o'],
                'high'=>$values['h'],'low'=>$values['l'],'close'=>$values['c'],'volume'=>$values['v']];
        }
        ksort($rows,SORT_STRING);
        return ['identity'=>$identity,'region'=>$region,'currency'=>$currency,'timezone'=>$timezone,
            'source'=>'ITICK_USER_SUPPLIED_RESPONSE','source_sha256'=>hash('sha256',$raw),
            'rows'=>array_values($rows),'count'=>count($rows),'identity_verified'=>false,
            'interval_verified'=>false,'calendar_verified'=>false,'price_adjustment'=>'UNKNOWN',
            'volume_unit'=>'UNKNOWN','timestamp_semantics_verified'=>false,
            'rights_established'=>false,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }
}
