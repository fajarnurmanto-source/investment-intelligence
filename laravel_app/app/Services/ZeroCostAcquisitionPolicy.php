<?php

namespace App\Services;

use Psr\Http\Message\RequestInterface;

/** Deny by default at the Laravel HTTP transport boundary. No account-based
 * API is currently proven to have a hard zero-charge entitlement.
 * Gemini is separately permitted only for an owner-approved free-project
 * dispatch with an exact one-shot capability. OpenFIGI has a separate
 * credential-free exact public mapping request; no general POST exception. */
class ZeroCostAcquisitionPolicy
{
    public function assertAllowed(RequestInterface $request): void
    {
        $uri = $request->getUri();
        $host = strtolower($uri->getHost());
        $path = $uri->getPath();
        $query = $uri->getQuery();
        if (CloudEvidenceProviders::isEndpoint((string)$uri)) {
            app(CloudEvidenceDispatchPermit::class)->consume($request);
            return;
        }
        if ((string)$uri===OpenFigiPairSource::URL){
            OpenFigiPairSource::assertRequest($request);
            return;
        }
        if ($request->getMethod() !== 'GET' || $uri->getScheme() !== 'https'
            || $uri->getUserInfo() !== '' || $uri->getPort() !== null
            || $request->hasHeader('Authorization') || $request->hasHeader('Cookie')) {
            throw new \RuntimeException('II_ZERO_COST_REQUEST_DENIED');
        }
        if ($host === 'fred.stlouisfed.org' && $path === '/graph/fredgraph.csv'
            && preg_match('/^id=(CPIAUCSL|FEDFUNDS)$/D', $query)) {
            return;
        }
        if ($host === 'data.sec.gov' && $query === ''
            && preg_match('#^/api/xbrl/companyfacts/CIK[0-9]{10}\.json$#D', $path)) {
            return;
        }
        if ($host === 'raw.githubusercontent.com' && $query === ''
            && preg_match('#^/wildangunawan/Dataset-Saham-IDX/'.IdxHistoricalSnapshotSource::COMMIT.'/(Saham/(?:Semua|LQ45)/([A-Z0-9]{4})\.csv)$#D', $path, $match)) {
            if (app(IdxHistoricalCatalog::class)->resolve($match[2])['path'] === $match[1]) {
                return;
            }
        }
        if ($host === 'raw.githubusercontent.com' && $query === '') {
            $manifest=PinnedGlobalHistorySource::manifest();
            foreach ($manifest['series'] as $item) {
                if ((string)$uri===PinnedGlobalHistorySource::url($manifest,$item)) return;
            }
        }
        if ($host==='www.bls.gov'&&$query===''&&preg_match('#^/news\.release/archives/cpi_(\d{2})(\d{2})(\d{4})\.htm$#D',$path,$m)
            && UnifiedHistoricalMarketData::date($m[3].'-'.$m[1].'-'.$m[2]) && $m[3].'-'.$m[1].'-'.$m[2]>='2015-01-01' && $m[3].'-'.$m[1].'-'.$m[2]<gmdate('Y-m-d'))return;
        foreach(array_keys(BlsCpiSeriesSource::SERIES) as $id)if((string)$uri===BlsCpiSeriesSource::url($id))return;
        if(GleifIsinIssuerSource::allowed((string)$uri))return;
        if ((string)$uri===MarketHistoryRawPilot::URL) return;
        if ((string)$uri===TwseDailySource::URL) return;
        if ($host==='data-api.ecb.europa.eu') {
            if (EcbReferenceRates::allowed((string)$uri)) return;
            throw new \RuntimeException('II_ZERO_COST_PROVIDER_UNVERIFIED');
        }
        if ((string)$uri===FinMindHistoryFallback::monthlyUrl('2303','2009-12')&&FinMindHistoryFallback::universePilot('2303','2009-12')) return;
        foreach(UmcCapitalReductionBackfill::MONTHS as $month){
            if ((string)$uri!==FinMindHistoryFallback::monthlyUrl('2303',$month))continue;
            if(FinMindHistoryFallback::reductionPilot('2303',$month))return;
            $owner=(int)\Illuminate\Support\Facades\DB::table('ii_market_feed_settings')->value('user_id');
            if($owner>0&&app(UmcCapitalReductionBackfill::class)->dispatchAllowed($owner,'2303',$month))return;
        }
        if($host==='api.finmindtrade.com'&&$path==='/api/v4/data'&&
            preg_match('/^dataset=TaiwanStockPrice&data_id=(2303)&start_date=(2009-[0-9]{2})-01&end_date=\2-([0-9]{2})$/D',$query,$companion)&&
            TaiwanCompanionBackfill::scope($companion[1],$companion[2])&&
            (string)$uri===FinMindHistoryFallback::monthlyUrl($companion[1],$companion[2])){
            $owner=(int)\Illuminate\Support\Facades\DB::table('ii_market_feed_settings')->value('user_id');
            if($owner>0&&app(TaiwanCompanionBackfill::class)->dispatchAllowed($owner,$companion[1],$companion[2]))return;
        }
        if ((string)$uri===FinMindHistoryFallback::URL.'?dataset=TaiwanStockPrice&data_id=2330&start_date=2009-12-01&end_date=2009-12-31'
            &&FinMindHistoryFallback::pre2010Pilot('2330','2009-12')) return;
        if ($host==='api.finmindtrade.com'&&$path==='/api/v4/data'&&
            preg_match('/^dataset=TaiwanStockPrice&data_id=(2330)&start_date=([0-9]{4}-[0-9]{2})-01&end_date=\2-([0-9]{2})$/D',$query,$depth)&&
            FinMindHistoryFallback::depthScope($depth[1],$depth[2])&&
            (string)$uri===FinMindHistoryFallback::monthlyUrl($depth[1],$depth[2])) {
            $owner=(int)\Illuminate\Support\Facades\DB::table('ii_market_feed_settings')->value('user_id');
            if($owner>0&&FinMindHistoryFallback::depthDispatchAllowed($owner,$depth[1],$depth[2]))return;
        }
        if ($host==='api.finmindtrade.com' && $path==='/api/v4/data' && preg_match('/^dataset=TaiwanStockPrice&data_id=[0-9]{4}&start_date=([0-9]{4}-[0-9]{2})-01&end_date=([0-9]{4}-[0-9]{2})-([0-9]{2})$/D',$query,$m) && $m[1]===$m[2]) { $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$m[1].'-01'); if ($d && $d->format('Y-m')===$m[1] && $d->format('t')===$m[3] && $m[1]>='2010-01' && $m[1]<now('Asia/Taipei')->format('Y-m')) return; }
        if ($host==='www.twse.com.tw' && $path==='/rwd/zh/afterTrading/STOCK_DAY' && preg_match('/^date=[0-9]{6}01&stockNo=[0-9]{4}&response=json$/D',$query)) return;
        if ((string)$uri===NewsSourceDiscovery::DIRECTORY) return;
        foreach (EconomicEventWarehouse::SOURCES as $source) if ((string)$uri===$source[0]) return;
        foreach (HistoricalReferenceArchive::sources() as $source) if ((string)$uri===$source['url']) return;
        if (BulkMarketArchive::allowedUrl((string)$uri)) return;
        if ($host==='fred.stlouisfed.org' && $path==='/graph/fredgraph.csv' && str_starts_with($query,'id=') && isset(ExtendedMarketHistory::FRED[substr($query,3)])) return;
        if (SecDailyFilingIndex::allowed((string)$uri)) return;
        if ((string)$uri===OfficialMarketReferenceArchive::SEC_URL) return;
        if ((string)$uri===IssuerReferenceProfiles::TWSE_URL) return;
        if ((string)$uri===TwseIncomeEvidence::URL) return;
        if ((string)$uri===TwseBalanceEvidence::URL) return;
        if ((string)$uri===TwseMonthlyRevenueEvidence::URL) return;
        if ((string)$uri===TwseDividendDistributions::URL) return;
        if (FinMindDividendHistory::allowed((string)$uri)) return;
        if (FinMindRevenueHistory::allowed((string)$uri)) return;
        if (FinMindDistributionReference::allowed((string)$uri)) return;
        if (FinMindTradingCalendar::allowed((string)$uri)) return;
        if ((string)$uri===TwseIndexObservation::URL) return;
        if ((string)$uri===TwseDailyIndexCloses::URL) return;
        if ((string)$uri===TwseMaterialNotices::URL) return;
        if ((string)$uri===TwseTradingSchedule::URL) return;
        if ($host==='api.finmindtrade.com'&&$path==='/api/v4/data'&&preg_match('/^dataset=TaiwanStockPrice&data_id=([0-9]{4})&start_date=([0-9]{4}-[0-9]{2}-[0-9]{2})&end_date=\2$/D',$query,$m)) {
            if (UnifiedHistoricalMarketData::date($m[2])&&$m[2]>='2010-01-01'&&$m[2]<now('UTC')->toDateString()) return;
        }
        if (in_array((string)$uri,[CorporateLifecycleSources::TWSE_ACTIONS,CorporateLifecycleSources::TWSE_DELISTINGS,CorporateLifecycleSources::TWSE_LISTINGS],true)) return;
        if ($host==='data.sec.gov' && $query==='' && preg_match('#^/submissions/CIK([0-9]{10})\.json$#D',$path,$m) && (int)$m[1]>0) return;
        if ($host==='data.sec.gov' && $query==='' && preg_match('#^/submissions/CIK([0-9]{10})-submissions-[0-9]{3,6}\.json$#D',$path,$m) && (int)$m[1]>0) return;
        if ($host==='www.twse.com.tw' && $path==='/rwd/zh/TAIEX/MI_5MINS_HIST'
            && preg_match('/^date=(20[0-9]{2})(0[1-9]|1[0-2])01&response=json$/D',$query,$m)
            && $m[1].'-'.$m[2]>='2010-01' && $m[1].'-'.$m[2]<now('Asia/Taipei')->format('Y-m')) return;
        throw new \RuntimeException('II_ZERO_COST_PROVIDER_UNVERIFIED');
    }

    public function status(): array
    {
        return [
            'global_pinned' => 'PUBLIC_PINNED_NO_SUBSCRIPTION',
            'idx_pinned' => 'PUBLIC_PINNED_NO_SUBSCRIPTION',
            'fred' => 'PUBLIC_OFFICIAL_NO_SUBSCRIPTION',
            'sec_companyfacts' => 'PUBLIC_OFFICIAL_NO_SUBSCRIPTION',
            'local' => 'LOCAL_NO_REQUEST',
            'twelve_data' => 'BLOCKED_COST_UNVERIFIED',
            'marketdata' => 'BLOCKED_COST_UNVERIFIED',
            'unknown' => 'BLOCKED_DEFAULT',
        ];
    }
}
