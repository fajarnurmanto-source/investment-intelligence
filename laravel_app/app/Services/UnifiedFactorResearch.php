<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Deterministic research transformations of immutable PIT snapshots.
 * No model training, prediction, security recommendation or live IC export. */
final class UnifiedFactorResearch
{
    public const CONTRACT='II_FACTOR_V1';
    private const MINIMUM=5;
    public function definitions():array{
        return ['contract'=>self::CONTRACT,'factors'=>[
            'momentum_5'=>['pillar'=>'market','field'=>'close_change_5_observations_pct','direction'=>1],
            'momentum_20'=>['pillar'=>'market','field'=>'close_change_20_observations_pct','direction'=>1],
            'low_volatility'=>['pillar'=>'market','field'=>'volatility_20_observations_pct','direction'=>-1],
            'liquidity_proxy'=>['pillar'=>'market','field'=>'mean_close_times_volume_20','direction'=>1],
            'quality_margin'=>['pillar'=>'fundamental','field'=>'net_margin_pct','direction'=>1],
            'quality_roa'=>['pillar'=>'fundamental','field'=>'roa_end_pct','direction'=>1],
            'growth'=>['pillar'=>'fundamental','field'=>'revenue_growth_pct','direction'=>1],
            'quality_roe'=>['pillar'=>'supplemental_fundamental','field'=>'roe_end_pct','direction'=>1],
            'cashflow_margin'=>['pillar'=>'supplemental_fundamental','field'=>'ocf_margin_pct','direction'=>1],
            'cash_assets'=>['pillar'=>'supplemental_fundamental','field'=>'cash_to_assets_pct','direction'=>1],
            'equity_assets'=>['pillar'=>'supplemental_fundamental','field'=>'equity_to_assets_pct','direction'=>1],
            'twse_gross_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_gross_margin_pct','direction'=>1],
            'twse_operating_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_operating_margin_pct','direction'=>1],
            'twse_net_margin'=>['pillar'=>'twse_reported_factors','field'=>'twse_net_margin_pct','direction'=>1],
            'twse_liabilities_assets'=>['pillar'=>'twse_reported_factors','field'=>'twse_liabilities_assets_pct','direction'=>-1],
            'twse_current_ratio'=>['pillar'=>'twse_reported_factors','field'=>'twse_current_assets_liabilities_pct','direction'=>1],
            'twse_month_revenue_yoy'=>['pillar'=>'twse_reported_factors','field'=>'twse_month_revenue_yoy_pct','direction'=>1],
            'twse_month_revenue_mom'=>['pillar'=>'twse_reported_factors','field'=>'twse_month_revenue_mom_pct','direction'=>1],
            'twse_cumulative_revenue_yoy'=>['pillar'=>'twse_reported_factors','field'=>'twse_cumulative_revenue_yoy_pct','direction'=>1],
            'value'=>['pillar'=>'fundamental','field'=>null,'direction'=>1,'hold'=>'PRICE_SHARE_CLASS_FX_ACTION_LINK_REQUIRED']
        ],'normalization'=>'MIDRANK_PERCENTILE_0_TO_100','minimum_group'=>self::MINIMUM,'model_training_admitted'=>false];
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FACTOR_OWNER');
    }
    private function snapshots(int $owner,array $ids):array{
        $this->owner($owner);
        if(!$ids||count($ids)>500||count(array_unique($ids))!==count($ids))throw new \InvalidArgumentException('II_FACTOR_IDS');
        $rows=[];$cutoff=null;$seen=[];
        foreach($ids as $id){
            if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_IDS');
            $p=app(PointInTimeFeatureStore::class)->read($owner,$id);
            if($cutoff!==null&&$cutoff!==$p['decision_cutoff'])throw new \InvalidArgumentException('II_FACTOR_MIXED_CUTOFF');
            if(isset($seen[$p['identity']]))throw new \InvalidArgumentException('II_FACTOR_DUPLICATE_IDENTITY');
            $seen[$p['identity']]=true;$cutoff=$p['decision_cutoff'];$rows[$p['identity']]=$p;
        }
        ksort($rows,SORT_STRING);return $rows;
    }
    private function group(array $p,string $basis,?array $context=null):?string{
        $m=$p['market']['evidence']??null;
        if(!$m||($p['market']['anchor']['date']??null)!==$p['to']||!preg_match('/^[a-f0-9]{64}$/D',(string)($m['observation_dates_sha256']??'')))return null;
        // Same source, currency, price basis, exchange and exact date window.
        // Never normalize reported lots/shares across different exchanges.
        $parts=[$p['selected_source'],$m['currency'],$m['price_basis'],substr(strrchr($p['identity'],'@'),1),$p['from'],$p['to'],$m['observations'],$m['first_date'],$m['observation_dates_sha256']];
        if($basis==='reported_industry'){
            $v=$context['issuer_profile']??null;$profile=$v['profile']??null;
            $scheme=$profile['industry_scheme']??null;$code=$profile['industry_code']??null;
            if(($v['status']??null)!=='CURRENT_REPORTED_PROFILE'||!in_array($scheme,['SEC_SIC','TWSE_INDUSTRY'],true)||!is_string($code)||!preg_match('/^[0-9]{2,4}$/D',$code)||!is_string($v['locally_observed_at']??null)||$v['locally_observed_at']>=$p['decision_cutoff'].' 00:00:00'||!preg_match('/^[a-f0-9]{64}$/D',(string)($v['source_sha256']??'')))return null;
            $parts[]=$scheme;$parts[]=$code;
        }elseif($basis!=='exchange'){
            $c=$p['country_context']??[];
            $code=$c[$basis.'_country']??null;
            if(!is_string($code)||!IssuerCountryContext::validCode($code)||empty($c['sources'])||empty($c['observed_on'])||$c['observed_on']>=$p['decision_cutoff']||in_array($c['source_status']??'UNKNOWN',['UNKNOWN','CONFLICT_REVIEW'],true))return null;
            $parts[]=$code;
        }
        return implode('|',$parts);
    }
    public function study(int $owner,array $ids,string $basis='exchange',array $contextIds=[]):array{
        if(!in_array($basis,['exchange','domicile','headquarters','reported_industry'],true))throw new \InvalidArgumentException('II_FACTOR_GROUP_BASIS');
        return DB::transaction(function()use($owner,$ids,$basis,$contextIds){
            $snapshots=$this->snapshots($owner,$ids);$defs=$this->definitions()['factors'];$rows=[];$groups=[];
            if(!array_is_list($contextIds)||count($contextIds)>count($ids)||count(array_unique($contextIds))!==count($contextIds))throw new \InvalidArgumentException('II_FACTOR_CONTEXT_IDS');
            $contexts=[];$byId=array_column(array_values($snapshots),null,'id');
            foreach($contextIds as $id){
                if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_CONTEXT_IDS');
                $v=app(UnifiedPitContext::class)->read($owner,$id);$sid=$v['snapshot_id'];
                if(!isset($byId[$sid])||isset($contexts[$sid])||$v['snapshot_sha256']!==$byId[$sid]['snapshot_sha256'])throw new \InvalidArgumentException('II_FACTOR_CONTEXT_SCOPE');
                $contexts[$sid]=$v;
            }
            foreach($snapshots as $identity=>$p){
                $context=$contexts[$p['id']]??null;$g=$this->group($p,$basis,$context);$raw=[];$scores=[];$periods=[];
                foreach($defs as $name=>$d){
                    $v=$d['field']===null?null:($d['pillar']==='supplemental_fundamental'?((($context['supplemental_fundamental']['status']??null)==='RESEARCH_ONLY_ATTESTED_ISSUER')?($context['supplemental_fundamental']['values'][$d['field']]??null):null):($p[$d['pillar']]['values'][$d['field']]??null));
                    if($d['pillar']==='twse_reported_factors'){
                        $tw=$context['twse_reported_factors']??null;
                        $v=($tw['status']??null)==='SOURCE_REPORTED_FACTORS_RESEARCH_ONLY'?($tw['values'][$d['field']]??null):null;
                        $periods[$name]=$tw['periods'][$d['field']]??null;
                        if($periods[$name]===null)$v=null;
                    }
                    $raw[$name]=(is_int($v)||is_float($v))&&is_finite((float)$v)?$v:null;$scores[$name]=null;
                }
                $rows[$identity]=['identity'=>$identity,'snapshot_id'=>$p['id'],'snapshot_sha256'=>$p['snapshot_sha256'],'group'=>$g,'context_sha256'=>$context['context_sha256']??null,'raw'=>$raw,'reported_factor_periods'=>$periods,'percentiles'=>$scores,'country_context'=>$p['country_context']??null,'issues'=>$p['issues']];
                if($g!==null)$groups[$g][]=$identity;
            }
            ksort($groups);$diagnostics=[];$stats=app(FactorStatistics::class);
            foreach($groups as $g=>$members){
                $factors=[];$pairs=[];$arrays=[];
                foreach($defs as $name=>$d){
                    $v=[];
                    foreach($members as $id)if($rows[$id]['raw'][$name]!==null)$v[$id]=$rows[$id]['raw'][$name]*$d['direction'];
                    $n=count($v);$status=$d['field']===null?'HOLD_REQUIRED_EVIDENCE':($n<self::MINIMUM?'INSUFFICIENT_GROUP':(max($v)===min($v)?'CONSTANT':'RESEARCH_ONLY'));
                    if($d['pillar']==='twse_reported_factors'&&$n){
                        $periods=array_unique(array_map(fn($id)=>$rows[$id]['reported_factor_periods'][$name]??null,array_keys($v)));
                        if(count($periods)!==1||in_array(null,$periods,true))$status='MIXED_REPORTED_PERIODS';
                    }
                    if($status==='RESEARCH_ONLY'){
                        foreach($stats->ranks($v) as $id=>$rank)$rows[$id]['percentiles'][$name]=round(100*($rank-1)/($n-1),8);
                        $arrays[$name]=$v;
                    }
                    $factors[$name]=['status'=>$status,'observed'=>$n,'missing'=>count($members)-$n,'coverage'=>round($n/count($members),8)];
                }
                $names=array_keys($arrays);
                for($i=0;$i<count($names);$i++)for($j=$i+1;$j<count($names);$j++){
                    $a=$names[$i];$b=$names[$j];$r=$stats->spearman($arrays[$a],$arrays[$b],self::MINIMUM);
                    $pairs[]=['a'=>$a,'b'=>$b,'spearman'=>$r,'paired'=>count(array_intersect_key($arrays[$a],$arrays[$b])),'redundancy_review'=>$r!==null&&abs($r)>=0.85];
                }
                $diagnostics[$g]=['members'=>count($members),'factors'=>$factors,'correlations'=>$pairs];
            }
            $result=['contract'=>self::CONTRACT,'decision_cutoff'=>reset($snapshots)['decision_cutoff'],'basis'=>$basis,'rows'=>array_values($rows),'groups'=>$diagnostics,'unclassified'=>count(array_filter($rows,fn($r)=>$r['group']===null)),'issuer_independence_verified'=>false,'sector_status'=>$basis==='reported_industry'&&$groups?'SOURCE_REPORTED_INDUSTRY_GROUPS_ONLY':'HOLD_NO_PIT_SECTOR_EVIDENCE','factor_selection'=>'NOT_PERFORMED','status'=>'RESEARCH_ONLY','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
            return $result+['study_sha256'=>hash('sha256',json_encode($result,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION)),'requests'=>0];
        });
    }
    /** Validate exact matured label linkage, but do not compute predictive IC
     * from data that have not passed scientific and rights admission. */
    public function evaluationReadiness(int $owner,array $ids,array $labels):array{
        $snapshots=$this->snapshots($owner,$ids);
        if(count($labels)>500||count(array_unique($labels))!==count($labels))throw new \InvalidArgumentException('II_FACTOR_LABEL_IDS');
        $byId=array_column(array_values($snapshots),null,'id');$linked=[];$outcome=null;
        foreach($labels as $id){
            if(!is_int($id)||$id<1)throw new \InvalidArgumentException('II_FACTOR_LABEL_IDS');
            $l=app(PointInTimeFeatureStore::class)->readLabel($owner,$id);$sid=$l['snapshot_id'];
            if(!isset($byId[$sid])||isset($linked[$sid])||($outcome!==null&&$outcome!==$l['outcome_date']))throw new \InvalidArgumentException('II_FACTOR_LABEL_SCOPE');
            $outcome=$l['outcome_date'];$linked[$sid]=$id;
        }
        return ['status'=>'HOLD_SCIENTIFIC_ADMISSION','snapshots'=>count($snapshots),'matched_labels'=>count($linked),'outcome_date'=>$outcome,'ic'=>null,'reason'=>'NO_ADMITTED_TOTAL_RETURN_LABELS_OR_FEATURES','model_training_admitted'=>false,'requests'=>0];
    }
}
