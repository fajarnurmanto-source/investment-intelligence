@extends('ii.layout')

@section('title', 'Tinjau riset')
@section('surface','ii-light-content')

@push('styles')
<style>
    .research-workspace-links{display:flex;gap:14px;flex-wrap:wrap;margin:0 0 18px;font-size:.87rem}
    .research-explore-form{display:grid;grid-template-columns:minmax(170px,1fr) auto auto;gap:13px;align-items:end}
    .research-explore-form .field{margin:0}
    .research-explore-form .button{white-space:nowrap}
    .research-workspace-grid{display:grid;grid-template-columns:minmax(0,1.25fr) minmax(280px,.8fr);gap:18px;margin-top:19px;align-items:start}
    .research-workspace-grid>*{min-width:0;max-width:100%}
    .research-workspace-grid .panel{margin-bottom:18px;min-width:0;max-width:100%;overflow-wrap:anywhere}
    .research-workspace-grid .tablewrap{min-width:0;max-width:100%;overflow-x:auto}
    .research-workspace-grid code{overflow-wrap:anywhere}
    .research-workspace-table{min-width:440px}
    .research-workspace-status{color:var(--amber);font-weight:700;font-size:.81rem}
    .research-workspace-textarea{width:100%;min-height:95px;resize:vertical;border-radius:8px;border:1px solid #405570;background:#0b192a;color:var(--text);padding:11px 13px;font:inherit}
    .research-workspace-note{border-top:1px solid var(--line);padding:12px 0;overflow-wrap:anywhere}
    .research-workspace-note:first-of-type{border-top:0}
    .research-workspace-note p{white-space:pre-wrap;margin:4px 0}
    @media(max-width:1220px){.research-workspace-grid{grid-template-columns:minmax(0,1fr)}}
    @media(max-width:760px){.research-explore-form{grid-template-columns:minmax(0,1fr)}.research-explore-form button,.research-explore-form .button{width:100%;text-align:center}}
</style>
@endpush

@section('content')
<p class="eyebrow">Riset saya</p>
<h1>Tinjau riset</h1>
<p class="lead">Pelajari perusahaan simulasi, periksa sumber dan catat temuan selama sesi penelitian.</p>
@if(app(\App\Services\IdxDailyEvidenceWarehouse::class)->isOwner((int)auth()->id()))
<p><a class="button" href="{{ route('ii.investor') }}">Riset emiten nyata melalui Investor Mode</a></p>
<p class="caption">Dossier emiten nyata dapat disimpan sebagai kasus riset; latihan simulasi di bawah tetap terpisah.</p>
<p><a href="{{ route('ii.real-cases.index') }}">Buka kasus riset emiten nyata tersimpan</a></p>
@endif

<nav class="research-workspace-links" aria-label="Tautan terkait workspace reviewer">
    <a href="{{ route('ii.dashboard') }}">← Dashboard</a>
    <a href="{{ route('ii.signals.index') }}">Sinyal pasar</a>
    <a href="{{ route('ii.cases.index') }}">Catatan riset</a>
</nav>

<div class="boundary" role="note">
    <strong>Latihan menggunakan perusahaan fiktif.</strong> Tidak ada data emiten nyata, persetujuan valuasi atau izin transaksi. Status peninjauan bukan persetujuan bukti. Catatan sesi tidak tersimpan sebagai kasus permanen.
</div>

@if(session('ii_vs4_notice'))
    <p class="success" role="status">{{ session('ii_vs4_notice') }}</p>
@endif

<section class="panel" aria-labelledby="research-explore-heading">
    <h2 id="research-explore-heading">Pilih perusahaan riset</h2>
    <form action="{{ url('/ii/workspace') }}" method="GET" class="research-explore-form">
        <div class="field">
            <label for="research-workspace-ticker">Perusahaan</label>
            <select name="ticker" id="research-workspace-ticker">
                @foreach($universe as $item)
                    @if(in_array($item['ticker'] ?? '', ['DEMO2','DEMO3']))
                        <option value="{{ $item['ticker'] }}" @selected($ticker === $item['ticker'])>{{ $item['ticker'] }} — {{ $item['name'] }}</option>
                    @endif
                @endforeach
            </select>
        </div>
        <button type="submit">Jelajahi</button>
        <a class="button" href="{{ url('/ii/workspace/report') }}?ticker={{ $ticker }}">Unduh laporan Markdown</a>
    </form>
</section>

<div class="research-workspace-grid">
    <div>
        <section class="panel" aria-labelledby="research-company-metrics">
            <h2 id="research-company-metrics">{{ $ticker }} · {{ $data['name'] }}</h2>
            <p>{{ $data['sector'] }} · Thesis: {{ $data['thesis'] }}</p>
            <h3>Metrik historis</h3>
            <div class="tablewrap" role="region" aria-label="Metrik historis perusahaan" tabindex="0">
                <table class="research-workspace-table">
                    <thead><tr><th scope="col">Periode</th><th scope="col">Margin laba (%)</th><th scope="col">Indeks pendapatan</th></tr></thead>
                    <tbody>
                        @foreach($data['history'] as $r)
                            <tr><td>{{ $r['period'] }}</td><td>{{ $r['net_margin_pct'] }}</td><td>{{ $r['revenue_index'] }}</td></tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p class="hint">Semua metrik berasal dari fixture sintetis; revenue index BUKAN pendapatan finansial.</p>
        </section>

        <section class="panel" aria-labelledby="research-provenance-heading">
            <h2 id="research-provenance-heading">Sumber dan kualitas data</h2>
            <p>Sumber: <code>{{ $data['provenance']['source_id'] }}</code></p>
            <p>Tipe: <strong>{{ $data['provenance']['source_type'] }}</strong> · Rights: {{ $data['provenance']['rights'] }}</p>
            <p>{{ $data['provenance']['lineage'] }}</p>
            <p>Quality: <span class="badge amber">{{ $data['quality']['state'] }}</span></p>
            <h3>Kekurangan bukti</h3>
            <ul>
                @foreach($data['quality']['blocking_reasons'] as $reason)
                    <li>{{ $reason }}</li>
                @endforeach
            </ul>
        </section>
    </div>

    <section class="panel" aria-labelledby="research-session-notes-heading">
        <h2 id="research-session-notes-heading">Catatan peninjauan</h2>
        <p class="research-workspace-status">Catatan sesi, bukan persetujuan bukti</p>
        <form method="POST" action="{{ url('/ii/workspace/note') }}">
            @csrf
            <input type="hidden" name="ticker" value="{{ $ticker }}">
            <div class="field">
                <label for="research-workspace-finding">Temuan</label>
                <textarea class="research-workspace-textarea" id="research-workspace-finding" name="finding" required maxlength="1000">{{ old('finding') }}</textarea>
            </div>
            <div class="field">
                <label for="research-workspace-review-status">Status peninjauan</label>
                <select name="review_status" id="research-workspace-review-status">
                    <option value="OPEN">Terbuka</option>
                    <option value="NEEDS_EVIDENCE">Perlu bukti tambahan</option>
                    <option value="REVIEWED_SYNTHETIC">Simulasi telah ditinjau</option>
                </select>
            </div>
            <button type="submit">Simpan catatan sesi</button>
        </form>
        @if($errors->any())
            <p class="error" role="alert">{{ $errors->first() }}</p>
        @endif
        <h3 style="margin-top:24px">Catatan sesi berjalan</h3>
        @forelse($notes as $n)
            <div class="research-workspace-note">
                <strong>{{ match($n['review_status']) { 'OPEN'=>'Terbuka','NEEDS_EVIDENCE'=>'Perlu bukti tambahan','REVIEWED_SYNTHETIC'=>'Simulasi telah ditinjau',default=>'Perlu diperiksa' } }}</strong>
                <p>{{ $n['finding'] }}</p>
                <span class="hint">{{ $n['created_at'] }}</span>
            </div>
        @empty
            <p class="muted">Belum ada catatan.</p>
        @endforelse
    </section>
</div>
@endsection
