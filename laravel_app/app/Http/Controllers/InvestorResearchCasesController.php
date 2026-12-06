<?php
namespace App\Http\Controllers;

use App\Services\IdxDailyEvidenceWarehouse;
use App\Services\InvestorDossierExport;
use App\Services\InvestorResearchCases;
use Illuminate\Http\Request;

final class InvestorResearchCasesController extends Controller
{
    private function owner(Request $request):int
    {
        $owner=(int)$request->user()->id;
        abort_unless(in_array($request->ip(),['127.0.0.1','::1'],true)
            &&in_array(strtolower($request->getHost()),['localhost','127.0.0.1','::1'],true)
            &&app(IdxDailyEvidenceWarehouse::class)->isOwner($owner),403);
        return $owner;
    }

    public function index(Request $request,InvestorResearchCases $cases)
    {
        return response()->view('ii.real_cases',['cases'=>$cases->list($this->owner($request))])
            ->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    private function checked(Request $request,string $id,InvestorResearchCases $cases):array
    {
        $owner=$this->owner($request);
        try{$case=$cases->read($owner,$id);}
        catch(\RuntimeException|\JsonException){abort(409,'Integritas kasus riset perlu diperiksa. Bukti tidak ditampilkan.');}
        abort_unless($case!==null,404);
        return $case;
    }

    public function show(Request $request,string $id,InvestorResearchCases $cases)
    {
        $case=$this->checked($request,$id,$cases);
        try{$monitor=app(\App\Services\InvestorCaseEvidenceMonitor::class)->inspect($this->owner($request),$id);}
        catch(\Throwable){$monitor=null;}
        try{
            $continuity=app(\App\Services\InvestorCaseMonitorContinuity::class);
            $monitorSchedule=$continuity->status($this->owner($request));
            $monitorHistory=$continuity->history($this->owner($request),$id);
        }catch(\Throwable){$monitorSchedule=null;$monitorHistory=null;}
        return response()->view('ii.real_case',['report'=>$case['report'],'sha256'=>$case['sha256'],'monitor'=>$monitor,'monitorSchedule'=>$monitorSchedule,'monitorHistory'=>$monitorHistory])
            ->header('Cache-Control','private, no-store')->header('X-Content-Type-Options','nosniff');
    }

    public function download(Request $request,string $id,InvestorResearchCases $cases)
    {
        $case=$this->checked($request,$id,$cases);
        return app(InvestorDossierExport::class)->attachment($case['body'],'II_CASE_'.$case['report']['case']['id'].'.json');
    }
}
