<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Bounded recovery planner from observed index sessions, never inferred holidays.
 * A plan is not a request. Only explicitly enabled queue jobs may acquire. */
final class TaiwanMarketCoverage
{
    public function inspect(int $owner,string $identity,string $from,string $to,string $asOf,?array $verifiedHistory=null):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^([0-9]{4})@XTAI$/D',$identity,$m)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||!UnifiedHistoricalMarketData::date($asOf)||$from>$to||$to>=$asOf||$asOf>now('UTC')->toDateString()||(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>120)throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $h=$verifiedHistory??app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$asOf);
        if($h['identity']!==$identity||$h['from']!==$from||$h['to']!==$to||$h['as_of']!==$asOf)throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $archive=app(OfficialMarketReferenceArchive::class);
        [$index,$errors,$referenceErrors,$referenceCoverage,$versionsExamined,$totalVersions]=$this->indexEvidence($owner,$from,$to,$asOf);
        [$scheduled,$scheduleErrors]=$this->scheduleEvidence($owner,$from,$to,$asOf);
        foreach($scheduled as $date=>$state)if(isset($index[$date])&&$state!=='SCHEDULED_TRADING')$errors[$date]=$state==='SCHEDULED_NO_TRADING'?'INDEX_SCHEDULE_CONFLICT':'SCHEDULE_VERSION_CONFLICT';
        $coverage=[];$available=[];
        foreach($h['series'] as $s){
            if($s['integrity']!=='RAW_HASH_VERIFIED')continue;
            foreach($s['rows'] as $row)$available[$row['date']][]=$s['source'];
            $coverage[]=['source'=>$s['source'],'observations'=>$s['observations'],'first_date'=>$s['first_date'],'last_date'=>$s['last_date'],'missing_observed_index_dates'=>array_values(array_diff(array_keys($index),array_column($s['rows'],'date')))];
        }
        $gaps=[];$jobs=[];$identityHolds=[];$listingReview=null;
        foreach($index as $date=>$v){
            if(isset($errors[$date]))continue;
            if(isset($available[$date]))continue; // Any verified local source before cutoff: do not spend quota.
            $diagnosis=app(TaiwanLocalHistory::class)->diagnoseDailyDate($owner,$m[1],$date,$asOf);
            $status=$diagnosis['status'];
            $gaps[]=['date'=>$date,'daily_status'=>$status,'index_sha256'=>$v['source_sha256'],'index_observed_at'=>$v['observed_at']];
            if(!$h['source_errors']&&!$referenceErrors&&!$scheduleErrors&&$status==='NO_LOCAL_DAILY_ARCHIVE'&&$date>='2010-01-01'){
                $identityCheck=$this->identityEvidence($owner,$identity,$date,$asOf);
                if($identityCheck['status']==='ELIGIBLE_RESEARCH_ONLY'){
                    // Read source originals once for the whole planning window.
                    $listingReview??=app(CorporateLifecycleSources::class)->taiwanListingReview($owner,$identity,$from,$to,$asOf);
                    $official=CorporateLifecycleSources::listingReviewForDate($listingReview,$date);
                    if($official['status']==='ELIGIBLE_RESEARCH_ONLY')$jobs[]=$m[1].':'.$date;
                    else $identityHolds[$date]=array_replace($identityCheck,['status'=>$official['status'],'official_listing_review'=>$official]);
                }else $identityHolds[$date]=$identityCheck;
            }
        }
        $schedule=$archive->read($owner,TwseTradingSchedule::SOURCE,'ALL',$asOf);
        if($schedule&&($schedule['rights_reference']!==TwseTradingSchedule::RIGHTS||!$schedule['temporal_observation_recorded']))throw new \RuntimeException('II_TWSE_SCHEDULE_LINEAGE');
        return ['identity'=>$identity,'from'=>$from,'to'=>$to,'as_of'=>$asOf,'observed_index_dates'=>array_keys($index),'index_versions_examined'=>$versionsExamined,'index_total_versions'=>$totalVersions,'index_conflicts'=>$errors,'index_reference_errors'=>$referenceErrors,'schedule_reference_errors'=>$scheduleErrors,'schedule_evidence'=>$scheduled,'identity_recovery_holds'=>$identityHolds,'index_reference_coverage'=>$referenceCoverage,'source_coverage'=>$coverage,'source_errors'=>$h['source_errors'],'uncovered_observed_dates'=>$gaps,'recovery_candidates'=>array_slice($jobs,0,50),'calendar_notice'=>$schedule?['source_sha256'=>$schedule['source_sha256'],'acquired_at'=>$schedule['acquired_at'],'entries'=>$schedule['observations'],'first_date'=>$schedule['rows'][0]['date'],'last_date'=>end($schedule['rows'])['date']]:null,'calendar_complete_verified'=>false,'historical_identity_verified'=>false,'total_return_verified'=>false,'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
    }

