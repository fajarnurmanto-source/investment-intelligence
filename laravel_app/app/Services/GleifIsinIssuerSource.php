<?php
namespace App\Services;

/** Exact current ISIN-to-LEI filter, not a ticker lookup, listing interval,
 * issuer history, headquarters inference or independent security validation. */
final class GleifIsinIssuerSource
{
    public const SOURCE='GLEIF_ISIN_LEI';
    public const BASE='https://api.gleif.org/api/v1/lei-records';
    public const RIGHTS='GLEIF LEI Data Access Service, CC0 1.0; ANNA/GLEIF source-reported current ISIN-to-LEI mapping; https://www.gleif.org/en/meta/lei-data-terms-of-use/';
    public static function isinValid(string $id):bool{
        if(!preg_match('/^[A-Z]{2}[A-Z0-9]{9}[0-9]$/D',$id))return false;
        $digits='';
        foreach(str_split($id) as $ch)$digits.=ctype_digit($ch)?$ch:(string)(ord($ch)-55);
        $sum=0;$double=false;
        foreach(str_split(strrev($digits)) as $d){
            $n=(int)$d*($double?2:1);$sum+=intdiv($n,10)+$n%10;$double=!$double;
        }
        return $sum%10===0;
    }
    public static function leiValid(string $id):bool{
        if(!preg_match('/^[A-Z0-9]{18}[0-9]{2}$/D',$id))return false;
        $rem=0;
        foreach(str_split($id) as $ch){
            $n=ctype_digit($ch)?(int)$ch:ord($ch)-55;
            $rem=($rem*($n<10?10:100)+$n)%97;
        }
        return $rem===1;
    }
    public static function url(string $isin):string{
        if(!self::isinValid($isin))throw new \InvalidArgumentException('II_GLEIF_ISIN_SCOPE');
        return self::BASE.'?filter%5Bisin%5D='.$isin;
    }
    public static function allowed(string $url):bool{
        if(!str_starts_with($url,self::BASE.'?filter%5Bisin%5D='))return false;
        $id=substr($url,strlen(self::BASE.'?filter%5Bisin%5D='));
        return self::isinValid($id)&&$url===self::url($id);
    }
    private static function field(mixed $v,int $max):string{
        if(!is_string($v)||trim($v)===''||strlen($v)>$max||!preg_match('//u',$v))throw new \RuntimeException('II_GLEIF_FIELD');
        return $v;
    }
    public static function normalize(string $isin,array $j):array{
        self::url($isin);
        $rows=$j['data']??null;$total=$j['meta']['pagination']['total']??null;
        // Refuse partial or unbounded responses; never follow provider links.
        if(!is_array($rows)||!array_is_list($rows)||count($rows)>25||!is_int($total)||$total!==count($rows)||!empty($j['links']['next'])||!empty($j['errors']))throw new \RuntimeException('II_GLEIF_RESPONSE_SCOPE');
        $out=[];
        foreach($rows as $r){
            $lei=$r['id']??null;$a=$r['attributes']??null;
            if(($r['type']??null)!=='lei-records'||!is_string($lei)||!self::leiValid($lei)||!is_array($a)||($a['lei']??null)!==$lei||isset($out[$lei]))throw new \RuntimeException('II_GLEIF_LEI_IDENTITY');
            $entity=$a['entity']??null;$registration=$a['registration']??null;
            $name=self::field($entity['legalName']['name']??null,2000);
            $jurisdiction=self::field($entity['jurisdiction']??null,40);
            $status=self::field($entity['status']??null,80);
            $registered=self::field($registration['status']??null,80);
            $out[$lei]=['queried_isin'=>$isin,'lei'=>$lei,'legal_name'=>$name,'legal_jurisdiction_reported'=>$jurisdiction,'entity_status_reported'=>$status,'registration_status_reported'=>$registered,'relationship_scope'=>'CURRENT_SOURCE_REPORTED_FILTER_MATCH','listing_identity_verified'=>false,'historical_security_id_verified'=>false];
        }
        ksort($out,SORT_STRING);
        return array_values($out);
    }
    /** Read an explicitly attested ISIN only. A current disagreement is
     * a review veto, not evidence that the historical attestation was false. */
    public function forMapping(int $owner,array $mapping,?string $asOf=null):?array{
        $id=$mapping['security_id']??null;
        if(!is_string($id)||!str_starts_with($id,'ISIN:'))return null;
        return $this->inspect($owner,substr($id,5),$asOf,$mapping['issuer_id']??null);
    }
    public static function requiresReview(?array $evidence):bool{
        return ($evidence['change_review']['review_required']??false)||in_array($evidence['status']??null,['AMBIGUOUS_ISSUER_RELATION','ATTESTED_ISSUER_DISAGREEMENT'],true);
    }
    /** A caller's attested alias-to-ISIN is separate from the GLEIF relation.
     * Never create or change an attestation using a present-day lookup. */
    public function inspect(int $owner,string $isin,?string $asOf=null,?string $attestedIssuer=null):array{
        self::url($isin);
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,$isin,$asOf);
        $base=['isin'=>$isin,'status'=>'NO_LOCAL_MAPPING','rows'=>[],'source_sha256'=>null,'observed_at'=>null,'change_review'=>null,'rights_reference'=>self::RIGHTS,'source_url'=>self::url($isin),'historical_identity_verified'=>false,'listing_interval_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        if(!$r)return $base;
        if(!$r['temporal_observation_recorded']||$r['rights_reference']!==self::RIGHTS)throw new \RuntimeException('II_GLEIF_LINEAGE');
        $rows=$r['rows'];$status=match(count($rows)){0=>'NO_MATCH_REPORTED',1=>'CURRENT_ISSUER_RELATION_ONLY',default=>'AMBIGUOUS_ISSUER_RELATION'};
        if(is_string($attestedIssuer)&&str_starts_with($attestedIssuer,'LEI:')){
            if(!self::leiValid(substr($attestedIssuer,4)))throw new \RuntimeException('II_GLEIF_ATTESTED_LEI');
            if(count($rows)===1&&$attestedIssuer!=='LEI:'.$rows[0]['lei'])$status='ATTESTED_ISSUER_DISAGREEMENT';
        }
        $change=app(IdentityReferenceChangeReview::class)->inspect($owner,self::SOURCE,$isin,$asOf,$r['source_sha256'],$r['acquired_at']);
        return array_replace($base,['status'=>$status,'rows'=>$rows,'source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at'],'change_review'=>$change]);
    }
}
