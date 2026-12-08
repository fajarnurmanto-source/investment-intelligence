<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use GuzzleHttp\Psr7\Request;

final class TwseMonthlyHistorySource
{
    public const URL='https://www.twse.com.tw/rwd/zh/afterTrading/STOCK_DAY';
    public const RIGHTS='Owner-declared individual bulk backfill authorization 2026-11-30; no redistribution; zero cost only';

    public function normalize(string $raw,string $code,string $month): array
    {
        if (!preg_match('/^[0-9]{4}$/D',$code)||!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||$month<'2010-01'||$month>=now('Asia/Taipei')->format('Y-m')||strlen($raw)>1048576) throw new \InvalidArgumentException('II_TWSE_MONTH_SCOPE');
        $j=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        $fields=['日期','成交股數','成交金額','開盤價','最高價','最低價','收盤價','漲跌價差','成交筆數'];
        if (($j['stat']??null)!=='OK'||!is_array($j['fields']??null)||array_slice($j['fields'],0,9)!==$fields||!preg_match('/(?:^|\s)'.preg_quote($code,'/').'(?:\s|$)/u',(string)($j['title']??''))||!is_array($j['data']??null)||!array_is_list($j['data'])||count($j['data'])>31) throw new \RuntimeException('II_TWSE_MONTH_SCHEMA');
        $rows=[];$seen=[];$excluded=0;
        foreach($j['data'] as $r){
            if(!is_array($r)||!array_is_list($r)||count($r)<9||!is_string($r[0])) throw new \RuntimeException('II_TWSE_MONTH_ROW');
            // Legacy ROC two-digit years are space-padded to width three.
            // Accept exactly that documented dialect, not arbitrary markup,
            // whitespace, unpadded month/day or a different date format.
            $day=$r[0];
            if(preg_match('/^ [0-9]{2}\//D',$day))$day=substr($day,1);
            if(!preg_match('/^([0-9]{2,3})\/([0-9]{2})\/([0-9]{2})$/D',$day,$m)) throw new \RuntimeException('II_TWSE_MONTH_ROW');
            $date=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
            if(substr($date,0,7)!==$month||!checkdate((int)$m[2],(int)$m[3],(int)$m[1]+1911)||isset($seen[$date])) throw new \RuntimeException('II_TWSE_MONTH_DATE');
            $seen[$date]=true;$v=[];
            foreach([3,4,5,6,1] as $i){
                if(!is_string($r[$i])&&!is_numeric($r[$i])) break;
                $n=str_replace(',','',(string)$r[$i]);
                if(!preg_match('/^[0-9]+(?:\.[0-9]+)?$/D',$n)||!is_finite((float)$n)||(float)$n>1e15) break;
                $v[]=(float)$n;
            }
            if(count($v)!==5||min(array_slice($v,0,4))<=0||$v[1]<max($v[0],$v[2],$v[3])||$v[2]>min($v[0],$v[3])||floor($v[4])!==$v[4]){$excluded++;continue;}
            $rows[]=['date'=>$date,'open'=>$v[0],'high'=>$v[1],'low'=>$v[2],'close'=>$v[3],'volume'=>$v[4]];
        }
        if(!$rows) throw new \RuntimeException('II_TWSE_MONTH_NO_VALID_ROWS');
        return ['rows'=>$rows,'excluded'=>$excluded,'sha256'=>hash('sha256',$raw)];
    }

