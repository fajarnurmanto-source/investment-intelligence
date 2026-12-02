<style>
.gm-chart{margin:20px 0;border:1px solid var(--ii-border);border-radius:16px;padding:16px;min-width:0}.gm-chart svg{display:block;width:100%;height:auto;max-height:360px}.gm-chart input[type=range]{width:100%;padding:0}.gm-chart-controls{display:flex;flex-wrap:wrap;gap:10px;align-items:center;margin-bottom:12px}.gm-chart-controls label{display:flex;gap:6px;align-items:center}.gm-chart-controls select{width:auto}.gm-chart-controls input{width:auto}.gm-chart-key{display:flex;gap:16px;flex-wrap:wrap;font-size:.85rem;margin:8px 0}.gm-chart-readout{font-variant-numeric:tabular-nums;min-height:1.5em;overflow-wrap:anywhere}.gm-chart svg text{font-size:12px;fill:#43596a}.gm-chart .gridline{stroke:#dfe7ec;stroke-width:1}.gm-chart .close-line{stroke:#147d78;stroke-width:2.4;fill:none}.gm-chart .ma20-line{stroke:#a36b13;stroke-width:1.8;fill:none}.gm-chart .ma50-line{stroke:#5074a5;stroke-width:1.8;fill:none}
</style>
<div class="gm-chart" id="gm-price-chart">
<h3>Pergerakan harga historis</h3>
<p class="note">Volume mengikuti angka sumber; satuannya belum terverifikasi. Grafik historis, bukan live. Basis harga: {{ $history['source_price_basis'] }}.</p>
<p class="note">Sumbu waktu mengikuti urutan observasi yang tersedia, bukan kalender perdagangan terverifikasi.</p>
<div class="gm-chart-controls">
<label>Jenis grafik <select id="gm-kind"><option value="line">Garis</option><option value="candle">Candlestick</option></select></label>
<label>Periode <select id="gm-window"><option value="20">20 observasi</option><option value="60">60 observasi</option><option value="120">120 observasi</option><option value="250" selected>250 observasi</option></select></label>
<label><input type="checkbox" id="gm-ma20" checked> SMA20</label>
<label><input type="checkbox" id="gm-ma50" checked> SMA50</label>
</div>
<svg id="gm-chart-svg" viewBox="0 0 720 340" role="img" aria-label="Grafik penutupan dan rata-rata bergerak historis">
<title>Grafik riwayat harga</title>
<g id="gm-grid"></g><g id="gm-candles"></g><g id="gm-volume"></g><polyline id="gm-close-line" class="close-line"/><polyline id="gm-ma20-line" class="ma20-line"/><polyline id="gm-ma50-line" class="ma50-line"/>
<line id="gm-cursor" stroke="#71869a" stroke-dasharray="4 4" y1="16" y2="260"/><circle id="gm-dot" r="4" fill="#147d78"/>
</svg>
<div class="gm-chart-key"><span style="color:#147d78">● Penutupan</span><span style="color:#a36b13">● SMA20</span><span style="color:#5074a5">● SMA50</span></div>
<label for="gm-point">Telusuri tanggal pada grafik</label><input id="gm-point" type="range" min="0" max="249" value="249" step="1">
<p id="gm-readout" class="gm-chart-readout" aria-live="polite"></p>
<noscript><p>Grafik interaktif memerlukan JavaScript. Ringkasan indikator tetap tersedia di bawah.</p></noscript>
</div>
<div class="gm-tiles">
<div class="gm-tile"><span class="caption">SMA50</span><strong>{{ number_format($history['insight']['sma50'],2,',','.') }}</strong><span class="note">Rata-rata 50 observasi</span></div>
<div class="gm-tile"><span class="caption">RSI14</span><strong>{{ number_format($history['insight']['rsi14'],2,',','.') }}</strong><span class="note">Momentum historis (0–100)</span></div>
<div class="gm-tile"><span class="caption">ATR14</span><strong>{{ number_format($history['insight']['atr14_pct'],2,',','.') }}%</strong><span class="note">Rentang harga relatif</span></div>
<div class="gm-tile"><span class="caption">Volatilitas 20 observasi</span><strong>{{ number_format($history['volatility20_pct'],2,',','.') }}%</strong><span class="note">Simpangan baku return log, tidak disetahunkan</span></div>
</div>
<p class="note">Data terakhir {{ $history['insight']['last_date'] }}. Indikator adalah pengamatan historis, bukan rekomendasi atau sinyal transaksi terkini.</p>
<script>
(function(){
'use strict';
const rows = {{ Illuminate\Support\Js::from($history['chart']) }};
const currency = {{ Illuminate\Support\Js::from($history['currency']) }};
const byId = id => document.getElementById(id);
const svg=byId('gm-chart-svg'), slider=byId('gm-point'), windowSelect=byId('gm-window');
const ma20=byId('gm-ma20'),ma50=byId('gm-ma50'),kind=byId('gm-kind');
const fmt = new Intl.NumberFormat('id-ID',{maximumFractionDigits:4});
const ns='http://www.w3.org/2000/svg';
let visible=[], x, y;
function node(tag,attrs,text){const e=document.createElementNS(ns,tag);Object.entries(attrs).forEach(([k,v])=>e.setAttribute(k,String(v)));if(text!==undefined)e.textContent=text;return e;}
function cursor(index){if(!visible.length)return;const i=Math.min(visible.length-1,Math.max(0,Number(index)||0));const row=visible[i];slider.value=String(i);const cx=x(i),cy=y(row.close);byId('gm-cursor').setAttribute('x1',cx);byId('gm-cursor').setAttribute('x2',cx);byId('gm-dot').setAttribute('cx',cx);byId('gm-dot').setAttribute('cy',cy);byId('gm-readout').textContent=row.date+' · '+currency+' · O '+fmt.format(row.open)+' H '+fmt.format(row.high)+' L '+fmt.format(row.low)+' C '+fmt.format(row.close)+' · Volume '+fmt.format(row.volume)+(ma20.checked&&row.sma20!==null?' · SMA20 '+fmt.format(row.sma20):'')+(ma50.checked&&row.sma50!==null?' · SMA50 '+fmt.format(row.sma50):'');}
function draw(){visible=rows.slice(-Number(windowSelect.value));if(!visible.length)return;const vals=visible.flatMap(r=>[r.close,...(kind.value==='candle'?[r.open,r.high,r.low]:[]),...(ma20.checked?[r.sma20]:[]),...(ma50.checked?[r.sma50]:[])]).filter(Number.isFinite);let lo=Math.min(...vals),hi=Math.max(...vals);if(hi===lo){lo-=Math.max(Math.abs(lo)*.01,.000001);hi+=Math.max(Math.abs(hi)*.01,.000001);}const pad=(hi-lo)*.06;lo-=pad;hi+=pad;x=i=>72+636*i/Math.max(visible.length-1,1);y=v=>260-244*(v-lo)/(hi-lo);const grid=byId('gm-grid');grid.replaceChildren();for(let i=0;i<=4;i++){const val=lo+(hi-lo)*i/4,py=y(val);grid.append(node('line',{x1:72,x2:708,y1:py,y2:py,class:'gridline'}),node('text',{x:66,y:py+4,'text-anchor':'end'},fmt.format(val)));}grid.append(node('text',{x:72,y:282},visible[0].date),node('text',{x:708,y:282,'text-anchor':'end'},visible[visible.length-1].date));function series(id,key,show){byId(id).setAttribute('points',show?visible.map((r,i)=>Number.isFinite(r[key])?x(i)+','+y(r[key]):'').filter(Boolean).join(' '):'');}const candles=byId('gm-candles'),volume=byId('gm-volume');candles.replaceChildren();volume.replaceChildren();const maxVol=Math.max(1,...visible.map(r=>r.volume));const width=Math.min(12,Math.max(1,480/visible.length));visible.forEach((r,i)=>{const cx=x(i),color=r.close>=r.open?'#147d78':'#b04450';if(kind.value==='candle'){candles.append(node('line',{x1:cx,x2:cx,y1:y(r.high),y2:y(r.low),stroke:color}),node('rect',{x:cx-width/2,y:Math.min(y(r.open),y(r.close)),width,height:Math.max(1,Math.abs(y(r.open)-y(r.close))),fill:color}));}volume.append(node('rect',{x:cx-width/2,y:330-28*r.volume/maxVol,width,height:28*r.volume/maxVol,fill:color,opacity:.45}));});series('gm-close-line','close',kind.value==='line');series('gm-ma20-line','sma20',ma20.checked);series('gm-ma50-line','sma50',ma50.checked);slider.max=String(visible.length-1);cursor(visible.length-1);}
[windowSelect,ma20,ma50,kind].forEach(e=>e.addEventListener('change',draw));slider.addEventListener('input',()=>cursor(slider.value));svg.addEventListener('pointermove',event=>{if(!x||!visible.length)return;const p=svg.createSVGPoint();p.x=event.clientX;p.y=event.clientY;const matrix=svg.getScreenCTM();if(!matrix)return;const local=p.matrixTransform(matrix.inverse());cursor(Math.round((local.x-72)/636*(visible.length-1)));});draw();
})();
</script>
