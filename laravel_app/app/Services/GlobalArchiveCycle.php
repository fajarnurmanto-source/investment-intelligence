<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

final class GlobalArchiveCycle
{
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_GLOBAL_CYCLE_OWNER_REQUIRED');
    }

    public function configure(int $owner,bool $enabled,string $rightsReference=''): void
    {
        $this->owner($owner);
        $rightsReference=trim($rightsReference);
        if ($enabled && ($rightsReference==='' || strlen($rightsReference)>400)) throw new \InvalidArgumentException('II_GLOBAL_CYCLE_RIGHTS_REQUIRED');
        Cache::lock('ii-global-cycle-'.$owner,180)->block(2,function()use($owner,$enabled,$rightsReference){
            $this->owner($owner);
            DB::table('ii_global_archive_policies')->updateOrInsert(['user_id'=>$owner],[
                'enabled'=>$enabled,'rights_reference'=>$enabled?$rightsReference:'',
                'source_commit'=>PinnedGlobalHistorySource::manifest()['source_commit'],'updated_at'=>now('UTC')]);
        });
    }

    public function run(int $owner): array
    {
        $this->owner($owner);
        return Cache::lock('ii-global-cycle-'.$owner,180)->block(2,function()use($owner){
            $this->owner($owner);
            $policy=DB::table('ii_global_archive_policies')->where('user_id',$owner)->first();
            $manifest=PinnedGlobalHistorySource::manifest();
            if (!$policy || !$policy->enabled || !$policy->rights_reference || $policy->source_commit!==$manifest['source_commit']) {
                return ['status'=>'DISABLED','requests'=>0];
            }
            $requests=0;$verified=0;$failed=0;$skipped=0;$blocked=0;$stored=0;
            // A payment response disables this pinned provider for this owner and source revision.
            if (DB::table('ii_global_archive_receipts')->where('user_id',$owner)->where('source_commit',$manifest['source_commit'])->where('status','BLOCKED_COST')->exists()) {
                return ['status'=>'BLOCKED_COST','requests'=>0,'prices_stored'=>false,'trading_authorized'=>false];
            }
            foreach($manifest['series'] as $item) {
                $key=['user_id'=>$owner,'source_commit'=>$manifest['source_commit'],'identity'=>$item['id']];
                $previous=DB::table('ii_global_archive_receipts')->where($key)->first();
                // Immutable archive: never redownload a verified blob automatically.
                // A count/receipt is not a verified archive. Preserve suspect originals
                // for review rather than silently deleting or redownloading them.
                if ($previous && $previous->status==='REVIEW_REQUIRED') { $failed++; continue; }
                if (($previous && $previous->status==='STORED') ||
                    DB::table('ii_global_history_archives')->where($key)->exists() ||
                    DB::table('ii_global_history_prices')->where($key)->exists()) {
                    try {
                        if (app(GlobalStoredHistoryReader::class)->read($owner,$item['id'])===null)
                            throw new \RuntimeException('II_GLOBAL_LOCAL_HISTORY_CONFLICT');
                        $skipped++; continue;
                    } catch (\Throwable $e) {
                        DB::table('ii_global_archive_receipts')->updateOrInsert($key,[
                            'status'=>'REVIEW_REQUIRED','next_attempt_at'=>null,'updated_at'=>now('UTC')]);
                        $failed++; continue;
                    }
                }
                if ($previous && $previous->next_attempt_at && now('UTC')->lt(\Illuminate\Support\Carbon::parse($previous->next_attempt_at,'UTC'))) { $skipped++; continue; }
                $this->owner($owner);
                $attempts=($previous->attempts??0)+1;
                // Record intent before network access; interrupted runs obey the same retry window.
                $next=now('UTC')->addMinutes(min(1440,15*(2**min(7,$attempts-1))));
                DB::table('ii_global_archive_receipts')->updateOrInsert($key,[
                    'status'=>'PENDING','attempts'=>$attempts,'next_attempt_at'=>$next,'updated_at'=>now('UTC')]);
                $requests++;
                try {
                    $raw=app(PinnedGlobalHistorySource::class)->fetchRaw($item['id']);
                    $h=app(GlobalEquityHistoryReview::class)->review($item['id'],$raw,true);
                    $rows=GlobalEquityHistoryReview::normalize($raw,$item)['rows'];
                    DB::transaction(function()use($key,$item,$rows,$h,$policy,$raw){
                        DB::table('ii_global_history_prices')->where($key)->delete();
                        foreach(array_chunk($rows,50) as $chunk) {
                            DB::table('ii_global_history_prices')->insert(array_map(fn($row)=>$key+$row+[
                                'currency'=>$item['cur'],'price_basis'=>$item['basis'],'source_blob'=>$h['source_blob'],
                                'source_sha256'=>$h['source_sha256'],'rights_reference'=>$policy->rights_reference,'created_at'=>now('UTC')],$chunk));
                        }
                        DB::table('ii_global_history_archives')->updateOrInsert($key,[
                            'source_blob'=>$h['source_blob'],'source_sha256'=>$h['source_sha256'],
                            'raw_base64'=>base64_encode($raw),'rights_reference'=>$policy->rights_reference,'updated_at'=>now('UTC')]);
                        DB::table('ii_global_archive_receipts')->where($key)->update([
                        'status'=>'STORED','source_blob'=>$h['source_blob'],'source_sha256'=>$h['source_sha256'],
                        'observations'=>$h['source_rows'],'last_date'=>$h['insight']['last_date'],
                        'next_attempt_at'=>null,'updated_at'=>now('UTC')]);
                    });
                    $verified++;$stored+=count($rows);
                } catch (\Throwable $e) {
                    if ($e->getMessage()==='II_PAYMENT_REQUIRED') {
                        DB::table('ii_global_archive_receipts')->where($key)->update(['status'=>'BLOCKED_COST','next_attempt_at'=>null,'updated_at'=>now('UTC')]);
                        $blocked++;
                        break;
                    }
                    DB::table('ii_global_archive_receipts')->where($key)->update(['status'=>'RETRY','updated_at'=>now('UTC')]);
                    $failed++;
                }
            }
            return ['status'=>$blocked?'BLOCKED_COST':($failed?'PARTIAL':'COMPLETE'),'requests'=>$requests,'verified'=>$verified,'failed'=>$failed,'skipped'=>$skipped,'blocked'=>$blocked,
                'prices_stored'=>$stored>0,'observations_stored'=>$stored,'trading_authorized'=>false];
        });
    }
}
