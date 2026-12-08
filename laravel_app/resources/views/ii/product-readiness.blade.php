@extends('ii.layout')
@section('title','Kesiapan penelitian')
@section('surface','ii-light-content')
@section('content')
<div style="max-width:1180px;margin:auto;display:grid;gap:18px;min-width:0">
<header class="panel">
<h1>Kesiapan penelitian</h1>
<p>Belum siap untuk prediksi investasi terverifikasi. Data tersimpan, hasil simulasi dan penerimaan ilmiah adalah tiga hal berbeda.</p>
<p class="caption">Pemeriksaan lokal {{ $r['observed_at'] }} UTC. Tidak mengirim permintaan sumber atau mengubah konfigurasi.</p>
<a href="{{ route('ii.dashboard') }}">Kembali ke Dashboard</a>
</header>
<section class="panel">
<h2>Bukti tersimpan</h2><p class="caption">Jumlah baris per penyimpanan, bukan jumlah saham unik atau bukti kelengkapan data.</p>
@php($names=['ii_global_history_prices'=>'Harga global','ii_twse_history'=>'Harga Taiwan','ii_idx_evidence_batches'=>'Arsip IDX','ii_official_market_reference_archives'=>'Arsip referensi','ii_sec_fundamental_archives'=>'Arsip SEC resmi','ii_sec_uploaded_archives'=>'Arsip SEC unggahan','ii_economic_event_versions'=>'Versi publikasi','ii_temporal_observations'=>'Observasi temporal','ii_pit_feature_snapshots'=>'Snapshot riset','ii_pit_context_packages'=>'Konteks riset','ii_pit_outcome_labels'=>'Label hasil','ii_validation_protocols'=>'Protokol prospektif','ii_shadow_decision_events'=>'Catatan shadow'])
<div class="tablewrap"><table><thead><tr><th>Jenis bukti</th><th>Jumlah</th></tr></thead><tbody>
@foreach($r['counts'] as $key=>$count)<tr><td>{{ $names[$key] ?? $key }}</td><td>{{ $count ?? 'Perlu ditinjau' }}</td></tr>@endforeach
</tbody></table></div>
</section>
<section class="panel"><h2>Kontinuitas sumber</h2>
<p>Kontak SEC: {{ $r['sec_contact_configured_in_process'] ? 'Tersedia pada proses ini' : 'Belum tersedia pada proses ini' }}. Status kontak bukan bukti hak akses.</p>
<p>Kandidat berita: {{ $r['news']['candidate_count'] ?? 'Belum terverifikasi' }}. Kandidat bukan sumber yang telah disetujui.</p>
<p>Perluasan historis FinMind TSMC (1999–2009): {{ $r['taiwan_historical_depth']['status'] ?? 'Belum diperiksa' }}.
@if(isset($r['taiwan_historical_depth']['source_receipts_verified'])) {{ $r['taiwan_historical_depth']['source_receipts_verified'] }}/132 arsip bulanan terverifikasi; {{ $r['taiwan_historical_depth']['source_observations_verified'] }} observasi sumber. @endif
@if(isset($r['taiwan_historical_depth']['receipt_continuity'])) Rangkaian arsip bulanan terbesar: {{ $r['taiwan_historical_depth']['receipt_continuity']['largest_run_observations'] }} observasi sumber. @endif
Bukan bukti kelengkapan kalender atau kelayakan prediksi.</p>
<p>Universe kandidat historis Taiwan: {{ $r['taiwan_depth_universe']['status'] ?? 'Belum diperiksa' }}.
@if(isset($r['taiwan_depth_universe']['source_archive_candidates'])) {{ $r['taiwan_depth_universe']['source_archive_candidates'] }}/{{ $r['taiwan_depth_universe']['candidate_count'] }} kandidat memiliki arsip sumber lokal. @endif
Bukan universe bebas survivorship bias atau bukti kompatibilitas harga.</p>
<p>Kandidat delisting historis: {{ $r['taiwan_depth_universe']['delisting_discovery']['status'] ?? 'Belum diperiksa' }}. @if(isset($r['taiwan_depth_universe']['delisting_discovery']['candidate_count'])) {{ $r['taiwan_depth_universe']['delisting_discovery']['candidate_count'] }} catatan kandidat pada arsip yang diperiksa. @endif Tidak membuktikan cakupan historis lengkap.</p>
<p>Panel TSMC–UMC: {{ $r['taiwan_matched_panel']['status'] ?? 'Belum diperiksa' }}.
@if(isset($r['taiwan_matched_panel']['shared_dates'])) {{ $r['taiwan_matched_panel']['shared_dates'] }} tanggal bersama; rangkaian selaras terbesar {{ $r['taiwan_matched_panel']['largest_aligned_run'] }} observasi. @endif
Bukan panel pelatihan tervalidasi. Receipt panel: {{ $r['taiwan_panel_feedback']['status'] ?? 'Belum diperiksa' }}. @if(!empty($r['taiwan_panel_feedback']['receipt_id'])) #{{ $r['taiwan_panel_feedback']['receipt_id'] }}. @endif</p>
<p>Konteks fundamental dan makro historis: {{ $r['taiwan_historical_context']['status'] ?? 'Belum diperiksa' }}.
@if(isset($r['taiwan_historical_context']['fundamental']['both_issuers_any_reported_release_context'])) {{ $r['taiwan_historical_context']['fundamental']['both_issuers_any_reported_release_context'] }} tanggal dengan konteks rilis kedua emiten. @endif
Retrospektif, bukan fitur model atau bukti vintage publikasi.</p>
@if(!empty($r['taiwan_historical_context']['accounting_reconciliation']))
<p>Rekonsiliasi tahunan 2009: {{ $r['taiwan_historical_context']['accounting_reconciliation']['after_sec_source_day_elapsed']['status'] }}. Tidak tersedia pada tanggal panel historis 2009; atribusi laba dan standar akuntansi belum disamakan.</p>
<p>Pasangan Form 20-F 2009: {{ $r['taiwan_historical_context']['accounting_reconciliation']['sec_annual_pair_after_both_filings']['status'] ?? 'Belum diperiksa' }}. Rasio berbasis laba grup dan laba induk dipisahkan; bukan fitur yang tersedia dalam 2009.</p>
@if(isset($r['taiwan_historical_context']['economic_vintage']['first_release_baseline']))
<p>Benchmark CPI rilis awal: {{ $r['taiwan_historical_context']['economic_vintage']['first_release_baseline']['matured_targets'] }} target matang. Bukan konsensus, bukan bukti keterampilan prediksi.</p>
@endif
<p>Panduan emiten: {{ $r['taiwan_historical_context']['issuer_guidance']['at_panel_end']['status'] ?? 'Belum diperiksa' }}. Bukan konsensus analis.</p>
<p>Sumber konsensus: {{ $r['taiwan_historical_context']['consensus_source_review']['status'] ?? 'Belum diperiksa' }}. Angka konsensus tidak diimpor apabila hak penggunaan belum jelas.</p>
@endif
@if(!empty($r['taiwan_historical_context']['feature_eligibility']['horizons']))
<p>Kelayakan fitur: {{ $r['taiwan_historical_context']['feature_eligibility']['status'] }}.</p>
<div class="tablewrap"><table><thead><tr><th>Horizon</th><th>Jendela kandidat</th><th>Konteks kedua emiten, moneter &amp; CPI</th><th>Fitur diterima</th><th>Label diterima</th></tr></thead><tbody>
@foreach($r['taiwan_historical_context']['feature_eligibility']['horizons'] as $h)
<tr><td>{{ $h['horizon_observations'] }}</td><td>{{ $h['candidate_windows'] }}</td><td>{{ $h['all_three_context_families_windows'] }}</td><td>{{ $h['admitted_feature_windows'] }}</td><td>{{ $h['admitted_total_return_labels'] }}</td></tr>
@endforeach
</tbody></table></div>
@endif
<p>Distribusi saham dan kas TSMC Juli 2009: {{ $r['taiwan_distribution_scenario']['status'] ?? 'Belum diperiksa' }}. Skenario penilaian hak, bukan laba terealisasi atau total return terverifikasi.</p>
<p>Evaluasi ulang historis: {{ $r['taiwan_depth_feedback']['status'] ?? 'Belum diperiksa' }}. @if(!empty($r['taiwan_depth_feedback']['receipt_id'])) Receipt lokal #{{ $r['taiwan_depth_feedback']['receipt_id'] }}; {{ $r['taiwan_depth_feedback']['receipt']['observations'] }} observasi. @endif Hasil eksploratif, bukan rekomendasi transaksi.</p>
<p>Profil TWSE: {{ $r['twse_profile']['observations'] ?? 'Belum terverifikasi' }} observasi referensi.</p>
<p>Laporan laba rugi TWSE: {{ $r['twse_income']['observations'] ?? 'Belum terverifikasi' }} observasi dalam arsip terbaru. @if(($r['twse_income']['status'] ?? null)==='SOURCE_HASH_CHECKED') Hash sumber terverifikasi. @else Belum ada bukti terverifikasi. @endif Bukan bukti cakupan historis, TTM atau kelayakan prediksi.</p>
<div class="tablewrap"><table><thead><tr><th>Sumber</th><th>Status terakhir</th><th>Versi tersimpan</th><th>Bukti batch terjadwal</th></tr></thead><tbody>
@foreach(($r['economic']['feeds'] ?? []) as $f)
<tr><td>{{ $f['provider'] }}</td><td>{{ $f['last_run'] ?? 'Belum berjalan' }} @if($f['cost_stop']) · Biaya dihentikan @endif @if($f['last_reason']) · {{ $f['last_reason'] }} @endif</td><td>{{ $f['stored_versions'] }}</td><td>{{ $f['latest_scheduled_receipt']['integrity'] ?? 'Belum ada' }}</td></tr>
@endforeach
</tbody></table></div>
<p class="caption">Bukti batch mencatat jalur perintah, bukan pengesahan scheduler sistem operasi.</p>
<div class="tablewrap"><table><thead><tr><th>Antrean historis</th><th>Kebijakan</th><th>Pekerjaan tersimpan</th><th>Jadwal antrean (UTC)</th></tr></thead><tbody>
@foreach($r['queues'] as $source=>$q)<tr><td>{{ $source }}</td><td>{{ $q===null?'Perlu ditinjau':($q['enabled']?'Aktif':'Nonaktif') }} @if(($q['provider_status']??null)==='BLOCKED_COST') · Biaya dihentikan @endif</td><td>@foreach(($q['jobs'] ?? []) as $state=>$count){{ $state }}: {{ $count }} · @endforeach</td><td>{{ !empty($q['enabled'])?($q['next_due_at']??'Belum ada jadwal'):'Nonaktif' }} @if(!empty($q['enabled'])&&!empty($q['policy_next_at']))<br><span class="caption">Batas kebijakan: {{ $q['policy_next_at'] }}</span>@endif @if(!empty($q['enabled'])&&!empty($q['provider_network_not_before']))<br><span class="caption">Batas akses jaringan penyedia: {{ $q['provider_network_not_before'] }} UTC</span>@endif</td></tr>@endforeach
</tbody></table></div>
</section>
<section class="panel"><h2>Penelitian prospektif</h2>
<p>Kandidat fold: {{ $r['validation']['fold_candidates'] ?? 'Belum terverifikasi' }}. Bukan hasil pengujian model nyata.</p>
@forelse($r['recent_protocols_max5'] as $p)
@if($p)<p>Protokol #{{ $p['protocol_id'] }} · {{ $p['status'] }} · {{ $p['audit']['phase'] }} · {{ $p['audit']['shadow_matured'] }}/{{ $p['audit']['shadow_issued'] }} outcome.</p>@else<p>Protokol perlu ditinjau.</p>@endif
@empty<p>Belum ada protokol penelitian tersimpan.</p>@endforelse
<p>Keputusan: ABSTAIN. Tidak ada izin prediksi, pelatihan atau transaksi otomatis.</p>
</section>
<section class="panel"><h2>Persyaratan penyelesaian master roadmap</h2>
<div class="tablewrap"><table><thead><tr><th>Kapabilitas</th><th>Status</th><th>Bukti yang masih diperlukan</th></tr></thead><tbody>
@foreach($r['gaps'] as $g)<tr><td>{{ $g['id'] }} — {{ $g['name'] }}</td><td>{{ $g['status']==='OPEN'?'Terbuka':'Diterima dalam lingkup terdokumentasi' }}</td><td>{{ $g['remaining'] }}</td></tr>@endforeach
</tbody></table></div>
@if($r['probe_errors'])<p>Beberapa pemeriksaan memerlukan tinjauan: {{ implode(', ',array_keys($r['probe_errors'])) }}.</p>@endif
<p class="caption" style="overflow-wrap:anywhere">Hash laporan: {{ $r['report_sha256'] }}</p></section>
</div>
@endsection
