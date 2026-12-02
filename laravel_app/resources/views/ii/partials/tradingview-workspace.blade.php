@php
$tvSymbols=['NASDAQ:AAPL'=>'Apple · AAPL','IDX:BBCA'=>'Bank Central Asia · BBCA','TWSE:2330'=>'TSMC · 2330','HKEX:700'=>'Tencent · 0700','TSE:7203'=>'Toyota · 7203','XETR:SAP'=>'SAP'];
$tvSymbol=request()->query('tv_symbol','NASDAQ:AAPL');
if(!is_string($tvSymbol)||!isset($tvSymbols[$tvSymbol]))$tvSymbol='NASDAQ:AAPL';
$tvEnabled=request()->query('tv_display')==='1';
$tvConfig=['symbol'=>$tvSymbol,'interval'=>'D','theme'=>'light','locale'=>'en','hide_side_toolbar'=>false,'allow_symbol_change'=>false,'calendar'=>false,'autosize'=>true,'timezone'=>'Asia/Jakarta','style'=>'1'];
$tvUrl='https://www.tradingview.com/chart/?symbol='.rawurlencode($tvSymbol);
@endphp
<section class="panel" aria-labelledby="tv-title">
<h2 id="tv-title">Grafik pasar · TradingView</h2>
<p>Grafik eksternal untuk ditinjau langsung. Tidak menjadi sumber data tersimpan atau sinyal transaksi II.</p>
<form method="get" action="{{ route('ii.global-market.index') }}" class="gm-compact">
<input type="hidden" name="tab" value="chart">
<div><label for="tv-symbol">Instrumen</label><select id="tv-symbol" name="tv_symbol">@foreach($tvSymbols as $id=>$name)<option value="{{ $id }}" @selected($id===$tvSymbol)>{{ $name }}</option>@endforeach</select></div>
<button class="button" name="tv_display" value="1">Tampilkan grafik eksternal</button>
</form>
@if($tvEnabled)
<p class="note">Grafik dimuat oleh TradingView. Harga mungkin tertunda. Status akun dan akses data ditentukan oleh TradingView.</p>
<iframe id="tv-chart-frame" title="Grafik TradingView {{ $tvSymbol }}" src="https://s.tradingview.com/widgetembed/?{{ http_build_query($tvConfig,'','&',PHP_QUERY_RFC3986) }}" style="width:100%;height:clamp(420px,65vh,720px);border:0" sandbox="allow-scripts allow-same-origin allow-popups allow-popups-to-escape-sandbox" referrerpolicy="no-referrer" loading="lazy"></iframe>
<p class="note">Grafik oleh <a href="https://www.tradingview.com/" target="_blank" rel="noopener noreferrer">TradingView</a>. Jika grafik tidak tampil, gunakan tautan Supercharts di bawah.</p>
@else
<p class="gm-status">Grafik eksternal belum dimuat. Pilih instrumen dan tekan Tampilkan grafik eksternal untuk menghubungi TradingView.</p>
@endif
<div class="gm-columns"><div><h3>Akun TradingView</h3><p>Masuk pada situs resmi TradingView di browser yang sama. II tidak memeriksa status login, menyimpan kata sandi, atau mengambil cookie. Widget tidak otomatis mewarisi akses data berlangganan.</p><a class="button" href="{{ $tvUrl }}" target="_blank" rel="noopener noreferrer">Buka Supercharts</a></div>
<div><h3>Riset lokal</h3><p>Gunakan arsip lokal untuk analisis independen.</p><a href="{{ route('ii.global-market.index',['tab'=>'history']) }}">Histori harga II</a><br><a href="https://www.investing.com/economic-calendar" target="_blank" rel="noopener noreferrer">Kalender ekonomi eksternal</a></div></div>
</section>
