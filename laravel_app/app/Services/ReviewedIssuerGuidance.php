<?php
namespace App\Services;

/** Selected ex-ante issuer ranges and first reviewed actuals. No claim
 * of complete revisions, analyst consensus, forecast skill or admission. */
final class ReviewedIssuerGuidance
{
    public const METHOD='II_REVIEWED_TSMC_GUIDANCE_V1';
    public function at(string $anchor):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2010-12-31')
            throw new \InvalidArgumentException('II_GUIDANCE_ANCHOR');
        $raw=file_get_contents(resource_path('data/reviewed-tsmc-revenue-guidance-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!==self::METHOD||$m['identity']!=='2330@XTAI'||$m['metric']!=='CONSOLIDATED_REVENUE_TWD_MILLION'||
            count($m['guidance'])!==4||count($m['actuals'])!==3||!UnifiedHistoricalMarketData::date($m['reviewed_on']))
            throw new \RuntimeException('II_GUIDANCE_MANIFEST');
        $out=[];$seen=[];$actuals=[];$reviewed=now('UTC')->toDateString()>=$m['reviewed_on'];
        foreach(['actuals','guidance'] as $family)foreach($m[$family] as $r){
            if(!in_array($r['period_end'],['2009-03-31','2009-06-30','2009-12-31'],true)||
                !UnifiedHistoricalMarketData::date($r['published_on'])||
                !preg_match('#^https://pr\.tsmc\.com/english/news/[0-9]+$#D',$r['source_url']))
                throw new \RuntimeException('II_GUIDANCE_FACT');
            $key=$family.':'.$r['period_end'].':'.$r['published_on'];
            if(isset($seen[$key]))throw new \RuntimeException('II_GUIDANCE_DUPLICATE');$seen[$key]=true;
            if($family==='actuals'){
                if(!is_int($r['value'])||$r['value']<=0||$r['published_on']<=$r['period_end']||isset($actuals[$r['period_end']]))
                    throw new \RuntimeException('II_GUIDANCE_ACTUAL');
                $actuals[$r['period_end']]=$r;
            }else{
                if(!is_int($r['low'])||!is_int($r['high'])||$r['low']<=0||$r['high']<$r['low']||
                    $r['published_on']>$r['period_end']||!isset($actuals[$r['period_end']])||
                    $r['published_on']>=$actuals[$r['period_end']]['published_on'])
                    throw new \RuntimeException('II_GUIDANCE_RANGE');
                // Exclude the whole issuer-local publication date.
                if($reviewed&&$r['published_on']<$anchor)$out[$r['period_end']][]=$r;
            }
        }
        ksort($out,SORT_STRING);$periods=[];
        foreach($out as $period=>$versions){
            usort($versions,fn($a,$b)=>strcmp($a['published_on'],$b['published_on']));
            $first=$versions[0];$latest=$versions[array_key_last($versions)];
            $mid=($latest['low']+$latest['high'])/2;
            $a=$actuals[$period];$a=$a['published_on']<$anchor?$a:null;
            $periods[$period]=['versions'=>$versions,'latest_reviewed'=>$latest,
                'midpoint'=>$mid,'midpoint_revision'=>count($versions)>1?$mid-($first['low']+$first['high'])/2:null,
                'actual'=>$a,'actual_minus_midpoint'=>$a?$a['value']-$mid:null,
                'actual_vs_range'=>$a?($a['value']>$latest['high']?'ABOVE':($a['value']<$latest['low']?'BELOW':'WITHIN')):null];
        }
        return ['status'=>$periods?'REVIEWED_ISSUER_GUIDANCE_CONTEXT':'NO_REVIEWED_GUIDANCE_BEFORE_CUTOFF',
            'anchor'=>$anchor,'manifest_sha256'=>hash('sha256',$raw),'reviewed_on'=>$m['reviewed_on'],
            'identity'=>$m['identity'],'metric'=>$m['metric'],'periods'=>$periods,'scope'=>$m['scope'],
            'market_consensus'=>null,'consensus_surprise'=>null,'guidance_history_complete'=>false,
            'original_publication_vintage_verified'=>false,'model_training_admitted'=>false,
            'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
