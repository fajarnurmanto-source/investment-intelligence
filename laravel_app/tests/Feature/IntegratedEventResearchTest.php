<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\EconomicEventWarehouse;
use App\Services\EconomicEventImpact;
use App\Services\EvidenceIntelligence;
use App\Services\LocalEventClusters;
use App\Services\IntegratedEventResearch;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class IntegratedEventResearchTest extends TestCase{
 use RefreshDatabase;
 public function test_independent_attribution_and_multisource_cluster_evidence_no_price_or_claim_invention():void{
    $u=User::factory()->create(['ii_research_role'=>'analyst']);
    DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
    $this->travelTo(\Carbon\CarbonImmutable::parse('2025-03-01 12:00:00','UTC'));
    $title='Central bank holds policy rate at 5 percent today';
    $rss=fn($link,$author='')=>'<rss version="2.0" xmlns:dc="http://purl.org/dc/elements/1.1/"><channel><item><title>'.$title.'</title><link>'.$link.'</link><pubDate>Fri, 28 Feb 2025 10:00:00 GMT</pubDate><dc:creator>'.$author.'</dc:creator></item></channel></rss>';
    $gv='https://globalvoices.org/2025/02/28/fixture/';
    $bea='https://www.bea.gov/news/2025/fixture';
    Http::preventStrayRequests();Http::fake([
        EconomicEventWarehouse::SOURCES['GLOBAL_VOICES'][0]=>fn()=>Http::response($rss($gv,'Fixture Author')),
        EconomicEventWarehouse::SOURCES['BEA_RELEASES'][0]=>fn()=>Http::response($rss($bea))
    ]);
    $s=app(EconomicEventWarehouse::class);
    self::assertSame('STORED',$s->acquire($u->id,'GLOBAL_VOICES')['status']);
    self::assertSame('STORED',$s->acquire($u->id,'BEA_RELEASES')['status']);
    $r=app(LocalEventClusters::class);
    self::assertSame('NO_LOCAL_NOTICES',$r->report($u->id,'2025-03-01')['status']);
    $this->travel(1)->days();
    $c=$r->report($u->id,'2025-03-02')['clusters'][0];
    self::assertSame(2,$c['publisher_family_count']);
    $event=app(EconomicEventImpact::class)->event($u->id,'GLOBAL_VOICES',hash('sha256',$gv),null,'2025-03-02');
    self::assertSame('INDEPENDENT_HEADLINE_METADATA',$event['kind']);self::assertSame('Fixture Author',$event['author']);
    self::assertNull($event['actual']);self::assertNull($event['surprise']);
    $s=app(IntegratedEventResearch::class);
    $v=$s->report($u->id,$c['cluster_sha256'],'2330@XTAI','TWSE_DAILY','2025-03-02');
    self::assertSame('HOLD_NO_MEASURABLE_WINDOW',$v['status']);
    self::assertCount(2,$v['dossier']['documents']);self::assertCount(2,$v['publication_window_studies']);
    foreach($v['dossier']['documents'] as $doc){
        self::assertSame('NORMALIZED_NOTICE_HASH_CHECKED',$doc['integrity_status']);
        if($doc['event']['source']==='GLOBAL_VOICES')self::assertSame('HOLD_UNVERIFIED_ENTITY_LINK',$doc['relevance']['status']);
    }
    self::assertFalse($v['claim_confirmed']);self::assertNull($v['independent_origin_count']);self::assertNull($v['pooled_event_impact']);
    self::assertFalse($v['predictive_admitted']);self::assertFalse($v['trading_authorized']);
    self::assertSame($v['report_sha256'],$s->report($u->id,$c['cluster_sha256'],'2330@XTAI','TWSE_DAILY','2025-03-02')['report_sha256']);
    self::assertSame('HOLD_CLUSTER_NOT_FOUND',$s->report($u->id,str_repeat('a',64),'2330@XTAI','TWSE_DAILY','2025-03-02')['status']);
    Http::assertSentCount(2);
 }
}
