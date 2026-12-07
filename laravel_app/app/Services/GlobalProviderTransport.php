<?php

namespace App\Services;

use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;

/** Shared bounded public read transport; credential-based pilot methods remain blocked by production policy. */
final class GlobalProviderTransport
{
    public const ITICK = 'https://api-free.itick.org/stock/kline';
    public const FINNHUB = 'https://finnhub.io/api/v1/quote';

    /** Reuse Laravel HTTP + existing TLS and allowlist. No retries or redirects here:
     * the durable owner/source queue owns retry policy. Returns original bytes only. */
    public function publicBytes(string $url, int $maxBytes, array $headers = []): string
    {
        if ($maxBytes < 1 || $maxBytes > 20 * 1024 * 1024) {
            throw new \InvalidArgumentException('II_PUBLIC_TRANSPORT_BOUND');
        }
        foreach ($headers as $name => $value) {
            if (!in_array($name, ['Accept', 'User-Agent'], true) || !is_string($value)
                || strlen($value)>512 || preg_match('/[\x00-\x1f\x7f]/', $value)) {
                throw new \InvalidArgumentException('II_PUBLIC_TRANSPORT_HEADER');
            }
        }
        // Guard before invoking HTTP, and again on the actual outgoing request.
        $policy=app(ZeroCostAcquisitionPolicy::class);
        $policy->assertAllowed(new Request('GET', $url, $headers));
        $response=Http::withHeaders($headers)->withRequestMiddleware(function ($request) use ($policy) {
            $policy->assertAllowed($request);
            return $request;
        })->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(), [
            'allow_redirects'=>false, 'stream'=>true, 'read_timeout'=>15,
        ]))->connectTimeout(10)->timeout(45)->get($url);
        return $this->readPublicResponse($response,$maxBytes);
    }

    /** Exact read-only mapping POST; distinct from arbitrary public GET and
     * owner-approved cloud calls. The body is generated from public codes. */
    public function publicOpenFigiPair(string $subject):string
    {
        $body=OpenFigiPairSource::spec($subject)['body'];
        $headers=['Accept'=>'application/json','Content-Type'=>'application/json'];
        $policy=app(ZeroCostAcquisitionPolicy::class);
        $policy->assertAllowed(new Request('POST',OpenFigiPairSource::URL,$headers,$body));
        $response=Http::withHeaders($headers)->withRequestMiddleware(function($request)use($policy){
            $policy->assertAllowed($request);return $request;
        })->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),[
            'allow_redirects'=>false,'stream'=>true,'read_timeout'=>15,
        ]))->connectTimeout(10)->timeout(45)->withBody($body,'application/json')->post(OpenFigiPairSource::URL);
        return $this->readPublicResponse($response,OpenFigiPairSource::MAX_BYTES);
    }
    /** Shared bounded reader for already policy-checked public HTTP responses.
     * Closes the body even on rejection or read failure. */
    public function readPublicResponse(\Illuminate\Http\Client\Response $response,int $maxBytes):string
    {
        $body=$response->toPsrResponse()->getBody();
        try {
            if($maxBytes<1||$maxBytes>20*1024*1024)throw new \InvalidArgumentException('II_PUBLIC_TRANSPORT_BOUND');
            if ($response->status()!==200) {
                $code=$response->status();
                $reason=match(true){
                    $code===402=>'BLOCKED_COST',
                    $code===429=>'WAIT_QUOTA',
                    in_array($code,[401,403],true)=>'ACCESS_DENIED',
                    default=>'II_PUBLIC_TRANSPORT_HTTP',
                };
                // Preserve the established reason contract, attach only numeric
                // status. Never log Location, body, cookies or provider headers.
                throw new \RuntimeException($reason,$code);
            }
            $length=$response->header('Content-Length');
            if (is_string($length) && ctype_digit($length) && (float)$length>$maxBytes) {
                throw new \RuntimeException('II_PUBLIC_TRANSPORT_SIZE');
            }
            $raw='';
            $deadline=hrtime(true)+45_000_000_000;
            while (!$body->eof()) {
                if (hrtime(true)>$deadline) throw new \RuntimeException('II_PUBLIC_TRANSPORT_TIMEOUT');
                $part=$body->read(min(65536,$maxBytes+1-strlen($raw)));
                if ($part==='' && !$body->eof()) throw new \RuntimeException('II_PUBLIC_TRANSPORT_READ');
                $raw.=$part;
                if (strlen($raw)>$maxBytes) throw new \RuntimeException('II_PUBLIC_TRANSPORT_SIZE');
            }
            if ($raw==='') throw new \RuntimeException('II_PUBLIC_TRANSPORT_EMPTY');
            return $raw;
        } finally {
            $body->close();
        }
    }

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
