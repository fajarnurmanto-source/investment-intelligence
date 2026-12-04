<?php
namespace App\Http\Controllers;

use App\Services\CloudEvidenceModelGateway;
use App\Services\CloudEvidenceProviders;
use Illuminate\Support\Facades\Cache;
use App\Services\IdxDailyEvidenceWarehouse;
use App\Services\LocalByokCredentialVault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

final class CloudAiSettingsController extends Controller
{
    private function owner(Request $r):int{
        $id=(int)$r->user()->id;
        abort_unless(in_array($r->ip(),['127.0.0.1','::1'],true)&&in_array(strtolower($r->getHost()),['127.0.0.1','localhost','::1'],true)&&app(IdxDailyEvidenceWarehouse::class)->isOwner($id),403);
        return $id;
    }
    private function provider(Request $r):string{
        $p=$r->input('provider',CloudEvidenceModelGateway::PROVIDER);
        if(!is_string($p)||!array_key_exists($p,CloudEvidenceProviders::all()))abort(422);
        return $p;
    }
    private function backTo(string $provider){
        return redirect()->route('ii.cloud-ai.index',$provider===CloudEvidenceModelGateway::PROVIDER?[]:['provider'=>$provider]);
    }
    private function page(int $owner,?array $preview=null,?array $result=null,string $provider=CloudEvidenceModelGateway::PROVIDER){
        $vault=app(LocalByokCredentialVault::class);$store=Cache::store('database');
        $profile=CloudEvidenceProviders::get($provider);$providers=[];
        foreach(CloudEvidenceProviders::all() as $id=>$p){
            $ns=$p['cache_namespace'];$gen=$vault->generation($owner,$id);
            $providers[$id]=$p+['connected'=>$gen!==null,'cost_stop'=>(bool)$store->get('ii-cloud-ai-'.$ns.'-cost-stop'),
                'cooldown'=>(bool)$store->get('ii-cloud-ai-'.$ns.'-cooldown'),
                'qualified'=>$gen!==null&&(bool)$store->get('ii-cloud-ai-qualified:'.hash('sha256',$owner.'|'.$gen.'|'.$p['model'])),
                'review_expired'=>now('UTC')->toDateString()>$p['review_until']];
        }
        return response()->view('ii.cloud-ai',['connected'=>$providers[$provider]['connected'],'enabled'=>config('ii.cloud_ai.enabled')===true,'preview'=>$preview,'result'=>$result,
            'provider'=>$provider,'profile'=>$profile,'providers'=>$providers,'daily_reserved'=>$store->get('ii-cloud-ai-gemini-day:'.now('UTC')->toDateString(),0)])
            ->header('Cache-Control','private, no-store, max-age=0')->header('X-Content-Type-Options','nosniff');
    }
    public function index(Request $r){return $this->page($this->owner($r),null,null,$this->provider($r));}
    public function connect(Request $r,LocalByokCredentialVault $vault){
        $owner=$this->owner($r);$provider=$this->provider($r);
        abort_unless(config('ii.cloud_ai.enabled')===true,403);
        $v=Validator::make($r->only('api_key','password','free_project'),['api_key'=>['required','string','max:512'],'password'=>['required','string','max:512'],'free_project'=>['accepted']]);
        if($v->fails()||!Hash::check((string)$r->input('password'),$r->user()->password))return $this->backTo($provider)->withErrors(['ai'=>'Periksa kata sandi, kunci dan status proyek gratis.']);
        try{$vault->save($owner,$provider,$v->validated()['api_key']);}
        catch(\Throwable){return $this->backTo($provider)->withErrors(['ai'=>'Kunci tidak dapat disimpan secara aman.']);}
        return $this->backTo($provider);
    }
    public function disconnect(Request $r,LocalByokCredentialVault $vault){
        $owner=$this->owner($r);$provider=$this->provider($r);
        if(!is_string($r->input('password'))||strlen($r->input('password'))>512||!Hash::check($r->input('password'),$r->user()->password))return $this->backTo($provider)->withErrors(['ai'=>'Verifikasi kata sandi diperlukan.']);
        $vault->disconnect($owner,$provider);
        return $this->backTo($provider);
    }
    private function scope(Request $r):array{
        $v=Validator::make($r->only('document_id','cutoff'),['document_id'=>['nullable','integer','min:1'],'cutoff'=>['nullable','date_format:Y-m-d','required_with:document_id']]);
        if($v->fails())throw new \InvalidArgumentException('II_CLOUD_AI_SCOPE');
        return [$r->filled('document_id')?(int)$r->input('document_id'):null,$r->filled('cutoff')?(string)$r->input('cutoff'):null];
    }
    public function preview(Request $r,CloudEvidenceModelGateway $s){
        $owner=$this->owner($r);$provider=$this->provider($r);
        try{[$id,$cutoff]=$this->scope($r);return $this->page($owner,$s->preview($owner,$id,$cutoff,$provider),null,$provider);}
        catch(\Throwable){return $this->backTo($provider)->withErrors(['ai'=>'Bukti tidak dapat dipratinjau.']);}
    }
    public function run(Request $r,CloudEvidenceModelGateway $s){
        $owner=$this->owner($r);$provider=$this->provider($r);
        try{
            [$id,$cutoff]=$this->scope($r);
            $digest=$r->input('preview_sha256');
            if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new \InvalidArgumentException('II_CLOUD_AI_SCOPE');
            return $this->page($owner,null,$s->execute($owner,$digest,$r->input('free_project')==='1',$r->input('approve_transfer')==='1',$id,$cutoff,$provider),$provider);
        }catch(\Throwable){return $this->backTo($provider)->withErrors(['ai'=>'Permintaan tidak diproses; gunakan analisis lokal.']);}
    }
}
