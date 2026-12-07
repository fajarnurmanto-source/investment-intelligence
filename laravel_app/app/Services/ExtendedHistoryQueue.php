<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/** Laravel-native bounded durable coordinator for already allowlisted sources.
 * Scope-specific owner rights required. No automatic billing, no cross-identity
 * fallback, no inference of official coverage from a stored file. */
final class ExtendedHistoryQueue
{
    public const IDENTITY_SOURCES=[GleifIsinIssuerSource::SOURCE,OpenFigiPairSource::SOURCE];
    public const IDENTITY_INTERVAL_DAYS=30;
    public const IDENTITY_SCOPE_LIMIT=20;
    public const REFERENCE_SOURCES=['TWSE_ISSUER_PROFILES',TwseIncomeEvidence::SOURCE,TwseBalanceEvidence::SOURCE,TwseMonthlyRevenueEvidence::SOURCE,TwseDividendDistributions::SOURCE,'TWSE_ACTION_NOTICES','TWSE_DELISTINGS','TWSE_LISTINGS',TwseIndexObservation::SOURCE,TwseDailyIndexCloses::SOURCE,TwseMaterialNotices::SOURCE,TwseTradingSchedule::SOURCE];
    public static function referenceIntervalDays(string $source):int{return in_array($source,['TWSE_ACTION_NOTICES',TwseDividendDistributions::SOURCE,TwseIndexObservation::SOURCE,TwseDailyIndexCloses::SOURCE,TwseMaterialNotices::SOURCE],true)?1:7;}
    public static function identityRights(string $source):string{
        return match($source){
            GleifIsinIssuerSource::SOURCE=>GleifIsinIssuerSource::RIGHTS,
            OpenFigiPairSource::SOURCE=>OpenFigiPairSource::RIGHTS,
            default=>throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_SOURCE')
        };
    }
    /** Reviewed provider metadata, not a second owner authorization.
     * Unknown or dataset-specific rights are never inferred. */
    public static function knownRights(string $source):?string{
        return CorporateLifecycleSources::TWSE_RIGHTS[$source]??match($source){
            'TWSE_ISSUER_PROFILES'=>IssuerReferenceProfiles::TWSE_RIGHTS,
            TwseIncomeEvidence::SOURCE=>TwseIncomeEvidence::RIGHTS,
            TwseBalanceEvidence::SOURCE=>TwseBalanceEvidence::RIGHTS,
            TwseMonthlyRevenueEvidence::SOURCE=>TwseMonthlyRevenueEvidence::RIGHTS,
            TwseDividendDistributions::SOURCE=>TwseDividendDistributions::RIGHTS,
            TwseIndexObservation::SOURCE=>TwseIndexObservation::RIGHTS,
            TwseDailyIndexCloses::SOURCE=>TwseDailyIndexCloses::RIGHTS,
            TwseMaterialNotices::SOURCE=>TwseMaterialNotices::RIGHTS,
            TwseTradingSchedule::SOURCE=>TwseTradingSchedule::RIGHTS,
            EcbReferenceRates::SOURCE=>EcbReferenceRates::RIGHTS,
            BlsCpiSeriesSource::SOURCE=>BlsCpiSeriesSource::RIGHTS,
            FinMindDatedRecovery::SOURCE=>FinMindDatedRecovery::RIGHTS,
            FinMindDividendHistory::SOURCE=>FinMindDividendHistory::RIGHTS,
            FinMindRevenueHistory::SOURCE=>FinMindRevenueHistory::RIGHTS,
            GleifIsinIssuerSource::SOURCE=>GleifIsinIssuerSource::RIGHTS,
            OpenFigiPairSource::SOURCE=>OpenFigiPairSource::RIGHTS,
            'SEC_FACTS'=>SecFundamentalArchive::RIGHTS,
            SecDailyFilingIndex::SOURCE=>SecDailyFilingIndex::RIGHTS,
            default=>null
        };
    }
    private function isIdentityReference(string $source):bool{return in_array($source,self::IDENTITY_SOURCES,true);}
    private function identityPilot(int $owner,string $source,string $id,bool $continuing=false):array{
        $archive=app(OfficialMarketReferenceArchive::class);
        $local=$archive->read($owner,$source,$id);
        if(!$local||!($local['temporal_observation_recorded']??false)||$local['rights_reference']!==self::identityRights($source))throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_PILOT_REQUIRED');
        // Existing qualified scopes may observe disappearance or change.
        // Do not erase a valid negative observation, and do not enroll it.
        if(!$continuing){
            $evidence=$source===GleifIsinIssuerSource::SOURCE
                ?app(GleifIsinIssuerSource::class)->inspect($owner,$id)
                :app(OpenFigiPairSource::class)->inspect($owner,$id);
            if(($evidence['change_review']['review_required']??false)||!in_array($evidence['status'],['CURRENT_ISSUER_RELATION_ONLY','CURRENT_PAIR_CORROBORATED','CURRENT_COMPOSITE_PAIR_CORROBORATED'],true))throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_POSITIVE_PILOT_REQUIRED');
        }
        return $local;
    }
    private function identitySelection(int $owner,string $source,?array $selected):array{
        if($selected===null||!array_is_list($selected)||count($selected)<1||count($selected)>self::IDENTITY_SCOPE_LIMIT)throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_SELECTION');
        $ids=[];
        foreach($selected as $id){
            if(!is_string($id)||isset($ids[$id]))throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_SELECTION');
            $this->identityPilot($owner,$source,$id);$ids[$id]=$id;
        }
        return array_values($ids);
    }
    private function identityCostBlocked(string $source):bool{
        return $this->isIdentityReference($source)&&DB::table('ii_official_market_reference_runs')->where(['source'=>$source,'status'=>'BLOCKED_COST'])->exists();
    }
    private function isReference(string $source):bool{return in_array($source,self::REFERENCE_SOURCES,true);}
    private function referencePilot(int $owner,string $source,bool $continuing=false):array{
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,$source,'ALL');
        if(!$r||($r['observations']<1&&!($continuing&&(isset(CorporateLifecycleSources::TWSE_RIGHTS[$source])||$source===TwseMaterialNotices::SOURCE)))||!($r['temporal_observation_recorded']??false))throw new \InvalidArgumentException('II_TWSE_REFERENCE_PILOT_REQUIRED');
        if(isset(CorporateLifecycleSources::TWSE_RIGHTS[$source])&&$r['rights_reference']!==CorporateLifecycleSources::TWSE_RIGHTS[$source])throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
        if($source===TwseTradingSchedule::SOURCE&&$r['rights_reference']!==TwseTradingSchedule::RIGHTS)throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
        if($source===TwseMaterialNotices::SOURCE&&$r['rights_reference']!==TwseMaterialNotices::RIGHTS)throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
        if($source===TwseIndexObservation::SOURCE&&$r['rights_reference']!==TwseIndexObservation::RIGHTS)throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
        if($source===TwseDailyIndexCloses::SOURCE&&($r['rights_reference']!==TwseDailyIndexCloses::RIGHTS||$r['observations']!==4))throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
        return $r;
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_EXTENDED_QUEUE_OWNER');
    }
    private function source(string $source):void{
        if(!in_array($source,array_merge(['IDX','FRED',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE,'SEC_FACTS',FinMindDatedRecovery::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],self::REFERENCE_SOURCES,self::IDENTITY_SOURCES),true))throw new \InvalidArgumentException('II_EXTENDED_QUEUE_SOURCE');
    }
    private function lock(int $owner,string $source){
        return Cache::lock('ii-extended-queue-'.$owner.'-'.$source,180);
    }
    /** Standing single-owner authorization for qualified public reference
     * sources. Enroll only absent policies; explicit disable and all provider
     * stops are preserved. No manual pilot or permission string required. */
    public function enrollPublicReferences(int $owner):array{
        $this->owner($owner);$added=0;
        foreach(self::REFERENCE_SOURCES as $source){
            $rights=self::knownRights($source);
            if($rights===null||$this->providerGate($source)['blocked_cost'])continue;
            $key=['user_id'=>$owner,'source'=>$source];
            $added+=DB::transaction(function()use($key,$rights){
                if(DB::table('ii_extended_history_policies')->where($key)->exists())return 0;
                $n=DB::table('ii_extended_history_policies')->insertOrIgnore($key+['enabled'=>true,'rights_reference'=>$rights,'status'=>'READY','next_at'=>null]);
                if($n)DB::table('ii_extended_history_jobs')->insertOrIgnore($key+['identity'=>'ALL','status'=>'QUEUED','attempts'=>0]);
                return $n;
            });
        }
        return ['status'=>'PUBLIC_REFERENCES_ENROLLED','inserted'=>$added,'requests'=>0];
    }
    /** Automatically enroll locally known TWSE codes. Existing policy and
     * job states are preserved. Target and saved cases are inserted first. */
    public function enrollDividendHistory(int $owner):array{
        return $this->enrollIssuerHistory($owner,FinMindDividendHistory::SOURCE);
    }
    public function enrollRevenueHistory(int $owner):array{
        return $this->enrollIssuerHistory($owner,FinMindRevenueHistory::SOURCE);
    }
    private function enrollIssuerHistory(int $owner,string $source):array{
        $this->owner($owner);$key=['user_id'=>$owner,'source'=>$source];
        if($this->providerGate($source)['blocked_cost'])return ['status'=>'BLOCKED_COST','requests'=>0];
        $policy=DB::table('ii_extended_history_policies')->where($key)->first();
        if($policy&&(!$policy->enabled||$policy->status==='BLOCKED_COST'))return ['status'=>'DISABLED_OR_BLOCKED','requests'=>0];
        $day=now('UTC')->toDateString();$cacheKey='ii-finmind-issuer-enroll-'.$source.'-'.$owner.'-'.$day;
        if(Cache::has($cacheKey))return ['status'=>'ALREADY_ENROLLED_TODAY','requests'=>0];
        $plan=DB::table('ii_twse_research_plans')->where(['user_id'=>$owner,'enabled'=>true])->first();
        $ids=$plan?[$plan->target,$plan->proxy]:[];
        $ids=array_merge($ids,DB::table('ii_real_research_cases')->where('user_id',$owner)->where('identity','like','%@XTAI')->distinct()->orderBy('identity')->pluck('identity')->all());
        if($source===FinMindDividendHistory::SOURCE)$ids=array_merge($ids,array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity'));
        $codes=[];
        foreach($ids as $id)if(is_string($id)&&preg_match('/^([0-9]{4})@XTAI$/D',$id,$match))$codes[$match[1]]=$match[1];
        if(!$codes)return ['status'=>'NO_LOCAL_ISSUER_SCOPE','requests'=>0];
        $added=DB::transaction(function()use($key,$codes){
            DB::table('ii_extended_history_policies')->insertOrIgnore($key+['enabled'=>true,'rights_reference'=>self::knownRights($key['source']),'status'=>'READY','next_at'=>null]);
            if(!DB::table('ii_extended_history_policies')->where($key)->where('enabled',true)->where('status','<>','BLOCKED_COST')->exists())return 0;
            $n=0;
            foreach(array_chunk(array_values($codes),100) as $chunk)$n+=DB::table('ii_extended_history_jobs')->insertOrIgnore(array_map(fn($code)=>$key+['identity'=>$code,'status'=>'QUEUED','attempts'=>0],$chunk));
            return $n;
        });
        Cache::put($cacheKey,true,now('UTC')->addDay()->startOfDay());
        return ['status'=>$source===FinMindDividendHistory::SOURCE?'DIVIDEND_HISTORY_ENROLLED':'REVENUE_HISTORY_ENROLLED','candidates'=>count($codes),'inserted'=>$added,'requests'=>0];
    }
    public function configure(int $owner,string $source,bool $enabled,string $rights=''):array{
        $this->owner($owner);$this->source($source);$rights=trim($rights);
        if($enabled&&$rights==='')$rights=self::knownRights($source)??'';
        if($enabled&&(strlen($rights)<20||strlen($rights)>500))throw new \InvalidArgumentException('II_EXTENDED_QUEUE_RIGHTS');
        return $this->lock($owner,$source)->block(2,function()use($owner,$source,$enabled,$rights){
            $this->owner($owner);
            if($enabled&&$this->isIdentityReference($source))throw new \InvalidArgumentException('II_IDENTITY_VERIFIED_ACTIVATION_REQUIRED');
            if($enabled&&$source===BlsCpiSeriesSource::SOURCE)throw new \InvalidArgumentException('II_BLS_VERIFIED_ACTIVATION_REQUIRED');
            if($enabled&&$source===EcbReferenceRates::SOURCE&&$rights!==EcbReferenceRates::RIGHTS)throw new \InvalidArgumentException('II_ECB_QUEUE_RIGHTS');
            if($enabled&&$source===FinMindDatedRecovery::SOURCE&&$rights!==FinMindDatedRecovery::RIGHTS)throw new \InvalidArgumentException('II_FINMIND_DATED_POLICY');
            if($enabled&&$this->isReference($source)&&$this->referencePilot($owner,$source)['rights_reference']!==$rights)throw new \InvalidArgumentException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
            $key=['user_id'=>$owner,'source'=>$source];
            $old=DB::table('ii_extended_history_policies')->where($key)->first();
            DB::table('ii_extended_history_policies')->updateOrInsert($key,[
                'enabled'=>$enabled,'rights_reference'=>$enabled?$rights:($old->rights_reference??''),
                'status'=>$old->status??'READY','next_at'=>$old->next_at??null]);
            return ['status'=>'CONFIGURED','enabled'=>$enabled,'requests'=>0];
        });
    }
    /** One explicit opt-in operation for qualified new reference scopes.
     * Seed and enable atomically, with no acquisition and no resetting jobs.
     * A disabled policy must not revive unselected existing jobs. */
    public function activateVerified(int $owner,string $source,string $rights,?array $selected=null):array{
        $this->owner($owner);$this->source($source);
        if(trim($rights)==='')$rights=self::knownRights($source)??'';
        if(!in_array($source,array_merge(['TWSE_LISTINGS',TwseTradingSchedule::SOURCE,EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE],self::IDENTITY_SOURCES),true))throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_SOURCE');
        return $this->lock($owner,$source)->block(2,function()use($owner,$source,$rights,$selected){
            $this->owner($owner);
            return DB::transaction(function()use($owner,$source,$rights,$selected){
                $key=['user_id'=>$owner,'source'=>$source];
                $old=DB::table('ii_extended_history_policies')->where($key)->first();
                $referenceBlocked=$this->isReference($source)&&DB::table('ii_official_market_reference_runs')->where(['source'=>$source,'status'=>'BLOCKED_COST'])->exists();
                if(($old->status??null)==='BLOCKED_COST'||$referenceBlocked||$this->identityCostBlocked($source)||$this->extendedCostBlocked($source))return ['status'=>'BLOCKED_COST','enabled'=>(bool)($old->enabled??false),'requests'=>0];
                if($source===EcbReferenceRates::SOURCE){
                    if($rights!==EcbReferenceRates::RIGHTS||$selected===null||!array_is_list($selected)||count($selected)<1||count($selected)>count(EcbReferenceRates::CURRENCIES)||count(array_unique($selected,SORT_REGULAR))!==count($selected))throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_SCOPE');
                    foreach($selected as $id){
                        if(!is_string($id))throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_SCOPE');
                        $this->ecbPilot($owner,$id);
                    }
                    $ids=$selected;
                }elseif($source===BlsCpiSeriesSource::SOURCE){
                    if($rights!==BlsCpiSeriesSource::RIGHTS)throw new \InvalidArgumentException('II_BLS_QUEUE_RIGHTS');
                    $ids=$this->blsSelection($owner,$selected);
                }elseif($this->isIdentityReference($source)){
                    if($rights!==self::identityRights($source))throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_RIGHTS');
                    $ids=$this->identitySelection($owner,$source,$selected);
                }else{
                    if($selected!==null||$this->referencePilot($owner,$source)['rights_reference']!==$rights)throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_SCOPE');
                    $ids=['ALL'];
                }
                $jobs=DB::table('ii_extended_history_jobs')->where($key);
                if($jobs->whereNotIn('identity',$ids)->exists()&&!($old->enabled??false))throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_EXISTING_SCOPE');
                if(($old->enabled??false)&&$old->rights_reference!==$rights)throw new \InvalidArgumentException('II_VERIFIED_ACTIVATION_RIGHTS');
                if($this->isIdentityReference($source)){
                    // Enrollment is the only path to insert identity jobs.
                    // Bound the full durable scope, not just the new batch.
                    $existing=DB::table('ii_extended_history_jobs')->where($key)->pluck('identity')->all();
                    if(count(array_unique(array_merge($existing,$ids)))>self::IDENTITY_SCOPE_LIMIT)throw new \InvalidArgumentException('II_IDENTITY_REFERENCE_SELECTION');
                    $seed=['inserted'=>DB::table('ii_extended_history_jobs')->insertOrIgnore(array_map(fn($id)=>$key+['identity'=>$id,'status'=>'QUEUED','attempts'=>0],$ids))];
                }else $seed=$this->seed($owner,$source,$selected);
                DB::table('ii_extended_history_policies')->updateOrInsert($key,['enabled'=>true,'rights_reference'=>$rights,'status'=>$old->status??'READY','next_at'=>$old->next_at??null]);
                return ['status'=>'VERIFIED_SCOPE_ACTIVATED','enabled'=>true,'source'=>$source,'identities'=>$ids,'inserted'=>$seed['inserted'],'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
            });
        });
    }
    private function ecbPilot(int $owner,string $id):array{
        EcbReferenceRates::url($id);
        $local=app(ExtendedMarketHistory::class)->read($owner,EcbReferenceRates::SOURCE,$id);
        if(!$local||!($local['temporal_observation_recorded']??false)||$local['observations']<1||($local['metadata']['rights_reference']??null)!==EcbReferenceRates::RIGHTS)throw new \InvalidArgumentException('II_ECB_SERIES_PILOT_REQUIRED');
        return $local;
    }
    private function blsPilot(int $owner,string $id):array{
        BlsCpiSeriesSource::url($id);
        $local=app(ExtendedMarketHistory::class)->read($owner,BlsCpiSeriesSource::SOURCE,$id);
        if(!$local||!($local['temporal_observation_recorded']??false)||$local['observations']<1||($local['rights_reference']??null)!==BlsCpiSeriesSource::RIGHTS)throw new \InvalidArgumentException('II_BLS_SERIES_PILOT_REQUIRED');
        return $local;
    }
    private function blsSelection(int $owner,?array $selected):array{
        if($selected===null||!array_is_list($selected)||count($selected)<1||count($selected)>count(BlsCpiSeriesSource::SERIES))throw new \InvalidArgumentException('II_BLS_QUEUE_SELECTION');
        $ids=[];
        foreach($selected as $id){
            if(!is_string($id)||isset($ids[$id]))throw new \InvalidArgumentException('II_BLS_QUEUE_SELECTION');
            $this->blsPilot($owner,$id);$ids[$id]=$id;
        }
        return array_values($ids);
    }
    private function extendedCostBlocked(string $source):bool{
        return in_array($source,['IDX','FRED',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE],true)&&DB::table('ii_market_history_runs')->where(['source'=>$source,'status'=>'BLOCKED_COST'])->exists();
    }
    /** Read the same durable provider gates used by acquisition. This is a
     * network restriction, not a reason to skip verified local reuse. */
    private function providerGate(string $source,?int $owner=null,?string $id=null):array{
        $queries=[];
        if($this->isReference($source)||$this->isIdentityReference($source)){
            $queries[]=[DB::table('ii_official_market_reference_runs')->where('source',$source),'next_at',null];
        }elseif($source==='SEC_FACTS'){
            $queries[]=[DB::table('ii_sec_fundamental_limits')->where('provider','SEC'),'next_attempt_at',null];
        }elseif(in_array($source,[FinMindDatedRecovery::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)){
            $states=['PENDING','STORED','WAIT_QUOTA','ACCESS_DENIED'];
            $queries[]=[DB::table('ii_finmind_history_receipts'),'next_attempt_at',$states];
            $queries[]=[DB::table('ii_market_history_runs')->whereIn('source',[FinMindDatedRecovery::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE]),'next_at',$states];
        }elseif(in_array($source,['IDX','FRED',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE],true)){
            $queries[]=[DB::table('ii_market_history_runs')->where('source',$source),'next_at',$source===BlsCpiSeriesSource::SOURCE?null:['WAIT_QUOTA','ACCESS_DENIED','PENDING']];
        }
        $blocked=false;$until=null;$now=now('UTC')->format('Y-m-d H:i:s');
        foreach($queries as [$query,$column,$states]){
            $blocked=$blocked||(clone $query)->where('status','BLOCKED_COST')->exists();
            $wait=(clone $query)->where($column,'>',$now);
            if($states!==null)$wait->whereIn('status',$states);
            $next=$wait->max($column);
            if(is_string($next)&&($until===null||$next>$until))$until=$next;
        }
        if($owner!==null&&$id!==null&&in_array($source,['IDX','FRED',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE,FinMindDatedRecovery::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)){
            $next=DB::table('ii_market_history_runs')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$id])->where('next_at','>',$now)->max('next_at');
            if(is_string($next)&&($until===null||$next>$until))$until=$next;
        }
        return ['blocked_cost'=>$blocked,'network_not_before'=>$blocked?null:$until];
    }
    public function seed(int $owner,string $source,?array $selected=null):array{
        $this->owner($owner);$this->source($source);
        if($this->isIdentityReference($source))throw new \InvalidArgumentException('II_IDENTITY_VERIFIED_ACTIVATION_REQUIRED');
        if($this->isReference($source)){
            if($selected!==null)throw new \InvalidArgumentException('II_EXTENDED_QUEUE_SELECTION');
            $this->referencePilot($owner,$source);
            $ids=['ALL'];
        }elseif(in_array($source,[FinMindDatedRecovery::SOURCE,FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)){
            if($selected===null||!array_is_list($selected)||count($selected)<1||count($selected)>50)throw new \InvalidArgumentException('II_FINMIND_DATED_SCOPE');
            $ids=array_values(array_unique($selected));
        }elseif($source===EcbReferenceRates::SOURCE){
            // The default seed stays at the three previously approved series.
            // Explicit expansion does not make an untested currency a recurring job.
            if($selected===null)$ids=EcbReferenceRates::BASE_CURRENCIES;
            else{
                if(!array_is_list($selected)||count($selected)<1||count($selected)>count(EcbReferenceRates::CURRENCIES))throw new \InvalidArgumentException('II_ECB_QUEUE_SELECTION');
                $ids=[];
                foreach($selected as $id){
                    if(!is_string($id)||isset($ids[$id]))throw new \InvalidArgumentException('II_ECB_QUEUE_SELECTION');
                    EcbReferenceRates::url($id);
                    if(!in_array($id,EcbReferenceRates::BASE_CURRENCIES,true))$this->ecbPilot($owner,$id);
                    $ids[$id]=$id;
                }
                $ids=array_values($ids);
                $expanded=array_diff($ids,EcbReferenceRates::BASE_CURRENCIES);
                if($expanded&&DB::table('ii_extended_history_policies')->where(['user_id'=>$owner,'source'=>$source,'enabled'=>true])->where('rights_reference','<>',EcbReferenceRates::RIGHTS)->exists())throw new \InvalidArgumentException('II_ECB_QUEUE_RIGHTS');
            }
        }elseif($source===BlsCpiSeriesSource::SOURCE){
            $ids=$this->blsSelection($owner,$selected);
        }elseif($source==='SEC_FACTS'){
            if($selected===null||!array_is_list($selected)||count($selected)<1||count($selected)>50)throw new \InvalidArgumentException('II_SEC_QUEUE_SELECTION');
            $reference=app(OfficialMarketReferenceArchive::class)->read($owner,'SEC_TICKERS','ALL');
            $known=array_fill_keys(array_column($reference['rows']??[],'issuer_id'),true);
            $ids=[];
            foreach($selected as $cik){
                if(!is_string($cik)||!preg_match('/^[0-9]{1,10}$/D',$cik)||(int)$cik<1)throw new \InvalidArgumentException('II_SEC_QUEUE_SELECTION');
                $id=str_pad($cik,10,'0',STR_PAD_LEFT);
                if(isset($ids[$id])||(!isset($known['SEC:'.$id])&&!app(SecFundamentalArchive::class)->read($owner,$id,true)))throw new \InvalidArgumentException('II_SEC_QUEUE_UNVERIFIED_CIK');
                $ids[$id]=$id;
            }
            $ids=array_values($ids);
        }else{
            if($selected!==null)throw new \InvalidArgumentException('II_EXTENDED_QUEUE_SELECTION');
            $ids=match($source){'FRED'=>array_keys(ExtendedMarketHistory::FRED),default=>array_unique(array_merge(array_keys(app(IdxHistoricalCatalog::class)->entries()),array_keys(IdxHistoricalSnapshotSource::BLOBS)))};
        }
        sort($ids,SORT_STRING);$n=0;
        foreach(array_chunk($ids,100) as $chunk){
            if($source!=='SEC_FACTS'&&!$this->isReference($source))foreach($chunk as $id)ExtendedMarketHistory::spec($source,(string)$id);
            $n+=DB::table('ii_extended_history_jobs')->insertOrIgnore(array_map(fn($id)=>['user_id'=>$owner,'source'=>$source,'identity'=>(string)$id,'status'=>'QUEUED','attempts'=>0],$chunk));
        }
        return ['status'=>'SEEDED_NOT_ACTIVATED','source'=>$source,'candidates'=>count($ids),'inserted'=>$n,'requests'=>0];
    }
    public function tick(int $owner,string $source):array{
        $this->owner($owner);$this->source($source);
        return $this->lock($owner,$source)->block(2,function()use($owner,$source){
            $this->owner($owner);
            $key=['user_id'=>$owner,'source'=>$source];$pol=DB::table('ii_extended_history_policies')->where($key);$p=$pol->first();
            if(!$p||!$p->enabled)return ['status'=>'DISABLED','requests'=>0];
            if($p->status==='BLOCKED_COST'||$this->providerGate($source)['blocked_cost'])return ['status'=>'BLOCKED_COST','requests'=>0];
            // Repair only mutable metadata of an already enabled owner
            // policy, not original archives, enablement or provider stops.
            $known=self::knownRights($source);
            if($known!==null&&$p->rights_reference!==$known){
                $pol->update(['rights_reference'=>$known]);
                $p->rights_reference=$known;
            }
            if(trim($p->rights_reference)==='')return ['status'=>'DISABLED','requests'=>0];
            if($p->next_at&&$p->next_at>now('UTC')->format('Y-m-d H:i:s'))return ['status'=>'COOLDOWN','requests'=>0];
            if($source===FinMindDatedRecovery::SOURCE){
                if($p->rights_reference!==FinMindDatedRecovery::RIGHTS)return ['status'=>'HOLD_FINMIND_DATED_QUEUE_RIGHTS','requests'=>0];
                app(TaiwanMarketCoverage::class)->seedActive($owner);
            }
            $j=DB::table('ii_extended_history_jobs')->where($key)->whereIn('status',(in_array($source,[EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE,'SEC_FACTS',FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)||$this->isReference($source)||$this->isIdentityReference($source))?['QUEUED','RETRY','PENDING','STORED']:['QUEUED','RETRY','PENDING'])->where(fn($q)=>$q->whereNull('next_at')->orWhere('next_at','<=',now('UTC')))->when(in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true),fn($query)=>$query->orderByRaw('CASE WHEN next_at IS NULL THEN 0 ELSE 1 END')->orderBy('next_at'))->orderBy('id')->first();
            if(!$j)return ['status'=>'IDLE','requests'=>0];
            if($source===EcbReferenceRates::SOURCE&&!in_array($j->identity,EcbReferenceRates::BASE_CURRENCIES,true)&&$p->rights_reference!==EcbReferenceRates::RIGHTS)return ['status'=>'HOLD_ECB_QUEUE_RIGHTS','requests'=>0];
            if($source===BlsCpiSeriesSource::SOURCE&&$p->rights_reference!==BlsCpiSeriesSource::RIGHTS)return ['status'=>'HOLD_BLS_QUEUE_RIGHTS','requests'=>0];
            if($this->isIdentityReference($source)&&$p->rights_reference!==self::identityRights($source))return ['status'=>'HOLD_IDENTITY_QUEUE_RIGHTS','requests'=>0];
            if($source==='SEC_FACTS'&&!filter_var((string)getenv('II_SEC_CONTACT'),FILTER_VALIDATE_EMAIL))return ['status'=>'HOLD_SEC_CONTACT_REQUIRED','requests'=>0];
            $job=DB::table('ii_extended_history_jobs')->where('id',$j->id)->where($key);
            // Pre-commit a retry lease and provider throttle before network I/O.
            $job->update(['status'=>'PENDING','next_at'=>now('UTC')->addHours(6)]);
            $pol->update(['next_at'=>now('UTC')->addMinutes(5)]);
            try{
                if($this->isReference($source)){
                    if(DB::table('ii_official_market_reference_runs')->where(['source'=>$source,'status'=>'BLOCKED_COST'])->exists()){
                        $r=['status'=>'BLOCKED_COST','requests'=>0];
                    }else{
                        if($j->identity!=='ALL'||$p->rights_reference!==self::knownRights($source))throw new \RuntimeException('II_TWSE_REFERENCE_RIGHTS_MISMATCH');
                        $local=app(OfficialMarketReferenceArchive::class)->read($owner,$source,'ALL');
                        if(!$local){
                            $r=app(OfficialMarketReferenceArchive::class)->acquire($owner,$source,'ALL',$p->rights_reference);
                        }else{
                        $local=$this->referencePilot($owner,$source,true);
                        if($local['acquired_at']>now('UTC')->subDays(self::referenceIntervalDays($source))->format('Y-m-d H:i:s')){
                            $r=['status'=>'ALREADY_STORED','requests'=>0,'source_sha256'=>$local['source_sha256'],'observations'=>$local['observations']];
                        }else{
                            $r=app(OfficialMarketReferenceArchive::class)->acquire($owner,$source,'ALL',$p->rights_reference,'',true);
                        }
                        }
                    }
                }elseif($this->isIdentityReference($source)){
                    $local=$this->identityPilot($owner,$source,$j->identity,true);
                    if($local['acquired_at']>now('UTC')->subDays(self::IDENTITY_INTERVAL_DAYS)->format('Y-m-d H:i:s')){
                        $r=['status'=>'ALREADY_STORED','requests'=>0,'source_sha256'=>$local['source_sha256'],'observations'=>$local['observations']];
                    }else $r=app(OfficialMarketReferenceArchive::class)->acquire($owner,$source,$j->identity,$p->rights_reference,'',true);
                }elseif($source==='SEC_FACTS'){
                    $archive=app(SecFundamentalArchive::class);
                    $local=$archive->read($owner,$j->identity,false);
                    if($local&&$local['fetched_at']>=now('UTC')->subDays(7)->format('Y-m-d H:i:s')){
                        $r=['status'=>'ALREADY_STORED','requests'=>0,'source_sha256'=>$local['source_sha256'],'period_count'=>$local['period_count']];
                    }else{
                        $r=$archive->acquire($owner,$j->identity,(string)getenv('II_SEC_CONTACT'),true);
                        // Never expose raw issuer facts or contact in scheduler output.
                        $r=array_intersect_key($r,array_flip(['status','requests','source_sha256','period_count','reason','next_attempt_at','previous_status']));
                        $r['local_available']=$local!==null||$archive->read($owner,$j->identity,true)!==null;
                    }
                }elseif($source===EcbReferenceRates::SOURCE){
                    $local=in_array($j->identity,EcbReferenceRates::BASE_CURRENCIES,true)?app(ExtendedMarketHistory::class)->read($owner,$source,$j->identity):$this->ecbPilot($owner,$j->identity);
                    // A recent pilot/refresh is reusable, not a reason to
                    // redownload the whole history on the next scheduler tick.
                    if($local&&$local['acquired_at']>now('UTC')->subDay()->format('Y-m-d H:i:s')){
                        $r=['status'=>'ALREADY_STORED','requests'=>0,'source_sha256'=>$local['source_sha256'],'observations'=>$local['observations']];
                    }else $r=app(ExtendedMarketHistory::class)->acquire($owner,$source,$j->identity,true);
                }elseif($source===BlsCpiSeriesSource::SOURCE){
                    $local=$this->blsPilot($owner,$j->identity);
                    // Monthly CPI, including later revisions: weekly refresh is
                    // sufficient for research context, never a release-time claim.
                    if($local['acquired_at']>now('UTC')->subDays(7)->format('Y-m-d H:i:s')){
                        $r=['status'=>'ALREADY_STORED','requests'=>0,'source_sha256'=>$local['source_sha256'],'observations'=>$local['observations']];
                    }else $r=app(ExtendedMarketHistory::class)->acquire($owner,$source,$j->identity,true);
                }elseif(in_array($source,[FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)){
                    $r=app(ExtendedMarketHistory::class)->acquire($owner,$source,$j->identity,true);
                }elseif($source===FinMindDatedRecovery::SOURCE){
                    $r=app(FinMindDatedRecovery::class)->acquire($owner,$j->identity,true);
                }else $r=app(ExtendedMarketHistory::class)->acquire($owner,$source,$j->identity);
                $status=$r['status'];$requests=(int)($r['requests']??0);
                $attempts=(int)$j->attempts+$requests;
                if($source===FinMindDatedRecovery::SOURCE&&$status==='LOCAL_COVERAGE_EXISTS'){
                    $job->update(['status'=>'COVERED_LOCAL','attempts'=>$attempts,'next_at'=>null]);
                    $pol->update(['status'=>'READY']);
                }elseif($source===FinMindDatedRecovery::SOURCE&&in_array($status,['REVIEW_REQUIRED','UNVERIFIED_IDENTITY'],true)){
                    // Missing identity or lineage needs evidence review, not an
                    // endless zero-request retry (attempts cannot reach seven).
                    $job->update(['status'=>'REVIEW_REQUIRED','attempts'=>$attempts,'next_at'=>null]);
                }elseif(in_array($status,['STORED','ALREADY_STORED'],true)){
                    $job->update(['status'=>'STORED','attempts'=>(in_array($source,[EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE,'SEC_FACTS',FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE],true)||$this->isReference($source)||$this->isIdentityReference($source))?0:$attempts,'next_at'=>$this->isIdentityReference($source)?now('UTC')->addDays(self::IDENTITY_INTERVAL_DAYS):($this->isReference($source)?now('UTC')->addDays(self::referenceIntervalDays($source)):match($source){EcbReferenceRates::SOURCE=>now('UTC')->addDay(),BlsCpiSeriesSource::SOURCE,'SEC_FACTS'=>now('UTC')->addDays(7),FinMindDividendHistory::SOURCE,FinMindRevenueHistory::SOURCE=>now('UTC')->addDays(FinMindDividendHistory::INTERVAL_DAYS),default=>null})]);
                    $pol->update(['status'=>'READY']);
                }elseif($status==='BLOCKED_COST'){
                    $pol->update(['status'=>'BLOCKED_COST','next_at'=>null]);
                    $job->update(['status'=>'BLOCKED_COST','attempts'=>$attempts,'next_at'=>null]);
                }elseif(in_array($status,['COOLDOWN','WAIT'],true)&&$requests===0){
                    // A provider deferral is not a failed acquisition. Use
                    // the actual persisted barrier, with the scheduler's
                    // five-minute minimum to avoid immediate busy looping.
                    $gate=$this->providerGate($source,$owner,$j->identity);
                    $next=max(now('UTC')->addMinutes(5)->format('Y-m-d H:i:s'),$gate['network_not_before']??'');
                    $job->update(['status'=>'RETRY','attempts'=>(int)$j->attempts,'next_at'=>$next]);
                    $r['next_at']=$next;
                }else{
                    $terminal=$attempts>=7;
                    $job->update(['status'=>$terminal?'REVIEW_REQUIRED':'RETRY','attempts'=>$attempts,'next_at'=>$terminal?null:now('UTC')->addDay()]);
                    if(in_array($status,['WAIT_QUOTA','ACCESS_DENIED'],true))$pol->update(['status'=>$status,'next_at'=>now('UTC')->addDay()]);
                }
                return $r+['source'=>$source,'identity'=>$j->identity,'predictive_admitted'=>false,'trading_authorized'=>false];
            }catch(\Throwable $e){
                // Integrity/read exceptions are not permission to overwrite or mix data.
                $job->update(['status'=>'REVIEW_REQUIRED','next_at'=>null]);
                return ['status'=>'REVIEW_REQUIRED','source'=>$source,'identity'=>$j->identity,'requests'=>null,'predictive_admitted'=>false];
            }
        });
    }
    public function status(int $owner,string $source):array{
        $this->owner($owner);$this->source($source);$key=['user_id'=>$owner,'source'=>$source];
        $p=DB::table('ii_extended_history_policies')->where($key)->first();
        $gate=$this->providerGate($source);
        $blocked=$gate['blocked_cost']||($p->status??null)==='BLOCKED_COST';
        $now=now('UTC')->format('Y-m-d H:i:s');
        $policyWait=($p->next_at??null)>$now?$p->next_at:null;
        $networkNotBefore=$blocked?null:max($gate['network_not_before']??'',$policyWait??'');
        return ['source'=>$source,'enabled'=>(bool)($p->enabled??false),'provider_status'=>$blocked?'BLOCKED_COST':($p->status??'DISABLED'),'provider_network_not_before'=>$gate['network_not_before'],'network_not_before'=>$networkNotBefore?:null,'policy_next_at'=>$p->next_at??null,'next_due_at'=>DB::table('ii_extended_history_jobs')->where($key)->whereIn('status',['QUEUED','RETRY','PENDING','STORED'])->whereNotNull('next_at')->min('next_at'),'jobs'=>DB::table('ii_extended_history_jobs')->where($key)->selectRaw('status,count(*) as count')->groupBy('status')->pluck('count','status')->all(),'requests'=>0,'predictive_admitted'=>false];
    }
}
