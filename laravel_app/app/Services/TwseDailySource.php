<?php
namespace App\Services;

use Illuminate\Support\Facades\Http;

final class TwseDailySource
{
    public const URL='https://openapi.twse.com.tw/v1/exchangeReport/STOCK_DAY_ALL';
    public const RIGHTS='Taiwan FSC / TWSE, dataset 11549, Open Government Data License v1.0: https://data.gov.tw/license';

    public function acquire(): array
    {
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new \GuzzleHttp\Psr7\Request('GET',self::URL));
        $response=Http::connectTimeout(5)->timeout(20)->withOptions(array_replace(
            SecOfficialCompanyFactsService::tlsOptions(),['allow_redirects'=>false,'stream'=>true]
        ))->get(self::URL);
        $stream=$response->toPsrResponse()->getBody();
        try {
            if ($response->status()===402) throw new \RuntimeException('II_PAYMENT_REQUIRED');
            if ($response->status()===429) throw new \RuntimeException('II_FREE_QUOTA_EXHAUSTED');
            if ($response->status()!==200) throw new \RuntimeException('II_TWSE_HTTP');
            $raw='';
            while (!$stream->eof()) {
                $chunk=$stream->read(65536);
                if ($chunk==='' && !$stream->eof()) throw new \RuntimeException('II_TWSE_READ');
                $raw.=$chunk;
                if(strlen($raw)>4194304) throw new \RuntimeException('II_TWSE_SIZE');
            }
            return $this->normalize($raw);
        } finally {$stream->close();}
    }

    public function normalize(string $raw): array
    {
        if ($raw==='' || strlen($raw)>4194304) throw new \InvalidArgumentException('II_TWSE_BYTES');
        $data=json_decode($raw,true,24,JSON_THROW_ON_ERROR);
        if (!is_array($data)||!array_is_list($data)||!count($data)||count($data)>5000) throw new \InvalidArgumentException('II_TWSE_SCHEMA');
        $rows=[];$seen=[];$date=null;$excluded=0;
        $today=new \DateTimeImmutable('today',new \DateTimeZone('Asia/Taipei'));
        foreach($data as $item){
            if(!is_array($item)||!is_string($item['Date']??null)||!is_string($item['Code']??null)) throw new \InvalidArgumentException('II_TWSE_SCHEMA');
            $d=$item['Date'];
            if(preg_match('/^([0-9]{3})([0-9]{2})([0-9]{2})$/D',$d,$m)) $d=sprintf('%04d-%s-%s',(int)$m[1]+1911,$m[2],$m[3]);
            elseif(preg_match('/^[0-9]{8}$/D',$d)) $d=substr($d,0,4).'-'.substr($d,4,2).'-'.substr($d,6,2);
            $parsed=\DateTimeImmutable::createFromFormat('!Y-m-d',$d,new \DateTimeZone('Asia/Taipei'));
            if(!$parsed||$parsed->format('Y-m-d')!==$d||$parsed>$today||($date!==null&&$date!==$d)) throw new \InvalidArgumentException('II_TWSE_DATE');
            $date=$d;
            $code=$item['Code'];
            if(!preg_match('/^[0-9A-Z]{4,12}$/D',$code)||isset($seen[$code])) throw new \InvalidArgumentException('II_TWSE_CODE');
            $seen[$code]=true;
            $v=[];
            foreach(['OpeningPrice','HighestPrice','LowestPrice','ClosingPrice','TradeVolume'] as $k){
                $n=$item[$k]??null;
                if(!is_string($n)&&!is_int($n)&&!is_float($n)) break;
                $n=str_replace(',','',(string)$n);
                if(!is_numeric($n)||!is_finite((float)$n)||(float)$n<0||(float)$n>1e15) break;
                $v[]=(float)$n;
            }
            if(count($v)!==5||min(array_slice($v,0,4))<=0||$v[1]<max($v[0],$v[2],$v[3])||$v[2]>min($v[0],$v[3])||floor($v[4])!==$v[4]){$excluded++;continue;}
            $rows[]=['identity'=>$code.'@XTAI','name'=>(string)($item['Name']??$code),'date'=>$date,'open'=>$v[0],'high'=>$v[1],'low'=>$v[2],'close'=>$v[3],'volume'=>$v[4],'currency'=>'TWD'];
        }
        if(!$rows) throw new \InvalidArgumentException('II_TWSE_NO_VALID_ROWS');
        return ['date'=>$date,'age_days'=>(int)$today->diff($parsed)->days,'rows'=>$rows,'excluded'=>$excluded,
            'source_rows'=>count($data),'source_sha256'=>hash('sha256',$raw),'raw'=>$raw,'source_url'=>self::URL,
            'rights_reference'=>self::RIGHTS,'price_basis'=>'SOURCE_REPORTED_UNVERIFIED','calendar_verified'=>false,'trading_authorized'=>false];
    }
}
