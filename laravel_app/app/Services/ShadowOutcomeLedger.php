<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Records prospective abstentions and later raw-close outcomes. No
 * forecast can be injected by callers, no training or trading admission. */
final class ShadowOutcomeLedger
{
    public const CONTRACT='II_SHADOW_OUTCOME_V1';
    private function owner(int $owner): void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_SHADOW_OWNER');
    }
    private function encode(array $p): string {
        return json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);
    }
    private function find(int $owner,int $protocol,string $day,string $kind): ?object {
        return DB::table('ii_shadow_decision_events')->where(['user_id'=>$owner,'protocol_id'=>$protocol,'decision_cutoff'=>$day,'kind'=>$kind])->first();
    }
    private function verified(int $owner,object $row): array {
        if((int)$row->user_id!==$owner||!hash_equals($row->event_sha256,hash('sha256',$row->payload)))throw new \RuntimeException('II_SHADOW_INTEGRITY');
        $p=json_decode($row->payload,true,32,JSON_THROW_ON_ERROR);
        $protocol=app(ProspectiveValidationProtocol::class)->read($owner,(int)$row->protocol_id);
        if($p['contract']!==self::CONTRACT||$p['protocol_id']!==(int)$row->protocol_id||$p['protocol_sha256']!==$protocol['protocol_sha256']
            ||$p['decision_cutoff']!==$row->decision_cutoff||$p['kind']!==$row->kind||$p['recorded_at']!==$row->recorded_at
            ||$p['recorded_at']>now('UTC')->format('Y-m-d H:i:s')||$p['predictive_admitted']!==false
            ||$p['model_training_admitted']!==false||$p['trading_authorized']!==false||$p['decision']!=='ABSTAIN'){
            throw new \RuntimeException('II_SHADOW_PARITY');
        }
        return $p+['id'=>(int)$row->id,'event_sha256'=>$row->event_sha256,'requests'=>0];
    }
    private function append(int $owner,array $p): array {
        $raw=$this->encode($p);$sha=hash('sha256',$raw);
        DB::table('ii_shadow_decision_events')->insertOrIgnore(['user_id'=>$owner,'protocol_id'=>$p['protocol_id'],
            'decision_cutoff'=>$p['decision_cutoff'],'kind'=>$p['kind'],'event_sha256'=>$sha,'payload'=>$raw,'recorded_at'=>$p['recorded_at']]);
        $r=$this->find($owner,$p['protocol_id'],$p['decision_cutoff'],$p['kind']);
        if(!$r||$r->payload!==$raw||!hash_equals($sha,$r->event_sha256))throw new \RuntimeException('II_SHADOW_SCOPE_ALREADY_RECORDED');
        return $this->verified($owner,$r);
    }
    private function flags():array {
        return ['decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
    }
    public function issue(int $owner,int $protocolId,int $snapshotId,string $outcome,?array $contextIds=null): array {
        $this->owner($owner);
        return DB::transaction(function()use($owner,$protocolId,$snapshotId,$outcome,$contextIds){
            $protocol=app(ProspectiveValidationProtocol::class)->read($owner,$protocolId);
            $snapshot=app(PointInTimeFeatureStore::class)->read($owner,$snapshotId);
            $day=now('UTC')->toDateString();$stamp=now('UTC')->format('Y-m-d H:i:s');
            if($protocol['phase']!=='WINDOW_OPEN'||$snapshot['decision_cutoff']!==$day
                ||!UnifiedHistoricalMarketData::date($outcome)||$outcome<=$day||$outcome>$protocol['holdout_end']
                ||$snapshot['identity']!==$protocol['identity']||$snapshot['selected_source']!==$protocol['source']
                ||($snapshot['market']['evidence']['price_basis']??null)!==$protocol['price_basis']
                ||($snapshot['market']['evidence']['currency']??null)!==$protocol['currency']
                ||($snapshot['market']['anchor']['date']??null)!==$snapshot['to']
                ||$snapshot['to']>=$day||$snapshot['created_at']>$stamp
                ||$snapshot['created_at']<$day.' 00:00:00')throw new \InvalidArgumentException('II_SHADOW_ISSUE_SCOPE');
            $prior=$this->find($owner,$protocolId,$day,'ISSUE');
            if($prior){
                $p=$this->verified($owner,$prior);
                if($p['snapshot_id']!==$snapshotId||$p['snapshot_sha256']!==$snapshot['snapshot_sha256']||$p['planned_outcome_date']!==$outcome||($contextIds!==null&&array_column($p['research_contexts']??[],'context_id')!==$contextIds))
                    throw new \RuntimeException('II_SHADOW_SCOPE_ALREADY_RECORDED');
                return $p;
            }
            $linked=[];
            if($contextIds!==null){
                if(!array_is_list($contextIds)||count($contextIds)!==2||$contextIds[0]===$contextIds[1])throw new \InvalidArgumentException('II_SHADOW_CONTEXT_SCOPE');
                $linked=['research_contexts'=>[]];
                foreach($contextIds as $k=>$id){
                    if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_SHADOW_CONTEXT_SCOPE');
                    $ctx=app(UnifiedPitContext::class)->read($owner,$id);
                    $expected=$k===0?$protocol['identity']:$protocol['benchmark_identity'];
                    $cs=app(PointInTimeFeatureStore::class)->read($owner,$ctx['snapshot_id']);
                    if($ctx['identity']!==$expected||$ctx['decision_cutoff']!==$day||$ctx['created_at']<$day.' 00:00:00'||$ctx['created_at']>$stamp||
                        $cs['created_at']<$day.' 00:00:00'||$cs['created_at']>$stamp||
                        $cs['selected_source']!==$protocol['source']||($cs['market']['evidence']['currency']??null)!==$protocol['currency']||
                        ($cs['market']['evidence']['price_basis']??null)!==$protocol['price_basis']||
                        ($cs['market']['anchor']['date']??null)!==$cs['to']||$cs['from']!==$snapshot['from']||$cs['to']!==$snapshot['to']||
                        ($cs['market']['evidence']['observation_dates_sha256']??null)!==($snapshot['market']['evidence']['observation_dates_sha256']??null)||
                        ($k===0&&$cs['id']!==$snapshotId))throw new \InvalidArgumentException('II_SHADOW_CONTEXT_SCOPE');
                    $linked['research_contexts'][]=['context_id'=>$id,'context_sha256'=>$ctx['context_sha256'],'snapshot_id'=>$cs['id'],
                        'snapshot_sha256'=>$cs['snapshot_sha256'],'identity'=>$expected];
                }
            }
            return $this->append($owner,['contract'=>self::CONTRACT,'kind'=>'ISSUE','protocol_id'=>$protocolId,
                'protocol_sha256'=>$protocol['protocol_sha256'],'identity'=>$protocol['identity'],'decision_cutoff'=>$day,
                'recorded_at'=>$stamp,'snapshot_id'=>$snapshotId,'snapshot_sha256'=>$snapshot['snapshot_sha256'],
                'planned_outcome_date'=>$outcome,'horizon_status'=>'CALENDAR_DATE_ONLY_NOT_VERIFIED_TRADING_SESSIONS',
                'reason'=>'NO_ADMITTED_REAL_MODEL','forecast'=>null,'probability_positive'=>null,'expected_net_return'=>null]+$linked+$this->flags());
        });
    }
    public function mature(int $owner,int $protocolId,string $day,int $labelId,?int $benchmarkLabelId=null):array {
        $this->owner($owner);
        return DB::transaction(function()use($owner,$protocolId,$day,$labelId,$benchmarkLabelId){
            $issueRow=$this->find($owner,$protocolId,$day,'ISSUE');
            if(!$issueRow)throw new \InvalidArgumentException('II_SHADOW_ISSUE_MISSING');
            $issue=$this->verified($owner,$issueRow);
            $s=app(PointInTimeFeatureStore::class);
            $label=$s->readLabel($owner,$labelId);
            $meta=DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'id'=>$labelId])->first(['created_at']);
            $stamp=now('UTC')->format('Y-m-d H:i:s');
            if(!$meta||$label['snapshot_id']!==$issue['snapshot_id']||$label['snapshot_sha256']!==$issue['snapshot_sha256']
                ||$label['identity']!==$issue['identity']||$label['decision_cutoff']!==$day
                ||$label['outcome_date']!==$issue['planned_outcome_date']||$label['observation_cutoff']<=$label['outcome_date']
                ||$label['observation_cutoff']>now('UTC')->toDateString()
                ||($label['outcome']['locally_observed_at']??'')<=$issue['recorded_at']
                ||$meta->created_at<$label['observation_cutoff'].' 00:00:00'||$meta->created_at>$stamp
                ||$label['label_type']!=='RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN')throw new \InvalidArgumentException('II_SHADOW_OUTCOME_SCOPE');
            $linked=[];
            if(isset($issue['research_contexts'])){
                if($benchmarkLabelId===null)throw new \InvalidArgumentException('II_SHADOW_BENCHMARK_LABEL_REQUIRED');
                $b=$s->readLabel($owner,$benchmarkLabelId);$expected=$issue['research_contexts'][1];
                $bm=DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'id'=>$benchmarkLabelId])->first(['created_at']);
                if(!$bm||$b['snapshot_id']!==$expected['snapshot_id']||$b['snapshot_sha256']!==$expected['snapshot_sha256']||
                    $b['identity']!==$expected['identity']||$b['decision_cutoff']!==$day||$b['outcome_date']!==$label['outcome_date']||
                    $b['observation_cutoff']<=$b['outcome_date']||$b['observation_cutoff']>now('UTC')->toDateString()||
                    ($b['outcome']['locally_observed_at']??'')<=$issue['recorded_at']||$bm->created_at<$b['observation_cutoff'].' 00:00:00'||
                    $bm->created_at>$stamp||$b['label_type']!=='RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN')throw new \InvalidArgumentException('II_SHADOW_BENCHMARK_LABEL_SCOPE');
                $linked=['benchmark_label_id'=>$benchmarkLabelId,'benchmark_label_sha256'=>$b['label_sha256'],
                    'benchmark_raw_close_change_pct'=>$b['raw_close_change_pct'],'raw_excess_change_pp'=>round($label['raw_close_change_pct']-$b['raw_close_change_pct'],8)];
            }elseif($benchmarkLabelId!==null)throw new \InvalidArgumentException('II_SHADOW_BENCHMARK_LABEL_SCOPE');
            $prior=$this->find($owner,$protocolId,$day,'OUTCOME');
            if($prior){
                $p=$this->verified($owner,$prior);
                if($p['issue_sha256']!==$issue['event_sha256']||$p['label_id']!==$labelId||$p['label_sha256']!==$label['label_sha256']||($p['benchmark_label_id']??null)!==$benchmarkLabelId)
                    throw new \RuntimeException('II_SHADOW_SCOPE_ALREADY_RECORDED');
                return $p;
            }
            return $this->append($owner,['contract'=>self::CONTRACT,'kind'=>'OUTCOME','protocol_id'=>$protocolId,
                'protocol_sha256'=>$issue['protocol_sha256'],'identity'=>$issue['identity'],'decision_cutoff'=>$day,
                'recorded_at'=>$stamp,'issue_sha256'=>$issue['event_sha256'],'label_id'=>$labelId,'label_sha256'=>$label['label_sha256'],
                'outcome_date'=>$label['outcome_date'],'raw_close_change_pct'=>$label['raw_close_change_pct'],
                'outcome_status'=>'OBSERVED_RAW_CLOSE_ONLY','forecast_error'=>null,'realized_strategy_return'=>null]+$linked+$this->flags());
        });
    }
    public function report(int $owner,int $protocolId):array {
        $this->owner($owner);
        return DB::transaction(function()use($owner,$protocolId){
            $p=app(ProspectiveValidationProtocol::class)->read($owner,$protocolId);
            $rows=DB::table('ii_shadow_decision_events')->where(['user_id'=>$owner,'protocol_id'=>$protocolId])
                ->orderBy('decision_cutoff')->orderBy('id')->limit(1001)->get();
            if($rows->count()>1000)throw new \RuntimeException('II_SHADOW_REPORT_BOUND');
            $issues=[];$outcomes=[];
            foreach($rows as $row){
                $e=$this->verified($owner,$row);
                if($e['kind']==='ISSUE'){
                    $s=app(PointInTimeFeatureStore::class)->read($owner,$e['snapshot_id']);
                    if($s['snapshot_sha256']!==$e['snapshot_sha256'])throw new \RuntimeException('II_SHADOW_LINEAGE');
                    if(isset($e['research_contexts'])){
                        if(count($e['research_contexts'])!==2)throw new \RuntimeException('II_SHADOW_CONTEXT_LINEAGE');
                        foreach($e['research_contexts'] as $k=>$link){
                            $ctx=app(UnifiedPitContext::class)->read($owner,$link['context_id']);
                            if($ctx['context_sha256']!==$link['context_sha256']||$ctx['snapshot_sha256']!==$link['snapshot_sha256']||
                                $ctx['snapshot_id']!==$link['snapshot_id']||$ctx['identity']!==($k===0?$p['identity']:$p['benchmark_identity'])||
                                $ctx['identity']!==$link['identity']||$ctx['decision_cutoff']!==$e['decision_cutoff']||$ctx['created_at']>$e['recorded_at']||
                                ($k===0&&$link['snapshot_id']!==$e['snapshot_id']))throw new \RuntimeException('II_SHADOW_CONTEXT_LINEAGE');
                        }
                    }
                    $issues[$e['decision_cutoff']]=$e;
                }elseif($e['kind']==='OUTCOME'){
                    $i=$issues[$e['decision_cutoff']]??null;
                    $l=app(PointInTimeFeatureStore::class)->readLabel($owner,$e['label_id']);
                    if(!$i||$e['issue_sha256']!==$i['event_sha256']||$e['label_sha256']!==$l['label_sha256']
                        ||$l['snapshot_sha256']!==$i['snapshot_sha256']||$l['outcome_date']!==$i['planned_outcome_date']
                        ||$e['raw_close_change_pct']!==$l['raw_close_change_pct'])throw new \RuntimeException('II_SHADOW_LINEAGE');
                    if(isset($i['research_contexts'])){
                        $b=app(PointInTimeFeatureStore::class)->readLabel($owner,$e['benchmark_label_id']);
                        if($b['label_sha256']!==$e['benchmark_label_sha256']||$b['snapshot_sha256']!==$i['research_contexts'][1]['snapshot_sha256']||
                            $b['outcome_date']!==$l['outcome_date']||$b['raw_close_change_pct']!==$e['benchmark_raw_close_change_pct']||
                            round($l['raw_close_change_pct']-$b['raw_close_change_pct'],8)!==$e['raw_excess_change_pp'])throw new \RuntimeException('II_SHADOW_BENCHMARK_LINEAGE');
                    }
                    $outcomes[$e['decision_cutoff']]=$e;
                }else throw new \RuntimeException('II_SHADOW_PARITY');
            }
            $pending=array_diff_key($issues,$outcomes);
            $overdue=count(array_filter($pending,fn($i)=>$i['planned_outcome_date']<now('UTC')->toDateString()));
            $r=['contract'=>self::CONTRACT,'protocol_id'=>$protocolId,'protocol_sha256'=>$p['protocol_sha256'],
                'status'=>'SHADOW_ABSTENTION_MONITOR_ONLY','issued'=>count($issues),'matured'=>count($outcomes),
                'paired_context_issues'=>count(array_filter($issues,fn($i)=>isset($i['research_contexts']))),'paired_price_outcomes'=>count(array_filter($outcomes,fn($i)=>isset($i['benchmark_label_id']))),'pending'=>count($pending),'past_planned_date_pending'=>$overdue,'abstentions'=>count($issues),
                'actual_forecasts'=>0,'mae'=>null,'brier'=>null,'drift'=>'NOT_MEASURABLE_NO_ADMITTED_PREDICTIONS',
                'issues'=>array_values($issues),'outcomes'=>array_values($outcomes),'requests'=>0]+$this->flags();
            return $r+['report_sha256'=>hash('sha256',$this->encode($r))];
        });
    }
}
