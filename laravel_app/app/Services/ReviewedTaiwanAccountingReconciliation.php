<?php
namespace App\Services;

/** Consolidation, reporting standard, period and income attribution are
 * separate dimensions. Never silently divide parent earnings by a
 * different revenue scope or substitute a later filing into 2009. */
final class ReviewedTaiwanAccountingReconciliation
{
    public const METHOD='II_REVIEWED_TAIWAN_ANNUAL_RECONCILIATION_V1';
    public function at(string $anchor):array{
        if(!UnifiedHistoricalMarketData::date($anchor)||$anchor<'2009-01-01'||$anchor>'2010-12-31')
            throw new \InvalidArgumentException('II_ACCOUNTING_RECONCILIATION_ANCHOR');
        $raw=file_get_contents(resource_path('data/reviewed-taiwan-annual-reconciliation-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!==self::METHOD||count($m['rows'])!==2||count($m['quarter_basis_evidence'])!==2||
            !UnifiedHistoricalMarketData::date($m['reviewed_on']))throw new \RuntimeException('II_ACCOUNTING_RECONCILIATION_MANIFEST');
        $cutoff=new \DateTimeImmutable($anchor.' 00:00:00',new \DateTimeZone('Asia/Taipei'));
        $rows=[];$seen=[];
        foreach($m['rows'] as $v){
            if(!in_array($v['identity'],['2330@XTAI','2303@XTAI'],true)||isset($seen[$v['identity']])||
                $v['period_end']!=='2009-12-31'||!UnifiedHistoricalMarketData::date($v['release_date'])||
                $v['release_date']<=$v['period_end']||$v['basis']!=='CONSOLIDATED'||
                !in_array($v['source_timezone'],['Asia/Taipei','America/New_York'],true)||
                !in_array($v['accounting_standard'],['ROC_GAAP','NOT_EXPLICIT_IN_REVIEWED_RELEASE'],true)||
                !preg_match('#^https://(?:pr\.tsmc\.com|www\.sec\.gov)/#D',$v['source_url']))
                throw new \RuntimeException('II_ACCOUNTING_RECONCILIATION_FACT');
            $seen[$v['identity']]=true;
            foreach(['revenue_twd_million','parent_income_twd_million','reported_net_income_twd_million','total_group_income_twd_million'] as $k)
                if($v[$k]!==null&&(!is_numeric($v[$k])||!is_finite((float)$v[$k])))throw new \RuntimeException('II_ACCOUNTING_RECONCILIATION_VALUE');
            if($v['revenue_twd_million']<=0)throw new \RuntimeException('II_ACCOUNTING_RECONCILIATION_VALUE');
            $available=(new \DateTimeImmutable($v['release_date'].' 00:00:00',new \DateTimeZone($v['source_timezone'])))->modify('+1 day');
            if(now('UTC')->toDateString()<$m['reviewed_on']||$available>$cutoff)continue;
            $rows[$v['identity']]=$v+['conservative_available_at_taipei'=>$available->setTimezone(new \DateTimeZone('Asia/Taipei'))->format('Y-m-d H:i:s')];
        }
        $pair=count($rows)===2;
        // No common earnings margin: reported net income attribution is
        // not verified on both sides, and common accounting policies are not verified.
        return ['status'=>$pair?'SAME_FISCAL_PERIOD_CONSOLIDATION_ONLY':'MISSING_ELIGIBLE_ANNUAL_PAIR',
            'anchor'=>$anchor,'manifest_sha256'=>hash('sha256',$raw),'reviewed_on'=>$m['reviewed_on'],'records'=>$rows,
            'same_period_consolidation_currency'=>$pair,'same_accounting_standard_verified'=>false,
            'same_income_attribution_verified'=>false,'comparative_net_margin_pct'=>null,
            'quarter_basis_review'=>['status'=>'HOLD_DIFFERENT_CONSOLIDATION_SCOPE','reviewed_facts'=>$m['quarter_basis_evidence'],
                'scope'=>'RETROSPECTIVE_EVIDENCE_DIAGNOSTIC_NOT_ANCHOR_AVAILABLE_FEATURES'],
            'original_publication_vintage_verified'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,
            'trading_authorized'=>false,'requests'=>0];
    }
}
