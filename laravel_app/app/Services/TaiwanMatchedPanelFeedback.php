<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Independent receipt scope on the existing research receipt table.
 * The small coverage inspection is recomputed to validate source integrity;
 * unchanged input never appends a duplicate receipt. No model computation. */
final class TaiwanMatchedPanelFeedback
{
    public const METHOD='II_TAIWAN_MATCHED_PANEL_FEEDBACK_V2';
    private function scope():array{
        return ['method'=>self::METHOD,'panel_method'=>TaiwanMatchedHistoricalPanel::METHOD,
            'identities'=>['2330@XTAI','2303@XTAI'],'from'=>'2009-01-01','to'=>'2009-12-31','source'=>'FINMIND'];
    }
    private function sha(array $value):string{
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_MATCHED_FEEDBACK_OWNER');
    }
    private function query(int $owner){
        return DB::table(TaiwanDepthResearchFeedback::TABLE)->where(['user_id'=>$owner,'scope_sha256'=>$this->sha($this->scope())]);
    }
    private function response(string $status,?object $row=null,?array $payload=null):array{
        return ['status'=>$status,'receipt_id'=>$row?(int)$row->id:null,'receipt'=>$payload,
            'receipt_created'=>$status==='PANEL_RECEIPT_STORED','requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    private function verify(object $row):array{
        if(!is_string($row->payload)||strlen($row->payload)>65536||!hash_equals($row->payload_sha256,hash('sha256',$row->payload)))
            throw new \RuntimeException('II_MATCHED_FEEDBACK_INTEGRITY');
        $r=json_decode($row->payload,true,32,JSON_THROW_ON_ERROR);
        if(($r['scope']??null)!==$this->scope()||($r['input_sha256']??null)!==$row->input_sha256||
            $row->manifest_sha256!==$row->input_sha256||$row->scope_sha256!==$this->sha($this->scope())||
            ($r['created_at']??null)!==$row->created_at||
            ($r['panel']['input_sha256']??null)!==$row->input_sha256||($r['panel']['predictive_admitted']??null)!==false||
            ($r['panel']['trading_authorized']??null)!==false)
            throw new \RuntimeException('II_MATCHED_FEEDBACK_INTEGRITY');
        $panel=$r['panel'];$sha=$panel['report_sha256']??null;unset($panel['report_sha256']);
        if(!is_string($sha)||!hash_equals($sha,$this->sha($panel)))throw new \RuntimeException('II_MATCHED_FEEDBACK_PANEL_HASH');
        return $r;
    }
    private function usable(array $p):bool{
        return in_array($p['status'],['ALIGNED_COVERAGE_DIAGNOSTICS_NOT_MODEL_PANEL','NO_SHARED_OBSERVED_DATES'],true)&&
            is_string($p['input_sha256'])&&preg_match('/^[a-f0-9]{64}$/D',$p['input_sha256']);
    }
    public function status(int $owner):array{
        $this->owner($owner);
        if(!Schema::hasTable(TaiwanDepthResearchFeedback::TABLE))return $this->response('SCHEMA_REQUIRED');
        $p=app(TaiwanMatchedHistoricalPanel::class)->inspect($owner);
        if(!$this->usable($p))return $this->response($p['status']);
        $row=$this->query($owner)->where('manifest_sha256',$p['input_sha256'])->first();
        if(!$row)return $this->response('PANEL_RECEIPT_REQUIRED');
        try{$r=$this->verify($row);if($r['panel']!==$p)throw new \RuntimeException('II_MATCHED_FEEDBACK_PARITY');
            return $this->response('CURRENT_PANEL_RECEIPT',$row,$r);}
        catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
    }
    public function refresh(int $owner):array{
        $this->owner($owner);
        if(!Schema::hasTable(TaiwanDepthResearchFeedback::TABLE))return $this->response('SCHEMA_REQUIRED');
        return Cache::lock('ii-twse-bulk-'.$owner,180)->block(2,function()use($owner){
            $s=app(TaiwanMatchedHistoricalPanel::class);$p=$s->inspect($owner);
            if(!$this->usable($p))return $this->response($p['status']);
            $input=$p['input_sha256'];$old=$this->query($owner)->where('manifest_sha256',$input)->first();
            if($old){
                try{$r=$this->verify($old);if($r['panel']!==$p)throw new \RuntimeException('II_MATCHED_FEEDBACK_PARITY');
                    return $this->response('UNCHANGED_PANEL_INPUT',$old,$r);}
                catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
            }
            $prior=$this->query($owner)->orderByDesc('id')->first();
            try{$previous=$prior?$this->verify($prior)['panel']:null;}
            catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
            $delta=null;
            if($previous){
                $horizons=[];
                foreach($p['horizons'] as $h=>$v)$horizons[$h]=[
                    'aligned_candidate_windows_delta'=>$v['aligned_candidate_windows']-$previous['horizons'][$h]['aligned_candidate_windows'],
                    'known_anchor_action_affected_windows_delta'=>$v['known_anchor_action_affected_windows']-$previous['horizons'][$h]['known_anchor_action_affected_windows'],
                    'known_companion_action_affected_windows_delta'=>$v['known_companion_action_affected_windows']-$previous['horizons'][$h]['known_companion_action_affected_windows'],
                    'known_either_action_affected_windows_delta'=>$v['known_either_action_affected_windows']-$previous['horizons'][$h]['known_either_action_affected_windows']];
                $delta=['prior_receipt_id'=>(int)$prior->id,'shared_dates_delta'=>$p['shared_dates']-$previous['shared_dates'],
                    'largest_aligned_run_delta'=>$p['largest_aligned_run']-$previous['largest_aligned_run'],
                    'horizons'=>$horizons,'scope'=>'COVERAGE_CHANGE_ONLY_NOT_PERFORMANCE_CHANGE'];
            }
            if($s->inspect($owner)!==$p)return $this->response('PANEL_INPUT_CHANGED_RETRY_LATER');
            $payload=['scope'=>$this->scope(),'input_sha256'=>$input,'created_at'=>now('UTC')->toDateTimeString(),
                'panel'=>$p,'coverage_delta'=>$delta];
            $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            if(strlen($json)>65536)throw new \RuntimeException('II_MATCHED_FEEDBACK_SIZE');
            DB::table(TaiwanDepthResearchFeedback::TABLE)->insertOrIgnore(['user_id'=>$owner,'scope_sha256'=>$this->sha($this->scope()),
                'manifest_sha256'=>$input,'input_sha256'=>$input,'payload'=>$json,'payload_sha256'=>hash('sha256',$json),'created_at'=>$payload['created_at']]);
            $row=$this->query($owner)->where('manifest_sha256',$input)->first();
            if(!$row)throw new \RuntimeException('II_MATCHED_FEEDBACK_PERSIST');
            return $this->response('PANEL_RECEIPT_STORED',$row,$this->verify($row));
        });
    }
}
