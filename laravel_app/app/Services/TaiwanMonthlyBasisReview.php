<?php
namespace App\Services;

/** Read-only same-month comparison of original verified monthly receipts.
 * Agreement is limited to the normalized observed rows; FinMind derives
 * from TWSE/TPEx, so agreement is NOT independent corroboration. No basis
 * promotion, price splice, historical identity, full calendar or label writes. */
final class TaiwanMonthlyBasisReview
{
    public function inspect(int $owner,string $identity,string $month):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||
            !preg_match('/^([0-9]{4})@XTAI$/D',$identity,$m)||
            !preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||
            $month<'2010-01'||$month>=now('UTC')->format('Y-m'))
            throw new \InvalidArgumentException('II_TWSE_BASIS_SCOPE');
        $from=$month.'-01';$to=(new \DateTimeImmutable($from))->format('Y-m-t');
        $base=['contract'=>'II_TAIWAN_MONTHLY_BASIS_REVIEW_V1','identity'=>$identity,'month'=>$month,
            'scope'=>'SAME_MONTH_NORMALIZED_RECEIPT_AGREEMENT_NOT_PRICE_BASIS_CERTIFICATION',
            'source_documents'=>[
                'https://finmind.github.io/en/DataQuality/TaiwanStockPrice/',
                'https://finmind.github.io/en/DataQuality/TaiwanStockPriceAdj/',
            ],
            'series'=>[],'comparison'=>null,'event_scenario'=>null,
            'price_basis_verified'=>false,'calendar_verified'=>false,'historical_identity_verified'=>false,
            'independent_corroboration_verified'=>false,'total_return_verified'=>false,
            'predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $reader=app(TaiwanLocalHistory::class);
        try{
            $left=$reader->currentMonthly($owner,$m[1],$from,$to);
            $right=$reader->currentFinMind($owner,$m[1],$from,$to);
        }catch(\RuntimeException|\JsonException){return ['status'=>'HOLD_SOURCE_INTEGRITY']+$base;}
        $series=[];
        foreach(['TWSE_MONTHLY'=>$left,'FINMIND'=>$right] as $source=>$read){
            $rows=$read['rows'];
            $series[]=['source'=>$source,'currency'=>'TWD','price_basis'=>'SOURCE_REPORTED_UNVERIFIED','rows'=>$rows];
            $base['series'][$source]=['observations'=>count($rows),'first_date'=>$rows[0]['date']??null,
                'last_date'=>$rows?$rows[array_key_last($rows)]['date']:null,
                'source_hashes'=>array_values(array_unique(array_column($rows,'source_sha256'))),
                'locally_observed_at'=>$read['locally_observed_at']];
        }
        if(!$left['rows']||!$right['rows'])return ['status'=>'MISSING_LOCAL_SOURCE']+$base;
        $pair=app(UnifiedHistoricalMarketData::class)->overlapReview($series)['pairs'][0];
        $base['comparison']=$pair;
        $status=match(true){
            !$pair['shared_dates']=>'NO_SHARED_OBSERVATIONS',
            $pair['left_only_dates']>0||$pair['right_only_dates']>0=>'HOLD_DATE_SET_DIFFERENCE',
            $pair['ohlc_difference_dates']>0=>'HOLD_REPORTED_OHLC_DIFFERENCE',
            $pair['field_difference_counts']['volume']>0=>'OBSERVED_OHLC_AGREE_VOLUME_DIFFERS',
            default=>'OBSERVED_OHLCV_AGREE_NOT_BASIS_CERTIFIED'
        };
        // Official issuer's factual ex-date and cash per common share,
        // reviewed 2026-12-08. Exact two observed dates only. No assumption
        // that this is the complete action history or verified cash receipt.
        if($identity==='2330@XTAI'&&$month==='2010-07'){
            $event=['ex_date'=>'2010-07-06','previous_observed_date_required'=>'2010-07-05',
                'cash_per_common_share'=>2.99973242,'currency'=>'TWD',
                'source_url'=>'https://investor.tsmc.com/english/dividends/2009','reviewed_on'=>'2026-12-08',
                'status'=>'HOLD_EVENT_PRICE_EVIDENCE','price_only_change_pct'=>null,
                'conditional_cash_inclusive_change_pct'=>null,'payment_verified'=>false,'total_return_verified'=>false];
            if(now('UTC')->toDateString()>=$event['reviewed_on']&&in_array($status,['OBSERVED_OHLC_AGREE_VOLUME_DIFFERS','OBSERVED_OHLCV_AGREE_NOT_BASIS_CERTIFIED'],true)){
                $a=array_column($left['rows'],null,'date');$b=array_column($right['rows'],null,'date');
                $d0=$event['previous_observed_date_required'];$d1=$event['ex_date'];
                if(isset($a[$d0],$a[$d1],$b[$d0],$b[$d1])&&min($a[$d0]['volume'],$a[$d1]['volume'],$b[$d0]['volume'],$b[$d1]['volume'])>0){
                    $before=$a[$d0]['close'];$after=$a[$d1]['close'];
                    $event=array_replace($event,['status'=>'CONDITIONAL_REPORTED_CASH_EVENT_ARITHMETIC',
                        'previous_close'=>$before,'ex_date_close'=>$after,
                        'price_only_change_pct'=>100*($after/$before-1),
                        'conditional_cash_inclusive_change_pct'=>100*(($after+$event['cash_per_common_share'])/$before-1),
                        'scope'=>'ASSUME_UNADJUSTED_CLOSES_AND_ONLY_REPORTED_CASH_EVENT_NO_COSTS_NOT_VERIFIED_TOTAL_RETURN']);
                }
            }
            $base['event_scenario']=$event;
        }
        $report=['status'=>$status]+$base;
        return $report+['report_sha256'=>hash('sha256',json_encode($report,JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION))];
    }
}