    /** A bounded local scan, shared by historical planning and operational dispatch.
     * Null cutoff means currently observed originals; not a historical vintage. */
    private function indexEvidence(int $owner,string $from,string $to,?string $asOf):array
    {
        $archive=app(OfficialMarketReferenceArchive::class);
        $index=[];$errors=[];$referenceErrors=[];$referenceCoverage=[];
        // All distinct observed originals whose indexed dates overlap the
        // requested interval participate, including older revisions. No
        // fixed last-N observation window may silently hide conflicts.
        $versionsExamined=0;$totalVersions=0;
        foreach([TwseIndexObservation::SOURCE,TwseDailyIndexCloses::SOURCE] as $source){
            $examined=0;$total=0;$dates=[];$sourceIndex=[];$sourceConflicts=[];
            try{
                $r=app(TwseReferenceDateIndex::class)->scan($owner,$source,$from,$to,$asOf);
                $total=$r['indexed_versions'];$examined=$r['versions_examined'];
                foreach($r['versions'] as $v){
                    foreach($v['rows'] as $row){
                        if($source===TwseDailyIndexCloses::SOURCE&&$row['index']!=='TAIEX_PRICE')continue;
                        $d=$row['date'];if($d<$from||$d>$to)continue;
                        $value=$source===TwseDailyIndexCloses::SOURCE?$row['close']:$row['values']['close'];
                        $dates[$d]=true;
                        if(isset($sourceIndex[$d])&&(float)$sourceIndex[$d]['close']!==(float)$value)$sourceConflicts[$d]='INDEX_VERSION_CONFLICT';
                        $sourceIndex[$d]??=['date'=>$d,'close'=>$value,'source'=>$source,'source_sha256'=>$v['source_sha256'],'observed_at'=>$v['acquired_at']];
                    }
                }
                foreach($sourceIndex as $d=>$v){
                    if(isset($index[$d])&&(float)$index[$d]['close']!==(float)$v['close'])$errors[$d]='INDEX_VERSION_CONFLICT';
                    $index[$d]??=$v;
                }
                $errors=array_replace($errors,$sourceConflicts);
            }catch(\Throwable $e){
                $referenceErrors[$source]=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TAIWAN_INDEX_REFERENCE_REVIEW';
                $dates=[];
            }
            $referenceCoverage[$source]=['versions_examined'=>$examined,'total_versions'=>$total,'observed_dates'=>array_keys($dates),'scan_truncated'=>isset($referenceErrors[$source]),'scope'=>'DISTINCT_ORIGINALS_BY_DATE'];
            $versionsExamined+=$examined;$totalVersions+=$total;
        }
        ksort($index);
        return [$index,$errors,$referenceErrors,$referenceCoverage,$versionsExamined,$totalVersions];
    }

