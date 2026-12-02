<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class GlobalStoredHistoryReader
{
    public function read(int $owner,string $identity,bool $includeRows=false,?string $asOf=null): ?array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_GLOBAL_RESEARCH_OWNER_REQUIRED');
        }
        if($asOf!==null&&!UnifiedHistoricalMarketData::date($asOf))throw new \InvalidArgumentException('II_HISTORY_CUTOFF');
        $manifest=PinnedGlobalHistorySource::manifest();
        $spec=null;
        foreach ($manifest['series'] as $item) {
            if ($item['id']===$identity) $spec=$item;
        }
        if (!$spec) throw new \InvalidArgumentException('II_GLOBAL_ARCHIVE_IDENTITY');
        $key=['user_id'=>$owner,'source_commit'=>$manifest['source_commit'],'identity'=>$identity];
        return DB::transaction(function()use($key,$spec,$identity,$includeRows,$asOf){
            $archive=DB::table('ii_global_history_archives')->where($key)->first();
            $receipt=DB::table('ii_global_archive_receipts')->where($key)->first();
            if($asOf!==null&&(!$archive||!$receipt||!$archive->updated_at||!$receipt->updated_at||$archive->updated_at>=$asOf.' 00:00:00'||$receipt->updated_at>=$asOf.' 00:00:00'))return null;
            $count=DB::table('ii_global_history_prices')->where($key)->count();
            if (!$archive && (!$receipt || $receipt->status!=='STORED') && $count===0) return null;
            if (!$archive || !$receipt || $receipt->status!=='STORED' || $count!==$spec['count']
                || (int)$receipt->observations!==$spec['count'] || $receipt->last_date!==$spec['last']
                || $archive->source_blob!==$spec['blob'] || $receipt->source_blob!==$spec['blob']
                || $receipt->source_sha256!==$archive->source_sha256 || trim($archive->rights_reference)==='') {
                throw new \RuntimeException('II_GLOBAL_LOCAL_HISTORY_CONFLICT');
            }
            if (strlen($archive->raw_base64)>2796204) throw new \RuntimeException('II_GLOBAL_LOCAL_HISTORY_CONFLICT');
            $raw=base64_decode($archive->raw_base64,true);
            if ($raw===false || !hash_equals($archive->source_sha256,hash('sha256',$raw))) {
                throw new \RuntimeException('II_GLOBAL_LOCAL_HISTORY_CONFLICT');
            }
            $result=app(GlobalEquityHistoryReview::class)->review($identity,$raw,true,$includeRows);
            // Research calculations derive from the verified original, not mutable derived rows.
            return array_replace($result,['stored'=>true,'local_archive'=>true,'locally_observed_at'=>max($archive->updated_at,$receipt->updated_at)]);
        });
    }

    public function inventory(int $owner, ?array &$issues = null): array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_GLOBAL_RESEARCH_OWNER_REQUIRED');
        $out=[];
        foreach (PinnedGlobalHistorySource::manifest()['series'] as $item) {
            try{$h=$this->read($owner,$item['id']);}
            catch(\Throwable $e){
                if($issues===null)throw $e;
                $issues[$item['id']]='REVIEW_REQUIRED';
                \Illuminate\Support\Facades\Log::warning('II_GLOBAL_INVENTORY_REVIEW',['exception_class'=>get_class($e)]);
                continue;
            }
            if ($h!==null) $out[]=['identity'=>$h['identity'],'last_date'=>$h['insight']['last_date'],
                'observations'=>$h['source_rows'],'currency'=>$h['currency'],'source'=>'PERMANENT_GLOBAL_ARCHIVE',
                'source_sha256'=>$h['source_sha256']];
        }
        return $out;
    }
}
