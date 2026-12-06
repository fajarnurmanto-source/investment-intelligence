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
        $this->get(route('ii.investor',$scope))->assertOk()->assertSee('2330@XTAI')->assertSee('Periksa bukti')->assertSee('ABSTAIN')->assertSee('Daftar kandidat pada halaman ini')->assertViewHas('result',fn($r)=>$r['total']===1&&$r['requests']===0);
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

    public function test_selected_official_event_reaction_is_read_only_version_bound_and_noncausal():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $today=new \DateTimeImmutable('today',new \DateTimeZone('UTC'));
        $day=$today->modify('-8 days');
        $link='https://www.federalreserve.gov/newsevents/fixture.htm';
        $xml='<rss><channel><item><title>Fixture reaction notice</title><link>'.$link.'</link><pubDate>'.$day->setTime(10,0)->format('D, d M Y H:i:s').' GMT</pubDate></item></channel></rss>';
        $this->travelTo(\Carbon\CarbonImmutable::parse($today->modify('-1 day')->format('Y-m-d'),'UTC'));
        Http::preventStrayRequests();
        Http::fake([\App\Services\EconomicEventWarehouse::SOURCES['FED_MONETARY'][0]=>Http::response($xml)]);
        self::assertSame('STORED',app(\App\Services\EconomicEventWarehouse::class)->acquire($u->id,'FED_MONETARY')['status']);
        // Synthetic observations exercise the existing study contract, not actual exchange sessions.
        for($i=0;$i<37;$i++){
            $date=$today->modify('-40 days')->modify('+'.$i.' days')->format('Ymd');$v=100+$i;
            $rows=[['Date'=>$date,'Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>(string)$v,'HighestPrice'=>(string)($v+1),'LowestPrice'=>(string)($v-1),'ClosingPrice'=>(string)$v,'TradeVolume'=>'1000']];
            app(\App\Services\GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($rows,JSON_THROW_ON_ERROR));
        }
        $this->travelBack();
        $key=hash('sha256',$link);
        $notice=app(\App\Services\EconomicEventImpact::class)->notice($u->id,'FED_MONETARY',$key);
        $selection='FED_MONETARY:'.$key.':'.$notice['sha256'];
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Uji perubahan harga di sekitar peristiwa')->assertSee('Periksa perubahan harga')->assertViewHas('detail',fn($d)=>isset($d['reaction_events'][$selection],$d['reaction_sources']['TWSE_DAILY'])&&$d['reaction']===null);
        $this->get(route('ii.investor',$scope+['event'=>$selection,'price_source'=>'TWSE_DAILY']))
            ->assertOk()->assertSee('perubahan harga penutupan teramati')->assertSee('Bukan total return atau abnormal return')
            ->assertViewHas('detail',fn($d)=>$d['reaction']['status']==='RETROSPECTIVE_REACTION_ONLY'
                &&abs($d['reaction']['measurement']['raw_close_change_pct']-100*(135/131-1))<1e-8
                &&$d['reaction']['causal_attribution_verified']===false&&$d['reaction']['predictive_admitted']===false&&$d['reaction']['requests']===0);
        $this->get(route('ii.investor',$scope+['event'=>'FED_MONETARY:'.$key.':'.str_repeat('0',64),'price_source'=>'TWSE_DAILY']))->assertStatus(422);
        $this->get(route('ii.investor',$scope+['event'=>$selection,'price_source'=>'FINMIND']))->assertStatus(422);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        Http::assertSentCount(1);
    }

    public function test_real_dossier_export_is_owner_scoped_read_only_and_hash_checked():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))
            ->assertOk()->assertSee('Unduh dossier riset emiten (JSON)');
        $response=$this->get(route('ii.investor',$scope+['export'=>'dossier']));
        $response->assertOk()->assertHeader('Content-Type','application/json; charset=UTF-8')
            ->assertHeader('Content-Disposition','attachment; filename="II_RESEARCH_2330_XTAI.json"')
            ->assertHeader('Cache-Control','no-store, private')
            ->assertJsonPath('contract','II_LOCAL_RESEARCH_DOSSIER_V1')
            ->assertJsonPath('candidate.identity','2330@XTAI')
            ->assertJsonPath('scope','LOCAL_PERSONAL_RESEARCH_ONLY')
            ->assertJsonPath('snapshot_persisted',false)
            ->assertJsonPath('expected_net_return',null)
            ->assertJsonPath('decision','ABSTAIN')
            ->assertJsonPath('valuation_admitted',false)
            ->assertJsonPath('predictive_admitted',false)
            ->assertJsonPath('model_training_admitted',false)
            ->assertJsonPath('trading_authorized',false)
            ->assertJsonPath('requests',0);
        self::assertSame(hash('sha256',$response->getContent()),$response->headers->get('X-II-Content-SHA256'));
        $report=json_decode($response->getContent(),true,64,JSON_THROW_ON_ERROR);
        self::assertSame(['contract','generated_at_utc','scope','snapshot_persisted','candidate','evidence','limitations','decision','expected_net_return','valuation_admitted','predictive_admitted','model_training_admitted','trading_authorized','requests'],array_keys($report));
        self::assertArrayHasKey('fundamentals',$report['evidence']);
        self::assertArrayHasKey('market_comparison',$report['evidence']);
        self::assertStringNotContainsString($u->email,$response->getContent());
        $this->get(route('ii.investor',['export'=>'dossier']))->assertStatus(422);
        $this->get(route('ii.investor',array_replace($scope,['identity'=>'AAPL@XNAS','export'=>'dossier'])))->assertStatus(422);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->actingAs($other)->get(route('ii.investor',$scope+['export'=>'dossier']))->assertForbidden();
        Http::assertNothingSent();
    }
}
