<?php
namespace App\Services;

use Illuminate\Support\Facades\DB;

/** Current contextual evidence for a selected candidate, not a PIT feature or causal link. */
final class InvestorEconomicContext
{
    public function inspect(int $owner,array $countryContext):array
    {
        if(!app(IdxDailyEvidenceWarehouse::class)->isOwner($owner))throw new \InvalidArgumentException('II_INVESTOR_CONTEXT_OWNER');
        $hq=$countryContext['headquarters_country']??null;
        $domicile=$countryContext['domicile_country']??null;
        $listing=$countryContext['listing_country']??null;
        $country=$hq??null;
        $sources=[];$errors=[];
        foreach(EconomicEventWarehouse::SOURCES as $provider=>$spec){
            // Bound each source independently, including duplicates/revisions.
            // Exact local version/hash validation is delegated to the existing resolver.
            try{
                $keys=DB::table('ii_economic_event_versions')->where(['user_id'=>$owner,'provider'=>$provider])
                    ->select('event_key')->selectRaw('MAX(published_at) as last_publication')
                    ->groupBy('event_key')->orderByDesc('last_publication')->orderBy('event_key')->limit(5)->pluck('event_key');
                $events=[];
                foreach($keys as $key){
                    $r=app(EconomicEventImpact::class)->notice($owner,$provider,$key);
                    if(!$r)continue;
                    $events[]=array_intersect_key($r,array_flip(['subject','title','published_at','observed_at','sha256','source_url','author','publisher','rights_reference','usage_scope']));
                }
                $jurisdiction=$provider===EconomicEventWarehouse::INDEPENDENT?null:'US';
                $sources[]=['provider'=>$provider,'jurisdiction'=>$jurisdiction,
                    'scope'=>$jurisdiction!==null&&$country===$jurisdiction?'HEADQUARTERS_CONTEXT_ONLY':'INTERNATIONAL_CONTEXT_ONLY',
                    'events'=>$events,'issuer_link_verified'=>false];
            }catch(\Throwable){$errors[]=$provider;}
        }
        $crossAsset=null;
        try{$crossAsset=app(UnifiedHistoricalMarketData::class)->crossAssetOverview($owner,now('UTC')->toDateString(),$countryContext);}
        catch(\Throwable){$errors[]='CROSS_ASSET_CONTEXT';}
        return ['headquarters_country'=>$hq,'domicile_country'=>$domicile,'listing_country'=>$listing,
            'operating_exposure_verified'=>false,'country_sources'=>$country?IssuerCountryContext::macroContext($country):null,
            'sources'=>$sources,'source_errors'=>$errors,'cross_asset'=>$crossAsset,'mode'=>'CURRENT_CONTEXT_ONLY',
            'issuer_link_verified'=>false,'causal_impact_verified'=>false,'predictive_admitted'=>false,'requests'=>0];
    }
}
