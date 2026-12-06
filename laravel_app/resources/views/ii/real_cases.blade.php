@extends('ii.layout')
@section('title','Kasus riset emiten nyata')
@section('surface','ii-light-content')
@section('content')
<p class="eyebrow">Riset saya · Emiten nyata</p>
<h1>Kasus riset emiten nyata</h1>
<p class="lead">Buka kembali bukti dan hipotesis yang Anda simpan. Data tidak berubah diam-diam saat sumber diperbarui.</p>
<p><a class="button" href="{{ route('ii.investor') }}">Cari emiten untuk riset baru</a> <a href="{{ route('ii.cases.index') }}">Kasus simulasi</a></p>
<div class="boundary">Untuk penelitian pribadi lokal. Kasus tidak memberi izin valuasi, prediksi, pelatihan model atau transaksi. Maksimal 200 kasus tersimpan.</div>
<section class="panel">
<h2>Penelitian tersimpan</h2>
<div class="tablewrap"><table><thead><tr><th>Judul penelitian</th><th>Emiten</th><th>Disimpan (UTC)</th></tr></thead><tbody>
@forelse($cases as $case)
<tr><td><a href="{{ route('ii.real-cases.show',['id'=>$case->id]) }}">{{ $case->title }}</a></td><td>{{ $case->identity }}</td><td>{{ $case->created_at }}</td></tr>
@empty<tr><td colspan="3">Belum ada kasus emiten nyata. Simpan dari dossier Investor Mode.</td></tr>@endforelse
</tbody></table></div>
</section>
@endsection
