<?php

use App\Http\Controllers\Api\AccountPerformanceController;
use App\Http\Controllers\Api\ApiFailureReportController;
use App\Http\Controllers\Api\BrowserErrorReportController;
use App\Http\Controllers\Api\AdminAuditExplorerController;
use App\Http\Controllers\Api\AdminStockController;
use App\Http\Controllers\Api\AiPlatformAdminController;
use App\Http\Controllers\Api\AiRuntimeInternalController;
use App\Http\Controllers\Api\AiAssistantStreamController;
use App\Http\Controllers\Api\AlertController;
use App\Http\Controllers\Api\AlertPolicyController;
use App\Http\Controllers\Api\AnalysisEvidenceController;
use App\Http\Controllers\Api\AnalysisPreferenceController;
use App\Http\Controllers\Api\AnalyticsController;
use App\Http\Controllers\Api\AccessRequestAdminController;
use App\Http\Controllers\Api\AccessRequestPublicController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\GoogleIdentityController;
use App\Http\Controllers\Api\BuildInfoController;
use App\Http\Controllers\Api\BulkTransactionImportController;
use App\Http\Controllers\Api\CalendarEventController;
use App\Http\Controllers\Api\ChatgptSupervisorController;
use App\Http\Controllers\Api\CashController;
use App\Http\Controllers\Api\ContextualNoteController;
use App\Http\Controllers\Api\CorporateActionController;
use App\Http\Controllers\Api\DashboardController;
use App\Http\Controllers\Api\DashboardLayoutController;
use App\Http\Controllers\Api\ExportController;
use App\Http\Controllers\Api\DataQualityController;
use App\Http\Controllers\Api\ExplorerAnalyticsController;
use App\Http\Controllers\Api\FrontendLogController;
use App\Http\Controllers\Api\GuidedTourController;
use App\Http\Controllers\Api\DeveloperOptionsController;
use App\Http\Controllers\Api\HelpFeedbackController;
use App\Http\Controllers\Api\HistoricalHoldingsController;
use App\Http\Controllers\Api\KiteHoldingsOnboardingController;
use App\Http\Controllers\Api\KiteSettlementReadinessController;
use App\Http\Controllers\Api\HoldingController;
use App\Http\Controllers\Api\IndexController;
use App\Http\Controllers\Api\InviteAcceptController;
use App\Http\Controllers\Api\KnowledgeBoardImageController;
use App\Http\Controllers\Api\KnowledgeBoardNoteController;
use App\Http\Controllers\Api\KnowledgeBoardSearchController;
use App\Http\Controllers\Api\KnowledgeBoardTagController;
use App\Http\Controllers\Api\MarketDepthController;
use App\Http\Controllers\Api\NotificationCenterController;
use App\Http\Controllers\Api\NotificationSettingsController;
use App\Http\Controllers\Api\OperationalAlertController;
use App\Http\Controllers\Api\PaperSimulationController;
use App\Http\Controllers\Api\PasswordResetAcceptController;
use App\Http\Controllers\Api\PasswordResetLinkController;
use App\Http\Controllers\Api\PatternScanController;
use App\Http\Controllers\Api\PersonalApiTokenController;
use App\Http\Controllers\Api\PortfolioAttributionController;
use App\Http\Controllers\Api\PortfolioController;
use App\Http\Controllers\Api\PortfolioExportController;
use App\Http\Controllers\Api\PortfolioHistoryController;
use App\Http\Controllers\Api\PortfolioPerformanceController;
use App\Http\Controllers\Api\PortfolioReconciliationController;
use App\Http\Controllers\Api\PortfolioReplayController;
use App\Http\Controllers\Api\ProfileController;
use App\Http\Controllers\Api\ScreenerBacktestController;
use App\Http\Controllers\Api\ScreenerController;
use App\Http\Controllers\Api\ScreenerRunController;
use App\Http\Controllers\Api\SettingsController;
use App\Http\Controllers\Api\StockController;
use App\Http\Controllers\Api\StockClassificationAdminController;
use App\Http\Controllers\Api\StockPriceController;
use App\Http\Controllers\Api\StrategyPerformanceController;
use App\Http\Controllers\Api\SyncController;
use App\Http\Controllers\Api\SyncLogController;
use App\Http\Controllers\Api\TaxEvidenceController;
use App\Http\Controllers\Api\TaxExportController;
use App\Http\Controllers\Api\TaxRuleVersionController;
use App\Http\Controllers\Api\TransactionController;
use App\Http\Controllers\Api\UniversePriceSyncController;
use App\Http\Controllers\Api\UserInviteController;
use App\Http\Controllers\Api\UserManagementController;
use App\Http\Controllers\Api\V1\AnalyticsArchitectureController;
use App\Http\Controllers\Api\V1\ArtifactActionController;
use App\Http\Controllers\Api\V1\ComboChartPreferenceController;
use App\Http\Controllers\Api\V1\ArtifactLibraryController;
use App\Http\Controllers\Api\V1\ArtifactRegistryController;
use App\Http\Controllers\Api\V1\BacktestController;
use App\Http\Controllers\Api\V1\CapitalAccountingController;
use App\Http\Controllers\Api\V1\CapitalLendingController;
use App\Http\Controllers\Api\V1\CapitalRecallController;
use App\Http\Controllers\Api\V1\CapitalResolutionController;
use App\Http\Controllers\Api\V1\FundamentalDataController;
use App\Http\Controllers\Api\V1\IndicatorRegistryController;
use App\Http\Controllers\Api\V1\MarketAnalysisController;
use App\Http\Controllers\Api\V1\MlScoringController;
use App\Http\Controllers\Api\V1\PendingSaleProceedsController;
use App\Http\Controllers\Api\V1\RecallBridgeLoanController;
use App\Http\Controllers\Api\V1\RecallPeriodController;
use App\Http\Controllers\Api\V1\ScreenerRegistryController;
use App\Http\Controllers\Api\V1\StrategyController;
use App\Http\Controllers\Api\V1\StrategyProvenanceController;
use App\Http\Controllers\Api\V1\StrategyRegistryController;
use App\Http\Controllers\Api\V1\TradingOs\AdminExecutionEntitlementController as TradingOsAdminEntitlementController;
use App\Http\Controllers\Api\V1\TradingOs\BrokerController as TradingOsBrokerController;
use App\Http\Controllers\Api\V1\TradingOs\DataController as TradingOsDataController;
use App\Http\Controllers\Api\V1\TradingOs\DiscoveryController as TradingOsDiscoveryController;
use App\Http\Controllers\Api\V1\TradingOs\EvaluationController as TradingOsEvaluationController;
use App\Http\Controllers\Api\V1\TradingOs\ExecutionController as TradingOsExecutionController;
use App\Http\Controllers\Api\V1\TradingOs\ExecutionSafetyController as TradingOsExecutionSafetyController;
use App\Http\Controllers\Api\V1\TradingOs\NotificationController as TradingOsNotificationController;
use App\Http\Controllers\Api\V1\TradingOs\PipelineController as TradingOsPipelineController;
use App\Http\Controllers\Api\V1\TradingOs\ProtectionController as TradingOsProtectionController;
use App\Http\Controllers\Api\V1\TradingOs\RecommendationController as TradingOsRecommendationController;
use App\Http\Controllers\Api\V1\TradingOs\ReviewController as TradingOsReviewController;
use App\Http\Controllers\Api\V1\TradingOs\TotpController as TradingOsTotpController;
use App\Http\Controllers\Api\WatchlistController;
use App\Http\Controllers\Api\WatchlistsController;
use App\Http\Controllers\Api\WikiExportController;
use App\Http\Controllers\Api\WikiPageController;
use App\Http\Controllers\Api\WikiShareController;
use App\Http\Middleware\EnsureAuthSessionRole;
use Illuminate\Support\Facades\Route;

Route::prefix('auth')->group(function () {
    Route::post('/transition', [AuthController::class, 'beginTransition'])->middleware('throttle:auth-transition');
    Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:login');
    Route::get('/google/config', [GoogleIdentityController::class, 'config']);
    Route::post('/google/challenge', [GoogleIdentityController::class, 'challenge'])->middleware('throttle:login');
    Route::post('/google/login', [GoogleIdentityController::class, 'login'])->middleware('throttle:login');
    Route::get('/access-requests/config', [AccessRequestPublicController::class, 'config']);
    Route::post('/access-requests', [AccessRequestPublicController::class, 'store'])
        ->middleware('throttle:access-request');
    Route::post('/access-requests/verify/{token}', [AccessRequestPublicController::class, 'verify'])
        ->where('token', '[A-Za-z0-9]{64}')
        ->middleware('throttle:access-request-verify');
});

Route::get('/invites/{token}', [InviteAcceptController::class, 'show'])
    ->middleware('throttle:login');
Route::post('/invites/accept', [InviteAcceptController::class, 'accept'])
    ->middleware('throttle:login');

Route::get('/reset-password/{token}', [PasswordResetAcceptController::class, 'show'])
    ->middleware('throttle:login');
Route::post('/reset-password/accept', [PasswordResetAcceptController::class, 'accept'])
    ->middleware('throttle:login');

// Preserve the legacy guest probe while allowing versioned browser sessions to
// opt into an explicit unauthenticated status through their selector header.
Route::get('/auth/me', [AuthController::class, 'me']);
Route::get('/build-info', [BuildInfoController::class, 'show']);
Route::get('/internal/chatgpt/runs/{id}/guard', [ChatgptSupervisorController::class, 'guard'])->whereNumber('id')->middleware('throttle:120,1')->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class);
Route::post('/help-feedback', [HelpFeedbackController::class, 'store'])
    ->middleware(['auth:sanctum', EnsureAuthSessionRole::class])->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class);
