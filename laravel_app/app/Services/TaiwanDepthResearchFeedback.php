<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner-local, append-only exploratory research receipts. A changed input
 * triggers at most one bounded replay per scheduler invocation. No requests,
 * PIT writes, signals, model admission, model selection or automatic trading. */
final class TaiwanDepthResearchFeedback
{
    public const TABLE='ii_taiwan_depth_research_receipts';
    public const METHOD='II_TAIWAN_DEPTH_FEEDBACK_V3';
    private const COSTS=['buy_bps'=>10.0,'sell_bps'=>30.0];

    private function flags():array{
        return ['requests'=>0,'calendar_verified'=>false,'historical_identity_verified'=>false,
            'total_return_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_DEPTH_FEEDBACK_OWNER');
    }
    private function scope(int $owner):array{
        $identity=FinMindHistoryFallback::DEPTH_CODE.'@XTAI';
        $from=FinMindHistoryFallback::DEPTH_FROM.'-01';$to=FinMindHistoryFallback::DEPTH_TO.'-31';
        $reference=app(TaiwanIssuerDividendEvidence::class)->inspect($identity,$from,$to,[]);
        return ['method'=>self::METHOD,'identity'=>$identity,'from'=>$from,'to'=>$to,
            'issuer_dividend_manifest_sha256'=>$reference['manifest_sha256'],
            'issuer_dividend_review_status'=>$reference['status'],
            'research_calendar_reference'=>array_diff_key(app(FinMindTradingCalendar::class)->researchReference($owner),['rows'=>true]),
            'cost_assumptions'=>self::COSTS,'source'=>'FINMIND','scope'=>'EXPLORATORY_FIXED_SCOPE_NOT_MATCHED_PERFORMANCE_COMPARISON'];
    }
    private function sha(array $value):string{
        return hash('sha256',json_encode($value,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION));
    }
    private function plan(int $owner):array{
        return app(HistoricalDepthPlanner::class)->taiwanArchivePlan($owner);
    }
    private function gate(array $p):?string{
        if(in_array($p['status'],['DISABLED','HOLD_CURRENT_IDENTITY'],true))return $p['status'];
        if(!empty($p['corrupt_months'])||empty($p['archive_manifest_sha256']))return 'HOLD_ARCHIVE_REVIEW';
        if(!$p['source_receipts_verified'])return 'MISSING_LOCAL_ARCHIVE';
        // A terminal missing month is an acquisition hold, not corruption
        // of the remaining verified local evidence.
        return null;
    }
    private function query(int $owner){
        return DB::table(self::TABLE)->where(['user_id'=>$owner,'scope_sha256'=>$this->sha($this->scope($owner))]);
    }
    private function verify(int $owner,object $row):array{
        if(!is_string($row->payload)||strlen($row->payload)>65536||
            !hash_equals($row->payload_sha256,hash('sha256',$row->payload)))throw new \RuntimeException('II_DEPTH_FEEDBACK_INTEGRITY');
        $r=json_decode($row->payload,true,32,JSON_THROW_ON_ERROR);
        if(($r['scope']??null)!==$this->scope($owner)||$row->scope_sha256!==$this->sha($this->scope($owner))||
            ($r['archive_manifest_sha256']??null)!==$row->manifest_sha256||($r['research_input_sha256']??null)!==$row->input_sha256||
            ($r['created_at']??null)!==$row->created_at||($r['flags']??null)!==$this->flags())
            throw new \RuntimeException('II_DEPTH_FEEDBACK_INTEGRITY');
        return $r;
    }
    private function response(string $status,?object $row=null,?array $payload=null):array{
        return ['status'=>$status,'receipt_id'=>$row?(int)$row->id:null,'receipt'=>$payload,'replayed'=>$status==='RESEARCH_RECEIPT_STORED']+$this->flags();
    }
    /** Verify current source state before claiming reuse or freshness. */
    public function status(int $owner):array{
        $this->owner($owner);
        if(!Schema::hasTable(self::TABLE))return $this->response('SCHEMA_REQUIRED');
        $p=$this->plan($owner);
        if($gate=$this->gate($p))return $this->response($gate);
        if(str_starts_with($this->scope($owner)['research_calendar_reference']['status'],'HOLD_'))return $this->response('HOLD_CALENDAR_REVIEW');
        $row=$this->query($owner)->where('manifest_sha256',$p['archive_manifest_sha256'])->first();
        if(!$row)return $this->response('RESEARCH_RECALCULATION_REQUIRED');
        try{return $this->response('CURRENT_RESEARCH_RECEIPT',$row,$this->verify($owner,$row));}
        catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
    }

