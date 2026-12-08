<?php
namespace App\Services;

/** A public archive is not necessarily a license. Retain discovery
 * metadata only; deliberately no forecasts, surprise or dispatch. */
final class HistoricalConsensusSourceReview
{
    public function inspect():array{
        $raw=file_get_contents(resource_path('data/reviewed-consensus-source-leads-2009-v1.json'));
        $m=json_decode($raw,true,16,JSON_THROW_ON_ERROR);
        if($m['contract']!=='II_REVIEWED_CONSENSUS_SOURCE_LEADS_V1'||count($m['rows'])!==2||
            !UnifiedHistoricalMarketData::date($m['reviewed_on']))throw new \RuntimeException('II_CONSENSUS_SOURCE_MANIFEST');
        $rows=[];
        foreach($m['rows'] as $v){
            if(!preg_match('/^2009-(09|10)$/D',$v['period'])||$v['instrument']!=='US_CPI_U_ALL_ITEMS_MOM_SA'||
                !UnifiedHistoricalMarketData::date($v['source_document_date'])||!UnifiedHistoricalMarketData::date($v['scheduled_release_date'])||
                $v['source_document_date']>=$v['scheduled_release_date']||
                !str_starts_with($v['source_url'],'https://fraser.stlouisfed.org/title/us-financial-data-5335/')||
                $v['rights_status']!=='HOLD_EXPLICIT_THIRD_PARTY_RESTRICTION'||$v['original_forecast_provider']!=='Thomson Reuters'||
                array_diff(array_keys($v),['period','instrument','source_document_date','scheduled_release_date','source_url','original_forecast_provider','rights_status']))
                throw new \RuntimeException('II_CONSENSUS_SOURCE_LEAD');
            if(now('UTC')->toDateString()>=$m['reviewed_on'])$rows[]=$v;
        }
        return ['status'=>$rows?'HOLD_FORECAST_DATA_RIGHTS':'NOT_YET_REVIEWED','manifest_sha256'=>hash('sha256',$raw),
            'reviewed_on'=>$m['reviewed_on'],'rights_reference'=>$m['rights_reference'],'source_leads'=>$rows,
            'forecast_values_imported'=>0,'eligible_consensus_count'=>0,'consensus_pct'=>null,'surprise_pp'=>null,
            'new_acquisition_authorized'=>false,'model_training_admitted'=>false,'predictive_admitted'=>false,
            'trading_authorized'=>false,'requests'=>0];
    }
}