Route::post('/telemetry/otlp/v1/traces', [\App\Http\Controllers\Api\LidoTelemetryController::class, 'relayTraces'])
    ->middleware('throttle:telemetry-relay');



// Private runtime projection/audit boundary.  This is deliberately not exposed
// through Sanctum or a browser route; the Python runtime has no database access.
Route::prefix('internal/v1/ai-runtime')->middleware('ai.runtime.internal')->group(function () {
    Route::get('/configuration', [AiRuntimeInternalController::class, 'configuration']);
    Route::post('/reservations', [AiRuntimeInternalController::class, 'reserve']);
    Route::post('/settlements', [AiRuntimeInternalController::class, 'settle']);
    Route::post('/inference-events', [AiRuntimeInternalController::class, 'event']);
});
// AI-002 private gateway and authenticated run controls deliberately avoid lazy profile initialization.
Route::post('/internal/v1/ai-tools/call', [\App\Http\Controllers\Api\AiAgentController::class, 'gateway'])->middleware('ai.runtime.internal')->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class);
Route::prefix('ai/insights')->middleware(['auth:sanctum', EnsureAuthSessionRole::class, 'token.scope:portfolio:read', 'throttle:20,1'])->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class)->group(function () {
    Route::post('/stocks/{stock}', [\App\Http\Controllers\Api\EmbeddedAiController::class, 'stock']);
    Route::post('/strategy', [\App\Http\Controllers\Api\EmbeddedAiController::class, 'strategy']);
    Route::post('/strategy/draft', [\App\Http\Controllers\Api\EmbeddedAiController::class, 'draft'])->middleware('token.scope:portfolio:write');
});

Route::prefix('ai/assistant/runs')->middleware(['auth:sanctum', EnsureAuthSessionRole::class, 'token.scope:portfolio:read'])->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class)->group(function () {
    $controller = \App\Http\Controllers\Api\AiAgentController::class;
    Route::get('/', [$controller, 'index']);
    Route::post('/', [$controller, 'store']);
    Route::get('/{run}', [$controller, 'show']);
    Route::post('/{run}/approve', [$controller, 'approve'])->middleware('token.scope:portfolio:write');
    Route::post('/{run}/reject', [$controller, 'reject']);
});
Route::get('/wiki/shared/{token}', [WikiShareController::class, 'show'])->where('token', '[A-Za-z0-9]{64}');
Route::get('/wiki/shared/{token}/images/{image}', [WikiShareController::class, 'image'])
    ->where('token', '[A-Za-z0-9]{64}')->whereUuid('image');

// Kite returns from another domain, so the callback cannot depend on the SPA
// session cookie. A short-lived encrypted state binds it to the initiating user.
Route::get('/v1/broker/kite/callback', [TradingOsBrokerController::class, 'kiteCallback']);

Route::middleware(['auth:sanctum', EnsureAuthSessionRole::class])->prefix('notification-center')->group(function () {
    Route::get('/', [NotificationCenterController::class, 'index']);
    Route::post('/mark-all-read', [NotificationCenterController::class, 'markAllRead']);
    Route::post('/{notification}/deliveries/{delivery}/retry', [NotificationCenterController::class, 'retryDelivery'])
        ->whereNumber('notification')->whereNumber('delivery');
    Route::get('/{notification}', [NotificationCenterController::class, 'show'])->whereNumber('notification');
    Route::post('/{notification}/read', [NotificationCenterController::class, 'markRead'])->whereNumber('notification');
    Route::post('/{notification}/unread', [NotificationCenterController::class, 'markUnread'])->whereNumber('notification');
});

Route::middleware(['auth:sanctum', EnsureAuthSessionRole::class])->prefix('notification-settings')->group(function () {
    Route::get('/', [NotificationSettingsController::class, 'index']);
    Route::put('/optional-emails', [NotificationSettingsController::class, 'updateOptionalEmailPreferences']);
    Route::get('/email-destinations', [NotificationSettingsController::class, 'emailDestinations']);
    Route::post('/email-destinations', [NotificationSettingsController::class, 'addEmailDestination']);
    Route::delete('/email-destinations/{destination}', [NotificationSettingsController::class, 'removeEmailDestination'])->whereNumber('destination');
    Route::put('/{channel}', [NotificationSettingsController::class, 'update'])
        ->where('channel', 'telegram|email|webhook');
    Route::post('/{channel}/test', [NotificationSettingsController::class, 'test'])
        ->where('channel', 'telegram|email|webhook');
});

Route::get('/notification-settings/email-destinations/{destination}/verify', [NotificationSettingsController::class, 'verifyEmailDestination'])
    ->middleware('signed')
    ->name('notification.email.verify');

// Temporary own-user testing actions; no portfolio or elevated capabilities.
Route::prefix('developer-options')->middleware(['auth:sanctum', EnsureAuthSessionRole::class])
    ->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class)->group(function () {
        Route::post('/guided-tour/reset', [DeveloperOptionsController::class, 'resetGuidedTour']);
    });

Route::post('/ops/browser-errors', [BrowserErrorReportController::class, 'store'])
    ->middleware(['auth:sanctum', EnsureAuthSessionRole::class, 'throttle:browser-error-report'])
    ->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class);

// Account identity changes do not select or create an Investor portfolio; the
// selected Admin/Investor session context remains the only user boundary.
Route::middleware(['auth:sanctum', EnsureAuthSessionRole::class])
    ->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class)->group(function () {
    Route::get('/auth/google/identity', [GoogleIdentityController::class, 'status']);
    Route::post('/auth/google/link/verify', [GoogleIdentityController::class, 'verifyLinkPassword'])->middleware('throttle:login');
    Route::delete('/auth/google/link/authorization', [GoogleIdentityController::class, 'cancelLink'])->middleware('throttle:login');
    Route::post('/auth/google/link', [GoogleIdentityController::class, 'link'])->middleware('throttle:login');
    Route::delete('/auth/google/link', [GoogleIdentityController::class, 'unlink'])->middleware('throttle:login');
    // Account profile data belongs to the authenticated user, independent of
    // an Investor portfolio. Admin profile screens use this same API surface.
    Route::get('/profile', [ProfileController::class, 'show']);
    Route::put('/profile', [ProfileController::class, 'update']);
    Route::put('/profile/password', [ProfileController::class, 'updatePassword']);
    Route::get('/profile/photo', [ProfileController::class, 'photo']);
    Route::post('/profile/photo', [ProfileController::class, 'uploadPhoto']);
    Route::delete('/profile/photo', [ProfileController::class, 'deletePhoto']);
});

