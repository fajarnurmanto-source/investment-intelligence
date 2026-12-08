<?php
namespace App\Services;

/** Selected like-for-like annual reported metrics, not identical accounting
 * policies or an original 2009 PIT snapshot. Both filings observed later. */
final class ReviewedTaiwanSecAnnualPair
{
    public const METHOD='II_REVIEWED_TAIWAN_SEC_ANNUAL_PAIR_V1';
    public function at(string $anchor):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2010-12-31')
            throw new \InvalidArgumentException('II_SEC_ANNUAL_PAIR_ANCHOR');
        $raw=file_get_contents(resource_path('data/reviewed-taiwan-sec-annual-pair-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!==self::METHOD||$m['period_end']!=='2009-12-31'||$m['currency']!=='TWD'||
            $m['unit']!=='MILLION'||$m['basis']!=='CONSOLIDATED'||$m['standard']!=='ROC_GAAP'||
            count($m['rows'])!==2||!UnifiedHistoricalMarketData::date($m['reviewed_on']))
            throw new \RuntimeException('II_SEC_ANNUAL_PAIR_MANIFEST');
        $cutoff=new \DateTimeImmutable($anchor.' 00:00:00',new \DateTimeZone('Asia/Taipei'));
        $rows=[];$seen=[];
        foreach($m['rows'] as $r){
            $prefix=match($r['identity']){
                '2330@XTAI'=>'https://www.sec.gov/Archives/edgar/data/1046179/000095012310034985/',
                '2303@XTAI'=>'https://www.sec.gov/Archives/edgar/data/1033767/000119312510100488/',
                default=>throw new \RuntimeException('II_SEC_ANNUAL_PAIR_IDENTITY'),
            };
            if(isset($seen[$r['identity']])||!UnifiedHistoricalMarketData::date($r['filed_on'])||
                $r['filed_on']<=$m['period_end']||$r['filed_on']>$m['reviewed_on']||
                !str_starts_with($r['source_url'],$prefix)||!str_starts_with($r['filing_index_url'],$prefix))
                throw new \RuntimeException('II_SEC_ANNUAL_PAIR_FACT');
            $seen[$r['identity']]=true;
            foreach(['revenue','group_income','parent_income','minority_income'] as $k)
                if(!is_int($r[$k]))throw new \RuntimeException('II_SEC_ANNUAL_PAIR_VALUE');
            if($r['revenue']<=0||abs($r['group_income']-$r['parent_income']-$r['minority_income'])>1)
                throw new \RuntimeException('II_SEC_ANNUAL_PAIR_ATTRIBUTION');
            $available=(new \DateTimeImmutable($r['filed_on'].' 00:00:00',new \DateTimeZone('America/New_York')))->modify('+1 day');
            if(now('UTC')->toDateString()<$m['reviewed_on']||$available>$cutoff)continue;
            $rows[$r['identity']]=$r+['conservative_available_at_taipei'=>$available->setTimezone(new \DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s')];
        }
        $pair=count($rows)===2;$metrics=null;
        if($pair){
            $metrics=[];
            foreach($rows as $id=>$r)$metrics[$id]=[
                'group_net_income_to_consolidated_revenue_pct'=>100*$r['group_income']/$r['revenue'],
                'parent_attributable_income_to_consolidated_revenue_pct'=>100*$r['parent_income']/$r['revenue']];
        }
        return ['status'=>$pair?'REPORTED_ANNUAL_METRICS_RECONCILED':'WAIT_BOTH_FILED_REPORTS',
            'anchor'=>$anchor,'manifest_sha256'=>hash('sha256',$raw),'reviewed_on'=>$m['reviewed_on'],
            'period_end'=>$m['period_end'],'currency'=>$m['currency'],'unit'=>$m['unit'],'basis'=>$m['basis'],'standard'=>$m['standard'],
            'records'=>$rows,'same_reported_standard'=>$pair,'same_metric_attribution'=>$pair,
            'reported_ratios_pct'=>$metrics,'identical_accounting_policies_verified'=>false,
            'original_publication_vintage_verified'=>false,'historical_feature_admitted'=>false,
            'model_training_admitted'=>false,'predictive_admitted'=>false,'trading_authorized'=>false,'requests'=>0];
    }
}
