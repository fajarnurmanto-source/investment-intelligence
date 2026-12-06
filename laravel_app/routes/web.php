<?php

use App\Http\Controllers\CompanyResearchController;
use App\Http\Controllers\FundamentalHubController;
use App\Http\Controllers\FundamentalScreenerController;
use App\Http\Controllers\MacroDashboardController;
use App\Http\Controllers\PortfolioSandboxController;
use App\Http\Controllers\ProductDashboardController;
use App\Http\Controllers\ResearchCaseController;
use App\Http\Controllers\ResearchLoginController;
use App\Http\Controllers\LocalByokController;
use App\Http\Controllers\MarketDataWorkspaceController;
use App\Http\Controllers\ResearchWorkspaceController;
use App\Http\Controllers\RiskBudgetController;
use App\Http\Controllers\RollingValidationController;
use App\Http\Controllers\SignalCenterController;
use App\Http\Controllers\StrategyLabController;
use App\Http\Controllers\StrategyValidationController;
use App\Http\Middleware\EnsureResearchRole;
use App\Http\Middleware\BlockRestrictedByokExports;
use Illuminate\Support\Facades\Route;

// Local BYOK research terminal; provider quotes are view-only and never grant trading authority.
Route::redirect('/', '/ii/dashboard');

Route::prefix('ii')->name('ii.')->group(function (): void {
    Route::middleware('guest')->group(function (): void {
        Route::get('/login', [ResearchLoginController::class, 'show'])->name('login');
        Route::post('/login', [ResearchLoginController::class, 'login'])
            ->middleware('throttle:5,1')->name('login.submit');
    });

    Route::post('/logout', [ResearchLoginController::class, 'logout'])
        ->middleware('auth')->name('logout');

    Route::middleware(['auth', EnsureResearchRole::class])->group(function (): void {

        Route::get('/dashboard', [ProductDashboardController::class, 'index'])->name('dashboard');
        Route::get('/investor', [\App\Http\Controllers\InvestorJourneyController::class,'index'])->name('investor');
        Route::post('/investor/save-case', [\App\Http\Controllers\InvestorJourneyController::class,'index'])->middleware('throttle:6,1')->name('investor.save-case');
        Route::get('/real-cases', [\App\Http\Controllers\InvestorResearchCasesController::class,'index'])->name('real-cases.index');
        Route::get('/real-cases/{id}', [\App\Http\Controllers\InvestorResearchCasesController::class,'show'])->name('real-cases.show');
        Route::get('/real-cases/{id}/download', [\App\Http\Controllers\InvestorResearchCasesController::class,'download'])->name('real-cases.download');
        Route::get('/product-readiness', [\App\Http\Controllers\ProductReadinessController::class,'index'])->name('product-readiness');
        // Local-user BYOK; no provider key or market payload leaves this device.
        Route::get('/data-sources', [LocalByokController::class, 'index'])->name('byok.index');
        Route::get('/ai-settings', [\App\Http\Controllers\CloudAiSettingsController::class,'index'])->name('cloud-ai.index');
        Route::post('/ai-settings/connect', [\App\Http\Controllers\CloudAiSettingsController::class,'connect'])->middleware('throttle:ii-ai-credentials')->name('cloud-ai.connect');
        Route::post('/ai-settings/disconnect', [\App\Http\Controllers\CloudAiSettingsController::class,'disconnect'])->middleware('throttle:ii-ai-credentials')->name('cloud-ai.disconnect');
        Route::post('/ai-settings/preview', [\App\Http\Controllers\CloudAiSettingsController::class,'preview'])->middleware('throttle:ii-ai-preview')->name('cloud-ai.preview');
        Route::post('/ai-settings/run', [\App\Http\Controllers\CloudAiSettingsController::class,'run'])->middleware('throttle:ii-ai-run')->name('cloud-ai.run');
        Route::post('/data-sources/connect', [LocalByokController::class, 'connect'])
            ->middleware('throttle:3,1')->name('byok.connect');
        Route::post('/data-sources/disconnect', [LocalByokController::class, 'disconnect'])
            ->middleware('throttle:3,1')->name('byok.disconnect');
        Route::post('/data-sources/quote', [LocalByokController::class, 'quote'])
            ->middleware('throttle:6,1')->name('byok.quote');

        Route::get('/market-intelligence', [\App\Http\Controllers\IdxMarketIntelligenceController::class, 'index'])->name('market-intelligence.index');
        Route::post('/market-intelligence', [\App\Http\Controllers\IdxMarketIntelligenceController::class, 'analyze'])
            ->middleware('throttle:6,1')->name('market-intelligence.analyze');

        Route::get('/global-market', [\App\Http\Controllers\GlobalMarketWorkspaceController::class, 'index'])->name('global-market.index');
        Route::post('/global-market/preview', [\App\Http\Controllers\GlobalMarketWorkspaceController::class, 'preview'])
            ->middleware('throttle:6,1')->name('global-market.preview');
        Route::post('/global-market/acquire', [\App\Http\Controllers\GlobalMarketWorkspaceController::class, 'acquire'])
            ->middleware('throttle:3,1')->name('global-market.acquire');
        Route::post('/global-market/screen', [\App\Http\Controllers\GlobalMarketWorkspaceController::class, 'screen'])
            ->middleware('throttle:2,1')->name('global-market.screen');
        Route::post('/global-market/research', [\App\Http\Controllers\GlobalMarketWorkspaceController::class,'research'])
            ->middleware('throttle:6,1')->name('global-market.research');
        Route::post('/global-market/history', [\App\Http\Controllers\GlobalMarketWorkspaceController::class, 'history'])
            ->middleware('throttle:6,1')->name('global-market.history');

        Route::get('/market-data', [MarketDataWorkspaceController::class, 'index'])->name('market-data.index');
        Route::post('/market-data/policy', [MarketDataWorkspaceController::class, 'policy'])
            ->middleware('throttle:5,1')->name('market-data.policy');
        Route::post('/market-data/credential', [MarketDataWorkspaceController::class, 'credential'])
            ->middleware('throttle:3,1')->name('market-data.credential');
        Route::post('/market-data/action', [MarketDataWorkspaceController::class, 'action'])
            ->middleware('throttle:6,1')->name('market-data.action');
        Route::get('/signals', [SignalCenterController::class, 'index'])->name('signals.index');
        Route::post('/signals/import', [SignalCenterController::class, 'import'])
            ->middleware('throttle:8,1')->name('signals.import');
        Route::get('/signals/example', [SignalCenterController::class, 'example'])->name('signals.example');
        Route::get('/fundamentals', [FundamentalHubController::class, 'index'])->name('fundamentals.index');
        Route::get('/fundamentals/coverage/export.csv', [FundamentalHubController::class, 'exportCoverage'])->middleware(BlockRestrictedByokExports::class)->name('fundamentals.coverage.export');
        Route::post('/fundamentals/sec-companyfacts/normalize', [FundamentalHubController::class, 'normalizeSecCompanyFacts'])
            ->middleware('throttle:3,1')->name('fundamentals.sec-companyfacts.normalize');
        Route::post('/fundamentals/sec-archive/import', [FundamentalHubController::class, 'importSecArchive'])->middleware('throttle:2,1')->name('fundamentals.sec-archive.import');
        Route::post('/fundamentals/sec-archive', [FundamentalHubController::class, 'acquireSecArchive'])->middleware('throttle:2,1')->name('fundamentals.sec-archive.acquire');
        Route::post('/fundamentals/sec-companyfacts/live', [FundamentalHubController::class, 'fetchSecCompanyFacts'])
            ->middleware('throttle:2,1')->name('fundamentals.sec-companyfacts.live');
        Route::post('/fundamentals/import', [FundamentalHubController::class, 'import'])
            ->middleware('throttle:6,1')->name('fundamentals.import');
        Route::post('/fundamentals/batches', [FundamentalHubController::class, 'importBatch'])
            ->middleware('throttle:2,1')->name('fundamentals.batches.import');
        Route::post('/fundamentals/batches/{batchId}/retry', [FundamentalHubController::class, 'retryBatch'])
            ->middleware('throttle:3,1')->name('fundamentals.batches.retry');
        Route::post('/fundamentals/market-prices', [FundamentalHubController::class, 'storeMarketPrice'])
            ->middleware('throttle:8,1')->name('fundamentals.market-prices.store');
        Route::post('/fundamentals/market-prices/preview', [FundamentalHubController::class, 'previewMarketPriceBatch'])
            ->middleware('throttle:6,1')->name('fundamentals.market-prices.preview');
        Route::post('/fundamentals/market-prices/batch', [FundamentalHubController::class, 'importMarketPriceBatch'])
            ->middleware('throttle:2,1')->name('fundamentals.market-prices.batch');
        Route::get('/fundamentals/market-prices/batch-example', [FundamentalHubController::class, 'marketPriceBatchExample'])->name('fundamentals.market-prices.batch-example');
        Route::post('/fundamentals/corporate-actions', [FundamentalHubController::class, 'storeCorporateAction'])
            ->middleware('throttle:5,1')->name('fundamentals.corporate-actions.store');
        Route::post('/fundamentals/share-basis/reviews', [FundamentalHubController::class, 'reviewShareBasis'])
            ->middleware('throttle:5,1')->name('fundamentals.share-basis.review');
        Route::get('/fundamentals/example', [FundamentalHubController::class, 'example'])->name('fundamentals.example');
        Route::get('/fundamentals/batch-example', [FundamentalHubController::class, 'batchExample'])->name('fundamentals.batch-example');
        Route::get('/fundamentals/{ticker}/export.csv', [FundamentalHubController::class, 'export'])->middleware(BlockRestrictedByokExports::class)->name('fundamentals.export');
        Route::get('/screener', [FundamentalScreenerController::class, 'index'])->name('screener.index');
        Route::get('/screener/export.csv', [FundamentalScreenerController::class, 'export'])->middleware(BlockRestrictedByokExports::class)->name('screener.export');
        Route::get('/strategy', [StrategyLabController::class, 'index'])->name('strategy.index');
        Route::get('/strategy/validate', [StrategyValidationController::class, 'index'])->name('strategy.validate');
        Route::get('/strategy/rolling', [RollingValidationController::class, 'index'])->name('strategy.rolling');
        Route::post('/strategy/rolling/load-demo', [RollingValidationController::class, 'loadDemo'])
            ->middleware('throttle:3,1')->name('strategy.rolling.load-demo');
        Route::get('/risk-budget', [RiskBudgetController::class, 'index'])->name('risk-budget.index');
        Route::get('/portfolio', [PortfolioSandboxController::class, 'index'])->name('portfolio.index');
        Route::get('/macro', [MacroDashboardController::class, 'index'])->name('macro.index');
        Route::get('/macro/report/rights', [MacroDashboardController::class, 'rights'])->name('macro.report.rights');
        Route::get('/macro/report.csv', [MacroDashboardController::class, 'report'])->name('macro.report');

        Route::get('/company', [CompanyResearchController::class, 'index'])->name('company');
        Route::post('/scenario', [CompanyResearchController::class, 'scenario'])->name('scenario');

        Route::get('/workspace', [ResearchWorkspaceController::class, 'index'])->name('workspace');
        Route::post('/workspace/note', [ResearchWorkspaceController::class, 'note'])->name('workspace.note');
        Route::get('/workspace/report', [ResearchWorkspaceController::class, 'report'])->name('workspace.report');

        Route::get('/cases', [ResearchCaseController::class, 'index'])->name('cases.index');
        Route::post('/cases', [ResearchCaseController::class, 'store'])->name('cases.store');
        Route::get('/cases/{id}', [ResearchCaseController::class, 'show'])->name('cases.show');
        Route::post('/cases/{id}/note', [ResearchCaseController::class, 'note'])->name('cases.note');
        Route::get('/cases/{id}/report', [ResearchCaseController::class, 'report'])->name('cases.report');
    });
});

// Laravel's auth middleware expects a route named "login".
Route::get('/login', fn () => redirect()->route('ii.login'))->name('login');
