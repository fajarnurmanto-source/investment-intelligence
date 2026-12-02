<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

final class EconomicEventWarehouse
{
    public const SOURCES=[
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
            if (!$u || ($u['scheme']??null)!=='https' || !in_array(strtolower($u['host']??''),[$spec[2],'blsmon1.bls.gov'],true) || isset($u['user'],$u['pass']) || isset($u['user']) || isset($u['port']) || $title==='' || mb_strlen($title)>500 || strlen($link)>1000) throw new \InvalidArgumentException('II_ECON_ITEM');
            if (!preg_match('/^(?:[A-Za-z]{3},\s*)?\d{1,2}\s+[A-Za-z]{3}\s+\d{4}\s+\d{2}:\d{2}:\d{2}\s+(?:[+-]\d{4}|GMT|UTC)$/D',$date)) throw new \InvalidArgumentException('II_ECON_DATE');
            $published=new \DateTimeImmutable($date);
            if ($published->getTimestamp()>time()+300) throw new \InvalidArgumentException('II_ECON_DATE');
            $payload=json_encode(['title'=>$title,'source_url'=>$link,'published_at'=>$published->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),'actual'=>null,'consensus'=>null,'previous'=>null,'reference_period'=>null,'kind'=>'PUBLICATION_NOTICE'],JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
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
    public function acquire(int $owner,string $provider): array
    {
        $this->owner($owner);$spec=self::SOURCES[$provider]??null;
        if (!$spec) throw new \InvalidArgumentException('II_ECON_PROVIDER');
        return Cache::lock('ii-econ-feed-'.$provider,90)->block(2,function()use($owner,$provider,$spec){
            $this->owner($owner);
            $key=['user_id'=>$owner,'provider'=>$provider];
            $old=DB::table('ii_economic_feed_runs')->where($key)->first();
            if ($old && $old->next_at>now('UTC')->format('Y-m-d H:i:s')) return ['provider'=>$provider,'status'=>'COOLDOWN','requests'=>0,'next_at'=>$old->next_at];
            DB::table('ii_economic_feed_runs')->updateOrInsert($key,['status'=>'PENDING','next_at'=>now('UTC')->addHours(6),'inserted'=>0]);
            $status='RETRY';$inserted=0;$sha=null;
            try {
                $response=Http::withRequestMiddleware(function($request){app(ZeroCostAcquisitionPolicy::class)->assertAllowed($request);return $request;})
                    ->withOptions(['allow_redirects'=>false,'stream'=>true,'verify'=>true])->connectTimeout(10)->timeout(30)
                    ->withHeaders(['Accept'=>'application/rss+xml, application/xml, text/xml','User-Agent'=>'InvestmentIntelligence/1.0 personal RSS reader'])->get($spec[0]);
                $code=$response->status();
                if ($code===402) $status='BLOCKED_COST';
                elseif ($code===429) $status='WAIT_QUOTA';
                elseif (in_array($code,[401,403],true)) $status='ACCESS_DENIED';
                elseif ($code===200) {
                    $stream=$response->toPsrResponse()->getBody();$raw='';
                    try {while(!$stream->eof() && strlen($raw)<=1048576){$part=$stream->read(8192);if($part==='')break;$raw.=$part;}} finally {$stream->close();}
                    $rows=self::parse($provider,$raw);$sha=hash('sha256',$raw);
                    $inserted=DB::transaction(function()use($rows,$key,$sha){
                        $count=0;foreach($rows as $row)$count+=DB::table('ii_economic_event_versions')->insertOrIgnore($key+$row+['feed_sha256'=>$sha,'observed_at'=>now('UTC')]);return $count;
                    });
                    $status='STORED';
                }
            } catch (\Throwable) {$status='RETRY';}
            $next=now('UTC')->addHours($status==='STORED'?6:24);
            DB::table('ii_economic_feed_runs')->where($key)->update(['status'=>$status,'next_at'=>$next,'inserted'=>$inserted,'feed_sha256'=>$sha]);
            return ['provider'=>$provider,'status'=>$status,'requests'=>1,'inserted'=>$inserted,'feed_sha256'=>$sha,'next_at'=>$next->toIso8601String(),'trading_authorized'=>false];
        });
    }
}
