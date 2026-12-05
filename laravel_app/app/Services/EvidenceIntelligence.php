<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Deterministic local evidence extraction + bounded AI proposal verification.
 * No LLM transport, prompt execution, tool execution, external export, or
 * permission grant. Source text is untrusted data, not instructions. */
final class EvidenceIntelligence
{
    public const CONTRACT='II_EVIDENCE_INTELLIGENCE_V1';
    private const TOPICS=['monetary','inflation','employment','corporate','global_context','macro_activity'];
    private const SOURCES=['FED_MONETARY','BLS_CPI','BLS_EMPLOYMENT','BLS_CPI_RELEASE','SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS','LOCAL_TEXT_DOCUMENT','GLOBAL_VOICES','BEA_RELEASES'];
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_INTELLIGENCE_OWNER');
    }
    private function json(array $v):string{
        return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE);
    }
    private function hash(array $v):string{return hash('sha256',$this->json($v));}
    private function scope(string $cutoff,?string $identity):void{
        if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString()||($identity!==null&&!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$identity)))throw new \InvalidArgumentException('II_INTELLIGENCE_SCOPE');
    }
    public function definitions():array{
        return ['contract'=>self::CONTRACT,'sources'=>self::SOURCES,'topics'=>self::TOPICS,
            'max_events'=>50,'max_claims_in_proposal'=>500,'mode'=>'LOCAL_DETERMINISTIC_WITH_OPTIONAL_UNTRUSTED_AI_PROPOSAL',
            'llm_connected'=>false,'cloud_export_authorized'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    private function requests(array $refs):array{
        if(!array_is_list($refs)||!$refs||count($refs)>50)throw new \InvalidArgumentException('II_INTELLIGENCE_REFS');
        $out=[];
        foreach($refs as $ref){
            if(!is_array($ref)||array_diff(array_keys($ref),['source','subject','accession'])||!in_array($ref['source']??null,self::SOURCES,true)||!is_string($ref['subject']??null)||strlen($ref['subject'])>96||$ref['subject']===''||preg_match('/[\x00-\x20\x7f]/',$ref['subject'])||(($ref['accession']??null)!==null&&!is_string($ref['accession'])))throw new \InvalidArgumentException('II_INTELLIGENCE_REF');
            $r=['source'=>$ref['source'],'subject'=>$ref['subject'],'accession'=>$ref['accession']??null];
            $key=$this->hash($r);$out[$key]=$r;
        }
        ksort($out,SORT_STRING);return $out;
    }
    private function relevance(int $owner,array $event,?string $identity,string $cutoff):array{
        if($identity===null)return ['status'=>'NOT_REQUESTED','identity'=>null,'sector'=>null,'economic_exposure_verified'=>false];
        $base=['identity'=>$identity,'sector'=>null,'economic_exposure_verified'=>false];
        if($event['issuer_id']!==null){
            // Filing timestamp UTC date is not a listing-date certification.
            $day=substr($event['published_at'],0,10);
            $s=app(HistoricalMarketReferenceEvidence::class)->securityContext($owner,$identity,$day,$day,$cutoff);
            $match=($s['issuer_id']??null)==='CIK:'.substr($event['issuer_id'],4)&&$s['status']==='OWNER_ATTESTED_REFERENCE';
            return $base+['status'=>$match?'ATTESTED_ISSUER_LINK_ONLY':'HOLD_ISSUER_LINK','security_id'=>$match?$s['security_id']:null,'issuer_id'=>$match?$s['issuer_id']:null,'historical_identity_verified'=>false];
        }
        $profiles=app(IssuerCountryContext::class)->profiles($owner,$cutoff);
        $c=IssuerCountryContext::context($profiles,$identity);
        if($event['source']===EconomicEventWarehouse::INDEPENDENT)return $base+['status'=>'HOLD_UNVERIFIED_ENTITY_LINK','country_context'=>$c,'historical_identity_verified'=>false];
        $match=!empty($c['sources'])&&!empty($c['observed_on'])&&$c['observed_on']<$cutoff&&in_array('US',[$c['domicile_country'],$c['headquarters_country']],true);
        return $base+['status'=>$match?'COUNTRY_CONTEXT_CANDIDATE':'CROSS_BORDER_EXPOSURE_UNKNOWN','country_context'=>$c,'historical_identity_verified'=>false];
    }
    private function claims(array $e,string $docId):array{
        $fields=['published_at'=>'SOURCE_REPORTED_PUBLICATION_TIME','kind'=>'SOURCE_DOCUMENT_KIND','category'=>'SOURCE_ROUTE_CATEGORY','title'=>'SOURCE_REPORTED_TITLE'];
        if($e['issuer_id']!==null)$fields['issuer_id']='FILING_ISSUER_IDENTIFIER';
        foreach(['author','publisher','rights_reference','usage_scope'] as $field)if(isset($e[$field]))$fields[$field]='SOURCE_ATTRIBUTION_OR_USAGE_METADATA';
        if(isset($e['reference_period']))$fields['reference_period']='SOURCE_REPORTED_REFERENCE_PERIOD';
        if(isset($e['accession']))$fields['accession']='FILING_ACCESSION';
        $claims=[];
        $add=function(string $path,string $kind,mixed $value)use(&$claims,$e,$docId){
            $c=['document_id'=>$docId,'path'=>$path,'kind'=>$kind,'value'=>$value,'source_sha256'=>$e['sha256'],'source_url'=>$e['source_url'],'published_at'=>$e['published_at'],'observed_at'=>$e['observed_at'],'assertion_status'=>'SOURCE_REPORTED_NOT_INDEPENDENTLY_VERIFIED'];
            $claims[]=$c+['claim_id'=>$this->hash($c)];
        };
        foreach($fields as $path=>$kind)$add($path,$kind,$e[$path]);
        foreach($e['actual']??[] as $k=>$v)$add('actual.'.$k,'SOURCE_REPORTED_NUMERIC_RELEASE',$v);
        foreach($e['tags']??[] as $i=>$v)$add('tags.'.$i,'FILING_METADATA_TAG_CANDIDATE',$v);
        return $claims;
    }
    private function conflicts(array $docs):array{
        $groups=[];
        foreach($docs as $d){
            $e=$d['event'];if($e['source']!=='BLS_CPI_RELEASE'||!isset($e['reference_period']))continue;
            foreach($e['actual'] as $k=>$v)$groups[$e['reference_period'].'|'.$k][]=['document_id'=>$d['document_id'],'value'=>$v,'source_sha256'=>$e['sha256']];
        }
        ksort($groups);$out=[];
        foreach($groups as $key=>$items)if(count(array_unique(array_column($items,'value'),SORT_REGULAR))>1)$out[]=['metric_scope'=>$key,'status'=>'REVISION_OR_CONFLICT_REVIEW','evidence'=>$items,'resolved_value'=>null];
        return $out;
    }
    /** Discover already held publisher notices, not a network crawl. Keyset
     * paging is explicit; never imply the current page is a complete corpus. */
    public function discover(int $owner,string $source,string $cutoff,?string $after=null):array{
        $this->owner($owner);$this->scope($cutoff,null);
        if(!isset(EconomicEventWarehouse::SOURCES[$source])||($after!==null&&!preg_match('/^[a-f0-9]{64}$/D',$after)))throw new \InvalidArgumentException('II_INTELLIGENCE_DISCOVERY_SCOPE');
        $q=DB::table('ii_economic_event_versions')->where(['user_id'=>$owner,'provider'=>$source])->where('observed_at','<',$cutoff.' 00:00:00');
        if($after!==null)$q->where('event_key','>',$after);
        $keys=$q->select('event_key')->distinct()->orderBy('event_key')->limit(51)->pluck('event_key')->all();
        $more=count($keys)>50;$keys=array_slice($keys,0,50);
        return ['source'=>$source,'as_of'=>$cutoff,'references'=>array_map(fn($k)=>['source'=>$source,'subject'=>$k],$keys),'next_after'=>$more?end($keys):null,'has_more'=>$more,'scope'=>'LOCAL_NOTICE_CANDIDATES_NOT_COMPLETE_CORPUS','requests'=>0,'predictive_admitted'=>false];
    }
    public function dossier(int $owner,array $refs,string $cutoff,?string $identity=null,?int $snapshotId=null):array{
        $this->owner($owner);$this->scope($cutoff,$identity);$refs=$this->requests($refs);
        return DB::transaction(function()use($owner,$refs,$cutoff,$identity,$snapshotId){
            $snapshot=null;
            if($snapshotId!==null){
                $p=app(PointInTimeFeatureStore::class)->read($owner,$snapshotId);
                if($p['decision_cutoff']!==$cutoff||$p['identity']!==$identity)throw new \InvalidArgumentException('II_INTELLIGENCE_SNAPSHOT_SCOPE');
                $snapshot=['id'=>$p['id'],'snapshot_sha256'=>$p['snapshot_sha256'],'contract'=>$p['contract'],'model_training_admitted'=>false];
            }
            $docs=[];$claims=[];$issues=[];
            foreach($refs as $key=>$ref){
                try{
                    if($ref['source']==='LOCAL_TEXT_DOCUMENT'){
                        if($ref['accession']!==null||!preg_match('/^[1-9][0-9]{0,14}$/D',$ref['subject']))throw new \InvalidArgumentException('II_INTELLIGENCE_DOCUMENT_REF');
                        $v=app(LocalEvidenceDocuments::class)->extract($owner,(int)$ref['subject'],$cutoff);
                        if(!isset($v['document'])){$issues[]=['ref'=>$ref,'status'=>'NO_EVIDENCE_AT_CUTOFF'];continue;}
                        $m=$v['document'];$id=$this->hash(['ref'=>$ref,'sha256'=>$m['document_sha256'],'observed_at'=>$m['observed_at']]);
                        $e=['source'=>'LOCAL_TEXT_DOCUMENT','kind'=>'OWNER_ATTESTED_TEXT','category'=>null,'title'=>$m['metadata']['publisher'],'published_at'=>$m['metadata']['published_at'],'observed_at'=>$m['observed_at'],'sha256'=>$m['raw_sha256'],'source_url'=>$m['metadata']['source_url'],'actual'=>null,'consensus'=>null,'surprise'=>null,'issuer_id'=>null];
                        $d=['document_id'=>$id,'event'=>$e,'relevance'=>['status'=>'HOLD_UNVERIFIED_ENTITY_LINK','identity'=>$identity,'sector'=>null,'economic_exposure_verified'=>false],'source_class'=>'OWNER_ATTESTED_TEXT','integrity_status'=>'RAW_TEXT_HASH_CHECKED','claim_truth_verified'=>false,'independent_corroboration_count'=>null,'rights_status'=>'LOCAL_RESEARCH_ONLY_NO_AI_EXPORT_APPROVAL','content_handling'=>'UNTRUSTED_DATA'];
                        $selected=array_flip($v['extraction']['baseline_selected']);
                        $spans=array_values(array_filter($v['extraction']['spans'],fn($x)=>isset($selected[$x['span_id']])));
                        if(count($spans)>20||count($claims)+count($spans)>500||$v['extraction']['skipped_oversize']){$issues[]=['ref'=>$ref,'status'=>'EXCERPT_COVERAGE_LIMIT_REVIEW'];}
                        $docs[$id]=$d;
                        foreach(array_slice($spans,0,max(0,min(20,500-count($claims)))) as $span){
                            $claim=['document_id'=>$id,'path'=>'byte:'.$span['start_byte'].':'.$span['length_bytes'],'kind'=>'VERBATIM_TEXT_CANDIDATE','value'=>$span['text'],'source_sha256'=>$e['sha256'],'source_url'=>$e['source_url'],'published_at'=>$e['published_at'],'observed_at'=>$e['observed_at'],'assertion_status'=>'OWNER_ATTESTED_EXCERPT_NOT_INDEPENDENTLY_VERIFIED'];
                            $cid=$this->hash($claim);$claims[$cid]=$claim+['claim_id'=>$cid];
                        }
                        continue;
                    }
                    $e=app(EconomicEventImpact::class)->event($owner,$ref['source'],$ref['subject'],$ref['accession'],$cutoff);
                    if(!$e||$e['published_at']>=$cutoff.' 00:00:00'||$e['observed_at']>=$cutoff.' 00:00:00'){
                        $issues[]=['ref'=>$ref,'status'=>'NO_EVIDENCE_AT_CUTOFF'];continue;
                    }
                    if(!in_array($e['category'],self::TOPICS,true)||!preg_match('/^[a-f0-9]{64}$/D',$e['sha256']))throw new \RuntimeException('II_INTELLIGENCE_SOURCE_PARITY');
                    $id=$this->hash(['ref'=>$ref,'sha256'=>$e['sha256'],'observed_at'=>$e['observed_at']]);
                    $d=['document_id'=>$id,'event'=>$e,'relevance'=>$this->relevance($owner,$e,$identity,$cutoff),
                        'source_class'=>'DIRECT_PUBLISHER_METADATA_OR_RELEASE','integrity_status'=>in_array($e['kind'],['PUBLICATION_NOTICE','INDEPENDENT_HEADLINE_METADATA'],true)?'NORMALIZED_NOTICE_HASH_CHECKED':'RAW_ARCHIVE_HASH_CHECKED','claim_truth_verified'=>false,'independent_corroboration_count'=>null,
                        'rights_status'=>'LOCAL_RESEARCH_ONLY_NO_AI_EXPORT_APPROVAL','content_handling'=>'UNTRUSTED_DATA'];
                    $docs[$id]=$d;
                    foreach($this->claims($e,$id) as $claim){
                        if(count($claims)>=500){$issues[]=['ref'=>$ref,'status'=>'CLAIM_LIMIT_REVIEW'];break;}
                        $claims[$claim['claim_id']]=$claim;
                    }
                }catch(\Throwable $e){
                    $reason=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_INTELLIGENCE_SOURCE_REVIEW';
                    $issues[]=['ref'=>$ref,'status'=>'SOURCE_REVIEW_REQUIRED','reason'=>$reason];
                    \Illuminate\Support\Facades\Log::warning('II_INTELLIGENCE_EVIDENCE_REVIEW',['source'=>$ref['source'],'reason'=>$reason,'exception_class'=>get_class($e)]);
                }
            }
            ksort($docs);ksort($claims);
            $conflicts=$this->conflicts($docs);
            $result=['contract'=>self::CONTRACT,'decision_cutoff'=>$cutoff,'identity'=>$identity,'snapshot'=>$snapshot,
                'references'=>array_values($refs),'documents'=>array_values($docs),'claims'=>array_values($claims),'conflicts'=>$conflicts,'issues'=>$issues,
                'status'=>!$docs?'ABSTAIN_NO_EVIDENCE':($issues||$conflicts?'PARTIAL_REVIEW_REQUIRED':'RESEARCH_EVIDENCE_ONLY'),
                'credibility_assessment'=>['source_integrity_checked'=>count($docs),'independent_corroboration'=>'NOT_ESTABLISHED','causality'=>'NOT_ESTABLISHED','publication_vintage_verified'=>false],
                'llm_connected'=>false,'cloud_export_authorized'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
            return $result+['dossier_sha256'=>$this->hash($result)];
        });
    }
    /** Rebuild the dossier from trusted local references. The proposal can only
     * select exact existing claims; arbitrary narratives, numbers, tool calls,
     * scores, or instructions are not accepted. No new fact is created. */
    public function review(int $owner,array $refs,string $cutoff,string $proposal,?string $identity=null,?int $snapshotId=null):array{
        $this->owner($owner);
        if($proposal===''||strlen($proposal)>262144||!preg_match('//u',$proposal))throw new \InvalidArgumentException('II_INTELLIGENCE_PROPOSAL_BYTES');
        $p=json_decode($proposal,true,12,JSON_THROW_ON_ERROR);
        if(!is_array($p)||array_diff(array_keys($p),['contract','dossier_sha256','claims'])||($p['contract']??null)!==self::CONTRACT||!is_string($p['dossier_sha256']??null)||!is_array($p['claims']??null)||!array_is_list($p['claims'])||count($p['claims'])>500)throw new \InvalidArgumentException('II_INTELLIGENCE_PROPOSAL_SCHEMA');
        $d=$this->dossier($owner,$refs,$cutoff,$identity,$snapshotId);
        if(!hash_equals($d['dossier_sha256'],$p['dossier_sha256']))throw new \RuntimeException('II_INTELLIGENCE_STALE_DOSSIER');
        $known=array_column($d['claims'],null,'claim_id');$seen=[];$accepted=[];$rejected=[];
        foreach($p['claims'] as $i=>$v){
            if(!is_array($v)||array_diff(array_keys($v),['claim_id','value'])||!is_string($v['claim_id']??null)||!array_key_exists('value',$v)||!preg_match('/^[a-f0-9]{64}$/D',$v['claim_id'])){
                $rejected[]=['index'=>$i,'reason'=>'INVALID_PROPOSAL_ITEM'];continue;
            }
            $id=$v['claim_id'];$claim=$known[$id]??null;
            if(!$claim||isset($seen[$id])||$this->json(['v'=>$claim['value']])!==$this->json(['v'=>$v['value']])){
                $rejected[]=['index'=>$i,'reason'=>$claim?'DUPLICATE_OR_VALUE_MISMATCH':'UNKNOWN_CLAIM'];continue;
            }
            $seen[$id]=true;$accepted[]=$claim;
        }
        $result=['contract'=>self::CONTRACT,'dossier_sha256'=>$d['dossier_sha256'],'proposal_sha256'=>hash('sha256',$proposal),'accepted'=>$accepted,'rejected'=>$rejected,
            'status'=>!$accepted?'ABSTAIN_NO_SUPPORTED_CLAIMS':($rejected||$d['conflicts']||$d['issues']?'REVIEW_REQUIRED':'SOURCE_PARITY_ONLY'),
            'claim_truth_verified'=>false,'conflicts'=>$d['conflicts'],'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $result+['review_sha256'=>$this->hash($result)];
    }
}
