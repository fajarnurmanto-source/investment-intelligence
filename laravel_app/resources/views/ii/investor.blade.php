@extends('ii.layout')
@section('title','Investor Mode')
@section('surface','ii-light-content')
@push('styles')
<style>
.investor{display:grid;gap:18px;max-width:1180px;margin:auto;min-width:0}.investor .scope{display:grid;grid-template-columns:minmax(0,2fr) minmax(0,1fr) minmax(0,1fr) auto;gap:12px;align-items:end}.investor .scope .field{margin:0}.investor .panel{min-width:0}.investor .evidence{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.investor .evidence article{border:1px solid var(--line);border-radius:12px;padding:14px;overflow-wrap:anywhere}.investor .steps{display:flex;flex-wrap:wrap;gap:8px}.investor .steps a{padding:8px 12px;border:1px solid var(--line);border-radius:9px}.investor table{min-width:620px}.investor .hash{overflow-wrap:anywhere;word-break:break-all}.investor .pager{display:flex;gap:12px;flex-wrap:wrap;align-items:center}.investor .selected{border-left:3px solid var(--cyan)}@media(max-width:760px){.investor .scope,.investor .evidence{grid-template-columns:minmax(0,1fr)}}
</style>
@endpush
@section('content')
@php($valueLabels = ['revenue_reported'=>'Pendapatan','cost_reported'=>'Beban pokok','gross_profit_reported'=>'Laba kotor','operating_profit_reported'=>'Laba operasi','net_income_reported'=>'Laba bersih','parent_net_income_reported'=>'Laba pemilik entitas induk','basic_eps_reported'=>'Laba per saham dasar','current_assets_reported'=>'Aset lancar','noncurrent_assets_reported'=>'Aset tidak lancar','total_assets_reported'=>'Total aset','current_liabilities_reported'=>'Liabilitas jangka pendek','noncurrent_liabilities_reported'=>'Liabilitas jangka panjang','total_liabilities_reported'=>'Total liabilitas','parent_equity_reported'=>'Ekuitas entitas induk','total_equity_reported'=>'Total ekuitas','book_value_per_share_reported'=>'Nilai buku per saham','monthly_revenue_reported'=>'Pendapatan bulan ini','previous_month_revenue_reported'=>'Pendapatan bulan sebelumnya','prior_year_month_revenue_reported'=>'Pendapatan bulan sama tahun lalu','month_change_pct_reported'=>'Perubahan bulanan (%)','year_change_pct_reported'=>'Perubahan tahunan (%)','cumulative_revenue_reported'=>'Pendapatan kumulatif','prior_year_cumulative_revenue_reported'=>'Pendapatan kumulatif tahun lalu','cumulative_change_pct_reported'=>'Perubahan kumulatif (%)'])
<div class="investor">
<header>
<p class="eyebrow">Investor Mode · Pencarian berbasis bukti</p>
<h1>Temukan peluang investasi</h1>
<p class="lead">Tentukan negara, cari perusahaan, lalu periksa bukti yang sudah tersimpan. II belum memberikan peringkat peluang atau prediksi return yang tervalidasi.</p>
<div class="boundary">Keputusan saat ini: ABSTAIN — bukti belum memenuhi syarat prediksi. Tidak ada instruksi beli/jual atau transaksi otomatis.</div>
</header>
<section class="panel" aria-labelledby="investor-scope">
<h2 id="investor-scope">1. Tentukan ruang lingkup</h2>
<form method="GET" action="{{ route('ii.investor') }}" class="scope">
<div class="field"><label for="investor-q">Nama perusahaan atau kode saham</label><input id="investor-q" name="q" value="{{ $q }}" maxlength="128" placeholder="Contoh: 2330 atau AAPL"></div>
<div class="field"><label for="investor-basis">Dasar negara</label><select id="investor-basis" name="country_basis">@foreach($basisLabels as $key=>$label)<option value="{{ $key }}" @selected($basis===$key)>{{ $label }}</option>@endforeach</select></div>
<div class="field"><label for="investor-country">Negara</label><select id="investor-country" name="country"><option value="ALL" @selected($country==='ALL')>Semua negara</option><option value="UNKNOWN" @selected($country==='UNKNOWN')>Belum diketahui</option>@foreach($countryLabels+array_fill_keys(array_filter(array_unique(array_merge(array_keys($result['counts']??[]),[$country])),fn($c)=>!in_array($c,['UNKNOWN','ALL'],true)), '') as $code=>$label)<option value="{{ $code }}" @selected($country===$code)>{{ $label?:$code }}</option>@endforeach</select></div>
<button type="submit">Cari kandidat</button>
</form>
<p class="caption">Negara kantor pusat, domisili hukum, dan lokasi bursa berbeda. Negara yang belum diketahui tidak diasumsikan. Sektor, horizon, modal dan risiko akan digunakan setelah fitur terkait terintegrasi; belum memengaruhi hasil ini.</p>
</section>
@foreach($errors as $error)<p class="boundary">{{ $error }}</p>@endforeach
@if($detail)
<section class="panel selected" id="evidence" aria-labelledby="investor-evidence">
<p class="eyebrow">3. Periksa bukti kandidat</p><h2 id="investor-evidence">{{ $detail['candidate']['identity'] }} · {{ $detail['candidate']['name'] }}</h2>
<p class="boundary">ABSTAIN · Belum ada expected net return yang dapat dipertanggungjawabkan. Bukti di bawah bersifat penelitian, bukan valuasi atau prediksi tervalidasi.</p>
@foreach($detail['errors'] as $error)<p class="caption">{{ $error }}</p>@endforeach
<div class="evidence">
<article><h3>Harga historis</h3>
@if($detail['history'])
<p class="caption">Cutoff UTC eksklusif {{ $detail['history']['as_of'] }} · rentang {{ $detail['history']['from'] }} s.d. {{ $detail['history']['to'] }}</p>
@forelse($detail['history']['series'] as $s)
<p><strong>{{ $s['source'] }}</strong><br>{{ $s['currency'] }} {{ $s['close'] }} · {{ $s['last_date'] }}<br><span class="caption">{{ $s['observations'] }} observasi · {{ $s['price_basis'] }} · {{ $s['integrity'] }}</span></p>
<details><summary>Jejak bukti</summary><p class="caption hash">{{ $s['last_source_sha256']??'Hash tidak tersedia pada baris' }}</p><p class="caption">Diamati lokal: {{ $s['locally_observed_at']??'Tidak tersedia' }}</p></details>
@empty<p>Belum ada seri lokal pada rentang dan cutoff ini.</p>@endforelse
@if($detail['history']['source_errors'])<p class="caption">Sebagian sumber perlu diperiksa. Seri tidak digabungkan.</p>@endif
@else<p>Riwayat belum tersedia untuk diperiksa.</p>@endif
</article>
<article><h3>Fundamental emiten</h3>
@forelse($detail['fundamentals'] as $label=>$f)
<p><strong>{{ $label }}</strong> · {{ !empty($f['row']) ? 'Bukti dilaporkan sumber' : 'Belum tersedia / perlu diperiksa' }}<br><span class="caption">{{ $f['locally_observed_at']??'Waktu observasi belum tersedia' }}</span></p>
@if(!empty($f['row']))
<details><summary>Nilai yang dilaporkan dan sumber</summary><p class="caption">Periode dan satuan sebagaimana dilaporkan, bukan otomatis TTM atau valuasi.</p>
<p class="caption">Tanggal laporan: {{ $f['row']['report_date']??'Belum tersedia' }} @if(isset($f['row']['fiscal_year_reported'])) · FY{{ $f['row']['fiscal_year_reported'] }} Q{{ $f['row']['quarter_reported'] }} @elseif(isset($f['row']['month_reported'])) · {{ $f['row']['month_reported'] }} @endif. Bukti fundamental terbaru, berbeda dari cutoff historis harga di sebelahnya.</p><dl>@foreach(($f['row']['values']??[]) as $key=>$value)<dt>{{ $valueLabels[$key]??$key }}</dt><dd>{{ $value??'Belum tersedia' }}</dd>@endforeach</dl><p class="caption hash">{{ $f['source_sha256']??'' }}</p><p class="caption hash">{{ $f['source_url']??'' }}</p></details>
@endif
@empty<p>Bukti fundamental terpadu untuk bursa ini belum tersedia.</p>@endforelse
</article>
<article><h3>Ekonomi dan berita</h3><p>Belum ada keterkaitan peristiwa dan dampak terhadap kandidat yang terverifikasi dalam tampilan ini. Negara bursa bukan bukti paparan ekonomi.</p><a href="{{ route('ii.macro.index') }}">Telusuri ekonomi makro</a></article>
<article><h3>Keputusan dan risiko</h3><p>Belum ada expected net return, probabilitas, atau alokasi yang tervalidasi. Jangan menyamakan data tersedia dengan peluang investasi.</p><a href="{{ route('ii.product-readiness') }}">Lihat kesiapan penelitian</a></article>
</div>
</section>
@endif
<section class="panel" aria-labelledby="investor-list">
<h2 id="investor-list">2. Kandidat untuk diteliti</h2>
@if($result!==null)
<p class="caption">{{ $result['total'] }} kandidat cocok dalam katalog lokal; {{ $result['unknown'] }} kandidat memiliki negara yang belum diketahui untuk dasar pilihan. Urutan identitas, bukan peringkat keuntungan atau cakupan seluruh pasar.</p>
@if(!$result['rows'])<p>Belum ada kandidat yang cocok pada halaman ini. Ubah negara atau kata pencarian.</p>@else
<div class="tablewrap"><table><thead><tr><th>Identitas</th><th>Perusahaan</th><th>Negara sesuai dasar</th><th>Sumber kandidat</th><th>Bukti</th></tr></thead><tbody>
@foreach($result['rows'] as $row)
<tr><td>{{ $row['identity'] }}</td><td>{{ $row['name'] }}</td><td>{{ \App\Services\IssuerCountryContext::label($row['country_context'][$basis.'_country']??null) }}</td><td>{{ $row['catalog_source'] }}</td><td><a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$row['identity']]) }}#evidence">Periksa bukti</a></td></tr>
@endforeach
</tbody></table></div>
@endif
<div class="pager"><span>Halaman {{ $result['page'] }} / {{ $result['pages'] }}</span>@if($page>1)<a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page-1]) }}">Sebelumnya</a>@endif @if($page<$result['pages']&&$page<1000)<a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page+1]) }}">Berikutnya</a>@endif</div>
@else<p>Pencarian lokal belum dapat diperiksa; tidak ada hasil pengganti yang dibuat.</p>@endif
</section>
<details class="panel"><summary>Research Mode — alat penelitian lanjutan</summary><p class="caption">Buka modul khusus untuk analisis mendalam. Modul simulasi bukan hasil prediksi investasi.</p><div class="steps"><a href="{{ route('ii.global-market.index') }}">Pasar global</a><a href="{{ route('ii.screener.index') }}">Screener fundamental</a><a href="{{ route('ii.fundamentals.index') }}">Laporan keuangan</a><a href="{{ route('ii.strategy.index') }}">Backtesting</a><a href="{{ route('ii.risk-budget.index') }}">Risiko</a><a href="{{ route('ii.portfolio.index') }}">Simulasi portofolio</a><a href="{{ route('ii.product-readiness') }}">Kesiapan</a></div></details>
</div>
@endsection
