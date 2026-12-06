<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\InvestorCaseMonitorContinuity;
use App\Services\InvestorResearchCases;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class InvestorCaseMonitorContinuityTest extends TestCase
{
    use RefreshDatabase;

    public function test_opt_in_scheduler_daily_bound_history_and_case_isolation():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();Http::fake();
        $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->post(route('ii.investor.save-case'),$scope+['title'=>'First case'])->assertRedirect();
        $this->travel(1)->seconds();
        $this->post(route('ii.investor.save-case'),$scope+['title'=>'Second case'])->assertRedirect();
        $cases=app(InvestorResearchCases::class);
        $rows=array_reverse($cases->list($u->id));
        $first=$rows[0]->id;$second=$rows[1]->id;
        $original=$cases->read($u->id,$first);
        $s=app(InvestorCaseMonitorContinuity::class);
        self::assertFalse($s->status($u->id)['enabled']);
        self::assertSame('DISABLED',$s->tick($u->id)['status']);
        $this->artisan('ii:case-monitor scheduled')->assertExitCode(0);
        self::assertDatabaseCount('ii_case_monitor_checks',0);
        self::assertTrue($s->configure($u->id,true)['enabled']);
        $r=$s->tick($u->id);
        self::assertContains($r['status'],['CHECKED','CHECKED_WITH_REVIEW']);
        self::assertSame($first,$r['case_id']);
        self::assertSame(0,$r['requests']);
        $history=$s->history($u->id,$first);
        self::assertCount(1,$history);
        self::assertSame($r['report_sha256'],$history[0]['report_sha256']);
        self::assertSame($original['sha256'],$history[0]['report']['saved_sha256']);
        $this->artisan('ii:case-monitor scheduled')->assertExitCode(0);
        self::assertSame('SCHEDULED_COMMAND',$s->history($u->id,$second)[0]['entrypoint']);
        self::assertSame('IDLE',$s->tick($u->id)['status']);
        self::assertSame(2,$s->status($u->id)['checked_today']);
        $this->get(route('ii.real-cases.show',['id'=>$first]))->assertOk()->assertSee('Riwayat pemantauan terjadwal')->assertSee($r['report_sha256']);
        self::assertSame($original['body'],$this->get(route('ii.real-cases.download',['id'=>$first]))->assertOk()->getContent());
        $this->travel(1)->days();
        DB::table('ii_real_research_cases')->where('id',$first)->update(['content'=>'{}']);
        self::assertSame('REVIEW_REQUIRED',$s->tick($u->id)['status']);
        self::assertSame($second,$s->tick($u->id)['case_id']);
        self::assertSame(2,$s->status($u->id)['checked_today']);
        DB::table('ii_real_research_cases')->where('id',$first)->update(['content'=>$original['body']]);
        self::assertSame('REVIEW_REQUIRED',$s->history($u->id,$first)[0]['status']);
        self::assertNull($s->history($u->id,$first)[0]['report']);
        self::assertFalse($s->configure($u->id,false)['enabled']);
        self::assertDatabaseCount('ii_case_monitor_checks',4);
        self::assertSame($original['body'],$cases->read($u->id,$first)['body']);
        DB::table('ii_case_monitor_checks')->where('case_id',$first)->where('status','!=','REVIEW_REQUIRED')->update(['content'=>'{}']);
        try{$s->history($u->id,$first);self::fail('Corrupt receipt displayed');}
        catch(\RuntimeException $e){self::assertSame('II_CASE_MONITOR_RECEIPT_INTEGRITY',$e->getMessage());}
        $this->get(route('ii.real-cases.show',['id'=>$first]))->assertOk()->assertSee('Riwayat belum dapat diperiksa');
        $other=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->actingAs($other)->get(route('ii.real-cases.show',['id'=>$first]))->assertForbidden();
        Http::assertNothingSent();
        self::assertDatabaseCount('ii_pit_feature_snapshots',0);
        self::assertDatabaseCount('ii_shadow_decision_events',0);
    }
}
