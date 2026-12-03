<?php
namespace App\Http\Controllers;

use App\Services\CloudEvidenceModelGateway;
use App\Services\IdxDailyEvidenceWarehouse;
use App\Services\LocalByokCredentialVault;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Validator;

final class CloudAiSettingsController extends Controller
{
    private function owner(Request $r):int{
        $id=(int)$r->user()->id;
        abort_unless(in_array($r->ip(),['127.0.0.1','::1'],true)&&in_array(strtolower($r->getHost()),['127.0.0.1','localhost','::1'],true)&&app(IdxDailyEvidenceWarehouse::class)->isOwner($id),403);
        return $id;
    }
    private function page(int $owner,?array $preview=null,?array $result=null){
        return response()->view('ii.cloud-ai',['connected'=>app(LocalByokCredentialVault::class)->connected($owner,CloudEvidenceModelGateway::PROVIDER),'enabled'=>config('ii.cloud_ai.enabled')===true,'preview'=>$preview,'result'=>$result])
            ->header('Cache-Control','private, no-store, max-age=0')->header('X-Content-Type-Options','nosniff');
    }
    public function index(Request $r){return $this->page($this->owner($r));}
    public function connect(Request $r,LocalByokCredentialVault $vault){
        $owner=$this->owner($r);
        $v=Validator::make($r->only('api_key','password','free_project'),['api_key'=>['required','string','max:512'],'password'=>['required','string','max:512'],'free_project'=>['accepted']]);
        if($v->fails()||!Hash::check((string)$r->input('password'),$r->user()->password))return redirect()->route('ii.cloud-ai.index')->withErrors(['ai'=>'Periksa kata sandi, kunci dan status proyek gratis.']);
        try{$vault->save($owner,CloudEvidenceModelGateway::PROVIDER,$v->validated()['api_key']);Cache::store('database')->forget('ii-cloud-ai-qualified:'.$owner);}
        catch(\Throwable){return redirect()->route('ii.cloud-ai.index')->withErrors(['ai'=>'Kunci tidak dapat disimpan secara aman.']);}
        return redirect()->route('ii.cloud-ai.index');
    }
    public function disconnect(Request $r,LocalByokCredentialVault $vault){
        $owner=$this->owner($r);
        if(!is_string($r->input('password'))||strlen($r->input('password'))>512||!Hash::check($r->input('password'),$r->user()->password))return redirect()->route('ii.cloud-ai.index')->withErrors(['ai'=>'Verifikasi kata sandi diperlukan.']);
        $vault->disconnect($owner,CloudEvidenceModelGateway::PROVIDER);Cache::store('database')->forget('ii-cloud-ai-qualified:'.$owner);
        return redirect()->route('ii.cloud-ai.index');
    }
    private function scope(Request $r):array{
        $v=Validator::make($r->only('document_id','cutoff'),['document_id'=>['nullable','integer','min:1'],'cutoff'=>['nullable','date_format:Y-m-d','required_with:document_id']]);
        if($v->fails())throw new \InvalidArgumentException('II_CLOUD_AI_SCOPE');
        return [$r->filled('document_id')?(int)$r->input('document_id'):null,$r->filled('cutoff')?(string)$r->input('cutoff'):null];
    }
    public function preview(Request $r,CloudEvidenceModelGateway $s){
        $owner=$this->owner($r);
        try{[$id,$cutoff]=$this->scope($r);return $this->page($owner,$s->preview($owner,$id,$cutoff));}
        catch(\Throwable){return redirect()->route('ii.cloud-ai.index')->withErrors(['ai'=>'Bukti tidak dapat dipratinjau.']);}
    }
    public function run(Request $r,CloudEvidenceModelGateway $s){
        $owner=$this->owner($r);
        try{
            [$id,$cutoff]=$this->scope($r);
            $digest=$r->input('preview_sha256');
            if(!is_string($digest)||!preg_match('/^[a-f0-9]{64}$/D',$digest))throw new \InvalidArgumentException('II_CLOUD_AI_SCOPE');
            return $this->page($owner,null,$s->execute($owner,$digest,$r->input('free_project')==='1',$r->input('approve_transfer')==='1',$id,$cutoff));
        }catch(\Throwable){return redirect()->route('ii.cloud-ai.index')->withErrors(['ai'=>'Permintaan tidak diproses; gunakan analisis lokal.']);}
    }
}
