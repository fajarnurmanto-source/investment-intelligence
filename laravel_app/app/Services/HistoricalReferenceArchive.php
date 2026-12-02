<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/** Adopt pinned upstream schedule fixtures and membership snapshots as REFERENCE ONLY.
 * Source data are retained locally, not vendored or executed. */
final class HistoricalReferenceArchive
{
    public const CALENDAR_COMMIT='eb6e13dbd430ab3dfc9770d19a419defa99b626f';
    public const SP_COMMIT='a2430f2af0c79ddf0748e91de11bdeb1616ab5a7';
    public const CALENDARS=[
        'XIDX'=>['c102ab09daa3dadc4794731b2005ac6655ef5e9a',603234],
        'XTAI'=>['0f28ef8334487e161b75d4e6f9fda9229c3fea6e',2033104],
        'XNYS'=>['bcebc113f9281a9f36949a185c9080cd6edb7ac5',541094],
        'XHKG'=>['e5e8bdb7317a64db9e9fd0127342f36ea7a36e97',921779],
        'XTKS'=>['909d20ea3520feeeb70166a0d8af4f41695ff475',694399],
        'XSHG'=>['db954c7c069cc4b4df1325b160092fbb1bb3a122',924979],
        'XETR'=>['5c21a2af529615fca67670ab8efe531f84f52084',552404],
    ];
    public static function sources():array {
        $r=[];
        foreach(self::CALENDARS as $mic=>[$blob,$bytes]){
            $r[$mic]=['commit'=>self::CALENDAR_COMMIT,'blob'=>$blob,'bytes'=>$bytes,'url'=>'https://raw.githubusercontent.com/gerrymanoim/exchange_calendars/'.self::CALENDAR_COMMIT.'/tests/resources/'.strtolower($mic).'.csv','rights'=>'Apache-2.0 upstream project; test fixture, not exchange certification; local research only'];
        }
        $r['SP500']=['commit'=>self::SP_COMMIT,'blob'=>'656b033be9418db272f1903f4f8e79a2a8664e6a','bytes'=>5530907,'url'=>'https://raw.githubusercontent.com/fja05680/sp500/'.self::SP_COMMIT.'/'.rawurlencode('S&P 500 Historical Components & Changes (Updated).csv'),'rights'=>'MIT repository; original and Wikipedia-derived membership; owner-confirmed local research scope, no redistribution'];
        return $r;
    }
    private function owner(int $owner):void {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_REFERENCE_OWNER');
    }
    private static function stamp(string $s):bool {
        if(!preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}Z$/D',$s))return false;
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d\\TH:i:s\\Z',$s,new \DateTimeZone('UTC'));
        return $d!==false&&$d->format('Y-m-d\\TH:i:s\\Z')===$s;
    }
    /** Stream each row; retain only queried window or latest snapshot. */
    public static function scan(string $reference,string $raw,?string $from=null,?string $to=null):array {
        $spec=self::sources()[$reference]??null;
        if(!$spec||strlen($raw)!==$spec['bytes']||!hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw)))throw new \RuntimeException('II_REFERENCE_BLOB');
        $fp=fopen('php://temp','w+b');if(!$fp)throw new \RuntimeException('II_REFERENCE_STREAM');
        try{
            fwrite($fp,$raw);rewind($fp);
            $sp=$reference==='SP500';
            if(fgetcsv($fp,0,',','"','')!==($sp?['date','tickers']:['','open','close','break_start','break_end']))throw new \RuntimeException('II_REFERENCE_HEADER');
            $first=null;$last='';$count=0;$sessions=[];$snapshot=null;
            while(($r=fgetcsv($fp,0,',','"',''))!==false){
                if(count($r)!==($sp?2:5)||++$count>100000)throw new \RuntimeException('II_REFERENCE_ROW');
                $date=$sp?$r[0]:substr($r[0],0,10);
                if(!UnifiedHistoricalMarketData::date($date)||$date<=$last)throw new \RuntimeException('II_REFERENCE_DATE');
                $first??=$date;$last=$date;
                if($sp){
                    $tickers=explode(',',$r[1]);
                    if(count($tickers)<1||count($tickers)>1000||count(array_unique($tickers))!==count($tickers))throw new \RuntimeException('II_REFERENCE_MEMBERS');
                    foreach($tickers as $ticker)if(!preg_match('/^[A-Z0-9.\-]{1,16}$/D',$ticker))throw new \RuntimeException('II_REFERENCE_TICKER');
                    if($to!==null&&$date<=$to)$snapshot=['effective_snapshot'=>$date,'symbols'=>$tickers];
                }else{
                    if(!self::stamp($r[0])||substr($r[0],11)!=='00:00:00Z'||!self::stamp($r[1])||!self::stamp($r[2])||$r[1]>=$r[2]||(($r[3]==='')!==($r[4]==='')))throw new \RuntimeException('II_REFERENCE_SESSION');
                    if($r[3]!==''&&(!self::stamp($r[3])||!self::stamp($r[4])||!($r[1]<$r[3]&&$r[3]<$r[4]&&$r[4]<$r[2])))throw new \RuntimeException('II_REFERENCE_BREAK');
                    if($from!==null&&$to!==null&&$date>=$from&&$date<=$to)$sessions[]=['date'=>$date,'open_utc'=>$r[1],'close_utc'=>$r[2],'break_start_utc'=>$r[3]?:null,'break_end_utc'=>$r[4]?:null];
                }
            }
            if(!$count)throw new \RuntimeException('II_REFERENCE_EMPTY');
            return ['observations'=>$count,'first_date'=>$first,'last_date'=>$last,'sessions'=>$sessions,'snapshot'=>$snapshot,'source_sha256'=>hash('sha256',$raw)];
        }finally{fclose($fp);}
    }
    private function local(int $owner,string $reference):?array {
        $spec=self::sources()[$reference]??null;
        if(!$spec)throw new \InvalidArgumentException('II_REFERENCE_UNKNOWN');
        $a=DB::table('ii_historical_reference_archives')->where(['user_id'=>$owner,'reference'=>$reference,'source_commit'=>$spec['commit']])->first();
        if(!$a)return null;
        if(strlen($a->raw_base64)>ceil($spec['bytes']/3)*4||$a->source_blob!==$spec['blob']||$a->rights_reference!==$spec['rights'])throw new \RuntimeException('II_REFERENCE_INTEGRITY');
        $raw=base64_decode($a->raw_base64,true);
        if($raw===false||!hash_equals($a->source_sha256,hash('sha256',$raw)))throw new \RuntimeException('II_REFERENCE_INTEGRITY');
        return ['raw'=>$raw,'record'=>$a];
    }
    public function acquire(int $owner,string $reference,bool $personalScope):array {
        $this->owner($owner);$spec=self::sources()[$reference]??null;
        if(!$spec||!$personalScope)throw new \InvalidArgumentException('II_REFERENCE_SCOPE');
        return Cache::lock('ii-history-reference-'.$reference,120)->block(2,function()use($owner,$reference,$spec){
            $this->owner($owner);
            if($local=$this->local($owner,$reference)){
                $review=self::scan($reference,$local['raw']);$this->parity($local['record'],$review);
                unset($review['sessions'],$review['snapshot']);return $review+['status'=>'ALREADY_STORED','requests'=>0,'official_verified'=>false];
            }
            $key=['user_id'=>$owner,'reference'=>$reference];
            $run=DB::table('ii_historical_reference_runs')->where($key)->first();
            if($run&&($run->status==='BLOCKED_COST'||($run->next_at!==null&&$run->next_at>now('UTC')->format('Y-m-d H:i:s'))))return ['status'=>$run->status==='BLOCKED_COST'?'BLOCKED_COST':'COOLDOWN','requests'=>0];
            DB::table('ii_historical_reference_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>now('UTC')->addHours(6)]);
            try{
                $response=Http::withRequestMiddleware(function($request){app(ZeroCostAcquisitionPolicy::class)->assertAllowed($request);return $request;})
                    ->withOptions(array_replace(SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]))->connectTimeout(10)->timeout(45)->get($spec['url']);
                $body=$response->toPsrResponse()->getBody();
                try{
                    if($response->status()===402)throw new \RuntimeException('BLOCKED_COST');
                    if($response->status()===429)throw new \RuntimeException('WAIT_QUOTA');
                    if($response->status()!==200)throw new \RuntimeException('II_REFERENCE_HTTP');
                    $raw='';
                    while(!$body->eof()){
                        $part=$body->read(min(65536,$spec['bytes']+1-strlen($raw)));
                        if($part===''&&!$body->eof())throw new \RuntimeException('II_REFERENCE_READ');
                        $raw.=$part;if(strlen($raw)>$spec['bytes'])throw new \RuntimeException('II_REFERENCE_SIZE');
                    }
                }finally{$body->close();}
                $review=self::scan($reference,$raw);
                DB::transaction(function()use($key,$spec,$raw,$review){
                    DB::table('ii_historical_reference_archives')->insert($key+['source_commit'=>$spec['commit'],'source_blob'=>$spec['blob'],'source_sha256'=>$review['source_sha256'],'raw_base64'=>base64_encode($raw),'rights_reference'=>$spec['rights'],'observations'=>$review['observations'],'first_date'=>$review['first_date'],'last_date'=>$review['last_date'],'acquired_at'=>now('UTC')]);
                    DB::table('ii_historical_reference_runs')->where($key)->update(['status'=>'STORED','next_at'=>null]);
                });
                unset($review['sessions'],$review['snapshot']);return $review+['status'=>'STORED','requests'=>1,'official_verified'=>false];
            }catch(\Throwable $e){
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA'],true)?$e->getMessage():'RETRY';
                DB::table('ii_historical_reference_runs')->where($key)->update(['status'=>$status,'next_at'=>$status==='BLOCKED_COST'?null:now('UTC')->addDay()]);
                return ['status'=>$status,'requests'=>1,'official_verified'=>false];
            }
        });
    }
    private function parity(object $a,array $r):void{
        if((int)$a->observations!==$r['observations']||$a->first_date!==$r['first_date']||$a->last_date!==$r['last_date'])throw new \RuntimeException('II_REFERENCE_PARITY');
    }
    public function calendar(int $owner,string $mic,string $from,string $to):?array{
        $this->owner($owner);
        if(!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to)throw new \InvalidArgumentException('II_REFERENCE_RANGE');
        if(!isset(self::CALENDARS[$mic])||!($local=$this->local($owner,$mic)))return null;
        $r=self::scan($mic,$local['raw'],$from,$to);$this->parity($local['record'],$r);
        return $r+['range_covered'=>$from>=$r['first_date']&&$to<=$r['last_date'],'official_verified'=>false,'calendar_kind'=>'UPSTREAM_TEST_FIXTURE','requests'=>0];
    }
    public function universe(int $owner,string $asOf):?array{
        $this->owner($owner);if(!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_REFERENCE_RANGE');
        if(!($local=$this->local($owner,'SP500')))return null;
        $r=self::scan('SP500',$local['raw'],null,$asOf);$this->parity($local['record'],$r);
        if($asOf<$r['first_date']||$asOf>$r['last_date'])$r['snapshot']=null;
        return $r+['official_verified'=>false,'historical_identity_verified'=>false,'listing_status_verified'=>false,'requests'=>0];
    }
    public function inventory(int $owner):array{
        $this->owner($owner);$out=[];
        foreach(self::sources() as $id=>$spec){
            $local=$this->local($owner,$id);
            if(!$local){$out[$id]=['status'=>'NOT_STORED'];continue;}
            $r=self::scan($id,$local['raw']);$this->parity($local['record'],$r);
            unset($r['sessions'],$r['snapshot']);$out[$id]=$r+['status'=>'STORED_REFERENCE_ONLY','official_verified'=>false];
        }
        return $out;
    }
}
