<?php
namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InvestorResearchCasesTest extends TestCase
{
    use RefreshDatabase;

    public function test_save_reopen_download_exact_bytes_and_owner_boundary():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Simpan sebagai kasus riset');
        self::assertDatabaseCount('ii_real_research_cases',0);
        $this->get(route('ii.real-cases.index'))->assertOk()->assertSee('Belum ada kasus emiten nyata');
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'Riset TSMC','thesis'=>'Periksa margin dan harga <b>historis</b>','report'=>['decision'=>'BUY']])->assertRedirect();
        self::assertDatabaseCount('ii_real_research_cases',1);
        $row=DB::table('ii_real_research_cases')->first();
        $report=json_decode($row->content,true,64,JSON_THROW_ON_ERROR);
        self::assertSame($row->content_sha256,hash('sha256',$row->content));
        self::assertTrue($report['snapshot_persisted']);
        self::assertSame('2330@XTAI',$report['candidate']['identity']);
        self::assertSame('ABSTAIN',$report['decision']);
        self::assertFalse($report['predictive_admitted']);
        self::assertFalse($report['trading_authorized']);
        self::assertSame('Periksa margin dan harga <b>historis</b>',$report['case']['thesis']);
        $this->travel(2)->days();
        $this->get(route('ii.real-cases.index'))->assertOk()->assertSee('Riset TSMC');
        $this->get(route('ii.real-cases.show',['id'=>$row->id]))->assertOk()->assertSee('Riset TSMC')->assertSee('Periksa margin dan harga <b>historis</b>')->assertDontSee('<b>historis</b>',false)->assertSee('Unduh dossier tersimpan');
        $d=$this->get(route('ii.real-cases.download',['id'=>$row->id]))->assertOk()->assertHeader('Content-Disposition','attachment; filename="II_CASE_'.$row->id.'.json"')->assertHeader('X-II-Content-SHA256',$row->content_sha256);
        self::assertSame($row->content,$d->getContent());
        $this->get(route('ii.cases.index'))->assertOk()->assertSee('Kasus riset emiten nyata')->assertSee('MODE DEMO SINTETIS');
        $this->get(route('ii.workspace'))->assertOk()->assertSee('Buka kasus riset emiten nyata tersimpan');
        $this->post(route('ii.investor.save-case'),array_replace($scope,['identity'=>'AAPL@XNAS','title'=>'Tidak valid']))->assertStatus(422);
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'','thesis'=>'Pertanyaan tetap tersimpan di formulir'])
            ->assertStatus(422)->assertSee('Simpan sebagai kasus riset')->assertSee('Judul penelitian wajib diisi.')
            ->assertSee('Pertanyaan tetap tersimpan di formulir')
            ->assertViewHas('caseErrors',fn($bag)=>$bag instanceof \Illuminate\Support\MessageBag&&$bag->has('title'))
            ->assertViewHas('detail',fn($d)=>$d['candidate']['identity']==='2330@XTAI');
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'Judul sah','thesis'=>str_repeat('x',1001)])
            ->assertStatus(422)->assertSee('Hipotesis maksimal 1000 karakter.')
            ->assertViewHas('caseErrors',fn($bag)=>$bag->has('thesis'));
        $this->get(route('ii.investor',$scope))->assertOk()->assertViewHas('caseErrors',fn($bag)=>$bag->isEmpty());
        self::assertDatabaseCount('ii_real_research_cases',1);
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->actingAs($other)->get(route('ii.real-cases.index'))->assertForbidden();
        $this->get(route('ii.real-cases.show',['id'=>$row->id]))->assertForbidden();
        $this->get(route('ii.real-cases.download',['id'=>$row->id]))->assertForbidden();
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'Tidak berhak'])->assertForbidden();
        $this->actingAs($u);
        DB::table('ii_real_research_cases')->where('id',$row->id)->update(['content'=>'{}']);
        $this->get(route('ii.real-cases.show',['id'=>$row->id]))->assertStatus(409);
        $this->get(route('ii.real-cases.download',['id'=>$row->id]))->assertStatus(409);
        Http::assertNothingSent();
    }
}
