<?php
namespace Tests\Feature;
use App\Services\GlobalProviderTransport;
use App\Services\FreeResearchSourceRegistry;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class PublicAcquisitionTransportTest extends TestCase
{
    protected function setUp():void{
        parent::setUp();
        // Parent intentionally stubs the policy for historical connector fixture tests.
        // Transport/security contracts must exercise the real production policy.
        $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
    }
    private const URL='https://fred.stlouisfed.org/graph/fredgraph.csv?id=CPIAUCSL';
    public function test_original_bytes_are_returned():void{
        Http::preventStrayRequests();
        Http::fake([self::URL=>Http::response("date,value\n2025-01-01,10\n",200)]);
        $this->assertSame("date,value\n2025-01-01,10\n",app(GlobalProviderTransport::class)->publicBytes(self::URL,100));
        Http::assertSentCount(1);
    }
    public function test_unknown_url_is_rejected_before_http():void{
        Http::fake();
        try{
            app(GlobalProviderTransport::class)->publicBytes('https://example.com/data.csv',100);
            $this->fail('Expected deny');
        }catch(\RuntimeException $e){$this->assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
        Http::assertNothingSent();
    }
    public function test_statuses_remain_distinguishable():void{
        Http::fake([self::URL=>Http::sequence()->push('',402)->push('',429)->push('',403)->push('',302)]);
        foreach([402=>'BLOCKED_COST',429=>'WAIT_QUOTA',403=>'ACCESS_DENIED',302=>'II_PUBLIC_TRANSPORT_HTTP'] as $code=>$expected){
            try{app(GlobalProviderTransport::class)->publicBytes(self::URL,100);$this->fail('Expected failure');}
            catch(\RuntimeException $e){$this->assertSame($expected,$e->getMessage());$this->assertSame($code,$e->getCode());}
        }
        Http::assertSentCount(4);
    }
    public function test_oversize_and_secret_headers_are_rejected():void{
        Http::fake([self::URL=>Http::response('12345',200)]);
        try{app(GlobalProviderTransport::class)->publicBytes(self::URL,4);$this->fail('Expected size failure');}
        catch(\RuntimeException $e){$this->assertSame('II_PUBLIC_TRANSPORT_SIZE',$e->getMessage());}
        try{app(GlobalProviderTransport::class)->publicBytes(self::URL,10,['Authorization'=>'Bearer dummy']);$this->fail('Expected header failure');}
        catch(\InvalidArgumentException $e){$this->assertSame('II_PUBLIC_TRANSPORT_HEADER',$e->getMessage());}
    }
    public function test_source_registry_prefers_local_and_does_not_equate_no_account_with_quota_free():void{
        $r=app(FreeResearchSourceRegistry::class);
        $this->assertSame('twse_local',$r->eligible('XTAI','daily_snapshot')[0]['id']);
        $this->assertSame('UNKNOWN',$r->eligible('XTAI','daily_snapshot')[1]['quota_class']);
        $this->assertLessThan(FreeResearchSourceRegistry::quotaRank('FREE_METERED'),FreeResearchSourceRegistry::quotaRank('NO_METERED_QUOTA'));
    }
}
