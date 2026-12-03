<?php
namespace Tests\Feature;
use App\Models\User;
use App\Services\CloudEvidenceModelGateway;
use App\Services\LocalByokCredentialVault;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

final class CloudEvidenceModelGatewayTest extends TestCase{
 use RefreshDatabase;
 private const URL='https://generativelanguage.googleapis.com/v1beta/models/gemini-3.5-flash-lite:generateContent';
 private function owner():User{
  $u=User::factory()->create(['ii_research_role'=>'admin']);
  DB::table('ii_market_feed_settings')->insert(['id'=>1,'user_id'=>$u->id,'configuration'=>'{}','created_at'=>now(),'updated_at'=>now()]);
  config(['ii.cloud_ai.enabled'=>true]);$this->travelTo(now('UTC')->setDate(2026,12,3)->startOfDay());
  return $u;
 }
 private function fake(array $responses=[]):void{
  Http::swap(new \Illuminate\Http\Client\Factory());Http::preventStrayRequests();Http::fake($responses);
 }
 private function response(array $ids):array{return ['candidates'=>[['finishReason'=>'STOP','content'=>['role'=>'model','parts'=>[['text'=>json_encode(['selected'=>$ids],JSON_THROW_ON_ERROR)]]]]],'usageMetadata'=>['totalTokenCount'=>200]];}
 public function test_exact_preview_no_consent_no_network_and_key_encrypted():void{
  $u=$this->owner();$this->fake();$s=app(CloudEvidenceModelGateway::class);
  $p=$s->preview($u->id);self::assertSame('PREVIEW_ONLY',$p['status']);
  self::assertSame('HOLD_EXACT_PREVIEW_OR_FREE_PROJECT_APPROVAL',$s->execute($u->id,$p['preview_sha256'],false,true)['status']);
  self::assertSame('HOLD_EXACT_PREVIEW_OR_FREE_PROJECT_APPROVAL',$s->execute($u->id,str_repeat('0',64),true,true)['status']);
  self::assertSame('HOLD_NO_CREDENTIAL',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);
  $this->actingAs($u)->post('/ii/ai-settings/connect',['api_key'=>'test-ai-secret','password'=>'password','free_project'=>'1'])->assertRedirect('/ii/ai-settings');
  $row=DB::table('ii_byok_credentials')->where('provider','gemini_ai')->first();self::assertNotNull($row);self::assertStringNotContainsString('test-ai-secret',$row->encrypted_api_key);
  $this->get('/ii/ai-settings')->assertOk()->assertDontSee('test-ai-secret');
  $this->withServerVariables(['REMOTE_ADDR'=>'192.0.2.10'])->get('/ii/ai-settings')->assertForbidden();
  Http::assertNothingSent();
 }
 public function test_gemini_structured_result_cache_and_cost_stop():void{
  $u=$this->owner();app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-secret');
  $s=app(CloudEvidenceModelGateway::class);$p=$s->preview($u->id);
  $this->fake([self::URL=>function($r)use($p){
   self::assertTrue($r->hasHeader('x-goog-api-key','test-secret'));self::assertSame($p['body'],$r->data());
   self::assertArrayNotHasKey('tools',$r->data());
   return Http::response($this->response(['S1','S2','S4']));
  }]);
  $r=$s->execute($u->id,$p['preview_sha256'],true,true);self::assertSame('SYNTHETIC_CLOUD_QUALIFICATION_PASS',$r['status'],json_encode($r));self::assertEqualsWithDelta(1,$r['ai_metrics']['f1'],1e-9);self::assertSame(1,$r['requests']);self::assertFalse($r['predictive_admitted']);
  $r=$s->execute($u->id,$p['preview_sha256'],true,true);self::assertTrue($r['cache_hit']);self::assertSame(0,$r['requests']);Http::assertSentCount(1);
  $generation=app(LocalByokCredentialVault::class)->generation($u->id,'gemini_ai');
  Cache::store('database')->forget('ii-cloud-ai-result:'.hash('sha256',$u->id.'|'.$generation.'|'.$p['preview_sha256']));
  $this->fake([self::URL=>fn()=>Http::response('',402)]);
  self::assertSame('II_CLOUD_AI_BLOCKED_COST',$s->execute($u->id,$p['preview_sha256'],true,true)['reason']);
  self::assertSame('BLOCKED_COST',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);Http::assertSentCount(1);
 }
 public function test_unknown_span_quota_and_document_rights_fail_closed():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-secret');
  $d=app(\App\Services\LocalEvidenceDocuments::class)->import($u->id,'Revenue reached 10 units.','https://example.test/report','Fixture','2025-01-01 00:00:00','local only',true);
  $this->travel(1)->days();$p=$s->preview($u->id);
  $this->fake([self::URL=>fn()=>Http::response($this->response(['S99']))]);
  self::assertSame('HOLD_CLOUD_DOCUMENT_RIGHTS',$s->preview($u->id,$d['id'],'2026-12-04')['status']);Http::assertNothingSent();
  self::assertSame('II_CLOUD_AI_UNKNOWN_SPAN',$s->execute($u->id,$p['preview_sha256'],true,true)['reason']);
  $this->fake([self::URL=>fn()=>Http::response('',429)]);
  self::assertSame('II_CLOUD_AI_WAIT_QUOTA',$s->execute($u->id,$p['preview_sha256'],true,true)['reason']);
  self::assertSame('HOLD_PROVIDER_COOLDOWN',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);Http::assertSentCount(1);
 }

 public function test_reviewed_document_requires_live_qualification_and_key_rotation_invalidates_cache():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);$vault=app(LocalByokCredentialVault::class);$vault->save($u->id,'gemini_ai','first-key');
  $d=app(\App\Services\LocalEvidenceDocuments::class)->import($u->id,"Revenue reached 10 units.\nA red door.",'https://example.test/report','Fixture','2025-01-01 00:00:00','local only',true);
  $this->travel(1)->days();
  $root=storage_path('app/private/ii-cloud-evidence-reviews');
  if(!is_dir($root))mkdir($root,0700,true);
  $path=$root.DIRECTORY_SEPARATOR.$d['document_sha256'].'.json';
  $receipt=json_encode(['document_sha256'=>$d['document_sha256'],'provider'=>'gemini_ai','model'=>CloudEvidenceModelGateway::MODEL,'scope'=>'CLOUD_EXCERPT_SELECTION_ONLY','public_or_licensed'=>true,'provider_improvement_use_allowed'=>true,'no_sensitive_information_reviewed'=>true],JSON_THROW_ON_ERROR);
  try{
   file_put_contents($path,$receipt);
   config(['ii.cloud_ai.document_review_sha256'=>hash('sha256',$receipt)]);
   $p=$s->preview($u->id,$d['id'],'2026-12-04');self::assertSame('PREVIEW_ONLY',$p['status']);
   $this->fake([self::URL=>function($r){$v=json_decode($r->data()['contents'][0]['parts'][0]['text'],true,8,JSON_THROW_ON_ERROR);return Http::response($this->response(count($v)===5?['S1','S2','S4']:['S1']));}]);
   self::assertSame('HOLD_REAL_QUALIFICATION',$s->execute($u->id,$p['preview_sha256'],true,true,$d['id'],'2026-12-04')['status']);Http::assertNothingSent();
   $q=$s->preview($u->id);self::assertSame('SYNTHETIC_CLOUD_QUALIFICATION_PASS',$s->execute($u->id,$q['preview_sha256'],true,true)['status']);
   $r=$s->execute($u->id,$p['preview_sha256'],true,true,$d['id'],'2026-12-04');
   self::assertSame('CLOUD_SELECTION_REVIEW_ONLY',$r['status']);self::assertSame('Revenue reached 10 units.',$r['ai_excerpts'][0]['text']);self::assertFalse($r['predictive_admitted']);Http::assertSentCount(2);
   self::assertTrue($s->execute($u->id,$p['preview_sha256'],true,true,$d['id'],'2026-12-04')['cache_hit']);
   $vault->save($u->id,'gemini_ai','replacement-key');
   self::assertSame('HOLD_REAL_QUALIFICATION',$s->execute($u->id,$p['preview_sha256'],true,true,$d['id'],'2026-12-04')['status']);Http::assertSentCount(2);
   config(['ii.cloud_ai.document_review_sha256'=>str_repeat('a',64)]);
   self::assertSame('HOLD_CLOUD_DOCUMENT_RIGHTS',$s->execute($u->id,$p['preview_sha256'],true,true,$d['id'],'2026-12-04')['status']);
  }finally{if(is_file($path))unlink($path);}
 }

 public function test_installed_app_owner_opt_in_and_global_kill_switch_are_local_only():void{
  $u=$this->owner();$this->fake();$s=app(CloudEvidenceModelGateway::class);
  $this->actingAs($u)->get('/ii/ai-settings')->assertOk()->assertSee('AI belum aktif');
  $this->post('/ii/ai-settings/connect',['api_key'=>'test-ai-single-app-key','password'=>'password','free_project'=>'1'])->assertRedirect('/ii/ai-settings');
  $this->get('/ii/ai-settings')->assertOk()->assertSee('AI siap digunakan')->assertDontSee('test-ai-single-app-key');
  $p=$s->preview($u->id);
  config(['ii.cloud_ai.enabled'=>false]);
  self::assertSame('CLOUD_AI_DISABLED_BASELINE_AVAILABLE',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);
  $this->post('/ii/ai-settings/connect',['api_key'=>'replacement','password'=>'password','free_project'=>'1'])->assertForbidden();
  $this->get('/ii/ai-settings')->assertOk()->assertSee('AI dinonaktifkan');
  $this->post('/ii/ai-settings/disconnect',['password'=>'password'])->assertRedirect('/ii/ai-settings');
  self::assertFalse(app(LocalByokCredentialVault::class)->connected($u->id,'gemini_ai'));
  Http::assertNothingSent();
 }
}
