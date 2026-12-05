<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;

/** Explicit research selection. Never infer event identity, exposure, or causal impact. */
final class IntegratedEventResearch
{
    public function report(int $owner,string $cluster,string $identity,string $priceSource,string $cutoff,int $days=7,int $post=3,?string $benchmark=null,?string $benchmarkSource=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[a-f0-9]{64}$/D',$cluster)||!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$identity)||!in_array($priceSource,PointInTimeFeatureStore::SOURCES,true)||$post<1||$post>10||(($benchmark===null)!==($benchmarkSource===null))||($benchmark!==null&&($benchmark===$identity||!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$benchmark)||!in_array($benchmarkSource,PointInTimeFeatureStore::SOURCES,true))))throw new \InvalidArgumentException('II_INTEGRATED_EVENT_SCOPE');
        return DB::transaction(function()use($owner,$cluster,$identity,$priceSource,$cutoff,$days,$post,$benchmark,$benchmarkSource){
            $catalog=app(LocalEventClusters::class)->report($owner,$cutoff,$days);
            $result=['contract'=>'II_INTEGRATED_EVENT_RESEARCH_V1','cluster_sha256'=>$cluster,'identity'=>$identity,'price_source'=>$priceSource,'cutoff'=>$cutoff,'window_days'=>$days,'post_observations'=>$post,'benchmark'=>$benchmark,'benchmark_source'=>$benchmarkSource,'cluster_status'=>$catalog['status'],'cluster'=>null,'dossier'=>null,'publication_window_studies'=>[],'selection_scope'=>'EXPLICIT_RESEARCH_QUERY_NOT_VERIFIED_ISSUER_RELEVANCE','claim_confirmed'=>false,'independent_origin_count'=>null,'causal_attribution_verified'=>false,'pooled_event_impact'=>null,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN','requests'=>0];
            $finish=fn($v)=>$v+['report_sha256'=>hash('sha256',json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE))];
            if($catalog['status']!=='LOCAL_HEADLINE_GROUPS_RESEARCH_ONLY')return $finish($result+['status'=>'HOLD_CLUSTER_EVIDENCE']);
            $selected=array_values(array_filter($catalog['clusters'],fn($x)=>hash_equals($x['cluster_sha256'],$cluster)));
            if(count($selected)!==1)return $finish($result+['status'=>'HOLD_CLUSTER_NOT_FOUND']);
            $g=$selected[0];$result['cluster']=$g;
            if(count($g['members'])>5)return $finish($result+['status'=>'HOLD_MEMBER_BOUND']);
            $refs=array_map(fn($m)=>['source'=>$m['provider'],'subject'=>$m['event_key']],$g['members']);
            $d=app(EvidenceIntelligence::class)->dossier($owner,$refs,$cutoff,$identity);
            $result['dossier']=$d;
            if($d['status']!=='RESEARCH_EVIDENCE_ONLY'||count($d['documents'])!==count($refs))return $finish($result+['status'=>'HOLD_DOSSIER_REVIEW']);
            // Do not average different publication timestamps into a single event.
            // Require exact source/version/observation parity across both local reads.
            $docs=[];
            foreach($d['documents'] as $doc)$docs[$doc['event']['source'].':'.$doc['event']['subject']]=$doc;
            foreach($g['members'] as $m){
                $doc=$docs[$m['provider'].':'.$m['event_key']]??null;
                if(!$doc||$doc['event']['sha256']!==$m['version_hash']||$doc['event']['observed_at']!==$m['locally_observed_at'])return $finish($result+['status'=>'HOLD_DOSSIER_PARITY']);
            }
            foreach($g['members'] as $m){
                $r=app(EconomicEventImpact::class)->study($owner,$m['provider'],$m['event_key'],$identity,$priceSource,$cutoff,$post,$benchmark,$benchmarkSource);
                if(($r['event']['sha256']??null)!==$m['version_hash']||($r['event']['observed_at']??null)!==$m['locally_observed_at'])return $finish($result+['status'=>'HOLD_STUDY_PARITY']);
                $result['publication_window_studies'][]=$r;
            }
            $measured=count(array_filter($result['publication_window_studies'],fn($r)=>$r['status']==='RETROSPECTIVE_REACTION_ONLY'));
            return $finish($result+['status'=>$measured?'PUBLICATION_WINDOW_RESEARCH_ONLY':'HOLD_NO_MEASURABLE_WINDOW','measured_publications'=>$measured]);
        });
    }
}