    /** Explicit trading/non-trading notices only. Named holidays without
     * unambiguous semantics are not inferred closures. A changed notice
     * remains a review condition, not a silently superseded record. */
    private function scheduleEvidence(int $owner,string $from,string $to,?string $asOf):array
    {
        $days=[];$errors=[];
        try{
            $r=app(TwseReferenceDateIndex::class)->scan($owner,TwseTradingSchedule::SOURCE,$from,$to,$asOf);
            foreach($r['versions'] as $v)foreach($v['rows'] as $row){
                $date=$row['date'];$kind=$row['kind'];
                if($date<$from||$date>$to||!in_array($kind,['SCHEDULED_TRADING','SCHEDULED_NO_TRADING'],true))continue;
                if(isset($days[$date])&&$days[$date]!==$kind)$days[$date]='SCHEDULE_VERSION_CONFLICT';
                else $days[$date]??=$kind;
            }
        }catch(\Throwable $e){$errors[TwseTradingSchedule::SOURCE]=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_TWSE_SCHEDULE_REVIEW';}
        ksort($days);
        return [$days,$errors];
    }
    /** Attested aliases and lifecycle events may veto an acquisition, but
     * lack of an attestation never proves continuity. Keep unknown aliases
     * eligible only for isolated source-reported research, not model inputs. */
    private function identityEvidence(int $owner,string $identity,string $date,?string $asOf):array
    {
        $base=['status'=>'ELIGIBLE_RESEARCH_ONLY','mapping_status'=>'MISSING','lifecycle_status'=>'MISSING','mapping_sources'=>[],'lifecycle_sources'=>[],'historical_identity_verified'=>false];
        try{
            $ref=app(HistoricalMarketReferenceEvidence::class);
            $mapping=$ref->covering($owner,'security_identity',$identity,$date,$date,$asOf);
            $life=$ref->covering($owner,'lifecycle',$identity,$date,$date,$asOf);
            $base['mapping_status']=$mapping['status'];$base['lifecycle_status']=$life['status'];
            $base['mapping_sources']=array_column($mapping['sources'],'sha256');
            $base['lifecycle_sources']=array_column($life['sources'],'sha256');
            if(in_array($mapping['status'],['CONFLICT','PARTIAL_COVERAGE'],true)||in_array($life['status'],['CONFLICT','PARTIAL_COVERAGE'],true))$base['status']='SECURITY_REFERENCE_CONFLICT';
            elseif($mapping['status']==='OWNER_ATTESTED_REFERENCE'&&($mapping['rows'][0]['listing_status']??null)!=='LISTED')$base['status']='SECURITY_LISTING_REVIEW';
            elseif(!empty($life['rows']))$base['status']='SECURITY_LIFECYCLE_REVIEW';
            elseif($mapping['status']==='OWNER_ATTESTED_REFERENCE'){
                $gleif=app(GleifIsinIssuerSource::class)->forMapping($owner,$mapping['rows'][0],$asOf);
                $base['isin_issuer_evidence']=$gleif===null?null:array_intersect_key($gleif,array_flip(['isin','status','source_sha256','observed_at','change_review']));
                if(GleifIsinIssuerSource::requiresReview($gleif))$base['status']='SECURITY_ISSUER_RELATION_REVIEW';
                else{
                    $figi=app(OpenFigiPairSource::class)->forMapping($owner,$identity,$mapping['rows'][0],$asOf);
                    $base['figi_pair_evidence']=$figi===null?null:array_intersect_key($figi,array_flip(['subject','query_scope','status','source_sha256','observed_at','change_review']));
                    if(OpenFigiPairSource::requiresReview($figi))$base['status']='SECURITY_FIGI_PAIR_REVIEW';
                }
            }
        }catch(\Throwable){$base['status']='SECURITY_REFERENCE_REVIEW';}
        return $base;
    }

    /** Recheck queued recovery using current originals, including observations
     * received after planning. Manual explicit acquisitions may lack an observed
     * index date, but no acquisition may override a known conflict or corrupt source. */
    public function dispatchEvidence(int $owner,string $identity,bool $requireObserved):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $spec=FinMindDatedRecovery::spec($identity);$date=$spec['date'];
        [$index,$conflicts,$errors]=$this->indexEvidence($owner,$date,$date,null);
        $status='ELIGIBLE';
        if($errors)$status='INDEX_REFERENCE_REVIEW';
        elseif(isset($conflicts[$date]))$status='INDEX_VERSION_CONFLICT';
        else{
            [$scheduled,$scheduleErrors]=$this->scheduleEvidence($owner,$date,$date,null);
            if($scheduleErrors)$status='SCHEDULE_REFERENCE_REVIEW';
            elseif(($scheduled[$date]??null)==='SCHEDULE_VERSION_CONFLICT')$status='SCHEDULE_VERSION_CONFLICT';
            elseif(($scheduled[$date]??null)==='SCHEDULED_NO_TRADING')$status='SCHEDULED_NO_TRADING';
            if($status==='ELIGIBLE'&&$requireObserved&&!isset($index[$date]))$status='OBSERVED_INDEX_DATE_REQUIRED';
        }
        $identityCheck=null;
        if($status==='ELIGIBLE'){
            $identityCheck=$this->identityEvidence($owner,$spec['code'].'@XTAI',$date,null);
            if($identityCheck['status']!=='ELIGIBLE_RESEARCH_ONLY')$status=$identityCheck['status'];
            else{
                $official=CorporateLifecycleSources::listingReviewForDate(app(CorporateLifecycleSources::class)->taiwanListingReview($owner,$spec['code'].'@XTAI',$date,$date,null),$date);
                $identityCheck['official_listing_review']=$official;
                if($official['status']!=='ELIGIBLE_RESEARCH_ONLY')$status=$official['status'];
            }
        }
        return ['status'=>$status,'date'=>$date,'identity_evidence'=>$identityCheck,'requests'=>0,'historical_identity_verified'=>false];
    }

