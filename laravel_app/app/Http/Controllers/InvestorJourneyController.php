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
            'event'=>['nullable','string','max:170','regex:/^[A-Z0-9_]+:[a-f0-9]{64}:[a-f0-9]{64}$/D'],
            'price_source'=>['nullable','string','max:32'],
            'export'=>['nullable','in:dossier'],
            'buy_bps'=>['nullable','required_with:sell_bps,dividend_tax_pct','numeric','min:0','max:1000'],
            'sell_bps'=>['nullable','required_with:buy_bps,dividend_tax_pct','numeric','min:0','max:1000'],
            'dividend_tax_pct'=>['nullable','required_with:buy_bps,sell_bps','numeric','min:0','max:100'],
        ]);
        $saving=$request->isMethod('post');
        // Render invalid case forms in the same response, rather than relying
        // on session flash surviving a second request. Never save invalid input.
        $caseInput=null;$caseErrors=new \Illuminate\Support\MessageBag();$caseForm=[];
        if($saving){
            $validator=\Illuminate\Support\Facades\Validator::make($request->only(['title','thesis']),[
                'title'=>'required|string|max:120','thesis'=>'nullable|string|max:1000',
            ],[
                'title.required'=>'Judul penelitian wajib diisi.',
                'title.string'=>'Judul penelitian harus berupa teks.',
                'title.max'=>'Judul penelitian maksimal 120 karakter.',
                'thesis.string'=>'Hipotesis harus berupa teks.',
                'thesis.max'=>'Hipotesis maksimal 1000 karakter.',
            ]);
            if($validator->fails()){
                $caseErrors=$validator->errors();
                foreach(['title'=>120,'thesis'=>1000] as $field=>$limit){
                    $value=$request->input($field);
                    $caseForm[$field]=is_string($value)&&mb_strlen($value)<=$limit?$value:'';
                }
            }else $caseInput=$validator->validated();
        }
        abort_if($saving&&isset($input['export']),422);
        $q=trim($input['q']??'');$basis=$input['country_basis']??'headquarters';
        $country=$input['country']??'ALL';$page=(int)($input['page']??1);
        abort_unless(IssuerCountryContext::validFilter($basis,$country)&&strlen($q)<=128&&preg_match('//u',$q),422);
        $result=null;$detail=null;$catalogErrors=[];
        try{$result=$catalog->countrySearch($owner,$q,$basis,$country,$page);}
        catch(\Throwable){$catalogErrors[]='Katalog lokal perlu diperiksa. Pencarian belum dapat dilakukan.';}
        $selected=$input['identity']??null;
        $dividendCosts=isset($input['buy_bps'],$input['sell_bps'],$input['dividend_tax_pct'])?array_map('floatval',array_intersect_key($input,array_flip(['buy_bps','sell_bps','dividend_tax_pct']))):null;
        abort_if((isset($input['event'])||isset($input['price_source']))&&($selected===null||$result===null),422);
        if($result!==null&&$selected!==null){
            $row=collect($result['rows'])->firstWhere('identity',$selected);
            abort_unless(is_array($row),422);
            $detail=['candidate'=>$row,'history'=>null,'market_comparison'=>null,'market_coverage'=>null,'historical_action_review'=>null,'linked_bulk'=>null,'fundamentals'=>[],'reviewed_financials'=>null,'economic'=>null,'issuer_notices'=>null,'issuer_lifecycle'=>null,'dividends'=>null,'reaction'=>null,'reaction_events'=>[],'reaction_sources'=>[],'errors'=>[],
                'decision'=>'ABSTAIN','expected_net_return'=>null,'predictive_admitted'=>false,'trading_authorized'=>false];
            try{$detail['economic']=app(\App\Services\InvestorEconomicContext::class)->inspect($owner,$row['country_context']);}catch(\Throwable){$detail['errors'][]='Konteks ekonomi lokal belum dapat diperiksa.';}
            // Read only one selected instrument, not the entire candidate universe.
            // Exclusive local UTC cutoff; not a claim of original publication vintage.
            $today=\DateTimeImmutable::createFromInterface(now('UTC')->startOfDay());
            if(preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$selected)){
                try{
                    $h=app(UnifiedHistoricalMarketData::class)->read($owner,$selected,$today->modify('-120 days')->format('Y-m-d'),$today->modify('-1 day')->format('Y-m-d'),$today->format('Y-m-d'),true);
                    $detail['history']=['from'=>$h['from'],'to'=>$h['to'],'as_of'=>$h['as_of'],'status'=>$h['status'],'source_errors'=>array_keys($h['source_errors']),'overlap_review'=>$h['overlap_review'],'isin_issuer_evidence'=>$h['isin_issuer_evidence'],'figi_pair_evidence'=>$h['figi_pair_evidence'],'figi_composite_evidence'=>$h['figi_composite_evidence'],'series'=>array_map(function($s){
                        $last=$s['rows'][array_key_last($s['rows'])];
                        return array_intersect_key($s,array_flip(['source','price_basis','currency','integrity','locally_observed_at','observations','first_date','last_date']))+['close'=>$last['close'],'last_source_sha256'=>$last['source_sha256']];
                    },$h['series'])];
                    $detail['historical_action_review']=$h['action_review']??null;
                    if($detail['historical_action_review']===null)$detail['errors'][]='Penyesuaian historis perlu diperiksa.';
                    // Pinned constituent data ends in Aug 2025; expose a
                    // separate historical sample rather than imply recent prices.
                    $end=min($h['to'],'2025-08-22');
                    $start=(new \DateTimeImmutable($end))->modify('-119 days')->format('Y-m-d');
                    try{$detail['linked_bulk']=app(UnifiedHistoricalMarketData::class)->linkedBulk($owner,$selected,$start,$end,$h['as_of']);}
                    catch(\Throwable){$detail['errors'][]='Kaitan arsip historis global perlu diperiksa.';}
                    if(preg_match('/^[0-9]{4}@XTAI$/D',$selected)){
                        try{$detail['market_comparison']=app(\App\Services\InvestorTaiwanMarketComparison::class)->inspect($owner,$h);}
                        catch(\Throwable){$detail['errors'][]='Perbandingan indeks perlu diperiksa.';}
                        try{$detail['market_coverage']=app(\App\Services\TaiwanMarketCoverage::class)->inspect($owner,$selected,$h['from'],$h['to'],$h['as_of'],$h);}
                        catch(\Throwable){$detail['errors'][]='Cakupan observasi pasar perlu diperiksa.';}
                    }
                }catch(\Throwable){$detail['errors'][]='Riwayat harga belum dapat diperiksa.';}
            }else $detail['errors'][]='Identitas kandidat belum didukung oleh pembaca riwayat terpadu.';
            // Only verified notices displayed in this dossier are selectable.
            // Independent headline metadata remains contextual (no derived study).
            foreach($detail['economic']['sources']??[] as $source){
                if($source['provider']===\App\Services\EconomicEventWarehouse::INDEPENDENT)continue;
                foreach($source['events'] as $event){
                    $key=$source['provider'].':'.$event['subject'].':'.$event['sha256'];
                    $detail['reaction_events'][$key]=['title'=>$event['title'],'published_at'=>$event['published_at'],'observed_at'=>$event['observed_at']];
                }
            }
            if(preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$selected)){
                try{$detail['dividends']=app(\App\Services\TwseDividendDistributions::class)->inspect($owner,$selected,null,$detail['history'],$dividendCosts);}catch(\Throwable){$detail['errors'][]='Data keputusan dividen perlu diperiksa.';}
                try{$detail['issuer_lifecycle']=app(\App\Services\CorporateLifecycleSources::class)->inspectTaiwan($owner,$selected,$today->format('Y-m-d'));}catch(\Throwable){$detail['errors'][]='Riwayat pencatatan dan tindakan korporasi perlu diperiksa.';}
                try{$detail['issuer_notices']=app(\App\Services\TwseMaterialNotices::class)->inspect($owner,$selected);}catch(\Throwable){$detail['errors'][]='Pengumuman resmi emiten perlu diperiksa.';}
                foreach($detail['issuer_notices']['events']??[] as $event){
                    $key=\App\Services\TwseMaterialNotices::SOURCE.':'.$event['archive_sha256'].':'.$event['notice_sha256'];
                    $detail['reaction_events'][$key]=['title'=>'TWSE · '.$event['title'],'published_at'=>$event['speech_at_utc'],'observed_at'=>$event['observed_at']];
                }
            }
            foreach($detail['history']['series']??[] as $series){
                if($series['integrity']==='RAW_HASH_VERIFIED'&&in_array($series['source'],\App\Services\PointInTimeFeatureStore::SOURCES,true))
                    $detail['reaction_sources'][$series['source']]=$series['source'];
            }
            if(isset($input['event'])||isset($input['price_source'])){
                abort_unless(isset($input['event'],$input['price_source'])&&isset($detail['reaction_events'][$input['event']],$detail['reaction_sources'][$input['price_source']]),422);
                [$provider,$subject,$sha]=explode(':',$input['event']);
                $detail['reaction_selection']=['event'=>$input['event'],'price_source'=>$input['price_source']];
                try{
                    $cutoff=$today->format('Y-m-d');
                    $service=app(\App\Services\EconomicEventImpact::class);
                    $material=$provider===\App\Services\TwseMaterialNotices::SOURCE;
                    $notice=$material?$service->event($owner,$provider,$subject,$sha,$cutoff):$service->notice($owner,$provider,$subject,$cutoff);
                    if(!$notice||$notice['sha256']!==$sha){
                        $detail['reaction']=['status'=>'HOLD_SELECTED_NOTICE_AT_CUTOFF','measurement'=>null,'decision'=>'ABSTAIN','requests'=>0];
                    }else{
                        $reaction=$service->study($owner,$provider,$subject,$selected,$input['price_source'],$cutoff,3,accession:$material?$sha:null);
                        // Never present a different revision from the explicit user selection.
                        $detail['reaction']=($reaction['event']['sha256']??null)===$sha
                            ?$reaction:['status'=>'HOLD_SELECTED_NOTICE_AT_CUTOFF','measurement'=>null,'decision'=>'ABSTAIN','requests'=>0];
                    }
                }catch(\Throwable){$detail['reaction']=['status'=>'HOLD_REVIEW_REQUIRED','measurement'=>null,'decision'=>'ABSTAIN','requests'=>0];}
            }
            if(preg_match('/^[A-Z0-9]{2,16}@XTAI$/D',$selected)){
                $financialEvidence=[];
                foreach(['Laba rugi'=>TwseIncomeEvidence::class,'Neraca'=>TwseBalanceEvidence::class,'Pendapatan bulanan'=>TwseMonthlyRevenueEvidence::class] as $label=>$service){
                    try{
                        $r=app($service)->inspect($owner,$selected);
                        $financialEvidence[$label]=$r;
                        $detail['fundamentals'][$label]=array_intersect_key($r,array_flip(['status','row','source_sha256','source_url','locally_observed_at']));
                    }catch(\Throwable){$detail['fundamentals'][$label]=['status'=>'REVIEW_REQUIRED'];}
                }

                try{$detail['reviewed_financials']=app(\App\Services\InvestorReviewedFinancials::class)->inspect($financialEvidence['Laba rugi']??[],$financialEvidence['Neraca']??[]);}catch(\Throwable){$detail['errors'][]='Dasar laporan keuangan perlu diperiksa.';}
            }
        }
        if($saving){
            abort_unless($detail!==null&&preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$selected),422);
        }
        if($saving&&$caseErrors->isEmpty()){
            try{$id=app(\App\Services\InvestorResearchCases::class)->create($owner,$detail,$caseInput['title'],$caseInput['thesis']??'');}
            catch(\InvalidArgumentException $e){if($e->getMessage()==='II_REAL_CASE_INPUT')abort(422,'Judul atau hipotesis tidak valid.');throw $e;}
            catch(\RuntimeException $e){if($e->getMessage()==='II_REAL_CASE_CAPACITY')abort(409,'Batas 200 kasus tercapai. Kasus lama tidak dihapus otomatis.');throw $e;}
            return redirect()->route('ii.real-cases.show',['id'=>$id]);
        }
        if(($input['export']??null)==='dossier'){
            abort_unless($detail!==null&&preg_match('/^[A-Z0-9.\-]{1,16}@[A-Z0-9]{4}$/D',$selected),422);
            return app(\App\Services\InvestorDossierExport::class)->response($owner,$detail);
        }
        return response()->view('ii.investor',[
            'q'=>$q,'basis'=>$basis,'country'=>$country,'page'=>$page,'result'=>$result,'detail'=>$detail,'catalogErrors'=>$catalogErrors,
            'countryLabels'=>IssuerCountryContext::LABELS,'basisLabels'=>IssuerCountryContext::BASIS,
            'caseErrors'=>$caseErrors,'caseForm'=>$caseForm,
        ],$caseErrors->isNotEmpty()?422:200)->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }
}
