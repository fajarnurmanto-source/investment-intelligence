<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Country context, not a permanent issuer identifier or historical listing assertion.
 * Never derive an issuer headquarters or legal domicile from its exchange. */
final class IssuerCountryContext
{
    private const LISTING=['XIDX'=>'ID','XTAI'=>'TW','XNAS'=>'US','XNYS'=>'US','XASE'=>'US','XHKG'=>'HK','XSHG'=>'CN','XSHE'=>'CN','XBSE'=>'CN','XTKS'=>'JP','XETR'=>'DE','XLON'=>'GB','XPAR'=>'FR','XAMS'=>'NL','XSWX'=>'CH','XTSE'=>'CA','XASX'=>'AU','XSES'=>'SG','XBOM'=>'IN','XNSE'=>'IN','XKRX'=>'KR','XBKK'=>'TH','XKLS'=>'MY','XPHS'=>'PH','XHCM'=>'VN'];
    // ISO 3166-1 alpha-2 jurisdiction codes. HK/TW/KY are distinct economic
    // or legal jurisdictions for research; classification is not a sovereignty claim.
    private const CODES='AD AE AF AG AI AL AM AO AQ AR AS AT AU AW AX AZ BA BB BD BE BF BG BH BI BJ BL BM BN BO BQ BR BS BT BV BW BY BZ CA CC CD CF CG CH CI CK CL CM CN CO CR CU CV CW CX CY CZ DE DJ DK DM DO DZ EC EE EG EH ER ES ET FI FJ FK FM FO FR GA GB GD GE GF GG GH GI GL GM GN GP GQ GR GS GT GU GW GY HK HM HN HR HT HU ID IE IL IM IN IO IQ IR IS IT JE JM JO JP KE KG KH KI KM KN KP KR KW KY KZ LA LB LC LI LK LR LS LT LU LV LY MA MC MD ME MF MG MH MK ML MM MN MO MP MQ MR MS MT MU MV MW MX MY MZ NA NC NE NF NG NI NL NO NP NR NU NZ OM PA PE PF PG PH PK PL PM PN PR PS PT PW PY QA RE RO RS RU RW SA SB SC SD SE SG SH SI SJ SK SL SM SN SO SR SS ST SV SX SY SZ TC TD TF TG TH TJ TK TL TM TN TO TR TT TV TW TZ UA UG UM US UY UZ VA VC VE VG VI VN VU WF WS YE YT ZA ZM ZW';
    public const LABELS=['ID'=>'Indonesia','US'=>'Amerika Serikat','CN'=>'Tiongkok','HK'=>'Hong Kong','TW'=>'Taiwan','JP'=>'Jepang','DE'=>'Jerman','KY'=>'Kepulauan Cayman','GB'=>'Britania Raya','FR'=>'Prancis','NL'=>'Belanda','CH'=>'Swiss','CA'=>'Kanada','AU'=>'Australia','SG'=>'Singapura','IN'=>'India','KR'=>'Korea Selatan','TH'=>'Thailand','MY'=>'Malaysia','PH'=>'Filipina','VN'=>'Vietnam'];
    public const BASIS=['headquarters'=>'Negara kantor pusat','domicile'=>'Domisili hukum','listing'=>'Lokasi bursa'];
    private function owner(int $owner):void{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_COUNTRY_OWNER');
    }
    public static function validCode(?string $code):bool{
        return $code!==null&&in_array($code,explode(' ',self::CODES),true);
    }
    public static function validFilter(string $basis,string $country):bool{
        return isset(self::BASIS[$basis])&&($country==='ALL'||$country==='UNKNOWN'||self::validCode($country));
    }
    public static function listing(string $identity):?string{
        $at=strrpos($identity,'@');return $at===false?null:(self::LISTING[substr($identity,$at+1)]??null);
    }
    public static function label(?string $code):string{
        return $code===null?'Belum diketahui':(self::LABELS[$code]??$code);
    }
    private static function url(string $url):bool{
        $u=parse_url($url);
        return strlen($url)<=1000&&$u&&($u['scheme']??null)==='https'&&!empty($u['host'])&&!isset($u['user'])&&!isset($u['pass'])&&!isset($u['port'])&&!preg_match('/[\x00-\x20\x7f]/',$url);
    }
    private static function validateProfile(array $p):void{
        if(!is_string($p['identity']??null)||!preg_match('/^[A-Z0-9][A-Z0-9.\-\^\$\/ ]{0,31}@[A-Z0-9]{4}$/D',$p['identity'])||!is_string($p['name']??null)||trim($p['name'])===''||strlen($p['name'])>500||!preg_match('//u',$p['name']))throw new \InvalidArgumentException('II_COUNTRY_IDENTITY');
        foreach(['headquarters_country','domicile_country'] as $field){
            if(!array_key_exists($field,$p)||($p[$field]!==null&&(!is_string($p[$field])||!self::validCode($p[$field]))))throw new \InvalidArgumentException('II_COUNTRY_CODE');
        }
        if(!is_array($p['sources']??null)||!array_is_list($p['sources'])||!$p['sources']||count($p['sources'])>5)throw new \InvalidArgumentException('II_COUNTRY_SOURCE');
        foreach($p['sources'] as $url)if(!is_string($url)||!self::url($url))throw new \InvalidArgumentException('II_COUNTRY_SOURCE');
    }
    /** Current reference profiles are only available to historical research AFTER
     * the observation day. No backdating imported country metadata. */
    public function profiles(int $owner,?string $asOf=null):array{
        $this->owner($owner);
        if($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_COUNTRY_DATE');
        $data=json_decode(file_get_contents(resource_path('data/issuer-country-reference.json')),true,16,JSON_THROW_ON_ERROR);
        $out=[];
        foreach($data as $p){
            self::validateProfile($p);
            if($asOf===null||$p['observed_on']<$asOf)$out[$p['identity']]=$p;
        }
        $q=DB::table('ii_issuer_country_evidence')->where('user_id',$owner);
        if($asOf!==null)$q->where('observed_at','<',$asOf.' 00:00:00');
        foreach($q->orderBy('observed_at')->orderBy('id')->cursor() as $r){
            if(!hash_equals($r->payload_sha256,hash('sha256',$r->payload)))throw new \RuntimeException('II_COUNTRY_INTEGRITY');
            $p=json_decode($r->payload,true,16,JSON_THROW_ON_ERROR);self::validateProfile($p);
            if($p['identity']!==$r->identity)throw new \RuntimeException('II_COUNTRY_INTEGRITY');
            $p['observed_on']=substr($r->observed_at,0,10);$p['source_status']='OWNER_ATTESTED_REFERENCE';$p['historical_identity_verified']=false;
            // Do not silently let conflicting versions of the same observation
            // second produce a confident answer.
            if(isset($out[$r->identity]['observed_at'])&&$out[$r->identity]['observed_at']===$r->observed_at&&(($out[$r->identity]['source_status']??null)==='CONFLICT_REVIEW'||$out[$r->identity]['headquarters_country']!==$p['headquarters_country']||$out[$r->identity]['domicile_country']!==$p['domicile_country'])){
                $p['headquarters_country']=null;$p['domicile_country']=null;$p['source_status']='CONFLICT_REVIEW';
            }
            $p['observed_at']=$r->observed_at;
            $out[$r->identity]=$p;
        }
        return $out;
    }
    public static function context(array $profiles,string $identity):array{
        $p=$profiles[$identity]??[];
        return ['identity'=>$identity,'headquarters_country'=>$p['headquarters_country']??null,'domicile_country'=>$p['domicile_country']??null,'listing_country'=>self::listing($identity),'source_status'=>$p['source_status']??'UNKNOWN','sources'=>$p['sources']??[],'observed_on'=>$p['observed_on']??null,'operational_exposures'=>null,'historical_identity_verified'=>false];
    }
    public static function matches(array $context,string $basis,string $country):bool{
        if(!self::validFilter($basis,$country))throw new \InvalidArgumentException('II_COUNTRY_FILTER');
        $value=$context[$basis.'_country']??null;
        return $country==='ALL'||($country==='UNKNOWN'?$value===null:$value===$country);
    }
    /** Bounded owner-attested CSV import; raw file hash is recorded in each
     * immutable normalized version, no claim that the cited URL was fetched. */
    public function import(int $owner,string $raw):array{
        $this->owner($owner);
        if($raw===''||strlen($raw)>5000000||!preg_match('//u',$raw))throw new \InvalidArgumentException('II_COUNTRY_BYTES');
        $csv=\League\Csv\Reader::createFromString($raw);$csv->setHeaderOffset(0);
        if($csv->getHeader()!==['identity','name','headquarters_country','domicile_country','source_url'])throw new \InvalidArgumentException('II_COUNTRY_HEADER');
        $rows=[];$hash=hash('sha256',$raw);
        foreach($csv->getRecords() as $row){
            if(count($rows)>=20000)throw new \InvalidArgumentException('II_COUNTRY_LIMIT');
            $p=['identity'=>trim((string)$row['identity']),'name'=>trim((string)$row['name']),'headquarters_country'=>strtoupper(trim((string)$row['headquarters_country']))?:null,'domicile_country'=>strtoupper(trim((string)$row['domicile_country']))?:null,'sources'=>[trim((string)$row['source_url'])],'input_sha256'=>$hash];
            self::validateProfile($p);
            if(isset($rows[$p['identity']]))throw new \InvalidArgumentException('II_COUNTRY_DUPLICATE');
            $rows[$p['identity']]=$p;
        }
        if(!$rows)throw new \InvalidArgumentException('II_COUNTRY_EMPTY');
        $inserted=DB::transaction(function()use($owner,$rows){
            $this->owner($owner);$n=0;$observed=now('UTC');
            foreach($rows as $p){
                $payload=json_encode($p,JSON_THROW_ON_ERROR|JSON_UNESCAPED_SLASHES|JSON_UNESCAPED_UNICODE);
                $n+=DB::table('ii_issuer_country_evidence')->insertOrIgnore(['user_id'=>$owner,'identity'=>$p['identity'],'payload_sha256'=>hash('sha256',$payload),'payload'=>$payload,'observed_at'=>$observed]);
            }
            return $n;
        });
        return ['status'=>'STORED_REFERENCE_ONLY','received'=>count($rows),'inserted'=>$inserted,'input_sha256'=>$hash,'requests'=>0,'predictive_admitted'=>false];
    }
    /** Source routing only. Headquarters does not establish revenue exposure. */
    public static function macroContext(string $country):?array{
        return match($country){
            'ID'=>['bank'=>'Bank Indonesia','bank_url'=>'https://www.bi.go.id/','statistics'=>'BPS','statistics_url'=>'https://www.bps.go.id/'],
            'US'=>['bank'=>'Federal Reserve','bank_url'=>'https://www.federalreserve.gov/','statistics'=>'BLS','statistics_url'=>'https://www.bls.gov/'],
            'CN'=>['bank'=>'PBOC','bank_url'=>'https://www.pbc.gov.cn/','statistics'=>'National Bureau of Statistics','statistics_url'=>'https://www.stats.gov.cn/'],
            'HK'=>['bank'=>'HKMA','bank_url'=>'https://www.hkma.gov.hk/','statistics'=>'Census and Statistics Department','statistics_url'=>'https://www.censtatd.gov.hk/'],
            'TW'=>['bank'=>'Central Bank','bank_url'=>'https://www.cbc.gov.tw/','statistics'=>'DGBAS','statistics_url'=>'https://www.dgbas.gov.tw/'],
            'JP'=>['bank'=>'Bank of Japan','bank_url'=>'https://www.boj.or.jp/','statistics'=>'Statistics Bureau of Japan','statistics_url'=>'https://www.stat.go.jp/'],
            'DE'=>['bank'=>'ECB','bank_url'=>'https://www.ecb.europa.eu/','statistics'=>'Destatis','statistics_url'=>'https://www.destatis.de/'],
            default=>null
        };
    }
}
