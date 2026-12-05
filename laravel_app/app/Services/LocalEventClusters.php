<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Bounded, deterministic local headline grouping. Similarity is not event identity,
 * independent origin, factual confirmation, sentiment or impact. */
final class LocalEventClusters
{
    private const LIMIT=200;
    private function tokens(string $title):array{
        preg_match_all('/[\p{L}\p{N}]+/u',mb_strtolower($title,'UTF-8'),$m);
        return $m[0];
    }
    private function shingles(array $tokens):array{
        $out=[];
        for($i=1;$i<count($tokens);$i++)$out[$tokens[$i-1].' '.$tokens[$i]]=true;
        return $out;
    }
    private function compatible(array $a,array $b):bool{
        if(abs(strtotime($a['published_at'].' UTC')-strtotime($b['published_at'].' UTC'))>172800)return false;
        $x=$this->tokens($a['title']);$y=$this->tokens($b['title']);
        if(count($x)<4||count($y)<4)return false;
        // Preserve direction, negation and numbers rather than deleting them as stop words.
        $markers=fn($t)=>array_values(array_filter($t,fn($v)=>preg_match('/\p{N}/u',$v)||in_array($v,['not','no','never','without','increase','increases','decrease','decreases','rise','rises','fall','falls','cut','cuts','raise','raises','hold','holds','up','down','naik','turun','tidak','bukan'],true)));
        if($markers($x)!==$markers($y))return false;
        $xs=$this->shingles($x);$ys=$this->shingles($y);
        $intersection=count(array_intersect_key($xs,$ys));
        // Cross-category/provider matches require stronger lexical agreement.
        // This is a review cue only, not a fact or origin confirmation.
        $cross=$a['category']!==$b['category']||$a['provider']!==$b['provider'];
        return $intersection>=($cross?4:3)&&$intersection/count($xs+$ys)>=($cross?0.85:0.65);
    }
    public function report(int $owner,string $cutoff,int $days=7):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_EVENT_CLUSTER_OWNER');
        if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString()||$days<1||$days>30)throw new \InvalidArgumentException('II_EVENT_CLUSTER_SCOPE');
        $end=$cutoff.' 00:00:00';
        $start=(new \DateTimeImmutable($cutoff,new \DateTimeZone('UTC')))->modify('-'.$days.' days')->format('Y-m-d H:i:s');
        return DB::transaction(function()use($owner,$cutoff,$start,$end){
            // Bound the candidate set before reading versions. Scope selection is by publication
            // date in any locally known version; latest-at-cutoff may later exclude that key.
            $keys=DB::table('ii_economic_event_versions')->where('user_id',$owner)
                ->where('observed_at','<',$end)->where('published_at','>=',$start)->where('published_at','<',$end)
                ->select('provider','event_key')->distinct()->orderBy('provider')->orderBy('event_key')->limit(self::LIMIT+1)->get();
            $flags=['contract'=>'II_LOCAL_EVENT_CLUSTERS_V2','cutoff_utc'=>$cutoff,'window_start_utc'=>$start,'requests'=>0,'independent_origin_count'=>null,'event_identity_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
            if($keys->count()>self::LIMIT)return ['status'=>'HOLD_CANDIDATE_BOUND','clusters'=>[]]+$flags;
            $rows=[];$seen=[];$errors=[];
            foreach($keys as $key){
                try{
                    $v=app(EconomicEventWarehouse::class)->event($owner,$key->provider,$key->event_key,$cutoff);
                    if(!$v)continue;
                    $r=$v['event'];$p=json_decode($r['payload'],true,16,JSON_THROW_ON_ERROR);
                    if(($p['title']??null)!==$r['title']||($p['source_url']??null)!==$r['source_url']||($p['published_at']??null)!==$r['published_at']||hash('sha256',$r['source_url'])!==$r['event_key']||$r['category']!==EconomicEventWarehouse::SOURCES[$key->provider][1]||!is_string($r['title'])||mb_strlen($r['title'])>500||$r['title']===''||$v['locally_observed_at']>=$end)throw new \RuntimeException('II_EVENT_CLUSTER_PARITY');
                    if($r['published_at']<$start||$r['published_at']>=$end)continue;
                    $host=parse_url($r['source_url'],PHP_URL_HOST);
                    if(!$host)throw new \RuntimeException('II_EVENT_CLUSTER_URL');
                    $row=['provider'=>$key->provider,'category'=>$r['category'],'event_key'=>$r['event_key'],'version_hash'=>$r['version_hash'],'title'=>$r['title'],'source_url'=>$r['source_url'],'host'=>strtolower($host),'published_at'=>$r['published_at'],'locally_observed_at'=>$v['locally_observed_at']];
                    if($key->provider===EconomicEventWarehouse::INDEPENDENT){
                        if(($p['publisher']??null)!=='Global Voices'||!is_string($p['author']??null)||$p['author']===''||($p['rights_reference']??null)!==EconomicEventWarehouse::INDEPENDENT_RIGHTS)throw new \RuntimeException('II_EVENT_CLUSTER_ATTRIBUTION');
                        $row['author']=$p['author'];$row['publisher']=$p['publisher'];$row['rights_reference']=$p['rights_reference'];
                    }
                    // Cross-feed duplicate URL is one publication, not independent corroboration.
                    if(isset($seen[$r['event_key']])){
                        if($seen[$r['event_key']]!==$r['version_hash'])throw new \RuntimeException('II_EVENT_CLUSTER_URL_CONFLICT');
                        continue;
                    }
                    $seen[$r['event_key']]=$r['version_hash'];$rows[]=$row;
                }catch(\Throwable){$errors[]=['provider'=>$key->provider,'event_key'=>$key->event_key,'status'=>'REVIEW_REQUIRED'];}
            }
            if($errors)return ['status'=>'HOLD_EVIDENCE_REVIEW','errors'=>$errors,'clusters'=>[]]+$flags;
            usort($rows,fn($a,$b)=>strcmp($a['published_at'],$b['published_at'])?:strcmp($a['event_key'],$b['event_key']));
            $groups=[];
            foreach($rows as $row){
                $matches=[];
                foreach($groups as $i=>$members){
                    if(count(array_filter($members,fn($m)=>$this->compatible($row,$m)))===count($members))$matches[]=$i;
                }
                // Complete-link guard; ambiguous matches stay isolated, never bridge groups.
                if(count($matches)===1)$groups[$matches[0]][]=$row;else $groups[]=[$row];
            }
            $recent=(new \DateTimeImmutable($end,new \DateTimeZone('UTC')))->modify('-24 hours')->format('Y-m-d H:i:s');
            $previous=(new \DateTimeImmutable($recent,new \DateTimeZone('UTC')))->modify('-24 hours')->format('Y-m-d H:i:s');
            $clusters=[];
            foreach($groups as $members){
                $ids=array_column($members,'event_key');sort($ids,SORT_STRING);
                $r=count(array_filter($members,fn($m)=>$m['published_at']>=$recent));
                $p=count(array_filter($members,fn($m)=>$m['published_at']>=$previous&&$m['published_at']<$recent));
                $providers=array_values(array_unique(array_column($members,'provider')));sort($providers,SORT_STRING);
                $families=array_values(array_unique(array_map(fn($p)=>match($p){
                    'FED_MONETARY'=>'FEDERAL_RESERVE',
                    'BEA_RELEASES'=>'BEA',
                    'BLS_CPI','BLS_EMPLOYMENT'=>'BLS',
                    'GLOBAL_VOICES'=>'GLOBAL_VOICES',
                    default=>'UNCLASSIFIED'
                },$providers)));sort($families,SORT_STRING);
                $categories=array_values(array_unique(array_column($members,'category')));sort($categories,SORT_STRING);
                $clusters[]=['providers'=>$providers,'publisher_families'=>$families,'categories'=>$categories,
                    'publisher_family_count'=>count($families),
                    'corroboration_status'=>count($families)>1?'MULTI_PUBLISHER_HEADLINE_MATCH_REVIEW':'SINGLE_PUBLISHER_FAMILY',
                    'claim_confirmed'=>false,'origin_independence_verified'=>false,'cluster_sha256'=>hash('sha256',implode(':',$ids)),'representative_title'=>$members[0]['title'],'category'=>$members[0]['category'],
                    'publication_count'=>count($members),'distinct_host_count'=>count(array_unique(array_column($members,'host'))),'independent_origin_count'=>null,
                    'last_24h_publications'=>$r,'prior_24h_publications'=>$p,'publication_delta_24h'=>$r-$p,'members'=>$members];
            }
            usort($clusters,fn($a,$b)=>$b['last_24h_publications']<=>$a['last_24h_publications']?:$b['publication_count']<=>$a['publication_count']?:strcmp($a['cluster_sha256'],$b['cluster_sha256']));
            return ['status'=>$rows?'LOCAL_HEADLINE_GROUPS_RESEARCH_ONLY':'NO_LOCAL_NOTICES','publications'=>count($rows),'clusters'=>$clusters]+$flags;
        });
    }
}
