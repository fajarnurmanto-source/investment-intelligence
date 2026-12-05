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

    /** Search a common current research universe with country metadata before paging.
     * Source-declared funds excluded. Additional reference candidates are not
     * counted as active listings or price-admitted instruments. */
    public function countrySearch(int $owner,string $query,string $basis,string $country,int $page=1):array
    {
        $this->owner($owner);
        $query=trim($query);
        if(strlen($query)>128||!preg_match('//u',$query)||!IssuerCountryContext::validFilter($basis,$country)||$page<1||$page>1000)throw new \InvalidArgumentException('II_COUNTRY_QUERY');
        $profiles=app(IssuerCountryContext::class)->profiles($owner);
        $rows=[];$excludedFunds=[];
        $snapshot=DB::table('ii_global_catalog_snapshots')->where('user_id',$owner)->where('source_commit',GlobalSecurityMaster::COMMIT)->first();
        if($snapshot){
            if(!hash_equals($snapshot->payload_sha256,hash('sha256',$snapshot->payload)))throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
            $data=json_decode($snapshot->payload,true,32,JSON_THROW_ON_ERROR);
            if(count($data['rows'])!==(int)$snapshot->row_count)throw new \RuntimeException('II_GLOBAL_CATALOG_SNAPSHOT_CONFLICT');
            foreach($data['rows'] as $r){
                if(($r['source_type']??null)!=='stock'){$excludedFunds[$r['identity']]=true;continue;}
                $rows[$r['identity']]=['identity'=>$r['identity'],'name'=>$r['name'],'catalog_source'=>'GLOBAL_CATALOG','instrument_type'=>'SOURCE_DECLARED_STOCK','catalog_profile'=>true];
            }
        }
        foreach(app(GlobalResearchWarehouse::class)->latestTaiwan($owner)['rows'] as $r){
            // Four-digit series are research candidates; source does not certify common equity.
            if(preg_match('/^[0-9]{4}@XTAI$/D',$r['identity']))$rows[$r['identity']]??=['identity'=>$r['identity'],'name'=>$r['name'],'catalog_source'=>'TWSE_DAILY','instrument_type'=>'STOCK_CANDIDATE','catalog_profile'=>false];
        }
        foreach(array_unique(array_merge(array_keys(app(IdxHistoricalCatalog::class)->entries()),array_keys(IdxHistoricalSnapshotSource::BLOBS))) as $ticker){
            if(!preg_match('/^[A-Z0-9]{4}$/D',$ticker))continue;
            $id=$ticker.'@XIDX';
            $rows[$id]??=['identity'=>$id,'name'=>$profiles[$id]['name']??$ticker,'catalog_source'=>'IDX_HISTORICAL_CATALOG','instrument_type'=>'STOCK_CANDIDATE','catalog_profile'=>false];
        }
        foreach($profiles as $id=>$p){
            // Resolve only the curated Tencent numeric alias against the actual
            // stored listing. Never merge arbitrary numeric tickers across MICs.
            if(in_array($id,['00700@XHKG','0700@XHKG','700@XHKG'],true)){
                $existing=array_values(array_filter(['00700@XHKG','0700@XHKG','700@XHKG'],fn($x)=>isset($rows[$x])&&$rows[$x]['catalog_profile']));
                if($existing&&$id!==$existing[0]&&!isset($rows[$id]))continue;
                if(!$existing&&$id!=='00700@XHKG'&&!isset($rows[$id]))continue;
            }
            if(isset($excludedFunds[$id]))continue;
            $rows[$id]??=['identity'=>$id,'name'=>$p['name'],'catalog_source'=>'ISSUER_COUNTRY_REFERENCE','instrument_type'=>'STOCK_CANDIDATE','catalog_profile'=>false];
        }
        ksort($rows);$counts=[];$matches=[];$unknown=0;$total=0;
        foreach($rows as $id=>$row){
            $c=IssuerCountryContext::context($profiles,$id);
            $value=$c[$basis.'_country']??'UNKNOWN';$counts[$value]=($counts[$value]??0)+1;
            $unknown+=(int)($value==='UNKNOWN');
            if(!IssuerCountryContext::matches($c,$basis,$country))continue;
            if($query!==''&&mb_stripos($id,$query)===false&&mb_stripos($row['name'],$query)===false&&mb_stripos($profiles[$id]['name']??'',$query)===false)continue;
            $total++;
            if($total>($page-1)*100&&count($matches)<100)$matches[]=$row+['country_context'=>$c,'reference_name'=>$profiles[$id]['name']??null];
        }
        ksort($counts);
        return ['rows'=>$matches,'total'=>$total,'universe'=>count($rows),'unknown'=>$unknown,'counts'=>$counts,'page'=>$page,'pages'=>max(1,(int)ceil($total/100)),'basis'=>$basis,'country'=>$country,'query'=>$query,'requests'=>0,'predictive_admitted'=>false];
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
