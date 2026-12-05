@extends('ii.layout')
@section('title','Ekonomi makro')
@section('surface','ii-light-content')
@push('styles')
<style>
    .macro-grid{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:16px}.macro-chart{background:#0b192a;border:1px solid var(--line);border-radius:11px;padding:10px;margin:16px 0}.macro-chart svg{display:block;width:100%;height:105px}.macro-provenance{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:12px}.macro-provenance div{background:#0b192a;border-radius:9px;padding:13px}.macro-provenance span{display:block;color:var(--muted);font-size:.76rem}.macro-provenance strong{display:block;margin-top:5px;overflow-wrap:anywhere}@media(max-width:820px){.macro-grid,.macro-provenance{grid-template-columns:1fr}}
.macro-chart{background:#fff}.macro-provenance div{background:#f1f5f7}.macro-chart path{stroke:#dce2e9}.macro-chart polyline{stroke:#147d78}
</style>
@endpush
@section('content')
    <p class="eyebrow">Pasar &amp; ekonomi</p>
    <h1>Ekonomi makro</h1>
    <p class="lead">Pantau indikator ekonomi, kurs referensi resmi dan publikasi ekonomi.</p>
    <div class="boundary"><strong>Konteks penelitian.</strong> Data makro bukan sinyal beli/jual. This product uses FRED data but is not endorsed or certified by the Federal Reserve Bank of St. Louis.</div>
    <section class="panel"><h2>Kalender dan berita ekonomi</h2><p class="muted">Bandingkan jadwal rilis, aktual, konsensus dan nilai sebelumnya pada sumber eksternal. Belum ada impor kalender atau berita otomatis.</p><p><a href="https://www.investing.com/economic-calendar" target="_blank" rel="noopener noreferrer">Kalender ekonomi</a> · <a href="https://www.federalreserve.gov/newsevents.htm" target="_blank" rel="noopener noreferrer">Federal Reserve</a> · <a href="https://www.bi.go.id/" target="_blank" rel="noopener noreferrer">Bank Indonesia</a> · <a href="https://www.bps.go.id/" target="_blank" rel="noopener noreferrer">BPS</a></p></section>
    <section class="panel" style="margin-top:16px"><h2>Publikasi ekonomi tersimpan</h2>
    <p class="caption">Pemberitahuan resmi dan judul media independen · belum merupakan rilis angka aktual atau konsensus. Tidak ada prediksi dampak pasar.</p>
    @if(($economicContinuity ?? null)!==null)
    <p class="caption">Akuisisi berkala: {{ $economicContinuity['status']==='ENABLED' ? 'Aktif' : 'Nonaktif' }}. Bukti jalur perintah scheduler bukan attestasi proses sistem operasi.</p>
    @foreach($economicContinuity['feeds'] as $feed)
        <p class="caption">{{ $feed['provider'] }} · @if($feed['latest_scheduled_receipt']!==null) {{ $feed['latest_scheduled_receipt']['integrity'] }} · {{ $feed['latest_scheduled_receipt']['observed_at'] }} UTC · {{ $feed['latest_scheduled_receipt']['observations'] }} observasi @else Belum ada bukti akuisisi jalur scheduler sejak aktivasi @endif</p>
    @endforeach
    @endif
    @if($economicEvents===null)<p>Arsip belum dapat diperiksa.</p>@else
    @forelse($economicEvents['runs'] as $run)<p class="caption">{{ $run->provider }} · {{ $run->status }} · akses berikutnya {{ $run->next_at }} UTC</p>@empty<p>Belum ada akuisisi.</p>@endforelse
    @forelse($economicEvents['events'] as $event)<article style="border-top:1px solid var(--ii-border);padding:12px 0"><a href="{{ $event->source_url }}" target="_blank" rel="noopener noreferrer">{{ $event->title }}</a><p class="caption">{{ $event->provider }} @if($event->provider===\App\Services\EconomicEventWarehouse::INDEPENDENT) · {{ json_decode($event->payload,true)['author'] ?? 'Atribusi perlu diperiksa' }} · Global Voices · <a href="https://globalvoices.org/about/global-voices-attribution-policy/" rel="noopener noreferrer">Ketentuan atribusi</a> @endif · publikasi {{ $event->published_at }} UTC · diamati {{ $event->observed_at }} UTC</p></article>@empty<p>Belum ada publikasi tersimpan.</p>@endforelse
    @endif</section>
    @if(($acquisitionQueues ?? null)!==null)
    <section class="panel" style="margin-top:16px"><h2>Kontinuitas akuisisi data penelitian</h2>
    <p class="caption">Antrean lokal lintas data historis dan fundamental. Status tersimpan tidak berarti siap untuk prediksi. Tidak ada permintaan jaringan dari halaman ini.</p>
    <div class="tablewrap"><table><thead><tr><th>Sumber</th><th>Antrean</th><th>Status</th><th>Pekerjaan</th></tr></thead><tbody>
    @foreach($acquisitionQueues as $q)
    <tr><td>{{ $q['source'] }}</td><td>{{ $q['enabled'] ? 'Aktif' : 'Nonaktif' }}</td><td>{{ $q['provider_status'] }}</td><td>@forelse($q['jobs'] as $status=>$count){{ $status }}: {{ $count }} · @empty Belum ada pekerjaan @endforelse</td></tr>
    @endforeach
    </tbody></table></div></section>
    @endif
    @if($ecbHealth!==null)
    <section class="panel" style="margin-top:16px"><h2>Kurs referensi resmi ECB</h2>
    <p class="caption">Source: ECB statistics. Mata uang per 1 EUR · untuk informasi, bukan harga transaksi. Data lokal; halaman ini tidak melakukan permintaan API.</p>
    <p class="caption">Antrean: {{ $ecbHealth['queue']['enabled'] ? 'Aktif' : 'Nonaktif' }} · {{ $ecbHealth['queue']['provider_status'] }}</p>
    <div class="tablewrap"><table><thead><tr><th>Mata uang</th><th>Kurs referensi</th><th>Tanggal</th><th>Kesegaran</th><th>Pengambilan terakhir</th></tr></thead><tbody>
    @foreach($ecbHealth['series'] as $s)
    <tr><td><a href="{{ $s['source_url'] }}" rel="noopener noreferrer">{{ $s['identity'] }}/EUR</a></td><td>{{ $s['value'] ?? '—' }}</td><td>{{ $s['latest_date'] ?? '—' }}</td><td>{{ match($s['state']){'RECENT_REFERENCE'=>'Referensi terkini (≤7 hari)','STALE_REFERENCE'=>'Referensi lama','REVIEW_REQUIRED'=>'Perlu pemeriksaan',default=>'Belum tersimpan'} }}</td><td>{{ $s['last_run'] ?? 'Belum ada' }} · {{ $s['observed_at'] ?? '—' }} UTC</td></tr>
    @endforeach
    </tbody></table></div>
    <p class="caption"><a href="https://www.ecb.europa.eu/stats/ecb_statistics/governance_and_quality_framework/html/usage_policy.en.html" rel="noopener noreferrer">Kebijakan penggunaan ulang ECB</a> · Belum diizinkan untuk pelatihan model.</p></section>
    @endif
    <div class="section-header">
        <h2>Ringkasan ekonomi</h2>
        @if(($rights['status'] ?? 'DENIED') === 'REVIEWED_ALLOWED_LOCAL_NONCOMMERCIAL')
            <a class="button" href="{{ route('ii.macro.report') }}">Unduh CSV pribadi</a>
        @else
            <span class="badge amber">Unduhan belum diizinkan</span>
        @endif
    </div>
    @if(($rights['status'] ?? 'DENIED') !== 'REVIEWED_ALLOWED_LOCAL_NONCOMMERCIAL')
        <p class="caption">Dashboard tetap tersedia untuk penelitian lokal. Pengunduhan memerlukan pemeriksaan hak penggunaan untuk setiap indikator. <a href="{{ route('ii.macro.report.rights') }}">Lihat catatan hak penggunaan</a>.</p>
    @else
        <p class="caption">Izin dibatasi untuk CSV pribadi nonkomersial; tidak termasuk redistribusi atau transfer cloud. <a href="{{ route('ii.macro.report.rights') }}">Lihat manifest hak</a>.</p>
    @endif
    @if(count($dashboard['series']) === 0)
        <section class="panel"><h2>Data ekonomi belum tersedia</h2><p class="muted">Data belum berhasil dimuat. Hubungi pengelola aplikasi untuk memperbarui data. Observasi terakhir yang valid tidak akan diganti oleh hasil pengambilan yang gagal.</p></section>
    @else
        <div class="macro-grid">
            @foreach($dashboard['series'] as $series)
                <article class="panel">
                    <span class="badge blue">{{ $series['id'] }} · {{ $series['frequency'] }}</span>
                    <h2 style="margin-top:14px">{{ $series['title'] }}</h2>
                    <div class="metric">{{ number_format($series['latest_value'], 2) }}</div>
                    <p class="caption">{{ $series['units'] }} · observasi {{ $series['latest_date'] }}</p>
                    <div class="macro-chart"><svg viewBox="0 0 460 100" role="img" aria-label="Tren 36 observasi terakhir {{ $series['id'] }}"><path d="M8 16H452 M8 52H452 M8 88H452" stroke="#284358" stroke-dasharray="5 6" fill="none"/><polyline points="{{ $series['sparkline'] }}" fill="none" stroke="#61d5e8" stroke-width="3" stroke-linecap="round" stroke-linejoin="round"/></svg></div>
                    <div class="macro-provenance">
                        <div><span>{{ $series['headline_label'] }}</span><strong>{{ $series['headline_value'] === null ? 'N/A' : $series['headline_value'].$series['headline_suffix'] }}</strong></div>
                        <div><span>Volatilitas perubahan</span><strong>{{ $series['change_volatility_pct'] === null ? 'N/A' : $series['change_volatility_pct'].'%' }}</strong></div>
                        <div><span>Kualitas</span><strong>{{ $series['quality_status'] }}</strong></div>
                    </div>
                    <p class="caption">Pemilik seri: {{ $series['owner'] }} · diambil {{ $series['retrieved_at'] }}</p>
                    <a href="{{ $series['source_url'] }}" rel="noopener noreferrer">Buka sumber asli →</a>
                </article>
            @endforeach
        </div>
        <section class="panel" style="margin-top:18px"><h2>Sumber dan riwayat data</h2><p class="muted">Setiap indikator memiliki catatan sumber, waktu pengambilan, satuan dan frekuensi. Data yang gagal dimuat tidak menggantikan observasi terakhir yang valid.</p><p class="caption">Ringkasan dibuat {{ $dashboard['generated_at'] }} · <a href="{{ config('ii.fred.terms_url') }}" rel="noopener noreferrer">FRED Terms of Use</a></p></section>
    @endif
@endsection
