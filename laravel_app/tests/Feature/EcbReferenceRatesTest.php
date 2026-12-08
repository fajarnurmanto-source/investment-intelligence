<?php
namespace Tests\Feature;

use App\Models\User;
use App\Services\EcbReferenceRates;
use App\Services\EcbSourceHealth;
use App\Services\ExtendedMarketHistory;
use App\Services\ExtendedHistoryQueue;
use App\Services\ZeroCostAcquisitionPolicy;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\InvestorEconomicContext;
use App\Services\InvestorDossierExport;
use App\Services\IntegratedProductReadiness;
use App\Services\GlobalResearchWarehouse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

final class EcbReferenceRatesTest extends TestCase {
 use RefreshDatabase;
 private function owner():User{
  $u=User::factory()->create(['ii_research_role'=>'analyst']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  return $u;
 }
 private function csv(string $id='USD',string $v='1.2340'):string{
  return "FREQ,CURRENCY,CURRENCY_DENOM,EXR_TYPE,EXR_SUFFIX,TIME_PERIOD,OBS_VALUE,OBS_STATUS\nD,$id,EUR,SP00,A,2025-01-02,$v,A\nD,$id,EUR,SP00,A,2025-01-03,,M\n";
 }
 public function test_original_archive_cutoff_health_and_cost_stop():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
  $url=EcbReferenceRates::url('USD');$raw=$this->csv();
  Http::preventStrayRequests();Http::fake([$url=>Http::response($raw)]);
  $s=app(ExtendedMarketHistory::class);
  self::assertSame('STORED',$s->acquire($u->id,'ECB_EXR','USD')['status']);
  self::assertNull($s->read($u->id,'ECB_EXR','USD','2025-01-05'));
  $a=$s->read($u->id,'ECB_EXR','USD','2025-01-06');
  self::assertSame('1.2340',$a['rows'][0]['value']);self::assertSame(hash('sha256',$raw),$a['source_sha256']);self::assertFalse($a['predictive_admitted']);
  self::assertSame('RECENT_REFERENCE',app(EcbSourceHealth::class)->inspect($u->id)['series'][0]['state']);
  Http::assertSentCount(1);
  $this->travel(2)->days();
  Http::swap(new \Illuminate\Http\Client\Factory());
  Http::preventStrayRequests();Http::fake([$url=>Http::response('',402)]);
  self::assertSame('BLOCKED_COST',$s->acquire($u->id,'ECB_EXR','USD',true)['status']);
  self::assertSame(0,$s->acquire($u->id,'ECB_EXR','JPY')['requests']);
  self::assertSame(hash('sha256',$raw),$s->read($u->id,'ECB_EXR','USD')['source_sha256']);
  Http::assertSentCount(1);
 }
 public function test_exact_dimensions_and_url_fail_closed():void{
  try{EcbReferenceRates::normalize('USD',$this->csv('JPY'));self::fail('wrong series');}
  catch(\RuntimeException $e){self::assertSame('II_ECB_DIMENSION',$e->getMessage());}
  $policy=new ZeroCostAcquisitionPolicy();
  $policy->assertAllowed(new \GuzzleHttp\Psr7\Request('GET',EcbReferenceRates::url('IDR')));
  foreach([
   new \GuzzleHttp\Psr7\Request('GET',EcbReferenceRates::url('IDR').'&extra=1'),
   new \GuzzleHttp\Psr7\Request('GET',str_replace('D.IDR.','D.TWD.',EcbReferenceRates::url('IDR'))),
   new \GuzzleHttp\Psr7\Request('POST',EcbReferenceRates::url('IDR')),
   new \GuzzleHttp\Psr7\Request('GET',EcbReferenceRates::url('IDR'),['Authorization'=>'Bearer fixture'])
  ] as $request){
   try{$policy->assertAllowed($request);self::fail('Non-eligible ECB request reached allowlist');}
   catch(\RuntimeException $e){self::assertStringStartsWith('II_ZERO_COST_',$e->getMessage());}
  }
  $this->app->instance(ZeroCostAcquisitionPolicy::class,$policy);
  Http::preventStrayRequests();Http::fake(['*'=>Http::response('fixture')]);
  try{Http::get(EcbReferenceRates::url('IDR').'&extra=1');self::fail('Unexpected outbound ECB request');}
  catch(\RuntimeException $e){self::assertSame('II_ZERO_COST_PROVIDER_UNVERIFIED',$e->getMessage());}
  Http::assertNothingSent();
 }
 public function test_queue_is_opt_in_recurring_and_read_only_health():void{
  $u=$this->owner();$this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
  Http::preventStrayRequests();Http::fake([EcbReferenceRates::url('IDR')=>Http::response($this->csv('IDR'))]);
  $q=app(ExtendedHistoryQueue::class);self::assertSame(3,$q->seed($u->id,'ECB_EXR')['inserted']);
  self::assertSame('DISABLED',$q->tick($u->id,'ECB_EXR')['status']);
  $q->configure($u->id,'ECB_EXR',true,EcbReferenceRates::RIGHTS);
  self::assertSame('STORED',$q->tick($u->id,'ECB_EXR')['status']);
  self::assertSame('COOLDOWN',$q->tick($u->id,'ECB_EXR')['status']);
  self::assertNotNull(DB::table('ii_extended_history_jobs')->where('source','ECB_EXR')->where('identity','IDR')->value('next_at'));
  app(EcbSourceHealth::class)->inspect($u->id);Http::assertSentCount(1);
 }

