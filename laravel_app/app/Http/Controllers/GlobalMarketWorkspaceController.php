<?php

namespace App\Http\Controllers;

use App\Services\GlobalCatalogWarehouse;
use App\Services\GlobalSecurityMaster;
use App\Services\PinnedGlobalHistorySource;
use App\Services\GlobalEquityHistoryReview;
use App\Services\IdxDailyEvidenceWarehouse;
use Illuminate\Http\Request;

final class GlobalMarketWorkspaceController extends Controller
{
    private function authorizeLocal(Request $request): int
    {
        abort_unless(in_array($request->ip(), ['127.0.0.1', '::1'], true)
            && in_array(strtolower($request->getHost()), ['localhost', '127.0.0.1', '::1'], true), 403);
        $owner = (int) $request->user()->id;
        abort_unless(app(IdxDailyEvidenceWarehouse::class)->isOwner($owner), 403);
        return $owner;
    }

    public function index(Request $request, GlobalCatalogWarehouse $warehouse)
    {
        $owner = $this->authorizeLocal($request);
        $q = $request->query('q', '');
        if (!is_string($q) || strlen($q) > 128 || !preg_match('//u', $q)) {
            return $this->page('', null, null, 'Gunakan kata pencarian maksimal 128 byte.', 422);
        }
        try {
            $catalog = $warehouse->summary($owner);
            $search = trim($q) !== '' ? $warehouse->search($owner, $q) : null;
            $selected = $request->query('instrument');
            if ($selected !== null && (!is_string($selected) || strlen($selected)>64 || $selected==='')) {
                return $this->page($q, $catalog, $search, 'Identitas instrumen tidak valid.', 422);
            }
            $profile = $selected !== null ? $warehouse->instrument($owner,$selected) : null;
            if ($selected !== null && !$profile) {
                return $this->page($q,$catalog,$search,'Instrumen tidak ditemukan dalam katalog tersimpan.',404);
            }
            return $this->page($q, $catalog, $search, null, 200, null, $profile);
        } catch (\Throwable) {
            return $this->page($q, null, null, 'Katalog belum dapat diperiksa. Data tidak ditampilkan.', 503);
        }
    }

    public function preview(Request $request, GlobalCatalogWarehouse $warehouse)
    {
        $owner = $this->authorizeLocal($request);
        $validated = $request->validate(['q'=>['required','string','max:128'],'rights'=>['accepted']]);
        $runtime = getenv('II_RUNTIME_ROOT');
        if (!is_string($runtime) || $runtime === '') {
            return $this->page('', $warehouse->summary($owner), null, 'Folder sumber lokal belum tersedia.', 422);
        }
        $directory = rtrim($runtime, '/\\').DIRECTORY_SEPARATOR.'catalog-source'.DIRECTORY_SEPARATOR.GlobalSecurityMaster::COMMIT;
        try {
            $search = $warehouse->previewSearch($owner, $directory, $validated['q']);
            return $this->page($validated['q'], $warehouse->summary($owner), $search);
        } catch (\InvalidArgumentException) {
            return $this->page('', null, null, 'Arsip katalog lokal belum lengkap atau gagal pemeriksaan integritas.', 422);
        } catch (\Throwable) {
            return $this->page('', null, null, 'Katalog lokal belum dapat diperiksa.', 503);
        }
    }

    public function history(Request $request, GlobalEquityHistoryReview $review, GlobalCatalogWarehouse $warehouse)
    {
        $owner = $this->authorizeLocal($request);
        $validated = $request->validate([
            'identity' => ['required', 'string', 'max:64'],
            'history' => ['required', 'file', 'max:2048'],
            'rights' => ['accepted'],
        ]);
        try {
            $raw = file_get_contents($request->file('history')->getRealPath(), false, null, 0, 2097153);
            if (!is_string($raw)) throw new \InvalidArgumentException();
            $result = $review->review($validated['identity'], $raw, true);
            return $this->page('', $warehouse->summary($owner), null, null, 200, $result, $warehouse->instrument($owner,$validated['identity']));
        } catch (\InvalidArgumentException $exception) {
            $reason = $exception->getMessage();
            if (preg_match('/^II_EQUITY_HISTORY_[A-Z_]+$/D', $reason)) {
                return $this->page('', null, null, 'File tidak cocok dengan arsip historis yang didukung. ('.$reason.')', 422);
            }
            return $this->page('', null, null, 'File tidak cocok dengan arsip historis yang didukung.', 422);
        } catch (\Throwable) {
            return $this->page('', null, null, 'Riwayat belum dapat diperiksa.', 503);
        }
    }

