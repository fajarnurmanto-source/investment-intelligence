<?php
namespace App\Services;

/** Retrospective provider-reported market dates, not official exchange
 * certification or a security-specific calendar. A missing price is not
 * necessarily a missing trade, and a missing provider date is not a holiday. */
final class FinMindTradingCalendar
{
    public const SOURCE='FINMIND_TRADING_CALENDAR';
    public const ID='XTAI:1999-2009';
    public const FROM='1999-01-05';
    public const TO='2009-12-31';
    public const RIGHTS=FinMindHistoryFallback::RIGHTS;
    public static function spec(string $id):array{
        if($id!==self::ID)throw new \InvalidArgumentException('II_FINMIND_CALENDAR_SCOPE');
        return ['url'=>FinMindHistoryFallback::URL.'?dataset=TaiwanStockTradingDate&start_date='.self::FROM.'&end_date='.self::TO,'max'=>262144];
    }
    public static function allowed(string $url):bool{return $url===self::spec(self::ID)['url'];}
    public static function normalize(string $id,string $raw):array{
        $spec=self::spec($id);
        if($raw===''||strlen($raw)>$spec['max'])throw new \RuntimeException('II_FINMIND_CALENDAR_SIZE');
        $j=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        $status=$j['status']??null;
        if($status===429)throw new \RuntimeException('WAIT_QUOTA');
        if($status===402)throw new \RuntimeException('BLOCKED_COST');
        if(in_array($status,[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
        if($status!==200||!is_array($j['data']??null)||!array_is_list($j['data'])||!$j['data']||count($j['data'])>4020)
            throw new \RuntimeException('II_FINMIND_CALENDAR_SCHEMA');
        $days=[];
        foreach($j['data'] as $r){
            $date=$r['date']??null;
            if(!is_array($r)||!is_string($date)||!UnifiedHistoricalMarketData::date($date)||
                $date<self::FROM||$date>self::TO||isset($days[$date]))
                throw new \RuntimeException('II_FINMIND_CALENDAR_DATE');
            $days[$date]=true;
        }
        ksort($days,SORT_STRING);
        $rows=array_map(fn($d)=>['date'=>$d],array_keys($days));
        return ['source'=>self::SOURCE,'identity'=>$id,'rows'=>$rows,'observations'=>count($rows),
            'first_date'=>$rows[0]['date'],'last_date'=>$rows[array_key_last($rows)]['date'],
            'excluded_dates'=>[],'source_sha256'=>hash('sha256',$raw),'rights_reference'=>self::RIGHTS,
            'calendar_complete_verified'=>false,'historical_identity_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false];
    }
    /** Pure date comparison. A declared security suspension is not an
     * exchange-wide closure. No zero-price fills or inferred holidays. */
    public static function compare(string $identity,string $from,string $to,array $calendar,array $prices,?array $fixture):array{
        $dates=array_column($calendar,'date');$first=$dates[0]??null;$last=$dates?end($dates):null;
        $market=[];foreach($dates as $day)if($day>=$from&&$day<=$to)$market[$day]=true;
        $positive=[];$zero=[];$unexpected=[];$outside=[];$suspended=[];
        $umc=$identity==='2303@XTAI'&&now('UTC')->toDateString()>=UmcReviewedCapitalReduction::REVIEWED_ON;
        $isSuspended=static fn($day)=>$umc&&$day>=UmcReviewedCapitalReduction::SUSPENSION_FROM&&$day<=UmcReviewedCapitalReduction::SUSPENSION_TO;
        foreach($prices as $v){
            $day=$v['date'];
            if($v['volume']<=0){$zero[]=$day;continue;}
            $positive[$day]=true;
            if($isSuspended($day))$suspended[]=$day;
            if($first===null||$day<$first||$day>$last)$outside[]=$day;
            elseif(!isset($market[$day]))$unexpected[]=$day;
        }
        $missing=[];$announcedSuspension=[];
        foreach($market as $day=>$_){
            if(isset($positive[$day]))continue;
            if($isSuspended($day))$announcedSuspension[]=$day;
            else $missing[]=$day;
        }
        $fixtureOnly=null;$providerOnly=null;
        if($fixture!==null){
            $f=array_column($fixture,'date');
            $fixtureOnly=array_values(array_diff($f,array_keys($market)));
            $providerOnly=array_values(array_diff(array_keys($market),$f));
        }
        return ['reported_market_dates'=>array_keys($market),'positive_volume_price_dates'=>array_keys($positive),
            'zero_volume_price_dates'=>$zero,'reported_market_dates_without_positive_price'=>$missing,
            'reported_market_dates_during_announced_security_suspension'=>$announcedSuspension,
            'positive_prices_during_announced_suspension'=>$suspended,
            'positive_price_dates_not_in_reported_calendar'=>$unexpected,
            'positive_price_dates_outside_calendar_observed_span'=>$outside,
            'fixture_only_dates'=>$fixtureOnly,'provider_only_dates'=>$providerOnly,
            'calendar_observed_span_contains_requested_range'=>$first!==null&&$first<=$from&&$last>=$to,
            'calendar_complete_verified'=>false,'security_suspension_verified'=>false];
    }
    /** Stable reference identity for research receipts; no acquisition. */
    public function researchReference(int $owner):array{
        $b=['status'=>'MISSING_LOCAL_CALENDAR','source_sha256'=>null,'observed_at'=>null,'first_date'=>null,'last_date'=>null,'rows'=>[]];
        try{
            $a=app(ExtendedMarketHistory::class)->read($owner,self::SOURCE,self::ID);
            if(!$a)return $b;
            if(!$a['temporal_observation_recorded'])return array_replace($b,['status'=>'HOLD_CALENDAR_LINEAGE']);
            return ['status'=>'SOURCE_REPORTED_CALENDAR','source_sha256'=>$a['source_sha256'],'observed_at'=>$a['acquired_at'],
                'first_date'=>$a['first_date'],'last_date'=>$a['last_date'],'rows'=>$a['rows']];
        }catch(\RuntimeException|\JsonException){return array_replace($b,['status'=>'HOLD_SOURCE_INTEGRITY']);}
    }
    /** Audit original candidate windows without replacing existing price
     * proxy results or treating a matching provider calendar as certification.
     * Full feature-to-outcome interval must have exact reported session parity.
     * Known actions are a separate veto; other windows are not certified clean. */
    public static function researchWindows(array $reference,array $prices,array $knownActions,array $windows):array{
        $b=['status'=>$reference['status'],'source_sha256'=>$reference['source_sha256'],'candidate_windows'=>count($windows),
            'date_matched_windows'=>0,'unresolved_outcome_windows'=>0,'known_action_windows'=>0,
            'outside_observed_calendar_span'=>0,'missing_reported_session_windows'=>0,
            'unexpected_price_date_windows'=>0,'nonpositive_volume_windows'=>0,
            'calendar_and_known_action_screened_matured_windows'=>0,
            'calendar_complete_verified'=>false,'full_action_coverage_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false];
        if($reference['status']!=='SOURCE_REPORTED_CALENDAR')return $b;
        $calendar=array_fill_keys(array_column($reference['rows'],'date'),true);
        $byDate=array_column($prices,null,'date');
        $days=array_keys($calendar);
        $first=$reference['first_date'];$last=$reference['last_date'];
        foreach($windows as $w){
            $lo=$w['feature_start'];$hi=$w['end'];
            $action=false;foreach($knownActions as $day)if($day>=$lo&&$day<=$hi){$action=true;break;}
            $b['known_action_windows']+=(int)$action;
            $matured=$w['y']!==null;
            $b['unresolved_outcome_windows']+=(int)!$matured;
            if($lo<$first||$hi>$last){$b['outside_observed_calendar_span']++;continue;}
            $missing=false;$unexpected=false;$nonpositive=false;
            foreach($days as $day){
                if($day<$lo)continue;if($day>$hi)break;
                if(!isset($byDate[$day]))$missing=true;
            }
            foreach($byDate as $day=>$p){
                if($day<$lo)continue;if($day>$hi)break;
                if(!isset($calendar[$day]))$unexpected=true;
                if($p['volume']<=0||$p['close']<=0)$nonpositive=true;
            }
            $b['missing_reported_session_windows']+=(int)$missing;
            $b['unexpected_price_date_windows']+=(int)$unexpected;
            $b['nonpositive_volume_windows']+=(int)$nonpositive;
            if(!$missing&&!$unexpected&&!$nonpositive){
                $b['date_matched_windows']++;
                if(!$action&&$matured)$b['calendar_and_known_action_screened_matured_windows']++;
            }
        }
        $b['status']='RETROSPECTIVE_SESSION_SCREEN_NOT_MODEL_ADMISSION';
        return $b;
    }
    public function inspect(int $owner,string $identity,string $from,string $to):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!in_array($identity,['2330@XTAI','2303@XTAI'],true)||
            !UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||
            $from<self::FROM||$to>self::TO||$from>$to)
            throw new \InvalidArgumentException('II_FINMIND_CALENDAR_REVIEW_SCOPE');
        $b=['contract'=>'II_TAIWAN_TRADING_CALENDAR_REVIEW_V1','identity'=>$identity,'from'=>$from,'to'=>$to,
            'scope'=>'RETROSPECTIVE_PROVIDER_DATES_AND_OPTIONAL_PINNED_FIXTURE_NOT_OFFICIAL_SESSION_CERTIFICATION',
            'calendar_source_sha256'=>null,'calendar_locally_observed_at'=>null,'calendar_observations'=>0,
            'calendar_first_date'=>null,'calendar_last_date'=>null,'price_source_hashes'=>[],
            'fixture_source_sha256'=>null,'fixture_range_covered'=>false,'comparison'=>null,
            'calendar_complete_verified'=>false,'historical_identity_verified'=>false,'price_basis_verified'=>false,
            'independent_corroboration_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,
            'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0,'writes'=>0];
        $report=static function(string $status,array $v):array{
            $r=['status'=>$status]+$v;return $r+['report_sha256'=>hash('sha256',json_encode($r,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
        };
        try{
            $a=app(ExtendedMarketHistory::class)->read($owner,self::SOURCE,self::ID);
            if(!$a)return $report('MISSING_LOCAL_CALENDAR',$b);
            if(!$a['temporal_observation_recorded'])return $report('HOLD_CALENDAR_LINEAGE',$b);
            $b['calendar_source_sha256']=$a['source_sha256'];$b['calendar_locally_observed_at']=$a['acquired_at'];
            $b['calendar_observations']=$a['observations'];$b['calendar_first_date']=$a['first_date'];$b['calendar_last_date']=$a['last_date'];
            $p=app(TaiwanLocalHistory::class)->currentFinMind($owner,substr($identity,0,4),$from,$to);
            $b['price_source_hashes']=array_values(array_unique(array_column($p['rows'],'source_sha256')));
            $f=app(HistoricalReferenceArchive::class)->calendar($owner,'XTAI',$from,$to);
            $b['fixture_source_sha256']=$f['source_sha256']??null;$b['fixture_range_covered']=$f['range_covered']??false;
            $b['comparison']=$c=self::compare($identity,$from,$to,$a['rows'],$p['rows'],$b['fixture_range_covered']?$f['sessions']:null);
        }catch(\RuntimeException|\JsonException){return $report('HOLD_SOURCE_INTEGRITY',$b);}
        $status=match(true){
            (bool)$c['positive_prices_during_announced_suspension']=>'HOLD_SUSPENSION_CONFLICT',
            (bool)$c['positive_price_dates_not_in_reported_calendar']=>'HOLD_PRICE_CALENDAR_DISAGREEMENT',
            !$c['calendar_observed_span_contains_requested_range']=>'PARTIAL_CALENDAR_OBSERVED_SPAN',
            (bool)$c['fixture_only_dates']||(bool)$c['provider_only_dates']=>'HOLD_FIXTURE_CALENDAR_DISAGREEMENT',
            !$p['rows']=>'CALENDAR_ONLY_MISSING_LOCAL_PRICES',
            (bool)$c['reported_market_dates_without_positive_price']=>'HOLD_UNEXPLAINED_PRICE_COVERAGE',
            default=>'OBSERVED_DATE_AGREEMENT_NOT_CALENDAR_CERTIFIED',
        };
        return $report($status,$b);
    }
}
