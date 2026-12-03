<?php

namespace App\Services;

use GuzzleHttp\Psr7\Request;
use Illuminate\Support\Facades\Http;

final class PinnedGlobalHistorySource
{
    public static function manifest(): array
    {
        return json_decode(file_get_contents(resource_path('data/global-equity-history-pilot.json')),true,32,JSON_THROW_ON_ERROR);
    }

    public static function url(array $manifest,array $item): string
    {
        return 'https://raw.githubusercontent.com/'.$manifest['source_repository'].'/'.$manifest['source_commit'].'/data/'.$item['path'].'/prices_daily.csv';
    }

    public function acquire(string $identity, ?int $owner = null): array
    {
        if ($owner !== null) {
            $local=app(GlobalStoredHistoryReader::class)->read($owner,$identity);
            if ($local !== null) return $local;
            if (\Illuminate\Support\Facades\DB::table('ii_global_archive_receipts')->where('user_id',$owner)->where('source_commit',self::manifest()['source_commit'])->where('status','BLOCKED_COST')->exists()) {
                throw new \RuntimeException('II_PAYMENT_REQUIRED');
            }
        }
        try {
            return app(GlobalEquityHistoryReview::class)->review($identity,$this->fetchRaw($identity),true);
        } catch (\RuntimeException $e) {
            if ($owner!==null && $e->getMessage()==='II_PAYMENT_REQUIRED') {
                \Illuminate\Support\Facades\DB::table('ii_global_archive_receipts')->updateOrInsert(
                    ['user_id'=>$owner,'source_commit'=>self::manifest()['source_commit'],'identity'=>$identity],
                    ['status'=>'BLOCKED_COST','next_attempt_at'=>null,'updated_at'=>now('UTC')]
                );
            }
            throw $e;
        }
    }

    public function fetchRaw(string $identity): string
    {
        $manifest=self::manifest();
        foreach ($manifest['series'] as $item) {
            if ($item['id']!==$identity) continue;
            $url=self::url($manifest,$item);
            app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));
            $response=Http::connectTimeout(4)->timeout(10)->withOptions(array_replace(
                SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]
            ))->get($url);
            $stream=$response->toPsrResponse()->getBody();
            try {
                if ($response->status()===402) throw new \RuntimeException('II_PAYMENT_REQUIRED');
                if ($response->status()!==200) throw new \RuntimeException('II_GLOBAL_ARCHIVE_UNAVAILABLE');
                $raw='';
                while (!$stream->eof()) {
                    $chunk=$stream->read(min(65536,2097153-strlen($raw)));
                    if ($chunk==='' && !$stream->eof()) throw new \RuntimeException('II_GLOBAL_ARCHIVE_READ');
                    $raw.=$chunk;
                    if (strlen($raw)>2097152) throw new \RuntimeException('II_GLOBAL_ARCHIVE_SIZE');
                }
                return $raw;
            } finally { $stream->close(); }
        }
        throw new \InvalidArgumentException('II_GLOBAL_ARCHIVE_IDENTITY');
    }

    public function screen(string $filter, ?int $owner = null, ?array $identities = null): array
    {
        if (!in_array($filter,['all','above_sma20','below_sma20'],true)) throw new \InvalidArgumentException('II_GLOBAL_SCREEN_FILTER');
        $rows=[];$unavailable=[];$localCount=0;
        foreach (self::manifest()['series'] as $item) {
            if($identities!==null&&!in_array($item['id'],$identities,true))continue;
            try {
                $h=$this->acquire($item['id'],$owner);
                $i=$h['insight'];
                $localCount+=(int)($h['stored']??false);
                $rows[]=['identity'=>$h['identity'],'currency'=>$h['currency'],'date'=>$i['last_date'],
                    'price'=>$i['price'],'sma20'=>$i['sma20'],'rsi14'=>$i['rsi14'],
                    'volatility'=>$h['volatility20_pct'],'state'=>$i['state'],'basis'=>$h['source_price_basis'],
                    'source_sha256'=>$h['source_sha256']];
            } catch (\Throwable) { $unavailable[]=$item['id']; }
        }
        $available=count($rows);
        $rows=array_values(array_filter($rows,fn($r)=>match($filter){
            'above_sma20'=>$r['price']>$r['sma20'],
            'below_sma20'=>$r['price']<$r['sma20'],
            default=>true,
        }));
        return ['rows'=>$rows,'available'=>$available,'unavailable'=>$unavailable,'filter'=>$filter,
            'stored'=>$available>0 && $localCount===$available,'local_count'=>$localCount,'admitted'=>false,'trading_authorized'=>false];
    }
}
