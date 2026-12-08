<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Compare distinct verified originals within the identical source/subject
 * scope. Observation times are local knowledge, not effective listing dates.
 * Repeated or restored content cannot erase a material historical difference. */
final class IdentityReferenceChangeReview
{
    public const MAX_VERSIONS=50;
    public const MAX_TOTAL_BYTES=10000000;

    private static function signatures(string $source,array $rows):array{
        $mapping=[];$normalized=[];
        foreach($rows as $row){
            $key=$source===GleifIsinIssuerSource::SOURCE?$row['lei']:$row['job'].':'.$row['figi'];
            // GLEIF legal name, jurisdiction and registration details are
            // contextual changes. LEI membership is the relationship itself.
            // FIGI share-class/composite links and reported ticker are part
            // of the instrument mapping; their changes require review.
            $mapping[$key]=$source===GleifIsinIssuerSource::SOURCE
                ?['lei'=>$row['lei']]
                :array_intersect_key($row,array_flip(['job','figi','ticker_reported','shareClassFIGI','compositeFIGI']));
            $normalized[$key]=$row;
            ksort($mapping[$key],SORT_STRING);ksort($normalized[$key],SORT_STRING);
        }
        ksort($mapping,SORT_STRING);ksort($normalized,SORT_STRING);
        return [hash('sha256',json_encode($mapping,JSON_THROW_ON_ERROR)),hash('sha256',json_encode($normalized,JSON_THROW_ON_ERROR))];
    }

    public function inspect(int $owner,string $source,string $subject,?string $asOf,string $expectedSha,string $expectedObservedAt):array{
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)||!in_array($source,ExtendedHistoryQueue::IDENTITY_SOURCES,true)||($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf)))throw new \InvalidArgumentException('II_IDENTITY_CHANGE_SCOPE');
        $url=OfficialMarketReferenceArchive::spec($source,$subject);
        $rights=ExtendedHistoryQueue::identityRights($source);
        return DB::transaction(function()use($owner,$source,$subject,$asOf,$expectedSha,$expectedObservedAt,$url,$rights){
            $scope=['user_id'=>$owner,'source'=>$source,'subject'=>$subject];
            $latest=app(TemporalEvidence::class)->latest($owner,'REFERENCE',$source,$subject,$asOf);
            if(!$latest||!(bool)$latest['recorded']||$latest['content_sha256']!==$expectedSha||$latest['observed_at']!==$expectedObservedAt)throw new \RuntimeException('II_IDENTITY_CHANGE_SNAPSHOT_REVIEW');
            $events=DB::table('ii_temporal_observations')->where($scope+['domain'=>'REFERENCE']);
            $originals=DB::table('ii_official_market_reference_archives')->where($scope);
            if($asOf!==null){
                $events->where('observed_at','<',$asOf.' 00:00:00');
                $originals->where('acquired_at','<',$asOf.' 00:00:00');
            }
            // Bound distinct content rather than number of recurring checks.
            // Hundreds of unchanged observations need only one original read.
            $observations=$events->select('content_sha256')->selectRaw('MIN(observed_at) as first_observed_at, MAX(observed_at) as last_observed_at, COUNT(*) as observation_count')->groupBy('content_sha256')->orderBy('content_sha256')->limit(self::MAX_VERSIONS+1)->get()->keyBy('content_sha256');
            $archives=$originals->orderBy('id')->limit(self::MAX_VERSIONS+1)->get(['id','sha256','raw_bytes','acquired_at']);
            if($observations->count()>self::MAX_VERSIONS||$archives->count()>self::MAX_VERSIONS)throw new \RuntimeException('II_IDENTITY_CHANGE_VERSION_LIMIT');
            if($archives->count()!==$observations->count()||!$observations->has($expectedSha))throw new \RuntimeException('II_IDENTITY_CHANGE_TEMPORAL_PARITY');
            $bytes=0;$versions=[];$mapHashes=[];$normalizedHashes=[];$total=0;
            foreach($archives as $meta){
                $obs=$observations->get($meta->sha256);
                if(!$obs||$obs->first_observed_at!==$meta->acquired_at)throw new \RuntimeException('II_IDENTITY_CHANGE_TEMPORAL_PARITY');
                $bytes+=(int)$meta->raw_bytes;
                if((int)$meta->raw_bytes<1||$bytes>self::MAX_TOTAL_BYTES)throw new \RuntimeException('II_IDENTITY_CHANGE_BYTE_LIMIT');
                $a=DB::table('ii_official_market_reference_archives')->where($scope+['id'=>$meta->id,'sha256'=>$meta->sha256])->first();
                if(!$a||$a->source_url!==$url||$a->rights_reference!==$rights)throw new \RuntimeException('II_IDENTITY_CHANGE_LINEAGE');
                $raw=MarketHistoryCompression::decode($a->compressed_base64,OfficialMarketReferenceArchive::MAX_BYTES);
                if(strlen($raw)!==(int)$meta->raw_bytes||!hash_equals($meta->sha256,hash('sha256',$raw)))throw new \RuntimeException('II_IDENTITY_CHANGE_INTEGRITY');
                $r=OfficialMarketReferenceArchive::normalize($source,$subject,$raw);
                [$map,$normalized]=self::signatures($source,$r['rows']);
                $mapHashes[$map]=true;$normalizedHashes[$normalized]=true;$total+=(int)$obs->observation_count;
                $versions[]=['source_sha256'=>$meta->sha256,'mapping_sha256'=>$map,'normalized_sha256'=>$normalized,'first_observed_at'=>$obs->first_observed_at,'last_observed_at'=>$obs->last_observed_at,'observation_count'=>(int)$obs->observation_count,'reported_rows'=>count($r['rows']),'current'=>$meta->sha256===$expectedSha];
            }
            $status=count($mapHashes)>1?'MATERIAL_CHANGE_REVIEW':(count($normalizedHashes)>1?'CONTEXT_VARIATION_ONLY':(count($versions)>1?'REPRESENTATION_VARIATION_ONLY':(count($versions)===1&&$total>1?'STABLE_OBSERVED_MAPPING':'SINGLE_OBSERVED_VERSION')));
            return ['status'=>$status,'review_required'=>$status==='MATERIAL_CHANGE_REVIEW','distinct_content_versions'=>count($versions),'distinct_mapping_versions'=>count($mapHashes),'total_observations'=>$total,'versions'=>$versions,'as_of'=>$asOf,'historical_identity_verified'=>false,'effective_change_date_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
        });
    }
}