    /** Seed from an explicitly enabled prospective research plan and a bounded
     * rotation of saved cases. Cache is only a planning throttle, never a
     * source of evidence or a substitute for the durable queue. */
    /** Stable round-robin across the bounded target/proxy/case scopes.
     * Existing durable jobs (including holds) must not consume the budget
     * for new jobs. No mutation or automatic reopening of review states. */
    public static function selectNewRecoveryJobs(array $groups,array $existing,int $limit=50):array
    {
        if($limit<1||$limit>50||count($groups)>5)throw new \InvalidArgumentException('II_TAIWAN_PLAN_LIMIT');
        $seen=array_fill_keys($existing,true);$pending=[];
        foreach($groups as $group){
            if(!is_array($group)||count($group)>50)throw new \InvalidArgumentException('II_TAIWAN_PLAN_LIMIT');
            $available=[];
            foreach($group as $id){
                if(!is_string($id))throw new \InvalidArgumentException('II_FINMIND_DATED_SCOPE');
                FinMindDatedRecovery::spec($id);
                if(isset($seen[$id]))continue;
                $seen[$id]=true;$available[]=$id;
            }
            $pending[]=$available;
        }
        $selected=[];
        for($i=0;$i<50&&count($selected)<$limit;$i++){
            foreach($pending as $group){
                if(isset($group[$i]))$selected[]=$group[$i];
                if(count($selected)>=$limit)break;
            }
        }
        return $selected;
    }
    public function seedActive(int $owner):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_TAIWAN_COVERAGE_SCOPE');
        $p=DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>FinMindDatedRecovery::SOURCE,'enabled'=>true,'rights_reference'=>FinMindDatedRecovery::RIGHTS])->first();
        if(!$p||$p->status==='BLOCKED_COST')return ['status'=>'DISABLED_OR_BLOCKED','requests'=>0];
        $cache=\Illuminate\Support\Facades\Cache::store();
        $day=now('UTC')->toDateString();
        $key='ii-taiwan-coverage-plan-'.$owner.'-'.$day;
        if($cache->has($key))return ['status'=>'ALREADY_PLANNED','requests'=>0];
        $plan=DB::table('ii_twse_research_plans')->where(['user_id'=>$owner,'enabled'=>true])->first();
        $ids=$plan?[$plan->target,$plan->proxy]:[];
        $cases=array_values(array_unique(DB::table('ii_real_research_cases')->where('user_id',$owner)->where('identity','like','%@XTAI')->orderBy('identity')->pluck('identity')->all()));
        $cases=array_values(array_filter($cases,fn($id)=>preg_match('/^[0-9]{4}@XTAI$/D',$id)&&!in_array($id,$ids,true)));
        // Rotate through cases over UTC days, never pretend to cover the entire
        // universe in a single cycle. Target/proxy retain priority.
        if($cases){
            $offset=(int)(new \DateTimeImmutable($day))->diff(new \DateTimeImmutable('2020-01-01'))->days*3%count($cases);
            $ids=array_merge($ids,array_slice(array_merge(array_slice($cases,$offset),array_slice($cases,0,$offset)),0,3));
        }
        $from=now('UTC')->subDays(30)->toDateString();$to=now('UTC')->subDay()->toDateString();
        $groups=[];$review=[];
        foreach(array_unique($ids) as $identity){
            try{$r=$this->inspect($owner,$identity,$from,$to,$day);$groups[]=$r['recovery_candidates'];}
            catch(\Throwable){$review[]=$identity;}
        }
        $discovered=array_values(array_unique(array_merge([],...$groups)));
        $existing=$discovered?DB::table('ii_extended_history_jobs')->where(['user_id'=>$owner,'source'=>FinMindDatedRecovery::SOURCE])->whereIn('identity',$discovered)->pluck('identity')->all():[];
        $jobs=self::selectNewRecoveryJobs($groups,$existing);
        $seed=$jobs?app(ExtendedHistoryQueue::class)->seed($owner,FinMindDatedRecovery::SOURCE,$jobs):['inserted'=>0,'candidates'=>0,'requests'=>0];
        $cache->put($key,true,now('UTC')->addDay()->startOfDay());
        return ['status'=>'PLANNED','identities_examined'=>count(array_unique($ids)),'review_identities'=>$review,'inserted'=>$seed['inserted'],'candidates'=>count($jobs),'discovered_candidates'=>count($discovered),'already_enrolled'=>count($existing),'remaining_new_candidates'=>max(0,count($discovered)-count($existing)-count($jobs)),'requests'=>0];
    }
}
