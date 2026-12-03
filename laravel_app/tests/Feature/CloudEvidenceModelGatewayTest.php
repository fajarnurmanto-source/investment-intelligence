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
  Cache::store('database')->forget('ii-cloud-ai-result:'.hash('sha256',$u->id.'|'.$p['preview_sha256']));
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
}
