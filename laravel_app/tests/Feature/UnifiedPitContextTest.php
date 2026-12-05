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
}
