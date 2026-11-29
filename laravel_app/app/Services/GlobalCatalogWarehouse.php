<?php

namespace App\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;

final class GlobalCatalogWarehouse
{
    private function owner(int $owner): void
    {
        if (!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner)) {
            throw new \InvalidArgumentException('II_GLOBAL_CATALOG_OWNER_REQUIRED');
        }
    }

    private function readCatalog(string $directory): array
    {
        $sources=[];$rows=[];
        foreach (GlobalSecurityMaster::EXCHANGES as $exchange=>$spec) {
            $path=rtrim($directory,'/\\').DIRECTORY_SEPARATOR.$exchange.'.csv';
            if (!is_file($path)||!is_readable($path)) throw new \InvalidArgumentException('II_GLOBAL_CATALOG_FILE_REQUIRED');
            $raw=file_get_contents($path,false,null,0,2097153);
            if (!is_string($raw)) throw new \InvalidArgumentException('II_GLOBAL_CATALOG_READ_FAILED');
            $review=app(GlobalSecurityMaster::class)->review($exchange,$raw);
            foreach ($review['rows'] as $row) {
                if (isset($rows[$row['identity']])) throw new \RuntimeException('II_GLOBAL_CATALOG_DUPLICATE');
                $rows[$row['identity']]=$row;
            }
            unset($review['rows']);
            $sources[]=$review;
        }
        ksort($rows);
        return ['sources'=>$sources,'rows'=>array_values($rows)];
    }

    public function previewSearch(int $owner, string $directory, string $query): array
    {
        $this->owner($owner);
        $data=$this->readCatalog($directory);
        return ['status'=>'PREVIEW_ONLY','matches'=>$this->matchingRows($data['rows'],$query),
            'rows'=>count($data['rows']),'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    public function ingest(int $owner, string $directory, bool $commit=false): array
    {
        $this->owner($owner);
        $data=$this->readCatalog($directory);
        $rows=$data['rows']; $sources=$data['sources'];
        $payload=json_encode(['sources'=>$sources,'rows'=>array_values($rows)],JSON_THROW_ON_ERROR|JSON_UNESCAPED_UNICODE);
        $sha=hash('sha256',$payload);
        $result=['status'=>'PREVIEW','rows'=>count($rows),'sha256'=>$sha,'source_commit'=>GlobalSecurityMaster::COMMIT,
            'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
        if (!$commit) return $result;
        return Cache::lock('ii-global-catalog-'.$owner,60)->block(2,function() use($owner,$payload,$sha,$result) {
            $this->owner($owner);
            return DB::transaction(function() use($owner,$payload,$sha,$result) {
                $scope=DB::table('ii_global_catalog_snapshots')->where('user_id',$owner)->where('source_commit',GlobalSecurityMaster::COMMIT);
                $existing=$scope->first();
                if ($existing) {
                    if ($existing->payload!==$payload||$existing->payload_sha256!==$sha||(int)$existing->row_count!==$result['rows']) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
                    return array_replace($result,['status'=>'UNCHANGED','stored'=>true]);
                }
                DB::table('ii_global_catalog_snapshots')->insert(['user_id'=>$owner,'source_commit'=>GlobalSecurityMaster::COMMIT,
                    'payload_sha256'=>$sha,'payload'=>$payload,'row_count'=>$result['rows'],'created_at'=>now('UTC')]);
                return array_replace($result,['status'=>'STORED_RESEARCH_ONLY','stored'=>true]);
            });
        });
    }

    public function summary(int $owner): array
    {
        $this->owner($owner);
        $snapshot=DB::table('ii_global_catalog_snapshots')->where('user_id',$owner)->where('source_commit',GlobalSecurityMaster::COMMIT)->first();
        if (!$snapshot) return ['status'=>'NOT_IMPORTED','rows'=>0,'stored'=>false];
        if (!hash_equals($snapshot->payload_sha256,hash('sha256',$snapshot->payload))) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        $data=json_decode($snapshot->payload,true,32,JSON_THROW_ON_ERROR);
        if (count($data['rows'])!==(int)$snapshot->row_count) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        return ['status'=>'RESEARCH_ONLY','rows'=>(int)$snapshot->row_count,'stored'=>true,'source_commit'=>$snapshot->source_commit,'sha256'=>$snapshot->payload_sha256];
    }

    public function search(int $owner,string $query): array
    {
        $this->owner($owner);
        $query=trim($query);
        if ($query===''||strlen($query)>128||!preg_match('//u',$query)) throw new \InvalidArgumentException('II_GLOBAL_CATALOG_QUERY_INVALID');
        $snapshot=DB::table('ii_global_catalog_snapshots')->where('user_id',$owner)->where('source_commit',GlobalSecurityMaster::COMMIT)->first();
        if (!$snapshot) return ['status'=>'NOT_IMPORTED','matches'=>[],'admitted'=>false,'trading_authorized'=>false];
        if (!hash_equals($snapshot->payload_sha256,hash('sha256',$snapshot->payload))) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        $data=json_decode($snapshot->payload,true,32,JSON_THROW_ON_ERROR);
        if (count($data['rows'])!==(int)$snapshot->row_count) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        return ['status'=>'RESEARCH_ONLY','matches'=>$this->matchingRows($data['rows'],$query),'source_commit'=>$snapshot->source_commit,
            'admitted'=>false,'trading_authorized'=>false];
    }

    public function instrument(int $owner,string $identity): ?array
    {
        $this->owner($owner);
        if ($identity==='' || strlen($identity)>64 || !preg_match('//u',$identity)) {
            throw new \InvalidArgumentException('II_GLOBAL_CATALOG_QUERY_INVALID');
        }
        $snapshot=DB::table('ii_global_catalog_snapshots')->where('user_id',$owner)->where('source_commit',GlobalSecurityMaster::COMMIT)->first();
        if (!$snapshot) return null;
        if (!hash_equals($snapshot->payload_sha256,hash('sha256',$snapshot->payload))) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        $data=json_decode($snapshot->payload,true,32,JSON_THROW_ON_ERROR);
        if (count($data['rows'])!==(int)$snapshot->row_count) throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
        foreach ($data['rows'] as $row) {
            if ($row['identity']===$identity) return $row;
        }
        return null;
    }

    private function matchingRows(array $rows,string $query): array
    {
        $query=trim($query);
        if ($query===''||strlen($query)>128||!preg_match('//u',$query)) throw new \InvalidArgumentException('II_GLOBAL_CATALOG_QUERY_INVALID');
        $matches=[];
        foreach($rows as $row) {
            if (mb_stripos($row['identity'],$query)!==false||mb_stripos($row['name'],$query)!==false) $matches[]=$row;
            if(count($matches)>=100) break;
        }
        return $matches;
    }
}
