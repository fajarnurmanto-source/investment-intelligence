<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\GleifIsinIssuerSource as G;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\HistoricalMarketReferenceEvidence;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GleifIsinIssuerSourceTest extends TestCase
{
    use RefreshDatabase;
    public function test_exact_current_issuer_relation_retains_cutoff_and_does_not_promote_alias():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $isin='US0378331005';$lei='HWUPKR0MPOU8FGXBT394';
        self::assertTrue(G::isinValid($isin));self::assertTrue(G::leiValid($lei));
        $row=['type'=>'lei-records','id'=>$lei,'attributes'=>['lei'=>$lei,'entity'=>['legalName'=>['name'=>'Fixture Apple'],'jurisdiction'=>'US-CA','status'=>'ACTIVE'],'registration'=>['status'=>'ISSUED']]];
        $make=fn($data)=>json_encode(['meta'=>['pagination'=>['total'=>count($data)]],'data'=>$data,'links'=>['next'=>null]],JSON_THROW_ON_ERROR);
        $raw=$make([$row]);$url=G::url($isin);
        Http::preventStrayRequests();Http::fake([$url=>Http::response($raw)]);
        $a=app(OfficialMarketReferenceArchive::class);$g=app(G::class);
        self::assertSame('STORED',$a->acquire($u->id,G::SOURCE,$isin,G::RIGHTS)['status']);
        self::assertSame('NO_LOCAL_MAPPING',$g->inspect($u->id,$isin,'2025-03-05')['status']);
        self::assertSame(0,$a->acquire($u->id,G::SOURCE,$isin,G::RIGHTS)['requests']);
        $this->travel(1)->days();
        $r=$g->inspect($u->id,$isin,'2025-03-06');
        self::assertSame('CURRENT_ISSUER_RELATION_ONLY',$r['status']);
        self::assertSame($lei,$r['rows'][0]['lei']);self::assertSame(hash('sha256',$raw),$r['source_sha256']);
        self::assertFalse($r['historical_identity_verified']);
        $h=app(UnifiedHistoricalMarketData::class);
        self::assertNull($h->read($u->id,'AAPL@XNAS','2025-03-01','2025-03-02','2025-03-06')['isin_issuer_evidence']);
        $p=['from'=>'2025-03-01','to'=>'2025-03-02','source_url'=>'https://example.test/reference','rights_confirmed'=>true,'coverage_attested'=>true,'kind'=>'security_identity','subject'=>'AAPL@XNAS','rows'=>[['identity'=>'AAPL@XNAS','security_id'=>'ISIN:'.$isin,'issuer_id'=>'LEI:529900W18LQJJN6SJ336','listing_status'=>'LISTED']]];
        app(HistoricalMarketReferenceEvidence::class)->import($u->id,json_encode($p,JSON_THROW_ON_ERROR));
        $this->travel(1)->days();
        $r=$h->read($u->id,'AAPL@XNAS','2025-03-01','2025-03-02','2025-03-07');
        self::assertSame('ATTESTED_ISSUER_DISAGREEMENT',$r['isin_issuer_evidence']['status']);
        self::assertFalse($r['security_context']['historical_identity_verified']);
        self::assertFalse($r['predictive_admitted']);
        $policy=app(ZeroCostAcquisitionPolicy::class);$policy->assertAllowed(new Request('GET',$url));
        foreach([$url.'&page=2',str_replace($isin,'US0378331006',$url),str_replace('https://','http://',$url)] as $bad){
            try{$policy->assertAllowed(new Request('GET',$bad));self::fail('Unexpected allow');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_ZERO_COST_',$e->getMessage());}
        }
        foreach([[$row,$row],[array_replace($row,['id'=>'HWUPKR0MPOU8FGXBT395'])]] as $bad){
            try{G::normalize($isin,json_decode($make($bad),true));self::fail('Invalid mapping');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_GLEIF_',$e->getMessage());}
        }
        $partial=json_decode($raw,true);$partial['meta']['pagination']['total']=2;
        try{G::normalize($isin,$partial);self::fail('Partial page accepted');}catch(\RuntimeException $e){self::assertSame('II_GLEIF_RESPONSE_SCOPE',$e->getMessage());}
        self::assertSame([],G::normalize($isin,json_decode($make([]),true)));
        self::assertTrue(G::requiresReview(['status'=>'AMBIGUOUS_ISSUER_RELATION']));
        self::assertFalse(G::requiresReview(['status'=>'NO_MATCH_REPORTED']));
        self::assertFalse(G::requiresReview(null));
        Http::assertSentCount(1);$this->travelBack();
    }
}
