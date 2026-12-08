<?php
namespace App\Services;

/** Reviewed public factual amounts, not a raw provider archive or complete
 * action package. Common shares only; never mix ADS amounts/dates. */
final class TaiwanIssuerDividendEvidence
{
    public function inspect(string $identity,string $from,string $to,array $rows):array
    {
        if($identity!=='2330@XTAI'||!UnifiedHistoricalMarketData::date($from)||!UnifiedHistoricalMarketData::date($to)||$from>$to)
            throw new \InvalidArgumentException('II_ISSUER_DIVIDEND_SCOPE');
        $raw=file_get_contents(resource_path('data/tsmc-reviewed-dividend-facts-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!=='II_TSMC_REVIEWED_COMMON_SHARE_DIVIDEND_FACTS_V1'||$m['identity']!==$identity||
            $m['currency']!=='TWD'||count($m['rows'])!==11||!UnifiedHistoricalMarketData::date($m['reviewed_on']))
            throw new \RuntimeException('II_ISSUER_DIVIDEND_MANIFEST');
        $base=['status'=>'NOT_YET_REVIEWED','source_url'=>$m['source_url'],'reviewed_on'=>$m['reviewed_on'],
            'manifest_sha256'=>hash('sha256',$raw),'scope'=>$m['scope'],'events'=>[],'known_event_dates'=>[],
            'full_action_coverage_verified'=>false,'price_basis_verified'=>false,'payment_verified'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
        if(now('UTC')->toDateString()<$m['reviewed_on'])return $base;
        $prices=array_column($rows,null,'date');$previous='';$events=[];
        foreach($m['rows'] as $v){
            $day=$v['ex_date'];
            if(!UnifiedHistoricalMarketData::date($day)||$day<=$previous||
                !is_numeric($v['stock_shares_per_old'])||!is_finite((float)$v['stock_shares_per_old'])||$v['stock_shares_per_old']<0||
                !is_numeric($v['cash_per_old'])||!is_finite((float)$v['cash_per_old'])||$v['cash_per_old']<0||
                ($v['stock_shares_per_old']==0&&$v['cash_per_old']==0))throw new \RuntimeException('II_ISSUER_DIVIDEND_FACT');
            $previous=$day;
            if($day<$from||$day>$to)continue;
            $events[]=$v+['new_per_old'=>1+$v['stock_shares_per_old'],'currency'=>'TWD',
                'price_on_ex_date_present'=>isset($prices[$day]),'price_source_sha256'=>$prices[$day]['source_sha256']??null,
                'status'=>'ISSUER_REPORTED_DISTRIBUTION_NOT_ALL_ACTIONS_VERIFIED'];
        }
        return array_replace($base,['status'=>$events?'REVIEWED_ISSUER_EVENTS':'NO_REVIEWED_EVENT_IN_RANGE_NOT_ZERO_DISTRIBUTION',
            'events'=>$events,'known_event_dates'=>array_column($events,'ex_date')]);
    }
}
