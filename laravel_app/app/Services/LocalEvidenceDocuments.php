<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Bounded plain-text intake. The owner attests source and local processing
 * rights; neither origin nor publication vintage is independently verified.
 * No HTML execution, URL fetch, external transfer, or implied AI license. */
final class LocalEvidenceDocuments
{
    public const CONTRACT='II_LOCAL_DOCUMENT_V1';
    public const MAX_BYTES=65536;
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_DOCUMENT_OWNER');
    }
    private function json(array $v):string{return json_encode($v,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE|JSON_PRESERVE_ZERO_FRACTION);}
    private function validate(string $raw,array $m):void{
        if($raw===''||strlen($raw)>self::MAX_BYTES||!preg_match('//u',$raw)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$raw)||trim($raw)==='')throw new \InvalidArgumentException('II_DOCUMENT_TEXT');
        if(array_keys($m)!==['contract','source_url','publisher','published_at','rights_basis','rights_reference']||$m['contract']!==self::CONTRACT||$m['rights_basis']!=='OWNER_ATTESTED_LOCAL_TEXT_RESEARCH')throw new \InvalidArgumentException('II_DOCUMENT_METADATA');
        foreach(['source_url','publisher','published_at','rights_reference'] as $k)if(!is_string($m[$k])||trim($m[$k])===''||strlen($m[$k])>1000||preg_match('/[\x00-\x1f\x7f]/',$m[$k])||!preg_match('//u',$m[$k]))throw new \InvalidArgumentException('II_DOCUMENT_METADATA');
        $u=parse_url($m['source_url']);$host=strtolower($u['host']??'');
        if(!$u||($u['scheme']??null)!=='https'||!preg_match('/^[a-z0-9.-]+\.[a-z]{2,}$/D',$host)||isset($u['user'])||isset($u['pass'])||isset($u['port'])||preg_match('/\s/',$m['source_url'])||preg_match('/(?:^|\.)(stlouisfed\.org|marketdata\.app|marketdataapi\.com)$/D',$host))throw new \InvalidArgumentException('II_DOCUMENT_SOURCE');
        $d=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$m['published_at'],new \DateTimeZone('UTC'));
        if(!$d||$d->format('Y-m-d H:i:s')!==$m['published_at']||$m['published_at']>now('UTC')->format('Y-m-d H:i:s'))throw new \InvalidArgumentException('II_DOCUMENT_TIME');
    }
    public function import(int $owner,string $raw,string $url,string $publisher,string $published,string $rights,bool $localAttested):array{
        $this->owner($owner);
        if(!$localAttested)throw new \InvalidArgumentException('II_DOCUMENT_RIGHTS');
        $m=['contract'=>self::CONTRACT,'source_url'=>$url,'publisher'=>$publisher,'published_at'=>$published,'rights_basis'=>'OWNER_ATTESTED_LOCAL_TEXT_RESEARCH','rights_reference'=>$rights];
        $this->validate($raw,$m);$meta=$this->json($m);$sha=hash('sha256',$raw);$idHash=hash('sha256',$meta."\n".$sha);
        return DB::transaction(function()use($owner,$raw,$meta,$sha,$idHash){
            DB::table('ii_local_evidence_documents')->insertOrIgnore(['user_id'=>$owner,'document_sha256'=>$idHash,'raw_sha256'=>$sha,'metadata'=>$meta,'raw_text'=>$raw,'observed_at'=>now('UTC')]);
            $r=DB::table('ii_local_evidence_documents')->where(['user_id'=>$owner,'document_sha256'=>$idHash])->first();
            if(!$r||$r->raw_text!==$raw||$r->metadata!==$meta||$r->raw_sha256!==$sha)throw new \RuntimeException('II_DOCUMENT_INTEGRITY');
            return ['id'=>(int)$r->id,'document_sha256'=>$idHash,'raw_sha256'=>$sha,'observed_at'=>$r->observed_at,'status'=>'STORED_LOCAL_RESEARCH_ONLY','ai_processing_authorized'=>false,'requests'=>0];
        });
    }
    private function read(int $owner,int $id,string $cutoff):?array{
        $this->owner($owner);
        if($id<1||!UnifiedHistoricalMarketData::date($cutoff)||$cutoff>now('UTC')->toDateString())throw new \InvalidArgumentException('II_DOCUMENT_SCOPE');
        $r=DB::table('ii_local_evidence_documents')->where(['id'=>$id,'user_id'=>$owner])->where('observed_at','<',$cutoff.' 00:00:00')->first();
        if(!$r)return null;
        if(!hash_equals($r->raw_sha256,hash('sha256',$r->raw_text))||!hash_equals($r->document_sha256,hash('sha256',$r->metadata."\n".$r->raw_sha256)))throw new \RuntimeException('II_DOCUMENT_INTEGRITY');
        $m=json_decode($r->metadata,true,12,JSON_THROW_ON_ERROR);$this->validate($r->raw_text,$m);
        if($m['published_at']>=$cutoff.' 00:00:00'||$m['published_at']>$r->observed_at)throw new \RuntimeException('II_DOCUMENT_TIME_PARITY');
        return ['id'=>$id,'document_sha256'=>$r->document_sha256,'raw_sha256'=>$r->raw_sha256,'observed_at'=>$r->observed_at,'metadata'=>$m,'text'=>$r->raw_text];
    }
    /** Exact UTF-8 byte offsets; no prose generation or inferred numeric fact. */
    public function spans(string $raw):array{
        if($raw===''||strlen($raw)>self::MAX_BYTES||!preg_match('//u',$raw))throw new \InvalidArgumentException('II_DOCUMENT_TEXT');
        $segments=preg_split('/(?<=[.!?])\s+|\R+/u',$raw,-1,PREG_SPLIT_NO_EMPTY|PREG_SPLIT_OFFSET_CAPTURE);
        if($segments===false||count($segments)>400)throw new \RuntimeException('II_DOCUMENT_SEGMENT_LIMIT');
        $out=[];$skipped=0;
        foreach($segments as [$s,$offset]){
            $lead=strspn($s," \t\r\n");$s=trim($s);
            if($s==='')continue;
            if(strlen($s)>1000){$skipped++;continue;}
            $start=$offset+$lead;$length=strlen($s);
            if(substr($raw,$start,$length)!==$s)throw new \RuntimeException('II_DOCUMENT_SPAN_PARITY');
            $topics=[];
            foreach(['monetary'=>'/\b(?:interest rates?|policy rates?|basis points?|target range|suku bunga|moneter)\b/iu','inflation'=>'/\b(?:inflation|consumer prices?|cpi|inflasi|harga konsumen)\b/iu','employment'=>'/\b(?:employment|unemployment|payrolls?|pengangguran|tenaga kerja)\b/iu','corporate'=>'/\b(?:revenue|net income|earnings|acquisition|dividends?|pendapatan|laba|akuisisi|dividen)\b/iu'] as $topic=>$pattern)if(preg_match($pattern,$s))$topics[]=$topic;
            $out[]=['span_id'=>hash('sha256',$start.'|'.$length.'|'.$s),'start_byte'=>$start,'length_bytes'=>$length,'text'=>$s,'candidate_topics'=>$topics,'contains_number'=>(bool)preg_match('/\d/u',$s)];
        }
        return ['spans'=>$out,'skipped_oversize'=>$skipped,'baseline_selected'=>array_values(array_column(array_filter($out,fn($s)=>!empty($s['candidate_topics'])),'span_id'))];
    }
    public function extract(int $owner,int $id,string $cutoff):array{
        $d=$this->read($owner,$id,$cutoff);
        if(!$d)return ['status'=>'ABSTAIN_NO_DOCUMENT_AT_CUTOFF','requests'=>0,'predictive_admitted'=>false];
        $s=$this->spans($d['text']);unset($d['text']);
        $r=['contract'=>self::CONTRACT,'decision_cutoff'=>$cutoff,'document'=>$d,'extraction'=>$s,'status'=>'OWNER_ATTESTED_EXCERPTS_ONLY','source_origin_verified'=>false,'claim_truth_verified'=>false,'independent_corroboration'=>null,'publication_vintage_verified'=>false,'ai_processing_authorized'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        return $r+['report_sha256'=>hash('sha256',$this->json($r))];
    }
}
