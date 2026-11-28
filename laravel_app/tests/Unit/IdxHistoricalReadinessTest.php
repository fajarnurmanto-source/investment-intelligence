<?php

namespace Tests\Unit;

use App\Services\IdxHistoricalReadiness;
use Tests\TestCase;

final class IdxHistoricalReadinessTest extends TestCase
{
    public function test_unique_observed_dates_and_targets_do_not_claim_calendar_continuity(): void
    {
        $r=app(IdxHistoricalReadiness::class)->coverage([
            '2024-01-08','2024-01-02','2024-01-03','2024-01-04','2024-01-05','2024-01-02',
        ]);
        $this->assertSame(5,$r['observed_count']);
        $this->assertSame('2024-01-02',$r['first_date']);
        $this->assertSame('2024-01-08',$r['last_date']);
        $this->assertSame([0,15,16,55,115,245],array_column($r['targets'],'additional'));
        $this->assertFalse($r['calendar_verified']);
        $this->assertNull($r['missing_against_supplied_dates']);
    }

    public function test_supplied_calendar_remains_unverified(): void
    {
        $r=app(IdxHistoricalReadiness::class)->coverage(['2024-01-02','2024-01-05'],['2024-01-02','2024-01-03']);
        $this->assertSame(['2024-01-03'],$r['missing_against_supplied_dates']);
        $this->assertSame(['2024-01-05'],$r['unexpected_against_supplied_dates']);
        $this->assertSame('USER_SUPPLIED_UNVERIFIED',$r['calendar_status']);
        $this->assertFalse($r['calendar_verified']);
    }

    public function test_impossible_dates_are_rejected(): void
    {
        $this->expectExceptionMessage('II_IDX_COVERAGE_DATES_INVALID');
        app(IdxHistoricalReadiness::class)->coverage(['2024-02-30']);
    }

    public function test_empty_directory_is_read_only(): void
    {
        $dir=sys_get_temp_dir().'/ii-inventory-'.bin2hex(random_bytes(8));
        mkdir($dir);
        try {
            $r=app(IdxHistoricalReadiness::class)->inventory($dir);
            $this->assertSame([],$r['files']);
            $this->assertSame(0,$r['coverage']['observed_count']);
            $this->assertFalse($r['stored']);
            $this->assertFalse($r['rights_established']);
            $this->assertFalse($r['admitted']);
            $this->assertFalse($r['trading_authorized']);
        } finally {
            rmdir($dir);
        }
    }
}
