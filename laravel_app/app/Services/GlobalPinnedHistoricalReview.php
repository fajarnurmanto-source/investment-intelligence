<?php

namespace App\Services;

/** Exact historical specimen, not a live feed or a grant of upstream data rights. */
final class GlobalPinnedHistoricalReview
{
    public const COMMIT='0c447c47b757ad74edecab31f0d72f849d2e67c2';
    public const BLOB='7b1bab3953bb5cdf47e84de1048ca04b0c991987';
    public const URL='https://github.com/plotly/datasets/blob/'.self::COMMIT.'/finance-charts-apple.csv';

    public function review(string $raw, bool $confirmed): array
    {
        if (!$confirmed || strlen($raw)!==60220
            || !hash_equals(self::BLOB,IdxHistoricalSnapshotSource::gitBlobHash($raw))) {
            throw new \InvalidArgumentException('II_GLOBAL_PINNED_SPECIMEN_REJECTED');
        }
        $rows=self::normalize($raw);
        $document=[
            'ticker'=>'AAPL','kind'=>'user_supplied','source_name'=>'Plotly historical specimen',
            'source_url'=>self::URL,'imported_at'=>now('UTC')->toIso8601String(),
            'rows'=>array_slice($rows,-250),'currency'=>'USD','session_timezone'=>'America/New_York',
            'price_adjustment'=>'unknown','metadata_provenance'=>'USER_DECLARED_UNVERIFIED',
        ];
        $insight=app(SignalInsightService::class)->insight($document);
        if (!$insight['stale'] || $insight['decision']!=='HOLD' || $insight['trading_authorized']) {
            throw new \RuntimeException('II_GLOBAL_PINNED_RESEARCH_BOUNDARY');
        }
        return ['identity'=>'AAPL@XNAS','source_commit'=>self::COMMIT,'source_blob'=>self::BLOB,
            'source_sha256'=>hash('sha256',$raw),'source_rows'=>count($rows),'insight'=>$insight,
            'reference_parity'=>self::referenceParity($insight),
            'rights_established'=>false,'identity_verified'=>false,'calendar_verified'=>false,
            'stored'=>false,'admitted'=>false,'fresh_acquisition'=>false,'trading_authorized'=>false];
    }

    private static function referenceParity(array $insight): bool
    {
        $reference=['rows'=>250,'last_date'=>'2017-02-16','price'=>135.35,
            'sma20'=>127.6365,'sma50'=>120.9576,'rsi14'=>91.98,'atr14_pct'=>1.42];
        foreach ($reference as $field=>$expected) {
            $actual=$insight[$field]??null;
            if (is_float($expected) ? (!is_numeric($actual) || abs((float)$actual-$expected)>0.000001) : $actual!==$expected) {
                throw new \RuntimeException('II_GLOBAL_PINNED_REFERENCE_MISMATCH');
            }
        }
        return true;
    }

    public static function normalize(string $raw): array
    {
        if (strlen($raw)>1048576 || $raw==='') {
            throw new \InvalidArgumentException('II_GLOBAL_CSV_SIZE_INVALID');
        }
        $stream=fopen('php://memory','w+b');
        try {
            fwrite($stream,$raw);
            rewind($stream);
            $header=fgetcsv($stream,0,',','"','');
            if ($header!==['Date','AAPL.Open','AAPL.High','AAPL.Low','AAPL.Close','AAPL.Volume','AAPL.Adjusted','dn','mavg','up','direction']) {
                throw new \InvalidArgumentException('II_GLOBAL_CSV_HEADER_INVALID');
            }
            $rows=[];
            $previous='';
            while (($line=fgetcsv($stream,0,',','"',''))!==false) {
                if (count($line)!==11 || count($rows)>=506) {
                    throw new \InvalidArgumentException('II_GLOBAL_CSV_ROW_INVALID');
                }
                $date=$line[0];
                $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date);
                if (!$d || $d->format('Y-m-d')!==$date || $date<=$previous) {
                    throw new \InvalidArgumentException('II_GLOBAL_CSV_DATE_INVALID');
                }
                $previous=$date;
                foreach (array_slice($line,1,6) as $v) {
                    if (!is_numeric($v)||!is_finite((float)$v)) {
                        throw new \InvalidArgumentException('II_GLOBAL_CSV_NUMERIC_INVALID');
                    }
                }
                [$open,$high,$low,$close,$volume,$adjusted]=array_map('floatval',array_slice($line,1,6));
                if (min($open,$high,$low,$close,$adjusted)<=0 || $high<max($open,$close,$low)
                    || $low>min($open,$close) || $volume<0 || floor($volume)!==$volume) {
                    throw new \InvalidArgumentException('II_GLOBAL_CSV_OHLCV_INVALID');
                }
                // Never mix adjusted and raw fields.
                $rows[]=compact('date','open','high','low','close','volume');
            }
            if (count($rows)!==506 || $rows[0]['date']!=='2015-02-17' || $rows[505]['date']!=='2017-02-16') {
                throw new \InvalidArgumentException('II_GLOBAL_CSV_COVERAGE_INVALID');
            }
            return $rows;
        } finally {
            fclose($stream);
        }
    }
}
