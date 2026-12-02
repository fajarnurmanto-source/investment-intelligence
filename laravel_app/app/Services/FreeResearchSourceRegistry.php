<?php
namespace App\Services;

final class FreeResearchSourceRegistry
{
    public function sources(): array
    {
        return [
            ['id'=>'twse_daily','market'=>'XTAI','kind'=>'daily_snapshot','url'=>TwseDailySource::URL,'rights'=>TwseDailySource::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT','enabled'=>true],
            ['id'=>'twse_local','market'=>'XTAI','kind'=>'daily_snapshot','url'=>null,'rights'=>TwseDailySource::RIGHTS,'cost'=>'LOCAL_NO_REQUEST','enabled'=>true],
            ['id'=>'pinned_global','market'=>'MULTI','kind'=>'pinned_history','url'=>null,'rights'=>'Owner-specific archive authorization required','cost'=>'PUBLIC_NO_ACCOUNT','enabled'=>true],
            ['id'=>'twse_stock_day','market'=>'XTAI','kind'=>'monthly_history','url'=>'https://www.twse.com.tw/rwd/zh/afterTrading/STOCK_DAY','rights'=>'Owner-declared individual bulk permission; not redistribution','cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>true],
            ['id'=>'finmind_daily','market'=>'XTAI','kind'=>'monthly_history','url'=>FinMindHistoryFallback::URL,'rights'=>FinMindHistoryFallback::RIGHTS,'cost'=>'ANONYMOUS_FREE_NONCOMMERCIAL','enabled'=>true],
            ['id'=>'twse_mi_index','market'=>'XTAI','kind'=>'dated_market_snapshot','url'=>'https://www.twse.com.tw/rwd/zh/afterTrading/MI_INDEX','rights'=>'Bulk and commercial permission unverified','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'tpex_daily','market'=>'ROCO','kind'=>'daily_snapshot','url'=>'https://www.tpex.org.tw/openapi/','rights'=>'Dataset-specific permission unverified','cost'=>'UNVERIFIED','enabled'=>false],
        ];
    }
    public function eligible(string $market,string $kind): array
    {
        return array_values(array_filter($this->sources(),fn($s)=>$s['enabled'] && $s['market']===$market && $s['kind']===$kind));
    }
}
