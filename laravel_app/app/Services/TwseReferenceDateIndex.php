<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Derived, rebuildable range locator over immutable official archive bytes.
 * Date metadata is not a calendar assertion. Only recorded observations of
 * exact originals are eligible; selected originals are always rehashed. */
final class TwseReferenceDateIndex
{
    public const SOURCES=[TwseIndexObservation::SOURCE,TwseDailyIndexCloses::SOURCE,TwseTradingSchedule::SOURCE];
    public const TABLE='ii_twse_reference_date_index';
    private static function rights(string $source):string{
        return match($source){
            TwseIndexObservation::SOURCE=>TwseIndexObservation::RIGHTS,
            TwseDailyIndexCloses::SOURCE=>TwseDailyIndexCloses::RIGHTS,
            TwseTradingSchedule::SOURCE=>TwseTradingSchedule::RIGHTS,
            default=>throw new \InvalidArgumentException('II_TWSE_DATE_INDEX_SOURCE')
        };
    }
    private static function digest(string $sha,string $from,string $to):string{
        return hash('sha256',$sha.'|'.$from.'|'.$to);
    }
    public static function describe(object $a):array{
        if($a->subject!=='ALL'||$a->source_url!==OfficialMarketReferenceArchive::spec($a->source,'ALL')||$a->rights_reference!==self::rights($a->source))throw new \RuntimeException('II_TWSE_DATE_INDEX_LINEAGE');
        $raw=MarketHistoryCompression::decode($a->compressed_base64,OfficialMarketReferenceArchive::MAX_BYTES);
        if(strlen($raw)!==(int)$a->raw_bytes||!hash_equals($a->sha256,hash('sha256',$raw)))throw new \RuntimeException('II_TWSE_DATE_INDEX_INTEGRITY');
        $r=OfficialMarketReferenceArchive::normalize($a->source,'ALL',$raw);
        $dates=array_column($r['rows'],'date');
        if(!$dates)throw new \RuntimeException('II_TWSE_DATE_INDEX_EMPTY');
        $from=min($dates);$to=max($dates);
        return ['archive_id'=>(int)$a->id,'first_date'=>$from,'last_date'=>$to,'scope_sha256'=>self::digest($a->sha256,$from,$to)];
    }
    public static function persist(array $scope):void{
        DB::table(self::TABLE)->insertOrIgnore($scope);
        $row=DB::table(self::TABLE)->where('archive_id',$scope['archive_id'])->first();
        if(!$row||$row->first_date!==$scope['first_date']||$row->last_date!==$scope['last_date']||$row->scope_sha256!==$scope['scope_sha256'])throw new \RuntimeException('II_TWSE_DATE_INDEX_PARITY');
    }
    public static function register(object $archive):void{self::persist(self::describe($archive));}

    /** Scan compact metadata for all distinct observed content, then open only
     * overlapping originals. Cap metadata and payload work independently;
     * an exceeded bound or missing locator blocks dispatch, not just reporting. */
    public function scan(int $owner,string $source,string $from,string $to,?string $asOf):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!in_array($source,self::SOURCES,true)||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to||($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf)))throw new \InvalidArgumentException('II_TWSE_DATE_INDEX_SCOPE');
        return DB::transaction(function()use($owner,$source,$from,$to,$asOf){
            $q=DB::table('ii_temporal_observations as o')
                ->leftJoin('ii_official_market_reference_archives as a',function($j){
                    $j->on('a.user_id','=','o.user_id')->on('a.source','=','o.source')->on('a.subject','=','o.subject')->on('a.sha256','=','o.content_sha256');
                })
                ->leftJoin(self::TABLE.' as d','d.archive_id','=','a.id')
                ->where(['o.user_id'=>$owner,'o.domain'=>'REFERENCE','o.source'=>$source,'o.subject'=>'ALL']);
            if($asOf!==null)$q->where('o.observed_at','<',$asOf.' 00:00:00');
            $meta=$q->select(['a.id as archive_id','o.content_sha256','a.raw_bytes','d.first_date','d.last_date','d.scope_sha256'])
                ->selectRaw('MAX(o.observed_at) as observed_at')
                ->groupBy('a.id','o.content_sha256','a.raw_bytes','d.first_date','d.last_date','d.scope_sha256')
                ->orderBy('a.id')->limit(20001);
            $total=0;$bytes=0;$selected=[];
            foreach($meta->cursor() as $row){
                if(++$total>20000)throw new \RuntimeException('II_TWSE_DATE_INDEX_METADATA_LIMIT');
                if($row->archive_id===null)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
                if(!is_string($row->first_date)||!is_string($row->last_date)||!UnifiedHistoricalMarketData::date($row->first_date)||!UnifiedHistoricalMarketData::date($row->last_date)||$row->first_date>$row->last_date||
                    !is_string($row->scope_sha256)||!hash_equals(self::digest($row->content_sha256,$row->first_date,$row->last_date),$row->scope_sha256))throw new \RuntimeException('II_TWSE_DATE_INDEX_INCOMPLETE');
                if($row->first_date>$to||$row->last_date<$from)continue;
                $bytes+=(int)$row->raw_bytes;
                if(count($selected)>=400||$bytes>20000000)throw new \RuntimeException('II_TWSE_DATE_INDEX_SCAN_LIMIT');
                $selected[]=$row;
            }
            $versions=[];
            foreach($selected as $row){
                $a=DB::table('ii_official_market_reference_archives')->where(['id'=>$row->archive_id,'user_id'=>$owner,'source'=>$source,'subject'=>'ALL','sha256'=>$row->content_sha256])->first();
                if(!$a)throw new \RuntimeException('II_TEMPORAL_CONTENT_MISSING');
                $scope=self::describe($a);
                if($scope['scope_sha256']!==$row->scope_sha256)throw new \RuntimeException('II_TWSE_DATE_INDEX_PARITY');
                $raw=MarketHistoryCompression::decode($a->compressed_base64,OfficialMarketReferenceArchive::MAX_BYTES);
                $r=OfficialMarketReferenceArchive::normalize($source,'ALL',$raw);
                $versions[]=['rows'=>$r['rows'],'source_sha256'=>$a->sha256,'acquired_at'=>$row->observed_at,'temporal_observation_recorded'=>true];
            }
            // Preserve latest observation ordering for display only; all
            // overlapping distinct originals participate in conflict checks.
            usort($versions,fn($a,$b)=>strcmp($b['acquired_at'],$a['acquired_at'])?:strcmp($a['source_sha256'],$b['source_sha256']));
            return ['versions'=>$versions,'indexed_versions'=>$total,'versions_examined'=>count($versions),'requests'=>0];
        });
    }
}
