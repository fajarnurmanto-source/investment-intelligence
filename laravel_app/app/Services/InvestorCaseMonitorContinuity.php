<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** One local case per tick, once per UTC day. Append-only receipts, no notification
 * of financial materiality, no provider calls, and no changes to saved dossiers. */
final class InvestorCaseMonitorContinuity
{
    private const POLICIES='ii_case_monitor_policies';
    private const CHECKS='ii_case_monitor_checks';

    private function owner(int $owner):void
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_CASE_MONITOR_OWNER');
    }

    private static function encode(array $r):string
    {
        return json_encode($r,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    }

    private function boundary():array
    {
        return ['requests'=>0,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
    }

    public function configure(int $owner,bool $enabled):array
    {
        $this->owner($owner);
        return Cache::lock('ii-case-monitor-'.$owner,240)->block(2,function()use($owner,$enabled){
            $this->owner($owner);
            $now=now('UTC')->format('Y-m-d H:i:s');
            $p=DB::table(self::POLICIES)->where('user_id',$owner)->first();
            if($p)DB::table(self::POLICIES)->where('user_id',$owner)->update(['enabled'=>$enabled,'updated_at'=>$now]);
            else DB::table(self::POLICIES)->insert(['user_id'=>$owner,'enabled'=>$enabled,'created_at'=>$now,'updated_at'=>$now]);
            return $this->status($owner);
        });
    }

    public function status(int $owner):array
    {
        $this->owner($owner);
        $enabled=(bool)DB::table(self::POLICIES)->where('user_id',$owner)->value('enabled');
        $day=now('UTC')->toDateString();
        $q=DB::table(self::CHECKS)->where('user_id',$owner);
        $counts=(clone $q)->where('check_date',$day)->selectRaw('status, count(*) as total')->groupBy('status')->pluck('total','status')->all();
        $total=DB::table('ii_real_research_cases')->where('user_id',$owner)->count();
        $last=(clone $q)->orderByDesc('id')->first(['case_id','checked_at','entrypoint','status','report_sha256']);
        return ['status'=>$enabled?'ENABLED':'DISABLED','enabled'=>$enabled,'check_date_utc'=>$day,'cases'=>$total,'checked_today'=>array_sum($counts),'remaining_today'=>max(0,$total-array_sum($counts)),'today_statuses'=>$counts,'receipts'=>(clone $q)->count(),'latest_receipt'=>$last,'os_scheduler_attested'=>false]+$this->boundary();
    }

    public function tick(int $owner,string $entrypoint='MANUAL'):array
    {
        $this->owner($owner);
        if(!in_array($entrypoint,['MANUAL','SCHEDULED_COMMAND'],true))throw new \InvalidArgumentException('II_CASE_MONITOR_ENTRYPOINT');
        return Cache::lock('ii-case-monitor-'.$owner,240)->block(2,function()use($owner,$entrypoint){
            $this->owner($owner);
            if(!DB::table(self::POLICIES)->where('user_id',$owner)->value('enabled'))return ['status'=>'DISABLED']+$this->boundary();
            $day=now('UTC')->toDateString();
            $case=DB::table('ii_real_research_cases')->where('user_id',$owner)->whereNotExists(function($q)use($owner,$day){
                $q->selectRaw('1')->from(self::CHECKS)->whereColumn(self::CHECKS.'.case_id','ii_real_research_cases.id')->where(self::CHECKS.'.user_id',$owner)->where(self::CHECKS.'.check_date',$day);
            })->orderBy('created_at')->orderBy('id')->first(['id','identity']);
            if(!$case)return ['status'=>'IDLE','check_date_utc'=>$day]+$this->boundary();
            $body=null;$saved=null;$reportSha=null;$contentSha=null;$status='CHECKED';
            try{
                $r=app(InvestorCaseEvidenceMonitor::class)->inspect($owner,$case->id);
                if(!$r||$r['case_id']!==$case->id||$r['identity']!==$case->identity||$r['requests']!==0||$r['decision']!=='ABSTAIN')throw new \RuntimeException('II_CASE_MONITOR_SCOPE');
                foreach(['predictive_admitted','model_training_admitted','trading_authorized'] as $flag)if($r[$flag]!==false)throw new \RuntimeException('II_CASE_MONITOR_SCOPE');
                $reportSha=$r['report_sha256'];
                $copy=$r;unset($copy['report_sha256']);
                if(!hash_equals($reportSha,hash('sha256',self::encode($copy))))throw new \RuntimeException('II_CASE_MONITOR_REPORT_HASH');
                $saved=$r['saved_sha256'];$body=self::encode($r);
                if(strlen($body)>65536)throw new \RuntimeException('II_CASE_MONITOR_LIMIT');
                $contentSha=hash('sha256',$body);
                if(collect($r['items'])->contains(fn($v)=>in_array($v['status'],['REVIEW_REQUIRED','OLDER_HEAD_REVIEW'],true)))$status='CHECKED_WITH_REVIEW';
            }catch(\Throwable $e){
                // Isolate a failed case; do not let it starve all subsequent cases.
                $status='REVIEW_REQUIRED';$body=$saved=$reportSha=$contentSha=null;
                \Illuminate\Support\Facades\Log::warning('II_CASE_MONITOR_CHECK_FAILED',['case_id'=>$case->id,'exception_class'=>get_class($e)]);
            }
            $checked=now('UTC')->format('Y-m-d H:i:s');
            if(substr($checked,0,10)!==$day)return ['status'=>'CUTOFF_ROLLED','case_id'=>$case->id]+$this->boundary();
            $id=DB::table(self::CHECKS)->insertGetId(['user_id'=>$owner,'case_id'=>$case->id,'check_date'=>$day,'checked_at'=>$checked,'entrypoint'=>$entrypoint,'status'=>$status,'saved_sha256'=>$saved,'report_sha256'=>$reportSha,'content_sha256'=>$contentSha,'content'=>$body]);
            return ['status'=>$status,'receipt_id'=>$id,'case_id'=>$case->id,'checked_at'=>$checked,'entrypoint'=>$entrypoint,'report_sha256'=>$reportSha,'os_scheduler_attested'=>false]+$this->boundary();
        });
    }

    public function history(int $owner,string $caseId):array
    {
        $this->owner($owner);
        $case=app(InvestorResearchCases::class)->read($owner,$caseId);
        if(!$case)throw new \InvalidArgumentException('II_CASE_MONITOR_CASE');
        $rows=DB::table(self::CHECKS)->where(['user_id'=>$owner,'case_id'=>$caseId])->orderByDesc('check_date')->limit(10)->get();
        $out=[];
        foreach($rows as $row){
            $r=null;
            if(in_array($row->status,['CHECKED','CHECKED_WITH_REVIEW'],true)){
                if(!is_string($row->content)||strlen($row->content)>65536||!hash_equals($row->content_sha256,hash('sha256',$row->content))||$row->saved_sha256!==$case['sha256'])throw new \RuntimeException('II_CASE_MONITOR_RECEIPT_INTEGRITY');
                $r=json_decode($row->content,true,64,JSON_THROW_ON_ERROR);
                $copy=$r;unset($copy['report_sha256']);
                if(($r['contract']??null)!=='II_CASE_EVIDENCE_MONITOR_V1'||($r['case_id']??null)!==$caseId||($r['identity']??null)!==$case['report']['candidate']['identity']||($r['saved_sha256']??null)!==$case['sha256']||($r['report_sha256']??null)!==$row->report_sha256||!hash_equals($row->report_sha256,hash('sha256',self::encode($copy)))||($r['requests']??null)!==0||($r['decision']??null)!=='ABSTAIN')throw new \RuntimeException('II_CASE_MONITOR_RECEIPT_INTEGRITY');
                foreach(['predictive_admitted','model_training_admitted','trading_authorized'] as $flag)if(($r[$flag]??null)!==false)throw new \RuntimeException('II_CASE_MONITOR_RECEIPT_INTEGRITY');
            }elseif($row->status!=='REVIEW_REQUIRED'||$row->content!==null||$row->content_sha256!==null||$row->report_sha256!==null||$row->saved_sha256!==null)throw new \RuntimeException('II_CASE_MONITOR_RECEIPT_INTEGRITY');
            $out[]=['check_date'=>$row->check_date,'checked_at'=>$row->checked_at,'entrypoint'=>$row->entrypoint,'status'=>$row->status,'report_sha256'=>$row->report_sha256,'report'=>$r];
        }
        return $out;
    }
}
