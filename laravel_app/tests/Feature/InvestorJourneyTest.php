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

    public function test_current_economic_context_is_not_issuer_impact_and_corrupt_source_isolated():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
        $published=gmdate('D, d M Y H:i:s',time()-86400).' GMT';
        $fed='<rss><channel><item><title>Fixture policy notice</title><link>https://www.federalreserve.gov/newsevents/pressreleases/fixture.htm</link><pubDate>'.$published.'</pubDate></item></channel></rss>';
        $gv='<rss xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item><title>Fixture global notice</title><link>https://globalvoices.org/2026/12/01/fixture/</link><pubDate>'.$published.'</pubDate><dc:creator>Fixture author</dc:creator></item></channel></rss>';
        $warehouse=app(\App\Services\EconomicEventWarehouse::class);
        Http::preventStrayRequests();Http::fake([
            \App\Services\EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>Http::response($fed),
            \App\Services\EconomicEventWarehouse::SOURCES['GLOBAL_VOICES'][0]=>Http::response($gv),
        ]);
        foreach(['FED_MONETARY','GLOBAL_VOICES'] as $provider)self::assertSame('STORED',$warehouse->acquire($u->id,$provider)['status']);
        Http::assertSentCount(2);
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()
            ->assertSeeInOrder(['1. Tentukan ruang lingkup','2. Kandidat untuk diteliti','3. Periksa bukti kandidat'])
            ->assertSee('Fixture policy notice')->assertSee('Fixture global notice')->assertSee('Fixture author')
            ->assertSee('Konteks internasional')->assertSee('ABSTAIN')
            ->assertViewHas('detail',fn($d)=>$d['economic']['headquarters_country']==='TW'&&$d['economic']['issuer_link_verified']===false&&$d['economic']['causal_impact_verified']===false&&$d['economic']['requests']===0);
        DB::table('ii_economic_event_versions')->where(['user_id'=>$u->id,'provider'=>'FED_MONETARY'])->update(['payload'=>'{}']);
        $this->get(route('ii.investor',$scope))->assertOk()->assertDontSee('Fixture policy notice')->assertSee('Fixture global notice')->assertSee('Sebagian sumber perlu diperiksa');
        Http::assertSentCount(2);
    }
}
