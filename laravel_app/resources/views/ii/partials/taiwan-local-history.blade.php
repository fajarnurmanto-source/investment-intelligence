<section class="panel" aria-labelledby="taiwan-local-title">
<h2 id="taiwan-local-title">Histori saham Taiwan</h2>
<p>Baca data yang telah tersimpan, tanpa menghubungi penyedia. Data resmi TWSE didahulukan; FinMind mengisi tanggal yang belum tersedia dari TWSE.</p>
<form method="get" action="{{ route('ii.global-market.index') }}"><input type="hidden" name="tab" value="history"><label for="taiwan-code">Kode saham Taiwan (4 digit)</label><input id="taiwan-code" name="taiwan_code" pattern="[0-9]{4}" maxlength="4" required value="{{ is_string(request('taiwan_code'))?request('taiwan_code'):'' }}" placeholder="2330"><button class="button">Buka histori lokal</button></form>
@if($taiwanHistoryError)<p role="alert">Histori belum dapat diverifikasi. Data tidak ditampilkan.</p>@endif
@if($taiwanHistory)
<h3>{{ $taiwanHistory['identity'] }} · TWD</h3>
<div class="gm-tiles"><div class="gm-tile"><span class="caption">Observasi resmi TWSE</span><strong>{{ $taiwanHistory['official'] }}</strong></div><div class="gm-tile"><span class="caption">Observasi alternatif FinMind</span><strong>{{ $taiwanHistory['alternative'] }}</strong></div><div class="gm-tile"><span class="caption">Arsip bulanan FinMind</span><strong>{{ $taiwanHistory['alternative_months'] }}</strong></div></div>
@if($taiwanHistory['conflicts'])<p role="alert">{{ count($taiwanHistory['conflicts']) }} tanggal berbeda antarpenyedia. Data resmi tetap diprioritaskan.</p>@endif
@if($taiwanHistory['last'])<p>Penutupan terakhir tersimpan: {{ $taiwanHistory['last']['close'] }} TWD · {{ $taiwanHistory['last']['date'] }} · {{ $taiwanHistory['last']['provider'] }}.</p>
@if($taiwanHistory['sma20']!==null)<p>Rata-rata 20 observasi resmi: {{ number_format($taiwanHistory['sma20'],2,',','.') }} TWD.</p>@endif
@php
$plot=array_slice($taiwanHistory['rows'],-120);$prices=array_column($plot,'close');$min=min($prices);$range=max(0.000001,max($prices)-$min);$points=[];foreach($plot as $i=>$p){$points[]=round(10+580*$i/max(1,count($plot)-1),2).','.round(130-110*($p['close']-$min)/$range,2);}
@endphp
<svg viewBox="0 0 600 150" width="100%" role="img" aria-label="Grafik penutupan hingga 120 observasi terakhir"><polyline points="{{ implode(' ',$points) }}" fill="none" stroke="#147d78" stroke-width="2"/>@foreach($plot as $i=>$p)<circle cx="{{ round(10+580*$i/max(1,count($plot)-1),2) }}" cy="{{ round(130-110*($p['close']-$min)/$range,2) }}" r="2.5" fill="{{ $p['provider']==='TWSE'?'#147d78':'#b77932' }}"/>@endforeach</svg>
<p class="note">Hijau: TWSE. Jingga: FinMind. Jarak titik menunjukkan urutan observasi, bukan kalender lengkap. Maksimal 120 titik terakhir.</p>
<div class="tablewrap"><table><thead><tr><th>Tanggal</th><th>Open</th><th>High</th><th>Low</th><th>Close</th><th>Volume</th><th>Sumber</th></tr></thead><tbody>@foreach(array_reverse(array_slice($taiwanHistory['rows'],-100)) as $r)<tr><td>{{ $r['date'] }}</td><td>{{ $r['open'] }}</td><td>{{ $r['high'] }}</td><td>{{ $r['low'] }}</td><td>{{ $r['close'] }}</td><td>{{ number_format($r['volume'],0,',','.') }}</td><td>{{ $r['provider'] }}</td></tr>@endforeach</tbody></table></div>
@else<p>Belum ada histori tersimpan untuk kode ini.</p>@endif
<p class="note">FinMind: penelitian individu nonkomersial, bukan sumber independen dari bursa. Kalender dan penyesuaian corporate action belum diverifikasi. Tidak ada izin transaksi.</p>
@endif
</section>
