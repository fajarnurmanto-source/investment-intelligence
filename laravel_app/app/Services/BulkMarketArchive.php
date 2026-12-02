<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Full immutable source-file inventory. Candidate keys are index-folder/symbol,
 * never silently equated with canonical security IDs. No remote Python runtime. */
final class BulkMarketArchive
{
    public const COMMIT='bdb5c01084b314a94edfad155547d9373d0d8191';
    public const PREFIX='https://raw.githubusercontent.com/AndyLongest/HistoricalIndexPrices/'.self::COMMIT.'/data/';
    public const GROUPS=['csi1000','csi300','csi500','dow30','eurostoxx50','hsi','nasdaq100','nikkei225','sp500'];
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_BULK_OWNER');
    }
    public static function group(string $group):array{
        if(!in_array($group,self::GROUPS,true))throw new \InvalidArgumentException('II_BULK_GROUP');
        return json_decode(file_get_contents(resource_path('data/bulk-global/'.$group.'.json')),true,16,JSON_THROW_ON_ERROR);
    }
    public static function spec(string $candidate):array{
        if(!preg_match('#^([a-z0-9]+)/(@INDEX|[A-Za-z0-9_.-]{1,64})$#D',$candidate,$m))throw new \InvalidArgumentException('II_BULK_CANDIDATE');
        $v=self::group($m[1])[$m[2]]??null;
        if(!$v||!preg_match('/^[a-f0-9]{40}$/D',$v[0])||!is_int($v[1])||$v[1]<1||$v[1]>2097152)throw new \InvalidArgumentException('II_BULK_SPEC');
        $path=$m[1].($m[2]==='@INDEX'?'/index_prices_daily.csv':'/constituents/'.rawurlencode($m[2]).'/prices_daily.csv');
        return ['candidate'=>$candidate,'group'=>$m[1],'folder_symbol'=>$m[2],'blob'=>$v[0],'bytes'=>$v[1],'url'=>self::PREFIX.$path,'is_index'=>$m[2]==='@INDEX'];
    }
    public static function allowedUrl(string $url):bool{
        if(!str_starts_with($url,self::PREFIX))return false;
        $path=substr($url,strlen(self::PREFIX));
        if(!preg_match('#^([a-z0-9]+)/(?:constituents/([A-Za-z0-9_.-]{1,64})/prices_daily|index_prices_daily)\.csv$#D',$path,$m))return false;
        try{return self::spec($m[1].'/'.(($m[2]??'')!==''?$m[2]:'@INDEX'))['url']===$url;}catch(\Throwable){return false;}
    }
    public function configure(int $owner,bool $enabled,string $rights=''):void{
        $this->owner($owner);$rights=trim($rights);
        // Source has no repository LICENSE at pinned commit. Require an actual
        // scope-specific permission/terms reference, not an assumed open licence.
        if($enabled&&(strlen($rights)<20||strlen($rights)>500))throw new \InvalidArgumentException('II_BULK_RIGHTS_REFERENCE_REQUIRED');
        Cache::lock('ii-bulk-market-'.$owner,180)->block(2,function()use($owner,$enabled,$rights){
            $this->owner($owner);
            $key=['user_id'=>$owner];$old=DB::table('ii_bulk_market_settings')->where($key)->first();
            $data=['enabled'=>$enabled,'source_commit'=>self::COMMIT,'rights_reference'=>$enabled?$rights:($old->rights_reference??'')];
            if(!$old)$data+=['provider_status'=>'READY','next_at'=>null];
            DB::table('ii_bulk_market_settings')->updateOrInsert($key,$data);
        });
    }
    public function seed(int $owner,string $group):array{
        $this->owner($owner);$groups=$group==='all'?self::GROUPS:[$group];$inserted=0;
        foreach($groups as $g){
            $symbols=array_keys(self::group($g));sort($symbols,SORT_STRING);
            foreach(array_chunk($symbols,100) as $chunk){
                $inserted+=DB::table('ii_bulk_market_jobs')->insertOrIgnore(array_map(fn($s)=>['user_id'=>$owner,'source_commit'=>self::COMMIT,'candidate'=>$g.'/'.$s,'status'=>'QUEUED','attempts'=>0],$chunk));
            }
        }
        return ['inserted'=>$inserted,'requests'=>0,'status'=>'SEEDED_NOT_ACTIVATED'];
    }
    public static function normalize(string $candidate,string $raw):array{
        $spec=self::spec($candidate);
        if(strlen($raw)!==$spec['bytes']||!hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw)))throw new \RuntimeException('II_BULK_BLOB');
        $fp=fopen('php://temp','w+b');if(!$fp)throw new \RuntimeException('II_BULK_STREAM');
        try{
            fwrite($fp,$raw);rewind($fp);
            $header=$spec['is_index']?'date,index_code,open,high,low,close,volume,amount,currency,price_basis,source':'date,symbol,open,high,low,close,volume,amount,vwap,currency,price_basis,adjustment_factor,normalized_adj_close,source,has_ohlcv,quality_flag';
            $fields=explode(',',$header);
            if(fgetcsv($fp,0,',','"','')!==$fields)throw new \RuntimeException('II_BULK_HEADER');
            $rows=[];$last='';$currency=null;$basis=null;$symbol=null;$precision=0;$sources=[];
            while(($line=fgetcsv($fp,0,',','"',''))!==false){
                if(count($line)!==count($fields)||count($rows)>=10000)throw new \RuntimeException('II_BULK_ROW');
                $a=array_combine($fields,$line);$date=$a['date'];
                if(!UnifiedHistoricalMarketData::date($date)||$date<='2014-10-30'||$date>'2025-08-22'||$date<=$last)throw new \RuntimeException('II_BULK_DATE');
                $last=$date;
                $s=$a[$spec['is_index']?'index_code':'symbol'];$symbol??=$s;$currency??=$a['currency'];$basis??=$a['price_basis'];
                if($s!==$symbol||!preg_match('/^[A-Za-z0-9.^_\-]{1,64}$/D',$s)||$a['currency']!==$currency||!preg_match('/^[A-Z]{3}$/D',$currency)||$a['price_basis']!==$basis||!preg_match('/^[A-Za-z0-9_\-]{1,100}$/D',$basis)||trim($a['source'])===''||strlen($a['source'])>2048)throw new \RuntimeException('II_BULK_METADATA');
                if(!$spec['is_index']&&(strtolower($a['has_ohlcv'])!=='true'||$a['quality_flag']!==''))throw new \RuntimeException('II_BULK_QUALITY');
                $bar=['date'=>$date];
                foreach(['open','high','low','close','volume'] as $f){
                    if($f==='volume'&&$a[$f]===''&&$spec['is_index']){$bar[$f]=null;continue;}
                    if(!is_numeric($a[$f])||!is_finite((float)$a[$f])||abs((float)$a[$f])>1e15)throw new \RuntimeException('II_BULK_NUMBER');
                    $bar[$f]=(float)$a[$f];
                }
                $gap=max(0,max($bar['open'],$bar['low'],$bar['close'])-$bar['high'],$bar['low']-min($bar['open'],$bar['close']));
                if(min($bar['open'],$bar['high'],$bar['low'],$bar['close'])<=0||($bar['volume']!==null&&$bar['volume']<0)||$gap>max($bar['open'],$bar['high'],$bar['low'],$bar['close'])*1e-12)throw new \RuntimeException('II_BULK_OHLCV');
                $precision+=(int)($gap>0);$sources[$a['source']]=true;$rows[]=$bar;
            }
            if(!$rows)throw new \RuntimeException('II_BULK_EMPTY');
            return ['candidate'=>$candidate,'source_symbol'=>$symbol,'currency'=>$currency,'price_basis'=>$basis,'sources'=>array_keys($sources),'rows'=>$rows,'observations'=>count($rows),'first_date'=>$rows[0]['date'],'last_date'=>$last,'precision_rows'=>$precision,'source_sha256'=>hash('sha256',$raw),'identity_verified'=>false,'calendar_verified'=>false,'continuous_listing_history'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
        }finally{fclose($fp);}
    }
    private function archive(int $owner,array $spec):?array{
        $a=DB::table('ii_bulk_market_archives')->where(['user_id'=>$owner,'source_commit'=>self::COMMIT,'blob'=>$spec['blob']])->first();
        if(!$a)return null;
        if(trim($a->rights_reference)==='')throw new \RuntimeException('II_BULK_ARCHIVE');
        $raw=MarketHistoryCompression::decode($a->raw_base64,$spec['bytes'],$a->encoding);
        if($raw===false||strlen($raw)!==$spec['bytes']||!hash_equals($a->sha256,hash('sha256',$raw))||!hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw)))throw new \RuntimeException('II_BULK_ARCHIVE');
        return ['raw'=>$raw,'rights_reference'=>$a->rights_reference];
    }
    public function read(int $owner,string $candidate):?array{
        $this->owner($owner);$spec=self::spec($candidate);
        $a=$this->archive($owner,$spec);if(!$a)return null;
        return self::normalize($candidate,$a['raw'])+['requests'=>0,'rights_reference'=>$a['rights_reference'],'source_commit'=>self::COMMIT,'source_blob'=>$spec['blob']];
    }
    public function tick(int $owner):array{
        $this->owner($owner);
        return Cache::lock('ii-bulk-market-'.$owner,180)->block(2,function()use($owner){
            $this->owner($owner);$policy=DB::table('ii_bulk_market_settings')->where('user_id',$owner)->first();
            if(!$policy||!$policy->enabled||$policy->source_commit!==self::COMMIT||trim($policy->rights_reference)==='')return ['status'=>'DISABLED','requests'=>0];
            if($policy->provider_status==='BLOCKED_COST')return ['status'=>'BLOCKED_COST','requests'=>0];
            if($policy->next_at!==null&&$policy->next_at>now('UTC')->format('Y-m-d H:i:s'))return ['status'=>'COOLDOWN','requests'=>0];
            $j=DB::table('ii_bulk_market_jobs')->where(['user_id'=>$owner,'source_commit'=>self::COMMIT])->whereIn('status',['QUEUED','RETRY','PENDING'])->where(fn($q)=>$q->whereNull('next_at')->orWhere('next_at','<=',now('UTC')))->orderBy('id')->first();
            if(!$j)return ['status'=>'IDLE','requests'=>0];
            $job=DB::table('ii_bulk_market_jobs')->where('id',$j->id);$spec=self::spec($j->candidate);
            if($local=$this->archive($owner,$spec)){
                try{self::normalize($j->candidate,$local['raw']);$state='STORED';}catch(\Throwable){$state='REVIEW_REQUIRED';}
                $job->update(['status'=>$state,'next_at'=>null]);return ['candidate'=>$j->candidate,'status'=>$state,'requests'=>0];
            }
            $job->update(['status'=>'PENDING','attempts'=>$j->attempts+1,'next_at'=>now('UTC')->addHours(6)]);
            $policyQuery=DB::table('ii_bulk_market_settings')->where('user_id',$owner);
            $policyQuery->update(['next_at'=>now('UTC')->addMinutes(5)]);
            $state='RETRY';
            try{
                $response=Http::withRequestMiddleware(function($request){app(ZeroCostAcquisitionPolicy::class)->assertAllowed($request);return $request;})
                    ->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]))->connectTimeout(10)->timeout(45)->get($spec['url']);
                $body=$response->toPsrResponse()->getBody();
                try{
                    if($response->status()===402)throw new \RuntimeException('BLOCKED_COST');
                    if($response->status()===429)throw new \RuntimeException('WAIT_QUOTA');
                    if(in_array($response->status(),[401,403],true))throw new \RuntimeException('ACCESS_DENIED');
                    if($response->status()!==200)throw new \RuntimeException('II_BULK_HTTP');
                    $raw='';
                    while(!$body->eof()){
                        $part=$body->read(min(65536,$spec['bytes']+1-strlen($raw)));
                        if($part===''&&!$body->eof())throw new \RuntimeException('II_BULK_READ');
                        $raw.=$part;if(strlen($raw)>$spec['bytes'])throw new \RuntimeException('II_BULK_SIZE');
                    }
                }finally{$body->close();}
                if(strlen($raw)!==$spec['bytes']||!hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw)))throw new \RuntimeException('II_BULK_BLOB');
                // Retain exact verified original even if schema/price semantics need review.
                try{self::normalize($j->candidate,$raw);$state='STORED';}catch(\Throwable){$state='REVIEW_REQUIRED';}
                DB::transaction(function()use($owner,$spec,$raw,$policy,$job,$state){
                    DB::table('ii_bulk_market_archives')->insert(['user_id'=>$owner,'source_commit'=>self::COMMIT,'blob'=>$spec['blob'],'sha256'=>hash('sha256',$raw),'raw_base64'=>MarketHistoryCompression::encode($raw),'encoding'=>'gzip_base64','rights_reference'=>$policy->rights_reference,'acquired_at'=>now('UTC')]);
                    $job->update(['status'=>$state,'next_at'=>null]);
                });
            }catch(\Throwable $e){
                $state=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                if($state==='BLOCKED_COST')$policyQuery->update(['provider_status'=>$state,'next_at'=>null]);
                elseif(in_array($state,['WAIT_QUOTA','ACCESS_DENIED'],true))$policyQuery->update(['provider_status'=>$state,'next_at'=>now('UTC')->addDay()]);
                $job->update(['status'=>$j->attempts>=6?'REVIEW_REQUIRED':'RETRY','next_at'=>now('UTC')->addDay()]);
            }
            return ['candidate'=>$j->candidate,'status'=>$state,'requests'=>1,'predictive_admitted'=>false,'trading_authorized'=>false];
        });
    }
    public function candidates(int $owner,string $group,int $page=1):array{
        $this->owner($owner);
        if($page<1||$page>1000)throw new \InvalidArgumentException('II_BULK_PAGE');
        $manifest=self::group($group);ksort($manifest);
        $symbols=array_slice(array_keys($manifest),($page-1)*100,100);
        $jobs=DB::table('ii_bulk_market_jobs')->where('user_id',$owner)->where('source_commit',self::COMMIT)->whereIn('candidate',array_map(fn($s)=>$group.'/'.$s,$symbols))->pluck('status','candidate')->all();
        $out=[];foreach($symbols as $s){
            $id=$group.'/'.$s;$out[]=self::spec($id)+['status'=>$jobs[$id]??'NOT_QUEUED'];
        }
        return ['rows'=>$out,'total'=>count($manifest),'page'=>$page,'pages'=>max(1,(int)ceil(count($manifest)/100)),'requests'=>0,'predictive_admitted'=>false];
    }
    public function status(int $owner):array{
        $this->owner($owner);$coverage=[];
        foreach(self::GROUPS as $g)$coverage[$g]=count(self::group($g));
        return ['source_commit'=>self::COMMIT,'candidate_files'=>$coverage,'jobs'=>DB::table('ii_bulk_market_jobs')->where('user_id',$owner)->where('source_commit',self::COMMIT)->selectRaw('status,count(*) as count')->groupBy('status')->pluck('count','status')->all(),'unique_archives'=>DB::table('ii_bulk_market_archives')->where('user_id',$owner)->where('source_commit',self::COMMIT)->count(),'predictive_admitted'=>false];
    }
}
