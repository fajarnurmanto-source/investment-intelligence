<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class TwseHistoricalBackfill
{
    public function run(int $owner): array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) throw new \InvalidArgumentException('II_TWSE_OWNER');
        return Cache::lock('ii-twse-history-'.$owner,180)->block(2,function()use($owner){
            return DB::transaction(function()use($owner){
                $dates=[];$inserted=0;$observations=0;
                foreach(DB::table('ii_global_price_archives')->where('user_id',$owner)->where('source','TWSE_DAILY_OPEN_DATA')->orderBy('id')->cursor() as $a){
                    if (!hash_equals($a->payload_sha256,hash('sha256',$a->payload))) throw new \RuntimeException('II_TWSE_ARCHIVE_CONFLICT');
                    $payload=json_decode($a->payload,true,32,JSON_THROW_ON_ERROR);
                    $r=app(TwseDailySource::class)->normalize($payload['raw']);
                    if (!hash_equals($a->source_sha256,$r['source_sha256']) || $a->last_date!==$r['date'] || (int)$a->observations!==count($r['rows']) || $a->rights_reference!==TwseDailySource::RIGHTS) throw new \RuntimeException('II_TWSE_ARCHIVE_CONFLICT');
                    $dates[$r['date']]=true;
                    foreach($r['rows'] as $row){
                        $key=['user_id'=>$owner,'identity'=>$row['identity'],'date'=>$row['date']];
                        $values=array_intersect_key($row,array_flip(['open','high','low','close','volume','currency']));
                        $values+=['source_sha256'=>$r['source_sha256'],'archive_id'=>$a->id,'price_basis'=>$r['price_basis']];
                        $old=DB::table('ii_twse_history')->where($key)->first();
                        if ($old) {
                            foreach(['open','high','low','close','volume'] as $k) if ((float)$old->$k!==(float)$values[$k]) throw new \RuntimeException('II_TWSE_HISTORY_CONFLICT');
                        } else {
                            DB::table('ii_twse_history')->insert($key+$values);
                            $inserted++;
                        }
                        $observations++;
                    }
                }
                $days=array_keys($dates);sort($days);
                return ['status'=>$days?'LOCAL_BACKFILL_COMPLETE':'NO_LOCAL_ARCHIVES','dates'=>$days,'inserted'=>$inserted,'observations'=>DB::table('ii_twse_history')->where('user_id',$owner)->count(),'requests'=>0,'calendar_verified'=>false,'trading_authorized'=>false];
            });
        });
    }

    public function history(int $owner,string $identity): array
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner) || !preg_match('/^[0-9A-Z]{4,12}@XTAI$/D',$identity)) throw new \InvalidArgumentException('II_TWSE_HISTORY_SCOPE');
        return DB::table('ii_twse_history')->where('user_id',$owner)->where('identity',$identity)->orderBy('date')->get()->map(fn($r)=>(array)$r)->all();
    }
}
