<?php
namespace App\Http\Controllers;

use App\Services\GlobalCatalogWarehouse;
use App\Services\IdxDailyEvidenceWarehouse;
use App\Services\IssuerCountryContext;
use App\Services\UnifiedHistoricalMarketData;
use App\Services\TwseIncomeEvidence;
use App\Services\TwseBalanceEvidence;
use App\Services\TwseMonthlyRevenueEvidence;
use Illuminate\Http\Request;

/** Owner-local discovery and evidence, never a recommendation or market quote. */
final class InvestorJourneyController extends Controller
{
    public function index(Request $request, GlobalCatalogWarehouse $catalog)
    {
        $owner=(int)$request->user()->id;
        abort_unless(in_array($request->ip(),['127.0.0.1','::1'],true)
            && in_array(strtolower($request->getHost()),['localhost','127.0.0.1','::1'],true)
            && app(IdxDailyEvidenceWarehouse::class)->isOwner($owner),403);
        $input=$request->validate([
            'q'=>['nullable','string','max:128'],
            'country_basis'=>['nullable','in:headquarters,domicile,listing'],
            'country'=>['nullable','string','max:7'],
            'page'=>['nullable','integer','min:1','max:1000'],
            'identity'=>['nullable','string','max:64'],
        ]);
        $q=trim($input['q']??'');$basis=$input['country_basis']??'headquarters';
        $country=$input['country']??'ALL';$page=(int)($input['page']??1);
        abort_unless(IssuerCountryContext::validFilter($basis,$country)&&strlen($q)<=128&&preg_match('//u',$q),422);
        $result=null;$detail=null;$errors=[];
        try{$result=$catalog->countrySearch($owner,$q,$basis,$country,$page);}
        catch(\Throwable){$errors[]='Katalog lokal perlu diperiksa. Pencarian belum dapat dilakukan.';}
        $selected=$input['identity']??null;
        if($result!==null&&$selected!==null){
            $row=collect($result['rows'])->firstWhere('identity',$selected);
            abort_unless(is_array($row),422);
            $detail=['candidate'=>$row,'history'=>null,'fundamentals'=>[],'economic'=>null,'errors'=>[],
                'decision'=>'ABSTAIN','expected_net_return'=>null,'predictive_admitted'=>false,'trading_authorized'=>false];
            try{$detail['economic']=app(\App\Services\InvestorEconomicContext::class)->inspect($owner,$row['country_context']);}catch(\Throwable){$detail['errors'][]='Konteks ekonomi lokal belum dapat diperiksa.';}
            // Read only one selected instrument, not the entire candidate universe.
            // Exclusive local UTC cutoff; not a claim of original publication vintage.
            $today=new \DateTimeImmutable('today',new \DateTimeZone('UTC'));
            if(preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$selected)){
                try{
                    $h=app(UnifiedHistoricalMarketData::class)->read($owner,$selected,$today->modify('-120 days')->format('Y-m-d'),$today->modify('-1 day')->format('Y-m-d'),$today->format('Y-m-d'));
                    $detail['history']=['from'=>$h['from'],'to'=>$h['to'],'as_of'=>$h['as_of'],'status'=>$h['status'],'source_errors'=>array_keys($h['source_errors']),'series'=>array_map(function($s){
                        $last=$s['rows'][array_key_last($s['rows'])];
                        return array_intersect_key($s,array_flip(['source','price_basis','currency','integrity','locally_observed_at','observations','first_date','last_date']))+['close'=>$last['close'],'last_source_sha256'=>$last['source_sha256']];
                    },$h['series'])];
                }catch(\Throwable){$detail['errors'][]='Riwayat harga belum dapat diperiksa.';}
            }else $detail['errors'][]='Identitas kandidat belum didukung oleh pembaca riwayat terpadu.';
            if(preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$selected)){
                foreach(['Laba rugi'=>TwseIncomeEvidence::class,'Neraca'=>TwseBalanceEvidence::class,'Pendapatan bulanan'=>TwseMonthlyRevenueEvidence::class] as $label=>$service){
                    try{
                        $r=app($service)->inspect($owner,$selected);
                        $detail['fundamentals'][$label]=array_intersect_key($r,array_flip(['status','row','source_sha256','source_url','locally_observed_at']));
                    }catch(\Throwable){$detail['fundamentals'][$label]=['status'=>'REVIEW_REQUIRED'];}
                }
            }
        }
        return response()->view('ii.investor',[
            'q'=>$q,'basis'=>$basis,'country'=>$country,'page'=>$page,'result'=>$result,'detail'=>$detail,'errors'=>$errors,
            'countryLabels'=>IssuerCountryContext::LABELS,'basisLabels'=>IssuerCountryContext::BASIS,
        ])->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }
}
