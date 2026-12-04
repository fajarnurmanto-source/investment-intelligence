@extends('ii.layout')
@section('title','Pengaturan AI')
@section('surface','ii-light-content')
@section('content')
<div style="max-width:850px;margin:auto;display:grid;gap:18px;min-width:0">
 <header><p class="eyebrow">Pengaturan</p><h1>AI untuk riset bukti</h1><p>Pilih konektor AI untuk riset bukti. II tetap berfungsi tanpa AI.</p></header>
 @if($errors->any())<p role="alert">{{ $errors->first() }}</p>@endif
 <article class="panel">
  <h2>Pilih penyedia AI</h2>
  <p>Gunakan provider alternatif saat provider utama mengalami gangguan. II tidak mengirim ulang atau memindahkan data otomatis tanpa pratinjau dan persetujuan baru.</p>
  <form method="get" action="{{ route('ii.cloud-ai.index') }}" id="ii-ai-provider-form">
   <label for="ii-ai-provider">Konektor AI</label>
   <div style="display:flex;flex-wrap:wrap;gap:8px;align-items:center">
    <select name="provider" id="ii-ai-provider" style="flex:1 1 240px;min-width:0" aria-describedby="ii-ai-provider-help">
     @foreach($providers as $id=>$p)
      <option value="{{ $id }}" @selected($id===$provider)>{{ $p['name'] }}</option>
     @endforeach
    </select>
    <button type="submit" id="ii-ai-provider-apply">Terapkan</button>
   </div>
   <p id="ii-ai-provider-help" class="hint">Mengubah pilihan hanya membuka pengaturan konektor; tidak mengirim data atau menjalankan AI.</p>
  </form>
  @php($selectedProvider=$providers[$provider])
  <p><strong>Model:</strong> {{ $selectedProvider['model'] }}<br>
   <strong>Status:</strong> {{ !$enabled ? 'Dinonaktifkan' : ($selectedProvider['review_expired'] ? 'Review kebijakan diperlukan' : ($selectedProvider['cost_stop'] ? 'Dihentikan karena risiko biaya' : ($selectedProvider['cooldown'] ? 'Jeda sementara' : (!$selectedProvider['connected'] ? 'Belum terhubung' : ($selectedProvider['qualified'] ? 'Kualifikasi berlaku' : 'Perlu kualifikasi'))))) }}</p>
  <script src="{{ asset('ii/ai-provider-select.js') }}" defer></script>
  <p>Reservasi permintaan semua penyedia hari ini (UTC): {{ $daily_reserved }}/10. Tidak ada permintaan otomatis.</p>
 </article>
 <article class="panel">
  <h2>Akun penyedia: {{ $profile['name'] }}</h2>
  <p>{{ !$enabled ? 'AI dinonaktifkan oleh pengaturan keamanan' : ($connected ? 'AI siap digunakan setelah persetujuan' : 'AI belum aktif — hubungkan akun gratis Anda') }}</p>
  <p>Gunakan proyek khusus Free Tier tanpa billing aktif. API key bukan bukti biaya nol. Pahami kebijakan pemrosesan dan retensi masing-masing penyedia. @if($provider==='gemini_ai')Google dapat menggunakan konten Free Tier untuk peningkatan produk.@else Groq dapat menyimpan data dalam kondisi tertentu untuk keandalan dan pencegahan penyalahgunaan; periksa Data Controls.@endif Jangan kirim data rahasia atau berlisensi terbatas.</p>
  <p><a href="{{ $profile['key_url'] }}" target="_blank" rel="noopener noreferrer">Buat API key {{ $profile['name'] }}</a> · <a href="{{ $profile['terms_url'] }}" target="_blank" rel="noopener noreferrer">Harga dan Free Tier</a> @if($provider==='groq_ai') · <a href="https://console.groq.com/docs/your-data" target="_blank" rel="noopener noreferrer">Kebijakan data Groq</a>@endif</p>
  <form method="post" action="{{ route('ii.cloud-ai.connect') }}" autocomplete="off">@csrf<input type="hidden" name="provider" value="{{ $provider }}">
   <label for="ai-key">API key {{ $profile['name'] }}</label><input id="ai-key" type="password" name="api_key" required maxlength="512" autocomplete="off">
   <label for="ai-password">Kata sandi akun II</label><input id="ai-password" type="password" name="password" required maxlength="512" autocomplete="current-password">
   <label><input type="checkbox" style="width:auto" name="free_project" value="1" required> Saya telah memeriksa proyek ini Free Tier dan billing tidak aktif.</label>
   <button type="submit" @disabled(!$enabled)>Hubungkan AI (simpan kunci terenkripsi)</button>
  </form>
  @if($connected)<form method="post" action="{{ route('ii.cloud-ai.disconnect') }}">@csrf<input type="hidden" name="provider" value="{{ $provider }}"><label for="disconnect-password">Kata sandi akun II</label><input id="disconnect-password" type="password" name="password" required maxlength="512"><button type="submit">Hapus kunci AI</button></form>@endif
 </article>
 <article class="panel">
  <h2>Uji AI dan bukti</h2>
  <p>Pratinjau tidak mengirim data. Kosongkan ID untuk menguji model dengan data fiktif. Dokumen nyata membutuhkan review hak transfer terpisah.</p>
  <form method="post" action="{{ route('ii.cloud-ai.preview') }}">@csrf<input type="hidden" name="provider" value="{{ $provider }}">
   <label for="doc-id">ID dokumen (opsional)</label><input id="doc-id" type="number" min="1" name="document_id">
   <label for="cutoff">Cutoff UTC (untuk dokumen)</label><input id="cutoff" type="date" name="cutoff">
   <button type="submit">Pratinjau data yang akan dikirim</button>
  </form>
  @if($preview)
   <p>Tujuan pengiriman: {{ $profile['name'] }} · {{ $profile['model'] }}</p>
   <p role="status">{{ $preview['status'] }}</p>
   @if($preview['status']==='PREVIEW_ONLY')
    <pre style="white-space:pre-wrap;overflow-wrap:anywhere;max-height:360px;overflow:auto">{{ json_encode($preview['body'], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) }}</pre>
    <form method="post" action="{{ route('ii.cloud-ai.run') }}">@csrf<input type="hidden" name="provider" value="{{ $provider }}">
     <input type="hidden" name="preview_sha256" value="{{ $preview['preview_sha256'] }}">
     <input type="hidden" name="document_id" value="{{ $preview['document_id'] }}">
     <input type="hidden" name="cutoff" value="{{ $preview['cutoff'] }}">
     <label><input type="checkbox" style="width:auto" name="free_project" value="1" required> Saya baru saja memastikan billing proyek tidak aktif.</label>
     <label><input type="checkbox" style="width:auto" name="approve_transfer" value="1" required> Saya menyetujui pengiriman persis data di atas kepada {{ $profile['name'] }} sesuai kebijakan pemrosesan dan retensi penyedia ini.</label>
     <button type="submit" @disabled(!$enabled||!$connected||$providers[$provider]['cost_stop']||$providers[$provider]['cooldown']||$providers[$provider]['review_expired'])>Jalankan AI</button>
    </form>
   @endif
  @endif
  @if($result)
   <p role="status">{{ match($result['reason']??$result['status']) {
       'II_CLOUD_AI_WAIT_QUOTA','HOLD_PROVIDER_COOLDOWN'=>'Penyedia AI membatasi permintaan. Analisis lokal tetap tersedia; jangan mengulang pengiriman saat pembatasan aktif.',
       'II_CLOUD_AI_BLOCKED_COST','BLOCKED_COST'=>'AI dihentikan untuk melindungi anggaran Rp0.',
       'II_CLOUD_AI_ACCESS_HOLD'=>'Penyedia menolak akses atau parameter. Periksa status proyek dan model, tanpa mengaktifkan billing.',
       'HOLD_LOCAL_DAILY_CAP'=>'Batas harian II tercapai. Gunakan hasil lokal.',
       'II_CLOUD_AI_HTTP_503','II_CLOUD_AI_HTTP_502','II_CLOUD_AI_HTTP_500','II_CLOUD_AI_HTTP_504','II_CLOUD_AI_HTTP_408'=>'Penyedia mengembalikan gangguan sementara. II tidak mengulang permintaan otomatis.',
       'II_CLOUD_AI_HTTP_404'=>'Endpoint atau model AI tidak tersedia untuk permintaan ini. Perlu pemeriksaan kompatibilitas dan akses.',
       'II_CLOUD_AI_TLS_CONFIGURATION'=>'Verifikasi koneksi aman gagal. II tidak menonaktifkan pemeriksaan sertifikat.',
       'II_CLOUD_AI_TRANSPORT_CONNECT','II_CLOUD_AI_TRANSPORT_CONNECT_TIMEOUT','II_CLOUD_AI_TRANSPORT_NETWORK','II_CLOUD_AI_TRANSPORT_TIMEOUT','II_CLOUD_AI_TRANSPORT_RESPONSE_TIMEOUT','II_CLOUD_AI_DISPATCH_FAILED','II_CLOUD_AI_STREAM_READ_FAILED'=>'Koneksi atau pembacaan respons AI gagal. Gunakan hasil lokal; periksa kode diagnosis.',

       'II_CLOUD_AI_RESPONSE_MAX_TOKENS'=>'Keluaran penyedia terpotong sebelum selesai. II tidak menerima hasil parsial.',
       'II_CLOUD_AI_RESPONSE_BLOCKED'=>'Penyedia memblokir keluaran. Analisis lokal tetap tersedia.',
       'II_CLOUD_AI_RESPONSE_SCHEMA','II_CLOUD_AI_RESPONSE_JSON','II_CLOUD_AI_RESPONSE_CANDIDATE','II_CLOUD_AI_RESPONSE_FINISH','II_CLOUD_AI_RESPONSE_ROLE','II_CLOUD_AI_RESPONSE_PARTS','II_CLOUD_AI_RESPONSE_EMPTY','II_CLOUD_AI_PROPOSAL_JSON','II_CLOUD_AI_PROPOSAL_SCHEMA','II_CLOUD_AI_UNKNOWN_SPAN'=>'Keluaran AI tidak memenuhi kontrak bukti. II menolak hasil dan mempertahankan analisis lokal.',

       'SYNTHETIC_CLOUD_QUALIFICATION_PASS'=>'Uji AI berhasil.',
       default=>'Hasil pemeriksaan AI tersedia di bawah.',
   } }}</p>
   <p><small>{{ $result['status'] }} · {{ $profile['name'] }}</small></p>
   <p><a href="{{ route('ii.cloud-ai.index',['provider'=>$provider]) }}">Kembali ke Pengaturan AI</a></p>
   <p>Permintaan jaringan: {{ $result['requests'] }}. Hasil tetap kandidat penelitian, bukan prediksi.</p>
   @if(isset($result['ai_metrics']))<p>F1 tanpa AI: {{ round($result['baseline_metrics']['f1'],3) }} · F1 AI: {{ round($result['ai_metrics']['f1'],3) }}</p>@endif
   @if(isset($result['baseline_excerpts']))<h3>Hasil tanpa AI</h3>@forelse($result['baseline_excerpts'] as $item)<p style="overflow-wrap:anywhere">{{ $item['text'] }}</p>@empty<p>Tidak ada kandidat.</p>@endforelse @endif
   @if(isset($result['ai_excerpts']))<h3>Kandidat pilihan AI</h3>@forelse($result['ai_excerpts'] as $item)<p style="overflow-wrap:anywhere">{{ $item['text'] }}</p>@empty<p>Tidak ada kandidat.</p>@endforelse @endif
   @if(isset($result['diagnostic_stage']))<p>Tahap diagnosis: {{ $result['diagnostic_stage'] }}</p>@endif
   @if(isset($result['reason']))<p>{{ $result['reason'] }} — gunakan hasil lokal tanpa AI. Pilih penyedia lain di atas untuk membuat pratinjau baru jika diperlukan.</p>@endif
  @endif
 </article>
</div>
@endsection
