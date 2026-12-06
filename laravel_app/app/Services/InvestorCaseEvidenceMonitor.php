<?php
namespace App\Services;

/** Compare one immutable case against current local evidence on demand.
 * Never acquire, mutate the saved case, infer news impact or admit a model. */
final class InvestorCaseEvidenceMonitor
{
    private static function sha(mixed $s):bool
    {
        return is_string($s)&&preg_match('/^[a-f0-9]{64}$/D',$s)===1;
    }

    private static function rowHash(array $row):string
    {
        return hash('sha256',json_encode($row,JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_PRESERVE_ZERO_FRACTION));
    }

    public function inspect(int $owner,string $id):?array
    {
        $case=app(InvestorResearchCases::class)->read($owner,$id);
        if(!$case)return null;
        $saved=$case['report'];$identity=$saved['candidate']['identity'];$e=$saved['evidence'];
        $today=\DateTimeImmutable::createFromInterface(now('UTC')->startOfDay());
        $cutoff=$today->format('Y-m-d');
        $from=$today->modify('-120 days')->format('Y-m-d');
        $to=$today->modify('-1 day')->format('Y-m-d');
        $items=[];
        try{
            $h=app(UnifiedHistoricalMarketData::class)->read($owner,$identity,$from,$to,$cutoff);
            $before=array_column($e['history']['series']??[],null,'source');
            $after=[];
            foreach($h['series'] as $s){
                $last=$s['rows'][array_key_last($s['rows'])];
                $after[$s['source']]=array_intersect_key($s,array_flip(['source','currency','price_basis','integrity','last_date']))+['close'=>$last['close'],'last_source_sha256'=>$last['source_sha256']];
            }
            foreach(array_unique(array_merge(array_keys($before),array_keys($after),array_keys($h['source_errors']))) as $source){
                $a=$before[$source]??null;$b=$after[$source]??null;
                $valid=fn($v)=>is_array($v)&&($v['integrity']??null)==='RAW_HASH_VERIFIED'&&self::sha($v['last_source_sha256']??null)&&is_numeric($v['close']??null)&&is_string($v['last_date']??null)&&UnifiedHistoricalMarketData::date($v['last_date']);
                $status=match(true){
                    isset($h['source_errors'][$source]),isset($h['source_errors']['TAIWAN_LOCAL'])&&in_array($source,['TWSE_DAILY','TWSE_MONTHLY','FINMIND'],true)=>'REVIEW_REQUIRED',
                    $b===null=>'NOT_VISIBLE_CURRENT_WINDOW',
                    !$valid($b),$a!==null&&!$valid($a)=>'REVIEW_REQUIRED',
                    $a===null=>'NEW_SOURCE_VISIBLE',
                    $a['currency']!==$b['currency']||$a['price_basis']!==$b['price_basis']=>'REVIEW_REQUIRED',
                    $b['last_date']<$a['last_date']=>'OLDER_HEAD_REVIEW',
                    $b['last_date']>$a['last_date']=>'NEWER_OBSERVED_CLOSE',
                    (float)$a['close']!==(float)$b['close']=>'SAME_DATE_VALUE_CHANGED',
                    $a['last_source_sha256']!==$b['last_source_sha256']=>'SAME_DATE_ARCHIVE_CHANGED',
                    default=>'NO_CHANGE_IN_TRACKED_HEAD',
                };
                $items[]=['kind'=>'price','label'=>$source,'status'=>$status,'saved'=>$a?array_intersect_key($a,array_flip(['last_date','close','currency','last_source_sha256'])):null,'current'=>$b?array_intersect_key($b,array_flip(['last_date','close','currency','last_source_sha256'])):null];
            }
            if(!$before&&!$after&&!$h['source_errors'])$items[]=['kind'=>'price','label'=>'Harga historis','status'=>'NOT_AVAILABLE','saved'=>null,'current'=>null];
        }catch(\Throwable){
            $items[]=['kind'=>'price','label'=>'Harga historis','status'=>'REVIEW_REQUIRED','saved'=>null,'current'=>null];
        }
        if(preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)){
            foreach(['Laba rugi'=>TwseIncomeEvidence::class,'Neraca'=>TwseBalanceEvidence::class,'Pendapatan bulanan'=>TwseMonthlyRevenueEvidence::class] as $label=>$service){
                try{
                    $a=$e['fundamentals'][$label]??[];$b=app($service)->inspect($owner,$identity);
                    $ar=$a['row']??null;$br=$b['row']??null;
                    $summary=fn($v)=>['status'=>$v['status']??'NOT_CAPTURED','source_sha256'=>$v['source_sha256']??null,'row_sha256'=>isset($v['row'])?self::rowHash($v['row']):null,'observed_at'=>$v['locally_observed_at']??null];
                    $status=match(true){
                        ($b['status']??null)==='REVIEW_REQUIRED'||str_starts_with($b['status']??'','HOLD_')=>'REVIEW_REQUIRED',
                        $ar!==null&&!self::sha($a['source_sha256']??null),$br!==null&&!self::sha($b['source_sha256']??null)=>'REVIEW_REQUIRED',
                        $br===null&&$ar!==null=>'NOT_VISIBLE_CURRENT_WINDOW',
                        $br===null=>'NOT_AVAILABLE',
                        $ar===null=>'NEW_SOURCE_VISIBLE',
                        self::rowHash($ar)!==self::rowHash($br)=>'ISSUER_ROW_CHANGED',
                        $a['source_sha256']!==$b['source_sha256']=>'SAME_ROW_ARCHIVE_CHANGED',
                        default=>'NO_CHANGE_IN_TRACKED_HEAD',
                    };
                    $items[]=['kind'=>'fundamental','label'=>$label,'status'=>$status,'saved'=>$summary($a),'current'=>$summary($b)];
                }catch(\Throwable){
                    $items[]=['kind'=>'fundamental','label'=>$label,'status'=>'REVIEW_REQUIRED','saved'=>null,'current'=>null];
                }
            }
            try{
                $a=$e['issuer_notices']??null;$b=app(TwseMaterialNotices::class)->inspect($owner,$identity);
                $old=array_column($a['events']??[],null,'notice_sha256');$new=[];
                foreach($b['events'] as $v){
                    if(!self::sha($v['notice_sha256']??null)||!self::sha($v['archive_sha256']??null)||($v['identity']??null)!==$identity)throw new \RuntimeException('II_CASE_MONITOR_NOTICE');
                    if(!isset($old[$v['notice_sha256']]))$new[]=array_intersect_key($v,array_flip(['title','speech_at_utc','observed_at','archive_sha256','notice_sha256']));
                }
                $items[]=['kind'=>'notice','label'=>'Pengumuman material TWSE','status'=>match(true){
                    $b['status']==='MISSING'=>'NOT_AVAILABLE',
                    $a===null=>'BASELINE_NOT_CAPTURED',
                    (bool)$new=>'NOTICE_NOT_IN_SAVED_SAMPLE',
                    default=>'NO_NEW_NOTICE_IN_BOUNDED_SAMPLE',
                },'saved'=>['visible_notices'=>count($old)],'current'=>['visible_notices'=>count($b['events']),'new_to_saved_sample'=>$new,'observations_examined'=>$b['observations_examined']]];
            }catch(\Throwable){
                $items[]=['kind'=>'notice','label'=>'Pengumuman material TWSE','status'=>'REVIEW_REQUIRED','saved'=>null,'current'=>null];
            }
        }
        $r=['contract'=>'II_CASE_EVIDENCE_MONITOR_V1','case_id'=>$id,'saved_sha256'=>$case['sha256'],'identity'=>$identity,'checked_at_utc'=>now('UTC')->format('Y-m-d H:i:s'),'price_cutoff'=>$cutoff,
            'price_from'=>$from,'price_to'=>$to,'items'=>$items,'scope'=>'BOUNDED_CURRENT_LOCAL_EVIDENCE_NOT_FULL_HISTORY','decision'=>'ABSTAIN','predictive_admitted'=>false,'model_training_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $r+['report_sha256'=>self::rowHash($r)];
    }
}
