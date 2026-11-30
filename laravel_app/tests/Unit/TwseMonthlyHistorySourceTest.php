<?php
namespace Tests\Unit;
use App\Services\TwseMonthlyHistorySource;
use Tests\TestCase;
final class TwseMonthlyHistorySourceTest extends TestCase
{
    public function test_normalizes_roc_dates_and_rejects_wrong_month(): void
    {
        $raw=json_encode(['stat'=>'OK','title'=>'114年01月 2330 台積電 各日成交資訊','fields'=>['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'],'data'=>[['114/01/02','1,000','100000','100','110','95','105','+5','12']]],JSON_THROW_ON_ERROR);
        $s=new TwseMonthlyHistorySource();
        self::assertSame('2025-01-02',$s->normalize($raw,'2330','2025-01')['rows'][0]['date']);
        $this->expectException(\RuntimeException::class);
        $s->normalize($raw,'2330','2025-02');
    }
}
