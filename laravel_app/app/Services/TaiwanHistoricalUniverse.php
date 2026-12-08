<?php
namespace App\Services;

/** Bounded current-survivor candidate review, not a historical universe.
 * Issuer-reported listing dates qualify candidates for research, not
 * continuous listing or permanent security identity. No network/queue
 * writes or automatic activation. All prices remain source-specific. */
final class TaiwanHistoricalUniverse
{
    public const REVIEWED_ON='2026-12-08';
    public const CANDIDATES=[
        '2330'=>['name'=>'TSMC','listing_date'=>'1994-09-05','listing_source'=>'https://investor.cld.tsmc.com/english/faq'],
        '2303'=>['name'=>'UMC','listing_date'=>'1985-07-16','listing_source'=>'https://www.umc.com/en/Html/faqs'],
        '2317'=>['name'=>'Hon Hai','listing_date'=>'1991-06-18','listing_source'=>'https://www.honhai.com/en-us/about/group-profile/key-milestones'],
    ];
    public function inspect(int $owner,string $from='1999-01-01',string $to='2009-12-31'):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||
            !UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||
            $from<'1999-01-01'||$to>'2009-12-31'||$from>$to)
            throw new \InvalidArgumentException('II_TAIWAN_UNIVERSE_SCOPE');
        $flags=['requests'=>0,'queue_writes'=>0,'historical_identity_verified'=>false,
            'historical_universe_verified'=>false,'survivorship_bias_controlled'=>false,
            'calendar_verified'=>false,'price_basis_verified'=>false,'total_return_verified'=>false,
            'independence_verified'=>false,'effective_sample_size'=>null,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
        $base=['contract'=>'II_TAIWAN_HISTORICAL_CANDIDATES_V1','from'=>$from,'to'=>$to,
            'scope'=>'CURRENT_SURVIVOR_CANDIDATES_SINGLE_SOURCE_REPORTED_PRICES_NOT_TRAINING_PANEL',
            'reviewed_on'=>self::REVIEWED_ON,'source'=>'FINMIND','candidates'=>[],'pairs'=>[],
            'all_candidate_shared_dates'=>null,'candidate_count'=>count(self::CANDIDATES),
            'source_archive_candidates'=>0,'new_production_dispatch_allowed'=>false,
            'bounded_companion_plan'=>app(TaiwanCompanionBackfill::class)->plan($owner)]+$flags;
        if(now('UTC')->toDateString()<self::REVIEWED_ON)return ['status'=>'NOT_YET_REVIEWED']+$base;
        $lifecycle=app(TaiwanHistoricalLifecycleUniverse::class)->inspect($owner,$from,$to);
        $base['delisting_discovery']=array_intersect_key($lifecycle,array_flip(['status','candidate_count','total_source_observations','source_observations_examined','distinct_originals_examined','truncated','report_sha256']));
        $known=array_column(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'],'identity');
        $reader=app(TaiwanLocalHistory::class);$dates=[];$available=0;$hold=false;
        foreach(self::CANDIDATES as $code=>$meta){
            $code=(string)$code;$id=$code.'@XTAI';
            $item=['identity'=>$id,'current_snapshot_member'=>in_array($id,$known,true),
                'listing_evidence_status'=>'ISSUER_REPORTED_LISTING_DATE_NOT_CONTINUITY',
                'source_observations'=>0,'observed_receipt_months'=>0,'first_date'=>null,'last_date'=>null,
                'source_hashes'=>[],'locally_observed_at'=>null,'production_depth_scope'=>$code===FinMindHistoryFallback::DEPTH_CODE,
                'bounded_companion_scope'=>$code===TaiwanCompanionBackfill::CODE]+$meta;
            if(!$item['current_snapshot_member']){
                $base['candidates'][$id]=['status'=>'HOLD_CURRENT_IDENTITY']+$item;$hold=true;continue;
            }
            try{$r=$reader->currentFinMind($owner,$code,$from,$to);}
            catch(\RuntimeException|\JsonException){
                $base['candidates'][$id]=['status'=>'HOLD_SOURCE_INTEGRITY']+$item;$hold=true;continue;
            }
            $rows=$r['rows'];
            if(!$rows){
                $base['candidates'][$id]=['status'=>'MISSING_LOCAL_ARCHIVE']+$item;continue;
            }
            $ds=array_column($rows,'date');$dates[$id]=$ds;$available++;
            $base['candidates'][$id]=array_replace($item,[
                'status'=>'SOURCE_ARCHIVE_VERIFIED_NOT_BASIS_CERTIFIED',
                'source_observations'=>count($rows),
                'observed_receipt_months'=>count(array_unique(array_map(fn($d)=>substr($d,0,7),$ds))),
                'first_date'=>$ds[0],'last_date'=>$ds[array_key_last($ds)],
                'source_hashes'=>array_values(array_unique(array_column($rows,'source_sha256'))),
                'locally_observed_at'=>$r['locally_observed_at']]);
        }
        $ids=array_keys($base['candidates']);
        for($i=0;$i<count($ids);$i++)for($j=$i+1;$j<count($ids);$j++){
            $a=$ids[$i];$b=$ids[$j];
            $n=isset($dates[$a],$dates[$b])?count(array_intersect($dates[$a],$dates[$b])):null;
            $base['pairs'][]=['identities'=>[$a,$b],'shared_observed_dates'=>$n,
                'status'=>$n===null?'MISSING_OR_HELD_SOURCE':($n?'OBSERVED_DATE_OVERLAP_NOT_COMPATIBILITY':'NO_SHARED_OBSERVED_DATES'),
                'basis_compatible_verified'=>false,'independent_samples_verified'=>false];
        }
        if(count($dates)===count(self::CANDIDATES))$base['all_candidate_shared_dates']=count(array_intersect(...array_values($dates)));
        $base['source_archive_candidates']=$available;
        $status=$hold?'HOLD_CANDIDATE_REVIEW':($available===count(self::CANDIDATES)?'ALL_CANDIDATE_ARCHIVES_PRESENT_NOT_UNIVERSE_VERIFIED':($available?'PARTIAL_CANDIDATE_ARCHIVE':'MISSING_LOCAL_ARCHIVES'));
        $report=['status'=>$status]+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