Route::middleware(['auth:sanctum', EnsureAuthSessionRole::class, 'active.portfolio'])->group(function () {
    Route::post('/ai/assistant/feedback', [AiAssistantStreamController::class, 'feedback'])->middleware('throttle:20,1');
    Route::post('/ai/assistant/stream', [AiAssistantStreamController::class, 'stream'])->middleware('throttle:20,1');
    Route::post('/logs/frontend', [FrontendLogController::class, 'store']);
    Route::post('/ops/api-failures', [ApiFailureReportController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/telemetry/route-view', [\App\Http\Controllers\Api\LidoTelemetryController::class, 'routeView']);

    Route::get('/portfolios', [PortfolioController::class, 'index'])->middleware('token.scope:portfolio:read');
    Route::get('/personal-api-tokens', [PersonalApiTokenController::class, 'index']);
    Route::post('/personal-api-tokens', [PersonalApiTokenController::class, 'store']);
    Route::delete('/personal-api-tokens/{token}', [PersonalApiTokenController::class, 'destroy'])->whereNumber('token');
    Route::get('/contextual-notes', [ContextualNoteController::class, 'index'])->middleware('token.scope:notes:read');
    Route::post('/contextual-notes', [ContextualNoteController::class, 'store'])->middleware('token.scope:notes:write');
    Route::put('/contextual-notes/{contextualNote}', [ContextualNoteController::class, 'update'])->middleware('token.scope:notes:write');
    Route::delete('/contextual-notes/{contextualNote}', [ContextualNoteController::class, 'destroy'])->middleware('token.scope:notes:write');
    Route::post('/portfolios', [PortfolioController::class, 'store'])->middleware('token.scope:portfolio:write');
    Route::get('/portfolios/{portfolio}', [PortfolioController::class, 'show'])->middleware('token.scope:portfolio:read');
    Route::put('/portfolios/{portfolio}', [PortfolioController::class, 'update'])->middleware('token.scope:portfolio:write');
    Route::delete('/portfolios/{portfolio}', [PortfolioController::class, 'destroy'])->middleware('token.scope:portfolio:write');
    Route::post('/portfolios/{portfolio}/set-default', [PortfolioController::class, 'setDefault'])->middleware('token.scope:portfolio:write');
    Route::post('/portfolios/{portfolio}/clone-as-paper', [PortfolioController::class, 'cloneAsPaper'])->middleware('token.scope:portfolio:write');
    Route::get('/portfolios/{portfolio}/simulation', [PaperSimulationController::class, 'show']);
    Route::post('/portfolios/{portfolio}/simulation/pause', [PaperSimulationController::class, 'pause']);
    Route::post('/portfolios/{portfolio}/simulation/resume', [PaperSimulationController::class, 'resume']);
    Route::get('/reconciliation', [PortfolioReconciliationController::class, 'index']);
    Route::get('/kite/holdings-onboarding', [KiteHoldingsOnboardingController::class, 'show']);
    Route::get('/kite/settlement-readiness', [KiteSettlementReadinessController::class, 'show'])
        ->middleware('token.scope:portfolio:read')
        ->withoutMiddleware(\App\Http\Middleware\ResolveActivePortfolio::class);
    Route::post('/kite/holdings-onboarding', [KiteHoldingsOnboardingController::class, 'start']);
    Route::post('/kite/holdings-onboarding/tradebook', [KiteHoldingsOnboardingController::class, 'importTradebook']);
    Route::put('/kite/holdings-onboarding/stocks/{item}', [KiteHoldingsOnboardingController::class, 'update'])->whereNumber('item');
    Route::post('/kite/holdings-onboarding/stocks/{item}/verify', [KiteHoldingsOnboardingController::class, 'verify'])->whereNumber('item');
    Route::post('/kite/holdings-onboarding/commit', [KiteHoldingsOnboardingController::class, 'commit']);
    Route::post('/reconciliation', [PortfolioReconciliationController::class, 'store']);
    Route::post('/reconciliation/trades/sync', [PortfolioReconciliationController::class, 'syncTrades']);
    Route::get('/reconciliation/trades/review', [PortfolioReconciliationController::class, 'reviewItems'])->middleware('token.scope:portfolio:read');
    Route::get('/reconciliation/trades/review/{item}', [PortfolioReconciliationController::class, 'reviewItem'])->whereNumber('item')->middleware('token.scope:portfolio:read');
    Route::post('/reconciliation/trades/review/{item}/resolve', [PortfolioReconciliationController::class, 'resolveReviewItem'])->whereNumber('item')->middleware('token.scope:portfolio:write');
    Route::get('/reconciliation/{run}', [PortfolioReconciliationController::class, 'show'])->whereNumber('run');
    Route::get('/replays', [PortfolioReplayController::class, 'index']);
    Route::post('/replays/readiness', [PortfolioReplayController::class, 'readiness']);
    Route::post('/replays', [PortfolioReplayController::class, 'store']);
    Route::post('/replays/compare', [PortfolioReplayController::class, 'compare']);
    Route::get('/replays/{replay}', [PortfolioReplayController::class, 'show'])->whereNumber('replay');
    Route::post('/replays/{replay}/cancel', [PortfolioReplayController::class, 'cancel'])->whereNumber('replay');
    Route::delete('/replays/{replay}', [PortfolioReplayController::class, 'destroy'])->whereNumber('replay');

    Route::post('/auth/logout', [AuthController::class, 'logout']);
    Route::get('/auth/sessions', [AuthController::class, 'sessions']);
    Route::post('/auth/sessions/logout-others', [AuthController::class, 'logoutOtherSessions']);
    Route::delete('/auth/sessions/{sessionId}', [AuthController::class, 'logoutSession']);

    Route::get('/guided-tour', [GuidedTourController::class, 'show']);
    Route::put('/guided-tour', [GuidedTourController::class, 'update']);

    Route::get('/stocks/search', [StockController::class, 'search'])
        ->middleware('throttle:stock-search');
    Route::post('/stocks/validate', [StockController::class, 'validateSymbol'])
        ->middleware('throttle:stock-validate');
    Route::get('/stocks', [StockController::class, 'index']);
    Route::get('/stocks/{stock}', [StockController::class, 'show']);
    Route::post('/transactions/bulk', [BulkTransactionImportController::class, 'store']);
    Route::apiResource('transactions', TransactionController::class);

    Route::get('/cash', [CashController::class, 'summary']);
    Route::get('/cash/kite-funds', [CashController::class, 'kiteFunds']);
    Route::post('/cash/kite-funds/{reconciliation}/confirm', [CashController::class, 'confirmKiteFundsAdjustment'])->whereNumber('reconciliation');
    Route::post('/cash/kite-funds/{reconciliation}/dismiss', [CashController::class, 'suppressKiteFundsAdjustment'])->whereNumber('reconciliation');
    Route::get('/cash/reservations', [CashController::class, 'reservations']);
    Route::get('/cash/ledger', [CashController::class, 'ledger']);
    Route::get('/cash/statement', [CashController::class, 'statement']);
    Route::get('/cash/as-of', [CashController::class, 'asOf']);
    Route::post('/cash/deposit', [CashController::class, 'deposit']);
    Route::post('/cash/withdraw', [CashController::class, 'withdraw']);
    Route::post('/cash/adjust', [CashController::class, 'adjust']);
    Route::post('/cash/ledger/{entry}/reverse', [CashController::class, 'reverse'])->whereNumber('entry');
    Route::put('/cash/ledger/{entry}', [CashController::class, 'updateEntry'])->whereNumber('entry');
    Route::delete('/cash/ledger/{entry}', [CashController::class, 'deleteEntry'])->whereNumber('entry');

    Route::get('/corporate-actions', [CorporateActionController::class, 'index']);
    Route::post('/corporate-actions/preview', [CorporateActionController::class, 'preview']);
    Route::post('/corporate-actions', [CorporateActionController::class, 'store']);

    Route::get('/holdings', [HoldingController::class, 'index']);
    Route::post('/holdings/{holding}/adopt', [HoldingController::class, 'adopt']);
    Route::get('/watchlists', [WatchlistsController::class, 'index']);
    Route::post('/watchlists', [WatchlistsController::class, 'store']);
    Route::put('/watchlists/{watchlist}', [WatchlistsController::class, 'update']);
    Route::delete('/watchlists/{watchlist}', [WatchlistsController::class, 'destroy']);
    Route::get('/watchlists/{watchlist}/items', [WatchlistController::class, 'index']);
    Route::post('/watchlists/{watchlist}/items', [WatchlistController::class, 'store']);
    Route::get('/watchlist/membership', [WatchlistController::class, 'membership']);
    Route::put('/watchlist-items/{watchlistItem}', [WatchlistController::class, 'update']);
    Route::delete('/watchlist-items/{watchlistItem}', [WatchlistController::class, 'destroy']);
    Route::get('/stocks/{stock}/prices', [StockPriceController::class, 'index']);
    Route::get('/stocks/{stock}/market-prices', [StockPriceController::class, 'market']);
    Route::get('/dashboard', [DashboardController::class, 'index']);
    Route::apiResource('dashboard-layouts', DashboardLayoutController::class)->except(['show', 'create', 'edit']);
    Route::post('/dashboard-layouts/{dashboardLayout}/duplicate', [DashboardLayoutController::class, 'duplicate'])->whereNumber('dashboardLayout');
    Route::get('/exports/catalog', [ExportController::class, 'catalog']);
    Route::post('/exports', [ExportController::class, 'store']);
    Route::get('/exports/{token}', [ExportController::class, 'status'])->whereUuid('token');
    Route::post('/exports/{token}/cancel', [ExportController::class, 'cancel'])->whereUuid('token');
    Route::get('/exports/{token}/download', [ExportController::class, 'download'])->whereUuid('token')->name('api.exports.download');
    Route::get('/exports/basket', [ExportController::class, 'basket']);
    Route::put('/exports/basket', [ExportController::class, 'updateBasket']);
    Route::post('/exports/basket/export', [ExportController::class, 'exportBasket']);
    Route::get('/market-depth', [MarketDepthController::class, 'show']);
    Route::get('/patterns/scan', [PatternScanController::class, 'index']);
    Route::get('/stocks/{stock}/pattern-scan', [PatternScanController::class, 'stock']);

    Route::prefix('calendar')->group(function () {
        Route::get('/events', [CalendarEventController::class, 'index']);
        Route::get('/occurrences', [CalendarEventController::class, 'occurrences']);
        Route::get('/upcoming', [CalendarEventController::class, 'upcoming']);
        Route::post('/events', [CalendarEventController::class, 'store']);
        Route::put('/events/{calendarEvent}', [CalendarEventController::class, 'update']);
        Route::delete('/events/{calendarEvent}', [CalendarEventController::class, 'destroy']);
    });

    Route::prefix('knowledge-board')->group(function () {
        Route::get('/search', [KnowledgeBoardSearchController::class, 'index']);
        Route::get('/wiki/pages', [WikiPageController::class, 'index']);
        Route::get('/wiki/export', [WikiExportController::class, 'wiki']);
        Route::post('/wiki/pages', [WikiPageController::class, 'store']);
        Route::get('/wiki/pages/{page}', [WikiPageController::class, 'show'])->whereUuid('page');
        Route::get('/wiki/pages/{page}/export', [WikiExportController::class, 'page'])->whereUuid('page');
        Route::get('/wiki/pages/{page}/export-branch', [WikiExportController::class, 'branch'])->whereUuid('page');
        Route::put('/wiki/pages/{page}', [WikiPageController::class, 'update'])->whereUuid('page');
        Route::post('/wiki/pages/{page}/preview', [WikiPageController::class, 'preview'])->whereUuid('page');
        Route::put('/wiki/pages/{page}/move', [WikiPageController::class, 'move'])->whereUuid('page');
        Route::get('/wiki/pages/{page}/revisions/{revision}', [WikiPageController::class, 'revision'])->whereUuid('page')->whereNumber('revision');
        Route::post('/wiki/pages/{page}/revisions/{revision}/restore', [WikiPageController::class, 'restore'])->whereUuid('page')->whereNumber('revision');
        Route::post('/wiki/pages/{page}/share', [WikiShareController::class, 'store'])->whereUuid('page');
        Route::post('/wiki/pages/{page}/images/{image}', [WikiPageController::class, 'attachImage'])->whereUuid('page')->whereUuid('image');
        Route::post('/wiki/pages/{page}/share/regenerate', [WikiShareController::class, 'regenerate'])->whereUuid('page');
        Route::delete('/wiki/pages/{page}/share', [WikiShareController::class, 'destroy'])->whereUuid('page');
        Route::delete('/wiki/pages/{page}', [WikiPageController::class, 'destroy'])->whereUuid('page');

        Route::post('/images', [KnowledgeBoardImageController::class, 'store']);
        Route::get('/images/{knowledgeImage}', [KnowledgeBoardImageController::class, 'show']);
        Route::get('/images/{knowledgeImage}/full', [KnowledgeBoardImageController::class, 'full']);

        Route::get('/palettes', [KnowledgeBoardNoteController::class, 'palettes']);
        Route::get('/notes', [KnowledgeBoardNoteController::class, 'index']);
        Route::post('/notes/bulk', [KnowledgeBoardNoteController::class, 'bulk']);
        Route::post('/notes', [KnowledgeBoardNoteController::class, 'store']);
        Route::get('/notes/{knowledgeNote}', [KnowledgeBoardNoteController::class, 'show']);
        Route::put('/notes/{knowledgeNote}', [KnowledgeBoardNoteController::class, 'update']);
        Route::delete('/notes/{knowledgeNote}', [KnowledgeBoardNoteController::class, 'destroy']);
        Route::post('/notes/{knowledgeNote}/duplicate', [KnowledgeBoardNoteController::class, 'duplicate']);

        Route::get('/tags', [KnowledgeBoardTagController::class, 'index']);
        Route::post('/tags/merge', [KnowledgeBoardTagController::class, 'merge']);
        Route::post('/tags', [KnowledgeBoardTagController::class, 'store']);
        Route::put('/tags/{knowledgeTag}', [KnowledgeBoardTagController::class, 'update']);
        Route::delete('/tags/{knowledgeTag}', [KnowledgeBoardTagController::class, 'destroy']);
    });

    Route::post('/portfolio/rebuild-history', [PortfolioHistoryController::class, 'rebuild']);
    Route::get('/portfolio/snapshots', [PortfolioHistoryController::class, 'snapshots']);
    Route::get('/portfolio/historical-holdings', [HistoricalHoldingsController::class, 'show']);
    Route::get('/portfolio/compare', [HistoricalHoldingsController::class, 'compare']);
    Route::get('/portfolio/exports/{dataset}', [PortfolioExportController::class, 'show']);
    Route::get('/analytics/portfolio', [AnalyticsController::class, 'portfolio']);
    Route::get('/analytics/stocks/{stock}', [AnalyticsController::class, 'stock']);
    Route::get('/analysis/benchmarks', [AnalysisPreferenceController::class, 'benchmarks']);
    Route::get('/analysis/preferences', [AnalysisPreferenceController::class, 'show']);
    Route::put('/analysis/preferences', [AnalysisPreferenceController::class, 'update']);
    Route::get('/analysis/performance', [PortfolioPerformanceController::class, 'show']);
    Route::get('/analysis/account-performance', [AccountPerformanceController::class, 'show']);
    Route::get('/analysis/attribution', [PortfolioAttributionController::class, 'show']);
    Route::get('/analysis/strategies/{strategy}/performance', [StrategyPerformanceController::class, 'show'])->whereNumber('strategy');
    Route::post('/analysis/evidence', [AnalysisEvidenceController::class, 'store']);
    Route::get('/analysis/evidence/{evidence}', [AnalysisEvidenceController::class, 'show']);
    Route::get('/tax/dividends', [TaxEvidenceController::class, 'dividends']);
    Route::post('/tax/dividends', [TaxEvidenceController::class, 'storeDividend']);
    Route::post('/tax/dividends/import', [TaxEvidenceController::class, 'importDividends']);
    Route::get('/tax/losses', [TaxEvidenceController::class, 'taxLosses']);
    Route::post('/tax/losses', [TaxEvidenceController::class, 'storeTaxLoss']);
    Route::get('/tax/opening-lots', [TaxEvidenceController::class, 'openingLots']);
    Route::post('/tax/opening-lots', [TaxEvidenceController::class, 'storeOpeningLot']);
    Route::get('/tax/report', [TaxEvidenceController::class, 'report']);
    Route::get('/tax/exports/{dataset}', [TaxExportController::class, 'show']);
    Route::post('/analytics/explore', [ExplorerAnalyticsController::class, 'analyze'])
        ->middleware('throttle:analytics-explore');

    Route::get('/indexes', [IndexController::class, 'index']);
    Route::get('/indexes/page', [IndexController::class, 'page']);
    Route::get('/indexes/comparison', [IndexController::class, 'comparison']);
    Route::get('/indexes/{symbol}/constituents', [IndexController::class, 'constituents']);

    Route::get('/alerts', [AlertController::class, 'index']);
    Route::post('/alerts/expire-all', [AlertController::class, 'expireAll']);
    Route::post('/alerts/{alert}/acknowledge', [AlertController::class, 'acknowledge']);

    Route::get('/alert-policies/meta', [AlertPolicyController::class, 'meta']);
    Route::post('/alert-policies/evaluate', [AlertPolicyController::class, 'evaluate']);
    Route::apiResource('alert-policies', AlertPolicyController::class);

    Route::get('/screeners/meta', [ScreenerController::class, 'meta']);
    Route::get('/screeners/shared', [ScreenerController::class, 'shared']);
    Route::post('/screeners/shared/{sourceId}/import', [ScreenerController::class, 'importShared']);
    Route::get('/screeners', [ScreenerController::class, 'index']);
    Route::post('/screeners', [ScreenerController::class, 'store']);
    Route::get('/screeners/{screener}', [ScreenerController::class, 'show']);
    Route::put('/screeners/{screener}', [ScreenerController::class, 'update']);
    Route::delete('/screeners/{screener}', [ScreenerController::class, 'destroy']);
    Route::post('/screeners/{screener}/run', [ScreenerController::class, 'run']);
    Route::post('/screeners/{screener}/backtest', [ScreenerBacktestController::class, 'start']);
    Route::get('/screeners/{screener}/backtest/matrix', [ScreenerBacktestController::class, 'screenerMatrix']);
    Route::get('/screeners/{screener}/runs/compare', [ScreenerController::class, 'compareRuns']);
    Route::get('/screeners/{screener}/runs', [ScreenerController::class, 'runs']);
    Route::delete('/screeners/{screener}/runs', [ScreenerController::class, 'clearRuns']);
    Route::get('/screener-runs/{screenerRun}', [ScreenerRunController::class, 'show']);
    Route::post('/screener-runs/{screenerRun}/continue', [ScreenerRunController::class, 'continue']);
    Route::post('/screener-backtests/{screenerBacktest}/continue', [ScreenerBacktestController::class, 'continue']);
    Route::get('/screener-backtests/{screenerBacktest}/matrix', [ScreenerBacktestController::class, 'matrix']);
    Route::delete('/screener-backtests/session/{token}', [ScreenerBacktestController::class, 'discardSession']);

    Route::get('/settings', [SettingsController::class, 'index']);
    Route::put('/settings', [SettingsController::class, 'update']);
    Route::post('/settings/test-telegram', [SettingsController::class, 'testTelegram']);

    Route::middleware('admin')->group(function () {
        Route::prefix('/admin/chatgpt-supervisor')->middleware('throttle:120,1')->group(function () {
            Route::get('/', [ChatgptSupervisorController::class, 'index']);
            Route::post('/schedules', [ChatgptSupervisorController::class, 'store']);
            Route::put('/schedules/{id}', [ChatgptSupervisorController::class, 'update'])->whereNumber('id');
            Route::delete('/schedules/{id}', [ChatgptSupervisorController::class, 'destroy'])->whereNumber('id');
            Route::post('/schedules/{id}/{action}', [ChatgptSupervisorController::class, 'action'])->whereNumber('id')->whereIn('action', ['start', 'stop', 'run']);
            Route::post('/schedules/{id}/reconcile', [ChatgptSupervisorController::class, 'reconcile'])->whereNumber('id');
            Route::post('/stop-all', [ChatgptSupervisorController::class, 'stopAll']);
            Route::post('/control/open', [ChatgptSupervisorController::class, 'openControl']);
            Route::post('/control/close', [ChatgptSupervisorController::class, 'closeControl']);
            Route::post('/control/frame', [ChatgptSupervisorController::class, 'frame']);
            Route::post('/control/input', [ChatgptSupervisorController::class, 'input']);
            Route::post('/control/reset', [ChatgptSupervisorController::class, 'reset']);
        });
        Route::get('/admin/identity-conflict-quarantines', [\App\Http\Controllers\Api\IdentityConflictQuarantineController::class, 'index']);
        Route::post('/admin/identity-conflict-quarantines/{quarantine}/legacy-evidence', [\App\Http\Controllers\Api\IdentityConflictQuarantineController::class, 'attachLegacyEvidence'])->whereNumber('quarantine')->middleware('throttle:10,1');
        Route::post('/admin/identity-conflict-quarantines/{quarantine}/resolve', [\App\Http\Controllers\Api\IdentityConflictQuarantineController::class, 'resolve'])->whereNumber('quarantine');
        Route::get('/admin/log-error-triages', [\App\Http\Controllers\Api\LogErrorTriageAdminController::class, 'index']);
        Route::get('/admin/log-error-triages/{triage}', [\App\Http\Controllers\Api\LogErrorTriageAdminController::class, 'show'])->whereNumber('triage');
        Route::put('/admin/ai-platform/concurrency', [AiPlatformAdminController::class, 'concurrency']);
        Route::get('/admin/ai-platform', [AiPlatformAdminController::class, 'index']);
        Route::put('/admin/ai-platform/capabilities/{capability}', [AiPlatformAdminController::class, 'upsertCapability']);
        Route::put('/admin/ai-platform/provider-paths/{path}', [AiPlatformAdminController::class, 'upsertProviderPath']);
        Route::put('/admin/ai-platform/prompts/{prompt}', [AiPlatformAdminController::class, 'publishPrompt']);
        Route::get('/admin/tax-rule-versions', [TaxRuleVersionController::class, 'index']);
        Route::post('/admin/tax-rule-versions', [TaxRuleVersionController::class, 'store']);
        Route::get('/admin/stocks', [AdminStockController::class, 'index']);
        Route::get('/admin/stock-classifications', [StockClassificationAdminController::class, 'index']);
        Route::get('/admin/stock-classifications/options', [StockClassificationAdminController::class, 'options']);
        Route::post('/admin/stocks/{stock}/classification/refresh', [StockClassificationAdminController::class, 'refresh']);
        Route::put('/admin/stocks/{stock}/classification/override', [StockClassificationAdminController::class, 'saveOverride']);
        Route::delete('/admin/stocks/{stock}/classification/override', [StockClassificationAdminController::class, 'removeOverride']);
        Route::get('/admin/audit', [AdminAuditExplorerController::class, 'index']);
        Route::get('/admin/audit/export', [AdminAuditExplorerController::class, 'export']);
        Route::post('/stocks/{stock}/activate', [AdminStockController::class, 'activate']);
        Route::post('/stocks/{stock}/deactivate', [AdminStockController::class, 'deactivate']);

        Route::post('/stocks', [StockController::class, 'store']);
        Route::put('/stocks/{stock}', [StockController::class, 'update']);

        Route::post('/sync/daily', [SyncController::class, 'daily']);
        Route::post('/sync/backfill/{stock}', [SyncController::class, 'backfill']);

        Route::get('/operational-alerts', [OperationalAlertController::class, 'index']);
        Route::post('/operational-alerts/acknowledge', [OperationalAlertController::class, 'acknowledge']);
        Route::post('/operational-alerts/acknowledge-all', [OperationalAlertController::class, 'acknowledgeAll']);
        Route::post('/operational-alerts/clear', [OperationalAlertController::class, 'clear']);
        Route::post('/operational-alerts/clear-dismissed', [OperationalAlertController::class, 'clearDismissed']);
        Route::post('/operational-alerts/run-check', [OperationalAlertController::class, 'runCheck']);

        Route::get('/universe-price-sync/status', [UniversePriceSyncController::class, 'status']);
        Route::post('/universe-price-sync/outcomes/{stock}/reprobe', [UniversePriceSyncController::class, 'reprobeStock'])
            ->whereNumber('stock')->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/operational-alerts/acknowledge', [UniversePriceSyncController::class, 'acknowledgeOperationalAlert']);
        Route::post('/universe-price-sync/run', [UniversePriceSyncController::class, 'run'])
            ->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/stock-master', [UniversePriceSyncController::class, 'syncStockMaster'])
            ->middleware('throttle:universe-price-sync');

        Route::get('/universe-price-sync/gaps/status', [UniversePriceSyncController::class, 'gapStatus']);
        Route::post('/universe-price-sync/gaps/scan', [UniversePriceSyncController::class, 'scanGaps'])
            ->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/gaps/fill', [UniversePriceSyncController::class, 'fillGaps'])
            ->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/gaps/clear', [UniversePriceSyncController::class, 'clearGapReports'])
            ->middleware('throttle:universe-price-sync');
        Route::get('/universe-price-sync/gaps/failures', [UniversePriceSyncController::class, 'gapFillFailures']);
        Route::get('/universe-price-sync/gaps/ignored', [UniversePriceSyncController::class, 'listIgnoredGaps']);
        Route::post('/universe-price-sync/gaps/ignore', [UniversePriceSyncController::class, 'ignoreGap'])
            ->middleware('throttle:universe-price-sync');
        Route::delete('/universe-price-sync/gaps/ignored/{id}', [UniversePriceSyncController::class, 'removeIgnoredGap']);

        Route::get('/universe-price-sync/indexes/status', [UniversePriceSyncController::class, 'indexStatus']);
        Route::post('/universe-price-sync/indexes/run', [UniversePriceSyncController::class, 'runIndexes'])
            ->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/indexes/fill-gaps', [UniversePriceSyncController::class, 'fillIndexGaps'])
            ->middleware('throttle:universe-price-sync');
        Route::post('/universe-price-sync/indexes/reset-cursor', [UniversePriceSyncController::class, 'resetIndexCursor'])
            ->middleware('throttle:universe-price-sync');

        Route::get('/sync-logs', [SyncLogController::class, 'index']);
        Route::get('/sync-logs/runs', [SyncLogController::class, 'runs']);
        Route::get('/sync-logs/export', [SyncLogController::class, 'export']);

        Route::get('/users', [UserManagementController::class, 'index']);
        Route::put('/users/{user}/admin', [UserManagementController::class, 'updateAdmin']);
        Route::get('/users/{user}/sessions', [UserManagementController::class, 'sessions']);
        Route::delete('/users/{user}/sessions', [UserManagementController::class, 'revokeAllSessions']);
        Route::delete('/users/{user}/sessions/{sessionId}', [UserManagementController::class, 'revokeSession']);

        Route::get('/invites', [UserInviteController::class, 'index']);
        Route::post('/invites', [UserInviteController::class, 'store']);
        Route::post('/invites/{invite}/regenerate', [UserInviteController::class, 'regenerate']);
        Route::get('/invites/{invite}/copy', [UserInviteController::class, 'copy']);
        Route::post('/invites/{invite}/retry-email', [UserInviteController::class, 'retryEmail']);
        Route::delete('/invites/{invite}', [UserInviteController::class, 'destroy']);

        Route::get('/access-requests', [AccessRequestAdminController::class, 'index']);
        Route::get('/access-requests/{accessRequest}', [AccessRequestAdminController::class, 'show']);
        Route::post('/access-requests/{accessRequest}/create-invite', [AccessRequestAdminController::class, 'createInvite']);
        Route::post('/access-requests/{accessRequest}/resend-verification', [AccessRequestAdminController::class, 'resendVerification']);
        Route::get('/access-requests/{accessRequest}/invitation-copy', [AccessRequestAdminController::class, 'copyInvite']);
        Route::post('/access-requests/{accessRequest}/ignore', [AccessRequestAdminController::class, 'ignore']);
        Route::post('/access-requests/{accessRequest}/reject', [AccessRequestAdminController::class, 'reject']);
        Route::get('/access-request-bans', [AccessRequestAdminController::class, 'bans']);
        Route::post('/access-request-bans/{ban}/clear', [AccessRequestAdminController::class, 'clearBan']);

        Route::prefix('/forward-data')->group(function () {
            Route::get('/health', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'health']);
            Route::get('/work', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'work']);
            Route::post('/dispatch', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'dispatch']);
            Route::post('/retry', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'retry']);
            Route::post('/pause', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'pause']);
            Route::post('/resume', [\App\Http\Controllers\Api\ForwardDataAdminController::class, 'resume']);
        });

        Route::get('/password-reset-links', [PasswordResetLinkController::class, 'index']);
        Route::post('/password-reset-links', [PasswordResetLinkController::class, 'store']);
        Route::post('/password-reset-links/{passwordResetLink}/regenerate', [PasswordResetLinkController::class, 'regenerate']);
        Route::delete('/password-reset-links/{passwordResetLink}', [PasswordResetLinkController::class, 'destroy']);

        Route::get('/data-quality/dashboard', [DataQualityController::class, 'dashboard']);
        Route::get('/data-quality/issues/unresolved', [DataQualityController::class, 'unresolved']);
        Route::get('/data-quality/issues/history', [DataQualityController::class, 'history']);
        Route::post('/data-quality/manual-corporate-actions/preview', [DataQualityController::class, 'previewManualCorporateAction']);
        Route::post('/data-quality/manual-corporate-actions', [DataQualityController::class, 'createManualCorporateAction']);
        Route::get('/data-quality/issues/{issue}', [DataQualityController::class, 'show']);
        Route::post('/data-quality/issues/{issue}/stage-bnagrochem-f042-evidence', [DataQualityController::class, 'stageBnagrochemF042Evidence']);
        Route::post('/data-quality/discover-bnagrochem-historical-action', [DataQualityController::class, 'discoverBnagrochemHistoricalAction']);
        Route::post('/data-quality/issues/{issue}/accept', [DataQualityController::class, 'accept']);
        Route::post('/data-quality/issues/{issue}/reject', [DataQualityController::class, 'reject']);
        Route::post('/data-quality/issues/{issue}/rollback-completed-repair', [DataQualityController::class, 'rollbackCompletedRepair']);
    });
});

