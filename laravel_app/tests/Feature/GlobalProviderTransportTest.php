<?php

namespace Tests\Feature;

use App\Services\GlobalProviderTransport;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalProviderTransportTest extends TestCase
{
    public function test_production_gate_blocks_both_providers_before_http(): void
    {
        Http::fake();
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy);
        $service=app(GlobalProviderTransport::class);
        $calls=[
            fn()=> $service->itickDaily('AAPL@XNAS','US',20,'fixture-token'),
            fn()=> $service->finnhubQuote('AAPL@XNAS','fixture-token'),
        ];
        foreach ($calls as $call) {
            try {
                $call();
                $this->fail('Production cost gate did not reject');
            } catch (\RuntimeException $e) {
                $this->assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());
            }
        }
        Http::assertNothingSent();
    }

    public function test_itick_daily_request_and_review_contract(): void
    {
        Http::fake([GlobalProviderTransport::ITICK.'*'=>Http::response(['code'=>0,'data'=>[
            ['t'=>1735938000000,'o'=>100,'h'=>110,'l'=>90,'c'=>105,'v'=>1000],
        ]],200,['Content-Type'=>'application/json'])]);
        $r=app(GlobalProviderTransport::class)->itickDaily('0700@XHKG','HK',20,'fixture-token');
        $this->assertSame('ITICK_HTTP_RESPONSE',$r['source']);
        $this->assertSame('HKD',$r['currency']);
        $this->assertSame(1,$r['count']);
        $this->assertFalse($r['admitted']);
        $this->assertFalse($r['stored']);
        Http::assertSent(fn(Request $request)=>str_starts_with($request->url(),GlobalProviderTransport::ITICK.'?')
            && $request->hasHeader('token','fixture-token')
            && str_contains($request->url(),'region=HK')
            && str_contains($request->url(),'code=700')
            && str_contains($request->url(),'kType=8')
            && str_contains($request->url(),'limit=20')
            && !str_contains($request->url(),'fixture-token'));
        Http::assertSentCount(1);
    }

    public function test_finnhub_quote_preserves_unverified_identity_and_freshness(): void
    {
        Http::fake([GlobalProviderTransport::FINNHUB.'*'=>Http::response(
            ['c'=>105,'h'=>110,'l'=>90,'o'=>100,'pc'=>99,'t'=>1735938000],
            200,['Content-Type'=>'application/json'])]);
        $r=app(GlobalProviderTransport::class)->finnhubQuote('MSFT@XNAS','fixture-token');
        $this->assertSame(105.0,$r['quote']['c']);
        $this->assertFalse($r['identity_verified']);
        $this->assertFalse($r['freshness_verified']);
        $this->assertFalse($r['trading_authorized']);
        Http::assertSent(fn(Request $request)=>$request->url()===GlobalProviderTransport::FINNHUB.'?symbol=MSFT'
            && $request->hasHeader('X-Finnhub-Token','fixture-token'));
        Http::assertSentCount(1);
    }

    public function test_rate_limit_does_not_retry(): void
    {
        Http::fake([GlobalProviderTransport::FINNHUB.'*'=>Http::response([],429)]);
        try {
            app(GlobalProviderTransport::class)->finnhubQuote('AAPL@XNAS','fixture-token');
            $this->fail('Expected rate limit');
        } catch (\RuntimeException $e) {
            $this->assertSame('II_GLOBAL_RATE_LIMITED',$e->getMessage());
        }
        Http::assertSentCount(1);
    }

    public function test_invalid_identity_stops_before_network(): void
    {
        Http::fake();
        try {
            app(GlobalProviderTransport::class)->itickDaily('AAPL@XNAS','HK',20,'fixture-token');
            $this->fail('Expected identity error');
        } catch (\InvalidArgumentException $e) {
            $this->assertSame('II_GLOBAL_REQUEST_INVALID',$e->getMessage());
        }
        Http::assertNothingSent();
    }
}
