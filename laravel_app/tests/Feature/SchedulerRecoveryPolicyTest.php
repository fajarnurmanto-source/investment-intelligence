<?php
namespace Tests\Feature;

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class SchedulerRecoveryPolicyTest extends TestCase
{
    use RefreshDatabase;

    public function test_bounded_single_request_tasks_keep_overlap_protection_and_original_cadence():void
    {
        Http::preventStrayRequests();Http::fake();
        $expected=[
            'ii:twse-bulk scheduled'=>'* * * * *',
            'ii:twse-cycle scheduled'=>'0,30 * * * *',
            'ii:economic-continuity scheduled'=>'*/5 * * * *',
            'ii:news-discovery scheduled'=>'0 * * * *',
        ];
        $seen=[];
        foreach(app(Schedule::class)->events() as $event){
            foreach($expected as $name=>$cadence){
                if(!str_contains((string)$event->command,$name))continue;
                self::assertArrayNotHasKey($name,$seen);
                self::assertTrue($event->withoutOverlapping);
                self::assertSame(5,$event->expiresAt);
                self::assertSame($cadence,$event->expression);
                $seen[$name]=true;
            }
        }
        self::assertCount(count($expected),$seen);
        Http::assertNothingSent();
    }
}
