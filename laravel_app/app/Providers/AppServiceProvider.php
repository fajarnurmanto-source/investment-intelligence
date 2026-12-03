<?php

namespace App\Providers;

use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        $this->app->bind(\App\Services\HistoricalMarketSnapshotSource::class, \App\Services\IdxHistoricalSnapshotSource::class);
        $this->app->scoped(\App\Services\CloudEvidenceDispatchPermit::class);
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Separate AI workflow actions. Numeric throttle middleware without a
        // prefix shares the authenticated user signature across every route.
        foreach (['ii-ai-credentials'=>3,'ii-ai-preview'=>6,'ii-ai-run'=>2] as $name=>$maximum) {
            \Illuminate\Support\Facades\RateLimiter::for($name, function (\Illuminate\Http\Request $request) use ($maximum) {
                return \Illuminate\Cache\RateLimiting\Limit::perMinute($maximum)
                    ->by((string)($request->user()?->getAuthIdentifier() ?? $request->ip()))
                    ->response(function ($request, array $headers) {
                        $seconds=max(1,(int)($headers['Retry-After']??60));
                        return redirect()->route('ii.cloud-ai.index',[],303,$headers)
                            ->withErrors(['ai'=>"Batas tindakan lokal II tercapai. Coba lagi setelah {$seconds} detik. Tidak ada permintaan AI baru yang dikirim oleh tindakan yang ditolak."])
                            ->header('Cache-Control','private, no-store, max-age=0');
                    });
            });
        }
        \Illuminate\Support\Facades\Http::globalOptions(['allow_redirects' => false]);
        \Illuminate\Support\Facades\Http::globalRequestMiddleware(function (\Psr\Http\Message\RequestInterface $request) {
            app(\App\Services\ZeroCostAcquisitionPolicy::class)->assertAllowed($request);
            return $request;
        });
    }
}
