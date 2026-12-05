<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Immutable research supplement; existing PIT snapshot hashes and labels stay intact. */
final class UnifiedPitContext
{
    public const CONTRACT='II_PIT_CONTEXT_V1';
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_PIT_CONTEXT_OWNER');
    }
    private function json(array $v):string{
        return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_UNICODE);
    }
    private function known(?string $time,string $cutoff):bool{
        if(!is_string($time))return false;
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$time,new \DateTimeZone('UTC'));
        return $d&&$d->format('Y-m-d H:i:s')===$time&&$time<$cutoff.' 00:00:00';
    }
    public function build(int $owner,int $snapshotId,array $refs=[]):array{
        $this->owner($owner);
        if(!array_is_list($refs)||count($refs)>20)throw new \InvalidArgumentException('II_PIT_CONTEXT_REFS');
        // Only explicitly selected, already stored headline references; no outcome studies in features.
        foreach($refs as $r){
            if(!is_array($r)||array_diff(array_keys($r),['source','subject'])||!isset(EconomicEventWarehouse::SOURCES[$r['source']??''])||!is_string($r['subject']??null)||!preg_match('/^[a-f0-9]{64}$/D',$r['subject']))throw new \InvalidArgumentException('II_PIT_CONTEXT_REF');
        }
        return DB::transaction(function()use($owner,$snapshotId,$refs){
            $p=app(PointInTimeFeatureStore::class)->read($owner,$snapshotId);
            $cutoff=$p['decision_cutoff'];$identity=$p['identity'];
            if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString())throw new \RuntimeException('II_PIT_CONTEXT_CUTOFF');
            $issues=[];$profile=null;$dossier=null;$fundamental=null;
            try{
                $v=app(IssuerReferenceProfiles::class)->inspect($owner,$identity,$cutoff);
                if($v['status']==='CURRENT_REPORTED_PROFILE'){
                    if(!$this->known($v['locally_observed_at'],$cutoff)||!preg_match('/^[a-f0-9]{64}$/D',(string)$v['source_sha256']))throw new \RuntimeException('II_PIT_CONTEXT_PROFILE_LINEAGE');
                    $profile=$v;
                }else $issues[]='HOLD_ISSUER_PROFILE';
            }catch(\Throwable){$issues[]='HOLD_PROFILE_REVIEW';}
            // Extend only the exact official filing/archive already linked in the snapshot.
            // Do not use a current ticker map as historical issuer identity.
            $f=$p['fundamental'];$e=$f['evidence']??null;
            $values=['roe_end_pct'=>null,'ocf_margin_pct'=>null,'cash_to_assets_pct'=>null,'equity_to_assets_pct'=>null];
            if($f['status']==='RESEARCH_ONLY_ATTESTED_ISSUER'&&is_array($e)){
                try{
                    $r=app(SecFundamentalArchive::class)->read($owner,$e['cik'],false,$cutoff);
                    $filing=$r?end($r['filings']):null;
                    $row=$r?end($r['periods']):null;
                    if(!$r||$r['origin']!=='SEC_OFFICIAL_API'||$r['source_sha256']!==$e['source_sha256']||$r['fetched_at']!==$e['locally_observed_at']||!$this->known($r['fetched_at'],$cutoff)||$filing!==$e['filing']||!$row||$row['period_end']!==$filing['period_end']||$filing['filed']>=$cutoff)throw new \RuntimeException('II_PIT_CONTEXT_FILING_PARITY');
                    $ratio=fn($a,$b)=>is_numeric($a)&&is_numeric($b)&&(float)$b>0?round(100*(float)$a/(float)$b,8):null;
                    $values=['roe_end_pct'=>$ratio($row['net_income_attributable'],$row['equity_attributable']),
                        'ocf_margin_pct'=>$ratio($row['operating_cash_flow'],$row['revenue']),
                        'cash_to_assets_pct'=>$ratio($row['cash_and_equivalents'],$row['total_assets']),
                        'equity_to_assets_pct'=>$ratio($row['total_equity'],$row['total_assets'])];
                    $fundamental=['status'=>'RESEARCH_ONLY_ATTESTED_ISSUER','values'=>$values,'evidence'=>$e];
                }catch(\Throwable){$issues[]='HOLD_FUNDAMENTAL_PARITY';}
            }else $issues[]='HOLD_OFFICIAL_FUNDAMENTAL_LINK';
            if($refs){
                $v=app(EvidenceIntelligence::class)->dossier($owner,$refs,$cutoff,$identity,$snapshotId);
                if($v['status']!=='RESEARCH_EVIDENCE_ONLY')$issues[]='HOLD_NOTICE_REVIEW';
                else{
                    foreach($v['documents'] as $doc){
                        if(!$this->known($doc['event']['observed_at'],$cutoff)||!$this->known($doc['event']['published_at'],$cutoff)||!in_array($doc['event']['kind'],['PUBLICATION_NOTICE','INDEPENDENT_HEADLINE_METADATA'],true))throw new \RuntimeException('II_PIT_CONTEXT_NOTICE_LINEAGE');
                    }
                    $dossier=$v;
                }
            }else $issues[]='NO_EXPLICIT_NOTICE_SELECTION';
            $payload=['contract'=>self::CONTRACT,'snapshot_id'=>$snapshotId,'snapshot_sha256'=>$p['snapshot_sha256'],'identity'=>$identity,'decision_cutoff'=>$cutoff,
                'market'=>$p['market'],'fundamental'=>$p['fundamental'],'supplemental_fundamental'=>$fundamental??['status'=>'HOLD','values'=>$values,'evidence'=>null],
                'macro'=>$p['macro'],'country_context'=>$p['country_context'],'issuer_profile'=>$profile,'notice_dossier'=>$dossier,
                'notice_selection'=>'EXPLICIT_LOCAL_METADATA_NOT_COMPLETE_CORPUS','issues'=>$issues,'status'=>'RESEARCH_ONLY',
                'point_in_time_verified'=>false,'historical_identity_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
            // Optional source-specific reported-period evidence. Never replace SEC ratios,
            // reinterpret cumulative reporting as single quarter, or mutate existing packages.
            if(str_ends_with($identity,'@XTAI')){
                try{
                    $tw=app(TwseIncomeEvidence::class)->inspect($owner,$identity,$cutoff);
                    if($tw['status']==='SOURCE_REPORTED_PERIOD_RESEARCH_ONLY')$payload['twse_income_evidence']=$tw;
                }catch(\Throwable){$payload['issues'][]='HOLD_TWSE_INCOME_REVIEW';}
                // Preserve reported amounts only; exact repository basis reviews
                // are deliberately excluded from historical/PIT context.
                try{
                    $tw=app(TwseBalanceEvidence::class)->inspect($owner,$identity,$cutoff);
                    if($tw['status']==='SOURCE_REPORTED_BALANCE_RESEARCH_ONLY'){
                        if(!$this->known($tw['locally_observed_at'],$cutoff)||!preg_match('/^[a-f0-9]{64}$/D',(string)$tw['source_sha256'])||$tw['valuation_admitted']!==false||$tw['model_training_admitted']!==false)throw new \RuntimeException('II_PIT_CONTEXT_BALANCE_LINEAGE');
                        $payload['twse_balance_evidence']=$tw;
                    }
                }catch(\Throwable){$payload['issues'][]='HOLD_TWSE_BALANCE_REVIEW';}
            }
            $json=$this->json($payload);$hash=hash('sha256',$json);
            DB::table('ii_pit_context_packages')->insertOrIgnore(['user_id'=>$owner,'snapshot_id'=>$snapshotId,'context_sha256'=>$hash,'payload'=>$json,'created_at'=>now('UTC')]);
            return $this->read($owner,(int)DB::table('ii_pit_context_packages')->where(['user_id'=>$owner,'context_sha256'=>$hash])->value('id'));
        });
    }
    public function read(int $owner,int $id):array{
        $this->owner($owner);
        $r=DB::table('ii_pit_context_packages')->where(['user_id'=>$owner,'id'=>$id])->first();
        if(!$r)throw new \InvalidArgumentException('II_PIT_CONTEXT_NOT_FOUND');
        if(!hash_equals($r->context_sha256,hash('sha256',$r->payload)))throw new \RuntimeException('II_PIT_CONTEXT_INTEGRITY');
        $p=json_decode($r->payload,true,64,JSON_THROW_ON_ERROR);
        $s=app(PointInTimeFeatureStore::class)->read($owner,(int)$r->snapshot_id);
        if($p['contract']!==self::CONTRACT||$p['snapshot_id']!==(int)$r->snapshot_id||$p['snapshot_sha256']!==$s['snapshot_sha256']||$p['identity']!==$s['identity']||$p['decision_cutoff']!==$s['decision_cutoff']||$p['model_training_admitted']!==false||$p['predictive_admitted']!==false||$p['trading_authorized']!==false)throw new \RuntimeException('II_PIT_CONTEXT_PARITY');
        return $p+['id'=>$id,'context_sha256'=>$r->context_sha256,'created_at'=>$r->created_at,'requests'=>0];
    }
}
