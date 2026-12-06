<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\ExtendedHistoryQueue as Q;
use App\Services\GleifIsinIssuerSource as G;
use App\Services\OpenFigiPairSource as F;
use App\Services\OfficialMarketReferenceArchive as A;
use App\Services\ZeroCostAcquisitionPolicy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IdentityReferenceContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_positive_scopes_only_then_preserve_negative_refresh_and_provider_cost_stop():void{
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-05 12:00:00','UTC'));
        $isin='DE0007164600';$lei='529900D6BF99LW9R2E68';
        $row=['type'=>'lei-records','id'=>$lei,'attributes'=>['lei'=>$lei,'entity'=>['legalName'=>['name'=>'Fixture SAP'],'jurisdiction'=>'DE','status'=>'ACTIVE'],'registration'=>['status'=>'ISSUED']]];
        $make=fn($data)=>json_encode(['meta'=>['pagination'=>['total'=>count($data)]],'data'=>$data,'links'=>['next'=>null]],JSON_THROW_ON_ERROR);
        $positive=$make([$row]);$negative=$make([]);
        $id='AAPL@US:US0378331005';$unmatched='AAPL@XNAS:US0378331005';
        $figi=['figi'=>'BBG000B9XRY4','ticker'=>'AAPL','marketSector'=>'Equity','compositeFIGI'=>'BBG000B9XRY4','shareClassFIGI'=>'BBG001S5N8V8'];
        $match=json_encode([['data'=>[$figi]],['data'=>[$figi]]],JSON_THROW_ON_ERROR);
        $none=json_encode([['warning'=>'No identifier found.'],['warning'=>'No identifier found.']],JSON_THROW_ON_ERROR);
        Http::preventStrayRequests();Http::fake([
            G::url($isin)=>Http::sequence()->push($positive)->push($negative)->push('',402),
            F::URL=>Http::sequence()->push($match)->push($none)->push($match),
        ]);
        $a=app(A::class);$q=app(Q::class);
        $reject=function(callable $fn,string $expected){
            $reason=null;try{$fn();}catch(\InvalidArgumentException $e){$reason=$e->getMessage();}
            self::assertSame($expected,$reason);
        };
        $reject(fn()=>$q->activateVerified($u->id,G::SOURCE,G::RIGHTS,[$isin]),'II_IDENTITY_REFERENCE_PILOT_REQUIRED');
        $reject(fn()=>$q->configure($u->id,F::SOURCE,true,F::RIGHTS),'II_IDENTITY_VERIFIED_ACTIVATION_REQUIRED');
        $reject(fn()=>$q->seed($u->id,G::SOURCE,[$isin]),'II_IDENTITY_VERIFIED_ACTIVATION_REQUIRED');
        Http::assertNothingSent();
        self::assertSame('STORED',$a->acquire($u->id,G::SOURCE,$isin,G::RIGHTS)['status']);
        self::assertSame('STORED',$a->acquire($u->id,F::SOURCE,$id,F::RIGHTS)['status']);
        $reject(fn()=>$a->acquire($u->id,G::SOURCE,$isin,G::RIGHTS,'',true),'II_IDENTITY_REFERENCE_REFRESH_SCOPE');
        $this->travel(1)->days();
        self::assertSame('STORED',$a->acquire($u->id,F::SOURCE,$unmatched,F::RIGHTS)['status']);
        $reject(fn()=>$q->activateVerified($u->id,F::SOURCE,F::RIGHTS,[$id,$unmatched]),'II_IDENTITY_REFERENCE_POSITIVE_PILOT_REQUIRED');
        self::assertSame([], $q->status($u->id,F::SOURCE)['jobs']);
        foreach([[G::SOURCE,$isin,G::RIGHTS,hash('sha256',$positive)],[F::SOURCE,$id,F::RIGHTS,hash('sha256',$match)]] as [$source,$subject,$rights,$sha]){
            $activated=$q->activateVerified($u->id,$source,$rights,[$subject]);
            self::assertSame('VERIFIED_SCOPE_ACTIVATED',$activated['status']);self::assertSame(1,$activated['inserted']);self::assertSame(0,$activated['requests']);
            $reuse=$q->tick($u->id,$source);
            self::assertSame('ALREADY_STORED',$reuse['status']);self::assertSame(0,$reuse['requests']);self::assertSame($sha,$reuse['source_sha256']);
            self::assertSame('2025-04-05 12:00:00',$q->status($u->id,$source)['next_due_at']);
        }
        $reject(fn()=>$a->acquire($u->id,F::SOURCE,$unmatched,F::RIGHTS,'',true),'II_IDENTITY_REFERENCE_REFRESH_SCOPE');
        Http::assertSentCount(3);
        $this->travel(29)->days();
        self::assertSame('IDLE',$q->tick($u->id,G::SOURCE)['status']);
        $this->travel(1)->days();
        self::assertSame('STORED',$q->tick($u->id,G::SOURCE)['status']);
        self::assertSame('STORED',$q->tick($u->id,F::SOURCE)['status']);
        self::assertSame('NO_MATCH_REPORTED',app(G::class)->inspect($u->id,$isin)['status']);
        self::assertSame('CURRENT_ISSUER_RELATION_ONLY',app(G::class)->inspect($u->id,$isin,'2025-04-05')['status']);
        self::assertSame('CURRENT_COMPOSITE_PAIR_CORROBORATED',app(F::class)->inspect($u->id,$id)['status']);
        self::assertSame(2,DB::table('ii_official_market_reference_archives')->where(['source'=>G::SOURCE,'subject'=>$isin])->count());
        $this->travel(30)->days();
        self::assertSame('BLOCKED_COST',$q->tick($u->id,G::SOURCE)['status']);
        self::assertSame('BLOCKED_COST',$q->status($u->id,G::SOURCE)['provider_status']);
        $q->configure($u->id,G::SOURCE,false);
        self::assertSame('BLOCKED_COST',$q->activateVerified($u->id,G::SOURCE,G::RIGHTS,[$isin])['status']);
        self::assertFalse($q->status($u->id,G::SOURCE)['enabled']);
        self::assertSame('NO_MATCH_REPORTED',app(G::class)->inspect($u->id,$isin)['status']);
        self::assertSame(0,app(G::class)->inspect($u->id,$isin)['requests']);
        Http::assertSentCount(6);$this->travelBack();
    }
}
