<?php
namespace App\Services;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

/** Discover publisher catalogue metadata only. No candidate URL is fetched or admitted. */
final class NewsSourceDiscovery
{
    public const DIRECTORY='https://globalvoices.org/feeds/';
    public const RIGHTS='https://globalvoices.org/about/global-voices-attribution-policy/';
    private const MAX_BYTES=2097152;
    private const MAX_CANDIDATES=500;
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_DISCOVERY_OWNER');
    }
    private function lock(){return Cache::lock('ii-news-directory-global-voices',120);}
    private static function candidate(string $href):?array{
        if(strlen($href)>512||preg_match('/[\x00-\x20\x7f\\\\%]/',$href))return null;
        if(str_starts_with($href,'/-/'))$href='https://globalvoices.org'.$href;
        $u=parse_url($href);
        if(!$u||($u['scheme']??null)!=='https'||($u['host']??null)!=='globalvoices.org'||isset($u['user'])||isset($u['pass'])||isset($u['port'])||isset($u['query'])||isset($u['fragment']))return null;
        $path=$u['path']??'';
        if($path==='/feed/')return ['url'=>$href,'kind'=>'RSS_LINK'];
        if(!preg_match('#^/-/(?:world|topics?)/[a-z0-9-]+(?:/[a-z0-9-]+){0,3}/$#D',$path))return null;
        return ['url'=>$href,'kind'=>str_ends_with($path,'/feed/')?'RSS_LINK':'CATEGORY_LINK'];
    }
    public static function parse(string $html):array{
        if($html===''||strlen($html)>self::MAX_BYTES||!preg_match('//u',$html)||preg_match('/<!\s*ENTITY\b/i',$html))throw new \InvalidArgumentException('II_DISCOVERY_HTML');
        $dom=new \DOMDocument();
        if(!@$dom->loadHTML('<?xml encoding="UTF-8">'.$html,LIBXML_NONET|LIBXML_NOERROR|LIBXML_NOWARNING))throw new \InvalidArgumentException('II_DISCOVERY_HTML');
        $xp=new \DOMXPath($dom);$anchors=$xp->query('//a[@href]');
        if(!$anchors||$anchors->length>15000)throw new \InvalidArgumentException('II_DISCOVERY_LINK_BOUND');
        $rows=[];
        foreach($anchors as $a){
            $r=self::candidate($a->getAttribute('href'));
            if(!$r)continue;
            $label=trim(preg_replace('/\s+/u',' ',$a->textContent)??'');
            if($label===''||mb_strlen($label)>150||preg_match('/[\x00-\x1f\x7f]/',$label))continue;
            $r+=['label'=>$label,'publisher'=>'Global Voices','status'=>'DISCOVERED_NOT_ADMITTED','rights_reference'=>self::RIGHTS,'fetch_authorized'=>false,'independent_origin_verified'=>false];
            if(!isset($rows[$r['url']]))$rows[$r['url']]=$r;
            if(count($rows)>self::MAX_CANDIDATES)throw new \InvalidArgumentException('II_DISCOVERY_CANDIDATE_BOUND');
        }
        if(!$rows)throw new \InvalidArgumentException('II_DISCOVERY_EMPTY');
        ksort($rows,SORT_STRING);return array_values($rows);
    }
    public function configure(int $owner,bool $enabled):array{
        $this->owner($owner);
        return $this->lock()->block(2,function()use($owner,$enabled){
            $this->owner($owner);
            DB::table('ii_news_discovery_policies')->updateOrInsert(['user_id'=>$owner],['enabled'=>$enabled]);
            return $this->status($owner);
        });
    }
    public function status(int $owner):array{
        $this->owner($owner);$p=DB::table('ii_news_discovery_policies')->where('user_id',$owner)->first();
        $row=DB::table('ii_news_discovery_snapshots')->where('user_id',$owner)->orderByDesc('id')->first();
        $candidates=[];$integrity='NOT_STORED';
        if($row){
            if(!hash_equals($row->payload_sha256,hash('sha256',$row->payload)))throw new \RuntimeException('II_DISCOVERY_INTEGRITY');
            $candidates=json_decode($row->payload,true,32,JSON_THROW_ON_ERROR);
            if(!is_array($candidates)||count($candidates)!==$row->candidate_count||count($candidates)>self::MAX_CANDIDATES)throw new \RuntimeException('II_DISCOVERY_INTEGRITY');
            foreach($candidates as $r){
                $v=self::candidate($r['url']??'');
                if(!$v||$v['kind']!==($r['kind']??null)||($r['status']??null)!=='DISCOVERED_NOT_ADMITTED'||($r['fetch_authorized']??null)!==false||($r['rights_reference']??null)!==self::RIGHTS)throw new \RuntimeException('II_DISCOVERY_INTEGRITY');
            }
            $integrity='METADATA_HASH_VERIFIED';
        }
        return ['enabled'=>(bool)($p->enabled??false),'last_run'=>$p->status??'NOT_RUN','next_at'=>$p->next_at??null,'global_cost_stop'=>DB::table('ii_news_discovery_policies')->where('status','BLOCKED_COST')->exists(),'directory'=>self::DIRECTORY,'integrity'=>$integrity,'candidate_count'=>count($candidates),'candidates'=>$candidates,'source_sha256'=>$row?->source_sha256,'observed_at'=>$row?->observed_at,'requests'=>0,'candidate_fetch_authorized'=>false,'trading_authorized'=>false];
    }
    public function tick(int $owner):array{
        $this->owner($owner);
        return $this->lock()->block(2,function()use($owner){
            $this->owner($owner);
            $q=DB::table('ii_news_discovery_policies')->where('user_id',$owner);$p=$q->first();
            $flags=['requests'=>0,'candidate_fetch_authorized'=>false,'trading_authorized'=>false];
            if(!$p||!$p->enabled)return ['status'=>'DISABLED']+$flags;
            if(DB::table('ii_news_discovery_policies')->where('status','BLOCKED_COST')->exists())return ['status'=>'BLOCKED_COST']+$flags;
            if($p->next_at&&$p->next_at>now('UTC')->format('Y-m-d H:i:s'))return ['status'=>'COOLDOWN']+$flags;
            $q->update(['status'=>'PENDING','next_at'=>now('UTC')->addDay()]);
            try{
                $raw=app(GlobalProviderTransport::class)->publicBytes(self::DIRECTORY,self::MAX_BYTES,['Accept'=>'text/html','User-Agent'=>'InvestmentIntelligence/1.0 personal catalogue reader']);
                $rows=self::parse($raw);$payload=json_encode($rows,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
                $hash=hash('sha256',$payload);$sourceHash=hash('sha256',$raw);
                DB::transaction(function()use($q,$owner,$rows,$payload,$hash,$sourceHash){
                    DB::table('ii_news_discovery_snapshots')->insert(['user_id'=>$owner,'observed_at'=>now('UTC'),'source_sha256'=>$sourceHash,'payload_sha256'=>$hash,'candidate_count'=>count($rows),'payload'=>$payload]);
                    $q->update(['status'=>'STORED','next_at'=>now('UTC')->addDays(7)]);
                });
                return ['status'=>'STORED','candidate_count'=>count($rows),'source_sha256'=>$sourceHash,'requests'=>1]+$flags;
            }catch(\Throwable $e){
                $status=in_array($e->getMessage(),['BLOCKED_COST','WAIT_QUOTA','ACCESS_DENIED'],true)?$e->getMessage():'RETRY';
                $q->update(['status'=>$status,'next_at'=>now('UTC')->addDay()]);
                return ['status'=>$status,'requests'=>1]+$flags;
            }
        });
    }
}
