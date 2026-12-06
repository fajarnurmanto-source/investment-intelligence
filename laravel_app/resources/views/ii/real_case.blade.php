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
