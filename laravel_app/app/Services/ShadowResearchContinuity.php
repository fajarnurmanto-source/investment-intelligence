<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Local, opt-in shadow abstention monitoring; no forecast, order or learning admission. */
final class ShadowResearchContinuity
{
    private const HORIZON=7;
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_SHADOW_CONTINUITY_OWNER');
    }
    private function lock(int $owner){return Cache::lock('ii-shadow-continuity-'.$owner,180);}
    private function policy(int $owner,int $protocol){
        return DB::table('ii_shadow_continuity_policies')->where(['user_id'=>$owner,'protocol_id'=>$protocol]);
    }
    private function plan(int $owner,array $p):bool{
        $v=DB::table('ii_twse_research_plans')->where('user_id',$owner)->first();
        return $v&&$v->enabled&&$p['source']==='TWSE_DAILY'&&$v->target===$p['identity']&&$v->proxy===$p['benchmark_identity'];
    }
    public function configure(int $owner,int $protocol,bool $enabled):array{
        $this->owner($owner);
        return $this->lock($owner)->block(2,function()use($owner,$protocol,$enabled){
            $p=app(ProspectiveValidationProtocol::class)->read($owner,$protocol);
            $q=$this->policy($owner,$protocol);$old=$q->first();
            if($enabled&&(!$this->plan($owner,$p)||$p['phase']==='WINDOW_ENDED_NOT_EVALUATED'))throw new \InvalidArgumentException('II_SHADOW_CONTINUITY_PLAN');
            if(!$old&&$enabled)$q->insert(['user_id'=>$owner,'protocol_id'=>$protocol,'enabled'=>true,'activated_at'=>now('UTC')]);
            elseif($old&&(bool)$old->enabled!==$enabled)$q->update(['enabled'=>$enabled]);
            return $this->status($owner,$protocol);
        });
    }
    public function enrollLocalResearch(int $owner,int $protocol):array{
        $this->owner($owner);
        $p=app(ProspectiveValidationProtocol::class)->read($owner,$protocol);
        if(!$this->plan($owner,$p)||$p['phase']==='WINDOW_ENDED_NOT_EVALUATED')return ['status'=>'NOT_ELIGIBLE','requests'=>0];
        // An explicit disabled policy is never silently re-enabled.
        DB::table('ii_shadow_continuity_policies')->insertOrIgnore(['user_id'=>$owner,'protocol_id'=>$protocol,'enabled'=>true,'activated_at'=>now('UTC')]);
        $policy=$this->policy($owner,$protocol)->first();
        return ['status'=>$policy&&$policy->enabled?'ENABLED':'DISABLED','requests'=>0];
    }
    public function status(int $owner,int $protocol):array{
        $this->owner($owner);
        $p=$this->policy($owner,$protocol)->first();
        $v=app(ScientificValidationReadiness::class)->protocolAudit($owner,$protocol);
        return ['status'=>$p&&$p->enabled?'ENABLED':'DISABLED','protocol_id'=>$protocol,'activation_utc'=>$p?->activated_at,
            'calendar_horizon_days'=>self::HORIZON,'horizon_status'=>'DIAGNOSTIC_CALENDAR_DATE_NOT_VERIFIED_SESSIONS',
            'audit'=>$v,'actual_forecasts'=>0,'learning_authorized'=>false,'promotion_authorized'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    public function tick(int $owner,int $protocol):array{
        $this->owner($owner);
        return $this->lock($owner)->block(2,fn()=>DB::transaction(function()use($owner,$protocol){
            $q=$this->policy($owner,$protocol);$policy=$q->first();
            $flags=['requests'=>0,'predictive_admitted'=>false,'model_training_admitted'=>false,'learning_authorized'=>false,'promotion_authorized'=>false,'trading_authorized'=>false];
            if(!$policy||!$policy->enabled)return ['status'=>'DISABLED']+$flags;
            $p=app(ProspectiveValidationProtocol::class)->read($owner,$protocol);
            if(!$this->plan($owner,$p))return ['status'=>'HOLD_RESEARCH_PLAN']+$flags;
            $audit=app(ScientificValidationReadiness::class)->protocolAudit($owner,$protocol);
            if($audit['competition_code_status']!=='MATCH_REGISTERED_CODE')return ['status'=>'HOLD_REGISTERED_CODE_DRIFT']+$flags;
            $ledger=app(ShadowOutcomeLedger::class);$store=app(PointInTimeFeatureStore::class);
            $r=$ledger->report($owner,$protocol);$today=now('UTC')->toDateString();$issued=null;$issueStatus='NO_NEW_ISSUE';
            $pending=array_diff_key(array_column($r['issues'],null,'decision_cutoff'),array_column($r['outcomes'],null,'decision_cutoff'));
            // Rotate bounded work over outstanding exact dates; missing holidays must not starve other labels.
            $due=array_filter($pending,fn($i)=>$i['planned_outcome_date']<$today);ksort($due,SORT_STRING);
            $cursor=$policy->maturity_cursor??'';$ordered=array_filter($due,fn($i,$k)=>$k>$cursor,ARRAY_FILTER_USE_BOTH)+array_filter($due,fn($i,$k)=>$k<=$cursor,ARRAY_FILTER_USE_BOTH);
            $matured=[];$holds=[];
            foreach(array_slice($ordered,0,10,true) as $day=>$i){
                $labels=DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'snapshot_id'=>$i['snapshot_id'],'outcome_date'=>$i['planned_outcome_date']])->orderBy('id')->limit(2)->pluck('id');
                if($labels->count()>1){$holds[$day]='HOLD_AMBIGUOUS_LABEL';}
                else{
                    $l=$labels->count()===1?$store->readLabel($owner,(int)$labels->first()):$store->label($owner,$i['snapshot_id'],$i['planned_outcome_date'],$today);
                    if(!isset($l['id']))$holds[$day]=$l['status'];
                    else{
                        $bid=null;
                        if(isset($i['research_contexts'])){
                            $sid=$i['research_contexts'][1]['snapshot_id'];
                            $bl=DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'snapshot_id'=>$sid,'outcome_date'=>$i['planned_outcome_date']])->orderBy('id')->limit(2)->pluck('id');
                            if($bl->count()>1){$holds[$day]='HOLD_AMBIGUOUS_BENCHMARK_LABEL';$q->update(['maturity_cursor'=>$day]);continue;}
                            $br=$bl->count()===1?$store->readLabel($owner,(int)$bl->first()):$store->label($owner,$sid,$i['planned_outcome_date'],$today);
                            if(!isset($br['id'])){$holds[$day]='BENCHMARK_'.$br['status'];$q->update(['maturity_cursor'=>$day]);continue;}
                            $bid=$br['id'];
                        }
                        $matured[]=$ledger->mature($owner,$protocol,$day,$l['id'],$bid)['id'];
                    }
                }
                $q->update(['maturity_cursor'=>$day]);
            }
            if($p['phase']==='WINDOW_OPEN'&&!isset(array_column($r['issues'],null,'decision_cutoff')[$today])){
                $outcome=now('UTC')->addDays(self::HORIZON)->toDateString();
                if($outcome>$p['holdout_end']||now('UTC')->isWeekend())$issueStatus='HOLD_DIAGNOSTIC_CALENDAR_SCOPE';
                else{
                    $snapshots=[];
                    foreach([$p['identity'],$p['benchmark_identity']] as $identity){
                        $ids=DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'identity'=>$identity,'decision_cutoff'=>$today])->limit(2)->pluck('id');
                        if($ids->count()!==1)break;
                        $snapshots[]=$store->read($owner,(int)$ids->first());
                    }
                    if(count($snapshots)!==2)$issueStatus='HOLD_CURRENT_SNAPSHOT_PAIR';
                    else{
                        [$a,$b]=$snapshots;$ma=$a['market']['evidence'];$mb=$b['market']['evidence'];
                        if(!$ma||!$mb||$a['selected_source']!==$p['source']||$b['selected_source']!==$p['source']||
                            $a['created_at']<$policy->activated_at||$a['created_at']<$today.' 00:00:00'||$b['created_at']<$today.' 00:00:00'||
                            $a['to']!==$b['to']||$a['to']<now('UTC')->subDays(7)->toDateString()||
                            ($a['market']['anchor']['date']??null)!==$a['to']||($b['market']['anchor']['date']??null)!==$b['to']||
                            $ma['currency']!==$p['currency']||$mb['currency']!==$p['currency']||
                            $ma['price_basis']!==$p['price_basis']||$mb['price_basis']!==$p['price_basis']||
                            $ma['observation_dates_sha256']!==$mb['observation_dates_sha256']||
                            $ma['observations']<21||$mb['observations']<21)$issueStatus='HOLD_COMPARABLE_SNAPSHOT_PAIR';
                        else{
                            $last=$r['issues']?end($r['issues']):null;
                            $prev=$last?$store->read($owner,$last['snapshot_id']):null;
                            if($prev&&$prev['to']>=$a['to'])$issueStatus='HOLD_UNCHANGED_ANCHOR';
                            else{
                                $ctx=app(UnifiedPitContext::class);
                                $contextIds=[$ctx->build($owner,$a['id'])['id'],$ctx->build($owner,$b['id'])['id']];
                                $issued=$ledger->issue($owner,$protocol,$a['id'],$outcome,$contextIds)['id'];
                                $issueStatus='SHADOW_ABSTENTION_RECORDED';
                            }
                        }
                    }
                }
            }
            $after=$ledger->report($owner,$protocol);
            return ['status'=>'LOCAL_SHADOW_MONITORING_ONLY','issue_status'=>$issueStatus,'issued_id'=>$issued,
                'matured_ids'=>$matured,'holds'=>$holds,'issued'=>$after['issued'],'matured'=>$after['matured'],
                'pending'=>$after['pending'],'paired_context_issues'=>$after['paired_context_issues'],'paired_price_outcomes'=>$after['paired_price_outcomes'],'actual_forecasts'=>0,'drift'=>$after['drift'],'report_sha256'=>$after['report_sha256']]+$flags;
        }));
    }
}
