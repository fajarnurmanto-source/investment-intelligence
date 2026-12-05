<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class EconomicEventWarehouse
{
    public const INDEPENDENT='GLOBAL_VOICES';
    public const INDEPENDENT_RIGHTS='https://globalvoices.org/about/global-voices-attribution-policy/';
    public const BEA='BEA_RELEASES';
    public const PILOT_SOURCES=[self::INDEPENDENT,self::BEA];
    public const SOURCES=[
        self::BEA=>['https://apps.bea.gov/rss/rss.xml','macro_activity','www.bea.gov'],
        self::INDEPENDENT=>['https://globalvoices.org/feed/','global_context','globalvoices.org'],
        'FED_MONETARY'=>['https://www.federalreserve.gov/feeds/press_monetary.xml','monetary','www.federalreserve.gov'],
        'BLS_CPI'=>['https://blsmon1.bls.gov/feed/cpi.rss','inflation','www.bls.gov'],
        'BLS_EMPLOYMENT'=>['https://blsmon1.bls.gov/feed/empsit.rss','employment','www.bls.gov'],
    ];
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_ECON_OWNER');
    }
    public static function parse(string $provider,string $raw): array
    {
        $spec=self::SOURCES[$provider]??null;
        if (!$spec || $raw==='' || strlen($raw)>1048576 || !preg_match('//u',$raw) || preg_match('/<!\s*(DOCTYPE|ENTITY)/i',$raw)) throw new \InvalidArgumentException('II_ECON_XML');
        $doc=new \DOMDocument();
        if (!@$doc->loadXML($raw,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING) || $doc->doctype!==null || $doc->documentElement?->localName!=='rss') throw new \InvalidArgumentException('II_ECON_XML');
        $xp=new \DOMXPath($doc);$items=$xp->query('/rss/channel/item');
        if (!$items || $items->length<1 || $items->length>200) throw new \InvalidArgumentException('II_ECON_ITEMS');
        $rows=[];
        foreach ($items as $item) {
            $title=trim($xp->evaluate('string(title)',$item));
            $link=trim($xp->evaluate('string(link)',$item));
            $date=trim($xp->evaluate('string(pubDate)',$item));
            $u=parse_url($link);
            if (!$u || ($u['scheme']??null)!=='https' || !in_array(strtolower($u['host']??''),(str_starts_with($provider,'BLS_')?[$spec[2],'blsmon1.bls.gov']:($provider===self::BEA?[$spec[2],'apps.bea.gov','bea.gov']:[$spec[2]])),true) || isset($u['user'],$u['pass']) || isset($u['user']) || isset($u['port']) || $title==='' || mb_strlen($title)>500 || strlen($link)>1000) throw new \InvalidArgumentException('II_ECON_ITEM');
            if (!preg_match('/^(?:[A-Za-z]{3},\s*)?\d{1,2}\s+[A-Za-z]{3}\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+(?:[+-]\d{4}|GMT|UTC)$/D',$date)) throw new \InvalidArgumentException('II_ECON_DATE');
            $published=new \DateTimeImmutable($date);
            if ($published->getTimestamp()>time()+300) throw new \InvalidArgumentException('II_ECON_DATE');
            $data=['title'=>$title,'source_url'=>$link,'published_at'=>$published->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'actual'=>null,'consensus'=>null,'previous'=>null,'reference_period'=>null,'kind'=>'PUBLICATION_NOTICE'];
            if($provider===self::INDEPENDENT){
                $xp->registerNamespace('dc','http://purl.org/dc/elements/1.1/');
                $author=trim($xp->evaluate('string(dc:creator)',$item));
                if($author===''||mb_strlen($author)>300||preg_match('/[\x00-\x1f\x7f]/',$author))throw new \InvalidArgumentException('II_ECON_ATTRIBUTION_REQUIRED');
                if(isset($u['query'])||isset($u['fragment'])||!preg_match('#^/[0-9]{4}/[0-9]{2}/[0-9]{2}/[^/]+/$#D',$u['path']??''))throw new \InvalidArgumentException('II_ECON_INDEPENDENT_LINK');
                $data['kind']='INDEPENDENT_HEADLINE_METADATA';
                $data['author']=$author;$data['publisher']='Global Voices';$data['rights_reference']=self::INDEPENDENT_RIGHTS;
                $data['usage_scope']='LOCAL_HEADLINE_METADATA_ONLY_NO_TRAINING';
            }
            $payload=json_encode($data,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
            $key=hash('sha256',$link);$hash=hash('sha256',$payload);
            $rows[$key.$hash]=['event_key'=>$key,'version_hash'=>$hash,'category'=>$spec[1],'title'=>$title,'source_url'=>$link,'published_at'=>$published->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'payload'=>$payload];
        }
        return array_values($rows);
    }
    public function read(int $owner): array
    {
        $this->owner($owner);
        $rows=DB::table('ii_economic_event_versions')->where('user_id',$owner)->orderByDesc('published_at')->orderByDesc('id')->limit(100)->get();
        foreach ($rows as $row) if (!hash_equals($row->version_hash,hash('sha256',$row->payload))) throw new \RuntimeException('II_ECON_INTEGRITY');
        return ['events'=>$rows,'runs'=>DB::table('ii_economic_feed_runs')->where('user_id',$owner)->get(),'trading_authorized'=>false];
    }
    public function event(int $owner,string $provider,string $eventKey,?string $asOf=null):?array
    {
        $this->owner($owner);
        if(!isset(self::SOURCES[$provider])||!preg_match('/^[a-f0-9]{64}$/D',$eventKey))throw new \InvalidArgumentException('II_ECON_EVENT_SCOPE');
        $obs=app(TemporalEvidence::class)->latest($owner,'ECONOMIC',$provider,$eventKey,$asOf);
        if(!$obs)return null;
        $row=DB::table('ii_economic_event_versions')->where(['user_id'=>$owner,'provider'=>$provider,'event_key'=>$eventKey,'version_hash'=>$obs['content_sha256']])->first();
        if(!$row||!hash_equals($row->version_hash,hash('sha256',$row->payload)))throw new \RuntimeException('II_ECON_INTEGRITY');
        return ['event'=>(array)$row,'locally_observed_at'=>$obs['observed_at'],'observed_feed_sha256'=>$obs['context_sha256'],'publication_vintage_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
    }
    public function acquire(int $owner,string $provider,string $entrypoint='MANUAL'): array
    {
        $this->owner($owner);$spec=self::SOURCES[$provider]??null;
        if (!$spec) throw new \InvalidArgumentException('II_ECON_PROVIDER');
        if(!in_array($entrypoint,['MANUAL','CONTINUITY_MANUAL','SCHEDULED_COMMAND'],true))throw new \InvalidArgumentException('II_ECON_ENTRYPOINT');
        return Cache::lock('ii-econ-feed-'.$provider,90)->block(2,function()use($owner,$provider,$spec,$entrypoint){
            $this->owner($owner);
            $key=['user_id'=>$owner,'provider'=>$provider];
            // Provider cost stop is persistent across owners; no retry when payment is requested.
            if(DB::table('ii_economic_feed_runs')->where('provider',$provider)->where('status','BLOCKED_COST')->exists())
                return ['provider'=>$provider,'status'=>'BLOCKED_COST','requests'=>0,'inserted'=>0,'trading_authorized'=>false];
            $old=DB::table('ii_economic_feed_runs')->where($key)->first();
            if ($old && $old->next_at>now('UTC')->format('Y-m-d H:i:s')) return ['provider'=>$provider,'status'=>'COOLDOWN','requests'=>0,'next_at'=>$old->next_at];
            // Reserve retry before network I/O; do not fabricate a count for legacy attempts.
            $attempts=(int)($old?->consecutive_failures??0)+1;
            DB::table('ii_economic_feed_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>now('UTC')->addHours(6),'inserted'=>0,'consecutive_failures'=>$attempts,'last_reason'=>'REQUEST_PENDING']);
            $status='RETRY';$inserted=0;$sha=null;$reason='UNCLASSIFIED_FAILURE';
            try {
                $raw=app(GlobalProviderTransport::class)->publicBytes($spec[0],1048576,[
                    'Accept'=>'application/rss+xml, application/xml, text/xml',
                    'User-Agent'=>'InvestmentIntelligence/1.0 personal RSS reader',
                ]);
                $rows=self::parse($provider,$raw);$sha=hash('sha256',$raw);
                $inserted=DB::transaction(function()use($rows,$key,$sha,$entrypoint){
                    $count=0;$observed=now('UTC')->format('Y-m-d H:i:s');
                    foreach($rows as $row){
                        $count+=DB::table('ii_economic_event_versions')->insertOrIgnore($key+$row+['feed_sha256'=>$sha,'observed_at'=>$observed]);
                        app(TemporalEvidence::class)->record($key['user_id'],'ECONOMIC',$key['provider'],$row['event_key'],$row['version_hash'],$observed,$sha);
                    }
                    DB::table('ii_economic_acquisition_receipts')->insert($key+[
                        'entrypoint'=>$entrypoint,'feed_sha256'=>$sha,'observed_at'=>$observed,
                        'observations'=>count($rows),'inserted'=>$count
                    ]);
                    return $count;
                });
                $status='STORED';$reason=null;
            } catch (\Throwable $e) {
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                // Emit only enumerated error classes, never raw payloads, contact or exception text.
                $reason=match(true){
                    $status!=='RETRY'=>$status,
                    $e instanceof \Illuminate\Http\Client\ConnectionException=>'CONNECTION_FAILED',
                    in_array($e->getMessage(),['II_PUBLIC_TRANSPORT_HTTP','II_PUBLIC_TRANSPORT_SIZE','II_PUBLIC_TRANSPORT_TIMEOUT','II_PUBLIC_TRANSPORT_READ','II_PUBLIC_TRANSPORT_EMPTY','II_ECON_XML','II_ECON_ITEMS','II_ECON_ITEM','II_ECON_DATE','II_ECON_ATTRIBUTION_REQUIRED','II_ECON_INDEPENDENT_LINK'],true)=>$e->getMessage(),
                    $e instanceof \Illuminate\Database\QueryException=>'LOCAL_STORAGE_FAILURE',
                    default=>'UNCLASSIFIED_FAILURE'
                };
            }
            $next=now('UTC')->addHours($status==='STORED'?6:24);
            DB::table('ii_economic_feed_runs')->where($key)->update(['status'=>$status,'next_at'=>$next,'inserted'=>$inserted,'feed_sha256'=>$sha,'last_reason'=>$reason,'consecutive_failures'=>$status==='STORED'?0:$attempts]);
            return ['provider'=>$provider,'status'=>$status,'reason'=>$reason,'requests'=>1,'inserted'=>$inserted,'feed_sha256'=>$sha,'next_at'=>$next->toIso8601String(),'trading_authorized'=>false];
        });
    }
}
