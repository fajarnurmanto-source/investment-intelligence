<?php

namespace App\Services;

final class GlobalEquityHistoryReview
{
    public function review(string $identity, string $raw, bool $includeChart = false, bool $includeRows = false): array
    {
        $manifest=json_decode(file_get_contents(resource_path('data/global-equity-history-pilot.json')),true,32,JSON_THROW_ON_ERROR);
        $spec=null;
        foreach($manifest['series'] as $item) {
            if($item['id']===$identity) $spec=$item;
        }
        if(!$spec || strlen($raw)>2097152 || !hash_equals($spec['blob'],IdxHistoricalSnapshotSource::gitBlobHash($raw))) {
            throw new \InvalidArgumentException('II_EQUITY_HISTORY_INTEGRITY');
        }
        $result=self::normalize($raw,$spec);
        $rows=$result['rows'];
        if(count($rows)!==$spec['count'] || $rows[0]['date']!==$spec['first'] || $rows[array_key_last($rows)]['date']!==$spec['last']
            || $result['precision_rows']!==$spec['bad'] || $result['weekend_rows']!==$spec['weekends']) {
            throw new \RuntimeException('II_EQUITY_HISTORY_COVERAGE');
        }
        $url='https://github.com/AndyLongest/HistoricalIndexPrices/blob/'.$manifest['source_commit'].'/data/'.$spec['path'].'/prices_daily.csv';
        $insight=app(SignalInsightService::class)->insight([
            'ticker'=>$identity,'kind'=>'user_supplied','source_name'=>'HistoricalIndexPrices research archive',
            'source_url'=>$url,'imported_at'=>now('UTC')->toIso8601String(),
            'currency'=>$spec['cur'],'price_adjustment'=>$spec['basis']==='split_and_dividend_adjusted'?'adjusted':'unknown',
            'metadata_provenance'=>'USER_DECLARED_UNVERIFIED','rows'=>array_slice($rows,-250),
        ]);
        if(abs($insight['price']-round($spec['price'],4))>0.000001 || abs($insight['sma20']-round($spec['sma20'],4))>0.000001
            || $insight['decision']!=='HOLD' || $insight['trading_authorized']) {
            throw new \RuntimeException('II_EQUITY_HISTORY_PARITY');
        }
        if (!$includeRows) unset($result['rows']);
        if ($includeChart) {
            // Moving averages include observations before the displayed window.
            $chart=[]; $sum20=0.0; $sum50=0.0;
            foreach ($rows as $i=>$row) {
                $sum20+=$row['close']; $sum50+=$row['close'];
                if ($i>=20) $sum20-=$rows[$i-20]['close'];
                if ($i>=50) $sum50-=$rows[$i-50]['close'];
                if ($i>=count($rows)-250) {
                    $chart[]=['date'=>$row['date'],'open'=>$row['open'],'high'=>$row['high'],'low'=>$row['low'],'close'=>$row['close'],'volume'=>$row['volume'],
                        'sma20'=>$i>=19?$sum20/20:null,'sma50'=>$i>=49?$sum50/50:null];
                }
            }
            $returns=[];
            for ($i=count($rows)-20;$i<count($rows);$i++) {
                $returns[]=log($rows[$i]['close']/$rows[$i-1]['close']);
            }
            $mean=array_sum($returns)/count($returns);
            $variance=array_sum(array_map(fn($v)=>($v-$mean)**2,$returns))/(count($returns)-1);
            $result['chart']=$chart;
            $result['volatility20_pct']=round(sqrt($variance)*100,4);
        }
        return $result+['identity'=>$identity,'source_symbol'=>$spec['sym'],'currency'=>$spec['cur'],'source_price_basis'=>$spec['basis'],
            'source_rows'=>count($rows),'source_commit'=>$manifest['source_commit'],'source_blob'=>$spec['blob'],'source_sha256'=>hash('sha256',$raw),
            'calendar_verified'=>false,'identity_verified'=>false,'continuous_listing_history'=>false,'volume_unit'=>'UNKNOWN',
            'insight'=>$insight,'stored'=>false,'admitted'=>false,'trading_authorized'=>false];
    }

    public static function normalize(string $raw,array $spec): array
    {
        if($raw==='' || strlen($raw)>2097152 || !preg_match('//u',$raw)) throw new \InvalidArgumentException('II_EQUITY_HISTORY_BYTES');
        $fp=fopen('php://memory','w+b');
        try {
            fwrite($fp,$raw);rewind($fp);
            if(fgetcsv($fp,0,',','"','')!==explode(',','date,symbol,open,high,low,close,volume,amount,vwap,currency,price_basis,adjustment_factor,normalized_adj_close,source,has_ohlcv,quality_flag')) {
                throw new \InvalidArgumentException('II_EQUITY_HISTORY_HEADER');
            }
            $rows=[];$prev='';$precision=0;$weekends=0;$zero=0;
            while(($a=fgetcsv($fp,0,',','"',''))!==false) {
                if(count($a)!==16 || count($rows)>=10000 || $a[1]!==$spec['sym'] || $a[9]!==$spec['cur'] || $a[10]!==$spec['basis']
                    || !in_array($a[13],$spec['sources'],true) || strtolower($a[14])!=='true' || $a[15]!=='') {
                    throw new \InvalidArgumentException('II_EQUITY_HISTORY_ROW');
                }
                $date=$a[0];
                $d=\DateTimeImmutable::createFromFormat('!Y-m-d',$date,new \DateTimeZone('UTC'));
                if(!$d || $d->format('Y-m-d')!==$date || $date<=$prev || $date>=gmdate('Y-m-d')) throw new \InvalidArgumentException('II_EQUITY_HISTORY_DATE');
                $prev=$date;
                foreach(array_slice($a,2,5) as $v) {
                    if(!is_numeric($v) || !is_finite((float)$v) || abs((float)$v)>1e15) throw new \InvalidArgumentException('II_EQUITY_HISTORY_NUMBER');
                }
                [$open,$high,$low,$close,$volume]=array_map('floatval',array_slice($a,2,5));
                if(min($open,$high,$low,$close)<=0 || $volume<0) throw new \InvalidArgumentException('II_EQUITY_HISTORY_OHLCV');
                $gap=max(0,max($open,$low,$close)-$high,$low-min($open,$close));
                $tolerance=max($open,$high,$low,$close)*1e-12;
                if($gap>$tolerance) throw new \InvalidArgumentException('II_EQUITY_HISTORY_OHLCV');
                $precision+=(int)($gap>0);
                $weekends+=(int)((int)$d->format('N')>=6);
                $zero+=(int)($volume===0.0);
                $rows[]=compact('date','open','high','low','close','volume');
            }
            if(!$rows) throw new \InvalidArgumentException('II_EQUITY_HISTORY_EMPTY');
            return ['rows'=>$rows,'precision_rows'=>$precision,'weekend_rows'=>$weekends,'zero_volume_rows'=>$zero];
        } finally {fclose($fp);}
    }
}
