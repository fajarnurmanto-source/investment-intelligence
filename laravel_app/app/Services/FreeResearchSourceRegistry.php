<?php
namespace App\Services;

final class FreeResearchSourceRegistry
{
    public function sources(): array
    {
        $sources = [
            ['id'=>'twse_daily','market'=>'XTAI','kind'=>'daily_snapshot','url'=>TwseDailySource::URL,'rights'=>TwseDailySource::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT','enabled'=>true],
            ['id'=>'sec_daily_filings','market'=>'MULTI','kind'=>'public_filing_index','url'=>'https://www.sec.gov/Archives/edgar/daily-index/','rights'=>SecDailyFilingIndex::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>true],
            ['id'=>'twse_local','market'=>'XTAI','kind'=>'daily_snapshot','url'=>null,'rights'=>TwseDailySource::RIGHTS,'cost'=>'LOCAL_NO_REQUEST','enabled'=>true],
            ['id'=>'pinned_global','market'=>'MULTI','kind'=>'pinned_history','url'=>null,'rights'=>'Owner-specific archive authorization required','cost'=>'PUBLIC_NO_ACCOUNT','enabled'=>true],
            ['id'=>'twse_stock_day','market'=>'XTAI','kind'=>'monthly_history','url'=>'https://www.twse.com.tw/rwd/zh/afterTrading/STOCK_DAY','rights'=>'Owner-declared individual bulk permission; not redistribution','cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>true],
            ['id'=>'finmind_daily','market'=>'XTAI','kind'=>'monthly_history','url'=>FinMindHistoryFallback::URL,'rights'=>FinMindHistoryFallback::RIGHTS,'cost'=>'ANONYMOUS_FREE_NONCOMMERCIAL','enabled'=>true],
            ['id'=>'finmind_pre2010_candidate','market'=>'XTAI','kind'=>'historical_depth_candidate','url'=>'https://finmind.github.io/en/DataQuality/TaiwanStockPrice/','rights'=>FinMindHistoryFallback::RIGHTS,'cost'=>'ANONYMOUS_FREE_NONCOMMERCIAL','enabled'=>false,'advertised_from'=>'1999-01-05','basis_scope'=>'DAILY_OHLCV_SOURCE_REPORTED_NOT_HISTORICAL_IDENTITY_OR_ADJUSTMENT_VERIFIED'],
            ['id'=>'twse_close_pre2010_candidate','market'=>'XTAI','kind'=>'historical_depth_candidate','url'=>'https://www.twse.com.tw/en/trading/historical/stock-day-avg.html','rights'=>'Dataset 11548 is open data; exact historical route and reuse scope require qualification','cost'=>'UNVERIFIED','enabled'=>false,'advertised_from'=>'1999-01-05','basis_scope'=>'DAILY_CLOSE_ONLY_NOT_OHLCV_OR_VOLUME'],
            ['id'=>'twse_mi_index','market'=>'XTAI','kind'=>'dated_market_snapshot','url'=>'https://www.twse.com.tw/rwd/zh/afterTrading/MI_INDEX','rights'=>'Bulk and commercial permission unverified','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'ecb_exr','market'=>'MULTI','kind'=>'macro_reference_fx','url'=>EcbReferenceRates::url('USD'),'rights'=>EcbReferenceRates::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>true],
            ['id'=>'bls_cpi_api_v1','market'=>'MULTI','kind'=>'macro_statistics','url'=>BlsCpiSeriesSource::url('CUUR0000SA0'),'rights'=>BlsCpiSeriesSource::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>false],
            ['id'=>'gleif_isin_lei','market'=>'MULTI','kind'=>'identity_reference','url'=>GleifIsinIssuerSource::BASE,'rights'=>GleifIsinIssuerSource::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>false],
            ['id'=>'openfigi_pair','market'=>'MULTI','kind'=>'identity_reference','url'=>OpenFigiPairSource::URL,'rights'=>OpenFigiPairSource::RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>false],
            ['id'=>'worldmonitor','market'=>'MULTI','kind'=>'situational_intelligence','url'=>'https://www.worldmonitor.app/sources/finance/','rights'=>'Discovery only; upstream rights independent; API entitlement not approved','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'global_voices_pilot','market'=>'MULTI','kind'=>'news_event_discovery','url'=>EconomicEventWarehouse::SOURCES[EconomicEventWarehouse::INDEPENDENT][0],'rights'=>'Local headline metadata only with author and original link; '.EconomicEventWarehouse::INDEPENDENT_RIGHTS,'cost'=>'PUBLIC_NO_ACCOUNT_STOP_ON_PAYMENT','enabled'=>false],
            ['id'=>'gdelt_candidate','market'=>'MULTI','kind'=>'news_event_discovery','url'=>'https://www.gdeltproject.org/','rights'=>'Underlying article and dataset-specific rights pending','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'world_bank_candidate','market'=>'MULTI','kind'=>'macro_statistics','url'=>'https://data.worldbank.org/','rights'=>'Indicator-specific source and reuse terms pending','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'bis_candidate','market'=>'MULTI','kind'=>'macro_statistics','url'=>'https://data.bis.org/','rights'=>'Dataset-specific reuse terms pending','cost'=>'UNVERIFIED','enabled'=>false],
            ['id'=>'tpex_daily','market'=>'ROCO','kind'=>'daily_snapshot','url'=>'https://www.tpex.org.tw/openapi/','rights'=>'Dataset-specific permission unverified','cost'=>'UNVERIFIED','enabled'=>false],
        ];
        // Public/no-account is not proof of no quota. Record unknown explicitly.
        $classes=['twse_local'=>'LOCAL_NO_REQUEST','twse_daily'=>'UNKNOWN','pinned_global'=>'UNKNOWN','twse_stock_day'=>'UNKNOWN','finmind_daily'=>'FREE_METERED','finmind_pre2010_candidate'=>'FREE_METERED','bls_cpi_api_v1'=>'FREE_METERED','openfigi_pair'=>'FREE_METERED'];
        foreach($sources as &$source){
            $source['quota_class']=$classes[$source['id']]??'UNKNOWN';
            $source['selection_rank']=self::quotaRank($source['quota_class']);
        }
        unset($source);
        return $sources;
    }

    public static function quotaRank(string $class):int
    {
        return match($class){
            'LOCAL_NO_REQUEST'=>0,
            'NO_METERED_QUOTA_BULK'=>1,
            'NO_METERED_QUOTA'=>2,
            'UNKNOWN'=>3,
            'FREE_METERED'=>4,
            default=>99
        };
    }
    public function eligible(string $market,string $kind): array
    {
        $sources=array_values(array_filter($this->sources(),fn($s)=>$s['enabled'] && $s['market']===$market && $s['kind']===$kind));
        usort($sources,fn($a,$b)=>$a['selection_rank']<=>$b['selection_rank']?:strcmp($a['id'],$b['id']));
        return $sources;
    }
}
