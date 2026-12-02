<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;

final class GlobalStoredHistoryReader
{
    public function read(int $owner,string $identity,bool $includeRows=false): ?array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_GLOBAL_RESEARCH_OWNER_REQUIRED');
        }
        $manifest=PinnedGlobalHistorySource::manifest();
        $spec=null;
        foreach ($manifest['series'] as $item) {
            if ($item['id']===$identity) $spec=$item;
        }
        if (!$spec) throw new \InvalidArgumentException('II_GLOBAL_ARCHIVE_IDENTITY');
        $key=['user_id'=>$owner,'source_commit'=>$manifest['source_commit'],'identity'=>$identity];
        return DB::transaction(function()use($key,$spec,$identity,$includeRows){
            $archive=DB::table('ii_global_history_archives')->where($key)->first();
            $receipt=DB::table('ii_global_archive_receipts')->where($key)->first();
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
            return array_replace($result,['stored'=>true,'local_archive'=>true]);
        });
    }

    public function inventory(int $owner): array
    {
        $out=[];
        foreach (PinnedGlobalHistorySource::manifest()['series'] as $item) {
            $h=$this->read($owner,$item['id']);
            if ($h!==null) $out[]=['identity'=>$h['identity'],'last_date'=>$h['insight']['last_date'],
                'observations'=>$h['source_rows'],'currency'=>$h['currency'],'source'=>'PERMANENT_GLOBAL_ARCHIVE',
                'source_sha256'=>$h['source_sha256']];
        }
        return $out;
    }
}
