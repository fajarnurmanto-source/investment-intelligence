@extends('ii.layout')
@section('title','Pasar global')
@section('surface','ii-light-content')
@push('styles')
<style>
.gm{max-width:1180px;margin:auto;display:grid;gap:22px}.gm>*{min-width:0}.gm h1{font-size:clamp(1.7rem,3vw,2.5rem);margin:0 0 8px;color:white}.gm h2{font-size:1.15rem;margin:0 0 12px}.gm p{margin:0 0 12px;line-height:1.55}.gm-hero{padding:clamp(20px,4vw,36px);border-radius:24px;background:radial-gradient(ellipse at 95% 0%,#367c79,transparent 60%),linear-gradient(125deg,#142a40,#204956);color:#fff;box-shadow:var(--ii-shadow)}.gm-hero p{color:#dceced;max-width:680px}.gm-tiles{display:grid;grid-template-columns:repeat(3,minmax(0,1fr));gap:14px}.gm-tile{border:1px solid var(--ii-border);border-radius:18px;padding:20px;background:#fff;box-shadow:var(--ii-shadow)}.gm-tile strong{display:block;font-size:clamp(1.4rem,3vw,2.15rem);color:var(--ii-navy);font-variant-numeric:tabular-nums;overflow-wrap:anywhere}.gm-columns{display:grid;grid-template-columns:minmax(0,1.5fr) minmax(0,1fr);gap:16px}.gm .panel{min-width:0}.gm form{display:grid;gap:12px}.gm-search{display:flex;gap:10px;align-items:end}.gm-search>div{flex:1;min-width:0}.gm-check{display:flex;gap:10px;align-items:start;font-weight:400}.gm-check input{width:auto;flex:none;margin-top:5px}.gm .note{font-size:.85rem;color:var(--muted)}.gm table{min-width:520px}.gm td{overflow-wrap:anywhere}.gm .tablewrap{max-width:100%}.gm-bourse{display:flex;justify-content:space-between;gap:12px;border-bottom:1px solid var(--ii-border);padding:10px 0}.gm-bourse:last-child{border-bottom:0}.gm details{overflow-wrap:anywhere}.gm summary{cursor:pointer;font-weight:650}.gm .button{width:fit-content}.gm label{display:block}.gm .gm-check{display:flex}.gm-status{border-radius:12px;background:#eef4f4;padding:12px;margin-bottom:12px;color:#204956}@media(max-width:850px){.gm-columns{grid-template-columns:1fr}}@media(max-width:540px){.gm-tiles{grid-template-columns:1fr;gap:8px}.gm-tile{padding:14px}.gm-search{flex-direction:column;align-items:stretch}.gm-search .button{width:100%}}@supports(backdrop-filter:blur(12px)){.gm-tile{background:rgba(255,255,255,.86);backdrop-filter:blur(12px)}}
.gm{gap:14px}.gm-hero{padding:22px 26px;border-radius:20px}.gm-hero h1{font-size:clamp(1.5rem,2.5vw,2rem)}.gm-hero p{margin-bottom:4px}.gm-tile{padding:14px 17px}.gm-columns{align-items:start}.gm-nav{display:flex;gap:6px;flex-wrap:wrap;border-bottom:1px solid var(--ii-border);padding-bottom:8px}.gm-nav a{padding:9px 13px;border-radius:9px;text-decoration:none;font-weight:600;color:var(--ii-navy);font-size:.9rem}.gm-nav a[aria-current="page"]{background:#dcecea;color:#147d78}.gm [id]{scroll-margin-top:16px}.gm-admin{border:1px solid var(--ii-border);border-radius:14px;padding:14px;background:#fff}.gm-admin>summary{color:var(--ii-navy)}.gm-admin[open]>summary{margin-bottom:14px}.gm-admin .panel{margin-top:12px;box-shadow:none}.gm-positive{color:#087768}.gm-negative{color:#a33b41}.gm .gm-empty{padding:12px 0;color:var(--muted)}.gm .gm-empty p{margin:0}.gm .panel{min-height:0}.gm-watch-price{margin-left:auto;text-align:right;font-variant-numeric:tabular-nums}.gm form.gm-compact{display:flex;align-items:end;gap:8px;flex-wrap:wrap}.gm form.gm-compact>div{flex:1;min-width:120px}@media(max-width:540px){.gm-hero{padding:18px}.gm-nav a{padding:8px 10px}.gm-watch-price{margin-left:0}}
</style>
@endpush
@section('content')
<div class="gm">
@if(request()->query('tab')!=='chart')
<header class="gm-hero"><p>Riset saham / Internasional</p><h1>Pasar global</h1><p>Cari instrumen, pantau harga penutupan, dan teliti tren pasar.</p></header>
<div class="gm-tiles">
<div class="gm-tile"><span class="caption">Instrumen tersimpan</span><strong>{{ $catalog === null ? '—' : number_format($catalog['rows'],0,',','.') }}</strong><span class="note">Katalog penelitian Anda</span></div>
<div class="gm-tile"><span class="caption">Harga harian Taiwan</span><strong>{{ $taiwan['date'] ? number_format($taiwan['coverage'],0,',','.') : '—' }}</strong><span class="note">{{ $taiwan['date'] ? $taiwan['date'] . ' · usia ' . $taiwan['age_days'] . ' hari' : 'Belum ada data tersimpan' }}</span></div>
<div class="gm-tile"><span class="caption">Watchlist</span><strong>{{ count($watchlist) }}</strong><span class="note">Instrumen pilihan</span></div>
</div>
@endif
@if(session('global_research_notice'))<p role="status">{{ session('global_research_notice') }}</p>@endif
@if($researchUnavailable)<p role="alert">Sebagian data penelitian belum dapat diperiksa.</p>@endif
@if($notice)<div class="error" role="alert">{{ $notice }}</div>@endif
@if($errors->any())<div class="error" role="alert">Periksa pilihan, masukan dan izin penggunaan data.</div>@endif
@php
$tabs=['market'=>'Pasar','country'=>'Negara emiten','screener'=>'Screener','watchlist'=>'Watchlist','history'=>'Histori','chart'=>'Grafik','data'=>'Pengaturan data'];
$tab=$history?'history':($screen?'screener':(request()->has('twq')||request()->has('tws')||$search||$profile?'market':request()->query('tab','market')));
if(!is_string($tab)||!isset($tabs[$tab])) $tab='market';
@endphp
<nav class="gm-nav" aria-label="Ruang kerja pasar global">@foreach($tabs as $key=>$label)<a href="{{ route('ii.global-market.index',['tab'=>$key]) }}" @if($tab===$key) aria-current="page" @endif>{{ $label }}</a>@endforeach</nav>
@if($tab==='market')
<section class="panel" aria-labelledby="gm-search-title">
<h2 id="gm-search-title">Cari instrumen</h2>
@if($catalog && $catalog['stored'])
<form method="get" action="{{ route('ii.global-market.index') }}"><div class="gm-search"><div><label for="gm-query">Kode saham atau nama perusahaan</label><input id="gm-query" name="q" value="{{ $q }}" maxlength="128" required placeholder="Contoh: AAPL atau Tencent"></div><button class="button" type="submit">Cari</button></div></form>
@elseif($catalog)
<div class="gm-status" role="status">Katalog belum tersimpan. Anda dapat mencari pada file sumber lokal tanpa impor database.</div>
<form method="post" action="{{ route('ii.global-market.preview') }}">
@csrf
<div><label for="gm-query">Kode saham atau nama perusahaan</label><input id="gm-query" name="q" value="{{ $q }}" maxlength="128" required placeholder="Contoh: Tencent"></div>
<label class="gm-check"><input type="checkbox" name="rights" value="1" required> Saya memiliki izin menelaah file sumber ini untuk penelitian.</label>
<button class="button" type="submit">Cari pada arsip lokal</button>
</form>
@endif
@if($search !== null)
@if($search['status']==='PREVIEW_ONLY')<p class="gm-status">Hasil dari arsip lokal tervalidasi · tidak disimpan ke database.</p>@endif
<div class="tablewrap"><table><thead><tr><th>Instrumen</th><th>Bursa</th><th>Mata uang bursa</th><th>Jenis</th></tr></thead><tbody>
@forelse($search['matches'] as $row)
<tr><td>@if($search['status']==='RESEARCH_ONLY')<a href="{{ route('ii.global-market.index',['instrument'=>$row['identity'],'q'=>$q]) }}"><strong>{{ $row['symbol'] }}</strong></a>@else<strong>{{ $row['symbol'] }}</strong>@endif<br>{{ $row['name'] }}</td><td>{{ $row['mic'] }}</td><td>{{ $row['exchange_default_currency'] }}</td><td>{{ $row['source_type']==='stock' ? 'Saham' : 'Dana' }}</td></tr>
@empty<tr><td colspan="4">Tidak ditemukan instrumen yang cocok.</td></tr>@endforelse
</tbody></table></div>
<p class="note">Maksimal 100 hasil. Mata uang bursa bukan konfirmasi mata uang masing-masing instrumen.</p>
@else<div class="gm-empty"><p>Masukkan kode atau nama perusahaan untuk membuka profil instrumen.</p></div>@endif
</section>

@if($profile)
<section class="panel" aria-labelledby="gm-profile"><h2 id="gm-profile">{{ $profile['name'] }} · {{ $profile['symbol'] }}</h2>
<div class="gm-tiles"><div class="gm-tile"><span class="caption">Bursa</span><strong>{{ $profile['mic'] }}</strong></div><div class="gm-tile"><span class="caption">Jenis instrumen</span><strong>{{ $profile['source_type']==='stock'?'Saham':'Dana' }}</strong></div><div class="gm-tile"><span class="caption">Mata uang instrumen</span><strong>{{ $profile['currency'] ?? 'Belum diketahui' }}</strong></div></div>
<form method="post" action="{{ route('ii.global-market.research') }}">@csrf
<input type="hidden" name="identity" value="{{ $profile['identity'] }}">
<button class="button" name="action" value="{{ in_array($profile['identity'],$watchlist,true)?'unwatch':'watch' }}">{{ in_array($profile['identity'],$watchlist,true)?'Hapus dari watchlist':'Tambahkan ke watchlist' }}</button></form>
<p class="note">Identitas dari katalog sumber, bukan konfirmasi listing aktif. Mata uang default bursa: {{ $profile['exchange_default_currency'] }}.</p>
@if(in_array($profile['identity'],array_column($series,'id'),true))
<p>Arsip harga didukung. Buka histori untuk melihat grafik dan indikator.</p><a href="{{ route('ii.global-market.index',['tab'=>'history','history_identity'=>$profile['identity']]) }}">Buka histori harga</a>
@else
<p role="status">Belum ada seri arsip yang didukung untuk instrumen ini. Harga dan indikator tidak ditampilkan.</p>
@endif
</section>
@endif

<section class="panel" id="gm-taiwan"><h2>Taiwan Stock Exchange</h2><p>Data penutupan harian resmi, bukan harga realtime. Terpisah dari katalog tujuh bursa.</p>

@if($taiwan['date'])
<p role="status">{{ $taiwan['coverage'] }} instrumen · {{ $taiwan['date'] }} · usia {{ $taiwan['age_days'] }} hari. {{ $taiwan['age_days']>7?'Data lama':'Data penutupan terakhir yang diperoleh' }}.</p>
<form method="get" action="{{ route('ii.global-market.index') }}#gm-taiwan"><label for="twq">Cari instrumen Taiwan</label><input id="twq" name="twq" maxlength="128" value="{{ is_string(request('twq'))?request('twq'):'' }}"><label for="tws">Urutkan</label><select id="tws" name="tws">@foreach(['identity'=>'Kode','volume_desc'=>'Volume terbesar','change_desc'=>'Perubahan intraday terbesar'] as $k=>$label)<option value="{{ $k }}" @selected(request('tws','identity')===$k)>{{ $label }}</option>@endforeach</select><button class="button">Saring</button></form>
<p>{{ $taiwan['matched'] }} hasil cocok, maksimal 100 ditampilkan.</p>
<div class="tablewrap"><table><thead><tr><th>Instrumen</th><th>Penutupan (TWD)</th><th>Volume</th><th>Intraday</th><th>Watchlist</th></tr></thead><tbody>@foreach($taiwan['rows'] as $row)<tr><td>{{ $row['identity'] }} · {{ $row['name'] }}</td><td>{{ $row['close'] }}</td><td>{{ number_format($row['volume'],0,',','.') }}</td><td class="{{ $row['intraday_pct']>=0?'gm-positive':'gm-negative' }}">{{ $row['intraday_pct'] }}%</td><td><form method="post" action="{{ route('ii.global-market.research') }}">@csrf<input type="hidden" name="identity" value="{{ $row['identity'] }}"><button class="button" name="action" value="{{ in_array($row['identity'],$watchlist,true)?'unwatch':'watch' }}">{{ in_array($row['identity'],$watchlist,true)?'Hapus':'Simpan' }}</button></form></td></tr>@endforeach</tbody></table></div>
<p class="note">Perubahan intraday dihitung dari pembukaan ke penutupan, bukan perubahan terhadap penutupan sebelumnya. Sumber: TWSE / Taiwan FSC, <a href="https://data.gov.tw/en/datasets/11549">dataset 11549</a>, <a href="https://data.gov.tw/license">Open Government Data License v1.0</a>.</p>
@else<p>Belum ada data penutupan tersimpan. <a href="{{ route('ii.global-market.index',['tab'=>'data']) }}">Perbarui sumber data</a>.</p>@endif
</section>

@elseif($tab==='country')
@include('ii.partials.issuer-country-workspace')

@elseif($tab==='screener')
@include('ii.partials.taiwan-historical-screener')
<section class="panel"><h2>Screening historis</h2><p>Bandingkan lima seri arsip yang didukung, bukan seluruh katalog atau harga terkini. Dasar harga berbeda antarseri; tidak ada ranking lintas mata uang. Negara kantor pusat berbeda dari lokasi bursa. <a href="{{ route('ii.global-market.index',['tab'=>'country']) }}">Telusuri negara emiten</a>.</p>
<form method="post" action="{{ route('ii.global-market.screen') }}">@csrf
<label for="gm-filter">Kriteria</label><select id="gm-filter" name="filter"><option value="all">Semua seri</option><option value="above_sma20">Penutupan di atas SMA20</option><option value="below_sma20">Penutupan di bawah SMA20</option></select>
<div class="gm-tiles">
<div><label for="gm-country-basis">Dasar negara</label><select id="gm-country-basis" name="country_basis">@foreach(\App\Services\IssuerCountryContext::BASIS as $key=>$label)<option value="{{ $key }}" @selected(($screen['criteria']['country_basis']??'headquarters')===$key)>{{ $label }}</option>@endforeach</select></div>
<div><label for="gm-country">Negara / yurisdiksi</label><select id="gm-country" name="country"><option value="ALL">Semua</option><option value="UNKNOWN" @selected(($screen['criteria']['country']??'')==='UNKNOWN')>Belum diketahui</option>@foreach(\App\Services\IssuerCountryContext::LABELS as $key=>$label)<option value="{{ $key }}" @selected(($screen['criteria']['country']??'')===$key)>{{ $label }}</option>@endforeach</select></div>
<div><label for="gm-mic">Bursa</label><select id="gm-mic" name="mic"><option value="">Semua bursa arsip</option>@foreach(['XNAS','XHKG','XTKS','XSHG','XETR'] as $mic)<option value="{{ $mic }}" @selected(($screen['criteria']['mic']??null)===$mic)>{{ $mic }}</option>@endforeach</select></div>
<div><label for="gm-min-rsi">RSI minimum</label><input id="gm-min-rsi" name="min_rsi" type="number" min="0" max="100" step=".01" value="{{ $screen['criteria']['min_rsi']??'' }}"></div>
<div><label for="gm-max-rsi">RSI maksimum</label><input id="gm-max-rsi" name="max_rsi" type="number" min="0" max="100" step=".01" value="{{ $screen['criteria']['max_rsi']??'' }}"></div>
<div><label for="gm-max-vol">Volatilitas maksimum (%)</label><input id="gm-max-vol" name="max_volatility" type="number" min="0" max="100" step=".01" value="{{ $screen['criteria']['max_volatility']??'' }}"></div>
<div><label for="gm-freshness">Keterkinian</label><select id="gm-freshness" name="freshness">@foreach(['all'=>'Semua','stale'=>'Historis lama','fresh'=>'Tidak kedaluwarsa'] as $key=>$label)<option value="{{ $key }}" @selected(($screen['criteria']['freshness']??'all')===$key)>{{ $label }}</option>@endforeach</select></div>
<div><label for="gm-sort">Urutkan</label><select id="gm-sort" name="sort">@foreach(['identity'=>'Kode instrumen','rsi_desc'=>'RSI tertinggi','volatility_asc'=>'Volatilitas terendah','gap_desc'=>'Jarak relatif SMA20'] as $key=>$label)<option value="{{ $key }}" @selected(($screen['criteria']['sort']??'identity')===$key)>{{ $label }}</option>@endforeach</select></div>
</div>
<label class="gm-check"><input type="checkbox" name="rights" value="1" required> Saya memiliki izin mengambil dan menelaah kelima arsip.</label><button class="button" type="submit">Saring arsip</button></form>
@if($screen)
<p role="status">{{ $screen['available'] }} dari {{ count($series) }} seri berhasil diperiksa. {{ $screen['local_count'] ?? 0 }} dari penyimpanan lokal. {{ count($screen['rows']) }} memenuhi kriteria.</p>
@if($screen['unavailable'])<p>Arsip tidak tersedia: {{ implode(', ',$screen['unavailable']) }}</p>@endif
<div class="tablewrap"><table><thead><tr><th>Instrumen</th><th>Data terakhir</th><th>Penutupan</th><th>SMA20</th><th>RSI14</th><th>Volatilitas</th><th>Jarak SMA20</th></tr></thead><tbody>@foreach($screen['rows'] as $row)<tr><td><a href="{{ route('ii.global-market.index',['instrument'=>$row['identity']]) }}">{{ $row['identity'] }}</a><br><small>{{ $row['basis']==='split_and_dividend_adjusted'?'Disesuaikan':'Rekonstruksi' }}</small></td><td>{{ $row['date'] }} · {{ $row['state']==='STALE'?'Historis lama':'Historis' }}</td><td>{{ $row['currency'] }} {{ number_format($row['price'],2,',','.') }}</td><td>{{ number_format($row['sma20'],2,',','.') }}</td><td>{{ $row['rsi14'] }}</td><td>{{ $row['volatility'] }}%</td><td>{{ $row['gap_pct'] }}%</td></tr>@endforeach</tbody></table></div>
@endif
</section>

@elseif($tab==='watchlist')
<section class="panel"><h2>Watchlist</h2>
<p>{{ count($watchlist) }} instrumen pilihan dari katalog Anda.</p>
@forelse($watchlist as $id)<div class="gm-bourse">@if(str_ends_with($id,'@XTAI'))<a href="{{ route('ii.global-market.index',['twq'=>$id]) }}#gm-taiwan">{{ $id }}</a>@else<a href="{{ route('ii.global-market.index',['instrument'=>$id]) }}">{{ $id }}</a>@endif<form method="post" action="{{ route('ii.global-market.research') }}">@csrf<input type="hidden" name="identity" value="{{ $id }}"><button class="button" name="action" value="unwatch">Hapus</button></form></div>@empty<p>Belum ada instrumen pilihan.</p>@endforelse
</section>

@elseif($tab==='history')
@include('ii.partials.taiwan-local-history')
@if($history)
<section class="panel" id="gm-result" aria-label="Hasil analisis">
<div class="gm-status" role="status">Arsip berhasil diperiksa. {{ $history['stored'] ? 'Dari penyimpanan lokal.' : 'Dari sumber penelitian.' }} Data historis, bukan harga saat ini.</div>
<h3>{{ $history['identity'] }} · {{ $history['currency'] }}</h3>
<div class="gm-tiles">
<div class="gm-tile"><span class="caption">Observasi</span><strong>{{ number_format($history['source_rows'],0,',','.') }}</strong></div>
<div class="gm-tile"><span class="caption">Penutupan terakhir</span><strong>{{ number_format($history['insight']['price'],2,',','.') }}</strong><span class="note">{{ $history['insight']['last_date'] }}</span></div>
<div class="gm-tile"><span class="caption">Rata-rata 20 observasi</span><strong>{{ number_format($history['insight']['sma20'],2,',','.') }}</strong></div>
</div>
@include('ii.partials.global-history-chart',['history'=>$history])
<p class="note">Dasar harga: {{ $history['source_price_basis']==='split_and_dividend_adjusted' ? 'disesuaikan dividen dan pemecahan saham' : 'rekonstruksi sumber, belum terverifikasi' }}. Kalender perdagangan, identitas dan satuan volume belum diverifikasi. Tidak ada izin transaksi.</p>
<details><summary>Bukti sumber</summary><p>{{ $history['source_commit'] }} · {{ $history['source_sha256'] }}</p></details>

</section>
@endif
<section class="panel"><h2>Analisis harga historis</h2><p>Pilih satu dari lima seri penelitian. Data berakhir pada Agustus 2025.</p>
<form method="post" action="{{ route('ii.global-market.acquire') }}">@csrf
<label for="gm-acquire-identity">Instrumen</label><select name="identity" id="gm-acquire-identity">@foreach($series as $item)<option value="{{ $item['id'] }}" @selected(($profile['identity'] ?? $history['identity'] ?? request('history_identity'))===$item['id'])>{{ $item['id'] }}</option>@endforeach</select>
<label class="gm-check"><input type="checkbox" name="rights" value="1" required> Saya memiliki izin mengambil dan menelaah arsip sumber ini.</label><button class="button" type="submit">Buka dan analisis</button></form>
</section>

@elseif($tab==='chart')
@include('ii.partials.tradingview-workspace')
@elseif($tab==='data')
<section class="panel"><h2>Pengisian histori otomatis Taiwan</h2><p>{{ $bulkEnabled?'Aktif':'Nonaktif' }} · {{ number_format(array_sum($bulkStatus),0,',','.') }} pekerjaan tersimpan.</p><div class="gm-tiles">@foreach(['QUEUED'=>'Antrean','OFFICIAL_STORED'=>'Selesai resmi','ALTERNATIVE_STORED'=>'Selesai alternatif','RETRY'=>'Coba kembali','WAIT'=>'Menunggu','RUNNING'=>'Berjalan','NEEDS_REVIEW'=>'Perlu diperiksa'] as $key=>$label)<div class="gm-tile"><span class="caption">{{ $label }}</span><strong>{{ number_format($bulkStatus[$key]??0,0,',','.') }}</strong></div>@endforeach</div></section>
<section class="panel"><h2>Pembaruan harga harian</h2><p>TWSE · sumber resmi · pembaruan setelah penutupan.</p><form method="post" action="{{ route('ii.global-market.research') }}">@csrf<button class="button" name="action" value="twse">Ambil dan simpan data harian</button></form></section>
<section class="panel"><h2>Cakupan katalog referensi</h2><p>{{ number_format(array_sum(array_column($exchanges,4)),0,',','.') }} instrumen dalam sumber referensi, bukan jumlah harga tersedia.</p>
@foreach($exchanges as $exchange=>$spec)<div class="gm-bourse"><span>{{ $exchange }} <small class="note">{{ $spec[2] }}</small></span><strong>{{ number_format($spec[4],0,',','.') }}</strong></div>@endforeach
<p class="note">Daftar referensi bukan verifikasi listing aktif atau kesiapan data harga.</p>
</section>

<section class="panel"><h2>Arsip harga tersimpan</h2>
<form method="post" enctype="multipart/form-data" action="{{ route('ii.global-market.research') }}">@csrf
<label for="gm-store-identity">Instrumen</label><select id="gm-store-identity" name="identity">@foreach($series as $item)<option value="{{ $item['id'] }}">{{ $item['id'] }}</option>@endforeach</select>
<label for="gm-store-file">CSV asli</label><input id="gm-store-file" type="file" name="history" required accept=".csv">
<label for="gm-storage-rights">Referensi izin penyimpanan histori</label><input id="gm-storage-rights" name="rights_reference" maxlength="400" required>
<button class="button" name="action" value="store_history">Simpan arsip</button></form>
@forelse($archives as $archive)<div class="gm-bourse"><span>{{ $archive['identity'] }} · {{ $archive['last_date'] }}</span><strong>{{ $archive['observations'] }} observasi</strong></div>@empty<p>Belum ada arsip tersimpan.</p>@endforelse
</section>

<section class="panel"><h2>Periksa riwayat harga</h2>
<p>Gunakan file CSV asli dari seri arsip yang didukung. Hasil pemeriksaan tidak disimpan ke database katalog.</p>
<form method="post" action="{{ route('ii.global-market.history') }}" enctype="multipart/form-data">
@csrf
<div><label for="gm-identity">Instrumen</label><select name="identity" id="gm-identity" required>@foreach($series as $item)<option value="{{ $item['id'] }}" @selected(($profile['identity'] ?? $history['identity'] ?? null)===$item['id'])>{{ $item['id'] }} · {{ $item['cur'] }} · {{ $item['first'] }} – {{ $item['last'] }}</option>@endforeach</select></div>
<div><label for="gm-history">File CSV (maksimal 2 MB)</label><input type="file" name="history" id="gm-history" accept=".csv,text/csv" required></div>
<label class="gm-check"><input type="checkbox" name="rights" value="1" required> Saya memiliki izin menggunakan arsip ini untuk penelitian.</label>
<button class="button" type="submit">Periksa riwayat</button>
</form>
</section>
@endif
</div>
@endsection
