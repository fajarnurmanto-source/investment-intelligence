@php
$tvSymbols=['NASDAQ:AAPL'=>'Apple · AAPL','IDX:BBCA'=>'Bank Central Asia · BBCA','TWSE:2330'=>'TSMC · 2330','HKEX:700'=>'Tencent · 0700','TSE:7203'=>'Toyota · 7203','XETR:SAP'=>'SAP'];
$tvSymbol=request()->query('tv_symbol','NASDAQ:AAPL');
if(!is_string($tvSymbol)||!isset($tvSymbols[$tvSymbol]))$tvSymbol='NASDAQ:AAPL';
if($tvCandidate) $tvSymbol=$tvCandidate['symbol'];
$tvEnabled=request()->query('tv_display')==='1' && !$tvError && (!request()->has('tv_identity') || $tvCandidate!==null);
$tvInterval=request()->query('tv_interval','D');
if(!is_string($tvInterval)||!in_array($tvInterval,['1','5','30','60','D','W','M'],true))$tvInterval='D';
$tvConfig=['symbol'=>$tvSymbol,'interval'=>$tvInterval,'theme'=>'light','locale'=>'en','hide_side_toolbar'=>false,'allow_symbol_change'=>false,'calendar'=>false,'autosize'=>true,'timezone'=>'Asia/Jakarta','style'=>'1'];
$tvUrl='https://www.tradingview.com/chart/?symbol='.rawurlencode($tvSymbol);
@endphp
<section class="panel" aria-labelledby="tv-title">
<h2 id="tv-title">Grafik pasar · TradingView</h2>
<p>Grafik eksternal · status feed belum diverifikasi oleh II. Periksa label pada grafik: real-time, delayed, indicative atau End of day data.</p>
@if($tvError)<p role="alert">Instrumen atau pencarian tidak dapat diverifikasi pada katalog lokal.</p>@endif
<form method="get" action="{{ route('ii.global-market.index') }}" class="gm-compact">
<input type="hidden" name="tab" value="chart"><div><label for="tv-q">Cari di katalog lokal</label><input id="tv-q" name="tv_q" maxlength="128" required placeholder="Kode atau nama saham" value="{{ is_string(request()->query('tv_q'))?request()->query('tv_q'):'' }}"></div><button class="button">Cari</button>
</form>
@if(request()->has('tv_q')&&!$tvError)
<p class="note">Maksimal 100 hasil katalog sebelum penyaringan format. Kecocokan simbol TradingView masih perlu diperiksa pada grafik.</p>
@forelse($tvMatches as $match)
<div class="gm-bourse"><span>{{ $match['name'] }} · {{ $match['identity'] }}</span><a href="{{ route('ii.global-market.index',['tab'=>'chart','tv_identity'=>$match['identity'],'tv_display'=>'1']) }}">Tampilkan {{ $match['symbol'] }}</a></div>
@empty<p>Tidak ada kandidat yang dapat dipetakan. Simbol khusus belum didukung.</p>@endforelse
@endif
@if($tvCandidate)<p><strong>{{ $tvCandidate['name'] }} · {{ $tvSymbol }}</strong> — kandidat dari katalog, belum terverifikasi oleh TradingView.</p>@endif
<form method="get" action="{{ route('ii.global-market.index') }}" class="gm-compact">
<input type="hidden" name="tab" value="chart">
@if($tvCandidate)<input type="hidden" name="tv_identity" value="{{ $tvCandidate['identity'] }}"><div><label>Instrumen katalog</label><p>{{ $tvSymbol }}</p><a href="{{ route('ii.global-market.index',['tab'=>'chart']) }}">Pilih instrumen lain</a></div>@else
<div><label for="tv-symbol">Instrumen</label><select id="tv-symbol" name="tv_symbol">@foreach($tvSymbols as $id=>$name)<option value="{{ $id }}" @selected($id===$tvSymbol)>{{ $name }}</option>@endforeach</select></div>@endif
<div><label for="tv-interval">Interval</label><select id="tv-interval" name="tv_interval">@foreach(['1'=>'1 menit','5'=>'5 menit','30'=>'30 menit','60'=>'1 jam','D'=>'Harian','W'=>'Mingguan','M'=>'Bulanan'] as $id=>$name)<option value="{{ $id }}" @selected($id===$tvInterval)>{{ $name }}</option>@endforeach</select></div><button class="button" name="tv_display" value="1">Tampilkan grafik eksternal</button>
</form>
@if($tvEnabled)
<p class="note">Status feed: UNKNOWN (belum terverifikasi). Interval pendek tidak menjamin data intraday. Widget BBCA pada uji 2 Desember 2026 menampilkan End of day data; status itu bukan jaminan untuk sesi berikutnya.</p>
<iframe id="tv-chart-frame" title="Grafik TradingView {{ $tvSymbol }}" src="https://s.tradingview.com/widgetembed/?{{ http_build_query($tvConfig,'','&',PHP_QUERY_RFC3986) }}" style="width:100%;height:clamp(420px,78vh,920px);border:0" sandbox="allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" loading="lazy"></iframe>
<p class="note">Grafik oleh <a href="https://www.tradingview.com/" target="_blank" rel="noopener noreferrer">TradingView</a>. Jika grafik tidak tampil, gunakan tautan Supercharts di bawah.</p>
@else
<p class="gm-status">Grafik eksternal belum dimuat. Pilih instrumen dan tekan Tampilkan grafik eksternal untuk menghubungi TradingView.</p>
@endif
<div class="gm-columns"><div><h3>Akun TradingView</h3><p>Masuk pada situs resmi TradingView di browser yang sama. II tidak memeriksa status login, menyimpan kata sandi, atau mengambil cookie. Widget tidak otomatis mewarisi akses data berlangganan.</p><a class="button" href="{{ $tvUrl }}" target="_blank" rel="noopener noreferrer">Buka Supercharts</a></div>
<div><h3>Riset lokal</h3><p>Gunakan arsip lokal untuk analisis independen.</p><a href="{{ route('ii.global-market.index',['tab'=>'history']) }}">Histori harga II</a><br><a href="https://www.investing.com/economic-calendar" target="_blank" rel="noopener noreferrer">Kalender ekonomi eksternal</a></div></div>
</section>
