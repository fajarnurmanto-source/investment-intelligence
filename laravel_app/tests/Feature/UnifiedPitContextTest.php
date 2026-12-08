<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\PointInTimeFeatureStore;
use App\Services\UnifiedPitContext;
use App\Services\EconomicEventWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class UnifiedPitContextTest extends TestCase{
 use RefreshDatabase;
 public function test_snapshot_link_cutoff_explicit_selection_and_immutability():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-01 12:00:00','UTC'));
    $url='https://globalvoices.org/2025/02/28/fixture/';
    $xml='<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item><title>Fixture context headline</title><link>'.$url.'</link><pubDate>Fri, 28 Feb 2025 10:00:00 GMT</pubDate><dc:creator>Fixture Author</dc:creator></item></channel></rss>';
    Http::preventStrayRequests();Http::fake([EconomicEventWarehouse::SOURCES['GLOBAL_VOICES'][0]=>fn()=>Http::response($xml)]);
    self::assertSame('STORED',app(EconomicEventWarehouse::class)->acquire($u->id,'GLOBAL_VOICES')['status']);
    $store=app(PointInTimeFeatureStore::class);$s=app(UnifiedPitContext::class);
    $p=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-02-28','2025-03-01');
    $refs=[['source'=>'GLOBAL_VOICES','subject'=>hash('sha256',$url)]];
    $early=$s->build($u->id,$p['id'],$refs);
    self::assertNull($early['notice_dossier']);self::assertContains('HOLD_NOTICE_REVIEW',$early['issues']);
    $this->travel(1)->days();
    $later=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-01-01','2025-02-28','2025-03-02');
    $v=$s->build($u->id,$later['id'],$refs);
    self::assertSame($later['snapshot_sha256'],$v['snapshot_sha256']);
    self::assertSame('Fixture Author',$v['notice_dossier']['documents'][0]['event']['author']);
    self::assertSame('HOLD',$v['supplemental_fundamental']['status']);
    self::assertNull($v['supplemental_fundamental']['values']['roe_end_pct']);
    self::assertFalse($v['model_training_admitted']);self::assertFalse($v['predictive_admitted']);
    self::assertSame($v['id'],$s->build($u->id,$later['id'],$refs)['id']);
    self::assertSame($p['snapshot_sha256'],$store->read($u->id,$p['id'])['snapshot_sha256']);
    self::assertSame(2,DB::table('ii_pit_context_packages')->count());
    Http::assertSentCount(1);
    DB::table('ii_pit_context_packages')->where('id',$v['id'])->update(['payload'=>'{}']);
    $this->expectExceptionMessage('II_PIT_CONTEXT_INTEGRITY');$s->read($u->id,$v['id']);
 }

 public function test_macro_and_announced_dividend_context_never_uses_later_observations():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-11-20 12:00:00','UTC'));
    $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
    $history=app(\App\Services\ExtendedMarketHistory::class);
    $notice=['Date'=>'1141125','Code'=>'2330','Name'=>'Fixture','Exdividend'=>'息','StockDividendRatio'=>'','SubscriptionRatio'=>'','SubscriptionPricePerShare'=>'','CashDividend'=>'7','SharesOffered'=>'','SharesEmpOwner'=>'','SharesholderOwner'=>'','StockHoldingRatio'=>''];
    $raw=json_encode([$notice],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
    $fred="observation_date,DGS10\n2025-11-18,4.1\n2025-11-19,4.2\n";
    Http::preventStrayRequests();Http::fake([
        $history::spec('FRED','DGS10')['url']=>Http::response($fred),
        \App\Services\CorporateLifecycleSources::TWSE_ACTIONS=>Http::response($raw)
    ]);
    self::assertSame('STORED',$history->acquire($u->id,'FRED','DGS10')['status']);
    self::assertSame('STORED',app(\App\Services\OfficialMarketReferenceArchive::class)->acquire($u->id,'TWSE_ACTION_NOTICES','ALL','')['status']);
    app(\App\Services\GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode([['Date'=>'20251119','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'98','ClosingPrice'=>'100','TradeVolume'=>'1000']],JSON_THROW_ON_ERROR));
    $store=app(PointInTimeFeatureStore::class);$context=app(UnifiedPitContext::class);
    $early=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-19','2025-11-19','2025-11-20');
    $v=$context->build($u->id,$early['id']);
    self::assertSame('MISSING',$v['cross_asset_context']['series']['DGS10']['status']);
    self::assertNull($v['cross_asset_context']['series']['DGS10']['value']);
    self::assertSame('MISSING',$v['dividend_announcement_context']['status']);
    $this->travel(1)->days();
    $later=$store->build($u->id,'2330@XTAI','TWSE_DAILY','2025-11-19','2025-11-19','2025-11-21');
    $p=$context->build($u->id,$later['id']);
    $macro=$p['cross_asset_context']['series']['DGS10'];
    self::assertSame('LOCALLY_OBSERVED_REVISED_SERIES',$macro['status']);
    self::assertEqualsWithDelta(4.2,$macro['value'],1e-12);
    self::assertSame('2025-11-19',$macro['date']);
    self::assertSame(hash('sha256',$fred),$macro['source_sha256']);
    self::assertFalse($p['cross_asset_context']['original_release_vintage_verified']);
    $div=$p['dividend_announcement_context'];
    self::assertSame(hash('sha256',$raw),$div['source_sha256']);
    self::assertSame('2025-11-25',$div['events'][0]['ex_date_reported']);
    self::assertEqualsWithDelta(7,$div['events'][0]['gross_cash_to_reference_price_pct'],1e-12);
    self::assertFalse($div['events'][0]['paid_verified']);
    self::assertArrayNotHasKey('historical',$div);
    self::assertFalse($p['predictive_admitted']);self::assertFalse($p['model_training_admitted']);
    self::assertSame($v,$context->build($u->id,$early['id']));
    self::assertSame($p,$context->build($u->id,$later['id']));
    Http::assertSentCount(2);
    $this->travelBack();
 }
}
