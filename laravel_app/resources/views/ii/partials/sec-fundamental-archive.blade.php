<section class="panel" aria-labelledby="sec-archive-title">
<h2 id="sec-archive-title">Arsip fundamental SEC</h2>
<p>Data tahunan US-GAAP dari laporan 10-K. Arsip asli disimpan untuk penelitian pribadi dan dapat dibaca kembali tanpa internet. Angka belum direkonsiliasi secara independen.</p>
@if(!$secArchiveOwner)<p role="alert">Fitur ini hanya tersedia bagi pemilik workspace.</p>@else
<form method="POST" action="{{ route('ii.fundamentals.sec-archive.acquire') }}">@csrf
<div class="split"><div class="field"><label for="archive-cik">Nomor CIK</label><input id="archive-cik" name="cik" pattern="[0-9]{1,10}" maxlength="10" required placeholder="0000320193"></div><div class="field"><label for="archive-contact">Email kontak penelitian yang dapat dihubungi SEC</label><input id="archive-contact" name="contact" type="email" maxlength="180" required autocomplete="off"></div></div>
<label class="checkline"><input type="checkbox" name="rights" value="1" required> Saya mengonfirmasi kontak yang sah dan penggunaan individu, tanpa redistribusi.</label>
<label class="checkline"><input type="checkbox" name="refresh" value="1"> Periksa versi baru dari SEC (opsional).</label>
<button class="button">Ambil atau buka arsip</button></form>
<p class="caption">Tanpa API key atau biaya. Kontak diteruskan ke SEC sebagai identitas akses, bukan disimpan di arsip fundamental. <a href="https://www.sec.gov/search-filings/edgar-application-programming-interfaces">Dokumentasi SEC</a>.</p>
@if($secArchiveError)<p role="alert">Arsip belum dapat diverifikasi.</p>@endif
<h3>Impor arsip yang sudah diperoleh secara sah</h3>
<p class="caption">Gunakan berkas Companyfacts JSON asli yang telah tersedia. Jangan mengulang akses SEC selama pembatasan berlaku. Unggahan tidak dianggap sebagai respons API yang diverifikasi II.</p>
<form method="POST" action="{{ route('ii.fundamentals.sec-archive.import') }}" enctype="multipart/form-data">@csrf
<div class="field"><label for="upload-cik">Nomor CIK</label><input id="upload-cik" name="cik" pattern="[0-9]{1,10}" maxlength="10" required></div>
<div class="field"><label for="companyfacts-file">Berkas JSON asli (maks. 20 MB)</label><input id="companyfacts-file" type="file" name="companyfacts" accept=".json,application/json" required></div>
<label class="checkline"><input type="checkbox" name="rights" value="1" required> Saya menyatakan berkas berasal dari SEC dan diperoleh secara sah untuk riset pribadi, tanpa redistribusi.</label>
<button class="button">Simpan arsip lokal</button></form>
<h3>Arsip API tersimpan</h3>
@forelse($secArchives as $a)<div class="status-line"><a href="{{ route('ii.fundamentals.index',['workspace'=>'sec_archive','cik'=>$a->cik]) }}">CIK {{ $a->cik }}</a><small>{{ $a->versions }} versi · {{ $a->fetched_at }} UTC</small></div>@empty<p>Belum ada arsip.</p>@endforelse
<h3>Arsip unggahan</h3>
@forelse($secUploads as $a)<div class="status-line"><a href="{{ route('ii.fundamentals.index',['workspace'=>'sec_archive','cik'=>$a->cik]) }}">CIK {{ $a->cik }}</a><small>{{ $a->versions }} versi · asal dinyatakan pengguna</small></div>@empty<p>Belum ada unggahan.</p>@endforelse
@if($secAnalysis)
<p><strong>{{ $secAnalysis['origin']==='SEC_OFFICIAL_API'?'Respons API SEC langsung':'Unggahan pengguna — asal belum diverifikasi II' }}</strong></p>
<h3>{{ $secAnalysis['entity_name'] }} · CIK {{ $secAnalysis['cik'] }}</h3>
<p>USD · {{ count($secAnalysis['periods']) }} periode · pembacaan lokal tanpa permintaan eksternal.</p>
<div class="tablewrap"><table><thead><tr><th>Periode akhir</th><th>Pendapatan (USD)</th><th>Laba bersih (USD)</th><th>Margin (%)</th><th>ROE akhir (%)</th><th>ROA akhir (%)</th><th>Pertumbuhan pendapatan (%)</th><th>Margin arus kas operasi (%)</th></tr></thead><tbody>
@foreach($secAnalysis['periods'] as $p)<tr><td>{{ $p['period_end'] }}</td>@foreach(['revenue','net_income_attributable','net_margin_pct','roe_end_pct','roa_end_pct','revenue_growth_pct','ocf_margin_pct'] as $field)<td>{{ $fmt($p[$field],in_array($field,['revenue','net_income_attributable'],true)?0:2) }}</td>@endforeach</tr>@endforeach
</tbody></table></div>
<p class="caption">ROE dan ROA menggunakan saldo akhir, bukan rata-rata. Pertumbuhan tahunan hanya jika tahun berurutan. Tidak tersedia bukan berarti nol. Valuasi ditahan hingga basis saham, harga, dan rekonsiliasi terpenuhi.</p>
<details><summary>Bukti sumber</summary><p class="mono">{{ $secAnalysis['source_sha256'] }}</p><a href="{{ $secAnalysis['source_url'] }}">Alamat sumber SEC yang dirujuk</a></details>
@endif
@endif
</section>