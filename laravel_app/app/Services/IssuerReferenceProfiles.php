<?php
namespace App\Services;

/** Current reported issuer context, not historical identity or executed actions. */
final class IssuerReferenceProfiles
{
    public const TWSE_URL='https://openapi.twse.com.tw/v1/opendata/t187ap03_L';
    public const TWSE_RIGHTS='TWSE listed company basic information, Taiwan Open Government Data License 1.0, free; https://data.gov.tw/en/datasets/18419';
    private static function field(mixed $v,int $max=500):?string{
        if($v===null||$v==='')return null;
        if(!is_string($v)||strlen($v)>$max||!preg_match('//u',$v)||preg_match('/[\x00-\x1f\x7f]/',$v))throw new \RuntimeException('II_ISSUER_PROFILE_FIELD');
        $v=trim($v);return $v===''?null:$v;
    }
    public static function secFields(array $j):array{
        $sic=self::field($j['sic']??null,4);
        if($sic!==null&&!preg_match('/^[0-9]{4}$/D',$sic))throw new \RuntimeException('II_ISSUER_PROFILE_SIC');
        $inc=self::field($j['stateOfIncorporation']??null,8);
        $business=self::field($j['addresses']['business']['stateOrCountry']??null,8);
        return ['industry_scheme'=>'SEC_SIC','industry_code'=>$sic,
            'industry_description'=>self::field($j['sicDescription']??null),
            'incorporation_code_reported'=>$inc,'business_address_code_reported'=>$business,
            'incorporation_description'=>self::field($j['stateOfIncorporationDescription']??null),
            'headquarters_country'=>null,'domicile_country'=>null,'operating_exposure'=>null];
    }
    private static function roc(mixed $v):string{
        if(!is_string($v)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$v,$m))throw new \RuntimeException('II_ISSUER_PROFILE_REPORT_DATE');
        $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
        if(!UnifiedHistoricalMarketData::date($d)||$d>now('Asia/Taipei')->toDateString())throw new \RuntimeException('II_ISSUER_PROFILE_REPORT_DATE');
        return $d;
    }
    private static function gregorian(mixed $v):?string{
        $v=self::field($v,12);
        if($v===null||$v==='-'||$v==='－')return null;
        if(!preg_match('/^([0-9]{4})([0-9]{2})([0-9]{2})$/D',$v,$m))throw new \RuntimeException('II_ISSUER_PROFILE_DATE');
        $d=$m[1].'-'.$m[2].'-'.$m[3];
        if(!UnifiedHistoricalMarketData::date($d))throw new \RuntimeException('II_ISSUER_PROFILE_DATE');
        return $d;
    }
    public static function twse(array $j):array{
        if(!array_is_list($j)||!$j||count($j)>10000)throw new \RuntimeException('II_ISSUER_PROFILE_SCHEMA');
        $rows=[];
        foreach($j as $r){
            if(!is_array($r))throw new \RuntimeException('II_ISSUER_PROFILE_SCHEMA');
            foreach(['出表日期','公司代號','公司名稱','產業別','外國企業註冊地國','營利事業統一編號','上市日期'] as $k)if(!array_key_exists($k,$r))throw new \RuntimeException('II_ISSUER_PROFILE_SCHEMA');
            $code=self::field($r['公司代號'],16);
            $name=self::field($r['公司名稱']);
            $industry=self::field($r['產業別'],8);
            if($code===null||!preg_match('/^[A-Z0-9]{2,16}$/D',$code)||$name===null||$industry===null||!preg_match('/^[0-9]{2}$/D',$industry))throw new \RuntimeException('II_ISSUER_PROFILE_IDENTITY');
            $registration=self::field($r['營利事業統一編號'],32);
            $foreign=self::field($r['外國企業註冊地國'],100);
            $reported=self::roc($r['出表日期']);
            $listing=self::gregorian($r['上市日期']);
            $id=$code.'@XTAI';
            if(isset($rows[$id]))throw new \RuntimeException('II_ISSUER_PROFILE_DUPLICATE');
            $rows[$id]=['kind'=>'CURRENT_ISSUER_PROFILE','candidate_identity'=>$id,'name'=>$name,
                'industry_scheme'=>'TWSE_INDUSTRY','industry_code'=>$industry,
                'registration_number_reported'=>$registration,'foreign_registration_reported'=>$foreign,
                'report_date'=>$reported,'listing_date_reported'=>$listing,
                'listing_country'=>'TW','headquarters_country'=>null,'domicile_country'=>null,
                'operating_exposure'=>null,'historical_security_id'=>null];
        }
        return array_values($rows);
    }
    public function inspect(int $owner,string $identity,?string $asOf=null):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9.\-]{1,32}@[A-Z0-9]{4}$/D',$identity)||($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf)))throw new \InvalidArgumentException('II_ISSUER_PROFILE_SCOPE');
        $s=app(OfficialMarketReferenceArchive::class);$profile=null;$ref=null;$status='MISSING';
        if(str_ends_with($identity,'@XTAI')){
            $ref=$s->read($owner,'TWSE_ISSUER_PROFILES','ALL',$asOf);
            $matches=array_values(array_filter($ref['rows']??[],fn($r)=>$r['candidate_identity']===$identity));
            if(count($matches)===1){$profile=$matches[0];$status='CURRENT_REPORTED_PROFILE';}
        }elseif(in_array(substr($identity,-4),['XNAS','XNYS','XASE'],true)){
            $map=$s->issuerCandidates($owner,$identity,$asOf);
            $status=$map['status'];
            if($status==='CURRENT_CANDIDATE'){
                $cik=substr($map['rows'][0]['issuer_id'],4);
                $ref=$s->read($owner,'SEC_SUBMISSIONS',$cik,$asOf);
                $matches=array_values(array_filter($ref['rows']??[],fn($r)=>$r['kind']==='CURRENT_ISSUER_PROFILE'));
                if(count($matches)===1){
                    $p=$matches[0];
                    // Independent arrays of multiple tickers/exchanges cannot prove a share-class pairing.
                    if(count($p['ticker_candidates'])===1&&count($p['exchange_candidates'])===1&&strtoupper($p['ticker_candidates'][0])===substr($identity,0,-5)){
                        $mic=match(strtolower($p['exchange_candidates'][0])){'nasdaq'=>'XNAS','nyse'=>'XNYS','nyse american'=>'XASE',default=>null};
                        if($mic===substr($identity,-4)){$profile=$p;$status='CURRENT_REPORTED_PROFILE';}
                        else $status='HOLD_ALIAS_CONFLICT';
                    }else $status='HOLD_ALIAS_AMBIGUITY';
                }
            }
        }
        return ['identity'=>$identity,'status'=>$status,'profile'=>$profile,
            'source_sha256'=>$ref['source_sha256']??null,'source_url'=>$ref['source_url']??null,'locally_observed_at'=>$ref['acquired_at']??null,
            'as_of'=>$asOf,'historical_identity_verified'=>false,'corporate_action_verified'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
