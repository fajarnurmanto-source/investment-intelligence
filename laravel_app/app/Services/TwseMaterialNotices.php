<?php
namespace App\Services;

/** Official issuer-reported material information, not independently verified
 * facts or a certified original publication vintage. Raw bytes remain in the
 * existing versioned reference archive. */
final class TwseMaterialNotices
{
    public const SOURCE='TWSE_MATERIAL_NOTICES';
    public const URL='https://openapi.twse.com.tw/v1/opendata/t187ap04_L';
    public const RIGHTS='TWSE listed company daily material information, free, Taiwan Open Government Data License 1.0; https://data.gov.tw/en/datasets/18415';

    private static function date(mixed $v):string
    {
        if(!is_string($v)||!preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$v,$m))throw new \RuntimeException('II_TWSE_NOTICE_DATE');
        $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
        if(!UnifiedHistoricalMarketData::date($d)||$d<'2000-01-01')throw new \RuntimeException('II_TWSE_NOTICE_DATE');
        return $d;
    }

    private static function text(mixed $v,int $limit,bool $required=true):string
    {
        if(!is_string($v)||strlen($v)>$limit||!preg_match('//u',$v)||preg_match('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]/',$v)||($required&&trim($v)===''))throw new \RuntimeException('II_TWSE_NOTICE_TEXT');
        return $v;
    }

    public static function normalize(array $data):array
    {
        if(!array_is_list($data)||count($data)>10000)throw new \RuntimeException('II_TWSE_NOTICE_SCHEMA');
        $rows=[];$today=now('Asia/Taipei')->toDateString();
        foreach($data as $r){
            if(!is_array($r))throw new \RuntimeException('II_TWSE_NOTICE_SCHEMA');
            foreach(['出表日期','發言日期','發言時間','公司代號','公司名稱','主旨 ','符合條款','事實發生日','說明'] as $key)if(!array_key_exists($key,$r))throw new \RuntimeException('II_TWSE_NOTICE_SCHEMA');
            $code=$r['公司代號'];
            if(!is_string($code)||!preg_match('/^[A-Z0-9]{2,16}$/D',$code))throw new \RuntimeException('II_TWSE_NOTICE_IDENTITY');
            $report=self::date($r['出表日期']);$speech=self::date($r['發言日期']);
            $fact=$r['事實發生日']===''?null:self::date($r['事實發生日']);
            $time=$r['發言時間'];
            if(!is_string($time)||!preg_match('/^[0-9]{1,6}$/D',$time))throw new \RuntimeException('II_TWSE_NOTICE_TIME');
            $time=str_pad($time,6,'0',STR_PAD_LEFT);
            $local=$speech.' '.substr($time,0,2).':'.substr($time,2,2).':'.substr($time,4,2);
            $dt=\DateTimeImmutable::createFromFormat('!Y-m-d H:i:s',$local,new \DateTimeZone('Asia/Taipei'));
            if(!$dt||$dt->format('Y-m-d H:i:s')!==$local||$report>$today||$speech>$report||$dt->getTimestamp()>now('UTC')->timestamp)throw new \RuntimeException('II_TWSE_NOTICE_TIME');
            $notice=[
                'identity'=>$code.'@XTAI','company_name_reported'=>self::text($r['公司名稱'],500),
                'report_date'=>$report,'speech_at_taipei'=>$local,'speech_at_utc'=>$dt->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s'),
                'fact_date_reported'=>$fact,'title'=>self::text($r['主旨 '],8000),
                'clause_reported'=>self::text($r['符合條款'],500,false),'description'=>self::text($r['說明'],250000,false),
            ];
            // Report generation date may change for an unchanged announcement.
            // Version hash excludes it, but includes all reported event content.
            $version=hash('sha256',json_encode(array_diff_key($notice,['report_date'=>true]),JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR));
            if(isset($rows[$version]))continue;
            $rows[$version]=$notice+['notice_sha256'=>$version];
        }
        return array_values($rows);
    }

    public function inspect(int $owner,string $identity,?string $asOf=null):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$identity)||($asOf!==null&&(!UnifiedHistoricalMarketData::date($asOf)||$asOf>now('UTC')->toDateString())))throw new \InvalidArgumentException('II_TWSE_NOTICE_SCOPE');
        $r=app(OfficialMarketReferenceArchive::class)->read($owner,self::SOURCE,'ALL',$asOf);
        if($r&&($r['rights_reference']!==self::RIGHTS||!$r['temporal_observation_recorded']))throw new \RuntimeException('II_TWSE_NOTICE_LINEAGE');
        // Search a bounded five archived observations, including a previously
        // seen announcement that disappears from the newest daily feed.
        $versions=$r?app(OfficialMarketReferenceArchive::class)->materialNoticeHistory($owner,$asOf):['versions'=>[],'total_observations'=>0];
        $found=[];
        foreach($versions['versions'] as $version){
            foreach($version['rows'] as $v){
                if($v['identity']!==$identity||($asOf!==null&&$v['speech_at_utc']>=$asOf.' 00:00:00'))continue;
                $found[$v['notice_sha256']]??=$v+['archive_sha256'=>$version['source_sha256'],'observed_at'=>$version['acquired_at']];
            }
        }
        $matches=array_values($found);
        usort($matches,fn($a,$b)=>strcmp($b['speech_at_utc'],$a['speech_at_utc'])?:strcmp($a['notice_sha256'],$b['notice_sha256']));
        $events=[];
        foreach(array_slice($matches,0,5) as $v){
            $events[]=array_diff_key($v,['description'=>true,'title'=>true])+[
                'title'=>mb_substr($v['title'],0,1000),'description_excerpt'=>mb_substr($v['description'],0,1200),
                'description_sha256'=>hash('sha256',$v['description']),'description_truncated'=>mb_strlen($v['description'])>1200,
                'source_reported_identity_match'=>true,
            ];
        }
        return ['identity'=>$identity,'status'=>!$r?'MISSING':($matches?'SOURCE_REPORTED_ISSUER_NOTICES':'NO_MATCH_IN_RECENT_OBSERVED_BATCHES'),
            'source'=>self::SOURCE,'source_url'=>self::URL,'source_sha256'=>$r['source_sha256']??null,'locally_observed_at'=>$r['acquired_at']??null,
            'matched_notices'=>count($matches),'observations_examined'=>count($versions['versions']),'total_archive_observations'=>$versions['total_observations'],'events'=>$events,'as_of'=>$asOf,'historical_coverage_verified'=>false,
            'original_publication_vintage_verified'=>false,'historical_identity_verified'=>false,'causal_impact_verified'=>false,
            'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
