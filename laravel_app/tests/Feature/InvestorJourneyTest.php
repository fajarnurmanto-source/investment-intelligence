<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InvestorJourneyTest extends TestCase
{
    use RefreshDatabase;

    public function test_owner_discovers_candidate_and_opens_evidence_without_network_or_prediction():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $this->actingAs($u)->get(route('ii.dashboard'))->assertOk()->assertSee('Investor Mode')->assertSee(route('ii.investor'));
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW'];
        $this->get(route('ii.investor',$scope))->assertOk()->assertSee('2330@XTAI')->assertSee('Periksa bukti')->assertSee('ABSTAIN')->assertViewHas('result',fn($r)=>$r['total']===1&&$r['requests']===0);
        $this->get(route('ii.investor',$scope+['identity'=>'2330@XTAI']))->assertOk()->assertSee('Fundamental emiten')->assertSee('Harga historis')->assertSee('Ekonomi dan berita')->assertSee('ABSTAIN')
            ->assertViewHas('detail',fn($d)=>$d['candidate']['identity']==='2330@XTAI'&&$d['expected_net_return']===null&&$d['predictive_admitted']===false&&$d['trading_authorized']===false)
            ->assertHeader('Cache-Control','no-store, private');
        $this->get(route('ii.investor',['q'=>'2330','country_basis'=>'headquarters','country'=>'US']))->assertOk()->assertViewHas('result',fn($r)=>$r['total']===0)->assertSee('Belum ada kandidat');
        $this->get(route('ii.investor',$scope+['identity'=>'AAPL@XNAS']))->assertStatus(422);
        $this->get(route('ii.investor',['country'=>'INVALID']))->assertStatus(422);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->actingAs($other)->get(route('ii.investor'))->assertForbidden();
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        Http::assertNothingSent();
    }
}
