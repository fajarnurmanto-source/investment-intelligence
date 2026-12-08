<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Local read facade: source alternatives remain distinct, never silently splice bases.
 * Reference symbols are not independently verified security identities. */
final class UnifiedHistoricalMarketData
{
    public static function date(string $date): bool
    {
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
        return $d!==false && $d->format('Y-m-d')===$date;
    }
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_HISTORY_OWNER');
    }
    public function read(int $owner,string $identity,string $from,string $to,?string $asOf=null,bool $includeActionReview=false,?array $holdingCosts=null): array
    {
        $this->owner($owner);
        if (!preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$identity)
            || !self::date($from)||!self::date($to)||$from>$to||$to>=now('UTC')->toDateString()) throw new \InvalidArgumentException('II_HISTORY_SCOPE');
        if($asOf!==null&&(!self::date($asOf)||$to>=$asOf))throw new \InvalidArgumentException('II_HISTORY_CUTOFF');
        [$code,$mic]=explode('@',$identity);
        $series=[];$issues=[];$sourceErrors=[];$excluded=[];
        // Failure isolation is local to each source. Authorization and scope
        // validation above are never caught or downgraded.
        $attempt=function(string $source,callable $read)use(&$sourceErrors){
            try{return $read();}
            catch(\Throwable $e){
                $reason=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_HISTORY_SOURCE_UNAVAILABLE';
                $sourceErrors[$source]=$reason;
                \Illuminate\Support\Facades\Log::warning('II_HISTORY_SOURCE_REVIEW',['source'=>$source,'reason'=>$reason,'exception_class'=>get_class($e)]);
                return null;
            }
        };
        $append=function(string $source,string $basis,string $currency,array $rows,?string $sha,string $integrity,?string $observedAt=null)use(&$series,$from,$to,$asOf){
            if($asOf!==null&&($observedAt===null||$observedAt>=$asOf.' 00:00:00'))throw new \RuntimeException('II_HISTORY_OBSERVATION_CUTOFF');
            $out=[];$last='';
            foreach($rows as $r){
                $date=$r['date']??'';
                if(!is_string($date)||!self::date($date)||$date<=$last)throw new \RuntimeException('II_HISTORY_ORDER');
                $last=$date;
                if($date<$from||$date>$to)continue;
                $bar=['date'=>$date];
                foreach(['open','high','low','close','volume'] as $field){
                    if(!is_numeric($r[$field]??null)||!is_finite((float)$r[$field]))throw new \RuntimeException('II_HISTORY_NUMBER');
                    $bar[$field]=(float)$r[$field];
                }
                // Preserve source rounding but do not repair invalid records.
                $tol=max($bar['open'],$bar['high'],$bar['low'],$bar['close'])*1e-12;
                if(min($bar['open'],$bar['high'],$bar['low'],$bar['close'])<=0||$bar['volume']<0||$bar['high']+$tol<max($bar['open'],$bar['close'],$bar['low'])||$bar['low']-$tol>min($bar['open'],$bar['close']))throw new \RuntimeException('II_HISTORY_OHLCV');
                $out[]=$bar+['source_sha256'=>$r['source_sha256']??$sha,'locally_observed_at'=>$r['locally_observed_at']??$observedAt];
            }
            if($out)$series[]=['source'=>$source,'price_basis'=>$basis,'currency'=>$currency,'integrity'=>$integrity,'locally_observed_at'=>$observedAt,'observations'=>count($out),'first_date'=>$out[0]['date'],'last_date'=>$out[array_key_last($out)]['date'],'rows'=>$out,'calendar_verified'=>false,'identity_verified'=>false,'pit_verified'=>false];
        };
        if(in_array($identity,array_column(PinnedGlobalHistorySource::manifest()['series'],'id'),true)){
            $attempt('PINNED_GLOBAL_ARCHIVE',function()use($owner,$identity,$append,$asOf){
                $p=app(GlobalStoredHistoryReader::class)->read($owner,$identity,true,$asOf);
                if($p)$append('PINNED_GLOBAL_ARCHIVE',$p['source_price_basis'],$p['currency'],$p['rows'],$p['source_sha256'],'RAW_HASH_VERIFIED',$p['locally_observed_at']);
            });
        }
        if($identity==='AAPL@XNAS'){
            $attempt('MARKET_HISTORY',function()use($owner,$append,$asOf){
                $p=app(MarketHistoryRawPilot::class)->read($owner,$asOf);
                if($p)$append('MARKET_HISTORY',$p['source_price_basis'],$p['currency'],$p['rows'],$p['source_sha256'],'RAW_HASH_VERIFIED',$p['locally_observed_at']);
            });
        }
        if($mic==='XTAI'&&preg_match('/^[0-9]{4}$/D',$code)){
            if($asOf!==null){
                $p=$attempt('TAIWAN_LOCAL',fn()=>app(TaiwanLocalHistory::class)->at($owner,$code,$from,$to,$asOf));
                if($p!==null){
                    foreach($p['provider_series'] as $provider=>$v)if($v['rows'])
                        $attempt($provider,fn()=>$append($provider,'SOURCE_REPORTED_UNVERIFIED','TWD',$v['rows'],null,'RAW_HASH_VERIFIED',$v['locally_observed_at']));
                    foreach($p['provider_errors'] as $provider=>$reason)$sourceErrors[$provider]=$reason;
                }
            }
            else{
            $p=$attempt('TAIWAN_LOCAL',fn()=>app(TaiwanLocalHistory::class)->read($owner,$code,true,true));
            if($p!==null){
            // The existing reader prioritizes official overlap and reports disagreements.
            foreach(['TWSE','FINMIND'] as $provider){
                $rows=$p['provider_series'][$provider];
                $attempt($provider,fn()=>$append($provider,'SOURCE_REPORTED_UNVERIFIED','TWD',$rows,null,'RAW_HASH_VERIFIED'));
            }
            if($p['conflicts'])$issues['taiwan_overlap_conflicts']=$p['conflicts'];
            foreach($p['provider_errors'] as $provider=>$reason)$sourceErrors[$provider]=$reason;
            }
            }
        }
        if($mic==='XTAI'&&preg_match('/^[0-9]{4}$/D',$code)){
            $attempt(FinMindDatedRecovery::SOURCE,function()use($owner,$code,$from,$to,$asOf,$append){
                $r=app(FinMindDatedRecovery::class)->series($owner,$code,$from,$to,$asOf);
                if($r['rows'])$append(FinMindDatedRecovery::SOURCE,'SOURCE_REPORTED_UNVERIFIED','TWD',$r['rows'],null,'RAW_HASH_VERIFIED',$r['locally_observed_at']);
            });
        }
        if($mic==='XIDX'){
            if(preg_match('/^[A-Z0-9]{4}$/D',$code)&&(isset(IdxHistoricalSnapshotSource::BLOBS[$code])||isset(app(IdxHistoricalCatalog::class)->entries()[$code]))){
                $attempt('IDX_FULL_ARCHIVE',function()use($owner,$code,$append,&$issues,$asOf){
                $full=app(ExtendedMarketHistory::class)->read($owner,'IDX',$code,$asOf);
                if($full){$append('IDX_FULL_ARCHIVE','SOURCE_REPORTED_UNVERIFIED','IDR',$full['rows'],$full['source_sha256'],'RAW_HASH_VERIFIED',$full['acquired_at']);$issues['idx_excluded_dates']=$full['excluded_dates'];$issues['idx_share_basis_changes']=$full['share_basis_changes'];}
                });
            }
            $attempt('IDX_PINNED_NORMALIZED',function()use($owner,$identity,$code,$append,$asOf){
                $latest=null;$ambiguous=false;
                foreach(app(SignalInsightService::class)->validVersions($owner,$code) as $d){
                    if(($d['provider_identity']??null)!==$identity||($d['lineage_source_status']??null)!=='REGISTERED'||($d['acquisition_mode']??null)!=='PINNED_HISTORICAL_SNAPSHOT')continue;
                    $observed=$d['locally_registered_at']??null;
                    if(!is_string($observed)||!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$observed))continue;
                    if($asOf!==null&&$observed>=$asOf.' 00:00:00')continue;
                    if($latest===null||$observed>$latest['locally_registered_at']){$latest=$d;$ambiguous=false;}
                    elseif($observed===$latest['locally_registered_at']&&$d['registered_document_sha256']!==$latest['registered_document_sha256'])$ambiguous=true;
                }
                if($ambiguous)throw new \RuntimeException('II_IDX_NORMALIZED_VERSION_CONFLICT');
                if($latest){
                    $m=MarketSourceMetadataService::fromDocument($latest);
                    $append('IDX_PINNED_NORMALIZED',$m['price_adjustment'],$m['currency'],$latest['rows'],$latest['source_sha256']??null,'NORMALIZED_DOCUMENT_LINEAGE_VERIFIED',$latest['locally_registered_at']);
                }
            });
            $attempt('IDX_REVIEWED_EXPORT',function()use($owner,$code,$from,$to,$append,$asOf){
            $observed=null;
            $rows=[];
            $query=DB::table('ii_idx_evidence_rows as r')->join('ii_idx_evidence_batches as b','b.id','=','r.batch_id')->where('b.user_id',$owner)->where('r.ticker',$code)->whereBetween('b.session_date',[$from,$to])->where('r.quality','STRUCTURAL_CANDIDATE')->select('r.payload','b.review_json','b.review_sha256','b.source_sha256','b.session_date','b.created_at')->orderBy('b.session_date');
            if($asOf!==null)$query->where('b.created_at','<',$asOf.' 00:00:00');
            foreach($query->cursor() as $r){
                $observed=max($observed??'',$r->created_at);
                $meta=json_decode($r->review_json,true,12,JSON_THROW_ON_ERROR);
                $v=json_decode($r->payload,true,12,JSON_THROW_ON_ERROR);
                if(!hash_equals($r->review_sha256,hash('sha256',$r->review_json))||($meta['document_sha256']??null)!==$r->source_sha256||($meta['session_date']??null)!==$r->session_date||($meta['source_url']??null)!==IdxOfficialExportIntake::SOURCE||($meta['rights_confirmed']??null)!==true||($meta['local_retention_confirmed']??null)!==true||($meta['direct_cost_idr']??null)!==0||array_keys($v)!==IdxDailyEvidenceWarehouse::HEADERS||$v['Stock Code']!==$code||$v['Last Trading Date']!==(new \DateTimeImmutable($r->session_date))->format('d M Y'))throw new \RuntimeException('II_HISTORY_IDX_EVIDENCE');
                $rows[]=['date'=>$r->session_date,'open'=>$v['Open Price'],'high'=>$v['High'],'low'=>$v['Low'],'close'=>$v['Close'],'volume'=>$v['Volume'],'source_sha256'=>$r->source_sha256,'locally_observed_at'=>$r->created_at];
            }
            if($rows)$append('IDX_REVIEWED_EXPORT','SOURCE_REPORTED_UNVERIFIED','IDR',$rows,null,'USER_ATTESTED_ORIGINAL_NOT_REHASHED',$observed);
            });
        }
        $calendar=$asOf!==null?null:$attempt('REFERENCE_CALENDAR',fn()=>app(HistoricalReferenceArchive::class)->calendar($owner,$mic,$from,$to));
        if($calendar!==null){
            $dates=array_column($calendar['sessions'],'date');
            foreach($series as &$s){
                $observed=array_column($s['rows'],'date');
                $s['reference_calendar_coverage_complete']=$calendar['range_covered'];
                $s['reference_missing_sessions']=$calendar['range_covered']?array_values(array_diff($dates,$observed)):null;
                $s['reference_non_session_rows']=$calendar['range_covered']?array_values(array_diff($observed,$dates)):null;
            }
            unset($s);
        }
        if($asOf!==null)$excluded['REFERENCE_CALENDAR']='REFERENCE_FIXTURE_CUTOFF_NOT_VERIFIED';
        $profiles=$attempt('ISSUER_COUNTRY',fn()=>app(IssuerCountryContext::class)->profiles($owner,$asOf??$to));
        $security=$attempt('SECURITY_IDENTITY',fn()=>app(HistoricalMarketReferenceEvidence::class)->securityContext($owner,$identity,$from,$to,$asOf));
        $gleif=$security===null?null:$attempt('GLEIF_ISIN_LEI',fn()=>app(GleifIsinIssuerSource::class)->forMapping($owner,$security,$asOf));
        $figi=$security===null?null:$attempt('OPENFIGI_PAIR',fn()=>app(OpenFigiPairSource::class)->forMapping($owner,$identity,$security,$asOf));
        $figiComposite=$security===null?null:$attempt('OPENFIGI_COMPOSITE_PAIR',fn()=>app(OpenFigiPairSource::class)->compositeForMapping($owner,$identity,$security,$asOf));
        $official=null;
        // SEC is only issuer discovery, never a stable security identifier.
        if(in_array($mic,['XNAS','XNYS','XASE'],true))
            $official=$attempt('SEC_ISSUER_CANDIDATES',fn()=>app(OfficialMarketReferenceArchive::class)->issuerCandidates($owner,$identity,$asOf));
        $country=IssuerCountryContext::context($profiles??[],$identity);
        $country['historical_security_link_verified']=false;
        $issuerProfile=$attempt('ISSUER_PROFILE',fn()=>app(IssuerReferenceProfiles::class)->inspect($owner,$identity,$asOf));
        $overlap=$this->overlapReview($series);
        $history=['identity'=>$identity,'overlap_review'=>$overlap,'country_context'=>$country,'issuer_profile_evidence'=>$issuerProfile,'official_issuer_candidates'=>$official,'from'=>$from,'to'=>$to,'as_of'=>$asOf,'information_mode'=>$asOf===null?'RETROSPECTIVE_RESEARCH':'LOCAL_OBSERVATION_CUTOFF_ONLY','excluded_sources'=>$excluded,'security_context'=>$security,'isin_issuer_evidence'=>$gleif,'figi_pair_evidence'=>$figi,'figi_composite_evidence'=>$figiComposite,'series'=>$series,'issues'=>$issues,'status'=>$series?'RESEARCH_ONLY':($sourceErrors?'SOURCE_REVIEW_REQUIRED':'NO_LOCAL_SERIES'),'source_errors'=>$sourceErrors,'partial'=>!empty($sourceErrors)||!empty($excluded),'reference_calendar_available'=>$calendar!==null,'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
        if($includeActionReview)$history['action_review']=$attempt('ACTION_REVIEW',fn()=>$this->reviewActions($owner,$history,$holdingCosts));
        return $history;
    }
    /** Diagnostic only. Compare reported values on shared dates, without
     * implying that matching currency/basis labels prove economic comparability.
     * No canonical price, splicing, correction or independent corroboration. */
    public function overlapReview(array $series):array
    {
        $pairs=[];$reviewSources=[];
        for($i=0;$i<count($series);$i++)for($j=$i+1;$j<count($series);$j++){
            $a=$series[$i];$b=$series[$j];
            $left=array_column($a['rows'],null,'date');$right=array_column($b['rows'],null,'date');
            $dates=array_keys(array_intersect_key($left,$right));sort($dates,SORT_STRING);
            $pair=['sources'=>[$a['source'],$b['source']],'currencies'=>[$a['currency'],$b['currency']],'price_bases'=>[$a['price_basis'],$b['price_basis']],'shared_dates'=>count($dates),'left_only_dates'=>count($left)-count($dates),'right_only_dates'=>count($right)-count($dates),'reported_difference_dates'=>null,'ohlc_difference_dates'=>null,'field_difference_counts'=>null,'examples'=>[],'status'=>'NO_OVERLAP'];
            if($dates){
                if($a['currency']!==$b['currency'])$pair['status']='CURRENCY_NOT_COMPARABLE';
                elseif($a['price_basis']!==$b['price_basis'])$pair['status']='BASIS_NOT_COMPARABLE';
                else{
                    $n=0;$priceDifferences=0;$fieldCounts=array_fill_keys(['open','high','low','close','volume'],0);
                    foreach($dates as $date){
                        $x=$left[$date];$y=$right[$date];$fields=[];
                        foreach(['open','high','low','close','volume'] as $field){
                            $u=(float)$x[$field];$w=(float)$y[$field];
                            // Floating representation tolerance only, never a
                            // market tick size or economic equivalence claim.
                            if(abs($u-$w)>max(abs($u),abs($w),1.0)*1e-12){$fields[]=$field;$fieldCounts[$field]++;}
                        }
                        if(!$fields)continue;
                        $n++;if(array_diff($fields,['volume']))$priceDifferences++;
                        if(count($pair['examples'])<5)$pair['examples'][]=['date'=>$date,'fields'=>$fields,'source_sha256'=>[$x['source_sha256']??null,$y['source_sha256']??null]];
                    }
                    $pair['reported_difference_dates']=$n;$pair['ohlc_difference_dates']=$priceDifferences;$pair['field_difference_counts']=$fieldCounts;
                    $pair['status']=$n?'REPORTED_VALUE_DIFFERENCE':'REPORTED_VALUES_AGREE';
                    if($n){$reviewSources[]=$a['source'];$reviewSources[]=$b['source'];}
                }
            }
            $pairs[]=$pair;
        }
        return ['status'=>$reviewSources?'REVIEW_REQUIRED':($pairs?'DESCRIPTIVE_ONLY':'INSUFFICIENT_SERIES'),'pairs'=>$pairs,'review_sources'=>array_values(array_unique($reviewSources)),'identity_verified'=>false,'economic_comparability_verified'=>false,'canonical_price_selected'=>false,'independent_corroboration_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** A source candidate remains separate until its identity interval is attested.
     * Do not present index-member-only observations as continuous trading history. */
    public function candidate(int $owner,string $candidate,string $from,string $to,?string $asOf=null):array
    {
        $this->owner($owner);
        if(!self::date($from)||!self::date($to)||$from>$to||$to>=now('UTC')->toDateString())throw new \InvalidArgumentException('II_HISTORY_RANGE');
        if($asOf!==null&&(!self::date($asOf)||$to>=$asOf))throw new \InvalidArgumentException('II_HISTORY_CUTOFF');
        $spec=BulkMarketArchive::spec($candidate);
        $r=app(BulkMarketArchive::class)->read($owner,$candidate,$asOf);
        if(!$r)return ['status'=>'NO_LOCAL_SERIES','candidate'=>$candidate,'requests'=>0,'predictive_admitted'=>false];
        $r['rows']=array_values(array_filter($r['rows'],fn($row)=>$row['date']>=$from&&$row['date']<=$to));
        $r['observations']=count($r['rows']);
        $r['first_date']=$r['rows'][0]['date']??null;$r['last_date']=$r['rows']?end($r['rows'])['date']:null;
        $r['identity_evidence']=$spec['is_index']?null:app(HistoricalMarketReferenceEvidence::class)->covering($owner,'identity',$candidate,$from,$to,$asOf);
        $mapped=$r['identity_evidence']['rows'][0]['identity']??null;
        $r['security_context']=$mapped===null?null:app(HistoricalMarketReferenceEvidence::class)->securityContext($owner,$mapped,$from,$to,$asOf);
        if($r['security_context']!==null&&$r['security_context']['issuer_id']!==null&&$r['security_context']['issuer_id']!==($r['identity_evidence']['rows'][0]['issuer_id']??null)){
            $r['security_context']['status']='HOLD_CANDIDATE_ISSUER_CONFLICT';
            $r['security_context']['security_id']=null;$r['security_context']['issuer_id']=null;
        }
        $r['as_of']=$asOf;$r['information_mode']=$asOf===null?'RETROSPECTIVE_RESEARCH':'LOCAL_OBSERVATION_CUTOFF_ONLY';
        $r['status']='RESEARCH_ONLY';return $r;
    }
    /** Archived constituent files remain separate from the ordinary price series.
     * Even a matching ticker or an attested link alone cannot qualify a security. */
    public function linkedBulk(int $owner,string $identity,string $from,string $to,?string $asOf=null):array
    {
        $this->owner($owner);
        if(!self::date($from)||!self::date($to)||$from>$to||$to>=now('UTC')->toDateString()||($asOf!==null&&(!self::date($asOf)||$to>=$asOf)))throw new \InvalidArgumentException('II_HISTORY_RANGE');
        $ref=app(HistoricalMarketReferenceEvidence::class);
        $links=$ref->bulkLinks($owner,$identity,$from,$to,$asOf);
        $security=$ref->securityContext($owner,$identity,$from,$to,$asOf);
        $out=[];
        foreach($links['candidates'] as $link){
            $item=['candidate'=>$link['candidate'],'status'=>'HOLD_IDENTITY_OR_LIFECYCLE','mapping_status'=>$link['status'],'mapping_sources'=>array_column($link['sources'],'sha256'),'observations'=>0,'source_sha256'=>null,'first_date'=>null,'last_date'=>null,'price_basis'=>null,'currency'=>null,'locally_observed_at'=>null];
            if($link['mapping_matches']&&$security['security_id']!==null&&$security['issuer_id']===$link['issuer_id']&&$security['lifecycle_evidence']['status']==='OWNER_ATTESTED_REFERENCE'&&$security['lifecycle_evidence']['rows']===[]){
                try{
                    $a=app(BulkMarketArchive::class)->read($owner,$link['candidate'],$asOf);
                    if(!$a)$item['status']='NO_LOCAL_SERIES';
                    else{
                        $rows=array_values(array_filter($a['rows'],fn($p)=>$p['date']>=$from&&$p['date']<=$to));
                        $item=array_replace($item,['status'=>$rows?'OWNER_ATTESTED_LINK_RESEARCH_ONLY':'NO_LOCAL_OBSERVATIONS','observations'=>count($rows),'source_sha256'=>$a['source_sha256'],'first_date'=>$rows[0]['date']??null,'last_date'=>$rows?end($rows)['date']:null,'price_basis'=>$a['price_basis'],'currency'=>$a['currency'],'locally_observed_at'=>$a['locally_observed_at']]);
                    }
                }catch(\Throwable){$item['status']='REVIEW_REQUIRED';}
            }
            $out[]=$item;
        }
        return ['identity'=>$identity,'from'=>$from,'to'=>$to,'as_of'=>$asOf,'status'=>$links['status'],'candidates'=>$out,'mapping_records_examined'=>$links['examined'],'security_mapping_status'=>$security['status'],'security_mapping_sources'=>array_column($security['mapping_evidence']['sources'],'sha256'),'lifecycle_sources'=>array_column($security['lifecycle_evidence']['sources'],'sha256'),'historical_identity_verified'=>false,'continuous_listing_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** Apply the existing cash-aware math ONLY to an original, unadjusted source
     * with complete owner-attested identity, lifecycle, session and action inputs.
     * This is descriptive research, not certified total return or training data. */
    public function actionReview(int $owner,string $identity,string $from,string $to,?string $asOf=null,?array $holdingCosts=null):array
    {
        $holdingCosts=$holdingCosts===null?null:HistoricalCorporateActionMath::costs($holdingCosts);
        $history=$this->read($owner,$identity,$from,$to,$asOf,true,$holdingCosts);
        return $history['action_review']??['identity'=>$identity,'as_of'=>$asOf,'status'=>'REVIEW_REQUIRED','series'=>[],'historical_identity_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** Private by construction: only this reader can provide price rows,
     * integrity, currency, basis and overlap claims to the calculator. */
    private function reviewActions(int $owner,array $history,?array $holdingCosts=null):array
    {
        $this->owner($owner);
        $identity=$history['identity'];$asOf=$history['as_of'];
        $out=[];$ref=app(HistoricalMarketReferenceEvidence::class);
        foreach($history['series'] as $series){
            $rows=$series['rows'];$item=['source'=>$series['source'],'currency'=>$series['currency'],'status'=>'HOLD_PRICE_BASIS','from'=>$series['first_date'],'to'=>$series['last_date'],'observations'=>count($rows),'calculated_transitions'=>0,'owner_attested_compounded_return'=>null,'price_sources'=>array_values(array_unique(array_column($rows,'source_sha256'))),'action_sources'=>[],'calendar_sources'=>[],'security_sources'=>[],'lifecycle_sources'=>[],'isin_issuer_evidence'=>null,'figi_pair_evidence'=>null];
            if($holdingCosts!==null)$item['net_holding']=null;
            if(count($rows)<2){$item['status']='INSUFFICIENT';$out[]=$item;continue;}
            if($series['integrity']!=='RAW_HASH_VERIFIED'||$series['price_basis']!=='unadjusted_close'){$out[]=$item;continue;}
            if($history['source_errors']){$item['status']='HOLD_SOURCE_REVIEW';$out[]=$item;continue;}
            if(in_array($series['source'],$history['overlap_review']['review_sources']??[],true)){$item['status']='HOLD_REPORTED_PRICE_DISAGREEMENT';$out[]=$item;continue;}
            try{
                $security=$ref->securityContext($owner,$identity,$item['from'],$item['to'],$asOf);
                $item['security_sources']=array_column($security['mapping_evidence']['sources'],'sha256');
                $item['lifecycle_sources']=array_column($security['lifecycle_evidence']['sources'],'sha256');
                if($security['security_id']===null||$security['lifecycle_evidence']['status']!=='OWNER_ATTESTED_REFERENCE'||$security['lifecycle_evidence']['rows']!==[]){
                    $item['status']='HOLD_IDENTITY_OR_LIFECYCLE';$out[]=$item;continue;
                }
                // The exact series interval can have a narrower attestation
                // than the overall request. Recheck its specific ISIN.
                $gleif=app(GleifIsinIssuerSource::class)->forMapping($owner,$security,$asOf);
                $item['isin_issuer_evidence']=$gleif===null?null:array_intersect_key($gleif,array_flip(['isin','status','source_sha256','observed_at','change_review']));
                if(GleifIsinIssuerSource::requiresReview($gleif)){
                    $item['status']='HOLD_ISSUER_RELATION_REVIEW';$out[]=$item;continue;
                }
                $figi=app(OpenFigiPairSource::class)->forMapping($owner,$identity,$security,$asOf);
                $item['figi_pair_evidence']=$figi===null?null:array_intersect_key($figi,array_flip(['subject','query_scope','status','source_sha256','observed_at','change_review']));
                if(OpenFigiPairSource::requiresReview($figi)){
                    $item['status']='HOLD_FIGI_PAIR_REVIEW';$out[]=$item;continue;
                }
                // Cash currency is explicitly required for any non-zero cash
                // distribution; the legacy low-level calculator lacks this gate.
                $actions=$ref->covering($owner,'actions',$identity,$item['from'],$item['to'],$asOf);
                $item['action_sources']=array_column($actions['sources'],'sha256');
                $cashMismatch=false;
                foreach($actions['rows']??[] as $action){
                    if(($action['cash_per_old']??0)>0&&($action['currency']??null)!==$series['currency']){$cashMismatch=true;break;}
                }
                if($cashMismatch){$item['status']='HOLD_CASH_CURRENCY';$out[]=$item;continue;}
                $calc=$ref->returns($owner,$identity,$rows,$asOf);
                $item['action_sources']=array_column($calc['action_sources']??$actions['sources'],'sha256');
                $item['calendar_sources']=array_column($calc['calendar_sources']??[],'sha256');
                $item['status']=$calc['status'];
                if($calc['status']==='OWNER_ATTESTED_RESEARCH_ONLY'){
                    $gross=1.0;$complete=true;
                    foreach($calc['rows'] as $transition){
                        if($transition['total_return']===null){$complete=false;continue;}
                        $item['calculated_transitions']++;
                        $gross*=1+$transition['total_return'];
                        if(!is_finite($gross)||$gross<=0)$complete=false;
                    }
                    if($complete&&$item['calculated_transitions']===count($rows)-1){
                        $item['owner_attested_compounded_return']=$gross-1;
                        if($holdingCosts!==null)$item['net_holding']=HistoricalCorporateActionMath::netHolding(
                            $rows,$actions['rows'],$series['price_basis'],$series['currency'],true,$holdingCosts);
                    }else $item['status']='HOLD_UNSUPPORTED_OR_INCOMPLETE_TRANSITION';
                }
            }catch(\Throwable){$item['status']='REVIEW_REQUIRED';}
            $out[]=$item;
        }
        return ['identity'=>$identity,'as_of'=>$asOf,'status'=>$history['source_errors']?'SOURCE_REVIEW_REQUIRED':($out?'RESEARCH_ONLY':'NO_LOCAL_SERIES'),'source_errors'=>$history['source_errors'],'series'=>$out,'historical_identity_verified'=>false,'total_return_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** Cross-asset levels are never represented as equity OHLCV or vintages. */
    public function crossAsset(int $owner,string $id,string $from,string $to,?string $asOf=null,string $source='FRED'):array
    {
        $this->owner($owner);
        if(!self::date($from)||!self::date($to)||$from>$to||$to>=now('UTC')->toDateString()||($asOf!==null&&(!self::date($asOf)||$to>=$asOf)))throw new \InvalidArgumentException('II_CROSS_ASSET_RANGE');
        if(!in_array($source,['FRED',EcbReferenceRates::SOURCE,BlsCpiSeriesSource::SOURCE],true))throw new \InvalidArgumentException('II_CROSS_ASSET_SOURCE');
        $r=app(ExtendedMarketHistory::class)->read($owner,$source,$id,$asOf);
        if(!$r)return ['status'=>'NO_LOCAL_SERIES','source'=>$source,'identity'=>$id,'as_of'=>$asOf,'rows'=>[],'requests'=>0,'predictive_admitted'=>false,'trading_authorized'=>false];
        $r['rows']=array_values(array_filter($r['rows'],fn($row)=>$row['date']>=$from&&$row['date']<=$to));
        $r['excluded_dates']=array_values(array_filter($r['excluded_dates'],fn($day)=>$day>=$from&&$day<=$to));
        if(isset($r['missing_observations']))$r['missing_observations']=array_values(array_filter($r['missing_observations'],fn($row)=>$row['date']>=$from&&$row['date']<=$to));
        $r['archive_source_rows']=$r['source_rows'];unset($r['source_rows']);
        $r['observations']=count($r['rows']);$r['first_date']=$r['rows'][0]['date']??null;$r['last_date']=$r['rows']?end($r['rows'])['date']:null;
        $r['status']=$r['rows']?'RESEARCH_ONLY':'NO_LOCAL_OBSERVATIONS';
        $r['as_of']=$asOf;$r['information_mode']=$asOf===null?'RETROSPECTIVE_RESEARCH':'LOCAL_OBSERVATION_CUTOFF_ONLY';$r['historical_vintage_verified']=false;return $r;
    }
    /** Source-specific local cross-asset context. No joining by currency name,
     * conversion, exposure attribution, model features or synthetic prices. */
    public function crossAssetOverview(int $owner,string $asOf,?array $countryContext=null):array
    {
        $this->owner($owner);
        if(!self::date($asOf)||$asOf>now('UTC')->toDateString())throw new \InvalidArgumentException('II_CROSS_ASSET_RANGE');
        $cutoff=new \DateTimeImmutable($asOf,new \DateTimeZone('UTC'));
        $from=$cutoff->modify('-120 days')->format('Y-m-d');$to=$cutoff->modify('-1 day')->format('Y-m-d');
        $catalog=[];
        foreach(ExtendedMarketHistory::FRED+ExtendedMarketHistory::MACRO as $id=>$meta){
            [$kind,$units,$country,$name]=$meta;
            $catalog[]=['source'=>'FRED','identity'=>$id,'kind'=>$kind,'units'=>$units,'country'=>$country,'name'=>$name,'global_context'=>in_array($id,['DGS10','DCOILWTICO'],true),'usage_scope'=>'RESTRICTED_RESEARCH_DISPLAY_ONLY','attribution'=>'FRED, Federal Reserve Bank of St. Louis'];
        }
        foreach(BlsCpiSeriesSource::SERIES as $id=>$basis){
            $catalog[]=['source'=>BlsCpiSeriesSource::SOURCE,'identity'=>$id,'kind'=>'inflation_index','units'=>'index 1982-1984=100','country'=>'US','name'=>'US CPI-U all items · '.$basis,'global_context'=>false,'usage_scope'=>'CURRENT_REFERENCE_ONLY_NO_MODEL_ADMISSION','attribution'=>BlsCpiSeriesSource::RIGHTS];
        }
        foreach(EcbReferenceRates::CURRENCIES as $id){
            $catalog[]=['source'=>EcbReferenceRates::SOURCE,'identity'=>$id,'kind'=>'fx','units'=>$id.' per EUR','country'=>EcbReferenceRates::COUNTRIES[$id],'name'=>$id.' / EUR reference rate','global_context'=>false,'usage_scope'=>'INFORMATION_ONLY_NO_MODEL_ADMISSION','attribution'=>'Source: ECB statistics.'];
        }
        $roles=['headquarters_country'=>'HEADQUARTERS_CONTEXT_ONLY','domicile_country'=>'DOMICILE_CONTEXT_ONLY','listing_country'=>'LISTING_CONTEXT_ONLY'];
        $out=[];
        foreach($catalog as $spec){
            $scopes=[];
            if($spec['global_context'])$scopes[]='INTERNATIONAL_CONTEXT_ONLY';
            foreach($roles as $field=>$scope)if(($countryContext[$field]??null)===$spec['country'])$scopes[]=$scope;
            if($countryContext!==null&&!$scopes)continue;
            $item=$spec+['scopes'=>$scopes,'status'=>'NO_LOCAL_SERIES','observations'=>0,'latest_date'=>null,'value'=>null,'observation_status'=>null,'source_sha256'=>null,'locally_observed_at'=>null,'source_url'=>ExtendedMarketHistory::spec($spec['source'],$spec['identity'])['url']];
            try{
                $data=$this->crossAsset($owner,$spec['identity'],$from,$to,$asOf,$spec['source']);
                $item['status']=$data['status'];
                $item['source_sha256']=$data['source_sha256']??null;
                $item['locally_observed_at']=$data['acquired_at']??null;
                $item['observations']=$data['observations']??0;
                if(isset($data['missing_observations']))$item['missing_observations']=$data['missing_observations'];
                if($data['rows']){
                    $last=$data['rows'][array_key_last($data['rows'])];
                    $item['latest_date']=$last['date'];$item['value']=$last['value'];
                    $item['observation_status']=$last['observation_status']??null;
                    // Preserve the publisher's exact value; age is not a
                    // certification of session freshness or publication vintage.
                    $item['status']='LOCAL_REFERENCE_ONLY';
                    if(!empty($item['missing_observations'])&&end($item['missing_observations'])['date']>$last['date'])$item['status']='LATEST_PERIOD_MISSING';
                }
            }catch(\Throwable $ex){
                $item['status']='REVIEW_REQUIRED';
                $item['reason']=preg_match('/^II_[A-Z0-9_]{1,100}$/D',$ex->getMessage())?$ex->getMessage():'II_CROSS_ASSET_REVIEW_REQUIRED';
            }
            $out[]=$item;
        }
        return ['as_of'=>$asOf,'from'=>$from,'to'=>$to,'series'=>$out,'scope'=>$countryContext===null?'ALL_SUPPORTED_LOCAL_SERIES':'COUNTRY_CONTEXT_ONLY','operational_exposure_verified'=>false,'publication_vintage_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
    /** Source-reported release time is distinct from the local observation
     * cutoff. Exact dated official release only, no nearest/current fallback. */
    public function releaseVintage(int $owner,string $releaseDate,string $asOf):array{
        $this->owner($owner);BlsCpiReleaseSource::url($releaseDate);
        if(!self::date($asOf))throw new \InvalidArgumentException('II_BLS_RELEASE_CUTOFF');
        $r=app(ExtendedMarketHistory::class)->read($owner,'BLS_CPI_RELEASE',$releaseDate);
        $base=['release_date'=>$releaseDate,'as_of'=>$asOf,'information_mode'=>'SOURCE_REPORTED_RELEASE_ARCHIVE','requests'=>0,'publication_vintage_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        if(!$r)return $base+['status'=>'NO_LOCAL_RELEASE','rows'=>[]];
        $versions=DB::table('ii_market_history_evidence')->where(['user_id'=>$owner,'source'=>'BLS_CPI_RELEASE','identity'=>$releaseDate])->count();
        if($versions!==1)return $base+['status'=>'HOLD_ARCHIVE_VERSION_CONFLICT','rows'=>[]];
        if($r['rows'][0]['published_at']>=$asOf.' 00:00:00')return $base+['status'=>'NOT_YET_RELEASED','rows'=>[]];
        return $base+['status'=>'RESEARCH_ONLY','rows'=>$r['rows'],'source_url'=>$r['source_url'],'source_sha256'=>$r['source_sha256'],'locally_observed_at'=>$r['acquired_at'],'rights_reference'=>$r['rights_reference'],'release_time_source'=>$r['release_time_source']];
    }
    public function inventory(int $owner): array
    {
        $this->owner($owner);
        $catalog=app(GlobalCatalogWarehouse::class)->summary($owner);
        $counts=[];
        // Counts refer to distinct stores, not deduplicated global price coverage.
        foreach(['ii_global_history_prices','ii_twse_history','ii_finmind_history_receipts','ii_mh_raw_archives','ii_idx_evidence_batches','ii_economic_event_versions'] as $table){
            $counts[$table]=DB::table($table)->where('user_id',$owner)->count();
        }
        $counts['ii_idx_evidence_rows']=DB::table('ii_idx_evidence_rows')->whereIn('batch_id',DB::table('ii_idx_evidence_batches')->where('user_id',$owner)->select('id'))->count();
        return ['catalog'=>$catalog,'store_row_counts'=>$counts,'pinned_verified_inventory'=>app(GlobalStoredHistoryReader::class)->inventory($owner),'references'=>app(HistoricalReferenceArchive::class)->inventory($owner),'bulk'=>app(BulkMarketArchive::class)->status($owner),'extended'=>app(ExtendedMarketHistory::class)->inventory($owner),'requests'=>0,'predictive_admitted'=>false];
    }
}