/*
| Trading Operating System REST API.
| Additive /api/v1 surface; legacy /api/* routes above are unchanged.
| Auth: Sanctum session (existing SPA) rather than JWT.
*/
Route::prefix('v1')->middleware(['auth:sanctum', EnsureAuthSessionRole::class, 'active.portfolio'])->group(function () {
    Route::get('/stock-details/combo-chart-preference', [ComboChartPreferenceController::class, 'show']);
    Route::put('/stock-details/combo-chart-preference', [ComboChartPreferenceController::class, 'update']);
    Route::get('/securities', [TradingOsDataController::class, 'securities']);
    Route::get('/securities/{id}', [TradingOsDataController::class, 'securityShow'])->whereNumber('id');
    Route::get('/price-bars', [TradingOsDataController::class, 'priceBars']);
    Route::get('/dataset/status', [TradingOsDataController::class, 'datasetStatus']);
    Route::post('/imports', [TradingOsDataController::class, 'importsStore']);
    Route::get('/imports/{id}', [TradingOsDataController::class, 'importsShow']);

    Route::post('/discovery/runs', [TradingOsDiscoveryController::class, 'discoveryRunsStore']);
    Route::get('/candidates', [TradingOsDiscoveryController::class, 'candidates']);

    Route::post('/evaluation/runs', [TradingOsEvaluationController::class, 'evaluationRunsStore']);
    Route::get('/evaluation/runs', [TradingOsEvaluationController::class, 'evaluationRunsIndex']);
    Route::get('/evaluations', [TradingOsEvaluationController::class, 'evaluations']);

    Route::post('/recommendations/generate', [TradingOsRecommendationController::class, 'recommendationsGenerate']);
    Route::get('/recommendations', [TradingOsRecommendationController::class, 'recommendationsIndex']);
    Route::get('/recommendations/pending-execution', [TradingOsRecommendationController::class, 'recommendationsPendingExecution']);
    Route::get('/recommendations/{id}', [TradingOsRecommendationController::class, 'recommendationsShow'])->whereNumber('id');
    Route::post('/recommendations/{id}/review', [TradingOsRecommendationController::class, 'recommendationsReview'])->whereNumber('id');
    Route::post('/recommendations/{id}/reopen', [TradingOsRecommendationController::class, 'recommendationsReopen'])->whereNumber('id');
    Route::post('/recommendations/{id}/cancel-execution', [TradingOsRecommendationController::class, 'recommendationsCancelExecution'])->whereNumber('id');
    Route::post('/recommendations/{id}/expire', [TradingOsRecommendationController::class, 'recommendationsExpire'])->whereNumber('id');
    Route::get('/recommendations/{id}/reviews', [TradingOsRecommendationController::class, 'recommendationsReviewHistory'])->whereNumber('id');

    Route::get('/notifications', [TradingOsNotificationController::class, 'notificationsIndex']);
    Route::post('/notifications/{id}/retry', [TradingOsNotificationController::class, 'notificationsRetry'])->whereNumber('id');

    Route::post('/orders', [TradingOsExecutionController::class, 'ordersStore']);
    Route::get('/orders', [TradingOsExecutionController::class, 'ordersIndex']);
    Route::post('/orders/{id}/execute', [TradingOsExecutionController::class, 'ordersExecute'])->whereNumber('id');
    Route::post('/orders/{id}/cancel', [TradingOsExecutionController::class, 'ordersCancel'])->whereNumber('id');
    Route::get('/transactions', [TradingOsExecutionController::class, 'transactionsIndex']);
    Route::get('/positions', [TradingOsExecutionController::class, 'positionsIndex']);
    Route::get('/execution/mode', [TradingOsExecutionController::class, 'executionModeShow'])->middleware('token.scope:execution:read');
    Route::put('/execution/mode', [TradingOsExecutionController::class, 'executionModeUpdate'])->middleware('token.scope:execution:submit');
    Route::get('/execution/state', [TradingOsExecutionSafetyController::class, 'show'])->middleware('token.scope:execution:read');
    Route::post('/execution/halt', [TradingOsExecutionSafetyController::class, 'halt'])->middleware('token.scope:execution:submit');
    Route::post('/execution/recover', [TradingOsExecutionSafetyController::class, 'recover'])->middleware('token.scope:execution:submit');
    Route::put('/execution/quote-policy', [TradingOsExecutionSafetyController::class, 'quotePolicy'])->middleware('token.scope:execution:submit');
    Route::post('/execution/submit-selected', [TradingOsExecutionController::class, 'submitSelected'])->middleware('token.scope:execution:submit');
    Route::post('/orders/{id}/reconcile', [TradingOsExecutionController::class, 'ordersReconcile'])->whereNumber('id');

    Route::get('/protections', [TradingOsProtectionController::class, 'index']);
    Route::post('/protections', [TradingOsProtectionController::class, 'store']);
    Route::get('/protections/{id}', [TradingOsProtectionController::class, 'show'])->whereNumber('id');
    Route::post('/protections/{id}/cancel', [TradingOsProtectionController::class, 'cancel'])->whereNumber('id');
    Route::post('/protections/{id}/reconcile', [TradingOsProtectionController::class, 'reconcile'])->whereNumber('id');

    Route::get('/totp', [TradingOsTotpController::class, 'status']);
    Route::post('/totp/begin', [TradingOsTotpController::class, 'begin']);
    Route::post('/totp/confirm', [TradingOsTotpController::class, 'confirm']);
    Route::post('/totp/verify', [TradingOsTotpController::class, 'verify']);
    Route::post('/totp/recover', [TradingOsTotpController::class, 'recover']);
    Route::post('/totp/disable', [TradingOsTotpController::class, 'disable']);

    Route::get('/broker/status', [TradingOsBrokerController::class, 'status'])->middleware('token.scope:execution:read');
    Route::post('/broker/session-evidence/refresh', [TradingOsBrokerController::class, 'refreshEvidence'])->middleware('token.scope:execution:read');
    Route::get('/broker/kite/login-url', [TradingOsBrokerController::class, 'kiteLoginUrl']);
    Route::post('/broker/kite/session', [TradingOsBrokerController::class, 'kiteSession']);
    Route::post('/broker/kite/disconnect', [TradingOsBrokerController::class, 'disconnect']);
    Route::post('/broker/kite/emergency-disconnect', [TradingOsExecutionSafetyController::class, 'kiteDisconnect'])->middleware('token.scope:execution:submit');
    Route::post('/broker/kite/emergency-cancel-open-orders-disconnect', [TradingOsExecutionSafetyController::class, 'cancelOpenOrdersAndDisconnect'])->middleware('token.scope:execution:submit');

    Route::middleware('admin')->group(function () {
        Route::prefix('/admin/fundamentals/bootstrap-operations')->group(function () {
            $controller = \App\Http\Controllers\Api\V1\BootstrapOperationsController::class;
            $coverage = \App\Http\Controllers\Api\V1\BootstrapCoverageOperationsController::class;
            Route::get('/coverage', [$coverage, 'summary']);
            Route::get('/gaps', [$coverage, 'gaps']);
            Route::get('/warnings', [$coverage, 'warnings']);
            Route::post('/reconcile', [$coverage, 'reconcile']);
            Route::post('/gaps/acknowledge', [$coverage, 'acknowledgeGaps']);
            Route::post('/warnings/acknowledge', [$coverage, 'acknowledgeWarnings']);
            Route::post('/runs/from-gaps', [$controller, 'fromGaps']);
            Route::get('/health', [$controller, 'health']);
            Route::get('/runs', [$controller, 'index']);
            Route::post('/runs', [$controller, 'launch']);
            Route::get('/runs/{run}', [$controller, 'show'])->whereNumber('run');
            Route::post('/runs/{run}/retry-failed', [$controller, 'retry'])->whereNumber('run');
            Route::post('/runs/{run}/cancel', [$controller, 'cancel'])->whereNumber('run');
            $schedules = \App\Http\Controllers\Api\V1\BootstrapScheduleOperationsController::class;
            Route::get('/presets', [$schedules, 'presets']);
            Route::post('/presets', [$schedules, 'createPreset']);
            Route::put('/presets/{preset}', [$schedules, 'updatePreset'])->whereNumber('preset');
            Route::post('/presets/{preset}/clone', [$schedules, 'clonePreset'])->whereNumber('preset');
            Route::delete('/presets/{preset}', [$schedules, 'deletePreset'])->whereNumber('preset');
            Route::get('/schedules', [$schedules, 'schedules']);
            Route::post('/schedules', [$schedules, 'createSchedule']);
            Route::put('/schedules/{schedule}', [$schedules, 'updateSchedule'])->whereNumber('schedule');
            Route::put('/schedules/{schedule}/enabled', [$schedules, 'enable'])->whereNumber('schedule');
            Route::post('/schedules/{schedule}/clone', [$schedules, 'cloneSchedule'])->whereNumber('schedule');
            Route::get('/schedules/{schedule}/occurrences', [$schedules, 'occurrences'])->whereNumber('schedule');
            Route::post('/schedules/{schedule}/run-now', [$schedules, 'runNow'])->whereNumber('schedule');
            Route::get('/runs/{run}/export.csv', \App\Http\Controllers\Api\V1\BootstrapOperationsExportController::class)->whereNumber('run');

        });
        Route::put('/admin/users/{user}/automated-execution-entitlement', [TradingOsAdminEntitlementController::class, 'update']);
        Route::get('/admin/fundamentals', [FundamentalDataController::class, 'adminStatus']);
        Route::put('/admin/fundamentals/settings', [FundamentalDataController::class, 'updateSettings']);
        Route::post('/admin/fundamentals/manual-import', [FundamentalDataController::class, 'importManualWorkbook'])->middleware('throttle:5,60');
        Route::post('/admin/fundamentals/runs', [FundamentalDataController::class, 'startRun']);
        Route::post('/admin/fundamentals/runs/{run}/process', [FundamentalDataController::class, 'processRun'])->whereNumber('run');
        Route::delete('/admin/fundamentals/yahoo-no-data-skips/{stock}', [FundamentalDataController::class, 'clearYahooNoDataSkip'])->whereNumber('stock');
        Route::post('/admin/fundamentals/yahoo-no-data-skips/{stock}/fetch', [FundamentalDataController::class, 'fetchSkippedYahooStock'])->whereNumber('stock')->middleware('throttle:5,60');
        Route::get('/admin/fundamentals/bootstrap', [FundamentalDataController::class, 'bootstrapStatus']);
        Route::post('/admin/fundamentals/ai-insights/test', [FundamentalDataController::class, 'testAiInsights']);
        Route::get('/admin/fundamentals/metric-catalog', [FundamentalDataController::class, 'metricCatalog']);
        Route::prefix('/admin/ml/acceptance')->middleware(['throttle:60,1', \App\Http\Middleware\MlAcceptanceRequestLimit::class])->group(function () {
            $controller = \App\Http\Controllers\Api\V1\MlAcceptanceController::class;
            Route::get('/', [$controller, 'report']);
            Route::get('/wizard', [$controller, 'wizard']);
            Route::get('/sources', [$controller, 'sources']);
            Route::post('/sources', [$controller, 'createSource']);
            Route::get('/sources/{source}', [$controller, 'source'])->whereUuid('source');
            Route::put('/sources/{source}/chunks', [$controller, 'chunk'])->whereUuid('source');
            Route::post('/sources/{source}/{action}', [$controller, 'sourceAction'])->whereUuid('source')->whereIn('action', ['finalize', 'resume', 'cancel']);
            Route::post('/backfills/preview', [$controller, 'preview']);
            Route::get('/backfills/{backfill}', [$controller, 'backfill'])->whereNumber('backfill');
            Route::post('/backfills/{backfill}/{action}', [$controller, 'backfillAction'])->whereNumber('backfill')->whereIn('action', ['apply', 'resume', 'cancel']);
            Route::post('/campaigns', [$controller, 'createCampaign']);
            Route::get('/campaigns/{campaign}', [$controller, 'campaign'])->whereUuid('campaign');
            Route::post('/campaigns/{campaign}/{action}', [$controller, 'campaignAction'])->whereUuid('campaign')->whereIn('action', ['start', 'resume', 'cancel']);
        });
        Route::get('/admin/ml', [MlScoringController::class, 'adminIndex']);
        Route::put('/admin/ml/schedules/{horizon}', [MlScoringController::class, 'updateSchedule'])->whereIn('horizon', ['1m', '3m', '6m']);
        Route::get('/admin/ml/retention-plan', [MlScoringController::class, 'retentionPlan']);
        Route::get('/admin/ml/runs', [MlScoringController::class, 'trainingRuns']);
        Route::get('/admin/ml/runs/{run}', [MlScoringController::class, 'trainingRun'])->whereNumber('run');
        Route::get('/admin/ml/runs/{run}/stream', [MlScoringController::class, 'trainingRunStream'])->whereNumber('run');
        Route::post('/admin/ml/runs/{run}/cancel', [MlScoringController::class, 'cancelTrainingRun'])->whereNumber('run');
        Route::get('/admin/ml/features', [MlScoringController::class, 'featureRegistry']);
        Route::get('/admin/ml/dataset-plan', [MlScoringController::class, 'datasetPlan']);
        Route::post('/admin/ml/retrain', [MlScoringController::class, 'retrain']);
        Route::post('/admin/ml/retrain-queue', [MlScoringController::class, 'queueRetrain']);
        Route::get('/admin/ml/models/{model}/promotion-review', [MlScoringController::class, 'promotionReview'])->whereNumber('model');
        Route::post('/admin/ml/models/{model}/promote', [MlScoringController::class, 'promote'])->whereNumber('model');
        Route::post('/admin/ml/models/{model}/drift-check', [MlScoringController::class, 'driftCheck'])->whereNumber('model');
        Route::post('/admin/ml/rollback', [MlScoringController::class, 'rollback']);
        Route::get('/admin/strategy-provenance/migration-report', [StrategyProvenanceController::class, 'migrationReport']);
    });

    Route::post('/reviews/generate', [TradingOsReviewController::class, 'reviewsGenerate']);
    Route::get('/reviews', [TradingOsReviewController::class, 'reviewsIndex']);
    Route::get('/reviews/{id}', [TradingOsReviewController::class, 'reviewsShow'])->whereNumber('id');
    Route::get('/review/dashboard', [TradingOsReviewController::class, 'reviewDashboard']);
    Route::get('/review/outcomes', [TradingOsReviewController::class, 'reviewOutcomes']);

    Route::post('/pipeline/run', [TradingOsPipelineController::class, 'pipelineRun']);

    Route::get('/analytics/portfolio', [AnalyticsArchitectureController::class, 'portfolio']);
    Route::get('/analytics/market', [AnalyticsArchitectureController::class, 'market']);
    Route::get('/analytics/dashboard', [AnalyticsArchitectureController::class, 'dashboardBundle']);
    Route::get('/analytics/stocks/{stock}', [AnalyticsArchitectureController::class, 'stock']);
    Route::get('/analytics/stocks/{stock}/evaluation-profile', [AnalyticsArchitectureController::class, 'evaluationProfile']);
    Route::get('/analytics/stocks/{stock}/recommendation-preview', [AnalyticsArchitectureController::class, 'recommendationPreview']);
    Route::get('/analytics/stocks/{stock}/research', [AnalyticsArchitectureController::class, 'watchlistResearch']);
    Route::get('/fundamentals/metric-catalog', [FundamentalDataController::class, 'metricCatalog']);
    Route::get('/stocks/{stock}/fundamentals', [FundamentalDataController::class, 'show'])->whereNumber('stock');
    Route::post('/stocks/{stock}/fundamentals/manual-fetch', [FundamentalDataController::class, 'manualFetch'])->whereNumber('stock');
    Route::get('/stocks/{stock}/fundamentals/metrics/{metric}/history', [FundamentalDataController::class, 'metricHistory'])
        ->whereNumber('stock')
        ->where('metric', '[a-z0-9_]+');
    Route::get('/stocks/{stock}/fundamentals/history', [FundamentalDataController::class, 'history'])->whereNumber('stock');
    Route::get('/stocks/{stock}/ml-insights', [MlScoringController::class, 'stockMlInsights'])->whereNumber('stock');
    Route::post('/stocks/{stock}/ml-insights/refresh', [MlScoringController::class, 'refreshStockMlInsights'])->whereNumber('stock');
    Route::post('/stocks/{stock}/ml-predictions', [MlScoringController::class, 'predict'])->whereNumber('stock');

    Route::get('/market-analysis', [MarketAnalysisController::class, 'latest']);
    Route::get('/market-analysis/sentiment', [MarketAnalysisController::class, 'sentiment']);
    Route::get('/market-analysis/phase', [MarketAnalysisController::class, 'phase']);
    Route::get('/market-analysis/history', [MarketAnalysisController::class, 'history']);
    Route::get('/market-analysis/timeline', [MarketAnalysisController::class, 'timeline']);
    Route::get('/market-analysis/explainability', [MarketAnalysisController::class, 'explainability']);

    Route::post('/strategies', [StrategyController::class, 'store']);
    Route::get('/strategy', [StrategyController::class, 'active']);
    Route::get('/strategy/summary', [StrategyController::class, 'summary']);
    Route::get('/strategy/catalogue', [StrategyController::class, 'catalogue']);
    Route::put('/strategy', [StrategyController::class, 'update']);
    Route::put('/strategy/screeners', [StrategyController::class, 'assignScreeners']);
    Route::get('/strategy/eligibility', [StrategyController::class, 'eligibility']);
    Route::get('/strategy/scoring', [StrategyController::class, 'scoring']);
    Route::get('/strategy/exit', [StrategyController::class, 'exitStrategy']);
    Route::get('/strategy/factors', [StrategyController::class, 'factors']);
    Route::get('/strategy/indicators', [StrategyController::class, 'factors']);
    Route::get('/strategy/thresholds', [StrategyController::class, 'thresholds']);
    Route::get('/strategy/portfolio-rules', [StrategyController::class, 'portfolioRules']);
    Route::get('/strategy/capital-allocation', [StrategyController::class, 'capitalAllocation']);
    Route::get('/strategy/recommendation-rules', [StrategyController::class, 'recommendationRules']);

    Route::get('/capital', [CapitalAccountingController::class, 'show']);
    Route::put('/capital/allocations', [CapitalAccountingController::class, 'updateAllocations']);
    Route::put('/capital/reserve-pct', [CapitalAccountingController::class, 'updateReservePct']);
    Route::get('/capital/requests/{capitalRequest}/lenders', [CapitalLendingController::class, 'lenders'])->whereNumber('capitalRequest');
    Route::post('/capital/requests/{capitalRequest}/approve', [CapitalLendingController::class, 'approve'])->whereNumber('capitalRequest');
    Route::post('/capital/requests/{capitalRequest}/reject', [CapitalLendingController::class, 'reject'])->whereNumber('capitalRequest');

    // V3 WS4 Phase 3A — Recall / Bridge / Proceeds / Capital resolution APIs
    Route::get('/capital/recall-period', [RecallPeriodController::class, 'show']);
    Route::put('/capital/recall-period', [RecallPeriodController::class, 'update']);
    Route::get('/capital/recalls', [CapitalRecallController::class, 'index']);
    Route::post('/capital/recalls', [CapitalRecallController::class, 'store']);
    Route::get('/capital/recalls/{recall}', [CapitalRecallController::class, 'show'])->whereNumber('recall');
    Route::get('/capital/bridge-loans', [RecallBridgeLoanController::class, 'index']);
    Route::post('/capital/bridge-loans', [RecallBridgeLoanController::class, 'store']);
    Route::get('/capital/bridge-loans/{bridgeLoan}', [RecallBridgeLoanController::class, 'show'])->whereNumber('bridgeLoan');
    Route::get('/capital/pending-sale-proceeds', [PendingSaleProceedsController::class, 'index']);
    Route::get('/capital/pending-sale-proceeds/{proceeds}', [PendingSaleProceedsController::class, 'show'])->whereNumber('proceeds');
    Route::post('/capital/pending-sale-proceeds/{proceeds}/mark-available', [PendingSaleProceedsController::class, 'markAvailable'])->whereNumber('proceeds');
    Route::post('/capital/resolve', [CapitalResolutionController::class, 'resolve']);
    Route::get('/recommendations/{recommendation}/capital-resolution', [CapitalResolutionController::class, 'forRecommendation'])->whereNumber('recommendation');

    // Strategy Backtesting & Simulation (historical only; resumable time-budget engine).
    Route::get('/backtests/meta', [BacktestController::class, 'meta']);
    Route::get('/backtests', [BacktestController::class, 'index']);
    Route::post('/backtests', [BacktestController::class, 'store']);
    Route::post('/backtests/compare', [BacktestController::class, 'compare']);
    Route::get('/backtests/{id}', [BacktestController::class, 'show'])->whereNumber('id');
    Route::post('/backtests/{id}/continue', [BacktestController::class, 'continue'])->whereNumber('id');
    Route::post('/backtests/{id}/cancel', [BacktestController::class, 'cancel'])->whereNumber('id');
    Route::post('/backtests/{id}/strategy-draft', [BacktestController::class, 'createDraft'])->whereNumber('id');
    Route::put('/backtests/{id}', [BacktestController::class, 'update'])->whereNumber('id');
    Route::delete('/backtests/{id}', [BacktestController::class, 'destroy'])->whereNumber('id');
    Route::get('/backtests/{id}/timeline', [BacktestController::class, 'timeline'])->whereNumber('id');

    // Trading Artifact Registry (SD-034) — additive infrastructure; does not replace screeners/strategy APIs.
    Route::get('/artifact-library', [ArtifactLibraryController::class, 'index']);
    Route::post('/artifact-library/drafts', [ArtifactLibraryController::class, 'createDraft']);
    Route::put('/artifact-library/versions/{version}', [ArtifactLibraryController::class, 'updateDraft'])->whereNumber('version');
    Route::post('/artifact-library/versions/{version}/publish', [ArtifactLibraryController::class, 'publish'])->whereNumber('version');
    Route::post('/artifact-library/versions/{version}/next-draft', [ArtifactLibraryController::class, 'nextDraft'])->whereNumber('version');
    Route::post('/artifact-library/versions/{version}/fork', [ArtifactLibraryController::class, 'fork'])->whereNumber('version');
    Route::post('/artifact-library/{uuid}/archive', [ArtifactLibraryController::class, 'archive'])->whereUuid('uuid');
    Route::post('/artifact-library/versions/{version}/bind', [ArtifactActionController::class, 'bind'])->whereNumber('version');
    Route::post('/artifact-library/versions/{version}/share', [ArtifactActionController::class, 'share'])->whereNumber('version');
    Route::post('/artifact-library/versions/{version}/export', [ArtifactActionController::class, 'export'])->whereNumber('version');
    Route::post('/artifact-library/import', [ArtifactActionController::class, 'import']);
    Route::post('/artifact-library/versions/{version}/bundle-plan', [ArtifactActionController::class, 'planBundle'])->whereNumber('version');
    Route::get('/artifact-library/bundle-deployments/{uuid}', [ArtifactActionController::class, 'bundleDeployment'])->whereUuid('uuid');
    Route::post('/artifact-library/bundle-deployments/{uuid}/deploy', [ArtifactActionController::class, 'deployBundle'])->whereUuid('uuid');
    Route::put('/artifact-bindings/{uuid}/upgrade', [ArtifactActionController::class, 'upgrade'])->whereUuid('uuid');
    Route::put('/artifact-bindings/{uuid}/settings', [ArtifactActionController::class, 'settings'])->whereUuid('uuid');
    Route::put('/artifact-bindings/{uuid}/enabled', [ArtifactActionController::class, 'enable'])->whereUuid('uuid');
    Route::post('/artifact-share-grants/{uuid}/adopt', [ArtifactActionController::class, 'adopt'])->whereUuid('uuid');
    Route::post('/artifact-share-grants/{uuid}/revoke', [ArtifactActionController::class, 'revoke'])->whereUuid('uuid');
    Route::get('/artifact-library/{uuid}', [ArtifactLibraryController::class, 'show'])->whereUuid('uuid');
    Route::get('/artifact-library/{uuid}/diff', [ArtifactLibraryController::class, 'diff'])->whereUuid('uuid');

    Route::get('/artifacts', [ArtifactRegistryController::class, 'index']);
    Route::post('/artifacts/export', [ArtifactRegistryController::class, 'exportPackage']);
    Route::post('/artifacts/import', [ArtifactRegistryController::class, 'importPackage']);
    Route::post('/artifacts/validate', [ArtifactRegistryController::class, 'validatePackage']);
    Route::get('/artifacts/{type}', [ArtifactRegistryController::class, 'indexType'])
        ->where('type', 'indicator|screener|strategy');
    Route::post('/artifacts/{type}', [ArtifactRegistryController::class, 'store'])
        ->where('type', 'indicator|screener|strategy');
    Route::post('/artifacts/{type}/validate', [ArtifactRegistryController::class, 'validateArtifact'])
        ->where('type', 'indicator|screener|strategy');
    Route::get('/artifacts/{type}/{id}', [ArtifactRegistryController::class, 'show'])
        ->where('type', 'indicator|screener|strategy');
    Route::put('/artifacts/{type}/{id}', [ArtifactRegistryController::class, 'update'])
        ->where('type', 'indicator|screener|strategy');
    Route::post('/artifacts/{type}/{id}/export', [ArtifactRegistryController::class, 'exportOne'])
        ->where('type', 'indicator|screener|strategy');

    // Screener Registry — first-class reusable Screener artifacts (same definition_json; no run-engine changes).
    Route::get('/screener-registry/meta', [ScreenerRegistryController::class, 'meta']);
    Route::get('/screener-registry', [ScreenerRegistryController::class, 'index']);
    Route::post('/screener-registry', [ScreenerRegistryController::class, 'store']);
    Route::post('/screener-registry/validate', [ScreenerRegistryController::class, 'validateEnvelope']);
    Route::post('/screener-registry/import', [ScreenerRegistryController::class, 'import']);
    Route::post('/screener-registry/shared/{sourceId}/import', [ScreenerRegistryController::class, 'importShared'])
        ->whereNumber('sourceId');
    Route::get('/screener-registry/{id}', [ScreenerRegistryController::class, 'show'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::put('/screener-registry/{id}', [ScreenerRegistryController::class, 'update'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::get('/screener-registry/{id}/versions', [ScreenerRegistryController::class, 'versions'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/screener-registry/{id}/export', [ScreenerRegistryController::class, 'export'])
        ->where('id', '[A-Za-z0-9_\\-]+');

    // Strategy Registry — reusable Strategy artifacts; multiple enabled strategies per portfolio.
    Route::get('/strategy-registry/meta', [StrategyRegistryController::class, 'meta']);
    Route::get('/strategy-registry/selection', [StrategyRegistryController::class, 'selection']);
    Route::get('/strategy-registry', [StrategyRegistryController::class, 'index']);
    Route::post('/strategy-registry', [StrategyRegistryController::class, 'store']);
    Route::post('/strategy-registry/validate', [StrategyRegistryController::class, 'validateEnvelope']);
    Route::post('/strategy-registry/import', [StrategyRegistryController::class, 'import']);
    Route::get('/strategy-registry/{id}', [StrategyRegistryController::class, 'show'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::put('/strategy-registry/{id}', [StrategyRegistryController::class, 'update'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::get('/strategy-registry/{id}/versions', [StrategyRegistryController::class, 'versions'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/strategy-registry/{id}/export', [StrategyRegistryController::class, 'export'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/strategy-registry/{id}/activate', [StrategyRegistryController::class, 'activate'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/strategy-registry/{id}/disable', [StrategyRegistryController::class, 'disable'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::get('/strategy-registry/{id}/archive-blockers', [StrategyRegistryController::class, 'archiveBlockers'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/strategy-registry/{id}/archive', [StrategyRegistryController::class, 'archive'])
        ->where('id', '[A-Za-z0-9_\\-]+');
    Route::post('/strategy-registry/{id}/restore', [StrategyRegistryController::class, 'restore'])
        ->where('id', '[A-Za-z0-9_\\-]+');

    Route::middleware('admin')->group(function () {
        Route::get('/admin/vps-health', [\App\Http\Controllers\Api\VpsHealthController::class, 'index']);
        Route::get('/indicators', [IndicatorRegistryController::class, 'index']);
        Route::get('/indicators/meta', [IndicatorRegistryController::class, 'meta']);
        Route::get('/indicators/{id}', [IndicatorRegistryController::class, 'show'])
            ->where('id', '[A-Za-z0-9_\\-]+');
    });
});
