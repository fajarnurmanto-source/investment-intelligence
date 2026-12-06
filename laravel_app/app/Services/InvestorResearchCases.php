<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Explicit owner save, immutable local research evidence, no model admission. */
final class InvestorResearchCases
{
    private function owner(int $owner):void
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_REAL_CASE_OWNER');
    }

    public function create(int $owner,array $detail,string $title,string $thesis=''):string
    {
        $this->owner($owner);
        $title=trim($title);$thesis=trim($thesis);
        if($title===''||mb_strlen($title)>120||mb_strlen($thesis)>1000||!preg_match('//u',$title)||!preg_match('//u',$thesis))throw new \InvalidArgumentException('II_REAL_CASE_INPUT');
        return Cache::lock('ii-real-case-'.$owner,30)->block(2,function()use($owner,$detail,$title,$thesis){
            $this->owner($owner);
            return DB::transaction(function()use($owner,$detail,$title,$thesis){
                if(DB::table('ii_real_research_cases')->where('user_id',$owner)->count()>=200)throw new \RuntimeException('II_REAL_CASE_CAPACITY');
                $id=(string)Str::uuid();$date=now('UTC')->format('Y-m-d H:i:s');
                $body=app(InvestorDossierExport::class)->encode($owner,$detail,['id'=>$id,'title'=>$title,'thesis'=>$thesis,'saved_at_utc'=>$date]);
                DB::table('ii_real_research_cases')->insert(['id'=>$id,'user_id'=>$owner,'identity'=>$detail['candidate']['identity'],'title'=>$title,'content_sha256'=>hash('sha256',$body),'content'=>$body,'created_at'=>$date]);
                return $id;
            });
        });
    }

    public function list(int $owner):array
    {
        $this->owner($owner);
        return DB::table('ii_real_research_cases')->where('user_id',$owner)->select(['id','identity','title','created_at'])->orderByDesc('created_at')->orderByDesc('id')->limit(200)->get()->all();
    }

    public function read(int $owner,string $id):?array
    {
        $this->owner($owner);
        if(!Str::isUuid($id))return null;
        $row=DB::table('ii_real_research_cases')->where(['id'=>$id,'user_id'=>$owner])->first();
        if(!$row)return null;
        $body=$row->content;
        if(!is_string($body)||strlen($body)>1048576||!hash_equals($row->content_sha256,hash('sha256',$body)))throw new \RuntimeException('II_REAL_CASE_INTEGRITY');
        $r=json_decode($body,true,64,JSON_THROW_ON_ERROR);
        if(($r['contract']??null)!=='II_LOCAL_RESEARCH_DOSSIER_V1'||($r['scope']??null)!=='LOCAL_PERSONAL_RESEARCH_ONLY'||($r['snapshot_persisted']??null)!==true
            ||($r['case']['id']??null)!==$row->id||($r['case']['title']??null)!==$row->title||($r['case']['saved_at_utc']??null)!==$row->created_at
            ||($r['candidate']['identity']??null)!==$row->identity||($r['decision']??null)!=='ABSTAIN'||!array_key_exists('expected_net_return',$r)||$r['expected_net_return']!==null||($r['requests']??null)!==0)throw new \RuntimeException('II_REAL_CASE_BOUNDARY');
        foreach(['valuation_admitted','predictive_admitted','model_training_admitted','trading_authorized'] as $flag)if(($r[$flag]??null)!==false)throw new \RuntimeException('II_REAL_CASE_BOUNDARY');
        return ['report'=>$r,'body'=>$body,'sha256'=>$row->content_sha256];
    }
}
