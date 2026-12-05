<?php
namespace App\Services;

use GuzzleHttp\Psr7\Request;

/** Local qualification against the compiled transport policy. No network or admission mutation. */
final class NewsCandidateQualification
{
    public function inspect(int $owner):array{
        $state=app(NewsSourceDiscovery::class)->status($owner);
        $continuity=app(EconomicEventContinuity::class)->status($owner);
        $feeds=array_column($continuity['feeds'],null,'provider');
        $known=[];
        foreach(EconomicEventWarehouse::SOURCES as $id=>$spec)$known[$spec[0]]=$id;
        $out=[];$counts=[];
        foreach($state['candidates'] as $candidate){
            $url=$candidate['url'];$provider=$known[$url]??null;
            $allowed=false;
            try{app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new Request('GET',$url));$allowed=true;}
            catch(\RuntimeException $e){if(!str_starts_with($e->getMessage(),'II_ZERO_COST_'))throw $e;}
            $feed=$provider===null?null:($feeds[$provider]??null);
            $decision=match(true){
                $candidate['kind']!=='RSS_LINK'=>'CATEGORY_NOT_FEED',
                $provider===null=>'HOLD_ENDPOINT_RIGHTS_AND_COST_REVIEW',
                !$allowed||$feed===null=>'HOLD_TRANSPORT_POLICY',
                $feed['cost_stop']=>'BLOCKED_COST',
                in_array($feed['last_run'],['ACCESS_DENIED','WAIT_QUOTA'],true)=>'HOLD_PROVIDER_RESTRICTION',
                !$feed['eligible_for_schedule']||$feed['stored_versions']<1=>'HOLD_REAL_DATA_QUALIFICATION',
                default=>'EXISTING_QUALIFIED_CONNECTOR'
            };
            $counts[$decision]=($counts[$decision]??0)+1;
            $out[]=$candidate+['decision'=>$decision,'existing_provider'=>$provider,
                'compiled_transport_allows'=>$allowed,'new_acquisition_authorized'=>false,
                'independent_publisher_verified'=>false];
        }
        ksort($counts,SORT_STRING);
        return ['status'=>$state['integrity']==='METADATA_HASH_VERIFIED'?'LOCAL_QUALIFICATION_COMPLETE':'HOLD_NO_DIRECTORY_EVIDENCE',
            'directory_observed_at'=>$state['observed_at'],'candidate_count'=>count($out),'decisions'=>$counts,'candidates'=>$out,
            'requests'=>0,'new_acquisition_authorized'=>false,'predictive_admitted'=>false,'trading_authorized'=>false];
    }
}
