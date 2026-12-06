@extends('ii.layout')
@section('title','Kasus riset emiten nyata')
@section('surface','ii-light-content')
@section('content')
<p class="eyebrow">Riset saya · Bukti tersimpan</p>
<h1>{{ $report['case']['title'] }}</h1>
<p class="lead">{{ $report['candidate']['identity'] }} · {{ $report['candidate']['reference_name']??$report['candidate']['name']??'' }}</p>
<p><a href="{{ route('ii.real-cases.index') }}">← Kasus riset tersimpan</a> · <a href="{{ route('ii.investor',['q'=>$report['candidate']['identity'],'country_basis'=>'listing','country'=>'ALL','identity'=>$report['candidate']['identity']]) }}">Periksa bukti terbaru</a></p>
<div class="boundary">ABSTAIN · Bukti tersimpan saat {{ $report['case']['saved_at_utc'] }} UTC. Bukan bukti versi publikasi asli, rekomendasi atau prediksi tervalidasi.</div>
<section class="panel">
<h2>Hipotesis penelitian</h2>
<p style="white-space:pre-wrap;overflow-wrap:anywhere">{{ $report['case']['thesis']?:'Belum ada hipotesis atau pertanyaan.' }}</p>
<a class="button" href="{{ route('ii.real-cases.download',['id'=>$report['case']['id']]) }}">Unduh dossier tersimpan (JSON)</a>
<p class="caption" style="overflow-wrap:anywhere">SHA-256: {{ $sha256 }}</p>
<p class="caption">Unduhan berisi byte yang sama dengan kasus tersimpan, bukan hasil evaluasi ulang.</p>
</section>
<section class="panel">
<h2>Pantau perkembangan bukti</h2>
<p class="caption">Diperiksa otomatis saat kasus dibuka, hanya dari data lokal. Bukti asli, hipotesis dan hash kasus tetap sama. Ini bukan pemantauan seluruh riwayat, alarm transaksi, atau hasil penilaian hipotesis.</p>
@if($monitor)
@php($states=['NEW_SOURCE_VISIBLE'=>'Bukti kini tersedia','NEWER_OBSERVED_CLOSE'=>'Tanggal harga terakhir lebih baru','SAME_DATE_VALUE_CHANGED'=>'Harga pada tanggal sama berubah — periksa sumber','SAME_DATE_ARCHIVE_CHANGED'=>'Versi arsip pada tanggal sama berbeda','NO_CHANGE_IN_TRACKED_HEAD'=>'Tidak berubah pada bukti yang dibandingkan','OLDER_HEAD_REVIEW'=>'Tanggal terbaru mundur — perlu diperiksa','REVIEW_REQUIRED'=>'Perlu diperiksa','NOT_VISIBLE_CURRENT_WINDOW'=>'Tidak terlihat pada cakupan saat ini','NOT_AVAILABLE'=>'Belum tersedia','ISSUER_ROW_CHANGED'=>'Baris laporan emiten berbeda','SAME_ROW_ARCHIVE_CHANGED'=>'Arsip berbeda, baris emiten sama','BASELINE_NOT_CAPTURED'=>'Kasus lama belum menyimpan pengumuman','NOTICE_NOT_IN_SAVED_SAMPLE'=>'Pengumuman terlihat di sampel saat ini, tidak ada pada sampel tersimpan','NO_NEW_NOTICE_IN_BOUNDED_SAMPLE'=>'Tidak ada pengumuman tambahan dalam sampel terbatas'])
<p class="caption">Diperiksa {{ $monitor['checked_at_utc'] }} UTC · harga dengan cutoff {{ $monitor['price_cutoff'] }} UTC, rentang {{ $monitor['price_from'] }}–{{ $monitor['price_to'] }}. Fundamental dan pengumuman menggunakan bukti terbaru.</p>
<div class="tablewrap"><table><thead><tr><th>Bukti</th><th>Perkembangan</th><th>Ketika disimpan</th><th>Saat diperiksa</th></tr></thead><tbody>
@foreach($monitor['items'] as $item)
<tr><td>{{ $item['label'] }}</td><td>{{ $states[$item['status']]??'Perlu diperiksa' }}</td>
@foreach(['saved','current'] as $side)
<td>@if($item['kind']==='price'&&isset($item[$side]['last_date'])){{ $item[$side]['last_date'] }} · {{ $item[$side]['currency'] }} {{ $item[$side]['close'] }}
@elseif($item['kind']==='fundamental'&&isset($item[$side]['status'])){{ $item[$side]['status'] }}
@elseif($item['kind']==='notice'&&isset($item[$side]['visible_notices'])){{ $item[$side]['visible_notices'] }} pengumuman terlihat
@else — @endif</td>
@endforeach
</tr>
@foreach($item['current']['new_to_saved_sample']??[] as $notice)
<tr><td colspan="4">{{ $notice['speech_at_utc'] }} UTC · {{ $notice['title'] }}<br><span class="caption">Diamati {{ $notice['observed_at'] }} UTC; bukan bukti bahwa publikasi terjadi setelah kasus disimpan.</span></td></tr>
@endforeach
@endforeach
</tbody></table></div>
<details><summary>Jejak pemeriksaan perkembangan bukti</summary><p class="caption" style="overflow-wrap:anywhere">SHA-256 laporan pemeriksaan: {{ $monitor['report_sha256'] }}</p><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($monitor,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) }}</pre></details>
@else<p>Pemeriksaan bukti terbaru belum dapat dilakukan. Kasus asli tetap tersedia.</p>@endif
</section>
<section class="panel">
<h2>Riwayat pemantauan terjadwal</h2>
<p class="caption">Maksimal satu pemeriksaan per kasus per hari UTC, satu kasus per siklus. Riwayat terpisah dari dossier asli. Pemeriksaan ulang atas bukti yang sama bukan observasi pasar independen.</p>
@if($monitorSchedule!==null && $monitorHistory!==null)
<p>Status: <strong>{{ $monitorSchedule['enabled']?'Aktif':'Belum diaktifkan' }}</strong> · {{ $monitorSchedule['checked_today'] }} dari {{ $monitorSchedule['cases'] }} kasus diperiksa hari UTC ini.</p>
@forelse($monitorHistory as $check)
<details><summary>{{ $check['checked_at'] }} UTC · {{ $check['entrypoint']==='SCHEDULED_COMMAND'?'Siklus scheduler':'Pemeriksaan manual' }} · {{ ['CHECKED'=>'Tercatat','CHECKED_WITH_REVIEW'=>'Tercatat, perlu pemeriksaan','REVIEW_REQUIRED'=>'Pemeriksaan gagal'][$check['status']] }}</summary>
@if($check['report'])
<p class="caption" style="overflow-wrap:anywhere">SHA-256: {{ $check['report_sha256'] }}</p>
<p class="caption">Perbandingan terhadap bukti saat kasus disimpan, bukan terhadap pemeriksaan sebelumnya.</p>
<pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($check['report'],JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) }}</pre>
@else<p>Pemeriksaan perlu ditinjau; tidak ada hasil pengganti.</p>@endif
</details>
@empty<p>Belum ada riwayat pemeriksaan terjadwal.</p>@endforelse
<p class="caption">Maksimal 10 pemeriksaan terbaru ditampilkan. Riwayat tidak dihapus otomatis. Tidak ada alarm transaksi atau penilaian validitas hipotesis.</p>
@else<p>Riwayat belum dapat diperiksa. Bukti asli tetap tersedia.</p>@endif
</section>
@php($e=$report['evidence'])
<section class="panel">
<h2>Ringkasan bukti saat disimpan</h2>
<h3>Harga historis</h3>
@forelse($e['history']['series']??[] as $s)
<p>{{ $s['source'] }} · {{ $s['last_date'] }} · {{ $s['currency'] }} {{ $s['close'] }} · {{ $s['observations'] }} observasi.</p>
@empty<p>Belum ada seri harga yang dapat diperiksa.</p>@endforelse
<h3>Fundamental</h3>
@forelse($e['fundamentals']??[] as $label=>$f)
<p>{{ $label }}: {{ !empty($f['row'])?'Bukti tersedia':'Bukti belum tersedia atau perlu diperiksa' }}</p>
@empty<p>Belum tersedia.</p>@endforelse
<h3>Rasio keuangan</h3>
@php($labels=['gross_margin_pct'=>'Margin laba kotor (%)','operating_margin_pct'=>'Margin laba operasi (%)','net_margin_pct'=>'Margin laba bersih (%)','current_ratio'=>'Rasio lancar (kali)','liabilities_to_assets_pct'=>'Liabilitas terhadap aset (%)'])
@forelse($e['reviewed_financials']['ratios']??[] as $key=>$v)
<p>{{ $labels[$key]??$key }}: {{ $v===null?'Belum tersedia':number_format($v,2,',','.') }}</p>
@empty<p>Belum ada rasio dengan dasar laporan yang cocok.</p>@endforelse
<h3>Perbandingan indeks dan analisis peristiwa</h3>
@forelse($e['market_comparison']['comparisons']??[] as $c)
<p>{{ $c['source'] }}: @if(!empty($c['measurement'])) selisih perubahan {{ number_format($c['measurement']['difference_pp'],2,',','.') }} poin persentase @else penghitungan ditahan @endif.</p>
@empty<p>Perbandingan belum tersedia.</p>@endforelse
@if(!empty($e['reaction']['measurement']))<p>Perubahan harga sekitar peristiwa: {{ number_format($e['reaction']['measurement']['raw_close_change_pct'],2,',','.') }}%. Bukan hubungan sebab-akibat.</p>@else<p>Belum ada hasil pengukuran peristiwa.</p>@endif
<h3>Ekonomi dan berita</h3>
@if(!empty($e['issuer_notices']))
<h4>Pengumuman material emiten (TWSE)</h4>
@forelse($e['issuer_notices']['events']??[] as $notice)
<p>{{ $notice['speech_at_taipei'] }} Taipei · {{ $notice['title'] }}</p>
@empty<p>Belum ditemukan pengumuman dalam arsip yang diperiksa saat kasus disimpan.</p>@endforelse
@endif
@forelse($e['economic']['sources']??[] as $source)
<p>{{ $source['provider'] }} · {{ count($source['events']) }} publikasi kontekstual.</p>
@empty<p>Belum tersedia.</p>@endforelse
<details><summary>Lihat seluruh data dan jejak sumber tersimpan</summary><pre style="white-space:pre-wrap;overflow-wrap:anywhere">{{ json_encode($e,JSON_PRETTY_PRINT|JSON_UNESCAPED_UNICODE|JSON_UNESCAPED_SLASHES|JSON_THROW_ON_ERROR) }}</pre></details>
</section>
<section class="panel"><h2>Batas penggunaan</h2><p>Penelitian pribadi lokal; hak penggunaan sumber tetap berlaku. Tidak untuk redistribusi atau pelatihan model. Tidak ada izin valuasi, prediksi atau transaksi. Penelitian terbaru harus dilakukan terpisah dari bukti tersimpan.</p></section>
@endsection
