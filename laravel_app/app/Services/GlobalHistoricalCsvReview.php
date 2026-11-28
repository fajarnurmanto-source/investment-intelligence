<?php

namespace App\Services;

final class GlobalHistoricalCsvReview
{
    public const COMMIT='b5e00aa18a11c26c73a18cc254c951da7c7ac431';
    public const BLOB='fb30883763314b760104db77086bb4668c14e4f0';
    public const URL='https://github.com/getdata-finance/spx500-1d-ohlcv-index-historical-data/blob/'.self::COMMIT.'/SPX500_1d.csv';

    public function review(string $raw): array
    {
        if(strlen($raw)!==54672 || !hash_equals(self::BLOB,IdxHistoricalSnapshotSource::gitBlobHash($raw))) {
            throw new \InvalidArgumentException('II_GLOBAL_HISTORY_INTEGRITY_REJECTED');
        }
        $result=self::normalize($raw);
        $rows=$result['rows'];
        if(count($rows)!==732 || $rows[0]['date']!=='2024-05-20' || $rows[731]['date']!=='2026-09-25'
            || $result['weekend_rows']!==122 || $result['fractional_volume_rows']!==200) {
            throw new \InvalidArgumentException('II_GLOBAL_HISTORY_COVERAGE_REJECTED');
        }
        $insight=app(SignalInsightService::class)->insight([
            'ticker'=>'SPX500','kind'=>'user_supplied','source_name'=>'GetData SPX500 labelled specimen',
            'source_url'=>self::URL,'imported_at'=>now('UTC')->toIso8601String(),
            'rows'=>array_slice($rows,-250),
        ]);
        foreach(['price'=>7745.24,'sma20'=>7675.454,'sma50'=>7683.5046,'rsi14'=>59.18,'atr14_pct'=>0.91] as $key=>$expected) {
            if(abs($insight[$key]-$expected)>0.000001) {
                throw new \RuntimeException('II_GLOBAL_HISTORY_REFERENCE_MISMATCH');
            }
        }
        if($insight['rows']!==250 || $insight['last_date']!=='2026-09-25' || $insight['decision']!=='HOLD' || $insight['trading_authorized']) {
            throw new \RuntimeException('II_GLOBAL_HISTORY_RESEARCH_BOUNDARY');
        }
        return ['identity'=>'SPX500_SOURCE_LABEL_ONLY','asset_type'=>'INDEX_LABELED_SERIES',
            'source_commit'=>self::COMMIT,'source_blob'=>self::BLOB,'source_sha256'=>hash('sha256',$raw),
            'source_rows'=>count($rows),'weekend_rows'=>$result['weekend_rows'],
            'fractional_volume_rows'=>$result['fractional_volume_rows'],'volume_unit'=>'UNKNOWN',
            'calendar_verified'=>false,'identity_verified'=>false,'reference_parity'=>true,
            'observation_basis'=>'SOURCE_UTC_DATE_NOT_EXCHANGE_SESSION',
            'insight'=>$insight,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    public static function normalize(string $raw): array
    {
        if($raw==='' || strlen($raw)>2097152) {
            throw new \InvalidArgumentException('II_GLOBAL_HISTORY_SIZE_REJECTED');
        }
        $stream=fopen('php://memory','w+b');
        try {
            fwrite($stream,$raw);
            rewind($stream);
            if(fgetcsv($stream,0,',','"','')!==['datetime','open','high','low','close','volume']) {
                throw new \InvalidArgumentException('II_GLOBAL_HISTORY_HEADER_REJECTED');
            }
            $rows=[];$previous='';$weekends=0;$fractional=0;
            while(($line=fgetcsv($stream,0,',','"',''))!==false) {
                if(count($line)!==6 || count($rows)>=10000 || !preg_match('/^\d{4}-\d{2}-\d{2}T00:00:00\+00:00$/D',$line[0])) {
                    throw new \InvalidArgumentException('II_GLOBAL_HISTORY_ROW_REJECTED');
                }
                $date=substr($line[0],0,10);
                $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
                if(!$d || $d->format('Y-m-d')!==$date || $date<=$previous || $date>=gmdate('Y-m-d')) {
                    throw new \InvalidArgumentException('II_GLOBAL_HISTORY_DATE_REJECTED');
                }
                $previous=$date;
                foreach(array_slice($line,1) as $v) {
                    if(!is_numeric($v)||!is_finite((float)$v)||abs((float)$v)>1e15) {
                        throw new \InvalidArgumentException('II_GLOBAL_HISTORY_NUMBER_REJECTED');
                    }
                }
                [$open,$high,$low,$close,$volume]=array_map('floatval',array_slice($line,1));
                if(min($open,$high,$low,$close)<=0 || $high<max($open,$close,$low) || $low>min($open,$close) || $volume<0) {
                    throw new \InvalidArgumentException('II_GLOBAL_HISTORY_OHLCV_REJECTED');
                }
                $weekends+=(int)((int)$d->format('N')>=6);
                $fractional+=(int)(floor($volume)!==$volume);
                $rows[]=compact('date','open','high','low','close','volume')+['source_datetime'=>$line[0]];
            }
            return ['rows'=>$rows,'weekend_rows'=>$weekends,'fractional_volume_rows'=>$fractional];
        } finally {
            fclose($stream);
        }
    }
}
