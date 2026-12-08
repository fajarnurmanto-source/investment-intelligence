<?php

namespace App\Services;

use App\Contracts\OfficialDataConnector;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\Http;

/**
 * On-demand, single-CIK SEC companyfacts API fetch.
 *
 * Fixed, canonical SEC HTTPS host only; no caller URL, redirect, scraper,
 * pagination, database writes, automated crawl or unapproved market prices.
 */
class SecOfficialCompanyFactsService implements OfficialDataConnector
{
    public const MAX_BYTES = 20 * 1024 * 1024;

    public function __construct(private readonly SecCompanyFactsNormalizationService $normalizer) {}

    public function sourceKey(): string
    {
        return 'SEC_COMPANYFACTS';
    }

    public function downloadAndNormalize(string $inputCik, string $contactEmail, bool $includeRaw = false): array
    {
        $cikInput = trim($inputCik);
        if (! preg_match('/^\d{1,10}$/D', $cikInput) || (int) $cikInput < 1) {
            throw new \InvalidArgumentException('CIK harus terdiri dari 1–10 digit dan tidak boleh nol.');
        }
        $contact = trim($contactEmail);
        if (! filter_var($contact, FILTER_VALIDATE_EMAIL) || strlen($contact) > 180
            || preg_match('/[\r\n]/', $contact)) {
            throw new \InvalidArgumentException('Email kontak SEC tidak valid.');
        }

        $cik = str_pad($cikInput, 10, '0', STR_PAD_LEFT);
        $url = 'https://data.sec.gov/api/xbrl/companyfacts/CIK'.$cik.'.json';
        // Pin trust explicitly for the Windows FrankenPHP web SAPI; do not
        // depend on cURL's different CLI/web CA autodiscovery behavior.
        app(ZeroCostAcquisitionPolicy::class)->assertAllowed(new \GuzzleHttp\Psr7\Request('GET',$url));
        $tlsOptions = array_replace(self::tlsOptions(), ['stream'=>true,'read_timeout'=>15]);
        // Native CLI trust is retained: Schannel uses the Windows certificate store.
        // Record only transport timing and numeric error metadata, never headers or contact.
        $transport = [];
        $tlsOptions['on_stats'] = static function (\GuzzleHttp\TransferStats $stats) use (&$transport): void {
            $h = $stats->getHandlerStats();
            foreach (['namelookup_time','connect_time','appconnect_time','starttransfer_time','total_time','http_code','size_download'] as $key) {
                if (isset($h[$key]) && is_numeric($h[$key])) $transport[$key] = $h[$key];
            }
        };
        try {
            $response = Http::withHeaders([
                // SEC's published fair-access pattern identifies the
                // requesting research organization and a reachable contact.
                'User-Agent' => 'Investment Intelligence Research '.$contact,
                'Accept' => 'application/json',
            ])->connectTimeout(10)->timeout(60)
                ->withOptions($tlsOptions)
                ->get($url);
        } catch (ConnectionException $exception) {
            // Do not log user contact or raw exception text. Expose a useful,
            // non-sensitive root-cause category rather than vague outages.
            if (str_contains($exception->getMessage(), 'cURL error 60')) {
                throw new \InvalidArgumentException('SEC_TLS_CA_INVALID: Sertifikat CA runtime gagal diverifikasi. Jalankan pemeriksaan lingkungan II; jangan matikan verifikasi SSL.');
            }
            if (str_contains($exception->getMessage(), 'cURL error 6')) {
                throw new \InvalidArgumentException('SEC_DNS_FAILURE: Nama host resmi SEC tidak dapat diresolusikan; data tidak disimpan.');
            }
            if (str_contains($exception->getMessage(), 'cURL error 28')) {
                $stage = ($transport['starttransfer_time'] ?? 0) > 0 ? 'BODY' : (($transport['appconnect_time'] ?? 0) > 0 ? 'HTTP' : (($transport['connect_time'] ?? 0) > 0 ? 'TLS' : 'CONNECT'));
                throw new \InvalidArgumentException('SEC_TIMEOUT_'.$stage.': SEC tidak menyelesaikan respons dalam batas waktu; data tidak disimpan.');
            }
            foreach ([7=>'CONNECT_FAILURE',35=>'TLS_HANDSHAKE_FAILURE',52=>'EMPTY_RESPONSE',56=>'RECEIVE_FAILURE'] as $errno=>$reason) {
                if (preg_match('/cURL error '.$errno.'\b/', $exception->getMessage())) throw new \InvalidArgumentException('SEC_'.$reason.': Transport SEC gagal; data tidak disimpan.');
            }
            throw new \InvalidArgumentException('SEC_TRANSPORT_FAILURE: Koneksi SEC gagal pada runtime; data tidak disimpan.');
        }

        // Close all early-rejected streams; the shared reader also closes
        // its stream on success, oversize or interrupted transfer.
        try {
        if ($response->status() === 404) {
            throw new \InvalidArgumentException('CIK tidak ditemukan pada API Companyfacts SEC.');
        }
        if ($response->status() === 401) {
            throw new \InvalidArgumentException('SEC_HTTP_401: SEC menolak akses; periksa identitas dan fair-access policy.');
        }
        if ($response->status() === 403) {
            throw new \InvalidArgumentException('SEC_HTTP_403: SEC menolak identitas atau pola akses; periksa kontak dan fair-access policy.');
        }
        if ($response->status() === 429) {
            throw new \InvalidArgumentException('SEC_HTTP_429: Batas akses SEC tercapai; tunggu sebelum mencoba kembali.');
        }
        if ($response->serverError()) {
            throw new \InvalidArgumentException('SEC_SOURCE_UNAVAILABLE: Layanan resmi SEC sedang gagal; data tidak disimpan.');
        }
        if ($response->status() !== 200) {
            throw new \InvalidArgumentException('API SEC mengembalikan status '.$response->status().'; tidak ada data yang disimpan.');
        }

        $length = $response->header('Content-Length');
        if ($length !== null && ctype_digit((string) $length) && (float) $length > self::MAX_BYTES) {
            throw new \InvalidArgumentException('Respons SEC lebih besar dari 20 MB; gunakan alur pengambilan data lain yang sah.');
        }

        $mime = strtolower((string) ($response->header('Content-Type') ?? ''));
        if ($mime !== '' && ! str_contains($mime, 'application/json') && ! str_contains($mime, '+json')) {
            throw new \InvalidArgumentException('SEC_INVALID_RESPONSE: Content-Type respons resmi bukan JSON.');
        }

        try {
            $body=app(GlobalProviderTransport::class)->readPublicResponse($response,self::MAX_BYTES);
        }catch(\Throwable $e){
            $reason=match($e->getMessage()){
                'II_PUBLIC_TRANSPORT_SIZE'=>'SEC_RESPONSE_SIZE',
                'II_PUBLIC_TRANSPORT_EMPTY'=>'SEC_RESPONSE_EMPTY',
                'II_PUBLIC_TRANSPORT_TIMEOUT'=>'SEC_TIMEOUT_BODY',
                default=>'SEC_BODY_READ_FAILURE',
            };
            throw new \InvalidArgumentException($reason.': Respons SEC tidak lolos pembacaan terbatas; data tidak disimpan.');
        }
        }finally{
            $response->toPsrResponse()->getBody()->close();
        }

        try {
            $normalized = $this->normalizer->convertRaw($body);
        } catch (\InvalidArgumentException) {
            throw new \InvalidArgumentException('SEC_INVALID_RESPONSE: Payload companyfacts tidak lolos validasi struktur dan fakta.');
        }
        if ($normalized['cik'] !== $cik) {
            throw new \InvalidArgumentException('CIK pada respons SEC tidak cocok dengan CIK yang diminta.');
        }

        return $normalized + ($includeRaw ? ['raw'=>$body] : []) + [
            'fetch_origin' => 'SEC_OFFICIAL_API',
            'fetch_url' => $url,
            'fetched_at' => now()->toIso8601String(),
        ];
    }

    /**
     * The existing Laravel HTTP client already uses Guzzle. A runtime CA
     * bundle is the only missing web-SAPI dependency, not a new HTTP engine.
     * Explicit VERIFY path still verifies hostnames and certificate chains.
     */
    public static function tlsOptions(?string $runtimeRoot = null, ?string $sapi = null, bool $useRuntimeForCli = false): array
    {
        $sapi ??= PHP_SAPI;
        $runtimeRoot ??= (string) (getenv('II_RUNTIME_ROOT') ?: '');
        $options = ['allow_redirects' => false, 'verify' => true];

        if ($sapi !== 'frankenphp' && (!$useRuntimeForCli || trim($runtimeRoot) === '')) {
            return $options;
        }
        if (trim($runtimeRoot) === '') {
            throw new \InvalidArgumentException('SEC_TLS_CA_MISSING: II_RUNTIME_ROOT tidak tersedia.');
        }
        $inspection = RuntimeCaBundleService::inspect($runtimeRoot);
        if (! $inspection['ready']) {
            throw new \InvalidArgumentException('SEC_TLS_CA_MISSING: CA bundle Mozilla runtime belum valid ('.$inspection['reason'].').');
        }
        $options['verify'] = $inspection['path'];

        return $options;
    }
}
