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
  Http::swap(new \Illuminate\Http\Client\Factory());
  // Use the actual production guard, not TestCase's permissive fixture stub.
  $this->app->instance(\App\Services\ZeroCostAcquisitionPolicy::class,new \App\Services\ZeroCostAcquisitionPolicy());
  Http::globalOptions(['allow_redirects'=>false]);
  Http::globalRequestMiddleware(function(\Psr\Http\Message\RequestInterface $r){
   app(\App\Services\ZeroCostAcquisitionPolicy::class)->assertAllowed($r);return $r;
  });
  Http::preventStrayRequests();Http::fake($responses);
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

 public function test_full_desktop_form_sequence_has_independent_limits_and_graceful_local_throttle():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  $this->fake([self::URL=>fn()=>Http::response($this->response(['S1','S2','S4']))]);
  $this->actingAs($u)->post('/ii/ai-settings/connect',['api_key'=>'test-real-boundary','password'=>'password','free_project'=>'1'])->assertRedirect('/ii/ai-settings');
  $p=$s->preview($u->id);
  $this->post('/ii/ai-settings/preview')->assertOk()->assertSee('PREVIEW_ONLY');
  $payload=['preview_sha256'=>$p['preview_sha256'],'free_project'=>'1','approve_transfer'=>'1'];
  $this->post('/ii/ai-settings/run',$payload)->assertOk()->assertSee('SYNTHETIC_CLOUD_QUALIFICATION_PASS');
  $this->post('/ii/ai-settings/run',$payload)->assertOk()->assertSee('Permintaan jaringan: 0');
  $this->post('/ii/ai-settings/run',$payload)->assertStatus(303)->assertRedirect('/ii/ai-settings')->assertHeader('Retry-After');
  $this->get('/ii/ai-settings')->assertOk()->assertSee('Batas tindakan lokal II tercapai');
  $this->post('/ii/ai-settings/preview')->assertOk()->assertSee('PREVIEW_ONLY');
  Http::assertSentCount(1);
 }
 public function test_provider_429_is_fallback_inside_settings_not_blank_local_429():void{
  $u=$this->owner();app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','fixture-key');
  $this->fake([self::URL=>fn()=>Http::response('',429)]);
  $p=app(CloudEvidenceModelGateway::class)->preview($u->id);
  $this->actingAs($u)->post('/ii/ai-settings/run',['preview_sha256'=>$p['preview_sha256'],'free_project'=>'1','approve_transfer'=>'1'])
   ->assertOk()->assertSee('II_CLOUD_AI_WAIT_QUOTA')->assertSee('Hasil tanpa AI');
  Http::assertSentCount(1);
 }
 public function test_direct_gemini_request_without_permit_is_rejected_even_with_key():void{
  $u=$this->owner();$this->fake([self::URL=>fn()=>Http::response($this->response(['S1']))]);
  try{
   Http::withHeaders(['x-goog-api-key'=>'fixture-key'])->post(self::URL,['contents'=>[]]);
   self::fail('Unexpected unauthorized dispatch');
  }catch(\RuntimeException $e){self::assertSame('II_CLOUD_AI_PERMIT_DENIED',$e->getMessage());}
  Http::assertNothingSent();
 }
 public function test_permit_is_exact_one_shot_and_cleared_after_dispatch():void{
  $permit=app(\App\Services\CloudEvidenceDispatchPermit::class);
  $req=new \GuzzleHttp\Psr7\Request('POST',self::URL,['Content-Type'=>'application/json','x-goog-api-key'=>'fixture'],'{}');
  $policy=new \App\Services\ZeroCostAcquisitionPolicy();
  $permit->dispatch('fixture','{}',function()use($req,$policy){
   $policy->assertAllowed($req);
   try{$policy->assertAllowed($req);self::fail('Replay permitted');}catch(\RuntimeException $e){self::assertSame('II_CLOUD_AI_PERMIT_DENIED',$e->getMessage());}
  });
  try{$policy->assertAllowed($req);self::fail('Leaked permit');}catch(\RuntimeException $e){self::assertSame('II_CLOUD_AI_PERMIT_DENIED',$e->getMessage());}
  $this->expectExceptionMessage('II_CLOUD_AI_PERMIT_DENIED');
  $permit->dispatch('fixture','{"changed":true}',fn()=>$policy->assertAllowed($req));
 }
 public function test_gemini_documented_thought_signature_and_fragmented_text_pass_full_form():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-credential');
  $body=$this->response(['S1','S2','S4']);
  $body['candidates'][0]['content']['parts']=[
   ['text'=>'Do not display this thought summary S99','thought'=>true],
   ['text'=>'{"selected":["S1",','thought'=>false],
   ['thoughtSignature'=>'ZmljdGl0aW91cy1vcGFxdWU=','text'=>'"S2","S4"]}'],
  ];
  $this->fake([self::URL=>fn()=>Http::response($body)]);
  $p=$s->preview($u->id);
  $this->actingAs($u)->post('/ii/ai-settings/preview')->assertOk()->assertSee('PREVIEW_ONLY');
  $this->post('/ii/ai-settings/run',['preview_sha256'=>$p['preview_sha256'],'free_project'=>'1','approve_transfer'=>'1'])
   ->assertOk()->assertSee('SYNTHETIC_CLOUD_QUALIFICATION_PASS')
   ->assertDontSee('Do not display this thought summary S99')->assertDontSee('ZmljdGl0aW91cy1vcGFxdWU=');
  $r=$s->execute($u->id,$p['preview_sha256'],true,true);
  self::assertSame('SYNTHETIC_CLOUD_QUALIFICATION_PASS',$r['status']);
  self::assertSame(0,$r['requests']);self::assertTrue($r['cache_hit']);
  self::assertEqualsWithDelta(1,$r['ai_metrics']['f1'],1e-9);
  Http::assertSentCount(1);
 }
 public function test_response_contract_failures_are_safe_distinct_and_not_retried():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-secret');
  $p=$s->preview($u->id);
  $valid=$this->response(['S1','S2','S4']);
  $truncated=$valid;$truncated['candidates'][0]['finishReason']='MAX_TOKENS';
  $blocked=$valid;$blocked['promptFeedback']=['blockReason'=>'SAFETY'];
  $tool=$valid;$tool['candidates'][0]['content']['parts'][]=['functionCall'=>['name'=>'forbidden']];
  $thought=$valid;$thought['candidates'][0]['content']['parts']=[['thought'=>true,'text'=>'{"selected":["S1"]}']];
  $invalidJson=$valid;$invalidJson['candidates'][0]['content']['parts']=[['text'=>'{"selected":[']];
  $invalidSchema=$valid;$invalidSchema['candidates'][0]['content']['parts']=[['text'=>'{"selected":["S1"],"extra":true}']];
  $badSignature=$valid;$badSignature['candidates'][0]['content']['parts'][0]['thoughtSignature']=['unexpected'];
  $cases=[
   [$truncated,'II_CLOUD_AI_RESPONSE_MAX_TOKENS'],
   [$blocked,'II_CLOUD_AI_RESPONSE_BLOCKED'],
   [$tool,'II_CLOUD_AI_RESPONSE_PARTS'],
   [$thought,'II_CLOUD_AI_RESPONSE_EMPTY'],
   [$invalidJson,'II_CLOUD_AI_PROPOSAL_JSON'],
   [$invalidSchema,'II_CLOUD_AI_PROPOSAL_SCHEMA'],
   [$badSignature,'II_CLOUD_AI_RESPONSE_PARTS'],
   [['candidates'=>[$valid['candidates'][0],$valid['candidates'][0]]],'II_CLOUD_AI_RESPONSE_CANDIDATE'],
   [$this->response(['S99']),'II_CLOUD_AI_UNKNOWN_SPAN'],
  ];
  foreach($cases as [$body,$reason]){
   $this->fake([self::URL=>fn()=>Http::response($body)]);
   $r=$s->execute($u->id,$p['preview_sha256'],true,true);
   self::assertSame('BASELINE_FALLBACK',$r['status']);
   self::assertSame($reason,$r['reason']);self::assertSame(1,$r['requests']);
   self::assertNull($r['ai_selection']);self::assertFalse($r['predictive_admitted']);
   self::assertStringNotContainsString('test-secret',json_encode($r));Http::assertSentCount(1);
  }
  self::assertSame(9,Cache::store('database')->get('ii-cloud-ai-gemini-day:'.now('UTC')->toDateString()));
 }

 public function test_http_failure_receipt_is_sanitized_and_transient_cooldown_never_retries():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-secret');
  $p=$s->preview($u->id);
  $this->fake([self::URL=>fn()=>Http::response(['error'=>['message'=>'sensitive provider body test-secret']],503)]);
  $r=$s->execute($u->id,$p['preview_sha256'],true,true);
  self::assertSame('BASELINE_FALLBACK',$r['status']);
  self::assertSame('II_CLOUD_AI_HTTP_503',$r['reason']);
  self::assertSame('PROVIDER_REQUEST',$r['diagnostic_stage']);
  $receipt=Cache::store('database')->get('ii-cloud-ai-last-failure:'.$u->id);
  self::assertSame('II_CLOUD_AI_HTTP_503',$receipt['reason']);
  self::assertSame('PROVIDER_REQUEST',$receipt['stage']);
  self::assertSame(1,$receipt['requests_reserved']);
  self::assertStringNotContainsString('test-secret',json_encode([$r,$receipt]));
  self::assertStringNotContainsString('sensitive provider body',json_encode([$r,$receipt]));
  self::assertSame('HOLD_PROVIDER_COOLDOWN',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);
  Http::assertSentCount(1);
  $this->travel(61)->seconds();
  $this->fake([self::URL=>fn()=>Http::response($this->response(['S1','S2','S4']))]);
  self::assertSame('SYNTHETIC_CLOUD_QUALIFICATION_PASS',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);
  Http::assertSentCount(1);
  self::assertSame(2,Cache::store('database')->get('ii-cloud-ai-gemini-day:'.now('UTC')->toDateString()));
 }
 public function test_typed_transport_errors_and_http_status_are_distinguished_without_secret_messages():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);
  app(LocalByokCredentialVault::class)->save($u->id,'gemini_ai','test-secret');
  $p=$s->preview($u->id);
  foreach([
   \GuzzleHttp\Exception\ConnectException::class=>'CONNECT',
   \GuzzleHttp\Exception\ConnectTimeoutException::class=>'CONNECT_TIMEOUT',
   \GuzzleHttp\Exception\NetworkException::class=>'NETWORK',
   \GuzzleHttp\Exception\NetworkTimeoutException::class=>'TIMEOUT',
  ] as $class=>$label){
   $this->fake([self::URL=>function()use($class){
    throw new $class('secret-message test-secret',new \GuzzleHttp\Psr7\Request('POST',self::URL));
   }]);
   $r=$s->execute($u->id,$p['preview_sha256'],true,true);
   self::assertSame('II_CLOUD_AI_TRANSPORT_'.$label,$r['reason']);
   self::assertSame(1,$r['requests']);
   self::assertStringNotContainsString('test-secret',json_encode($r));
   self::assertSame('HOLD_PROVIDER_COOLDOWN',$s->execute($u->id,$p['preview_sha256'],true,true)['status']);
   $this->travel(61)->seconds();
  }
  $this->fake([self::URL=>fn()=>Http::response('',404)]);
  $r=$s->execute($u->id,$p['preview_sha256'],true,true);
  self::assertSame('II_CLOUD_AI_HTTP_404',$r['reason']);
  Http::assertSentCount(1);
 }

 public function test_provider_switch_is_explicit_and_shared_budget_is_preserved():void{
  $u=$this->owner();$s=app(CloudEvidenceModelGateway::class);$vault=app(LocalByokCredentialVault::class);
  $g=\App\Services\CloudEvidenceProviders::GROQ;
  $url=\App\Services\CloudEvidenceProviders::GROQ_URL;
  $vault->save($u->id,'gemini_ai','gemini-fixture');$vault->save($u->id,$g,'groq-fixture');
  $a=$s->preview($u->id);$b=$s->preview($u->id,null,null,$g);
  self::assertNotSame($a['preview_sha256'],$b['preview_sha256']);
  self::assertSame('openai/gpt-oss-20b',$b['body']['model']);
  self::assertTrue($b['body']['response_format']['json_schema']['strict']);
  $this->fake([self::URL=>fn()=>Http::response('',503),$url=>function($req)use($b){
   self::assertTrue($req->hasHeader('Authorization','Bearer groq-fixture'));
   self::assertFalse($req->hasHeader('x-goog-api-key'));
   self::assertSame($b['body'],$req->data());
   return Http::response(['model'=>'openai/gpt-oss-20b','choices'=>[['finish_reason'=>'stop','message'=>['role'=>'assistant','content'=>'{"selected":["S1","S2","S4"]}']]],'usage'=>['total_tokens'=>200]]);
  }]);
  self::assertSame('HOLD_EXACT_PREVIEW_OR_FREE_PROJECT_APPROVAL',$s->execute($u->id,$a['preview_sha256'],true,true,null,null,$g)['status']);
  Http::assertNothingSent();
  self::assertSame('II_CLOUD_AI_HTTP_503',$s->execute($u->id,$a['preview_sha256'],true,true)['reason']);
  self::assertSame('HOLD_PROVIDER_COOLDOWN',$s->execute($u->id,$a['preview_sha256'],true,true)['status']);
  Http::assertSentCount(1);
  $r=$s->execute($u->id,$b['preview_sha256'],true,true,null,null,$g);
  self::assertSame('SYNTHETIC_CLOUD_QUALIFICATION_PASS',$r['status'],json_encode($r));
  self::assertEqualsWithDelta(1,$r['ai_metrics']['f1'],1e-9);
  self::assertSame('groq_ai',$r['provider']);self::assertFalse($r['predictive_admitted']);
  self::assertSame(2,Cache::store('database')->get('ii-cloud-ai-gemini-day:'.now('UTC')->toDateString()));
  self::assertTrue($s->execute($u->id,$b['preview_sha256'],true,true,null,null,$g)['cache_hit']);
  Http::assertSentCount(2);
  $this->actingAs($u)->get('/ii/ai-settings?provider=groq_ai')->assertOk()
   ->assertSee('id="ii-ai-provider"',false)->assertSee('name="provider"',false)
   ->assertSee('value="groq_ai" selected',false)->assertSee('Kualifikasi berlaku')
   ->assertSee('openai/gpt-oss-20b')->assertDontSee('Jeda sementara')
   ->assertDontSee('groq-fixture')->assertDontSee('gemini-fixture');
  $this->get('/ii/ai-settings?provider=gemini_ai')->assertOk()
   ->assertSee('value="gemini_ai" selected',false)->assertSee('Jeda sementara')
   ->assertSee('gemini-3.5-flash-lite')->assertDontSee('Kualifikasi berlaku')
   ->assertDontSee('openai/gpt-oss-20b');
  Http::assertSentCount(2);
  self::assertSame(2,Cache::store('database')->get('ii-cloud-ai-gemini-day:'.now('UTC')->toDateString()));
  $this->get('/ii/ai-settings?provider=unknown')->assertUnprocessable();
  $this->post('/ii/ai-settings/disconnect',['provider'=>$g,'password'=>'password'])->assertRedirect();
  self::assertTrue($vault->connected($u->id,'gemini_ai'));self::assertFalse($vault->connected($u->id,$g));
 }
 public function test_groq_requires_exact_permit_and_separate_document_rights():void{
  $u=$this->owner();$this->fake();
  $g=\App\Services\CloudEvidenceProviders::GROQ;$url=\App\Services\CloudEvidenceProviders::GROQ_URL;
  $s=app(CloudEvidenceModelGateway::class);
  try{Http::withToken('fixture')->post($url,['model'=>'openai/gpt-oss-20b']);self::fail('Unpermitted POST');}
  catch(\RuntimeException $e){self::assertSame('II_CLOUD_AI_PERMIT_DENIED',$e->getMessage());}
  $d=app(\App\Services\LocalEvidenceDocuments::class)->import($u->id,'Revenue reached 10 units.','https://example.test/report','Fixture','2025-01-01 00:00:00','local only',true);
  $this->travel(1)->days();
  $root=storage_path('app/private/ii-cloud-evidence-reviews');if(!is_dir($root))mkdir($root,0700,true);
  $path=$root.DIRECTORY_SEPARATOR.$d['document_sha256'].'.json';
  $receipt=json_encode(['document_sha256'=>$d['document_sha256'],'provider'=>'gemini_ai','model'=>CloudEvidenceModelGateway::MODEL,'scope'=>'CLOUD_EXCERPT_SELECTION_ONLY','public_or_licensed'=>true,'provider_improvement_use_allowed'=>true,'no_sensitive_information_reviewed'=>true],JSON_THROW_ON_ERROR);
  try{
   file_put_contents($path,$receipt);config(['ii.cloud_ai.document_review_sha256'=>hash('sha256',$receipt)]);
   self::assertSame('PREVIEW_ONLY',$s->preview($u->id,$d['id'],'2026-12-04')['status']);
   self::assertSame('HOLD_CLOUD_DOCUMENT_RIGHTS',$s->preview($u->id,$d['id'],'2026-12-04',$g)['status']);
   Http::assertNothingSent();
  }finally{if(is_file($path))unlink($path);}
 }

}
