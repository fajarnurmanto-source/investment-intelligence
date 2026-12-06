<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\OpenFigiPairSource as F;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class OpenFigiPairSourceTest extends TestCase
{
    use RefreshDatabase;
    public function test_exact_pair_and_cutoff_no_historical_promotion_and_strict_post():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $id='AAPL@XNAS:US0378331005';$figi='BBG000B9XRY4';$body=F::spec($id)['body'];
        self::assertTrue(F::figiValid($figi));self::assertFalse(F::figiValid('BBG000B9XRY5'));
        $row=['figi'=>$figi,'ticker'=>'AAPL','marketSector'=>'Equity','shareClassFIGI'=>'BBG001S5N8V8','compositeFIGI'=>$figi];
        $raw=json_encode([['data'=>[$row]],['data'=>[$row]]],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([F::URL=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);$f=app(F::class);
        self::assertSame('STORED',$a->acquire($u->id,F::SOURCE,$id,F::RIGHTS)['status']);
        Http::assertSent(fn($r)=>$r->method()==='POST'&&$r->url()===F::URL&&$r->body()===$body&&!$r->hasHeader('X-OPENFIGI-APIKEY'));
        self::assertSame('NO_LOCAL_MAPPING',$f->inspect($u->id,$id,'2025-03-05')['status']);
        $this->travel(1)->days();
        $r=$f->inspect($u->id,$id,'2025-03-06');
        self::assertSame('CURRENT_PAIR_CORROBORATED',$r['status']);self::assertSame([$figi],$r['shared_figis']);
        self::assertSame(hash('sha256',$raw),$r['source_sha256']);self::assertSame(hash('sha256',$body),$r['request_sha256']);
        self::assertFalse($r['historical_identity_verified']);self::assertFalse($r['predictive_admitted']);
        self::assertSame(0,$a->acquire($u->id,F::SOURCE,$id,F::RIGHTS)['requests']);
        $p=app(ZeroCostAcquisitionPolicy::class);$headers=['Content-Type'=>'application/json'];
        $p->assertAllowed(new Request('POST',F::URL,$headers,$body));
        foreach([
            new Request('POST',F::URL.'?x=1',$headers,$body),
            new Request('POST',F::URL,$headers+['X-OPENFIGI-APIKEY'=>'secret'],$body),
            new Request('POST',F::URL,$headers,str_replace('"XNAS"','"XNYS"',$body)),
            new Request('POST',F::URL,$headers,str_replace('"TICKER"','"ID_CUSIP"',$body)),
            new Request('GET',F::URL),
        ] as $bad){
            // The shared MIC mutation must alter only one of the two jobs.
            if((string)$bad->getBody()===str_replace('"XNAS"','"XNYS"',$body)){
                $changed=preg_replace('/"XNAS"/','"XNYS"',$body,1);
                $bad=new Request('POST',F::URL,$headers,$changed);
            }
            try{$p->assertAllowed($bad);self::fail('Unbounded request allowed');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_ZERO_COST_',$e->getMessage());}
        }
        self::assertSame([],F::normalize($id,[['warning'=>'No identifier found.'],['warning'=>'No identifier found.']]));
        foreach([[['error'=>'Internal error'],['data'=>[$row]]],[['data'=>[$row,$row]],['data'=>[$row]]]] as $bad){
            try{F::normalize($id,$bad);self::fail('Invalid response accepted');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_OPENFIGI_',$e->getMessage());}
        }
        Http::assertSentCount(1);$this->travelBack();
    }

    public function test_composite_scope_is_separate_from_mic_and_never_promotes_listing():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $mic='AAPL@XNAS:US0378331005';$composite='AAPL@US:US0378331005';
        $row=['figi'=>'BBG000B9XRY4','ticker'=>'AAPL','marketSector'=>'Equity','shareClassFIGI'=>'BBG001S5N8V8','compositeFIGI'=>'BBG000B9XRY4'];
        $none=json_encode([['warning'=>'No identifier found.'],['warning'=>'No identifier found.']],JSON_THROW_ON_ERROR);
        $yes=json_encode([['data'=>[$row]],['data'=>[$row]]],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();
        Http::fake([F::URL=>Http::sequence()->push($none)->push($yes)]);
        $a=app(OfficialMarketReferenceArchive::class);$f=app(F::class);
        self::assertSame('STORED',$a->acquire($u->id,F::SOURCE,$mic,F::RIGHTS)['status']);
        self::assertSame('COOLDOWN',$a->acquire($u->id,F::SOURCE,$composite,F::RIGHTS)['status']);
        $this->travel(1)->days();
        self::assertSame('STORED',$a->acquire($u->id,F::SOURCE,$composite,F::RIGHTS)['status']);
        $before=$f->inspect($u->id,$composite,'2025-03-06');
        self::assertSame('NO_LOCAL_MAPPING',$before['status']);
        $r=$f->inspect($u->id,$composite);
        self::assertSame('CURRENT_COMPOSITE_PAIR_CORROBORATED',$r['status']);
        self::assertSame('US_COMPOSITE_EXCHANGE_CODE',$r['query_scope']);
        self::assertNull($r['identity']);self::assertNull($r['mic']);
        self::assertSame('US',$r['composite_code']);self::assertFalse($r['historical_identity_verified']);self::assertFalse($r['listing_interval_verified']);
        self::assertSame(1,$r['ticker_candidate_count']);self::assertSame(1,$r['isin_candidate_count']);
        self::assertSame('CANDIDATES_REPORTED',$r['ticker_lookup_status']);
        self::assertSame(hash('sha256',$yes),$r['source_sha256']);
        $old=$f->inspect($u->id,$mic);
        self::assertSame('NO_MATCH_REPORTED',$old['status']);
        self::assertSame('NO_MATCH_REPORTED',$old['ticker_lookup_status']);
        self::assertSame(0,$old['isin_candidate_count']);
        self::assertSame(hash('sha256',$none),$old['source_sha256']);
        self::assertNotSame($old['request_sha256'],$r['request_sha256']);
        $mapping=['security_id'=>'ISIN:US0378331005'];
        self::assertSame($old,$f->forMapping($u->id,'AAPL@XNAS',$mapping));
        self::assertSame($r,$f->compositeForMapping($u->id,'AAPL@XNAS',$mapping));
        self::assertNull($f->compositeForMapping($u->id,'AAPL@XTAI',$mapping));
        self::assertTrue(F::requiresReview(['query_scope'=>'EXACT_MIC','status'=>'DISJOINT_FIGI_CANDIDATES']));
        self::assertTrue(F::requiresReview(['query_scope'=>'EXACT_MIC','status'=>'AMBIGUOUS_FIGI_CANDIDATES']));
        self::assertFalse(F::requiresReview(['query_scope'=>'EXACT_MIC','status'=>'NO_MATCH_REPORTED']));
        self::assertFalse(F::requiresReview(['query_scope'=>'US_COMPOSITE_EXCHANGE_CODE','status'=>'DISJOINT_FIGI_CANDIDATES']));
        $policy=app(ZeroCostAcquisitionPolicy::class);$headers=['Content-Type'=>'application/json'];$body=F::spec($composite)['body'];
        $policy->assertAllowed(new Request('POST',F::URL,$headers,$body));
        foreach([str_replace('"US"','"JP"',$body),preg_replace('/"US"/','"JP"',$body,1),str_replace('"exchCode":"US"','"exchCode":"US","micCode":"XNAS"',$body)] as $bad){
            try{$policy->assertAllowed(new Request('POST',F::URL,$headers,$bad));self::fail('Unbounded composite request allowed');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_ZERO_COST_',$e->getMessage());}
        }
        self::assertSame(0,$a->acquire($u->id,F::SOURCE,$mic,F::RIGHTS)['requests']);
        Http::assertSentCount(2);$this->travelBack();
    }
}
