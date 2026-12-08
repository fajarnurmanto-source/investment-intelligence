<?php
namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Owner-local diagnostic quarantine for bounded, complete HTTP200 bodies
 * rejected during normalization. Never a price archive or an admission.
 * Unrecognized response shapes retain only digest/size; no headers, request
 * credentials, HTML, payment/auth responses, or partially read streams.
 * No raw content in CLI/readiness output. No automatic promotion or retry. */
final class MonthlySourceRejectionEvidence
{
    public const TABLE='ii_monthly_source_rejections';
    private const MAX_BYTES=1048576;
    private const MAX_SCOPE=4;
    private const MAX_OWNER=128;
    private function spec(string $provider,string $code,string $month):array{
        if(!preg_match('/^[0-9]{4}$/D',$code)||!preg_match('/^(?:19|20)[0-9]{2}-(0[1-9]|1[0-2])$/D',$month))
            throw new \InvalidArgumentException('II_MONTH_REJECTION_SCOPE');
        return match($provider){
            'TWSE'=>[TwseMonthlyHistorySource::URL.'?date='.str_replace('-','',$month).'01&stockNo='.$code.'&response=json',TwseMonthlyHistorySource::RIGHTS],
            'FINMIND'=>[FinMindHistoryFallback::monthlyUrl($code,$month),FinMindHistoryFallback::RIGHTS],
            default=>throw new \InvalidArgumentException('II_MONTH_REJECTION_PROVIDER'),
        };
    }
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_MONTH_REJECTION_OWNER');
    }
    private function isPublicShape(string $provider,string $raw):bool{
        try{$j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);}
        catch(\JsonException){return false;}
        if(!is_array($j)||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>31)return false;
        if($provider==='TWSE')return ($j['stat']??null)==='OK'&&is_array($j['fields']??null)&&is_string($j['title']??null);
        return ($j['status']??null)===200;
    }
    public function record(int $owner,string $provider,string $code,string $month,string $raw,string $reason):array{
        $this->owner($owner);[$url,$rights]=$this->spec($provider,$code,$month);
        if($raw===''||strlen($raw)>self::MAX_BYTES||!preg_match('/^II_(?:TWSE_MONTH|FINMIND)_[A-Z_]{1,60}$/D',$reason)&&$reason!=='II_SOURCE_JSON_INVALID')
            throw new \InvalidArgumentException('II_MONTH_REJECTION_INPUT');
        if(!Schema::hasTable(self::TABLE))return ['status'=>'SCHEMA_REQUIRED'];
        $key=['user_id'=>$owner,'provider'=>$provider,'code'=>$code,'month'=>$month];
        $sha=hash('sha256',$raw);
        return Cache::lock('ii-month-rejections-'.$owner,30)->block(2,function()use($key,$owner,$sha,$raw,$reason,$url,$rights,$provider){
            $t=DB::table(self::TABLE);
            $old=(clone $t)->where($key+['source_sha256'=>$sha])->first();
            if($old)return ['status'=>'ALREADY_RECORDED','id'=>(int)$old->id];
            if((clone $t)->where($key)->count()>=self::MAX_SCOPE||(clone $t)->where('user_id',$owner)->count()>=self::MAX_OWNER)
                return ['status'=>'QUARANTINE_LIMIT'];
            $id=$t->insertGetId($key+['source_sha256'=>$sha,'bytes'=>strlen($raw),'reason'=>$reason,
                'source_url'=>$url,'rights_reference'=>$rights,'raw_base64'=>$this->isPublicShape($provider,$raw)?base64_encode($raw):null,
                'observed_at'=>now('UTC')->toDateTimeString()]);
            return ['status'=>'REJECTION_RECORDED','id'=>(int)$id];
        });
    }
    public function inspect(int $owner,string $provider,string $code,string $month):array{
        $this->owner($owner);[$url,$rights]=$this->spec($provider,$code,$month);
        $base=['provider'=>$provider,'code'=>$code,'month'=>$month,'receipts'=>[],'requests'=>0,'writes'=>0,
            'price_archive_promoted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        if(!Schema::hasTable(self::TABLE))return ['status'=>'SCHEMA_REQUIRED']+$base;
        foreach(DB::table(self::TABLE)->where(['user_id'=>$owner,'provider'=>$provider,'code'=>$code,'month'=>$month])->orderBy('id')->limit(self::MAX_SCOPE+1)->get() as $r){
            if(count($base['receipts'])>=self::MAX_SCOPE)throw new \RuntimeException('II_MONTH_REJECTION_LIMIT');
            $item=['id'=>(int)$r->id,'source_sha256'=>$r->source_sha256,'bytes'=>(int)$r->bytes,
                'reason'=>$r->reason,'observed_at'=>$r->observed_at,'raw_retained'=>$r->raw_base64!==null,
                'reparse_status'=>'DIGEST_ONLY','normalized_observations'=>null];
            if($r->source_url!==$url||$r->rights_reference!==$rights||!preg_match('/^[a-f0-9]{64}$/D',$r->source_sha256))
                $item['reparse_status']='HOLD_INTEGRITY';
            elseif($r->raw_base64!==null){
                $raw=strlen($r->raw_base64)<=1398104?base64_decode($r->raw_base64,true):false;
                if($raw===false||strlen($raw)!==(int)$r->bytes||!hash_equals($r->source_sha256,hash('sha256',$raw)))
                    $item['reparse_status']='HOLD_INTEGRITY';
                else{
                    try{
                        $rows=$provider==='TWSE'?app(TwseMonthlyHistorySource::class)->normalize($raw,$code,$month)['rows']:
                            app(FinMindHistoryFallback::class)->normalize($raw,$code,$month);
                        $item['reparse_status']='NORMALIZATION_NOW_SUCCEEDS_NOT_PROMOTED';$item['normalized_observations']=count($rows);
                    }catch(\Throwable $e){
                        $item['reparse_status']='STILL_REJECTED';
                        $item['current_reason']=preg_match('/^II_[A-Z_]{1,100}$/D',$e->getMessage())?$e->getMessage():'II_SOURCE_REPARSE_FAILED';
                    }
                }
            }
            $base['receipts'][]=$item;
        }
        return ['status'=>$base['receipts']?'LOCAL_REJECTION_DIAGNOSTICS':'NO_LOCAL_REJECTIONS']+$base;
    }
}
