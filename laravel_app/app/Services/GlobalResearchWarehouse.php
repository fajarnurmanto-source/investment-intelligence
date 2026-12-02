<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class GlobalResearchWarehouse
{
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_GLOBAL_RESEARCH_OWNER_REQUIRED');
        }
    }

    public function watch(int $owner,string $identity,bool $add): void
    {
        $this->owner($owner);
        Cache::lock('ii-global-watchlist-'.$owner,30)->block(2,function()use($owner,$identity,$add){
            $this->owner($owner);
            $scope=DB::table('ii_global_watchlist')->where('user_id',$owner);
            if (!$add) { $scope->where('identity',$identity)->delete(); return; }
            if (!app(GlobalCatalogWarehouse::class)->instrument($owner,$identity) && !in_array($identity,array_column($this->latestTaiwan($owner)['rows'],'identity'),true)) {
                throw new \InvalidArgumentException('II_GLOBAL_WATCHLIST_UNKNOWN_IDENTITY');
            }
            if ($scope->count()>=250 && !(clone $scope)->where('identity',$identity)->exists()) {
                throw new \InvalidArgumentException('II_GLOBAL_WATCHLIST_LIMIT');
            }
            DB::table('ii_global_watchlist')->insertOrIgnore(['user_id'=>$owner,'identity'=>$identity,'created_at'=>now('UTC')]);
        });
    }

    public function watchlist(int $owner): array
    {
        $this->owner($owner);
        return DB::table('ii_global_watchlist')->where('user_id',$owner)->orderBy('identity')->pluck('identity')->all();
    }

    public function storePinned(int $owner,string $identity,string $raw,string $rightsReference): array
    {
        $this->owner($owner);
        $rightsReference=trim($rightsReference);
        if ($rightsReference==='' || strlen($rightsReference)>400) {
            throw new \InvalidArgumentException('II_GLOBAL_STORAGE_RIGHTS_REQUIRED');
        }
        $review=app(GlobalEquityHistoryReview::class)->review($identity,$raw);
        $spec=null;
        foreach(PinnedGlobalHistorySource::manifest()['series'] as $item) {
            if ($item['id']===$identity) $spec=$item;
        }
        if (!$spec) throw new \InvalidArgumentException('II_GLOBAL_ARCHIVE_IDENTITY');
        $rows=GlobalEquityHistoryReview::normalize($raw,$spec)['rows'];
        $payload=json_encode(['raw'=>$raw,'rows'=>$rows],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        $key=['user_id'=>$owner,'identity'=>$identity,'source'=>'PINNED_GLOBAL_ARCHIVE','source_sha256'=>$review['source_sha256']];
        $sha=hash('sha256',$payload);
        return Cache::lock('ii-global-price-'.$owner,60)->block(2,function()use($owner,$key,$sha,$payload,$review,$rightsReference){
            $this->owner($owner);
            return DB::transaction(function()use($key,$sha,$payload,$review,$rightsReference){
                $old=DB::table('ii_global_price_archives')->where($key)->first();
                if ($old) {
                    if ($old->payload!==$payload || !hash_equals($old->payload_sha256,$sha)) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
                } else {
                    DB::table('ii_global_price_archives')->insert($key+[
                        'payload_sha256'=>$sha,'payload'=>$payload,'rights_reference'=>$rightsReference,
                        'currency'=>$review['currency'],'price_basis'=>$review['source_price_basis'],
                        'last_date'=>$review['insight']['last_date'],'observations'=>$review['source_rows'],'created_at'=>now('UTC')]);
                }
                return ['status'=>$old?'UNCHANGED':'STORED_RESEARCH_ONLY','identity'=>$review['identity'],
                    'observations'=>$review['source_rows'],'source_sha256'=>$review['source_sha256'],'stored'=>true,'admitted'=>false,'trading_authorized'=>false];
            });
        });
    }

    public function storeTwse(int $owner,string $raw): array
    {
        $this->owner($owner);
        $review=app(TwseDailySource::class)->normalize($raw);
        $key=['user_id'=>$owner,'identity'=>'MARKET@XTAI','source'=>'TWSE_DAILY_OPEN_DATA','source_sha256'=>$review['source_sha256']];
        $payload=json_encode(['raw'=>$raw,'rows'=>$review['rows']],JSON_THROW_ON_ERROR|JSON_PRESERVE_ZERO_FRACTION);
        $sha=hash('sha256',$payload);
        return Cache::lock('ii-global-price-'.$owner,60)->block(2,function()use($owner,$key,$payload,$sha,$review){
            $this->owner($owner);
            return DB::transaction(function()use($key,$payload,$sha,$review){
                $observed=now('UTC')->format('Y-m-d H:i:s');
                $old=DB::table('ii_global_price_archives')->where($key)->first();
                if($old){
                    if($old->payload!==$payload||!hash_equals($old->payload_sha256,$sha)) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
                } else {
                    DB::table('ii_global_price_archives')->insert($key+['payload_sha256'=>$sha,'payload'=>$payload,
                        'rights_reference'=>TwseDailySource::RIGHTS,'currency'=>'TWD','price_basis'=>$review['price_basis'],
                        'last_date'=>$review['date'],'observations'=>count($review['rows']),'created_at'=>$observed]);
                }
                app(TemporalEvidence::class)->record($key['user_id'],'MARKET','TWSE_DAILY_OPEN_DATA',$review['date'],$review['source_sha256'],$observed);
                return ['status'=>$old?'UNCHANGED':'STORED_RESEARCH_ONLY','date'=>$review['date'],'age_days'=>$review['age_days'],
                    'observations'=>count($review['rows']),'excluded'=>$review['excluded'],'stored'=>true,'trading_authorized'=>false];
            });
        });
    }

    public function latestTaiwan(int $owner): array
    {
        $this->owner($owner);
        $r=DB::table('ii_global_price_archives')->where('user_id',$owner)->where('source','TWSE_DAILY_OPEN_DATA')
            ->orderByDesc('last_date')->orderByDesc('id')->first();
        if (!$r) return ['rows'=>[],'date'=>null,'age_days'=>null];
        if(!hash_equals($r->payload_sha256,hash('sha256',$r->payload))) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
        $data=json_decode($r->payload,true,32,JSON_THROW_ON_ERROR);
        $review=app(TwseDailySource::class)->normalize($data['raw']);
        if(!hash_equals($r->source_sha256,$review['source_sha256']) || $review['date']!==$r->last_date || count($review['rows'])!==(int)$r->observations) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
        unset($review['raw']);
        return $review;
    }

    public function taiwanScreen(int $owner,string $query='',string $sort='identity'): array
    {
        if (strlen($query)>128 || !preg_match('//u',$query) || !in_array($sort,['identity','volume_desc','change_desc'],true)) throw new \InvalidArgumentException('II_TWSE_FILTER');
        $r=$this->latestTaiwan($owner);
        $rows=[];
        foreach($r['rows'] as $row){
            if ($query!=='' && mb_stripos($row['identity'],$query)===false && mb_stripos($row['name'],$query)===false) continue;
            $row['intraday_pct']=round(100*($row['close']/$row['open']-1),4);
            $rows[]=$row;
        }
        usort($rows,fn($a,$b)=>match($sort){
            'volume_desc'=>$b['volume']<=>$a['volume'],
            'change_desc'=>$b['intraday_pct']<=>$a['intraday_pct'],
            default=>0,
        } ?: strcmp($a['identity'],$b['identity']));
        return array_replace($r,['coverage'=>count($r['rows']),'matched'=>count($rows),'rows'=>array_slice($rows,0,100)]);
    }

    public function stored(int $owner, ?array &$issues = null): array
    {
        $this->owner($owner);
        $rows=[];
        foreach(DB::table('ii_global_price_archives')->where('user_id',$owner)->orderBy('identity')->cursor() as $r) {
            try{
            if (!hash_equals($r->payload_sha256,hash('sha256',$r->payload))) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
            $data=json_decode($r->payload,true,32,JSON_THROW_ON_ERROR);
            if (!hash_equals($r->source_sha256,hash('sha256',$data['raw'])) || count($data['rows'])!==(int)$r->observations) throw new \RuntimeException('II_GLOBAL_PRICE_CONFLICT');
            $rows[]=['identity'=>$r->identity,'last_date'=>$r->last_date,'observations'=>(int)$r->observations,
                'currency'=>$r->currency,'source'=>$r->source,'source_sha256'=>$r->source_sha256];
            }catch(\Throwable $e){
                if($issues===null)throw $e;
                $issues[]='ARCHIVE_REVIEW_REQUIRED';
                \Illuminate\Support\Facades\Log::warning('II_GLOBAL_ARCHIVE_INVENTORY_REVIEW',['exception_class'=>get_class($e)]);
            }
        }
        return $rows;
    }
}
