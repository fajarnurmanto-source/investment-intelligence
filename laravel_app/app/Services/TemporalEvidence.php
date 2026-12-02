<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Database\Query\Builder;

/** Observation timeline over existing content-addressed archives. No raw copies.
 * A successful acquisition is an observation, not a publication-vintage claim.
 * Legacy first observations are retained, but pre-adoption recurrences unknown. */
final class TemporalEvidence
{
    private function archive(int $owner,string $domain,string $source,string $subject):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_TEMPORAL_OWNER');
        if(!preg_match('/^[A-Z0-9_]{1,32}$/D',$source)||$subject===''||strlen($subject)>96||preg_match('/[\x00-\x1f\x7f]/',$subject))throw new \InvalidArgumentException('II_TEMPORAL_SCOPE');
        [$table,$hash,$time,$scope]=match($domain){
            'MARKET'=>$source==='TWSE_DAILY_OPEN_DATA'?['ii_global_price_archives','source_sha256','created_at',['source'=>$source,'identity'=>'MARKET@XTAI','last_date'=>$subject]]:['ii_market_history_evidence','sha256','acquired_at',['source'=>$source,'identity'=>$subject]],
            'REFERENCE'=>['ii_official_market_reference_archives','sha256','acquired_at',['source'=>$source,'subject'=>$subject]],
            'FUNDAMENTAL'=>match($source){
                'SEC_OFFICIAL_API'=>['ii_sec_fundamental_archives','source_sha256','fetched_at',['cik'=>$subject]],
                'USER_ATTESTED_SEC_JSON'=>['ii_sec_uploaded_archives','source_sha256','fetched_at',['cik'=>$subject]],
                default=>throw new \InvalidArgumentException('II_TEMPORAL_SOURCE')
            },
            'ECONOMIC'=>['ii_economic_event_versions','version_hash','observed_at',['provider'=>$source,'event_key'=>$subject]],
            default=>throw new \InvalidArgumentException('II_TEMPORAL_DOMAIN')
        };
        return [DB::table($table)->where(['user_id'=>$owner]+$scope),$hash,$time];
    }
    private function scope(int $owner,string $domain,string $source,string $subject):array{
        return ['user_id'=>$owner,'domain'=>$domain,'source'=>$source,'subject'=>$subject];
    }
    /** Caller must persist and verify content in the same transaction. Do not
     * record local cache hits, failures, or user-provided timestamps. */
    public function record(int $owner,string $domain,string $source,string $subject,string $sha,?string $observedAt=null,?string $contextSha=null):void
    {
        [$q,$hash]=$this->archive($owner,$domain,$source,$subject);
        if(DB::transactionLevel()<1||!preg_match('/^[a-f0-9]{64}$/D',$sha)||!$q->where($hash,$sha)->exists())throw new \RuntimeException('II_TEMPORAL_CONTENT_REQUIRED');
        // Only trusted internal acquisition callers pass the transaction timestamp.
        $observedAt??=now('UTC')->format('Y-m-d H:i:s');
        if(!preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/D',$observedAt)||($contextSha!==null&&!preg_match('/^[a-f0-9]{64}$/D',$contextSha)))throw new \InvalidArgumentException('II_TEMPORAL_OBSERVATION');
        DB::table('ii_temporal_observations')->insert($this->scope($owner,$domain,$source,$subject)+['content_sha256'=>$sha,'observed_at'=>$observedAt,'context_sha256'=>$contextSha]);
    }
    private function timelineQuery(int $owner,string $domain,string $source,string $subject,?string $asOf):Builder
    {
        [$archive,$hash,$time]=$this->archive($owner,$domain,$source,$subject);
        if($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_TEMPORAL_CUTOFF');
        $scope=$this->scope($owner,$domain,$source,$subject);
        $events=DB::table('ii_temporal_observations')->where($scope);
        // Columns originate only from the static domain mapping above.
        $legacy=$archive->whereNotExists(function($q)use($scope,$hash,$time,$archive){
            $table=$archive->from;
            $q->selectRaw('1')->from('ii_temporal_observations as observed')->where(array_combine(array_map(fn($k)=>'observed.'.$k,array_keys($scope)),array_values($scope)))
                ->whereColumn('observed.content_sha256',$table.'.'.$hash)->whereColumn('observed.observed_at',$table.'.'.$time);
        })->selectRaw($hash.' as content_sha256, '.$time.' as observed_at, id as sequence_id, 0 as recorded, '.($domain==='ECONOMIC'?'feed_sha256':'NULL').' as context_sha256');
        $events->selectRaw('content_sha256, observed_at, id as sequence_id, 1 as recorded, context_sha256');
        if($asOf!==null){$legacy->where($time,'<',$asOf.' 00:00:00');$events->where('observed_at','<',$asOf.' 00:00:00');}
        return DB::query()->fromSub($legacy->unionAll($events),'timeline')->orderByDesc('observed_at')->orderByDesc('recorded')->orderByDesc('sequence_id');
    }
    public function latest(int $owner,string $domain,string $source,string $subject,?string $asOf=null):?array{
        $r=$this->timelineQuery($owner,$domain,$source,$subject,$asOf)->first();
        return $r?(array)$r:null;
    }
    public function history(int $owner,string $domain,string $source,string $subject,?string $asOf=null,int $page=1,int $pageSize=50):array{
        if($page<1||$page>10000||$pageSize<1||$pageSize>50)throw new \InvalidArgumentException('II_TEMPORAL_PAGE');
        $q=$this->timelineQuery($owner,$domain,$source,$subject,$asOf);
        $total=(clone $q)->reorder()->count();
        return ['observations'=>$q->forPage($page,$pageSize)->get()->map(fn($r)=>(array)$r)->all(),'total_observations'=>$total,'page'=>$page,
            'scope'=>['domain'=>$domain,'source'=>$source,'subject'=>$subject],'as_of'=>$asOf,'historical_recurrence_complete'=>false,'publication_vintage_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
    }
}
