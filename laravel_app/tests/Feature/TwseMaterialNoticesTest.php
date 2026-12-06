<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\ExtendedHistoryQueue;
use App\Services\OfficialMarketReferenceArchive;
use App\Services\TwseMaterialNotices as Notices;
use App\Services\ZeroCostAcquisitionPolicy;
use GuzzleHttp\Psr7\Request;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class TwseMaterialNoticesTest extends TestCase
{
    use RefreshDatabase;

    public function test_source_shape_archive_read_issuer_selection_and_daily_continuity():void
    {
        $u=User::factory()->create(['ii_research_role'=>'analyst']);
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
        $this->travelTo(now('UTC')->subDays(4)->startOfDay()->addHours(8));
        $local=now('Asia/Taipei')->subDay();
        $date=sprintf('%03d%s',$local->year-1911,$local->format('md'));
        $row=['出表日期'=>$date,'發言日期'=>$date,'發言時間'=>'94432','公司代號'=>'2330','公司名稱'=>'Fixture','主旨 '=>"Synthetic material notice\r\nFixture",'符合條款'=>'第51款','事實發生日'=>$date,'說明'=>"Synthetic description\nNo real event claim"];
        $other=array_replace($row,['公司代號'=>'2317','主旨 '=>'Other issuer fixture']);
        $raw=json_encode([$row,$row,$other],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
        $normal=Notices::normalize([$row,$row,$other]);
        self::assertCount(2,$normal);
        self::assertSame('2330@XTAI',$normal[0]['identity']);
        self::assertSame($local->format('Y-m-d').' 09:44:32',$normal[0]['speech_at_taipei']);
        self::assertSame($local->format('Y-m-d').' 01:44:32',$normal[0]['speech_at_utc']);
        foreach([array_replace($row,['發言時間'=>'256000']),array_replace($row,['公司代號'=>'../bad']),array_replace($row,['發言日期'=>'1150231'])] as $bad){
            try{Notices::normalize([$bad]);self::fail('Malformed source row accepted');}
            catch(\RuntimeException $e){self::assertStringStartsWith('II_TWSE_NOTICE_',$e->getMessage());}
        }
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',Notices::URL));
        Http::preventStrayRequests();
        Http::fake([Notices::URL=>Http::sequence()->push($raw)->push('[]')->push('[]')]);
        $archive=app(OfficialMarketReferenceArchive::class);
        $queue=app(ExtendedHistoryQueue::class);
        self::assertFalse($queue->status($u->id,Notices::SOURCE)['enabled']);
        self::assertSame(Notices::URL,OfficialMarketReferenceArchive::spec(Notices::SOURCE,'ALL'));
        self::assertNull($archive->read($u->id,Notices::SOURCE,'ALL'));
        self::assertSame('MISSING',app(Notices::class)->inspect($u->id,'2330@XTAI')['status']);
        try{$archive->acquire($u->id,Notices::SOURCE,'ALL','Unverified source policy reference');self::fail('Wrong connector policy accepted');}
        catch(\InvalidArgumentException $e){self::assertSame('II_TWSE_NOTICE_PILOT_SCOPE',$e->getMessage());}
        Http::assertNothingSent();
        $pilot=$archive->acquire($u->id,Notices::SOURCE,'ALL',Notices::RIGHTS);
        self::assertSame('STORED',$pilot['status']);
        self::assertSame(hash('sha256',$raw),$pilot['source_sha256']);
        self::assertSame(2,$pilot['observations']);
        $inspect=app(Notices::class);
        $r=$inspect->inspect($u->id,'2330@XTAI');
        self::assertSame('SOURCE_REPORTED_ISSUER_NOTICES',$r['status']);
        self::assertSame(1,$r['matched_notices']);
        self::assertSame($pilot['source_sha256'],$r['events'][0]['archive_sha256']);
        self::assertTrue($r['events'][0]['source_reported_identity_match']);
        self::assertFalse($r['historical_identity_verified']);
        self::assertFalse($r['causal_impact_verified']);
        self::assertFalse($r['predictive_admitted']);
        self::assertSame('MISSING',$inspect->inspect($u->id,'2330@XTAI',now('UTC')->toDateString())['status']);
        self::assertSame('NO_MATCH_IN_RECENT_OBSERVED_BATCHES',$inspect->inspect($u->id,'2454@XTAI')['status']);
        self::assertSame('ALREADY_STORED',$archive->acquire($u->id,Notices::SOURCE,'ALL',Notices::RIGHTS)['status']);
        $queue->seed($u->id,Notices::SOURCE);
        $queue->configure($u->id,Notices::SOURCE,true,Notices::RIGHTS);
        self::assertSame(0,$queue->tick($u->id,Notices::SOURCE)['requests']);
        $this->travel(2)->days();
        self::assertSame('STORED',$queue->tick($u->id,Notices::SOURCE)['status']);
        self::assertSame(0,$archive->read($u->id,Notices::SOURCE,'ALL')['observations']);
        $r=$inspect->inspect($u->id,'2330@XTAI');
        self::assertSame(1,$r['matched_notices']);
        self::assertSame($pilot['source_sha256'],$r['events'][0]['archive_sha256']);
        self::assertSame(2,$r['observations_examined']);
        $this->travel(2)->days();
        self::assertSame('STORED',$queue->tick($u->id,Notices::SOURCE)['status']);
        $this->travelBack();
        $scope=['q'=>'2330','country_basis'=>'headquarters','country'=>'TW','identity'=>'2330@XTAI'];
        $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Pengumuman material emiten (TWSE)')->assertSee('Synthetic material notice')->assertDontSee('Other issuer fixture');
        $this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()
            ->assertJsonPath('evidence.issuer_notices.events.0.identity','2330@XTAI')
            ->assertJsonPath('evidence.issuer_notices.events.0.archive_sha256',$pilot['source_sha256'])
            ->assertJsonPath('predictive_admitted',false);
        Http::assertSentCount(3);
        $otherUser=User::factory()->create(['ii_research_role'=>'analyst']);
        $this->expectExceptionMessage('II_TWSE_NOTICE_SCOPE');
        $inspect->inspect($otherUser->id,'2330@XTAI');
    }
}
