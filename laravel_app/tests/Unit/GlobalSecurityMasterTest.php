<?php

namespace Tests\Unit;

use App\Services\GlobalSecurityMaster;
use PHPUnit\Framework\TestCase;

final class GlobalSecurityMasterTest extends TestCase
{
    public function test_leading_zeros_and_exchange_identity_are_preserved(): void
    {
        $r=(new GlobalSecurityMaster)->normalize('HKEX',"\xEF\xBB\xBFcode,region,name,exchange,type\n00700,HK,TENCENT,HKEX,stock\n");
        $this->assertSame('00700@XHKG',$r[0]['identity']);
        $this->assertNull($r[0]['currency']);
        $this->assertSame('HKD',$r[0]['exchange_default_currency']);
    }

    public function test_wrong_source_exchange_is_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_CATALOG_FIELD_REJECTED');
        (new GlobalSecurityMaster)->normalize('NYSE',"code,region,name,exchange,type\nAAPL,US,Apple,NASDAQ,stock\n");
    }

    public function test_duplicate_listing_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_CATALOG_DUPLICATE_IDENTITY');
        (new GlobalSecurityMaster)->normalize('NASDAQ',"code,region,name,exchange,type\nAAPL,US,Apple,NASDAQ,stock\nAAPL,US,Apple,NASDAQ,stock\n");
    }

    public function test_modified_source_rejected(): void
    {
        $this->expectExceptionMessage('II_GLOBAL_CATALOG_INTEGRITY_REJECTED');
        (new GlobalSecurityMaster)->review('NASDAQ','modified');
    }
}
