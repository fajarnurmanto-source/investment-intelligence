<?php
namespace App\Services;

/** Retrospective cash-dividend scenario on one local price series at a time.
 * Reuse TaiwanLocalHistory (original receipt verification and cutoff).
 * Not a backtest of information available before the trade. */
final class DividendCaptureStudy
{
    public const HORIZONS=[1,3,5];
    public const MAX_EVENTS=4;

    public function inspect(int $owner,string $identity,array $dividends,?string $cutoff,?array $costs=null):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||
            !preg_match('/^([0-9]{4})@XTAI$/D',$identity,$m)||
            ($cutoff!==null&&(!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_DIVIDEND_STUDY_SCOPE');
        // Current research may use today's actual acquisitions of historical
        // prices. An explicit historical cutoff remains exclusive midnight UTC.
        $evaluated=now('UTC')->format('Y-m-d H:i:s');
        $current=$cutoff===null;
        $priceCutoff=$cutoff??now('UTC')->addDay()->toDateString();
        $eventCutoff=$cutoff??now('UTC')->toDateString();
        $observed=$dividends['acquired_at']??null;
        if(!is_string($observed)||($current?$observed>$evaluated:$observed>=$cutoff.' 00:00:00'))throw new \InvalidArgumentException('II_DIVIDEND_STUDY_OBSERVATION');
        if($costs!==null){
            foreach(['buy_bps','sell_bps','dividend_tax_pct'] as $k){
                $v=$costs[$k]??null;
                if(!is_numeric($v)||!is_finite((float)$v)||$v<0||$v>($k==='dividend_tax_pct'?100:1000))throw new \InvalidArgumentException('II_DIVIDEND_STUDY_COSTS');
                $costs[$k]=(float)$v;
            }
            $costs=array_intersect_key($costs,array_flip(['buy_bps','sell_bps','dividend_tax_pct']));
        }
        $base=['status'=>'NO_HISTORICAL_EX_DATES','identity'=>$identity,'price_cutoff'=>$eventCutoff,'archive_read_mode'=>$current?'CURRENT_LOCAL_RESEARCH':'EXCLUSIVE_UTC_CUTOFF','evaluated_at_utc'=>$evaluated,'dividend_source_sha256'=>$dividends['source_sha256']??null,
            'dividend_observed_at'=>$dividends['acquired_at']??null,'cost_assumptions'=>$costs,'events'=>[],'summary'=>[],
            'scope'=>'RETROSPECTIVE_CONDITIONAL_CASH_SCENARIO','historical_identity_verified'=>false,'calendar_verified'=>false,
            'adjustment_basis_verified'=>false,'payment_verified'=>false,'point_in_time_backtest'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $groups=[];
        foreach($dividends['rows']??[] as $row){
            $date=$row['cash_ex_date_reported']??null;
            if(is_string($date)&&UnifiedHistoricalMarketData::date($date)&&$date<$eventCutoff)$groups[$date][]=$row;
        }
        krsort($groups);
        foreach(array_slice($groups,0,self::MAX_EVENTS,true) as $date=>$rows){
            $event=['ex_date'=>$date,'reported_records'=>count($rows),'cash_per_share'=>count($rows)===1?$rows[0]['cash_per_share_reported']:null,
                'payment_date_reported'=>count($rows)===1?$rows[0]['payment_date_reported']:null,'price_source'=>null,'entry'=>null,'outcomes'=>[],
                'first_price_recovery_date'=>null,'first_gross_break_even_date'=>null,'first_net_break_even_date'=>null,'source_hashes'=>[],'status'=>'NO_LOCAL_PRICE_WINDOW','cash_status'=>'REPORTED_CASH_ONLY'];
            $cash=$event['cash_per_share'];
            if(count($rows)!==1)$event['cash_status']='MULTIPLE_REPORTED_RECORDS';
            elseif($cash===null||$cash<=0||$rows[0]['date_order_review'])$event['cash_status']='MISSING_OR_UNCERTAIN_CASH';
            elseif($rows[0]['stock_earnings_reported']===null||$rows[0]['stock_reserves_reported']===null||
                $rows[0]['stock_earnings_reported']>0||$rows[0]['stock_reserves_reported']>0||$rows[0]['stock_ex_date_reported']!==null)$event['cash_status']='NONCASH_OR_UNKNOWN_COMPONENT';
            $day=new \DateTimeImmutable($date);
            $from=$day->modify('-7 days')->format('Y-m-d');
            $to=min($day->modify('+14 days')->format('Y-m-d'),(new \DateTimeImmutable($eventCutoff))->modify('-1 day')->format('Y-m-d'));
            try{$local=app(TaiwanLocalHistory::class)->at($owner,$m[1],$from,$to,$priceCutoff);}
            catch(\Throwable){$base['events'][]=array_replace($event,['status'=>'PRICE_REVIEW_REQUIRED']);continue;}
            $candidates=[];
            foreach(['TWSE_MONTHLY','TWSE_DAILY','FINMIND'] as $source){
                $series=array_values(array_filter($local['provider_series'][$source]['rows']??[],fn($p)=>is_string($p['locally_observed_at']??null)&&($current?$p['locally_observed_at']<=$evaluated:$p['locally_observed_at']<$cutoff.' 00:00:00')));
                $pre=array_values(array_filter($series,fn($v)=>$v['date']<$date));
                $post=array_values(array_filter($series,fn($v)=>$v['date']>=$date));
                if(!$pre||!$post||$post[0]['date']!==$date)continue;
                // Keep the ex-date and its subsequent observed closes together.
                // Stop at a long gap; do not pretend observations equal sessions.
                $entry=end($pre);$after=[];$previous=$entry['date'];
                foreach(array_slice($post,0,max(self::HORIZONS)) as $p){
                    if((new \DateTimeImmutable($previous))->diff(new \DateTimeImmutable($p['date']))->days>7)break;
                    $after[]=$p;$previous=$p['date'];
                }
                if(!$after)continue;
                $candidates[]=['source'=>$source,'entry'=>$entry,'after'=>$after];
            }
            if(!$candidates){
                if(!empty($local['provider_errors']))$event['status']='PRICE_REVIEW_REQUIRED';
                $base['events'][]=$event;continue;
            }
            // Choose longest available window; ties retain official preference.
            // Selection is by coverage only, never by the magnitude of return.
            $best=$candidates[0];foreach($candidates as $candidate)if(count($candidate['after'])>count($best['after']))$best=$candidate;
            $entry=$best['entry'];$after=$best['after'];$last=end($after);
            $event['price_source']=$best['source'];$event['entry']=['date'=>$entry['date'],'close'=>(float)$entry['close']];
            $event['source_hashes']=array_values(array_unique(array_column(array_merge([$entry],$after),'source_sha256')));
            $event['status']=count($after)>=max(self::HORIZONS)?'OBSERVED_WINDOW':'PARTIAL_OBSERVED_WINDOW';
            if($event['cash_status']==='REPORTED_CASH_ONLY'){
                // Avoid adding one dividend to a window containing another
                // source-reported cash or stock distribution.
                foreach($dividends['rows'] as $other){
                    foreach(['cash_ex_date_reported','stock_ex_date_reported'] as $field){
                        $d=$other[$field]??null;
                        if(is_string($d)&&$d>$entry['date']&&$d<=$last['date']&&($field!=='cash_ex_date_reported'||$d!==$date))$event['cash_status']='OTHER_REPORTED_ACTION_IN_WINDOW';
                    }
                }
            }
            $eligible=$event['cash_status']==='REPORTED_CASH_ONLY';
            $entryPrice=(float)$entry['close'];
            foreach($after as $i=>$p){
                $exit=(float)$p['close'];$priceChange=100*($exit/$entryPrice-1);
                $gross=$eligible?100*($exit+$cash-$entryPrice)/$entryPrice:null;
                $net=null;
                if($eligible&&$costs!==null){
                    $outlay=$entryPrice*(1+$costs['buy_bps']/10000);
                    $proceeds=$exit*(1-$costs['sell_bps']/10000)+$cash*(1-$costs['dividend_tax_pct']/100);
                    $net=100*($proceeds-$outlay)/$outlay;
                }
                if($exit>=$entryPrice&&$event['first_price_recovery_date']===null)$event['first_price_recovery_date']=$p['date'];
                if($gross!==null&&$gross>=0&&$event['first_gross_break_even_date']===null)$event['first_gross_break_even_date']=$p['date'];
                if($net!==null&&$net>=0&&$event['first_net_break_even_date']===null)$event['first_net_break_even_date']=$p['date'];
                if(in_array($i+1,self::HORIZONS,true))$event['outcomes'][]=['observation'=>$i+1,'date'=>$p['date'],'close'=>$exit,
                    'price_change_pct'=>$priceChange,'conditional_gross_return_pct'=>$gross,'conditional_net_return_pct'=>$net];
            }
            $base['events'][]=$event;
        }
        if($base['events'])$base['status']='RETROSPECTIVE_EVENTS';
        // Independent horizon summaries. Matched price/cash/net observations
        // only; no annualization, extrapolation or ranking from small samples.
        foreach(self::HORIZONS as $n){
            $sample=[];
            foreach($base['events'] as $e)foreach($e['outcomes'] as $o)if($o['observation']===$n)$sample[]=$o;
            $group=['observation'=>$n,'events_examined'=>count($base['events']),'price_observations'=>count($sample)];
            foreach(['price_change_pct','conditional_gross_return_pct','conditional_net_return_pct'] as $metric){
                $values=array_values(array_filter(array_column($sample,$metric),fn($x)=>$x!==null));
                sort($values,SORT_NUMERIC);$count=count($values);
                $group[$metric]=['count'=>$count,'mean'=>$count?array_sum($values)/$count:null,
                    'median'=>$count?($values[intdiv($count-1,2)]+$values[intdiv($count,2)])/2:null,
                    'positive'=>count(array_filter($values,fn($x)=>$x>0)),'worst'=>$count?$values[0]:null];
            }
            $matched=array_values(array_filter($sample,fn($o)=>$o['conditional_net_return_pct']!==null));
            $group['matched_price_mean_pct']=$matched?array_sum(array_column($matched,'price_change_pct'))/count($matched):null;
            $base['summary'][]=$group;
        }
        return $base;
    }
}