    public function refresh(int $owner):array{
        $this->owner($owner);
        if(!Schema::hasTable(self::TABLE))return $this->response('SCHEMA_REQUIRED');
        // Serialize against existing bulk acquisition for this owner. No
        // lock nesting with TwseResearchContinuity or provider dispatch.
        return Cache::lock('ii-twse-bulk-'.$owner,180)->block(2,function()use($owner){
            $p=$this->plan($owner);
            if($gate=$this->gate($p))return $this->response($gate);
        if(str_starts_with($this->scope($owner)['research_calendar_reference']['status'],'HOLD_'))return $this->response('HOLD_CALENDAR_REVIEW');
            $manifest=$p['archive_manifest_sha256'];
            $old=$this->query($owner)->where('manifest_sha256',$manifest)->first();
            if($old){
                try{return $this->response('UNCHANGED_RESEARCH_INPUT',$old,$this->verify($owner,$old));}
                catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
            }
            $prior=$this->query($owner)->orderByDesc('id')->first();
            try{$previous=$prior?$this->verify($owner,$prior):null;}
            catch(\RuntimeException|\JsonException){return $this->response('HOLD_RECEIPT_INTEGRITY');}
            $scope=$this->scope($owner);
            $r=app(UnifiedFactorResearch::class)->taiwanFinMindReplay($owner,$scope['from'],$scope['to'],self::COSTS);
            if($r['status']!=='EXPLORATORY_ARCHIVE_REPLAY'||$r['requests']!==0||$r['predictive_admitted']||
                $r['trading_authorized']||$r['observations']!==$p['source_observations_verified']||
                $r['issuer_dividend_evidence']['manifest_sha256']!==$scope['issuer_dividend_manifest_sha256']||
                $r['issuer_dividend_evidence']['status']!==$scope['issuer_dividend_review_status']||
                $r['research_calendar_reference']!==$scope['research_calendar_reference'])
                return $this->response('HOLD_REPLAY_EVIDENCE');
            $after=$this->plan($owner);
            if($this->gate($after)!==null||($after['archive_manifest_sha256']??null)!==$manifest||$this->scope($owner)!==$scope)
                return $this->response('RESEARCH_INPUT_CHANGED_RETRY_LATER');
            $depth=$r['historical_depth_plan'];
            $horizons=[];
            foreach($depth['horizons'] as $v){
                $h=$v['horizon_observations'];
                $model=null;
                foreach($r['horizon_diagnostics']['horizons'] as $d)if($d['horizon_observations']===$h)
                    $model=array_intersect_key($d,array_flip(['status','matured_windows','forecast_windows','forecast_metrics']));
                $horizons[$h]=['horizon_observations'=>$h,'matured_rule_windows'=>$v['matured_rule_windows'],
                    'unknown_rule_windows'=>$v['unknown_rule_windows'],'additional_observations_fitted'=>$v['additional_observations_fitted'],
                    'additional_observations_adaptive'=>$v['additional_observations_adaptive'],'model_diagnostics'=>$model];
            }
            ksort($horizons,SORT_NUMERIC);
            $delta=null;
            if($previous){
                $changes=[];
                foreach($horizons as $h=>$v){
                    $priorH=$previous['horizons'][$h];
                    $changes[$h]=['matured_rule_windows_delta'=>$v['matured_rule_windows']-$priorH['matured_rule_windows'],
                        'additional_observations_fitted_delta'=>$v['additional_observations_fitted']-$priorH['additional_observations_fitted'],
                        'additional_observations_adaptive_delta'=>$v['additional_observations_adaptive']-$priorH['additional_observations_adaptive']];
                }
                $delta=['prior_receipt_id'=>(int)$prior->id,'observations_delta'=>$r['observations']-$previous['observations'],
                    'verified_months_delta'=>$p['source_receipts_verified']-$previous['verified_months'],
                    'largest_run_observations_delta'=>$p['receipt_continuity']['largest_run_observations']-$previous['largest_run_observations'],
                    'horizons'=>$changes,'scope'=>'COVERAGE_AND_CAPACITY_CHANGE_ONLY_NOT_MATCHED_MODEL_PERFORMANCE'];
            }
            $payload=['scope'=>$scope,'archive_manifest_sha256'=>$manifest,'research_input_sha256'=>$r['research_input_sha256'],
                'replay_report_sha256'=>$r['report_sha256'],'created_at'=>now('UTC')->toDateTimeString(),
                'observations'=>$r['observations'],'verified_months'=>$p['source_receipts_verified'],
                'largest_run_observations'=>$p['receipt_continuity']['largest_run_observations'],
                'first_date'=>$r['first_date'],'last_date'=>$r['last_date'],'horizons'=>$horizons,
                'issuer_dividend_evidence'=>array_intersect_key($r['issuer_dividend_evidence'],array_flip(['status','manifest_sha256','reviewed_on','known_event_dates','full_action_coverage_verified'])),
                'known_action_window_diagnostics'=>$r['known_action_window_diagnostics'],
                'calendar_window_diagnostics'=>$r['calendar_window_diagnostics'],'coverage_delta'=>$delta,'flags'=>$this->flags()];
            $json=json_encode($payload,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
            if(strlen($json)>65536)throw new \RuntimeException('II_DEPTH_FEEDBACK_SIZE');
            DB::table(self::TABLE)->insertOrIgnore(['user_id'=>$owner,'scope_sha256'=>$this->sha($scope),'manifest_sha256'=>$manifest,
                'input_sha256'=>$r['research_input_sha256'],'payload'=>$json,'payload_sha256'=>hash('sha256',$json),'created_at'=>$payload['created_at']]);
            $row=$this->query($owner)->where('manifest_sha256',$manifest)->first();
            if(!$row)throw new \RuntimeException('II_DEPTH_FEEDBACK_PERSIST');
            return $this->response('RESEARCH_RECEIPT_STORED',$row,$this->verify($owner,$row));
        });
    }
}