    public function acquire(Request $request, PinnedGlobalHistorySource $source, GlobalCatalogWarehouse $warehouse)
    {
        $owner=$this->authorizeLocal($request);
        $input=$request->validate(['identity'=>['required','string','max:64'],'rights'=>['accepted']]);
        try {
            $history=$source->acquire($input['identity'],$owner);
            return $this->page('', $warehouse->summary($owner), null, null, 200, $history, $warehouse->instrument($owner,$input['identity']));
        } catch (\InvalidArgumentException) {
            return $this->page('', null, null, 'Arsip tidak sesuai dengan sumber yang didukung.',422);
        } catch (\Throwable) {
            return $this->page('', null, null, 'Arsip belum dapat diambil. Gunakan unggahan lokal atau coba kembali.',503);
        }
    }

    public function screen(Request $request, PinnedGlobalHistorySource $source, GlobalCatalogWarehouse $warehouse)
    {
        $owner=$this->authorizeLocal($request);
        $input=$request->validate(['filter'=>['required','in:all,above_sma20,below_sma20'],'rights'=>['accepted']]+\App\Services\GlobalHistoricalScreen::RULES);
        $refiner=app(\App\Services\GlobalHistoricalScreen::class);
        // Reject contradictory criteria before making any external request.
        $refiner->refine(['rows'=>[]],$input,$owner);
        try {
            $ids=null;
            if(isset($input['country'])&&$input['country']!=='ALL'){
                $profiles=app(\App\Services\IssuerCountryContext::class)->profiles($owner);
                $ids=array_values(array_filter(array_column(PinnedGlobalHistorySource::manifest()['series'],'id'),fn($id)=>\App\Services\IssuerCountryContext::matches(\App\Services\IssuerCountryContext::context($profiles,$id),$input['country_basis']??'headquarters',$input['country'])));
            }
            $screen=$refiner->refine($source->screen($input['filter'],$owner,$ids),$input,$owner);
            return $this->page('', $warehouse->summary($owner), null, null, 200, null, null, $screen);
        } catch (\Throwable) {
            return $this->page('', null, null, 'Penyaringan arsip belum dapat dilakukan.',503);
        }
    }

    public function research(Request $request, \App\Services\GlobalResearchWarehouse $research)
    {
        $owner=$this->authorizeLocal($request);
        $input=$request->validate(['action'=>['required','in:watch,unwatch,store_history,twse'],
            'identity'=>['nullable','string','max:64'],'history'=>['nullable','file','max:2048'],
            'rights_reference'=>['nullable','string','max:400']]);
        try {
            switch($input['action']){
                case 'watch':
                case 'unwatch':
                    $research->watch($owner,$input['identity']??'',$input['action']==='watch');
                    break;
                case 'store_history':
                    if (!$request->hasFile('history')) throw new \InvalidArgumentException('II_GLOBAL_HISTORY_REQUIRED');
                    $raw=file_get_contents($request->file('history')->getRealPath(),false,null,0,2097153);
                    $research->storePinned($owner,$input['identity']??'',$raw,$input['rights_reference']??'');
                    break;
                case 'twse':
                    $result=app(\App\Services\TwseSnapshotFallback::class)->acquire($owner);
                    if ($result['fallback']) return redirect()->route('ii.global-market.index')->with('global_research_notice',$result['date']?'Sumber belum tersedia; menggunakan arsip lokal tanggal '.$result['date'].'.':'Sumber belum tersedia; belum ada arsip lokal.');
                    break;
            }
            return redirect()->route('ii.global-market.index')->with('global_research_notice','Perubahan penelitian berhasil disimpan.');
        } catch (\Throwable) {
            return redirect()->route('ii.global-market.index')->withErrors(['research'=>'Operasi belum berhasil. Periksa data, izin, atau koneksi sumber.']);
        }
    }

