<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use MathPHP\Statistics\Regression\Linear;

/** Retrospective, cutoff-bounded event-window measurement. No causal or
 * predictive inference, no external requests, no automatic event-time guessing. */
final class EconomicEventImpact
{
    public const CONTRACT='II_EVENT_IMPACT_V1';
    private const TZ=['XNAS'=>'America/New_York','XNYS'=>'America/New_York','XASE'=>'America/New_York','XIDX'=>'Asia/Jakarta','XTAI'=>'Asia/Taipei','XHKG'=>'Asia/Hong_Kong','XSHG'=>'Asia/Shanghai','XTKS'=>'Asia/Tokyo','XETR'=>'Europe/Berlin'];
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_IMPACT_OWNER');
    }
    private function hash(array $a):string{
        return hash('sha256',json_encode($a,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION|JSON_UNESCAPED_SLASHES));
    }
    private function utc(string $s):string{
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$s,new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d H:i:s')!==$s)throw new \RuntimeException('II_IMPACT_TIME');
        return $s;
    }
    /** Shared local event evidence resolver. No inference from titles. */
    public function event(int $owner,string $source,string $subject,?string $accession,string $cutoff):?array{
        $this->owner($owner);
        if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString())throw new \InvalidArgumentException('II_IMPACT_CUTOFF');
        if(isset(EconomicEventWarehouse::SOURCES[$source])){
            if($accession!==null)throw new \InvalidArgumentException('II_IMPACT_EVENT_SCOPE');
            return $this->notice($owner,$source,$subject,$cutoff);
        }
        if($source===TwseMaterialNotices::SOURCE){
            if(!preg_match('/^[a-f0-9]{64}$/D',$subject)||!is_string($accession)||!preg_match('/^[a-f0-9]{64}$/D',$accession))throw new \InvalidArgumentException('II_IMPACT_MATERIAL_SCOPE');
            $history=app(OfficialMarketReferenceArchive::class)->materialNoticeHistory($owner,$cutoff);
            foreach($history['versions'] as $v){
                if($v['source_sha256']!==$subject)continue;
                if($v['acquired_at']>=$cutoff.' 00:00:00')throw new \RuntimeException('II_IMPACT_MATERIAL_CUTOFF');
                foreach($v['rows'] as $row){
                    if($row['notice_sha256']!==$accession)continue;
                    if($row['speech_at_utc']>=$cutoff.' 00:00:00')return null;
                    return ['source'=>$source,'subject'=>$subject,'kind'=>'SOURCE_REPORTED_ISSUER_NOTICE','category'=>'corporate',
                        'title'=>mb_substr($row['title'],0,1000),'published_at'=>$this->utc($row['speech_at_utc']),'observed_at'=>$this->utc($v['acquired_at']),
                        'sha256'=>$row['notice_sha256'],'archive_sha256'=>$v['source_sha256'],'source_url'=>$v['source_url'],
                        'source_reported_identity'=>$row['identity'],'fact_date_reported'=>$row['fact_date_reported'],
                        'issuer_id'=>null,'actual'=>null,'consensus'=>null,'surprise'=>null];
                }
            }
            return null;
        }
        if($source==='BLS_CPI_RELEASE'){
            if($accession!==null)throw new \InvalidArgumentException('II_IMPACT_EVENT_SCOPE');
            $r=app(ExtendedMarketHistory::class)->read($owner,$source,$subject,$cutoff);
            if(!$r)return null;
            if(DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>$source,'identity'=>$subject])->where('acquired_at','<',$cutoff.' 00:00:00')->count()!==1)throw new \RuntimeException('II_IMPACT_RELEASE_CONFLICT');
            $v=$r['rows'][0];
            return ['source'=>$source,'subject'=>$subject,'kind'=>'PUBLISHER_RELEASE','category'=>'inflation','title'=>'BLS CPI release','published_at'=>$this->utc($v['published_at']),'observed_at'=>$this->utc($r['acquired_at']),'sha256'=>$r['source_sha256'],'source_url'=>$r['source_url'],'reference_period'=>$v['date'],'actual'=>array_intersect_key($v,array_flip(['cpi_u_mom_sa_pct','cpi_u_yoy_nsa_pct'])),'consensus'=>null,'surprise'=>null,'issuer_id'=>null];
        }
        if(in_array($source,['SEC_SUBMISSIONS','SEC_OLDER_SUBMISSIONS'],true)){
            if(!is_string($accession)||!preg_match('/^[0-9]{10}-[0-9]{2}-[0-9]{6}$/D',$accession))throw new \InvalidArgumentException('II_IMPACT_ACCESSION');
            $r=app(OfficialMarketReferenceArchive::class)->read($owner,$source,$subject,$cutoff);
            if(!$r)return null;
            $v=array_values(array_filter($r['rows'],fn($x)=>($x['kind']??null)==='FILING_CANDIDATE'&&$x['accession']===$accession));
            if(!$v)return null;
            if(count($v)!==1)throw new \RuntimeException('II_IMPACT_FILING_CONFLICT');
            $v=$v[0];$a=$v['acceptance_reported'];
            // SEC acceptance may be missing or timezone-ambiguous: do not infer.
            if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}(?:\.\d{1,6})?(?:Z|[+-]\d{2}:\d{2})$/D',$a))throw new \RuntimeException('II_IMPACT_FILING_TIME');
            $d=new \DateTimeImmutable($a);
            $errors=\DateTimeImmutable::getLastErrors();
            if($errors!==false&&($errors['warning_count']||$errors['error_count']))throw new \RuntimeException('II_IMPACT_FILING_TIME');
            return ['source'=>$source,'subject'=>$subject,'kind'=>'FILING_METADATA_CANDIDATE','category'=>'corporate','title'=>$v['form'],'published_at'=>$d->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'observed_at'=>$this->utc($r['acquired_at']),'sha256'=>$r['source_sha256'],'source_url'=>$v['document_url'],'actual'=>null,'consensus'=>null,'surprise'=>null,'issuer_id'=>$v['issuer_id'],'accession'=>$accession,'tags'=>$v['tags']];
        }
        throw new \InvalidArgumentException('II_IMPACT_EVENT_SOURCE');
    }
    /** Current or cutoff-bounded verified notice metadata, never issuer attribution. */
    public function notice(int $owner,string $source,string $subject,?string $cutoff=null):?array{
        $this->owner($owner);
        if($cutoff!==null&&(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString()))throw new \InvalidArgumentException('II_IMPACT_CUTOFF');
        if(!isset(EconomicEventWarehouse::SOURCES[$source]))throw new \InvalidArgumentException('II_IMPACT_EVENT_SOURCE');
            $r=app(EconomicEventWarehouse::class)->event($owner,$source,$subject,$cutoff);
            if(!$r)return null;
            $e=$r['event'];$p=json_decode($e['payload'],true,16,JSON_THROW_ON_ERROR);
            if($p['published_at']!==$e['published_at']||$p['source_url']!==$e['source_url']||$p['title']!==$e['title']||$e['category']!==EconomicEventWarehouse::SOURCES[$source][1]||($p['kind']??null)!==($source===EconomicEventWarehouse::INDEPENDENT?'INDEPENDENT_HEADLINE_METADATA':'PUBLICATION_NOTICE')||hash('sha256',$p['source_url'])!==$subject)throw new \RuntimeException('II_IMPACT_EVENT_PARITY');
            $attribution=[];
            if($source===EconomicEventWarehouse::INDEPENDENT){
                if(($p['publisher']??null)!=='Global Voices'||!is_string($p['author']??null)||trim($p['author'])===''||($p['rights_reference']??null)!==EconomicEventWarehouse::INDEPENDENT_RIGHTS||($p['usage_scope']??null)!=='LOCAL_HEADLINE_METADATA_ONLY_NO_TRAINING')throw new \RuntimeException('II_IMPACT_ATTRIBUTION');
                $attribution=['author'=>$p['author'],'publisher'=>$p['publisher'],'rights_reference'=>$p['rights_reference'],'usage_scope'=>$p['usage_scope']];
            }
            if($p['published_at']>now('UTC')->format('Y-m-d H:i:s')||$r['locally_observed_at']>now('UTC')->format('Y-m-d H:i:s'))throw new \RuntimeException('II_IMPACT_FUTURE_NOTICE');
            return $attribution+['source'=>$source,'subject'=>$subject,'kind'=>$p['kind'],'category'=>$e['category'],'title'=>$p['title'],'published_at'=>$this->utc($p['published_at']),'observed_at'=>$this->utc($r['locally_observed_at']),'sha256'=>$e['version_hash'],'source_url'=>$p['source_url'],'actual'=>null,'consensus'=>null,'surprise'=>null,'issuer_id'=>null];
    }
    private function series(int $owner,string $identity,string $source,string $from,string $to,string $cutoff):?array{
        $h=app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$cutoff);
        if(isset($h['source_errors'][$source]))throw new \RuntimeException('II_IMPACT_SOURCE_REVIEW');
        $s=array_values(array_filter($h['series'],fn($x)=>$x['source']===$source));
        if(!$s)return null;
        if(count($s)!==1||$s[0]['integrity']!=='RAW_HASH_VERIFIED')throw new \RuntimeException('II_IMPACT_SOURCE_AMBIGUOUS');
        foreach($s[0]['rows'] as $r)if(!is_string($r['locally_observed_at'])||$this->utc($r['locally_observed_at'])>=$cutoff.' 00:00:00'||!preg_match('/^[a-f0-9]{64}$/D',(string)$r['source_sha256']))throw new \RuntimeException('II_IMPACT_ROW_LINEAGE');
        return $s[0];
    }
    private function changes(array $rows):array{
        $out=[];
        for($i=1;$i<count($rows);$i++)$out[]=100*($rows[$i]['close']/$rows[$i-1]['close']-1);
        return $out;
    }
    private function sd(array $v):?float{
        $n=count($v);if($n<2)return null;$mean=array_sum($v)/$n;
        return sqrt(array_sum(array_map(fn($x)=>($x-$mean)**2,$v))/($n-1));
    }
    private function evidence(array $s):array{
        return ['source'=>$s['source'],'currency'=>$s['currency'],'price_basis'=>$s['price_basis'],'rows_sha256'=>$this->hash($s['rows']),'source_hashes'=>array_values(array_unique(array_column($s['rows'],'source_sha256'))),'first_date'=>$s['first_date'],'last_date'=>$s['last_date'],'observations'=>$s['observations']];
    }

    /** Shared bounded acquisition scope derived from the reviewed calendar.
     * Acquisition can start on review day; research still uses exclusive cutoff. */
    public static function revenueCalendarScope():array{
        $m=json_decode(file_get_contents(resource_path('data/tsmc-revenue-calendar-v2.json')),true,16,JSON_THROW_ON_ERROR);
        $dates=array_column($m['rows'],'publication_date');
        if(!$dates||count($dates)>120||count($dates)!==count($m['rows']))throw new \RuntimeException('II_REVENUE_CALENDAR_SCOPE');
        foreach($dates as $d)if(!is_string($d)||!UnifiedHistoricalMarketData::date($d))throw new \RuntimeException('II_REVENUE_CALENDAR_SCOPE');
        return ['identity'=>$m['identity'],'reviewed_on'=>$m['reviewed_on'],
            'from'=>(new \DateTimeImmutable(min($dates)))->modify('-50 days')->format('Y-m'),
            'to'=>(new \DateTimeImmutable(max($dates)))->modify('+21 days')->format('Y-m')];
    }

    /** Fixed, manually reviewed public facts. Do not call the review date
     * an original observed timestamp or infer consensus from YoY growth. */
    public function revenueReleaseStudy(int $owner,string $cutoff,array $costs,bool $calendar=false,string $priceSource='TWSE_MONTHLY'):array{
        return $this->revenueReplay($owner,$cutoff,$costs,$calendar,$priceSource,false);
    }

    /** Current archive research only, not an as-available historical replay. */
    public function currentRevenueCalendar(int $owner,array $costs):array{
        return $this->revenueReplay($owner,now('UTC')->toDateString(),$costs,true,'TWSE_MONTHLY',true);
    }

    private function revenueReplay(int $owner,string $cutoff,array $costs,bool $calendar,string $priceSource,bool $current):array{
        $this->owner($owner);
        if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString())throw new \InvalidArgumentException('II_IMPACT_CUTOFF');
        foreach(['buy_bps','sell_bps'] as $k){
            $v=$costs[$k]??null;
            if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>1000)throw new \InvalidArgumentException('II_REVENUE_EVENT_COSTS');
            $costs[$k]=(float)$v;
        }
        $tax=$costs['dividend_tax_pct']??null;
        $costs=array_intersect_key($costs,array_flip(['buy_bps','sell_bps']));
        if($tax!==null){
            if(!is_numeric($tax)||!is_finite((float)$tax)||$tax<0||$tax>100)throw new \InvalidArgumentException('II_REVENUE_EVENT_COSTS');
            $costs['dividend_tax_pct']=(float)$tax;
        }
        if(!in_array($priceSource,['TWSE_MONTHLY','TWSE_DAILY','FINMIND'],true))throw new \InvalidArgumentException('II_REVENUE_PRICE_SOURCE');
        $raw=file_get_contents(resource_path($calendar?'data/tsmc-revenue-calendar-v2.json':'data/tsmc-revenue-release-specimen.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $base=['contract'=>'II_REVENUE_EVENT_REPLAY_V1','identity'=>$m['identity'],'as_of'=>$cutoff,
            'reviewed_on'=>$m['reviewed_on'],'manifest_sha256'=>hash('sha256',$raw),'selection'=>$m['selection'],
            'cost_assumptions'=>$costs,'horizon_observations'=>5,'price_source'=>$priceSource,'manifest_contract'=>$m['contract'],'rows'=>[],'summary'=>null,
            'original_publication_time_verified'=>false,'original_vintage_verified'=>false,'calendar_verified'=>false,
            'corporate_actions_verified'=>false,'dividends_included'=>false,'execution_verified'=>false,'causal_attribution_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN','requests'=>0];
        $finish=fn(array $r)=>$r+['report_sha256'=>$this->hash($r)];
        if($current){
            $base['as_of']=null;
            $base['information_mode']='CURRENT_ARCHIVE_RETROSPECTIVE_NOT_PIT';
            $base['evaluated_at']=now('UTC')->toDateTimeString();
        }
        if($current?$cutoff<$m['reviewed_on']:$cutoff<=$m['reviewed_on'])return $finish($base+['status'=>'HOLD_RELEASE_REVIEW_NOT_AVAILABLE_AT_CUTOFF']);
        // Reviewed public exchange closure evidence, not a complete session calendar.
        $closures=[['from'=>'2026-02-12','to'=>'2026-02-20','reviewed_on'=>'2026-12-07',
            'source_url'=>'https://eshop.twse.com.tw/en/news/detail/8a82e9e69c3aecea019c51422d670027',
            'source_kind'=>'OFFICIAL_EXCHANGE_CLOSURE_NOTICE']];
        $base['reviewed_closure_evidence']=$closures;
        $revenue=$current?['rows'=>[]]:app(FinMindRevenueHistory::class)->inspect($owner,'2330',$cutoff);
        $lookup=array_column($revenue['rows'],null,'period');
        $currentRows=[];$currentReview=false;
        if($current){
            $scope=self::revenueCalendarScope();
            $end=min($scope['to'].'-'.(new \DateTimeImmutable($scope['to'].'-01'))->format('t'),(new \DateTimeImmutable($cutoff))->modify('-1 day')->format('Y-m-d'));
            try{
                $archive=app(TaiwanLocalHistory::class)->currentMonthly($owner,'2330',$scope['from'].'-01',$end);
                $currentRows=$archive['rows'];$base['evaluated_at']=$archive['evaluated_at'];
            }catch(\RuntimeException $e){
                $currentReview=true;
                \Illuminate\Support\Facades\Log::warning('II_REVENUE_CURRENT_ARCHIVE_REVIEW',['exception_class'=>get_class($e)]);
            }
        }
        $capital=1.0;$wins=0;$measured=0;$lastExit=null;$priorEvent=null;
        foreach($m['rows'] as $event){
            $day=$event['publication_date'];
            $from=(new \DateTimeImmutable($day))->modify('+1 day')->format('Y-m-d');
            $to=min((new \DateTimeImmutable($day))->modify('+21 days')->format('Y-m-d'),(new \DateTimeImmutable($cutoff))->modify('-1 day')->format('Y-m-d'));
            $r=$event+['publication_time'=>null,'consensus'=>null,'surprise'=>null,'status'=>'HOLD_NO_PRICE_SERIES','measurement'=>null,'revenue_crosscheck'=>null];
            if($tax!==null)$r['conditional_cash_scenario']=null;
            $v=$lookup[$event['period']]??null;
            if($v){
                $amountMatches=isset($event['revenue_million_twd'])?abs($v['revenue_reported']/1e6-$event['revenue_million_twd'])<=.500001:abs($v['revenue_reported']/1e9-$event['revenue_billion_twd'])<=.00500001;
                $yoyMatches=$v['yoy_pct']!==null&&abs($v['yoy_pct']-$event['yoy_pct'])<=.05000001;
                $r['revenue_crosscheck']=['status'=>$amountMatches&&$yoyMatches?'ROUNDED_VALUES_MATCH':'REVIEW_DIFFERENCE_OR_MISSING',
                    'source_sha256'=>$revenue['source_sha256'],'locally_observed_at'=>$revenue['locally_observed_at'],
                    'provider_ingestion_date'=>$v['provider_ingestion_date'],'amount_matches'=>$amountMatches,'yoy_matches'=>$yoyMatches];
            }
            if($calendar){
                $r['yoy_acceleration_pp']=$priorEvent!==null?$event['yoy_pct']-$priorEvent['yoy_pct']:null;
                $r['pre_event_features']=null;
                $r['coverage']=null;
            }
            if($from<=$to){
                $start=$calendar?(new \DateTimeImmutable($day))->modify('-50 days')->format('Y-m-d'):$from;
                $series=null;
                if($current){
                    if($currentReview)$r['status']='HOLD_PRICE_SOURCE_REVIEW';
                    else{
                        $window=array_values(array_filter($currentRows,fn($v)=>$v['date']>=$start&&$v['date']<=$to));
                        if($window)$series=['rows'=>$window];
                    }
                }else{
                    try{$series=$this->series($owner,$m['identity'],$priceSource,$start,$to,$cutoff);}
                    catch(\RuntimeException $e){if($e->getMessage()!=='II_IMPACT_SOURCE_REVIEW')throw $e;$r['status']='HOLD_PRICE_SOURCE_REVIEW';}
                }
                if($calendar)$r['coverage']=$this->revenueCoverage($series['rows']??[],$start,$day,$to,$r['status']==='HOLD_PRICE_SOURCE_REVIEW');
                if($series){
                    if($calendar)$r['pre_event_features']=$this->revenuePreFeatures($series['rows'],$day,$closures);
                    $r['measurement']=$this->revenueWindow($series['rows'],$day,$costs,$closures);
                    $r['status']=$r['measurement']?'RETROSPECTIVE_PRICE_SCENARIO':'HOLD_INSUFFICIENT_OR_STALE_WINDOW';
                    if($r['measurement']){
                        $v=$r['measurement'];
                        if($lastExit!==null&&$v['entry']['date']<=$lastExit)throw new \RuntimeException('II_REVENUE_EVENT_OVERLAP');
                        $lastExit=$v['exit']['date'];$measured++;$wins+=(int)($v['net_price_return_pct']>0);
                        $capital*=1+$v['net_price_return_pct']/100;
                        if($tax!==null){
                            $r['conditional_cash_scenario']=app(DividendCaptureStudy::class)->cashWindow($owner,$m['identity'],
                                $v['entry'],$v['exit'],$series['price_basis']??'SOURCE_REPORTED_UNVERIFIED',$series['currency']??'TWD',
                                $current?null:$cutoff,$costs);
                        }
                    }
                }
            }
            $base['rows'][]=$r;$priorEvent=$event;
        }
        $base['summary']=['release_count'=>count($m['rows']),'measured_count'=>$measured,'positive_net_count'=>$wins,
            'compounded_net_price_pct'=>$measured===count($m['rows'])?100*($capital-1):null,
            'reason'=>$calendar?'FIXED_CONSECUTIVE_CALENDAR_EXPLORATORY_NO_MODEL_FIT':'SMALL_CONVENIENCE_SAMPLE_NO_MODEL_FIT'];
        if($tax!==null){
            $resolved=array_values(array_filter($base['rows'],fn($r)=>($r['conditional_cash_scenario']['conditional_net_pct']??null)!==null));
            $base['conditional_cash_summary']=['measured_price_windows'=>$measured,'conditional_cash_windows'=>count($resolved),
                'matched_price_only_net_mean_pct'=>$resolved?array_sum(array_column(array_column($resolved,'measurement'),'net_price_return_pct'))/count($resolved):null,
                'matched_conditional_net_mean_pct'=>$resolved?array_sum(array_column(array_column($resolved,'conditional_cash_scenario'),'conditional_net_pct'))/count($resolved):null,
                'compounded_total_return_pct'=>null,'total_return_verified'=>false,'scope'=>'REPORTED_CASH_WINDOWS_ONLY_NO_ZERO_IMPUTATION'];
        }
        if($calendar){
            $base['policy_comparison']=$this->revenuePolicies($base['rows']);
            $base['policy_cost_sensitivity']=$this->revenueCostSensitivity($base['rows'],$costs);
            $base['coverage_summary']=['pre_feature_ready'=>count(array_filter($base['rows'],fn($r)=>$r['pre_event_features']!==null)),
                'post_window_ready'=>$measured,
                'paired_feature_and_outcome_ready'=>count(array_filter($base['rows'],fn($r)=>$r['pre_event_features']!==null&&$r['yoy_acceleration_pp']!==null&&$r['measurement']!==null)),
                'source_review_events'=>count(array_filter($base['rows'],fn($r)=>$r['status']==='HOLD_PRICE_SOURCE_REVIEW')),
                'session_completeness_verified'=>false];
        }
        return $finish($base+['status'=>$measured?'EXPLORATORY_RELEASE_PRICE_REPLAY':'HOLD_MISSING_LOCAL_PRICE_WINDOWS']);
    }

    /** Missing observations are diagnostics, not a verified session calendar.
     * Edge months without rows can be normal; no claim of missing sessions. */
    private function revenueCoverage(array $rows,string $from,string $day,string $to,bool $review):array{
        $pre=0;$post=0;$months=[];
        foreach($rows as $r){
            $d=$r['date'];
            if($d<$from||$d>$to)continue;
            $months[substr($d,0,7)]=true;
            $pre+=(int)($d<$day);$post+=(int)($d>$day);
        }
        $empty=[];
        for($m=new \DateTimeImmutable(substr($from,0,7).'-01');$m->format('Y-m')<=substr($to,0,7);$m=$m->modify('+1 month')){
            $k=$m->format('Y-m');if(!isset($months[$k]))$empty[]=$k;
        }
        return ['from'=>$from,'to'=>$to,'pre_observations'=>$pre,'pre_minimum'=>21,'post_observations'=>$post,'post_minimum'=>5,
            'months_without_rows'=>$review?null:$empty,'source_review_required'=>$review,'session_completeness_verified'=>false];
    }

    /** Allow a long gap only if every intervening weekday is covered
     * by reviewed exchange closure evidence. Never waive price validity. */
    private function revenueGapAllowed(string $from,string $to,array $closures):bool{
        if($to<=$from)return false;
        $a=new \DateTimeImmutable($from);$b=new \DateTimeImmutable($to);
        $gap=$a->diff($b)->days;
        if($gap<=7)return true;
        if($gap>31)return false;
        for($d=$a->modify('+1 day');$d<$b;$d=$d->modify('+1 day')){
            if((int)$d->format('N')>=6)continue;
            $date=$d->format('Y-m-d');$covered=false;
            foreach($closures as $v)if($date>=$v['from']&&$date<=$v['to']){$covered=true;break;}
            if(!$covered)return false;
        }
        return true;
    }

    private function revenuePreFeatures(array $rows,string $day,array $closures=[]):?array{
        $pre=array_slice(array_values(array_filter($rows,fn($x)=>$x['date']<$day)),-21);
        if(count($pre)!==21)return null;
        foreach($pre as $i=>$v){
            if($v['close']<=0||$v['volume']<=0||($i>0&&($v['date']<=$pre[$i-1]['date']||
                !$this->revenueGapAllowed($pre[$i-1]['date'],$v['date'],$closures))))return null;
        }
        if(!$this->revenueGapAllowed($pre[20]['date'],$day,$closures))return null;
        return ['last_pre_event_date'=>$pre[20]['date'],'momentum_5_pct'=>100*($pre[20]['close']/$pre[15]['close']-1),
            'momentum_20_pct'=>100*($pre[20]['close']/$pre[0]['close']-1),'volatility_20_pct'=>$this->sd($this->changes($pre)),
            'source_hashes'=>array_values(array_unique(array_column($pre,'source_sha256')))];
    }
    /** Fixed simple challengers, same complete feature opportunities.
     * Missing future outcome cannot be used to cancel a selected trade. */
    private function revenuePolicies(array $rows):array{
        $names=['CASH','ALWAYS','POSITIVE_GROWTH','ACCELERATING_GROWTH','POSITIVE_MOMENTUM','ACCELERATION_AND_MOMENTUM'];
        $eligible=array_values(array_filter($rows,fn($r)=>$r['pre_event_features']!==null&&$r['yoy_acceleration_pp']!==null));
        $out=[];
        foreach($names as $m){
            $eq=1.0;$peak=1.0;$dd=0.0;$trades=0;$wins=0;$missing=0;$resolved=0;
            foreach($eligible as $r){
                $acc=$r['yoy_acceleration_pp']>0;$trend=$r['pre_event_features']['momentum_20_pct']>0;
                $take=match($m){'CASH'=>false,'ALWAYS'=>true,'POSITIVE_GROWTH'=>$r['yoy_pct']>0,
                    'ACCELERATING_GROWTH'=>$acc,'POSITIVE_MOMENTUM'=>$trend,'ACCELERATION_AND_MOMENTUM'=>$acc&&$trend};
                $net=$r['measurement']['net_price_return_pct']??null;
                if($net===null){$missing+=(int)$take;continue;}
                $resolved++;
                if($take){$eq*=1+$net/100;$trades++;$wins+=(int)($net>0);}
                $peak=max($peak,$eq);$dd=max($dd,100*(1-$eq/$peak));
            }
            $out[$m]=['resolved_opportunities'=>$resolved,'trades'=>$trades,'wins'=>$wins,'unresolved_active'=>$missing,
                'net_price_return_pct'=>$resolved&&!$missing?100*($eq-1):null,'window_close_drawdown_pct'=>$resolved&&!$missing?$dd:null];
        }
        return ['eligible_opportunities'=>count($eligible),'missing_pre_event_features_or_prior_release'=>count($rows)-count($eligible),
            'methods'=>$out,'scope'=>'FIXED_RULES_SAME_FEATURE_SAMPLE_NOT_VALIDATED_NO_MODEL_FIT'];
    }

    /** Fixed, disclosed cost scenarios on the identical feature sample.
     * Never use realized return to choose trades or fill missing outcomes. */
    private function revenueCostSensitivity(array $rows,array $costs):array{
        $scenarios=['ZERO_COST_DIAGNOSTIC'=>['buy_bps'=>0.0,'sell_bps'=>0.0],
            'CONFIGURED'=>['buy_bps'=>(float)$costs['buy_bps'],'sell_bps'=>(float)$costs['sell_bps']]];
        if($costs['buy_bps']<=975&&$costs['sell_bps']<=975)
            $scenarios['STRESS_PLUS_25_BPS_EACH']=['buy_bps'=>$costs['buy_bps']+25.0,'sell_bps'=>$costs['sell_bps']+25.0];
        $out=[];
        foreach($scenarios as $name=>$scenario){
            $copy=$rows;
            foreach($copy as &$r){
                if($r['measurement']===null)continue;
                $m=$r['measurement'];$buy=$m['entry']['open'];$sell=$m['exit']['close'];
                $r['measurement']['net_price_return_pct']=100*($sell*(1-$scenario['sell_bps']/10000)/($buy*(1+$scenario['buy_bps']/10000))-1);
            }unset($r);
            $out[$name]=['cost_assumptions'=>$scenario,'comparison'=>$this->revenuePolicies($copy)];
        }
        return ['scenarios'=>$out,'scope'=>'FIXED_COST_DIAGNOSTICS_NO_MODEL_SELECTION',
            'stress_omitted_at_cost_limit'=>!isset($scenarios['STRESS_PLUS_25_BPS_EACH']),
            'cash_interest_included'=>false,'dividends_included'=>false,'execution_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }

    public function revenueWindow(array $rows,string $day,array $costs,array $closures=[]):?array{
        $after=array_values(array_filter($rows,fn($x)=>$x['date']>$day));
        if(count($after)<5)return null;
        $window=array_slice($after,0,5);$previous=$day;
        foreach($window as $v){
            if($v['date']<=$previous||$v['volume']<=0||$v['open']<=0||$v['close']<=0||
                !$this->revenueGapAllowed($previous,$v['date'],$closures))return null;
            $previous=$v['date'];
        }
        $entry=$window[0];$exit=$window[4];
        $buy=$entry['open'];$sell=$exit['close'];
        return ['definition'=>'FIRST_OBSERVED_OPEN_AFTER_PUBLICATION_DAY_TO_FIFTH_OBSERVED_CLOSE',
            'entry'=>$entry,'exit'=>$exit,'source_hashes'=>array_values(array_unique(array_column($window,'source_sha256'))),
            'gross_price_return_pct'=>100*($sell/$buy-1),
            'net_price_return_pct'=>100*($sell*(1-$costs['sell_bps']/10000)/($buy*(1+$costs['buy_bps']/10000))-1),
            'dividends_included'=>false,'actual_execution_verified'=>false];
    }

    public function study(int $owner,string $eventSource,string $subject,string $identity,string $priceSource,string $cutoff,int $post=3,?string $benchmark=null,?string $benchmarkSource=null,?string $accession=null):array{
        $this->owner($owner);
        if(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString()||$post<1||$post>10||!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$identity)||!in_array($priceSource,PointInTimeFeatureStore::SOURCES,true)||(($benchmark===null)!==($benchmarkSource===null))||($benchmark!==null&&($benchmark===$identity||!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$benchmark)||!in_array($benchmarkSource,PointInTimeFeatureStore::SOURCES,true))))throw new \InvalidArgumentException('II_IMPACT_SCOPE');
        $mic=substr(strrchr($identity,'@'),1);$tz=self::TZ[$mic]??null;
        if($tz===null)throw new \InvalidArgumentException('II_IMPACT_EXCHANGE_TIMEZONE');
        return DB::transaction(function()use($owner,$eventSource,$subject,$identity,$priceSource,$cutoff,$post,$benchmark,$benchmarkSource,$accession,$mic,$tz){
            $base=['contract'=>self::CONTRACT,'identity'=>$identity,'analysis_cutoff'=>$cutoff,'price_source'=>$priceSource,'requested_post_observations'=>$post,'benchmark_identity'=>$benchmark,'benchmark_source'=>$benchmarkSource,'event'=>null,'measurement'=>null,'comparison'=>null,'causal_attribution_verified'=>false,'publication_vintage_verified'=>false,'calendar_verified'=>false,'corporate_actions_verified'=>false,'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'decision'=>'ABSTAIN','requests'=>0];
            $finish=fn(array $v)=>$v+['report_sha256'=>$this->hash($v)];
            $event=$this->event($owner,$eventSource,$subject,$accession,$cutoff);$base['event']=$event;
            if(!$event)return $finish($base+['status'=>'HOLD_NO_EVENT_AT_CUTOFF']);
            if($event['published_at']>=$cutoff.' 00:00:00'||$event['observed_at']>=$cutoff.' 00:00:00')return $finish($base+['status'=>'HOLD_EVENT_NOT_KNOWN']);
            $day=(new \DateTimeImmutable($event['published_at'],new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone($tz));
            $eventDay=$day->format('Y-m-d');$base['event_local_date']=$eventDay;$base['exchange_timezone']=$tz;
            if($eventSource===TwseMaterialNotices::SOURCE){
                if(($event['source_reported_identity']??null)!==$identity)return $finish($base+['status'=>'HOLD_ISSUER_LINK']);
                $base['issuer_mapping_status']='SOURCE_REPORTED_CODE_ONLY';
            }
            if($event['issuer_id']!==null){
                $sc=app(HistoricalMarketReferenceEvidence::class)->securityContext($owner,$identity,$eventDay,$eventDay,$cutoff);
                $expected='CIK:'.substr($event['issuer_id'],4);
                if(($sc['issuer_id']??null)!==$expected||$sc['status']!=='OWNER_ATTESTED_REFERENCE')return $finish($base+['status'=>'HOLD_ISSUER_LINK']);
                $base['issuer_mapping_status']='OWNER_ATTESTED_ONLY';
            }
            $from=$day->modify('-180 days')->format('Y-m-d');
            $to=min($day->modify('+30 days')->format('Y-m-d'),(new \DateTimeImmutable($cutoff))->modify('-1 day')->format('Y-m-d'),now('UTC')->subDay()->toDateString());
            if($to<=$eventDay)return $finish($base+['status'=>'HOLD_POST_WINDOW_NOT_MATURE']);
            $s=$this->series($owner,$identity,$priceSource,$from,$to,$cutoff);
            if(!$s)return $finish($base+['status'=>'HOLD_NO_PRICE_SERIES']);
            $pre=array_values(array_filter($s['rows'],fn($r)=>$r['date']<$eventDay));
            $after=array_values(array_filter($s['rows'],fn($r)=>$r['date']>$eventDay));
            if(count($pre)<21||count($after)<$post)return $finish($base+['status'=>'HOLD_INSUFFICIENT_WINDOW']);
            $pre=array_slice($pre,-61);$after=array_slice($after,0,$post);
            $anchor=end($pre);$last=end($after);
            // Reject stale endpoints. Not a claim of complete trading calendar.
            if((new \DateTimeImmutable($anchor['date']))->diff(new \DateTimeImmutable($eventDay))->days>7||(new \DateTimeImmutable($eventDay))->diff(new \DateTimeImmutable($after[0]['date']))->days>7)return $finish($base+['status'=>'HOLD_STALE_ENDPOINT']);
            $preChanges=$this->changes($pre);$postChanges=$this->changes($after);
            $raw=100*($last['close']/$anchor['close']-1);
            $base['measurement']=['definition'=>'LAST_OBSERVED_PRE_EVENT_CLOSE_TO_NTH_OBSERVED_POST_EVENT_CLOSE','volatility_definition'=>'SAMPLE_SD_OF_WITHIN_SIDE_CONSECUTIVE_OBSERVED_CLOSE_CHANGES','outcome_horizon_verified'=>false,'event_day_close_excluded'=>true,'includes_unresolved_event_day_and_overnight_move'=>true,'anchor'=>$anchor,'outcome'=>$last,'post_observations'=>count($after),'raw_close_change_pct'=>$raw,'pre_daily_volatility_pct'=>$this->sd($preChanges),'post_daily_volatility_pct'=>$this->sd($postChanges),'pre_return_observations'=>count($preChanges),'post_return_observations'=>count($postChanges),'event_observed_before_event_day'=>$event['observed_at']<$day->setTime(0,0)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'evidence'=>$this->evidence($s)];
            if($benchmark!==null){
                $b=$this->series($owner,$benchmark,$benchmarkSource,$from,$to,$cutoff);
                $dates=array_column(array_merge($pre,$after),'date');
                $matched=$b?array_values(array_filter($b['rows'],fn($r)=>$r['date']>=$dates[0]&&$r['date']<=end($dates)&&$r['date']!==$eventDay)):[];
                if(!$b||substr(strrchr($benchmark,'@'),1)!==$mic||$b['currency']!==$s['currency']||$b['price_basis']!==$s['price_basis']||$b['source']!==$s['source']||array_column($matched,'date')!==$dates){
                    $base['comparison']=['status'=>'HOLD_INCOMPARABLE_BENCHMARK'];
                }else{
                    $bp=array_slice($matched,0,count($pre));$ba=array_slice($matched,count($pre));$bx=end($bp);$by=end($ba);
                    $br=100*($by['close']/$bx['close']-1);
                    $x=$this->changes($bp);$y=$preChanges;$beta=null;
                    if(count($x)>=30&&($this->sd($x)??0)>1e-9){
                        $fit=new Linear(array_map(fn($i)=>[(float)$x[$i],(float)$y[$i]],array_keys($x)));
                        $beta=$fit->evaluate(1.0)-$fit->evaluate(0.0);
                    }
                    $base['comparison']=['status'=>'RESEARCH_ONLY','benchmark_raw_close_change_pct'=>$br,'benchmark_relative_change_pp'=>$raw-$br,'pre_event_beta'=>$beta,'beta_sample'=>count($x),'market_model_abnormal_return'=>null,'reason'=>'EVENT_DAY_AND_SESSION_COUNT_UNVERIFIED','evidence'=>$this->evidence($b)];
                }
            }
            return $finish($base+['status'=>'RETROSPECTIVE_REACTION_ONLY']);
        });
    }
}
