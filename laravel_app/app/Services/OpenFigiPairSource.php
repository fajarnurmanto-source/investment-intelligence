<?php
namespace App\Services;

use Psr\Http\Message\RequestInterface;

/** Two public identifier mapping jobs within one exact MIC or the explicit
 * US composite exchange-code scope. A composite is not a venue.
 * Current source-reported FIGI intersection, not a historical listing or
 * security attestation. Never transmit an owner account or case data. */
final class OpenFigiPairSource
{
    public const SOURCE='OPENFIGI_PAIR';
    public const URL='https://api.openfigi.com/v3/mapping';
    public const RIGHTS='OpenFIGI public API v3; FIGI identifiers public domain, related descriptions as provided; local research only, no raw redistribution. https://www.openfigi.com/docs/terms-of-service';
    public const MAX_BYTES=1048576;
    public static function spec(string $subject):array{
        if(!preg_match('/^([A-Z0-9.\-]{1,12})@([A-Z0-9]{4}|US):([A-Z]{2}[A-Z0-9]{9}[0-9])$/D',$subject,$m)||!GleifIsinIssuerSource::isinValid($m[3]))throw new \InvalidArgumentException('II_OPENFIGI_SCOPE');
        $composite=$m[2]==='US';
        // Keep the original MIC request bytes unchanged. A new scope has a
        // different archive subject, so old no-match evidence is immutable.
        $common=($composite?['exchCode'=>'US']:['micCode'=>$m[2]])+['marketSecDes'=>'Equity','includeUnlistedEquities'=>true];
        $jobs=[['idType'=>'TICKER','idValue'=>$m[1]]+$common,['idType'=>'ID_ISIN','idValue'=>$m[3]]+$common];
        return ['ticker'=>$m[1],'mic'=>$composite?null:$m[2],'composite_code'=>$composite?'US':null,'query_scope'=>$composite?'US_COMPOSITE_EXCHANGE_CODE':'EXACT_MIC','isin'=>$m[3],'body'=>json_encode($jobs,JSON_THROW_ON_ERROR)];
    }
    /** No general POST capability, no arbitrary batch, no credentials or
     * provider-supplied links. The two jobs must share an exact scope. */
    public static function assertRequest(RequestInterface $r):void{
        if((string)$r->getUri()!==self::URL||$r->getMethod()!=='POST'||$r->hasHeader('Authorization')||$r->hasHeader('Cookie')||$r->hasHeader('X-OPENFIGI-APIKEY')||$r->hasHeader('Proxy-Authorization')||$r->getHeaderLine('Content-Type')!=='application/json')throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');
        $body=(string)$r->getBody();
        if(strlen($body)>512)throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');
        try{
            $j=json_decode($body,true,8,JSON_THROW_ON_ERROR);
            if(!is_array($j)||!array_is_list($j)||count($j)!==2||!is_string($j[0]['idValue']??null)||!is_string($j[1]['idValue']??null))throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');
            $scope=$j[0]['micCode']??$j[0]['exchCode']??null;
            if(!is_string($scope))throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');
            $s=self::spec($j[0]['idValue'].'@'.$scope.':'.$j[1]['idValue']);
            if($body!==$s['body'])throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');
        }catch(\Throwable){throw new \RuntimeException('II_ZERO_COST_OPENFIGI_REQUEST');}
    }
    public static function figiValid(string $id):bool{
        if(!preg_match('/^(BB|KK)G[0-9BCDFGHJKLMNPQRSTVWXYZ]{8}[0-9]$/D',$id))return false;
        $sum=0;
        for($i=0;$i<11;$i++){
            $n=(ctype_digit($id[$i])?(int)$id[$i]:ord($id[$i])-55)*($i%2?2:1);
            $sum+=intdiv($n,10)+$n%10;
        }
        return (10-$sum%10)%10===(int)$id[11];
    }
    public static function normalize(string $subject,array $j):array{
        self::spec($subject);
        if(!array_is_list($j)||count($j)!==2)throw new \RuntimeException('II_OPENFIGI_RESPONSE_SCOPE');
        $out=[];
        foreach($j as $i=>$job){
            if(!is_array($job)||isset($job['error']))throw new \RuntimeException('II_OPENFIGI_PROVIDER_REVIEW');
            if(array_keys($job)===['warning']&&$job['warning']==='No identifier found.')continue;
            $rows=$job['data']??null;
            if(array_keys($job)!==['data']||!is_array($rows)||!array_is_list($rows)||count($rows)<1||count($rows)>100)throw new \RuntimeException('II_OPENFIGI_RESPONSE_SCOPE');
            $seen=[];
            foreach($rows as $r){
                $figi=$r['figi']??null;$ticker=$r['ticker']??null;
                if(!is_string($figi)||!self::figiValid($figi)||isset($seen[$figi])||!is_string($ticker)||trim($ticker)===''||strlen($ticker)>100||!preg_match('//u',$ticker)||($r['marketSector']??null)!=='Equity')throw new \RuntimeException('II_OPENFIGI_RESULT');
                $seen[$figi]=true;
                $row=['job'=>$i===0?'TICKER':'ISIN','figi'=>$figi,'ticker_reported'=>$ticker];
                foreach(['compositeFIGI','shareClassFIGI'] as $key){
                    $id=$r[$key]??null;
                    if($id!==null&&(!is_string($id)||!self::figiValid($id)))throw new \RuntimeException('II_OPENFIGI_RESULT');
                    $row[$key]=$id;
                }
                $out[]=$row;
            }
        }
        return $out;
    }
    public function inspect(int $owner,string $subject,?string $asOf=null):array{
        $s=self::spec($subject);
        $base=['subject'=>$subject,'identity'=>$s['mic']===null?null:$s['ticker'].'@'.$s['mic'],'ticker'=>$s['ticker'],'query_scope'=>$s['query_scope'],'mic'=>$s['mic'],'composite_code'=>$s['composite_code'],'isin'=>$s['isin'],'request_sha256'=>hash('sha256',$s['body']),'status'=>'NO_LOCAL_MAPPING','shared_figis'=>[],'ticker_candidates'=>[],'isin_candidates'=>[],'ticker_candidate_count'=>0,'isin_candidate_count'=>0,'ticker_lookup_status'=>'NOT_OBSERVED','isin_lookup_status'=>'NOT_OBSERVED','source_sha256'=>null,'observed_at'=>null,'change_review'=>null,'historical_identity_verified'=>false,'listing_interval_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,$subject,$asOf);
        if(!$r)return $base;
        if(!$r['temporal_observation_recorded']||$r['rights_reference']!==self::RIGHTS)throw new \RuntimeException('II_OPENFIGI_LINEAGE');
        $left=[];$right=[];
        foreach($r['rows'] as $row){
            if($row['job']==='TICKER')$left[$row['figi']]=$row;
            else $right[$row['figi']]=$row;
        }
        $shared=array_keys(array_intersect_key($left,$right));sort($shared,SORT_STRING);
        $exact=count($shared)===1&&count($left)===1&&count($right)===1&&$left[$shared[0]]['ticker_reported']===$s['ticker']&&$right[$shared[0]]['ticker_reported']===$s['ticker'];
        $status=$exact?($s['composite_code']!==null?'CURRENT_COMPOSITE_PAIR_CORROBORATED':'CURRENT_PAIR_CORROBORATED'):(!$left||!$right?'NO_MATCH_REPORTED':(!$shared?'DISJOINT_FIGI_CANDIDATES':'AMBIGUOUS_FIGI_CANDIDATES'));
        $change=app(IdentityReferenceChangeReview::class)->inspect($owner,self::SOURCE,$subject,$asOf,$r['source_sha256'],$r['acquired_at']);
        return array_replace($base,['change_review'=>$change,'status'=>$status,'shared_figis'=>$shared,'ticker_candidates'=>array_values($left),'isin_candidates'=>array_values($right),'ticker_candidate_count'=>count($left),'isin_candidate_count'=>count($right),'ticker_lookup_status'=>$left?'CANDIDATES_REPORTED':'NO_MATCH_REPORTED','isin_lookup_status'=>$right?'CANDIDATES_REPORTED':'NO_MATCH_REPORTED','source_sha256'=>$r['source_sha256'],'observed_at'=>$r['acquired_at']]);
    }
    /** Only exact-MIC contradictions veto the historical research calculation.
     * A US composite result is separate reference context, not venue proof. */
    public static function requiresReview(?array $evidence):bool{
        return ($evidence['query_scope']??null)==='EXACT_MIC'&&(($evidence['change_review']['review_required']??false)||in_array($evidence['status']??null,['DISJOINT_FIGI_CANDIDATES','AMBIGUOUS_FIGI_CANDIDATES'],true));
    }
    public function compositeForMapping(int $owner,string $identity,array $mapping,?string $asOf=null):?array{
        $id=$mapping['security_id']??null;
        if(!is_string($id)||!str_starts_with($id,'ISIN:')||!preg_match('/^([A-Z0-9.\-]{1,12})@(XNAS|XNYS|XASE)$/D',$identity,$m))return null;
        // The venue only selects a contextual market; never infer issuer
        // domicile from it or promote the composite result to venue evidence.
        return $this->inspect($owner,$m[1].'@US:'.substr($id,5),$asOf);
    }
    public function forMapping(int $owner,string $identity,array $mapping,?string $asOf=null):?array{
        $id=$mapping['security_id']??null;
        if(!is_string($id)||!str_starts_with($id,'ISIN:'))return null;
        if(!preg_match('/^[A-Z0-9.\-]{1,12}@[A-Z0-9]{4}$/D',$identity))return null;
        return $this->inspect($owner,$identity.':'.substr($id,5),$asOf);
    }
}
