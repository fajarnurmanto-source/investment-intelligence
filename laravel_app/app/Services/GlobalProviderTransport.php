<?php

namespace App\Services;

use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;

/** Read-only transport. Production policy currently denies both endpoints. */
final class GlobalProviderTransport
{
    public const ITICK = 'https://api-free.itick.org/stock/kline';
    public const FINNHUB = 'https://finnhub.io/api/v1/quote';

    public function itickDaily(string $identity, string $region, int $limit, string $token): array
    {
        // Restrict pilot to explicitly mapped instruments; HK provider code is not MIC.
        $mapping = [
            'AAPL@XNAS'=>['US','AAPL'], 'MSFT@XNAS'=>['US','MSFT'],
            'KO@XNYS'=>['US','KO'], '0700@XHKG'=>['HK','700'],
        ];
        $pair = $mapping[$identity] ?? null;
        if (!$pair || $pair[0] !== $region || $limit < 1 || $limit > 250) {
            throw new \InvalidArgumentException('II_GLOBAL_REQUEST_INVALID');
        }
        $raw = $this->get(self::ITICK, ['region'=>$region,'code'=>$pair[1],'kType'=>8,'limit'=>$limit],
            'token', $token);
        $result = app(GlobalDailyPriceReview::class)->normalizeItick($raw,$identity,$region,true);
        if ($result['count'] > $limit) {
            throw new \InvalidArgumentException('II_GLOBAL_RESPONSE_LIMIT');
        }
        return array_replace($result,['source'=>'ITICK_HTTP_RESPONSE','source_url'=>self::ITICK,
            'requested_interval'=>'1day','requested_limit'=>$limit,'acquired_at'=>now('UTC')->toIso8601String()]);
    }

    public function finnhubQuote(string $identity, string $token): array
    {
        $symbols=['AAPL@XNAS'=>'AAPL','MSFT@XNAS'=>'MSFT','KO@XNYS'=>'KO'];
        if (!isset($symbols[$identity])) {
            throw new \InvalidArgumentException('II_GLOBAL_REQUEST_INVALID');
        }
        $raw=$this->get(self::FINNHUB,['symbol'=>$symbols[$identity]],'X-Finnhub-Token',$token);
        $row=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if (!is_array($row) || !is_int($row['t']??null) || $row['t']<946684800 || $row['t']>time()) {
            throw new \InvalidArgumentException('II_GLOBAL_QUOTE_INVALID');
        }
        $prices=[];
        foreach (['c','h','l','o','pc'] as $field) {
            $v=$row[$field]??null;
            if ((!is_int($v)&&!is_float($v)) || !is_finite((float)$v) || $v<=0 || $v>1e12) {
                throw new \InvalidArgumentException('II_GLOBAL_QUOTE_INVALID');
            }
            $prices[$field]=(float)$v;
        }
        if ($prices['h']<max($prices['o'],$prices['c'],$prices['l'])
            || $prices['l']>min($prices['o'],$prices['c'])) {
            throw new \InvalidArgumentException('II_GLOBAL_QUOTE_INVALID');
        }
        return ['identity'=>$identity,'currency'=>'USD','source'=>'FINNHUB_HTTP_RESPONSE',
            'source_url'=>self::FINNHUB,'source_sha256'=>hash('sha256',$raw),'timestamp'=>$row['t'],
            'acquired_at'=>now('UTC')->toIso8601String(),'quote'=>$prices,
            'identity_verified'=>false,'freshness_verified'=>false,'price_adjustment'=>'UNKNOWN',
            'rights_established'=>false,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    private function get(string $url, array $query, string $header, string $token): string
    {
        // Preflight before validating or transmitting credentials. No alternate host or retry.
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url.'?'.http_build_query($query)));
        if (!preg_match('/^[A-Za-z0-9._-]{8,128}$/D',$token) || strtolower($token)==='demo') {
            throw new \InvalidArgumentException('II_GLOBAL_CREDENTIAL_INVALID');
        }
        try {
            $response=Http::acceptJson()->withHeaders([$header=>$token])->connectTimeout(5)->timeout(15)
                ->withOptions(SecOfficialCompanyFactsService::tlsOptions())->get($url,$query);
        } catch (\Throwable) {
            throw new \RuntimeException('II_GLOBAL_TRANSPORT_FAILED');
        }
        if (in_array($response->status(),[401,403],true)) {
            throw new \RuntimeException('II_GLOBAL_ENTITLEMENT_DENIED');
        }
        if ($response->status()===429) {
            throw new \RuntimeException('II_GLOBAL_RATE_LIMITED');
        }
        if ($response->status()!==200 || strlen($response->body())>5*1024*1024
            || !str_contains(strtolower((string)$response->header('Content-Type')),'application/json')) {
            throw new \RuntimeException('II_GLOBAL_RESPONSE_REJECTED');
        }
        return $response->body();
    }
}