 public function test_unified_cross_asset_context_preserves_scope_cutoff_and_export_rights():void{
  $u=$this->owner();
  $this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
  $ecb=$this->csv('IDR','16000.1250');
  $fred="observation_date,DEXTAUS\n2025-01-02,32.45\n2025-01-03,.\n";
  Http::fake([EcbReferenceRates::url('IDR')=>Http::response($ecb),ExtendedMarketHistory::spec('FRED','DEXTAUS')['url']=>Http::response($fred)]);
  $archive=app(ExtendedMarketHistory::class);
  self::assertSame('STORED',$archive->acquire($u->id,EcbReferenceRates::SOURCE,'IDR')['status']);
  self::assertSame('STORED',$archive->acquire($u->id,'FRED','DEXTAUS')['status']);
  $daily=[['Date'=>'20250103','Code'=>'2330','Name'=>'Fixture','OpeningPrice'=>'100','HighestPrice'=>'102','LowestPrice'=>'99','ClosingPrice'=>'101','TradeVolume'=>'1000']];
  app(GlobalResearchWarehouse::class)->storeTwse($u->id,json_encode($daily,JSON_THROW_ON_ERROR));
  $s=app(UnifiedHistoricalMarketData::class);
  self::assertSame('NO_LOCAL_SERIES',$s->crossAsset($u->id,'IDR','2025-01-01','2025-01-04','2025-01-05',EcbReferenceRates::SOURCE)['status']);
  $this->travel(1)->days();
  $r=$s->crossAsset($u->id,'IDR','2025-01-01','2025-01-05','2025-01-06',EcbReferenceRates::SOURCE);
  self::assertSame('16000.1250',$r['rows'][0]['value']);
  self::assertSame(['2025-01-03'],$r['excluded_dates']);
  self::assertSame('INFORMATION_ONLY_NO_MODEL_ADMISSION',$r['usage_scope']);
  self::assertSame(hash('sha256',$ecb),$r['source_sha256']);
  $tw=$s->crossAssetOverview($u->id,'2025-01-06',['headquarters_country'=>null,'domicile_country'=>null,'listing_country'=>'TW']);
  $byId=array_column($tw['series'],null,'identity');
  self::assertSame(['LISTING_CONTEXT_ONLY'],$byId['DEXTAUS']['scopes']);
  self::assertSame(32.45,$byId['DEXTAUS']['value']);
  self::assertArrayNotHasKey('IDR',$byId);
  self::assertFalse($tw['operational_exposure_verified']);
  $id=$s->crossAssetOverview($u->id,'2025-01-06',['headquarters_country'=>'ID','listing_country'=>'TW']);
  $byId=array_column($id['series'],null,'identity');
  self::assertSame(['HEADQUARTERS_CONTEXT_ONLY'],$byId['IDR']['scopes']);
  self::assertSame('16000.1250',$byId['IDR']['value']);
  $scope=['q'=>'2330','country_basis'=>'listing','country'=>'TW','identity'=>'2330@XTAI'];
  $this->actingAs($u)->get(route('ii.investor',$scope))->assertOk()->assertSee('Observasi lintas aset dan kurs referensi')->assertSee('32.45');
  $export=$this->get(route('ii.investor',$scope+['export'=>'dossier']))->assertOk()->json();
  $fredExport=array_column($export['evidence']['economic']['cross_asset']['series'],null,'identity')['DEXTAUS'];
  self::assertNull($fredExport['value']);self::assertTrue($fredExport['value_withheld_from_export']);
  self::assertSame(hash('sha256',$fred),$fredExport['source_sha256']);
  $readiness=app(IntegratedProductReadiness::class)->inspect($u->id);
  self::assertArrayNotHasKey('value',array_column($readiness['cross_asset_coverage']['series'],null,'identity')['DEXTAUS']);
  DB::table('ii_market_history_evidence')->where(['user_id'=>$u->id,'source'=>'ECB_EXR','identity'=>'IDR'])->update(['raw_bytes'=>1]);
  $bad=$s->crossAssetOverview($u->id,'2025-01-06');
  $byId=array_column($bad['series'],null,'identity');
  self::assertSame('REVIEW_REQUIRED',$byId['IDR']['status']);
  self::assertSame('LOCAL_REFERENCE_ONLY',$byId['DEXTAUS']['status']);
  self::assertFalse($bad['model_training_admitted']);
  self::assertFalse($bad['trading_authorized']);
  Http::assertSentCount(2);
  $this->travelBack();
 }