    private function page(string $q, ?array $catalog, ?array $search, ?string $notice = null, int $status = 200, ?array $history = null, ?array $profile = null, ?array $screen = null)
    {
        $exchanges = GlobalSecurityMaster::EXCHANGES;
        $manifest = json_decode(file_get_contents(resource_path('data/global-equity-history-pilot.json')), true, 32, JSON_THROW_ON_ERROR);
        $series = $manifest['series'];
        $research=app(\App\Services\GlobalResearchWarehouse::class);
        $owner=(int)request()->user()->id;
        $watchlist=[];$archives=[];$taiwan=['rows'=>[],'date'=>null,'age_days'=>null];$researchUnavailable=false;
        $tab=$history?'history':($screen?'screener':(request()->has('twq')||request()->has('tws')||$search||$profile?'market':request()->query('tab','market')));
        if(!is_string($tab)||!in_array($tab,['market','country','screener','watchlist','history','chart','data'],true))$tab='market';
        try{$watchlist=$research->watchlist($owner);}catch(\Throwable){$researchUnavailable=true;}
        // Archive integrity checks are needed only on the tab that renders them.
        // Retain the existing verification rules; never replace them with row counts.
        if($tab==='data'){
            $archiveIssues=[];$pinnedIssues=[];
            try{$archives=$research->stored($owner,$archiveIssues);}catch(\Throwable){$researchUnavailable=true;}
            try{
                foreach(app(\App\Services\GlobalStoredHistoryReader::class)->inventory($owner,$pinnedIssues) as $entry){
                    $archives=array_values(array_filter($archives,fn($old)=>$old['identity']!==$entry['identity'] || $old['source_sha256']!==$entry['source_sha256']));
                    $archives[]=$entry;
                }
            }catch(\Throwable){$researchUnavailable=true;}
            $researchUnavailable=$researchUnavailable||!empty($archiveIssues)||!empty($pinnedIssues);
        }
        // All non-chart tabs show latest Taiwan coverage; only market needs sorting/filtering.
        if($tab!=='chart'){
            try{
                if($tab==='market'){
                    $twq=request()->query('twq','');$tws=request()->query('tws','identity');
                    $taiwan=$research->taiwanScreen($owner,is_string($twq)?$twq:'',is_string($tws)?$tws:'identity');
                }else{
                    $taiwan=$research->latestTaiwan($owner);
                    $taiwan['coverage']=count($taiwan['rows']);$taiwan['rows']=[];
                }
            }catch(\Throwable){$researchUnavailable=true;}
        }
        $taiwanHistory=null;$taiwanHistoryError=false;$bulkStatus=[];$bulkEnabled=false;$taiwanHistoricalScreen=null;$taiwanScreenError=false;
        try {
            if($tab==='data'){
                $bulkStatus=app(\App\Services\TwseBulkBackfill::class)->status($owner);
                $bulkEnabled=(bool)\Illuminate\Support\Facades\DB::table('ii_twse_bulk_settings')->where('user_id',$owner)->value('enabled');
            }
            $code=request()->query('taiwan_code');
            if($tab==='history'&&$code!==null){if(!is_string($code))throw new \InvalidArgumentException();$taiwanHistory=app(\App\Services\TaiwanLocalHistory::class)->read($owner,$code);}
        } catch (\Throwable) { $taiwanHistoryError=true; }
        if(request()->query('tab')==='screener' && request()->query('taiwan_screen')==='1') {
            try {
                $sort=request()->query('taiwan_sort','identity');$filter=request()->query('taiwan_filter','all');$page=request()->query('taiwan_page','1');
                if(!is_string($sort)||!is_string($filter)||!is_scalar($page)||!preg_match('/^[1-9][0-9]{0,3}$/D',(string)$page))throw new \InvalidArgumentException();
                $taiwanHistoricalScreen=app(\App\Services\TaiwanHistoricalScreener::class)->screen($owner,$sort,$filter,(int)$page);
            } catch (\Throwable) { $taiwanScreenError=true; }
        }
        $tvMatches=[];$tvCandidate=null;$tvError=false;
        if (request()->query('tab')==='chart' && $status===200 && $catalog && $catalog['stored']) {
            try {
                $warehouse=app(GlobalCatalogWarehouse::class);
                $query=request()->query('tv_q','');
                $identity=request()->query('tv_identity');
                if (!is_string($query)||strlen($query)>128||!preg_match('//u',$query)) throw new \InvalidArgumentException();
                if (trim($query)!=='') {
                    foreach ($warehouse->search($owner,$query)['matches'] as $row) {
                        $candidate=\App\Services\TradingViewSymbol::candidate($row);
                        if ($candidate!==null) $tvMatches[]=['identity'=>$row['identity'],'name'=>$row['name'],'symbol'=>$candidate];
                    }
                }
                if ($identity!==null) {
                    if (!is_string($identity)||strlen($identity)>64) throw new \InvalidArgumentException();
                    $row=$warehouse->instrument($owner,$identity);
                    $candidate=$row?\App\Services\TradingViewSymbol::candidate($row):null;
                    if (!$candidate) throw new \InvalidArgumentException();
                    $tvCandidate=['identity'=>$identity,'symbol'=>$candidate,'name'=>$row['name']];
                }
            } catch (\Throwable) { $tvError=true;$tvMatches=[];$tvCandidate=null; }
        }
        $countryResults=null;$countryError=false;
        if(request()->query('tab')==='country'){
            try{
                $basis=request()->query('country_basis','headquarters');$country=request()->query('country','ALL');
                $query=request()->query('country_q','');$page=request()->query('country_page','1');
                if(!is_string($basis)||!is_string($country)||!is_string($query)||!is_scalar($page)||!preg_match('/^[1-9][0-9]{0,3}$/D',(string)$page))throw new \InvalidArgumentException();
                $countryResults=app(GlobalCatalogWarehouse::class)->countrySearch($owner,$query,$basis,$country,(int)$page);
            }catch(\Throwable){$countryError=true;}
        }
        return response()->view('ii.global-market', compact('q','catalog','search','notice','history','exchanges','series','profile','screen','watchlist','archives','taiwan','researchUnavailable','taiwanHistory','taiwanHistoryError','bulkStatus','bulkEnabled','taiwanHistoricalScreen','taiwanScreenError','tvMatches','tvCandidate','tvError','countryResults','countryError'), $status)
            ->header('Cache-Control', 'private, no-store')
            ->header('X-Content-Type-Options', 'nosniff');
    }
}
