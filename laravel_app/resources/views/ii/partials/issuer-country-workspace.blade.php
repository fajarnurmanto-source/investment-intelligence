<section class="panel" aria-labelledby="country-title">
<h2 id="country-title">Negara emiten &amp; konteks ekonomi</h2>
<p>Gunakan negara kantor pusat untuk menyaring emiten berdasarkan konteks bisnis; gunakan domisili hukum untuk regulasi perusahaan, atau lokasi bursa untuk aturan perdagangan. Ketiganya dapat berbeda.</p>
@if($countryError)<p role="alert">Data negara atau parameter pencarian belum dapat diperiksa. Tidak ada hasil yang diasumsikan.</p>@endif
@php
$c=$countryResults;$basis=$c['basis']??'headquarters';$country=$c['country']??'ALL';$codes=\App\Services\IssuerCountryContext::LABELS;
foreach(array_keys($c['counts']??[]) as $code)if($code!=='UNKNOWN'&&!isset($codes[$code]))$codes[$code]=$code;
asort($codes);
@endphp
<form method="get" action="{{ route('ii.global-market.index') }}">
<input type="hidden" name="tab" value="country">
<div class="gm-tiles">
<div><label for="country-basis">Dasar pengelompokan</label><select id="country-basis" name="country_basis">@foreach(\App\Services\IssuerCountryContext::BASIS as $key=>$label)<option value="{{ $key }}" @selected($basis===$key)>{{ $label }}</option>@endforeach</select></div>
<div><label for="country-code">Negara / yurisdiksi</label><select id="country-code" name="country"><option value="ALL">Semua</option><option value="UNKNOWN" @selected($country==='UNKNOWN')>Belum diketahui</option>@foreach($codes as $key=>$label)<option value="{{ $key }}" @selected($country===$key)>{{ $label }}@if(isset($c['counts'][$key])) ({{ number_format($c['counts'][$key],0,',','.') }})@endif</option>@endforeach</select></div>
<div><label for="country-q">Kode atau nama perusahaan</label><input id="country-q" name="country_q" maxlength="128" value="{{ $c['query']??'' }}" placeholder="Opsional"></div>
</div><button class="button" type="submit">Saring saham</button></form>
@if($c)
<div class="gm-tiles" style="margin-top:14px">
<div class="gm-tile"><span class="caption">Kandidat penelitian</span><strong>{{ number_format($c['universe'],0,',','.') }}</strong></div>
<div class="gm-tile"><span class="caption">Negara belum diketahui (dasar terpilih)</span><strong>{{ number_format($c['unknown'],0,',','.') }}</strong></div>
<div class="gm-tile"><span class="caption">Cocok dengan filter</span><strong>{{ number_format($c['total'],0,',','.') }}</strong></div>
</div>
@php $macro=\App\Services\IssuerCountryContext::macroContext($country); @endphp
@if($macro)
<div class="gm-status" style="margin-top:12px"><strong>Konteks {{ \App\Services\IssuerCountryContext::label($country) }}</strong><p>Sumber rujukan resmi: <a href="{{ $macro['bank_url'] }}" target="_blank" rel="noopener noreferrer">{{ $macro['bank'] }}</a> · <a href="{{ $macro['statistics_url'] }}" target="_blank" rel="noopener noreferrer">{{ $macro['statistics'] }}</a>. Ini rujukan, belum merupakan data numerik atau penilaian dampak otomatis.</p></div>
@endif
<div class="tablewrap"><table><thead><tr><th>Instrumen</th><th>Kantor pusat</th><th>Domisili hukum</th><th>Lokasi bursa</th><th>Bukti negara</th></tr></thead><tbody>
@forelse($c['rows'] as $row)
@php $cc=$row['country_context']; @endphp
<tr><td>@if($row['catalog_profile'])<a href="{{ route('ii.global-market.index',['instrument'=>$row['identity']]) }}">{{ $row['identity'] }}</a>@else<strong>{{ $row['identity'] }}</strong>@endif<br>{{ $row['name'] }}<br><small>{{ $row['instrument_type']==='STOCK_CANDIDATE'?'Kandidat saham':'Saham menurut sumber' }}</small></td><td>{{ \App\Services\IssuerCountryContext::label($cc['headquarters_country']) }}</td><td>{{ \App\Services\IssuerCountryContext::label($cc['domicile_country']) }}</td><td>{{ \App\Services\IssuerCountryContext::label($cc['listing_country']) }}</td><td>{{ ['PRIMARY_SOURCE_REFERENCE'=>'Rujukan primer','OWNER_ATTESTED_REFERENCE'=>'Referensi dikonfirmasi pemilik','CONFLICT_REVIEW'=>'Konflik perlu diperiksa','UNKNOWN'=>'Belum diketahui'][$cc['source_status']]??'Belum diketahui' }}<br><small>{{ $cc['observed_on']??'' }}</small>@foreach($cc['sources'] as $url)<br><a href="{{ $url }}" target="_blank" rel="noopener noreferrer">Sumber {{ $loop->iteration }}</a>@endforeach</td></tr>
@empty<tr><td colspan="5">Tidak ada kandidat cocok. Negara yang belum diketahui tidak dimasukkan ke negara lain secara otomatis.</td></tr>@endforelse
</tbody></table></div>
<p>Halaman {{ $c['page'] }} dari {{ $c['pages'] }} · maksimal 100 hasil per halaman.</p>
@foreach(['Sebelumnya'=>-1,'Berikutnya'=>1] as $text=>$offset)
@if($c['page']+$offset>=1&&$c['page']+$offset<=$c['pages'])
<a href="{{ route('ii.global-market.index',['tab'=>'country','country_basis'=>$basis,'country'=>$country,'country_q'=>$c['query'],'country_page'=>$c['page']+$offset]) }}">{{ $text }}</a>
@endif
@endforeach
@endif
<p class="note">Lokasi bursa diturunkan dari MIC; negara emiten hanya dari bukti profil. Katalog ini bukan konfirmasi listing aktif, identitas historis, kelengkapan data harga, atau eksposur pendapatan geografis. Tidak ada rekomendasi transaksi.</p>
</section>