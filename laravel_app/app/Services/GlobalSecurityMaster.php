<?php

namespace App\Services;

final class GlobalSecurityMaster
{
    public const COMMIT = 'fa92a67eb917ce8115d067f9a68973123d2e3181';
    public const EXCHANGES = [
        'NASDAQ'=>['XNAS','US','USD','18a72b0a5cdb47137735b345d38e641cdef023fa',4311],
        'NYSE'=>['XNYS','US','USD','4069e32db5abcd1ed33a5c4f041e0c1f7525c2ef',2750],
        'AMEX'=>['XASE','US','USD','bc5872ba07a64ec240e0c71a8651aef77d1b33e2',306],
        'HKEX'=>['XHKG','HK','HKD','4e053663313a74fb9a708d359788f8e3f2bc2ad4',3211],
        'SSE'=>['XSHG','SH','CNY','9027804fec6f38447b38bfaf40cf606b7366c087',1700],
        'SZSE'=>['XSHE','SZ','CNY','f34be46e33ae4cf0284d547c7e12853317c3d445',2905],
        'BSE'=>['XBSE','BJ','CNY','3b7d8ec62995d049d6a6b99f1823f88a66e788e3',357],
    ];

    public function review(string $exchange, string $raw): array
    {
        $spec = self::EXCHANGES[$exchange] ?? null;
        if (!$spec || strlen($raw)>2097152 || !hash_equals($spec[3], IdxHistoricalSnapshotSource::gitBlobHash($raw))) {
            throw new \InvalidArgumentException('II_GLOBAL_CATALOG_INTEGRITY_REJECTED');
        }
        $rows=$this->normalize($exchange,$raw);
        if(count($rows)!==$spec[4]) {
            throw new \InvalidArgumentException('II_GLOBAL_CATALOG_COVERAGE_REJECTED');
        }
        return ['exchange'=>$exchange,'mic'=>$spec[0],'source_commit'=>self::COMMIT,
            'source_blob'=>$spec[3],'source_sha256'=>hash('sha256',$raw),
            'source_rows'=>count($rows),'rows'=>$rows];
    }

    public function normalize(string $exchange, string $raw): array
    {
        $spec=self::EXCHANGES[$exchange]??null;
        if (!$spec || $raw==='' || strlen($raw)>2097152 || !preg_match('//u',$raw)) {
            throw new \InvalidArgumentException('II_GLOBAL_CATALOG_INPUT_REJECTED');
        }
        [$mic,$region,$currency]=$spec;
        $stream=fopen('php://memory','w+b');
        try {
            fwrite($stream,str_starts_with($raw,"\xEF\xBB\xBF")?substr($raw,3):$raw);
            rewind($stream);
            if(fgetcsv($stream,0,',','"','')!==['code','region','name','exchange','type']) {
                throw new \InvalidArgumentException('II_GLOBAL_CATALOG_HEADER_REJECTED');
            }
            $rows=[];
            while(($line=fgetcsv($stream,0,',','"',''))!==false) {
                if(count($line)!==5 || count($rows)>=10000) {
                    throw new \InvalidArgumentException('II_GLOBAL_CATALOG_ROW_REJECTED');
                }
                [$code,$sourceRegion,$name,$sourceExchange,$type]=$line;
                // NASDAQ source contains a horizontal tab in one company name.
                $name=trim(str_replace("\t",' ',$name));
                if(!preg_match('/^[A-Z0-9][A-Z0-9.\-\^\$\/ ]{0,31}$/D',$code)
                    || trim($code)!==$code || $sourceRegion!==$region || $sourceExchange!==$exchange
                    || trim($name)==='' || strlen($name)>1024 || preg_match('/[\x00-\x1F\x7F]/',$name)
                    || !in_array($type,['stock','fund'],true)) {
                    throw new \InvalidArgumentException('II_GLOBAL_CATALOG_FIELD_REJECTED');
                }
                $id=$code.'@'.$mic;
                if(isset($rows[$id])) {
                    throw new \InvalidArgumentException('II_GLOBAL_CATALOG_DUPLICATE_IDENTITY');
                }
                $rows[$id]=['identity'=>$id,'symbol'=>$code,'mic'=>$mic,'name'=>$name,
                    'source_region'=>$sourceRegion,'source_type'=>$type,'currency'=>null,
                    'exchange_default_currency'=>$currency,'identity_status'=>'SOURCE_DECLARED'];
            }
            return array_values($rows);
        } finally {
            fclose($stream);
        }
    }
}
