<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\GlobalArchiveCycle;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class GlobalArchiveCycleTest extends TestCase
{
    use RefreshDatabase;

    public function test_cycle_denies_by_default_and_backs_off_failed_sources(): void
    {
        $owner=User::factory()->create();
        $owner->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$owner->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();
        Http::fake(['https://raw.githubusercontent.com/*'=>fn()=>Http::response('',503)]);
        $s=app(GlobalArchiveCycle::class);
        self::assertSame('DISABLED',$s->run($owner->id)['status']);
        Http::assertNothingSent();
        $s->configure($owner->id,true,'CI synthetic authorization');
        $r=$s->run($owner->id);
        self::assertSame(5,$r['requests']);
        self::assertSame(5,$r['failed']);
        self::assertSame(5,DB::table('ii_global_archive_receipts')->where('status','RETRY')->count());
        self::assertSame(0,$s->run($owner->id)['requests']);
        Http::assertSentCount(5);
        $s->configure($owner->id,false);
        self::assertSame('DISABLED',$s->run($owner->id)['status']);
    }
    public function test_payment_required_stops_provider_without_retry(): void
    {
        $owner=User::factory()->create();
        $owner->forceFill(['ii_research_role'=>'analyst'])->save();
        DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$owner->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
        Http::preventStrayRequests();
        Http::fake(['https://raw.githubusercontent.com/*'=>fn()=>Http::response('',402)]);
        $s=app(GlobalArchiveCycle::class);
        $s->configure($owner->id,true,'CI synthetic authorization');
        self::assertSame('BLOCKED_COST',$s->run($owner->id)['status']);
        self::assertSame(1,DB::table('ii_global_archive_receipts')->where('status','BLOCKED_COST')->count());
        self::assertSame(0,$s->run($owner->id)['requests']);
        Http::assertSentCount(1);
        self::assertSame(0,DB::table('ii_global_history_prices')->count());
    }
}
