@extends('ii.layout')
@section('title','Investor Mode')
@section('surface','ii-light-content')
@push('styles')
<style>
.investor{display:grid;gap:18px;max-width:1180px;margin:auto;min-width:0}.investor .scope{display:grid;grid-template-columns:minmax(0,1.3fr) minmax(175px,1fr) minmax(120px,.8fr);gap:12px;align-items:end}.investor .scope .field{margin:0;min-width:0}.investor .scope button{grid-column:1/-1;justify-self:end}.investor .scope select{width:100%}.investor .notice-list{margin:6px 0;padding-left:18px}.investor .notice-list li{margin-bottom:10px}.investor .panel{min-width:0}.investor .evidence{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:12px}.investor .evidence article{border:1px solid var(--line);border-radius:12px;padding:14px;overflow-wrap:anywhere}.investor .steps{display:flex;flex-wrap:wrap;gap:8px}.investor .steps a{padding:8px 12px;border:1px solid var(--line);border-radius:9px}.investor table{min-width:620px}.investor .hash{overflow-wrap:anywhere;word-break:break-all}.investor .pager{display:flex;gap:12px;flex-wrap:wrap;align-items:center}.investor .selected{border-left:3px solid var(--cyan)}.investor .candidate-list>summary{cursor:pointer;font-weight:600}.investor .candidate-list[open]>summary{margin-bottom:12px}.investor .candidate-list .tablewrap{max-height:28rem;overflow:auto}.investor .candidate-list thead th{position:sticky;top:0;z-index:1;background:var(--surface,#fff)}.investor .evidence{align-items:start}.investor .evidence .news-context{grid-column:1/-1}.investor .notice-text{white-space:pre-wrap;overflow-wrap:anywhere;max-height:18rem;overflow:auto;padding:8px;border:1px solid var(--line);border-radius:8px}.investor .evidence-nav{margin:12px 0}.investor .reaction-jump{margin:8px 0}@media(max-width:960px){.investor .scope,.investor .evidence{grid-template-columns:minmax(0,1fr)}}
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
<p class="caption">Negara kantor pusat, domisili hukum, dan lokasi bursa berbeda. Untuk mencari saham yang tercatat di bursa suatu negara, pilih dasar negara Lokasi bursa. Negara kantor pusat atau domisili yang belum diketahui tidak diasumsikan. Sektor, horizon, modal dan risiko akan digunakan setelah fitur terkait terintegrasi; belum memengaruhi hasil ini.</p>
</section>
@foreach($catalogErrors as $error)<p class="boundary">{{ $error }}</p>@endforeach
<section class="panel" aria-labelledby="investor-list">
<h2 id="investor-list">2. Kandidat untuk diteliti</h2>
@if($result!==null)
<p class="caption">{{ $result['total'] }} kandidat cocok dalam katalog lokal; {{ $result['unknown'] }} kandidat memiliki negara yang belum diketahui untuk dasar pilihan. Urutan identitas, bukan peringkat keuntungan atau cakupan seluruh pasar.</p>
@if(!$result['rows'])<p>Belum ada kandidat yang cocok pada halaman ini. Ubah negara atau kata pencarian.</p>@else
<details class="candidate-list" id="candidate-list" @if(!$detail) open @endif><summary>{{ $detail?'Tampilkan kembali daftar kandidat':'Daftar kandidat pada halaman ini' }} ({{ count($result['rows']) }})</summary>
<div class="tablewrap"><table><thead><tr><th>Identitas</th><th>Perusahaan</th><th>Negara sesuai dasar</th><th>Sumber kandidat</th><th>Bukti</th></tr></thead><tbody>
@foreach($result['rows'] as $row)
<tr><td>{{ $row['identity'] }}</td><td>{{ $row['reference_name']??$row['name'] }} @if(!empty($row['reference_name'])&&$row['reference_name']!==$row['name'])<br><span class="caption">{{ $row['name'] }}</span>@endif</td><td>{{ \App\Services\IssuerCountryContext::label($row['country_context'][$basis.'_country']??null) }}</td><td>{{ $row['catalog_source'] }}</td><td><a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$row['identity']]) }}#evidence">Periksa bukti</a></td></tr>
@endforeach
</tbody></table></div>
</details>
@endif
<div class="pager"><span>Halaman {{ $result['page'] }} / {{ $result['pages'] }}</span>@if($page>1)<a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page-1]) }}">Sebelumnya</a>@endif @if($page<$result['pages']&&$page<1000)<a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page+1]) }}">Berikutnya</a>@endif</div>
@else<p>Pencarian lokal belum dapat diperiksa; tidak ada hasil pengganti yang dibuat.</p>@endif
</section>
@if($detail)
<section class="panel selected" id="evidence" aria-labelledby="investor-evidence">
<p class="eyebrow">3. Periksa bukti kandidat</p><h2 id="investor-evidence">{{ $detail['candidate']['identity'] }} · {{ $detail['candidate']['reference_name']??$detail['candidate']['name'] }}</h2>
@if(!empty($detail['candidate']['reference_name'])&&$detail['candidate']['reference_name']!==$detail['candidate']['name'])<p class="caption">Nama pada katalog sumber: {{ $detail['candidate']['name'] }}</p>@endif
<nav class="steps evidence-nav" aria-label="Navigasi bukti emiten"><a href="#market-evidence">Harga</a><a href="#financial-evidence">Fundamental</a><a href="#issuer-news">Pengumuman dan berita</a><a href="#index-evidence">Indeks pasar</a><a href="#reaction">Analisis peristiwa</a></nav>
<p class="boundary">ABSTAIN · Belum ada expected net return yang dapat dipertanggungjawabkan. Bukti di bawah bersifat penelitian, bukan valuasi atau prediksi tervalidasi.</p>
@foreach($detail['errors'] as $error)<p class="caption">{{ $error }}</p>@endforeach
<p><a class="button" href="{{ route('ii.investor',array_merge(['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$detail['candidate']['identity'],'export'=>'dossier'],$detail['reaction_selection']??[],$detail['dividends']['historical']['study']['cost_assumptions']??[])) }}">Unduh dossier riset emiten (JSON)</a></p>
<p class="caption">Untuk penelitian pribadi lokal; dievaluasi ulang saat diunduh, bukan salinan historis layar ini. Hak penggunaan sumber tetap berlaku. Tidak ada izin redistribusi atau pelatihan model.</p>
<details class="panel" @if($caseErrors->isNotEmpty()) open @endif><summary>Simpan sebagai kasus riset</summary>
<p class="caption">Simpan evaluasi lokal terbaru beserta hipotesis Anda. Hasil tidak diperbarui diam-diam; kasus bukan rekomendasi investasi.</p>
<form method="POST" action="{{ route('ii.investor.save-case') }}">
@csrf
@foreach(array_merge(['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$detail['candidate']['identity']],$detail['reaction_selection']??[],$detail['dividends']['historical']['study']['cost_assumptions']??[]) as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
<div class="field"><label for="case-title">Judul penelitian</label><input id="case-title" name="title" required maxlength="120" value="{{ $caseForm['title']??('Riset '.$detail['candidate']['identity']) }}"></div>
<div class="field"><label for="case-thesis">Hipotesis atau pertanyaan penelitian (opsional)</label><textarea id="case-thesis" name="thesis" maxlength="1000" rows="3">{{ $caseForm['thesis']??'' }}</textarea></div>
<button type="submit">Simpan kasus riset</button>
</form>
@foreach($caseErrors->all() as $message)<p class="error" role="alert">{{ $message }}</p>@endforeach
<p><a href="{{ route('ii.real-cases.index') }}">Buka kasus riset emiten nyata</a></p>
</details>

<div class="evidence">
<article id="market-evidence"><h3>Harga historis</h3>
@if($detail['history'])
<p class="caption">Cutoff UTC eksklusif {{ $detail['history']['as_of'] }} · rentang {{ $detail['history']['from'] }} s.d. {{ $detail['history']['to'] }}</p>
@forelse($detail['history']['series'] as $s)
<p><strong>{{ $s['source']==='TWSE_MONTHLY'?'Harga harian dari arsip bulanan TWSE':($s['source']==='TWSE_DAILY'?'Harga harian dari publikasi harian TWSE':$s['source']) }}</strong><br>{{ $s['currency'] }} {{ $s['close'] }} · {{ $s['last_date'] }}<br><span class="caption">{{ $s['observations'] }} observasi · {{ $s['price_basis']==='SOURCE_REPORTED_UNVERIFIED'?'Basis penyesuaian belum diverifikasi':'Basis harga sesuai sumber' }} · {{ $s['integrity']==='RAW_HASH_VERIFIED'?'Integritas arsip terverifikasi':'Bukti sesuai lingkup pemeriksaan' }}</span></p>
<details><summary>Jejak bukti</summary><p class="caption">{{ $s['price_basis'] }} · {{ $s['integrity'] }}</p><p class="caption hash">{{ $s['last_source_sha256']??'Hash tidak tersedia pada baris' }}</p><p class="caption">Diamati lokal: {{ $s['locally_observed_at']??'Tidak tersedia' }}</p></details>
@empty<p>Belum ada seri lokal pada rentang dan cutoff ini.</p>@endforelse
@if($detail['history']['source_errors'])<p class="caption">Sebagian sumber perlu diperiksa. Seri tidak digabungkan.</p>@endif
@if(!empty($detail['history']['overlap_review']['pairs']))
<details><summary>Perbandingan konsistensi antarseri</summary>
<p class="caption">Perbandingan nilai yang dilaporkan pada tanggal yang sama, bukan verifikasi kesetaraan basis harga, identitas atau independensi sumber. Tidak memilih harga kanonik dan tidak menggabungkan seri.</p>
@foreach($detail['history']['overlap_review']['pairs'] as $pair)
<p><strong>{{ implode(' / ',$pair['sources']) }}</strong> · {{ $pair['shared_dates'] }} tanggal bersama<br>
<span class="caption">{{ ['REPORTED_VALUE_DIFFERENCE'=>'Ada perbedaan nilai yang dilaporkan','REPORTED_VALUES_AGREE'=>'Nilai yang dilaporkan sama','NO_OVERLAP'=>'Tidak ada tanggal bersama','CURRENCY_NOT_COMPARABLE'=>'Mata uang berbeda','BASIS_NOT_COMPARABLE'=>'Basis harga berbeda'][$pair['status']]??'Perlu pemeriksaan' }}. @if($pair['reported_difference_dates']!==null){{ $pair['reported_difference_dates'] }} tanggal berbeda. @endif</span></p>
@foreach($pair['examples'] as $example)<p class="caption">{{ $example['date'] }} · {{ implode(', ',$example['fields']) }}</p>@endforeach
@endforeach
</details>
@endif
@if(!empty($detail['history']['isin_issuer_evidence']))
@php($gleif=$detail['history']['isin_issuer_evidence'])
<details><summary>Pemetaan ISIN dan LEI emiten</summary>
<p>ISIN {{ $gleif['isin'] }} · {{ ['NO_LOCAL_MAPPING'=>'Arsip pemetaan belum tersedia','NO_MATCH_REPORTED'=>'Tidak ada hasil menurut sumber','CURRENT_ISSUER_RELATION_ONLY'=>'Relasi emiten saat diamati','AMBIGUOUS_ISSUER_RELATION'=>'Lebih dari satu kandidat emiten','ATTESTED_ISSUER_DISAGREEMENT'=>'Berbeda dengan identitas emiten yang diatestasi'][$gleif['status']]??'Perlu pemeriksaan' }}</p>
<p class="caption">Kaitan ticker–ISIN berasal dari atestasi pemilik; GLEIF melaporkan relasi ISIN–LEI saat diamati, bukan bukti riwayat pencatatan atau kesinambungan sekuritas.</p>
@foreach($gleif['rows'] as $row)<p>{{ $row['legal_name'] }} · LEI {{ $row['lei'] }}<br><span class="caption">{{ $row['legal_jurisdiction_reported'] }} · {{ $row['entity_status_reported'] }} · {{ $row['registration_status_reported'] }}</span></p>@endforeach
@if(!empty($gleif['change_review']))
<p class="caption">Riwayat lokal: {{ $gleif['change_review']['distinct_content_versions'] }} versi arsip · {{ $gleif['change_review']['total_observations'] }} observasi. @if($gleif['change_review']['review_required']) Perubahan material relasi ISIN–LEI; perlu pemeriksaan, bukan bukti tanggal perubahan efektif. @else {{ ['SINGLE_OBSERVED_VERSION'=>'Satu versi teramati','STABLE_OBSERVED_MAPPING'=>'Pemetaan sama pada observasi berulang','CONTEXT_VARIATION_ONLY'=>'Perubahan konteks yang dilaporkan','REPRESENTATION_VARIATION_ONLY'=>'Perubahan representasi arsip saja'][$gleif['change_review']['status']]??'Perlu pemeriksaan' }}. @endif</p>
@endif
@if($gleif['source_sha256'])<p class="caption">Diamati {{ $gleif['observed_at'] }} UTC · {{ $gleif['rights_reference'] }}</p><p class="caption hash">{{ $gleif['source_sha256'] }}</p>@endif
</details>
@endif
@foreach(['figi_pair_evidence','figi_composite_evidence'] as $figiKey)
@if(!empty($detail['history'][$figiKey]))
@php($figi=$detail['history'][$figiKey])
<details><summary>{{ $figi['query_scope']==='EXACT_MIC'?'Pemeriksaan ticker–ISIN melalui FIGI':'Referensi FIGI komposit AS' }}</summary>
<p>{{ $figi['identity']??($figi['ticker'].' · US composite') }} · {{ $figi['isin'] }} · {{ ['NO_LOCAL_MAPPING'=>'Arsip belum tersedia','CURRENT_PAIR_CORROBORATED'=>'Kedua permintaan menghasilkan FIGI yang sama','CURRENT_COMPOSITE_PAIR_CORROBORATED'=>'FIGI komposit konsisten; bukan bukti MIC','NO_MATCH_REPORTED'=>'Salah satu permintaan tidak menghasilkan kandidat','DISJOINT_FIGI_CANDIDATES'=>'Kandidat FIGI berbeda','AMBIGUOUS_FIGI_CANDIDATES'=>'Kandidat perlu diperiksa'][$figi['status']]??'Perlu pemeriksaan' }}</p>
@foreach($figi['shared_figis'] as $id)<p class="caption">FIGI bersama: {{ $id }}</p>@endforeach
<p class="caption">Kandidat ticker: {{ $figi['ticker_candidate_count'] }} · kandidat ISIN: {{ $figi['isin_candidate_count'] }}. {{ $figi['query_scope']==='EXACT_MIC'?'Ruang lingkup MIC yang sama.':'Kode komposit US, bukan MIC, domisili atau bursa pencatatan.' }} Tidak membuktikan riwayat pencatatan, status aktif atau kesinambungan identitas.</p>
@if(!empty($figi['change_review']))
<p class="caption">Riwayat lokal: {{ $figi['change_review']['distinct_content_versions'] }} versi arsip · {{ $figi['change_review']['total_observations'] }} observasi. @if($figi['change_review']['review_required']) Perubahan material kandidat FIGI; perlu pemeriksaan, bukan bukti tanggal perubahan efektif. @else {{ ['SINGLE_OBSERVED_VERSION'=>'Satu versi teramati','STABLE_OBSERVED_MAPPING'=>'Pemetaan sama pada observasi berulang','CONTEXT_VARIATION_ONLY'=>'Perubahan konteks yang dilaporkan','REPRESENTATION_VARIATION_ONLY'=>'Perubahan representasi arsip saja'][$figi['change_review']['status']]??'Perlu pemeriksaan' }}. @endif</p>
@endif
@if($figi['source_sha256'])<p class="caption">Diamati {{ $figi['observed_at'] }} UTC · <span class="hash">{{ $figi['source_sha256'] }}</span></p>@endif
</details>
@endif
@endforeach
@if(!empty($detail['historical_action_review']['series']))
<details><summary>Pemeriksaan penyesuaian historis per seri</summary>
<p class="caption">Memerlukan basis harga mentah, bukti identitas dan lifecycle, kalender, aksi korporasi, serta satuan kas yang sesuai. Perhitungan dari bukti yang diatestasi pemilik bukan total return terverifikasi independen.</p>
@foreach($detail['historical_action_review']['series'] as $ar)
<p><strong>{{ $ar['source'] }}</strong> · {{ $ar['from'] }}–{{ $ar['to'] }}<br>
@if($ar['owner_attested_compounded_return']!==null)
{{ number_format(100*$ar['owner_attested_compounded_return'],2,',','.') }}% · perhitungan riset teratestasi, {{ $ar['calculated_transitions'] }} transisi
@else<span class="caption">{{ ['HOLD_REPORTED_PRICE_DISAGREEMENT'=>'Ada perbedaan harga yang perlu diperiksa','HOLD_PRICE_BASIS'=>'Basis harga belum memenuhi syarat','HOLD_IDENTITY_OR_LIFECYCLE'=>'Identitas atau lifecycle belum lengkap','HOLD_ISSUER_RELATION_REVIEW'=>'Relasi ISIN–LEI memerlukan pemeriksaan','HOLD_FIGI_PAIR_REVIEW'=>'Relasi ticker–ISIN perlu diperiksa','HOLD_MISSING_OR_CONFLICTING_COVERAGE'=>'Bukti kalender atau aksi belum lengkap / bertentangan','HOLD_CASH_CURRENCY'=>'Mata uang kas tidak terverifikasi','HOLD_UNSUPPORTED_OR_INCOMPLETE_TRANSITION'=>'Ada transisi yang tidak didukung','HOLD_ACTION_SESSION'=>'Tanggal aksi tidak cocok dengan sesi','INSUFFICIENT'=>'Observasi belum cukup','REVIEW_REQUIRED'=>'Perlu pemeriksaan'][$ar['status']]??'Perhitungan ditahan' }}</span>@endif
</p>
@endforeach
</details>
@endif
@if(!empty($detail['linked_bulk']))
<details><summary>Arsip konstituen global historis</summary>
<p class="caption">Sampel arsip lama {{ $detail['linked_bulk']['from'] }}–{{ $detail['linked_bulk']['to'] }}. Tidak disambung dengan harga terkini. Ticker yang sama bukan bukti identitas historis.</p>
@forelse($detail['linked_bulk']['candidates'] as $link)
<p><strong>{{ $link['candidate'] }}</strong> · {{ $link['observations'] }} observasi · {{ ['OWNER_ATTESTED_LINK_RESEARCH_ONLY'=>'Kaitan teratestasi untuk riset','HOLD_IDENTITY_OR_LIFECYCLE'=>'Kaitan identitas atau lifecycle ditahan','NO_LOCAL_SERIES'=>'Arsip belum tersedia','NO_LOCAL_OBSERVATIONS'=>'Tidak ada observasi pada rentang','REVIEW_REQUIRED'=>'Perlu pemeriksaan'][$link['status']]??'Perlu pemeriksaan' }}.</p>
@if($link['source_sha256'])<p class="caption hash">{{ $link['source_sha256'] }}</p>@endif
@empty<p class="caption">{{ $detail['linked_bulk']['status']==='HOLD_MAPPING_INDEX_INCOMPLETE'?'Indeks referensi belum lengkap; pemeriksaan kaitan ditahan.':($detail['linked_bulk']['status']==='HOLD_MAPPING_SCAN_LIMIT'?'Batas pemeriksaan kaitan tercapai; tidak ada promosi identitas.':'Belum ada kaitan kandidat yang diatestasi pada rentang ini.') }}</p>@endforelse
</details>
@endif
@if($detail['market_coverage'])
@php($coverage=$detail['market_coverage'])
<details><summary>Cakupan data dan kandidat pemulihan</summary>
<p class="caption">{{ count($coverage['observed_index_dates']) }} tanggal indeks teramati dalam {{ $coverage['index_versions_examined'] }} versi arsip; bukan kalender perdagangan lengkap. {{ count($coverage['uncovered_observed_dates']) }} tanggal belum tercakup oleh seri harga terverifikasi pada cutoff.</p>
@if($coverage['index_conflicts'])<p>Versi indeks atau jadwal perdagangan bertentangan pada sebagian tanggal; perlu peninjauan.</p>@foreach($coverage['index_conflicts'] as $date=>$reason)<p class="caption">{{ $date }} · {{ ['INDEX_VERSION_CONFLICT'=>'Nilai indeks berbeda','INDEX_SCHEDULE_CONFLICT'=>'Indeks teramati, tetapi jadwal resmi menyatakan tidak ada perdagangan','SCHEDULE_VERSION_CONFLICT'=>'Versi jadwal resmi bertentangan'][$reason]??'Perlu pemeriksaan' }}</p>@endforeach @endif
@if(!empty($coverage['index_reference_errors'])||!empty($coverage['schedule_reference_errors']))<p>Arsip indeks atau jadwal perlu diperiksa; pemulihan otomatis ditahan.</p>@endif
@foreach($coverage['uncovered_observed_dates'] as $gap)<p>{{ $gap['date'] }} · {{ ['NO_LOCAL_DAILY_ARCHIVE'=>'Arsip harian belum tersedia','ISSUER_NOT_IN_DAILY_SOURCE'=>'Kode tidak ada pada sumber harian','ROW_EXCLUDED_BY_VALIDATION'=>'Baris tidak lolos validasi','OBSERVED_AFTER_CUTOFF'=>'Arsip baru diamati setelah cutoff','VALID_ROW_AVAILABLE'=>'Baris ada, pembaca perlu diperiksa','REVIEW_REQUIRED'=>'Perlu pemeriksaan'][$gap['daily_status']]??'Perlu pemeriksaan' }}</p>@endforeach
@foreach(($coverage['identity_recovery_holds']??[]) as $day=>$hold)<p class="caption">{{ $day }} · Pemulihan ditahan karena bukti identitas sekuritas atau lifecycle perlu diperiksa ({{ $hold['status'] }}).</p>@endforeach
<p class="caption">{{ count($coverage['recovery_candidates']) }} kandidat pemulihan melalui sumber alternatif yang gratis dan berkuota. Belum tentu tersedia; pemulihan terpisah dari seri resmi, tanpa backdating. Membuka halaman tidak melakukan akuisisi.</p>
@if($coverage['calendar_notice'])<p class="caption">Jadwal resmi tercatat {{ $coverage['calendar_notice']['first_date'] }}–{{ $coverage['calendar_notice']['last_date'] }} ({{ $coverage['calendar_notice']['entries'] }} entri; bukan bukti kalender lengkap).</p>@endif
</details>
@endif
@else<p>Riwayat belum tersedia untuk diperiksa.</p>@endif
</article>
@if(!empty($detail['issuer_lifecycle']))
<article><h3>Riwayat pencatatan dan tindakan korporasi</h3>
<p class="caption">Bukti berdasarkan kode dalam maksimal lima observasi terakhir per sumber sebelum cutoff {{ $detail['issuer_lifecycle']['as_of'] }} UTC. Bukan verifikasi identitas historis, pelaksanaan tindakan, atau total return. Tidak menemukan catatan bukan berarti tidak ada kejadian.</p>
@foreach($detail['issuer_lifecycle']['sources'] as $source=>$lifecycle)
<details><summary>{{ ['TWSE_LISTINGS'=>'Pencatatan emiten','TWSE_DELISTINGS'=>'Penghapusan pencatatan','TWSE_ACTION_NOTICES'=>'Pengumuman aksi korporasi'][$source]??$source }} · {{ ['SOURCE_REPORTED_ONLY'=>'Bukti sumber tersedia','NO_MATCH_IN_BOUNDED_SAMPLE'=>'Tidak ditemukan dalam sampel','MISSING'=>'Arsip belum tersedia','REVIEW_REQUIRED'=>'Perlu pemeriksaan'][$lifecycle['status']]??'Perlu pemeriksaan' }}</summary>
@foreach($lifecycle['rows'] as $entry)
@php($lr=$entry['row'])
<p><strong>{{ $lr['name'] }}</strong> · {{ ['LISTING_RECORD_REPORTED'=>'Catatan pencatatan','DELISTING_REPORTED'=>'Penghapusan pencatatan dilaporkan','DIVIDEND_NOTICE'=>'Pengumuman dividen','RIGHTS_NOTICE'=>'Pengumuman hak','COMBINED_NOTICE'=>'Pengumuman gabungan'][$lr['kind']]??'Bukti sumber' }}</p>
@if($lr['kind']==='LISTING_RECORD_REPORTED')
<p class="caption">Kolom ListingDate: {{ $lr['listing_date_field_reported']??'Tidak tersedia' }} · kolom ApprovedListingDate: {{ $lr['approved_listing_date_field_reported']??'Tidak tersedia' }}. Arti historis dan pelaksanaan belum terverifikasi.</p>
@else
<p class="caption">Tanggal menurut sumber: {{ $lr['effective_date']??$lr['announced_ex_date']??'Tidak tersedia' }}. Pelaksanaan belum terverifikasi.</p>
@endif
<p class="caption">Diamati lokal: {{ $entry['observed_at'] }} UTC</p><p class="caption hash">{{ $entry['archive_sha256'] }}</p>
@endforeach
<p class="caption">{{ $lifecycle['matched_distinct_rows'] }} catatan berbeda dalam {{ $lifecycle['versions_examined'] }} observasi diperiksa; maksimal lima ditampilkan.</p>
<p class="caption"><a href="{{ $lifecycle['source_url'] }}" target="_blank" rel="noopener noreferrer">Sumber resmi TWSE</a></p>
</details>
@endforeach
</article>
@endif
@if(!empty($detail['dividends']))
<article><h3>Dividen emiten</h3>
<p class="caption">Keputusan pembagian menurut sumber resmi, bukan bukti pembayaran atau hak menerima dividen. Nilai per saham dalam TWD; tidak dijumlahkan sebagai yield tahunan.</p>
@forelse($detail['dividends']['rows'] as $dividend)
<p><strong>{{ $dividend['cash_per_share_reported']===null?'Nominal belum tersedia':number_format($dividend['cash_per_share_reported'],8,'.','').' TWD/saham' }}</strong> · {{ $dividend['decision_reported'] }}</p>
<p class="caption">Periode {{ $dividend['period_from']??'?' }} – {{ $dividend['period_to']??'?' }} · keputusan direksi {{ $dividend['board_date']??'Belum tersedia' }} · ex-date dan pembayaran belum terverifikasi.</p>
@empty<p>Belum ada keputusan dividen untuk emiten ini dalam arsip terbaru. Bukan berarti dividen nol.</p>@endforelse
<p class="caption">Diamati lokal: {{ $detail['dividends']['observed_at']??'Belum tersedia' }} · <a href="{{ $detail['dividends']['source_url'] }}" target="_blank" rel="noopener noreferrer">TWSE</a></p>
@php($dc=$detail['dividends']['calendar'])
<h4>Jadwal ex-dividend menurut pengumuman bursa</h4>
<p class="caption">Jadwal terbaru yang tersimpan lokal; dapat berubah. Tidak otomatis dikaitkan dengan periode keputusan dividen di atas.</p>
@if($dc['price_reference'])
<p class="caption">Harga acuan penutupan TWSE {{ $dc['price_reference']['date'] }}: {{ number_format($dc['price_reference']['close'],2,',','.') }} TWD ({{ $dc['price_reference']['age_days'] }} hari kalender sebelum tanggal acuan {{ $dc['reference_date'] }}).</p>
@endif
@forelse($dc['events'] as $event)
<p><strong>{{ $event['ex_date_reported'] }}</strong> · {{ $event['cash_per_share_reported']===null?'Nominal belum pasti':number_format($event['cash_per_share_reported'],8,'.','').' TWD/saham' }} · {{ ['CASH_NOTICE_ONLY'=>'Dividen kas dilaporkan','MIXED_OR_NONCASH_ACTION'=>'Aksi gabungan atau nonkas','CONFLICTING_REPORTED_AMOUNTS'=>'Nominal bertentangan','AMOUNT_NOT_AVAILABLE'=>'Nominal belum tersedia'][$event['status']]??'Perlu pemeriksaan' }}</p>
@if($event['gross_cash_to_reference_price_pct']!==null)
<p>Rasio kas terhadap harga acuan: {{ number_format($event['gross_cash_to_reference_price_pct'],4,',','.') }}% (bukan yield tahunan).</p>
@if($event['break_even_exit_before_costs']!==null)<p class="caption">Titik impas ilustratif sebelum biaya/pajak: {{ number_format($event['break_even_exit_before_costs'],4,',','.') }} TWD, jika membeli pada harga acuan dan berhak atas seluruh kas yang dilaporkan. Bukan prediksi harga atau sinyal beli.</p>@endif
@endif
@empty<p>Jadwal belum tersedia untuk emiten ini dalam arsip terbaru.</p>@endforelse
<p class="caption">Sumber jadwal: <a href="{{ $dc['source_url'] }}" target="_blank" rel="noopener noreferrer">TWSE</a> · diamati {{ $dc['observed_at']??'Belum tersedia' }} UTC. Tanggal pembayaran belum diketahui.</p>
@php($dh=$detail['dividends']['historical'])
<h4>Histori distribusi dividen — FinMind</h4>
<p class="caption">Data historis per kode dari arsip lokal, terpisah dari pengumuman TWSE. Tanggal pembayaran menurut sumber tidak membuktikan dana diterima. Maksimal 24 catatan terbaru ditampilkan; seluruh respons asli tetap disimpan.</p>
@if($dh['observations'])
<p>{{ $dh['observations'] }} catatan historis tersimpan.</p>
@foreach($dh['rows'] as $event)
<p><strong>{{ $event['cash_per_share_reported']===null?'Nominal belum tersedia':number_format($event['cash_per_share_reported'],8,'.','').' TWD/saham' }}</strong> · {{ $event['fiscal_period_reported']??'Periode belum tersedia' }}</p>
<p class="caption">Ex-date: {{ $event['cash_ex_date_reported']??'Belum tersedia' }} · record date: {{ $event['record_date_reported'] }} · tanggal pembayaran dilaporkan: {{ $event['payment_date_reported']??'Belum tersedia' }}. @if($event['date_order_review']) Urutan tanggal perlu diperiksa. @endif</p>
@endforeach
@elseif($dh['status']==='SOURCE_REPORTED_EMPTY')<p>Sumber mengembalikan catatan kosong untuk cakupan ini; tidak membuktikan dividen nol.</p>
@else<p>{{ $dh['status']==='SOURCE_REVIEW_REQUIRED'?'Arsip histori perlu diperiksa.':'Histori belum tersedia secara lokal.' }}</p>@endif
@if($dh['source_url'])<p class="caption"><a href="{{ $dh['source_url'] }}" target="_blank" rel="noopener noreferrer">FinMind</a> · diamati {{ $dh['observed_at'] }} UTC.</p>@endif
@if(!empty($dh['study']))
@php($ds=$dh['study'])
<section id="dividend-study">
<h4>Studi historis dividend capture</h4>
<p class="caption">Maksimal empat ex-date terakhir sebelum {{ $ds['price_cutoff']??'—' }}. Mode {{ ($ds['archive_read_mode']??null)==='CURRENT_LOCAL_RESEARCH'?'riset lokal terkini':'cutoff UTC eksklusif' }}; arsip yang digunakan mengikuti waktu observasi sebenarnya. Harga masuk adalah penutupan terakhir yang tersedia sebelum ex-date; observasi 1 adalah penutupan pada ex-date. Observasi 3 dan 5 tidak dijamin sebagai sesi ke-3 dan ke-5 jika data berlubang. Satu seri harga per kejadian, tidak menggabungkan sumber.</p>
<p class="caption">Skenario bersyarat, bukan backtest point-in-time atau keuntungan aktual: perhitungan kas mengasumsikan harga belum disesuaikan dividen, satu saham, hak atas dividen dan pembayaran sesuai laporan. Identitas historis, kelengkapan aksi korporasi, dan basis penyesuaian belum terverifikasi.</p>
<form method="GET" action="{{ route('ii.investor') }}#dividend-study">
@foreach(array_merge(['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$detail['candidate']['identity']],$detail['reaction_selection']??[]) as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
<div class="field"><label for="div-buy">Biaya beli total (basis poin; 100 = 1%)</label><input id="div-buy" name="buy_bps" type="number" min="0" max="1000" step="any" required value="{{ $ds['cost_assumptions']['buy_bps']??'' }}"></div>
<div class="field"><label for="div-sell">Biaya jual total (basis poin)</label><input id="div-sell" name="sell_bps" type="number" min="0" max="1000" step="any" required value="{{ $ds['cost_assumptions']['sell_bps']??'' }}"></div>
<div class="field"><label for="div-tax">Pajak dividen asumsi (%)</label><input id="div-tax" name="dividend_tax_pct" type="number" min="0" max="100" step="any" required value="{{ $ds['cost_assumptions']['dividend_tax_pct']??'' }}"></div>
<button type="submit">Hitung skenario setelah biaya</button>
</form>
<p class="caption">Masukkan total biaya beli dan jual termasuk spread/slippage atau pungutan sesuai kebutuhan; tidak ada tarif bawaan yang diklaim sebagai tarif broker atau pajak yang berlaku. Biaya tetap, kurs, waktu penerimaan kas, reinvestasi dan pembiayaan belum dimodelkan.</p>
@if(!empty($ds['summary']))
<h5>Ringkasan sampel menurut horizon observasi</h5>
<div class="table-wrap"><table><thead><tr><th>Observasi</th><th>Harga tersedia</th><th>Rata-rata harga saja</th><th>Sampel kas</th><th>Rata-rata harga + dividen</th><th>Sampel net</th><th>Median net</th><th>Net positif</th><th>Net terendah</th></tr></thead><tbody>
@foreach($ds['summary'] as $stat)
@php($net=$stat['conditional_net_return_pct'])
<tr><td>{{ $stat['observation'] }}</td><td>{{ $stat['price_observations'] }}/{{ $stat['events_examined'] }}</td><td>{{ $stat['price_change_pct']['mean']===null?'—':number_format($stat['price_change_pct']['mean'],2,',','.') . '%' }}</td><td>{{ $stat['conditional_gross_return_pct']['count'] }}</td><td>{{ $stat['conditional_gross_return_pct']['mean']===null?'—':number_format($stat['conditional_gross_return_pct']['mean'],2,',','.') . '%' }}</td><td>{{ $net['count'] }}</td><td>{{ $net['median']===null?'—':number_format($net['median'],2,',','.') . '%' }}</td><td>{{ $net['count']?$net['positive'].'/'.$net['count']:'—' }}</td><td>{{ $net['worst']===null?'—':number_format($net['worst'],2,',','.') . '%' }}</td></tr>
@endforeach
</tbody></table></div>
<p class="caption">Jumlah sampel berbeda menurut ketersediaan harga dan data dividen. Statistik deskriptif dari sampel kecil, bukan estimasi peluang profit atau pemeringkatan strategi.</p>
@endif
@forelse($ds['events'] as $study)
<details @if($loop->first) open @endif>
<summary>Ex-date {{ $study['ex_date'] }} · {{ ['OBSERVED_WINDOW'=>'Lima observasi','PARTIAL_OBSERVED_WINDOW'=>'Jendela sebagian','NO_LOCAL_PRICE_WINDOW'=>'Harga belum tersedia','PRICE_REVIEW_REQUIRED'=>'Harga perlu diperiksa'][$study['status']]??'Perlu pemeriksaan' }}</summary>
<p>Dividen dilaporkan {{ $study['cash_per_share']===null?'belum tersedia':number_format($study['cash_per_share'],8,'.','').' TWD/saham' }} · pembayaran dilaporkan {{ $study['payment_date_reported']??'belum tersedia' }}.</p>
@if($study['entry'])
<p class="caption">Harga masuk {{ $study['entry']['date'] }}: {{ number_format($study['entry']['close'],4,',','.') }} TWD · {{ $study['price_source'] }}</p>
<div class="table-wrap"><table><thead><tr><th>Observasi</th><th>Tanggal</th><th>Harga</th><th>Harga saja</th><th>Harga + dividen</th><th>Setelah biaya asumsi</th></tr></thead><tbody>
@foreach($study['outcomes'] as $outcome)
<tr><td>{{ $outcome['observation'] }}</td><td>{{ $outcome['date'] }}</td><td>{{ number_format($outcome['close'],4,',','.') }}</td><td>{{ number_format($outcome['price_change_pct'],2,',','.') }}%</td><td>{{ $outcome['conditional_gross_return_pct']===null?'—':number_format($outcome['conditional_gross_return_pct'],2,',','.') . '%' }}</td><td>{{ $outcome['conditional_net_return_pct']===null?'—':number_format($outcome['conditional_net_return_pct'],2,',','.') . '%' }}</td></tr>
@endforeach
</tbody></table></div>
<p class="caption">Pertama mencapai harga masuk: {{ $study['first_price_recovery_date']??'Belum teramati' }} · impas dengan dividen sebelum biaya: {{ $study['first_gross_break_even_date']??'Belum teramati / belum dapat dihitung' }} · setelah biaya: {{ $study['first_net_break_even_date']??'Belum teramati / belum dapat dihitung' }}.</p>
@if($study['cash_status']!=='REPORTED_CASH_ONLY')<p class="caption">Komponen kas tidak dihitung: {{ ['MULTIPLE_REPORTED_RECORDS'=>'Beberapa catatan untuk tanggal yang sama','MISSING_OR_UNCERTAIN_CASH'=>'Nominal atau urutan tanggal belum jelas','NONCASH_OR_UNKNOWN_COMPONENT'=>'Aksi nonkas atau komponen belum diketahui','OTHER_REPORTED_ACTION_IN_WINDOW'=>'Ada aksi distribusi lain dalam jendela'][$study['cash_status']]??'Perlu pemeriksaan' }}. Perubahan harga tetap dapat diteliti.</p>@endif
@endif
</details>
@empty<p>Belum tersedia ex-date historis untuk dianalisis, atau studi perlu diperiksa.</p>@endforelse
</section>
@endif
</article>
@endif
<article id="financial-evidence"><h3>Fundamental emiten</h3>
@forelse($detail['fundamentals'] as $label=>$f)
<p><strong>{{ $label }}</strong> · {{ !empty($f['row']) ? 'Bukti dilaporkan sumber' : 'Belum tersedia / perlu diperiksa' }}<br><span class="caption">{{ $f['locally_observed_at']??'Waktu observasi belum tersedia' }}</span></p>
@if(!empty($f['row']))
<details><summary>Nilai yang dilaporkan dan sumber</summary><p class="caption">Periode dan satuan sebagaimana dilaporkan, bukan otomatis TTM atau valuasi.</p>
<p class="caption">Tanggal laporan: {{ $f['row']['report_date']??'Belum tersedia' }} @if(isset($f['row']['fiscal_year_reported'])) · FY{{ $f['row']['fiscal_year_reported'] }} Q{{ $f['row']['quarter_reported'] }} @elseif(isset($f['row']['month_reported'])) · {{ $f['row']['month_reported'] }} @endif. Bukti fundamental terbaru, berbeda dari cutoff historis harga di sebelahnya.</p><dl>@foreach(($f['row']['values']??[]) as $key=>$value)<dt>{{ $valueLabels[$key]??$key }}</dt><dd>{{ $value??'Belum tersedia' }}</dd>@endforeach</dl><p class="caption hash">{{ $f['source_sha256']??'' }}</p><p class="caption hash">{{ $f['source_url']??'' }}</p></details>
@endif
@empty<p>Bukti fundamental terpadu untuk bursa ini belum tersedia.</p>@endforelse
</article>
<article><h3>Rasio keuangan berdasarkan laporan yang diperiksa</h3>
@if(($detail['reviewed_financials']['status']??null)==='REVIEWED_DESCRIPTIVE_RATIOS_ONLY')
@php($rf=$detail['reviewed_financials'])
<p class="caption">Laba rugi kumulatif {{ $rf['period_start'] }} s.d. {{ $rf['period_end'] }}; neraca per {{ $rf['period_end'] }}. Laporan konsolidasian, TWD ribuan kecuali laba per saham (TWD per saham).</p>
@php($ratioLabels=['gross_margin_pct'=>['Margin laba kotor','%'],'operating_margin_pct'=>['Margin laba operasi','%'],'net_margin_pct'=>['Margin laba bersih','%'],'current_ratio'=>['Rasio lancar',' kali'],'liabilities_to_assets_pct'=>['Total liabilitas terhadap aset','%']])
<dl>@foreach($ratioLabels as $key=>$label)<dt>{{ $label[0] }}</dt><dd><strong>{{ $rf['ratios'][$key]===null?'Belum dapat dihitung':number_format($rf['ratios'][$key],2,',','.').$label[1] }}</strong></dd>@endforeach</dl>
<p class="caption">Laporan sumber dan laporan emiten telah dicocokkan untuk versi ini. Bukan pembuktian independen, TTM, nilai wajar, P/E, atau P/B. Nilai buku per saham belum diperiksa.</p>
<details><summary>Dasar pemeriksaan laporan</summary><p><a href="{{ $rf['income_review']['review']['source_document_url'] }}" target="_blank" rel="noopener noreferrer">Laporan konsolidasian emiten</a> · halaman {{ implode(', ',array_merge($rf['balance_review']['review']['source_document_pages'],$rf['income_review']['review']['source_document_pages'])) }}, pemeriksaan {{ $rf['income_review']['review']['review_date'] }}</p><p class="caption hash">Laba rugi: {{ $rf['income_review']['review']['source_sha256'] }}</p><p class="caption hash">Neraca: {{ $rf['balance_review']['review']['source_sha256'] }}</p></details>
@else<p>Rasio ditahan sampai periode, satuan, identitas, hak penggunaan dan versi laporan laba rugi serta neraca dapat dicocokkan. Tidak ada rasio atau valuasi pengganti.</p>@endif
</article>
<article class="news-context" id="issuer-news"><h3>Ekonomi dan berita</h3>
@if($detail['issuer_notices'])
@php($mn=$detail['issuer_notices'])
<h4>Pengumuman material emiten (TWSE)</h4>
@if($mn['events'])
<p class="caption">{{ $mn['matched_notices'] }} pengumuman cocok berdasarkan kode emiten dalam {{ $mn['observations_examined'] }} observasi arsip terakhir; maksimal lima ditampilkan. Identitas sesuai laporan sumber, bukan bukti sebab-akibat.</p>
@foreach($mn['events'] as $notice)
<details @if($loop->first) open @endif><summary>{{ $notice['title'] }}</summary>
<p class="caption">Waktu pengumuman menurut sumber: {{ $notice['speech_at_taipei'] }} Taipei ({{ $notice['speech_at_utc'] }} UTC). Tanggal kejadian: {{ $notice['fact_date_reported']??'Tidak tersedia' }}.</p>
<p class="notice-text" tabindex="0" aria-label="Kutipan substansi pengumuman">{{ $notice['description_excerpt'] }}@if($notice['description_truncated']) … @endif</p>
<p class="caption">Diamati lokal: {{ $notice['observed_at'] }} UTC · Hash arsip:</p><p class="caption hash">{{ $notice['archive_sha256'] }}</p>
<p class="caption hash">Hash pengumuman: {{ $notice['notice_sha256'] }}</p>
@php($noticeKey=\App\Services\TwseMaterialNotices::SOURCE.':'.$notice['archive_sha256'].':'.$notice['notice_sha256'])
@if(isset($detail['reaction_events'][$noticeKey])&&$detail['reaction_sources'])
<p class="reaction-jump"><a href="{{ route('ii.investor',['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$detail['candidate']['identity'],'event'=>$noticeKey,'price_source'=>array_key_first($detail['reaction_sources'])]) }}#reaction">Periksa reaksi harga untuk pengumuman ini</a> <span class="caption">(seri lokal pertama: {{ array_key_first($detail['reaction_sources']) }}; dapat diubah pada formulir)</span></p>
@endif
</details>
@endforeach
@elseif($mn['status']==='MISSING')<p class="caption">Arsip pengumuman resmi belum tersedia.</p>
@else<p class="caption">Belum ditemukan pengumuman emiten dalam lima observasi arsip terakhir; bukan bukti bahwa tidak ada kejadian.</p>@endif
<p class="caption"><a href="{{ $mn['source_url'] }}" target="_blank" rel="noopener noreferrer">Sumber resmi TWSE</a> · Belum merupakan sinyal atau pengaruh harga terverifikasi.</p>
@endif
@if($detail['economic'])
@php($ec=$detail['economic'])
<p class="caption">Konteks terbaru, bukan bagian dari cutoff historis harga. Kantor pusat: {{ \App\Services\IssuerCountryContext::label($ec['headquarters_country']) }}. Domisili: {{ \App\Services\IssuerCountryContext::label($ec['domicile_country']) }}. Bursa: {{ \App\Services\IssuerCountryContext::label($ec['listing_country']) }}.</p>
@if($ec['country_sources'])<p>Rujukan ekonomi negara kantor pusat: <a href="{{ $ec['country_sources']['bank_url'] }}" target="_blank" rel="noopener noreferrer">{{ $ec['country_sources']['bank'] }}</a> · <a href="{{ $ec['country_sources']['statistics_url'] }}" target="_blank" rel="noopener noreferrer">{{ $ec['country_sources']['statistics'] }}</a>. Rujukan, bukan data yang sudah diakuisisi.</p>@endif
@if(!empty($ec['cross_asset']))
<details><summary>Observasi lintas aset dan kurs referensi</summary>
<p class="caption">Arsip lokal sebelum cutoff {{ $ec['cross_asset']['as_of'] }} UTC, rentang {{ $ec['cross_asset']['from'] }}–{{ $ec['cross_asset']['to'] }}. Nilai sumber dipertahankan sesuai satuan; bukan kurs transaksi, konversi nilai saham atau paparan operasi emiten.</p>
@foreach($ec['cross_asset']['series'] as $asset)
<p><strong>{{ $asset['name'] }}</strong> · {{ $asset['source'] }}<br>
@if(in_array($asset['status'],['LOCAL_REFERENCE_ONLY','LATEST_PERIOD_MISSING'],true))
{{ $asset['value'] }} {{ $asset['units'] }} · {{ $asset['latest_date'] }}<br><span class="caption">Diamati lokal {{ $asset['locally_observed_at'] }} UTC. @if($asset['status']==='LATEST_PERIOD_MISSING') Periode terbaru dilaporkan tidak tersedia; nilai di atas berasal dari periode terdahulu. @endif</span>
@else<span class="caption">{{ ['NO_LOCAL_SERIES'=>'Arsip belum tersedia pada cutoff','NO_LOCAL_OBSERVATIONS'=>'Tidak ada observasi dalam rentang','REVIEW_REQUIRED'=>'Perlu pemeriksaan integritas'][$asset['status']]??'Belum tersedia' }}</span>
@endif
@foreach(($asset['missing_observations']??[]) as $gap)<br><span class="caption">{{ $gap['date'] }} · Data tidak tersedia menurut sumber; tidak diestimasi. @foreach($gap['footnotes'] as $note) {{ $note['code'] }}: {{ $note['text'] }} @endforeach</span>@endforeach
<br><span class="caption">{{ $asset['attribution'] }} · {{ implode(', ',array_map(fn($scope)=>['INTERNATIONAL_CONTEXT_ONLY'=>'Konteks internasional','HEADQUARTERS_CONTEXT_ONLY'=>'Konteks kantor pusat','DOMICILE_CONTEXT_ONLY'=>'Konteks domisili','LISTING_CONTEXT_ONLY'=>'Konteks bursa'][$scope]??$scope,$asset['scopes'])) }}. @if($asset['source']==='FRED') Hanya tampilan riset lokal; nilai tidak disertakan dalam ekspor. @endif</span></p>
@if($asset['source_sha256'])<details><summary>Jejak sumber {{ $asset['identity'] }}</summary><p class="caption hash">{{ $asset['source_sha256'] }}</p><p class="caption hash">{{ $asset['source_url'] }}</p></details>@endif
@endforeach
</details>
@endif
<p>Berita makro di bawah belum memiliki keterkaitan emiten, paparan operasi, atau dampak harga yang terverifikasi. Berita berikut adalah konteks penelitian, bukan sinyal.</p>
@foreach($ec['sources'] as $source)
@if($source['events'])
<details><summary>{{ $source['provider']==='FED_MONETARY'?'Federal Reserve':($source['provider']==='GLOBAL_VOICES'?'Global Voices':$source['provider']) }} · {{ count($source['events']) }} publikasi · {{ $source['scope']==='HEADQUARTERS_CONTEXT_ONLY'?'Konteks negara kantor pusat':'Konteks internasional' }}</summary>
<ul class="notice-list">@foreach($source['events'] as $event)<li><strong>{{ $event['title'] }}</strong><br><span class="caption">{{ $event['published_at'] }} UTC · diamati {{ $event['observed_at'] }} UTC @if(isset($event['author'])) · {{ $event['author'] }} / {{ $event['publisher'] }} @endif</span><br><span class="caption">Sumber: {{ $event['source_url'] }} @if(isset($event['rights_reference'])) · {{ $event['rights_reference'] }} · metadata lokal, bukan bahan pelatihan @endif</span><details><summary>Hash bukti</summary><p class="caption hash">{{ $event['sha256'] }}</p></details></li>@endforeach</ul></details>
@else<p class="caption">{{ $source['provider'] }}: belum ada publikasi lokal.</p>@endif
@endforeach
@if($ec['source_errors'])<p class="caption">Sebagian sumber perlu diperiksa; hasil sumber lain tetap ditampilkan.</p>@endif
@else<p>Konteks ekonomi lokal belum tersedia.</p>@endif
<a href="{{ route('ii.macro.index') }}">Telusuri ekonomi makro</a></article>
<article id="index-evidence"><h3>Perbandingan dengan indeks pasar Taiwan</h3>
@if($detail['market_comparison'])
@php($mc=$detail['market_comparison'])
<p class="caption">TAIEX indeks harga (bukan indeks total return). Bandingkan perubahan penutupan pada tanggal teramati yang sama, per sumber saham, tanpa menyambung seri.</p>
@forelse($mc['comparisons'] as $c)
<p><strong>{{ $c['source']==='TWSE_MONTHLY'?'Harga harian dari arsip bulanan TWSE':'Harga harian dari publikasi harian TWSE' }}</strong></p>
@if($c['status']==='DESCRIPTIVE_PRICE_COMPARISON_ONLY')
@php($m=$c['measurement'])
<p class="caption">{{ $m['from'] }} s.d. {{ $m['to'] }} · {{ $m['matched_observations'] }} tanggal teramati bersama</p>
<dl><dt>Perubahan harga saham</dt><dd><strong>{{ number_format($m['stock_close_change_pct'],2,',','.') }}%</strong></dd><dt>Perubahan indeks harga TAIEX</dt><dd><strong>{{ number_format($m['index_close_change_pct'],2,',','.') }}%</strong></dd><dt>Selisih perubahan</dt><dd><strong>{{ number_format($m['difference_pp'],2,',','.') }} poin persentase</strong></dd></dl>
<details><summary>Jejak tanggal dan harga</summary><p>Saham: {{ $m['stock_start'] }} → {{ $m['stock_end'] }} TWD; indeks: {{ $m['index_start'] }} → {{ $m['index_end'] }} poin.</p><p class="caption">{{ implode(', ',$c['matched_dates']) }}</p><p class="caption hash">Arsip saham awal: {{ $m['stock_start_sha256'] }}<br>Arsip saham akhir: {{ $m['stock_end_sha256'] }}</p></details>
@elseif($c['status']==='HOLD_UNMATCHED_OBSERVED_DATES')
<p class="caption">Tanggal di dalam rentang tidak cocok; perbandingan ditahan.</p>
@if($c['missing_index_dates'])<p class="caption">Tanggal indeks tanpa harga saham: {{ implode(', ',$c['missing_index_dates']) }}.</p>@endif
@if($c['stock_only_dates'])<p class="caption">Tanggal harga saham tanpa indeks: {{ implode(', ',$c['stock_only_dates']) }}.</p>@endif
@foreach($c['daily_gap_diagnosis']??[] as $gap)
@php($gapLabels=['NO_LOCAL_DAILY_ARCHIVE'=>'Arsip harian belum tersimpan','OBSERVED_AFTER_CUTOFF'=>'Arsip baru diketahui setelah cutoff','ISSUER_NOT_IN_DAILY_SOURCE'=>'Saham tidak terdapat pada publikasi sumber','ROW_EXCLUDED_BY_VALIDATION'=>'Baris sumber tidak lolos pemeriksaan harga','VALID_ROW_AVAILABLE'=>'Baris tersedia; perlu pemeriksaan pembaca riwayat','REVIEW_REQUIRED'=>'Integritas arsip perlu diperiksa'])
<p class="caption">{{ $gap['date'] }}: {{ $gapLabels[$gap['status']]??'Perlu pemeriksaan' }}.</p>
@endforeach
<p class="caption">Tidak mengisi tanggal kosong dengan harga perkiraan. Publikasi harian terbaru tidak dapat menggantikan arsip historis tanggal yang hilang.</p>
@else<p class="caption">Belum ada minimal dua tanggal harga yang sama.</p>@endif
@empty<p>Belum tersedia kombinasi harga saham dan indeks yang dapat diperiksa pada batas informasi ini.</p>@endforelse
@if($mc['index_evidence'])<details><summary>Jejak indeks resmi</summary><p class="caption">Cutoff UTC: {{ $mc['as_of'] }} · diamati {{ $mc['index_evidence']['acquired_at'] }} UTC.</p><p class="caption hash">{{ $mc['index_evidence']['source_sha256'] }}</p><p class="caption hash">{{ $mc['index_evidence']['source_url'] }}</p></details>@endif
<p class="caption">Perbandingan deskriptif, bukan abnormal return atau benchmark tervalidasi. Dividen, aksi korporasi, kelengkapan sesi dan kesesuaian benchmark belum diverifikasi.</p>
@else<p>Perbandingan indeks resmi belum tersedia untuk identitas ini.</p>@endif
</article>
<article><h3>Keputusan dan risiko</h3><p>Belum ada expected net return, probabilitas, atau alokasi yang tervalidasi. Jangan menyamakan data tersedia dengan peluang investasi.</p><a href="{{ route('ii.product-readiness') }}">Lihat kesiapan penelitian</a></article>
</div>

<section class="panel" id="reaction" aria-labelledby="reaction-title">
<h3 id="reaction-title">Uji perubahan harga di sekitar peristiwa</h3>
<p class="caption">Penelitian retrospektif, bukan pengaruh sebab-akibat. Pilih satu pengumuman resmi dan satu seri harga lokal. II membandingkan penutupan terakhir sebelum tanggal peristiwa dengan penutupan observasi ketiga sesudahnya; tanggal peristiwa dikeluarkan. Jumlah observasi bukan jumlah sesi bursa yang sudah diverifikasi.</p>
@if($detail['reaction_events']&&$detail['reaction_sources'])
<form method="GET" action="{{ route('ii.investor') }}#reaction">
@foreach(['q'=>$q,'country_basis'=>$basis,'country'=>$country,'page'=>$page,'identity'=>$detail['candidate']['identity']] as $key=>$value)<input type="hidden" name="{{ $key }}" value="{{ $value }}">@endforeach
<div class="field"><label for="reaction-event">Pengumuman resmi</label><select id="reaction-event" name="event" required>@foreach($detail['reaction_events'] as $key=>$event)<option value="{{ $key }}" @selected(($detail['reaction_selection']['event']??null)===$key)>{{ $event['published_at'] }} UTC · {{ $event['title'] }}</option>@endforeach</select></div>
<div class="field"><label for="reaction-source">Seri harga lokal</label><select id="reaction-source" name="price_source" required>@foreach($detail['reaction_sources'] as $key=>$label)<option value="{{ $key }}" @selected(($detail['reaction_selection']['price_source']??null)===$key)>{{ $key==='TWSE_MONTHLY'?'Harga harian dari arsip bulanan TWSE':($key==='TWSE_DAILY'?'Harga harian dari publikasi harian TWSE':$label) }}</option>@endforeach</select></div>
<button type="submit">Periksa perubahan harga</button>
</form>
@else<p>Belum ada kombinasi pengumuman resmi dan seri harga terverifikasi untuk pemeriksaan ini. Berita independen tetap ditampilkan sebagai konteks saja.</p>@endif
@if($detail['reaction'])
@php($r=$detail['reaction'])
@if($r['status']==='RETROSPECTIVE_REACTION_ONLY'&&!empty($r['measurement']))
@php($m=$r['measurement'])
<p><strong>{{ $r['event']['title'] }}</strong> · {{ $r['event_local_date'] }} (tanggal setempat bursa)</p>
<p><strong>{{ number_format($m['raw_close_change_pct'],2,',','.') }}%</strong> perubahan harga penutupan teramati, {{ $m['anchor']['date'] }} sampai {{ $m['outcome']['date'] }}.</p>
<p class="caption">Harga awal {{ $m['anchor']['close'] }}; harga akhir {{ $m['outcome']['close'] }} {{ $m['evidence']['currency'] }}. Bukan total return atau abnormal return, belum dikoreksi untuk aksi korporasi, peristiwa lain atau sesi perdagangan.</p>
@else
@php($holds=['HOLD_SELECTED_NOTICE_AT_CUTOFF'=>'Versi publikasi belum tersedia pada batas informasi penelitian.','HOLD_NO_EVENT_AT_CUTOFF'=>'Publikasi belum tersedia pada batas informasi penelitian.','HOLD_EVENT_NOT_KNOWN'=>'Publikasi belum diketahui pada batas informasi.','HOLD_POST_WINDOW_NOT_MATURE'=>'Periode sesudah peristiwa belum cukup.','HOLD_NO_PRICE_SERIES'=>'Seri harga belum tersedia.','HOLD_ISSUER_LINK'=>'Kode emiten pada pengumuman tidak sesuai dengan saham yang dipilih.','HOLD_INSUFFICIENT_WINDOW'=>'Observasi belum mencukupi: diperlukan setidaknya 21 harga sebelum dan 3 harga sesudah tanggal peristiwa.','HOLD_STALE_ENDPOINT'=>'Tanggal harga terlalu jauh dari tanggal peristiwa.','HOLD_REVIEW_REQUIRED'=>'Bukti perlu diperiksa sebelum perubahan harga dihitung.'])
<p class="boundary">{{ $holds[$r['status']]??'Pengukuran ditahan karena bukti belum memenuhi syarat.' }}</p>
@endif
<p class="caption">ABSTAIN · Tidak ada kesimpulan bahwa pengumuman menyebabkan perubahan harga atau menjadi sinyal investasi.</p>
@if(isset($r['report_sha256']))<details><summary>Jejak penelitian</summary><p class="caption">Cutoff UTC: {{ $r['analysis_cutoff'] }}</p><p class="caption hash">{{ $r['report_sha256'] }}</p></details>@endif
@endif
</section>

</section>
@endif
<details class="panel"><summary>Research Mode — alat penelitian lanjutan</summary><p class="caption">Buka modul khusus untuk analisis mendalam. Modul simulasi bukan hasil prediksi investasi.</p><div class="steps"><a href="{{ route('ii.global-market.index') }}">Pasar global</a><a href="{{ route('ii.screener.index') }}">Screener fundamental</a><a href="{{ route('ii.fundamentals.index') }}">Laporan keuangan</a><a href="{{ route('ii.strategy.index') }}">Backtesting</a><a href="{{ route('ii.risk-budget.index') }}">Risiko</a><a href="{{ route('ii.portfolio.index') }}">Simulasi portofolio</a><a href="{{ route('ii.product-readiness') }}">Kesiapan</a></div></details>
</div>
@endsection
