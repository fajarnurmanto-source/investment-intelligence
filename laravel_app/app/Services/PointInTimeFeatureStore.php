<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Local research snapshots. No consumer may infer model eligibility from the
 * existence of a feature row. Source-specific evidence must be independently
 * admitted before a future model-training export is implemented. */
final class PointInTimeFeatureStore
{
    public const CONTRACT='II_PIT_FEATURE_V2';
    public const LEGACY_CONTRACT='II_PIT_FEATURE_V1';
    public const SOURCES=['PINNED_GLOBAL_ARCHIVE','MARKET_HISTORY','TWSE_DAILY','TWSE_MONTHLY','FINMIND','IDX_FULL_ARCHIVE'];
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_FEATURE_OWNER');
    }
    private function date(string $d):bool{return UnifiedHistoricalMarketData::date($d);}
    private function cutoff(string $d):void{
        if(!$this->date($d)||$d>now('UTC')->toDateString())throw new \InvalidArgumentException('II_FEATURE_CUTOFF');
    }
    private function json(array $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION);}
    private function digest(array $v):string{return hash('sha256',$this->json($v));}
    private function known(?string $observed,string $cutoff):bool{
        return is_string($observed)&&preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$observed)&&$this->date(substr($observed,0,10))&&$observed<$cutoff.' 00:00:00';
    }
    public function definitions():array{
        return ['contract'=>self::CONTRACT,'market'=>[
            'close_change_5_observations_pct'=>'Unadjusted source close change over five observation intervals',
            'close_change_20_observations_pct'=>'Unadjusted source close change over twenty observation intervals',
            'volatility_20_observations_pct'=>'Sample standard deviation of twenty simple close changes, not annualized',
            'mean_volume_20_observations'=>'Arithmetic mean volume in source units','mean_close_times_volume_20'=>'Mean close times reported volume, not actual turnover'],
            'fundamental'=>['revenue_usd','net_margin_pct','roa_end_pct','revenue_growth_pct'],'macro'=>['cpi_u_mom_sa_pct','cpi_u_yoy_nsa_pct'],
            'label'=>'RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN','missing'=>'NULL_NOT_IMPUTED','cutoff'=>'EXCLUSIVE_UTC_DAY','model_training_admitted'=>false];
    }
    private function select(array $history,string $source,string $cutoff):?array{
        if(isset($history['source_errors'][$source]))throw new \RuntimeException('II_FEATURE_SOURCE_REVIEW');
        $selected=array_values(array_filter($history['series'],fn($s)=>$s['source']===$source));
        if(!$selected)return null;
        if(count($selected)!==1||$selected[0]['integrity']!=='RAW_HASH_VERIFIED')throw new \RuntimeException('II_FEATURE_SOURCE_AMBIGUOUS');
        $s=$selected[0];
        if(!$this->known($s['locally_observed_at'],$cutoff))throw new \RuntimeException('II_FEATURE_OBSERVATION_CUTOFF');
        foreach($s['rows'] as $r){
            if(!$this->known($r['locally_observed_at'],$cutoff)||!preg_match('/^[a-f0-9]{64}$/D',(string)$r['source_sha256']))throw new \RuntimeException('II_FEATURE_ROW_LINEAGE');
        }
        return $s;
    }
    private function market(?array $s):array{
        $values=['close_change_5_observations_pct'=>null,'close_change_20_observations_pct'=>null,'volatility_20_observations_pct'=>null,'mean_volume_20_observations'=>null,'mean_close_times_volume_20'=>null];
        if(!$s)return ['status'=>'NO_LOCAL_SERIES','values'=>$values,'anchor'=>null,'evidence'=>null];
        $rows=$s['rows'];$n=count($rows);$last=$rows[$n-1];$changes=[];
        foreach([5,20] as $k)if($n>$k)$values['close_change_'.$k.'_observations_pct']=round(100*($last['close']/$rows[$n-1-$k]['close']-1),8);
        if($n>=21){
            for($i=$n-20;$i<$n;$i++)$changes[]=100*($rows[$i]['close']/$rows[$i-1]['close']-1);
            $avg=array_sum($changes)/20;
            $values['volatility_20_observations_pct']=round(sqrt(array_sum(array_map(fn($x)=>($x-$avg)**2,$changes))/19),8);
        }
        if($n>=20){
            $tail=array_slice($rows,-20);
            $values['mean_volume_20_observations']=round(array_sum(array_column($tail,'volume'))/20,8);
            $proxy=array_sum(array_map(fn($r)=>$r['close']*$r['volume'],$tail))/20;
            if(is_finite($proxy))$values['mean_close_times_volume_20']=round($proxy,8);
        }
        return ['status'=>$n>=21?'RESEARCH_ONLY':'INSUFFICIENT_OBSERVATIONS','values'=>$values,
            'anchor'=>array_intersect_key($last,array_flip(['date','close','source_sha256','locally_observed_at'])),
            'evidence'=>['source'=>$s['source'],'currency'=>$s['currency'],'price_basis'=>$s['price_basis'],'observations'=>$n,
                'first_date'=>$rows[0]['date'],'last_date'=>$last['date'],'locally_observed_at'=>$s['locally_observed_at'],
                'rows_sha256'=>$this->digest($rows),'observation_dates_sha256'=>$this->digest(array_column($rows,'date')),'source_hashes'=>array_values(array_unique(array_column($rows,'source_sha256')))]];
    }
    private function fundamental(int $owner,array $security,string $cutoff):array{
        $values=['revenue_usd'=>null,'net_margin_pct'=>null,'roa_end_pct'=>null,'revenue_growth_pct'=>null];
        $empty=['status'=>'HOLD_ISSUER_LINK','values'=>$values,'evidence'=>null];
        $id=$security['issuer_id']??null;
        if(!is_string($id)||!preg_match('/^CIK:([0-9]{10})$/D',$id,$m)||($security['status']??null)!=='OWNER_ATTESTED_REFERENCE')return $empty;
        $r=app(SecFundamentalArchive::class)->read($owner,$m[1],false,$cutoff);
        if(!$r||!$r['periods'])return array_replace($empty,['status'=>'NO_LOCAL_OFFICIAL_FUNDAMENTALS']);
        if(!$this->known($r['fetched_at'],$cutoff))throw new \RuntimeException('II_FEATURE_FUNDAMENTAL_CUTOFF');
        $p=end($r['periods']);$filing=end($r['filings']);
        if(!$filing||$filing['filed']>=$cutoff||$p['period_end']!==$filing['period_end'])throw new \RuntimeException('II_FEATURE_FILING_CUTOFF');
        $ratio=fn($a,$b)=>is_numeric($a)&&is_numeric($b)&&(float)$b>0?round(100*(float)$a/(float)$b,8):null;
        $values=['revenue_usd'=>$p['revenue']===null?null:(float)$p['revenue'],'net_margin_pct'=>$ratio($p['net_income_attributable'],$p['revenue']),'roa_end_pct'=>$ratio($p['net_income_attributable'],$p['total_assets'])];
        $values['revenue_growth_pct']=null;$priorFiling=null;
        if(count($r['periods'])>=2){
            $previous=$r['periods'][count($r['periods'])-2];$pf=$r['filings'][count($r['filings'])-2];
            $gap=(new \DateTimeImmutable($previous['period_end']))->diff(new \DateTimeImmutable($p['period_end']))->days;
            if($pf['period_end']===$previous['period_end']&&$pf['filed']<$cutoff&&$gap>=330&&$gap<=400&&is_numeric($p['revenue'])&&is_numeric($previous['revenue'])&&(float)$previous['revenue']>0){
                $values['revenue_growth_pct']=round(100*((float)$p['revenue']/(float)$previous['revenue']-1),8);$priorFiling=$pf;
            }
        }
        return ['status'=>'RESEARCH_ONLY_ATTESTED_ISSUER','values'=>$values,'evidence'=>['cik'=>$r['cik'],'source'=>$r['origin'],'source_sha256'=>$r['source_sha256'],'locally_observed_at'=>$r['fetched_at'],'filing'=>$filing,'prior_filing'=>$priorFiling]];
    }
    private function macro(int $owner,?string $release,string $cutoff):array{
        $empty=['status'=>'NOT_REQUESTED','values'=>['cpi_u_mom_sa_pct'=>null,'cpi_u_yoy_nsa_pct'=>null],'evidence'=>null];
        if($release===null)return $empty;
        if(!$this->date($release)||$release>=$cutoff)return array_replace($empty,['status'=>'NOT_YET_RELEASED']);
        // Never consume FRED/ALFRED or a historical archive acquired after the decision.
        $r=app(ExtendedMarketHistory::class)->read($owner,'BLS_CPI_RELEASE',$release,$cutoff);
        if(!$r)return array_replace($empty,['status'=>'NO_LOCAL_RELEASE_AT_CUTOFF']);
        $v=$r['rows'][0];
        if(!$this->known($r['acquired_at'],$cutoff)||$v['published_at']>=$cutoff.' 00:00:00')throw new \RuntimeException('II_FEATURE_MACRO_CUTOFF');
        $versions=DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>'BLS_CPI_RELEASE','identity'=>$release])->where('acquired_at','<',$cutoff.' 00:00:00')->count();
        if($versions!==1)return array_replace($empty,['status'=>'HOLD_ARCHIVE_VERSION_CONFLICT']);
        return ['status'=>'RESEARCH_ONLY','values'=>array_intersect_key($v,$empty['values']),'evidence'=>['source'=>'BLS_CPI_RELEASE','source_sha256'=>$r['source_sha256'],'release_date'=>$release,'period'=>$v['date'],'published_at'=>$v['published_at'],'locally_observed_at'=>$r['acquired_at']]];
    }
    public function build(int $owner,string $identity,string $source,string $from,string $to,string $cutoff,?string $release=null):array{
        $this->owner($owner);$this->cutoff($cutoff);
        if(!in_array($source,self::SOURCES,true)||!$this->date($from)||!$this->date($to)||$from>$to||$to>=$cutoff||(new \DateTimeImmutable($from))->diff(new \DateTimeImmutable($to))->days>3660)throw new \InvalidArgumentException('II_FEATURE_SCOPE');
        return DB::transaction(function()use($owner,$identity,$source,$from,$to,$cutoff,$release){
            $history=app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$cutoff);
            $market=$this->market($this->select($history,$source,$cutoff));
            $security=$history['security_context']??[];
            $issues=[];
            try{$fundamental=$this->fundamental($owner,$security,$cutoff);}catch(\Throwable $e){
                \Illuminate\Support\Facades\Log::warning('II_FEATURE_FUNDAMENTAL_REVIEW',['exception_class'=>get_class($e)]);
                $fundamental=['status'=>'SOURCE_REVIEW_REQUIRED','values'=>['revenue_usd'=>null,'net_margin_pct'=>null,'roa_end_pct'=>null,'revenue_growth_pct'=>null],'evidence'=>null];
            }
            try{$macro=$this->macro($owner,$release,$cutoff);}catch(\Throwable $e){
                \Illuminate\Support\Facades\Log::warning('II_FEATURE_MACRO_REVIEW',['exception_class'=>get_class($e)]);
                $macro=['status'=>'SOURCE_REVIEW_REQUIRED','values'=>['cpi_u_mom_sa_pct'=>null,'cpi_u_yoy_nsa_pct'=>null],'evidence'=>null];
            }
            $issues=['HISTORICAL_IDENTITY_UNVERIFIED','PUBLICATION_VINTAGE_UNVERIFIED','CORPORATE_ACTIONS_UNVERIFIED','SESSION_COMPLETENESS_UNVERIFIED','MODEL_RIGHTS_AND_SCIENTIFIC_ADMISSION_REQUIRED'];
            if($market['anchor']===null)$issues[]='NO_MARKET_ANCHOR';
            $payload=['contract'=>self::CONTRACT,'identity'=>$identity,'from'=>$from,'to'=>$to,'decision_cutoff'=>$cutoff,'selected_source'=>$source,'requested_macro_release'=>$release,
                'market'=>$market,'fundamental'=>$fundamental,'macro'=>$macro,'country_context'=>$history['country_context'],
                'security'=>['security_id'=>$security['security_id']??null,'issuer_id'=>$security['issuer_id']??null,'status'=>$security['status']??'MISSING','evidence'=>$security['mapping_evidence']['sources']??[],'lifecycle_evidence'=>$security['lifecycle_evidence']['sources']??[]],
                'source_errors'=>$history['source_errors'],'excluded_sources'=>$history['excluded_sources'],'issues'=>$issues,
                'status'=>'RESEARCH_ONLY','point_in_time_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
            $sha=$this->digest($payload);
            DB::table('ii_pit_feature_snapshots')->insertOrIgnore(['user_id'=>$owner,'identity'=>$identity,'decision_cutoff'=>$cutoff,'contract'=>self::CONTRACT,'snapshot_sha256'=>$sha,'payload'=>$this->json($payload),'created_at'=>now('UTC')]);
            $id=DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'snapshot_sha256'=>$sha])->value('id');
            return $this->read($owner,(int)$id);
        });
    }
    public function read(int $owner,int $id):array{
        $this->owner($owner);
        $r=DB::table('ii_pit_feature_snapshots')->where(['user_id'=>$owner,'id'=>$id])->first();
        if(!$r)throw new \InvalidArgumentException('II_FEATURE_NOT_FOUND');
        if(!hash_equals($r->snapshot_sha256,hash('sha256',$r->payload)))throw new \RuntimeException('II_FEATURE_INTEGRITY');
        $p=json_decode($r->payload,true,32,JSON_THROW_ON_ERROR);
        if(!in_array($p['contract'],[self::CONTRACT,self::LEGACY_CONTRACT],true)||$r->contract!==$p['contract']||$r->identity!==$p['identity']||$r->decision_cutoff!==$p['decision_cutoff']||$p['model_training_admitted']!==false||$p['predictive_admitted']!==false||$p['trading_authorized']!==false)throw new \RuntimeException('II_FEATURE_PARITY');
        return $p+['id'=>$id,'snapshot_sha256'=>$r->snapshot_sha256,'created_at'=>$r->created_at,'requests'=>0];
    }
    public function label(int $owner,int $id,string $outcome,string $cutoff):array{
        $this->owner($owner);$this->cutoff($cutoff);
        return DB::transaction(function()use($owner,$id,$outcome,$cutoff){
            $p=$this->read($owner,$id);$anchor=$p['market']['anchor'];
            if(!$anchor||!$this->date($outcome)||$outcome<$p['decision_cutoff']||$outcome>=$cutoff||$cutoff<=$p['decision_cutoff']||$anchor['date']!==$p['to'])throw new \InvalidArgumentException('II_LABEL_NOT_MATURE_OR_ANCHOR_MISSING');
            $history=app(UnifiedHistoricalMarketData::class)->read($owner,$p['identity'],$anchor['date'],$outcome,$cutoff);
            $s=$this->select($history,$p['selected_source'],$cutoff);
            $rows=$s?array_column($s['rows'],null,'date'):[];
            $a=$rows[$anchor['date']]??null;$b=$rows[$outcome]??null;
            if(!$a||!$b)return ['status'=>'HOLD_MISSING_EXACT_SESSIONS','label'=>null,'requests'=>0,'model_training_admitted'=>false];
            if($a['source_sha256']!==$anchor['source_sha256']||$a['close']!==$anchor['close']||$s['price_basis']!==$p['market']['evidence']['price_basis']||$s['currency']!==$p['market']['evidence']['currency'])return ['status'=>'HOLD_ANCHOR_REVISION','label'=>null,'requests'=>0,'model_training_admitted'=>false];
            $payload=['contract'=>$p['contract'],'snapshot_sha256'=>$p['snapshot_sha256'],'snapshot_id'=>$id,'identity'=>$p['identity'],'source'=>$s['source'],'decision_cutoff'=>$p['decision_cutoff'],'outcome_date'=>$outcome,'observation_cutoff'=>$cutoff,'anchor'=>$anchor,'outcome'=>array_intersect_key($b,array_flip(['date','close','source_sha256','locally_observed_at'])),
                'label_type'=>'RAW_CLOSE_CHANGE_NOT_TOTAL_RETURN','raw_close_change_pct'=>round(100*($b['close']/$a['close']-1),8),'status'=>'RESEARCH_ONLY','model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
            $sha=$this->digest($payload);
            DB::table('ii_pit_outcome_labels')->insertOrIgnore(['user_id'=>$owner,'snapshot_id'=>$id,'outcome_date'=>$outcome,'observation_cutoff'=>$cutoff,'label_sha256'=>$sha,'payload'=>$this->json($payload),'created_at'=>now('UTC')]);
            return $this->readLabel($owner,(int)DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'label_sha256'=>$sha])->value('id'));
        });
    }
    public function readLabel(int $owner,int $id):array{
        $this->owner($owner);
        $r=DB::table('ii_pit_outcome_labels')->where(['user_id'=>$owner,'id'=>$id])->first();
        if(!$r)throw new \InvalidArgumentException('II_LABEL_NOT_FOUND');
        if(!hash_equals($r->label_sha256,hash('sha256',$r->payload)))throw new \RuntimeException('II_LABEL_INTEGRITY');
        $p=json_decode($r->payload,true,32,JSON_THROW_ON_ERROR);$snapshot=$this->read($owner,(int)$r->snapshot_id);
        if(!in_array($p['contract'],[self::CONTRACT,self::LEGACY_CONTRACT],true)||$p['snapshot_id']!==(int)$r->snapshot_id||$p['contract']!==$snapshot['contract']||$p['snapshot_sha256']!==$snapshot['snapshot_sha256']||$p['outcome_date']!==$r->outcome_date||$p['observation_cutoff']!==$r->observation_cutoff||$p['model_training_admitted']!==false||$p['predictive_admitted']!==false||$p['trading_authorized']!==false)throw new \RuntimeException('II_LABEL_PARITY');
        return $p+['id'=>$id,'label_sha256'=>$r->label_sha256,'requests'=>0];
    }
    public function inventory(int $owner):array{
        $this->owner($owner);
        return ['contract'=>self::CONTRACT,'snapshots'=>DB::table('ii_pit_feature_snapshots')->where('user_id',$owner)->count(),'labels'=>DB::table('ii_pit_outcome_labels')->where('user_id',$owner)->count(),'training_admitted'=>0,'requests'=>0];
    }
}