 public function test_ecb_expansion_requires_exact_pilot_and_reuses_fresh_archive():void{
  $u=$this->owner();$this->app->instance(ZeroCostAcquisitionPolicy::class,new ZeroCostAcquisitionPolicy());
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
  $q=app(ExtendedHistoryQueue::class);$a=app(ExtendedMarketHistory::class);
  $raw=$this->csv('CNY','7.4200');$url=EcbReferenceRates::url('CNY');
  Http::preventStrayRequests();Http::fake([$url=>Http::response($raw)]);
  self::assertCount(15,EcbReferenceRates::CURRENCIES);
  self::assertSame(3,$q->seed($u->id,'ECB_EXR')['inserted']);
  self::assertSame(0,$q->seed($u->id,'ECB_EXR')['inserted']);
  $denied=null;
  try{$q->seed($u->id,'ECB_EXR',['USD','CNY']);}catch(\InvalidArgumentException $ex){$denied=$ex->getMessage();}
  self::assertSame('II_ECB_SERIES_PILOT_REQUIRED',$denied);
  self::assertDatabaseMissing('ii_extended_history_jobs',['user_id'=>$u->id,'source'=>'ECB_EXR','identity'=>'CNY']);
  Http::assertNothingSent();
  self::assertSame('STORED',$a->acquire($u->id,'ECB_EXR','CNY')['status']);
  self::assertSame(1,$q->seed($u->id,'ECB_EXR',['CNY'])['inserted']);
  self::assertSame('DISABLED',$q->tick($u->id,'ECB_EXR')['status']);
  $denied=null;
  try{$q->configure($u->id,'ECB_EXR',true,'Unqualified fixture rights for currency archives');}catch(\InvalidArgumentException $ex){$denied=$ex->getMessage();}
  self::assertSame('II_ECB_QUEUE_RIGHTS',$denied);
  // Isolate the new scope in this disposable test database.
  DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'ECB_EXR'])->where('identity','<>','CNY')->delete();
  $q->configure($u->id,'ECB_EXR',true,EcbReferenceRates::RIGHTS);
  $r=$q->tick($u->id,'ECB_EXR');
  self::assertSame('ALREADY_STORED',$r['status']);self::assertSame(0,$r['requests']);
  self::assertSame(hash('sha256',$raw),$r['source_sha256']);
  $health=array_column(app(EcbSourceHealth::class)->inspect($u->id)['series'],null,'identity')['CNY'];
  self::assertTrue($health['expanded_scope']);self::assertTrue($health['pilot_observed']);self::assertSame('STORED',$health['queue_status']);
  self::assertNotNull($health['queue_next_at']);
  $this->travel(1)->days();
  $context=app(UnifiedHistoricalMarketData::class)->crossAssetOverview($u->id,'2025-01-06',['headquarters_country'=>'CN','listing_country'=>'HK']);
  $series=array_column($context['series'],null,'identity');
  self::assertSame('7.4200',$series['CNY']['value']);
  self::assertSame(['HEADQUARTERS_CONTEXT_ONLY'],$series['CNY']['scopes']);
  self::assertSame(['LISTING_CONTEXT_ONLY'],$series['HKD']['scopes']);
  self::assertSame('NO_LOCAL_SERIES',$series['HKD']['status']);
  self::assertArrayNotHasKey('TWD',$series);
  Http::assertSentCount(1);
  Http::swap(new \Illuminate\Http\Client\Factory());
  Http::preventStrayRequests();Http::fake([$url=>Http::response('',402)]);
  self::assertSame('BLOCKED_COST',$q->tick($u->id,'ECB_EXR')['status']);
  self::assertSame('BLOCKED_COST',$q->status($u->id,'ECB_EXR')['provider_status']);
  self::assertSame(0,$a->acquire($u->id,'ECB_EXR','HKD')['requests']);
  self::assertSame(hash('sha256',$raw),$a->read($u->id,'ECB_EXR','CNY')['source_sha256']);
  Http::assertSentCount(1);
  $this->travelBack();
 }

 public function test_verified_activation_preserves_existing_scope_and_provider_stop():void{
  $u=$this->owner();
  $this->travelTo(\Carbon\CarbonImmutable::parse('2025-01-05 12:00:00','UTC'));
  $q=app(ExtendedHistoryQueue::class);$a=app(ExtendedMarketHistory::class);
  Http::fake([EcbReferenceRates::url('CNY')=>Http::response($this->csv('CNY','7.4200'))]);
  $denied=null;
  try{$q->activateVerified($u->id,'ECB_EXR',EcbReferenceRates::RIGHTS,['CNY']);}catch(\InvalidArgumentException $e){$denied=$e->getMessage();}
  self::assertSame('II_ECB_SERIES_PILOT_REQUIRED',$denied);
  self::assertDatabaseCount('ii_extended_history_jobs',0);
  self::assertDatabaseCount('ii_extended_history_policies',0);
  Http::assertNothingSent();
  self::assertSame('STORED',$a->acquire($u->id,'ECB_EXR','CNY')['status']);
  $q->seed($u->id,'ECB_EXR');
  $denied=null;
  try{$q->activateVerified($u->id,'ECB_EXR',EcbReferenceRates::RIGHTS,['CNY']);}catch(\InvalidArgumentException $e){$denied=$e->getMessage();}
  self::assertSame('II_VERIFIED_ACTIVATION_EXISTING_SCOPE',$denied);
  self::assertFalse($q->status($u->id,'ECB_EXR')['enabled']);
  self::assertDatabaseCount('ii_extended_history_jobs',3);
  DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'ECB_EXR'])->delete();
  $r=$q->activateVerified($u->id,'ECB_EXR',EcbReferenceRates::RIGHTS,['CNY']);
  self::assertSame('VERIFIED_SCOPE_ACTIVATED',$r['status']);self::assertSame(1,$r['inserted']);
  self::assertSame('ALREADY_STORED',$q->tick($u->id,'ECB_EXR')['status']);
  $before=DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'ECB_EXR'])->first();
  self::assertSame(0,$q->activateVerified($u->id,'ECB_EXR',EcbReferenceRates::RIGHTS,['CNY'])['inserted']);
  self::assertEquals($before,DB::table('ii_extended_history_jobs')->where(['user_id'=>$u->id,'source'=>'ECB_EXR'])->first());
  self::assertNotNull($q->status($u->id,'ECB_EXR')['next_due_at']);
  $q->configure($u->id,'ECB_EXR',false);
  DB::table('ii_market_history_runs')->where(['user_id'=>$u->id,'source'=>'ECB_EXR','identity'=>'CNY'])->update(['status'=>'BLOCKED_COST','next_at'=>null]);
  self::assertSame('BLOCKED_COST',$q->activateVerified($u->id,'ECB_EXR',EcbReferenceRates::RIGHTS,['CNY'])['status']);
  self::assertFalse($q->status($u->id,'ECB_EXR')['enabled']);
  Http::assertSentCount(1);
  $this->travelBack();
 }
}
