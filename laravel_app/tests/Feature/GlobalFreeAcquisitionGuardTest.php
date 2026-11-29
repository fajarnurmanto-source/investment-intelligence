<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\TwseAcquisitionCycle;
use App\Services\TwseDailySource;
use App\Services\PinnedGlobalHistorySource;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalFreeAcquisitionGuardTest extends TestCase
{
    use RefreshDatabase;

    private function owner(): int
    {
        $u=User::factory()->create();
        $u->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        return $u->id;
    }

    public function test_twse_payment_stops_scheduled_requests(): void
    {
        $owner=$this->owner();
        Http::preventStrayRequests();
        Http::fake([TwseDailySource::URL=>Http::response('',402)]);
        $s=app(TwseAcquisitionCycle::class);
        $s->configure($owner,true);
        self::assertSame('BLOCKED_COST',$s->run($owner)['status']);
        self::assertSame(0,$s->run($owner)['requests']);
        Http::assertSentCount(1);
    }

    public function test_twse_quota_defers_retry(): void
    {
        $owner=$this->owner();
        Http::preventStrayRequests();
        Http::fake([TwseDailySource::URL=>Http::response('',429)]);
        $s=app(TwseAcquisitionCycle::class);
        $s->configure($owner,true);
        self::assertSame('WAIT_QUOTA',$s->run($owner)['status']);
        self::assertSame(0,$s->run($owner)['requests']);
        Http::assertSentCount(1);
    }

    public function test_global_screen_stops_paid_provider_after_first_request(): void
    {
        $owner=$this->owner();
        Http::preventStrayRequests();
        Http::fake(['https://raw.githubusercontent.com/*'=>Http::response('',402)]);
        $r=app(PinnedGlobalHistorySource::class)->screen('all',$owner);
        self::assertSame(0,$r['available']);
        self::assertCount(5,$r['unavailable']);
        self::assertSame(1,DB::table('ii_global_archive_receipts')->where('status','BLOCKED_COST')->count());
        Http::assertSentCount(1);
    }
}
