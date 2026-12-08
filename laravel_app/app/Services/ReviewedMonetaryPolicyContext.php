<?php
namespace App\Services;

/** Selected factual announcement extracts; never treat the Federal funds
 * effective monthly rate as the announced target range. Date-only release
 * must have fully elapsed in source timezone before a Taipei decision day. */
final class ReviewedMonetaryPolicyContext
{
    public const METHOD='II_REVIEWED_POLICY_CONTEXT_V1';
    public function at(string $anchor):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2009-12-31')
            throw new \InvalidArgumentException('II_POLICY_CONTEXT_ANCHOR');
        $raw=file_get_contents(resource_path('data/taiwan-reviewed-monetary-policy-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!=='II_REVIEWED_MONETARY_POLICY_2009_V1'||count($m['rows'])!==4||
            !UnifiedHistoricalMarketData::date($m['reviewed_on']))throw new \RuntimeException('II_POLICY_CONTEXT_MANIFEST');
        $out=[];$seen=[];$excluded=0;
        $taipei=new \DateTimeZone('Asia/Taipei');$cutoff=new \DateTimeImmutable($anchor.' 00:00:00',$taipei);
        foreach($m['rows'] as $r){
            $spec=match($r['authority']){
                'FED'=>['FED_FUNDS_TARGET_RANGE','America/New_York','https://www.federalreserve.gov/'],
                'CBC_TW'=>['DISCOUNT_RATE','Asia/Taipei','https://www.cbc.gov.tw/'],
                default=>throw new \RuntimeException('II_POLICY_CONTEXT_AUTHORITY'),
            };
            if($r['instrument']!==$spec[0]||$r['source_timezone']!==$spec[1]||!str_starts_with($r['source_url'],$spec[2])||
                !UnifiedHistoricalMarketData::date($r['release_date'])||$r['release_date']<'2009-01-01'||$r['release_date']>'2009-12-31'||
                $r['decision']!=='MAINTAIN'||!is_numeric($r['lower_pct'])||!is_numeric($r['upper_pct'])||
                !is_finite((float)$r['lower_pct'])||!is_finite((float)$r['upper_pct'])||$r['lower_pct']>$r['upper_pct']||
                ($r['authority']==='CBC_TW'&&$r['lower_pct']!=$r['upper_pct']))
                throw new \RuntimeException('II_POLICY_CONTEXT_FACT');
            $key=$r['authority'].':'.$r['release_date'];
            if(isset($seen[$key]))throw new \RuntimeException('II_POLICY_CONTEXT_DUPLICATE');$seen[$key]=true;
            // At the next midnight in the source timezone the entire
            // published calendar date has elapsed, without inventing an hour.
            $available=(new \DateTimeImmutable($r['release_date'].' 00:00:00',new \DateTimeZone($spec[1])))->modify('+1 day');
            if(now('UTC')->toDateString()<$m['reviewed_on']||$available>$cutoff){$excluded++;continue;}
            if(!isset($out[$r['authority']])||$out[$r['authority']]['release_date']<$r['release_date'])
                $out[$r['authority']]=$r+['conservative_date_only_available_at_taipei'=>$available->setTimezone($taipei)->format('Y-m-d H:i:s'),
                    'scope'=>'LAST_REVIEWED_DECISION_NOT_CERTIFIED_CURRENT_POLICY_STATE'];
        }
        ksort($out,SORT_STRING);
        return ['anchor'=>$anchor,'manifest_sha256'=>hash('sha256',$raw),'reviewed_on'=>$m['reviewed_on'],
            'records'=>array_values($out),'not_yet_available_or_reviewed'=>$excluded,
            'scope'=>'SELECTED_RECONSTRUCTED_ANNOUNCEMENT_CONTEXT_NOT_COMPLETE_POLICY_HISTORY',
            'publication_vintage_verified'=>false,'policy_history_complete'=>false,'model_training_admitted'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