    public function run(int $owner,string $code,string $month): array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[0-9]{4}$/D',$code)||!preg_match('/^20[0-9]{2}-(0[1-9]|1[0-2])$/D',$month)||$month<'2010-01'||$month>=now('Asia/Taipei')->format('Y-m')) throw new \InvalidArgumentException('II_TWSE_MONTH_SCOPE');
        return Cache::lock('ii-twse-monthly-global',90)->block(2,function()use($owner,$code,$month){
            $key=['user_id'=>$owner,'code'=>$code,'month'=>$month];
            $table=DB::table('ii_twse_monthly_receipts');
            $old=(clone $table)->where($key)->first();
            if($old && $old->status==='STORED'){
                try {
                    if(!is_string($old->raw_base64)||strlen($old->raw_base64)>1398104||$old->rights_reference!==self::RIGHTS||$old->source_url!==self::URL.'?date='.str_replace('-','',$month).'01&stockNo='.$code.'&response=json')throw new \RuntimeException('II_TWSE_MONTH_INTEGRITY');
                    $raw=base64_decode($old->raw_base64,true);
                    if($raw===false||!hash_equals($old->source_sha256,hash('sha256',$raw)))throw new \RuntimeException('II_TWSE_MONTH_INTEGRITY');
                    $review=$this->normalize($raw,$code,$month);
                    if(count($review['rows'])!==(int)$old->observations)throw new \RuntimeException('II_TWSE_MONTH_COUNT');
                    $stored=DB::table('ii_twse_history')->where('user_id',$owner)->where('identity',$code.'@XTAI')->whereIn('date',array_column($review['rows'],'date'))->get()->keyBy('date');
                    foreach($review['rows'] as $row){
                        $v=$stored->get($row['date']);
                        if(!$v)throw new \RuntimeException('II_TWSE_MONTH_PARITY');
                        foreach(['open','high','low','close','volume'] as $f)if((float)$v->$f!==$row[$f])throw new \RuntimeException('II_TWSE_MONTH_PARITY');
                    }
                    return ['status'=>'ALREADY_STORED','requests'=>0,'observations'=>count($review['rows'])];
                }catch(\Throwable){
                    // Keep original and receipt intact for diagnosis, never overwrite on a mismatch.
                    return ['status'=>'REVIEW_REQUIRED','requests'=>0,'observations'=>0,'reason'=>'II_TWSE_MONTH_LOCAL_INTEGRITY'];
                }
            }
            if((clone $table)->where('status','BLOCKED_COST')->exists()) return ['status'=>'BLOCKED_COST','requests'=>0];
            // A provider access or quota denial applies across all monthly scopes.
            // Keep local verified archive reuse above this gate.
            $next=(clone $table)->where('next_attempt_at','>',now('UTC'))->where(function($q)use($key){$q->whereIn('status',['PENDING','STORED','WAIT_QUOTA','WAIT_ACCESS'])->orWhere(fn($s)=>$s->where($key));})->max('next_attempt_at');
            if($next!==null)return ['status'=>'WAIT','requests'=>0,'next_attempt_at'=>$next];
            $url=self::URL.'?date='.str_replace('-','',$month).'01&stockNo='.$code.'&response=json';
            app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));
            (clone $table)->updateOrInsert($key,['status'=>'PENDING','next_attempt_at'=>now('UTC')->addSeconds(30),'updated_at'=>now('UTC')]);
            try{
                $response=Http::connectTimeout(5)->timeout(20)->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]))->get($url);
                $stream=$response->toPsrResponse()->getBody();
                try{
                    if($response->status()===402) throw new \RuntimeException('II_PAYMENT_REQUIRED');
                    if($response->status()===429) throw new \RuntimeException('II_FREE_QUOTA_EXHAUSTED');
                    if(in_array($response->status(),[401,403],true))throw new \RuntimeException('II_TWSE_MONTH_ACCESS_DENIED');
                    if($response->status()!==200) throw new \RuntimeException('II_TWSE_MONTH_HTTP');
                    $raw='';
                    while(!$stream->eof()){
                        $chunk=$stream->read(65536);
                        if($chunk===''&&!$stream->eof()) throw new \RuntimeException('II_TWSE_MONTH_READ');
                        $raw.=$chunk;
                        if(strlen($raw)>1048576) throw new \RuntimeException('II_TWSE_MONTH_SIZE');
                    }
                } finally {$stream->close();}
                try{$r=$this->normalize($raw,$code,$month);}
                catch(\Throwable $parse){
                    // Capture only complete HTTP200 body after bounded read.
                    $reason=preg_match('/^II_TWSE_MONTH_[A-Z_]{1,60}$/D',$parse->getMessage())?$parse->getMessage():'II_SOURCE_JSON_INVALID';
                    try{app(MonthlySourceRejectionEvidence::class)->record($owner,'TWSE',$code,$month,$raw,$reason);}
                    catch(\Throwable){\Illuminate\Support\Facades\Log::warning('II_MONTH_REJECTION_RECORD_FAILED',['provider'=>'TWSE','code'=>$code,'month'=>$month]);}
                    throw $parse;
                }
                DB::transaction(function()use($key,$owner,$code,$r,$raw,$url){
                    $id=DB::table('ii_twse_monthly_receipts')->where($key)->value('id');
                    foreach($r['rows'] as $row){
                        $priceKey=['user_id'=>$owner,'identity'=>$code.'@XTAI','date'=>$row['date']];
                        $v=array_diff_key($row,['date'=>true]);
                        $existing=DB::table('ii_twse_history')->where($priceKey)->first();
                        if($existing){
                            foreach($v as $k=>$n) if((float)$existing->$k!==$n) throw new \RuntimeException('II_TWSE_HISTORY_CONFLICT');
                        }else{
                            DB::table('ii_twse_history')->insert($priceKey+$v+['currency'=>'TWD','source_sha256'=>$r['sha256'],'archive_id'=>$id,'price_basis'=>'SOURCE_REPORTED_UNVERIFIED','archive_kind'=>'MONTHLY']);
                        }
                    }
                    DB::table('ii_twse_monthly_receipts')->where($key)->update(['status'=>'STORED','raw_base64'=>base64_encode($raw),'source_sha256'=>$r['sha256'],'source_url'=>$url,'rights_reference'=>self::RIGHTS,'observations'=>count($r['rows']),'updated_at'=>now('UTC')]);
                });
                return ['status'=>'STORED','requests'=>1,'observations'=>count($r['rows']),'excluded'=>$r['excluded'],'trading_authorized'=>false];
            }catch(\Throwable $e){
                $status=match($e->getMessage()){'II_PAYMENT_REQUIRED'=>'BLOCKED_COST','II_FREE_QUOTA_EXHAUSTED'=>'WAIT_QUOTA','II_TWSE_MONTH_ACCESS_DENIED'=>'WAIT_ACCESS',default=>'RETRY'};
                DB::table('ii_twse_monthly_receipts')->where($key)->update(['status'=>$status,'next_attempt_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay(),'updated_at'=>now('UTC')]);
                return ['status'=>$status,'requests'=>1,'observations'=>0,'reason'=>$e instanceof \Illuminate\Http\Client\ConnectionException?'II_CONNECTION_FAILED':(preg_match('/^II_[A-Z_]+$/D',$e->getMessage())?$e->getMessage():'II_TWSE_UNKNOWN')];
            }
        });
    }
}
