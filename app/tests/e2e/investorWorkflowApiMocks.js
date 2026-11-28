import { TEST_PORTFOLIO, TEST_USER, apiEnvelope } from '../js/tos/fixtures/tosApi.js';

function json(route, body, status = 200) {
    return route.fulfill({
        status,
        contentType: 'application/json',
        body: JSON.stringify(body),
    });
}

const SCREENER_META = {
    max_conditions: 40,
    indicators: [
        { id: 'close', label: 'Close', params: [] },
        {
            id: 'sma',
            label: 'SMA',
            params: [{ id: 'period', label: 'Period', default: 20, min: 1, max: 400 }],
        },
        {
            id: 'ema',
            label: 'EMA',
            params: [{ id: 'period', label: 'Period', default: 50, min: 1, max: 400 }],
        },
        {
            id: 'rsi',
            label: 'RSI',
            params: [{ id: 'period', label: 'Period', default: 14, min: 1, max: 200 }],
        },
        {
            id: 'roc',
            label: 'ROC %',
            params: [{ id: 'period', label: 'Period', default: 12, min: 1, max: 400 }],
        },
    ],
    operators: [
        { id: 'gt', label: '>' },
        { id: 'gte', label: '≥' },
        { id: 'lt', label: '<' },
        { id: 'lte', label: '≤' },
        { id: 'eq', label: '=' },
    ],
    scopes: [{ id: 'holdings', label: 'Holdings' }],
    indexes: [],
};

// Keep the created-strategy fixture aligned with SupportedIndicators::keys() and
// StrategyReadinessService: the default template has the full catalogue, with
// momentum as its only enabled indicator.
const STRATEGY_INDICATOR_KEYS = [
    'relative_strength', 'momentum_score', 'trend_score', 'breakout_score',
    'volume_score', 'market_regime', 'sector_strength', 'risk_score', 'ml_score',
];

function assessStrategyReadiness(config = {}, availableScreeners = []) {
    const requirements = [];
    const sources = Array.isArray(config.eligibility_sources) ? config.eligibility_sources : [];
    const enabledSources = sources.filter((source) => source?.enabled !== false && Number(source?.screener_id) > 0);
    if (!enabledSources.length) {
        requirements.push({ code: 'eligibility_missing', message: 'Add at least one enabled screener for eligibility.' });
    }
    if (enabledSources.some((source) => {
        const screener = availableScreeners.find((item) => Number(item.id) === Number(source.screener_id));
        return !Number(source.screener_version_id || screener?.version);
    })) {
        requirements.push({ code: 'screener_version_unresolved', message: 'Save this Strategy to adopt the current Screener version before enabling it.' });
    }

    const indicators = Array.isArray(config.indicators) ? config.indicators : [];
    const enabled = indicators.filter((indicator) => indicator?.enabled);
    if (!enabled.length) {
        requirements.push({ code: 'indicators_disabled', message: 'Enable at least one scoring indicator with a positive weight.' });
    } else if (Math.abs(enabled.reduce((sum, indicator) => sum + Number(indicator.weight || 0), 0) - 100) > 0.01) {
        requirements.push({ code: 'indicator_weights_invalid', message: 'Enabled indicator weights must sum to 100%.' });
    }
    if (STRATEGY_INDICATOR_KEYS.some((key) => !indicators.some((indicator) => indicator?.key === key))) {
        requirements.push({ code: 'indicator_catalogue_incomplete', message: 'Strategy configuration is missing required catalogue indicators.' });
    }

    return {
        setup_required: requirements.length > 0,
        readiness: { ready: requirements.length === 0, status: requirements.length ? 'setup_required' : 'ready', requirements },
    };
}

/**
 * Auth + Screeners list/editor mocks for FEAT-064 investor workflow smoke.
 */
export async function installInvestorWorkflowApiMocks(page, options = {}) {
    let nextScreenerId = 99;
    const screeners = [...(options.initialScreeners ?? [])];
    const sharedScreeners = [...(options.sharedScreeners ?? [])];
    const reusableScreenerArtifact = options.reusableScreenerArtifact ?? null;
    let reusableScreenerArchived = false;
    const screenerRun = options.screenerRun ?? null;
    let hasScreenerRun = false;
    let createdInvestorStrategy = null;
    const initialStrategyEligibility = options.initialStrategyEligibility ?? [];
    const strategyRegistryRows = [...(options.strategyRegistryRows ?? [])];
    let remainingScreenerValidationFailures = options.invalidScreenerAttempts ?? 0;
    let authenticated = !options.initiallyUnauthenticated;
    let remainingLoginFailures = options.failedLoginAttempts ?? 0;
    // The real auth flow advances a signed, role-specific selector before
    // login/logout. These deterministic records model that protocol for UI
    // journeys without pretending to verify an application-key HMAC.
    const authTransitions = new Map();
    const fundamentalInsights = options.fundamentalInsights ?? {
        as_of: '2026-09-25',
        freshness: { status: 'fresh' },
        insights: {
            deterministic: {
                summary: 'Revenue and operating cash flow evidence are available for review.',
                data_sufficiency: {
                    rating: 'sufficient',
                    missing_information: [],
                },
                positive_signals: [{
                    signal_key: 'cash_quality_aligned',
                    title: 'Cash generation is aligned with reported earnings',
                    evidence: { basis: 'same-period comparison' },
                }],
                risk_signals: [],
                watch_items: [],
                follow_up_checks: ['Review the latest annual report cash-flow notes.'],
            },
            ai: { status: 'unavailable' },
            sector_context: null,
        },
    };
    const fundamentalsSnapshot = options.fundamentalsSnapshot ?? {
        as_of: '2026-09-25',
        market_price: 3500,
        freshness: { status: 'fresh' },
        summary: [
            {
                id: 'pe_ttm',
                label: 'P/E (TTM)',
                value: 27.5,
                basis: 'TTM',
                provenance: { source_label: 'Official NSE', derived: true, basis: 'TTM', latest_period_end: '2026-06-30' },
            },
            {
                id: 'revenue_ttm',
                label: 'Revenue (TTM)',
                value: 100000,
                basis: 'TTM',
                provenance: { source_label: 'Official NSE', derived: true, basis: 'TTM', latest_period_end: '2026-06-30' },
            },
        ],
        insights: null,
        coverage: { quarterly: { available: 4, expected: 4 }, annual: { available: 2, expected: 3 } },
    };
    const fundamentalsHistory = options.fundamentalsHistory ?? {
        periods: ['2026-06-30', '2026-03-31'],
        sections: {
            basic: [{ fact_key: 'revenue', label: 'Revenue', cells: [{ period_end: '2026-06-30', value: 100 }, { period_end: '2026-03-31', value: 95 }] }],
            advanced: [{ fact_key: 'capex', label: 'Capital expenditure', cells: [{ period_end: '2026-06-30', value: 12 }, { period_end: '2026-03-31', value: 10 }] }],
        },
    };
    const guidedTourState = {
        eligible: false,
        show_welcome_prompt: false,
        welcome_prompt_count: 0,
        max_auto_prompts: 3,
        can_manual_relaunch: false,
        welcome_shown_at: '2026-01-01T00:00:00Z',
        completed_at: '2026-01-01T00:00:00Z',
        completed: false,
        permanently_dismissed: false,
        dismissed_at: null,
        current_step_id: null,
        tour_in_progress: false,
        ...(options.guidedTourState ?? {}),
    };

    await page.route(/\/(sanctum\/csrf-cookie|api\/)/, async (route) => {
        const request = route.request();
        const url = new URL(request.url());
        const path = url.pathname;
        const method = request.method();

        if (path.endsWith('/sanctum/csrf-cookie')) {
            return route.fulfill({ status: 204, body: '' });
        }
        if (path.endsWith('/api/auth/csrf-token')) {
            return json(route, { token: 'e2e-csrf' });
        }
        // Match the default disabled Google identity configuration in native-login journeys.
        if (path.endsWith('/api/auth/google/config') && method === 'GET') {
            return json(route, { enabled: false, client_id: null });
        }
        if (path.endsWith('/api/auth/transition') && method === 'POST') {
            const context = request.headers()['x-stox-auth-context'] === 'admin' ? 'admin' : 'investor';
            const transitionId = request.postDataJSON()?.transition_id;
            if (request.headers()['x-csrf-token'] !== 'e2e-csrf') {
                return json(route, { message: 'CSRF token missing.' }, 419);
            }
            if (!/^[a-f0-9]{64}$/.test(transitionId ?? '')) {
                return json(route, { message: 'Invalid transition.' }, 422);
            }
            const generation = (authTransitions.get(context)?.transition_generation ?? 0) + 1;
            const transition = {
                transition_id: transitionId,
                transition_generation: generation,
                transition_lease_expires: Math.floor(Date.now() / 1000) + (401 * 24 * 60 * 60),
                // A stable synthetic signature shape lets the client exercise
                // selector construction; only backend tests verify real HMACs.
                transition_lease_signature: context === 'admin' ? 'a'.repeat(64) : 'b'.repeat(64),
            };
            authTransitions.set(context, transition);
            return json(route, transition);
        }
        if (path.endsWith('/api/auth/me') && method === 'GET') {
            if (!authenticated) {
                return json(route, { message: 'Unauthenticated.' }, 401);
            }
            return json(route, { user: options.user ?? TEST_USER });
        }
        // The authenticated app shell reads broker status independently of the
        // page under test. Keep this as an explicit safe fixture so unrelated
        // strict journey guards do not mistake that read for an unmocked route.
        if (path.endsWith('/api/v1/broker/status') && method === 'GET') {
            return json(route, apiEnvelope(options.brokerStatus ?? {
                configured: true,
                connected: false,
                usable: false,
                expires_at: null,
            }));
        }
        // Cash management now reads the funds reconciliation panel alongside
        // the ordinary cash summary. Keep the feature off in generic journeys
        // unless a test supplies a more specific Kite funds fixture.
        if (path.endsWith('/api/cash/kite-funds') && method === 'GET') {
            return json(route, { data: {
                automatic_adjustments_enabled: false,
                payout_semantics_verified: false,
                snapshots: [],
                reconciliations: [],
            } });
        }
        if (path.endsWith('/api/auth/login') && method === 'POST') {
            const context = request.headers()['x-stox-auth-context'] === 'admin' ? 'admin' : 'investor';
            const transition = authTransitions.get(context);
            const payload = request.postDataJSON() ?? {};
            if (request.headers()['x-csrf-token'] !== 'e2e-csrf'
                || !transition
                || payload.transition_id !== transition.transition_id
                || payload.transition_generation !== transition.transition_generation
                || payload.transition_lease_expires !== transition.transition_lease_expires
                || payload.transition_lease_signature !== transition.transition_lease_signature) {
                return json(route, { message: 'Current signed auth transition and CSRF token required.' }, 419);
            }
            if (remainingLoginFailures > 0) {
                remainingLoginFailures -= 1;
                return json(route, { message: options.loginErrorMessage ?? 'Email or password is incorrect.' }, 422);
            }
            authenticated = true;
            return json(route, { user: options.user ?? TEST_USER });
        }
        if (path.endsWith('/api/portfolios') && method === 'GET') {
            return json(route, { data: options.portfolios ?? [TEST_PORTFOLIO] });
        }
        if (path.endsWith('/api/holdings') && method === 'GET') {
            return json(route, { data: [] });
        }
        if (path.endsWith('/api/guided-tour') && method === 'GET') {
            return json(route, apiEnvelope(guidedTourState));
        }
        if (path.endsWith('/api/dashboard') && method === 'GET') {
            return json(route, apiEnvelope({}));
        }
        if (path.endsWith('/api/patterns/scan') && method === 'GET') {
            return json(route, apiEnvelope([]));
        }
        if (path.endsWith('/api/v1/protections') && method === 'GET') {
            return json(route, apiEnvelope([]));
        }
        if (path.endsWith('/api/calendar/upcoming') && method === 'GET') {
            return json(route, apiEnvelope([]));
        }
        if (path.endsWith('/api/stocks/search') && method === 'GET') {
            return json(route, { data: [{ id: 42, symbol: 'TCS', exchange: 'NSE', name: 'Tata Consultancy Services' }] });
        }
        const fundamentalsMatch = path.match(/\/api\/v1\/stocks\/(\d+)\/fundamentals$/);
        if (fundamentalsMatch && method === 'GET') {
            if (options.fundamentalInsightsError) {
                return json(route, { error: { message: options.fundamentalInsightsError } }, 503);
            }
            if (page.url().includes('/watchlist/')) {
                return json(route, { data: fundamentalsSnapshot });
            }
            return json(route, { data: fundamentalInsights });
        }
        if (path.endsWith('/api/v1/analytics/stocks/42') && method === 'GET') {
            return json(route, { data: { symbol: 'TCS', beta: 0.8 } });
        }
        if (path.endsWith('/api/v1/analytics/stocks/42/evaluation-profile') && method === 'GET') {
            return json(route, { data: { factors: [] } });
        }
        if (path.endsWith('/api/v1/analytics/stocks/42/recommendation-preview') && method === 'GET') {
            return json(route, { data: { available: false, reason: 'fixture' } });
        }
        if (path.endsWith('/api/v1/stocks/42/fundamentals') && method === 'GET') {
            return json(route, { data: fundamentalsSnapshot });
        }
        if (path.endsWith('/api/v1/stocks/42/fundamentals/history') && method === 'GET') {
            return json(route, { data: fundamentalsHistory });
        }
        if (path.endsWith('/api/v1/stocks/42/fundamentals/metrics/revenue/history') && method === 'GET') {
            return json(route, { data: { label: 'Revenue (TTM)', points: [{ period: '2026-06-30', value: 100000 }] } });
        }
        if (path.endsWith('/api/v1/stocks/42/fundamentals/metrics/pe/history') && method === 'GET') {
            return json(route, { data: { label: 'P/E (TTM)', points: [{ period: '2026-06-30', value: 27.5 }] } });
        }
        if (path.endsWith('/api/v1/stocks/42/fundamentals/metrics/pb/history') && method === 'GET') {
            return json(route, { data: { label: 'P/B (TTM)', points: [{ period: '2026-06-30', value: 5.1 }] } });
        }
        if (path.endsWith('/api/stocks/42/market-prices') && method === 'GET') {
            return json(route, {
                stock: { id: 42, symbol: 'TCS', name: 'Tata Consultancy Services', exchange: 'NSE' },
                data: [],
                price_count: 0,
                has_price_history: false,
                meta: { has_price_history: false },
            });
        }
        if (path.endsWith('/api/guided-tour') && (method === 'GET' || method === 'PUT')) {
            if (method === 'PUT') {
                const action = request.postDataJSON()?.action;
                if (action === 'begin') {
                    guidedTourState.tour_in_progress = true;
                    guidedTourState.completed_at = null;
                    guidedTourState.current_step_id = request.postDataJSON()?.step_id ?? 'navigation';
                } else if (action === 'update_step') {
                    guidedTourState.tour_in_progress = true;
                    guidedTourState.current_step_id = request.postDataJSON()?.step_id ?? guidedTourState.current_step_id;
                } else if (action === 'record_welcome_shown') {
                    guidedTourState.welcome_shown_at = '2026-01-02T00:00:00Z';
                } else if (action === 'complete') {
                    guidedTourState.tour_in_progress = false;
                    guidedTourState.completed_at = '2026-01-02T00:00:00Z';
                } else if (action === 'skip_prompt') {
                    guidedTourState.welcome_prompt_count += 1;
                    guidedTourState.show_welcome_prompt = Boolean(guidedTourState.eligible)
                        && guidedTourState.welcome_prompt_count < guidedTourState.max_auto_prompts
                        && guidedTourState.completed !== true
                        && guidedTourState.permanently_dismissed !== true
                        && guidedTourState.tour_in_progress !== true;
                }
            }
            return json(route, apiEnvelope(guidedTourState));
        }
        if (path.endsWith('/api/logs/frontend')) {
            return json(route, { ok: true });
        }
        if (path.endsWith('/api/v1/execution/mode') && method === 'GET') {
            return json(route, apiEnvelope({
                execution_mode: 'manual',
                entitled: false,
                totp_enabled: false,
                blockers: [],
                can_submit_semi_automatic: false,
                can_submit_automatic: false,
            }));
        }
        if (path.endsWith('/api/v1/execution/state') && method === 'GET') {
            return json(route, apiEnvelope({
                execution_state: 'normal',
                broker_connected: false,
                active_orders: 0,
            }));
        }
        if (path.endsWith('/api/v1/strategies') && method === 'POST') {
            const payload = request.postDataJSON();
            const config = {
                eligibility_sources: [],
                indicators: STRATEGY_INDICATOR_KEYS.map((key) => ({
                    key, category: 'Momentum', display_name: key, label: key,
                    enabled: key === 'momentum_score', weight: key === 'momentum_score' ? 100 : 0,
                })),
                thresholds: {},
                portfolio_rules: { horizon_calendar_days: null, first_entry_pct: 50, max_holdings: 10 },
                capital_allocation: { strategy: 'proportional', tie_break: 'highest_score', score_bands: [] },
                exit_strategy: { enabled: true, mode: 'any', rules: [] },
                market_gates: { enabled: false, min_sentiment: 45, allowed_phases: ['Strong Bull', 'Bull'], max_risk_raw: 70 },
                recommendation_behaviour: {},
                weakest_position_window_days: null,
            };
            createdInvestorStrategy = {
                id: 8, strategy_id: 8, name: payload.name, description: payload.description, status: 'draft',
                version: 1, version_label: '1.0', version_id: 81, version_status: 'draft',
                is_enabled: false, ...assessStrategyReadiness(config, screeners),
                config, eligibility_sources: [], indicators: config.indicators, thresholds: config.thresholds,
                portfolio_rules: config.portfolio_rules, capital_allocation: config.capital_allocation,
                exit_strategy: config.exit_strategy, market_gates: config.market_gates,
            };
            return json(route, { data: createdInvestorStrategy }, 201);
        }
        if (path.endsWith('/api/v1/strategy') && method === 'GET' && createdInvestorStrategy) {
            return json(route, { data: createdInvestorStrategy });
        }
        if (path.endsWith('/api/v1/strategy') && method === 'PUT' && createdInvestorStrategy) {
            const payload = request.postDataJSON();
            const config = payload.config ?? createdInvestorStrategy.config;
            createdInvestorStrategy = { ...createdInvestorStrategy, ...payload, ...assessStrategyReadiness(config, screeners), config,
                eligibility_sources: config.eligibility_sources ?? [], indicators: config.indicators ?? [] };
            return json(route, { data: createdInvestorStrategy });
        }
        if (path.endsWith('/api/v1/strategy') && method === 'GET') {
            return json(route, {
                data: {
                    strategy_id: 7,
                    id: 7,
                    name: 'Incomplete E2E Strategy',
                    description: 'Saved but not executable',
                    status: 'draft',
                    is_enabled: false,
                    setup_required: true,
                    readiness: {
                        requirements: [
                            { code: 'eligibility_source_required', message: 'Add at least one eligibility Screener.' },
                        ],
                    },
                    indicators: [
                    { key: 'momentum_score', category: 'Momentum', display_name: 'Momentum', label: 'Momentum', enabled: true, weight: 100 },
                    { key: 'rsi_score', category: 'Momentum', display_name: 'RSI', label: 'RSI', enabled: false, weight: 0 },
                ],
                    eligibility_sources: initialStrategyEligibility,
                    portfolio_rules: { horizon_calendar_days: null, first_entry_pct: 50, max_holdings: 10 },
                    exit_strategy: { enabled: true, mode: 'any', rules: [
                        { key: 'trend_weakening', display_name: 'Trend Weakening', description: 'Trend score falls below threshold.', enabled: true, value: 40 },
                        { key: 'score_exit', display_name: 'Overall Score Exit', description: 'Strategy score at or below exit threshold.', enabled: true, value: 20 },
                        { key: 'atr_stop', display_name: 'ATR Stop', description: 'Unrealized loss exceeds N × ATR%.', enabled: false, atr_multiple: 2 },
                        { key: 'screener_exit', display_name: 'Screener Exit', description: 'Exit when the holding appears in the selected screener latest completed results.', enabled: false, screener_id: null, screener_name: null },
                    ] },
                    market_gates: [],
                },
            });
        }
        if (path.endsWith('/api/v1/strategy') && method === 'PUT') {
            return json(route, { data: { strategy_id: 7, id: 7, name: 'Incomplete E2E Strategy', setup_required: true } });
        }
        if (path.endsWith('/api/v1/strategy-registry/meta') && method === 'GET') {
            const statuses = strategyRegistryRows.map((row) => row.metadata?.status);
            return json(route, { data: { counts: { total: statuses.length, active: statuses.filter((value) => value === 'active').length, draft: statuses.filter((value) => value === 'draft').length, archived: statuses.filter((value) => value === 'archived').length } } });
        }
        const strategyLifecycleMatch = path.match(/\/api\/v1\/strategy-registry\/([^/]+)\/(activate|disable|archive|restore)$/);
        if (strategyLifecycleMatch && method === 'POST') {
            const [, encodedId, action] = strategyLifecycleMatch;
            const row = strategyRegistryRows.find((item) => String(item.artifact_id || item.slug) === decodeURIComponent(encodedId));
            if (!row) return json(route, { message: 'Strategy not found.' }, 404);
            const lifecycleStatus = action === 'activate' ? 'active' : action === 'archive' ? 'archived' : 'disabled';
            row.metadata = { ...row.metadata, status: lifecycleStatus, lifecycle_status: lifecycleStatus, is_enabled: action === 'activate' };
            return json(route, { data: row });
        }
        if (path.endsWith('/api/v1/strategy-registry') && method === 'GET') {
            if (strategyRegistryRows.length) return json(route, { data: strategyRegistryRows });
            const data = [{ strategy_id: 7, id: 7, name: 'Incomplete E2E Strategy', status: 'draft', is_enabled: false, setup_required: true }];
            if (createdInvestorStrategy) data.push({ id: createdInvestorStrategy.id, name: createdInvestorStrategy.name, status: 'draft', is_enabled: false, setup_required: true });
            return json(route, { data });
        }
        if (path.endsWith('/api/indexes') && method === 'GET') {
            return json(route, { data: { indexes: [] } });
        }
        if (path.endsWith('/api/screeners/meta') && method === 'GET') {
            return json(route, { data: SCREENER_META });
        }
        if (reusableScreenerArtifact && path.endsWith(`/api/v1/artifact-library/${reusableScreenerArtifact.artifact_uuid}`) && method === 'GET') {
            return json(route, { data: { ...reusableScreenerArtifact, archived_at: reusableScreenerArchived ? '2026-10-09T10:00:00Z' : null } });
        }
        if (reusableScreenerArtifact && path.endsWith(`/api/v1/artifact-library/${reusableScreenerArtifact.artifact_uuid}/archive`) && method === 'POST') {
            reusableScreenerArchived = true;
            return json(route, { data: { ...reusableScreenerArtifact, archived_at: '2026-10-09T10:00:00Z' } });
        }
        if (path.endsWith('/api/watchlists') && method === 'GET') {
            return json(route, { data: [] });
        }
        if (path.endsWith('/api/watchlist/membership') && method === 'GET') {
            return json(route, { data: { watchlist_ids: [] } });
        }
        if (path.endsWith('/api/screeners') && method === 'GET') {
            return json(route, { data: screeners, count: screeners.length });
        }
        if (path.endsWith('/api/screeners/shared') && method === 'GET') {
            return json(route, { data: sharedScreeners });
        }
        const sharedScreenerImportMatch = path.match(/\/api\/screeners\/shared\/(\d+)\/import$/);
        if (sharedScreenerImportMatch && method === 'POST') {
            const source = sharedScreeners.find((item) => item.id === Number(sharedScreenerImportMatch[1]));
            if (!source) return json(route, { message: 'Shared screener not found.' }, 404);
            const imported = { ...source, id: nextScreenerId++, is_shared: false };
            screeners.push(imported);
            return json(route, { data: imported }, 201);
        }
        if (path.endsWith('/api/screeners') && method === 'POST') {
            const payload = request.postDataJSON();
            if (remainingScreenerValidationFailures > 0) {
                remainingScreenerValidationFailures -= 1;
                return json(route, {
                    message: 'The given data was invalid.',
                    errors: { definition_json: ['Param period out of range for sma.'] },
                }, 422);
            }
            const id = nextScreenerId++;
            const created = {
                id,
                name: payload?.name ?? 'E2E Screener',
                version: 1,
                scope: payload?.scope ?? 'holdings',
                definition_json: payload?.definition_json,
                is_enabled: true,
                description: payload?.description ?? null,
                watchlist_id: payload?.watchlist_id ?? null,
                index_symbol: payload?.index_symbol ?? null,
            };
            screeners.push(created);
            return json(route, { data: created }, 201);
        }
        const screenerMatch = path.match(/\/api\/screeners\/(\d+)$/);
        if (screenerMatch && method === 'PUT') {
            const id = Number(screenerMatch[1]);
            const existing = screeners.find((item) => item.id === id);
            const updated = { ...(existing ?? {}), ...request.postDataJSON(), id };
            if (existing) Object.assign(existing, updated);
            else screeners.push(updated);
            return json(route, { data: updated });
        }
        if (screenerMatch && method === 'GET') {
            const found = screeners.find((item) => item.id === Number(screenerMatch[1]));
            return json(route, {
                data: found ?? {
                    id: Number(screenerMatch[1]),
                    name: 'E2E ROC Gate',
                    scope: 'holdings',
                    is_enabled: true,
                    definition_json: { root: { type: 'group', op: 'AND', children: [] } },
                    description: null,
                    watchlist_id: null,
                    index_symbol: null,
                },
            });
        }
        const screenerRunMatch = path.match(/\/api\/screeners\/(\d+)\/run$/);
        if (screenerRunMatch && method === 'POST' && screenerRun) {
            hasScreenerRun = true;
            const { hits, ...summary } = screenerRun;
            return json(route, { data: { ...summary, screener_id: Number(screenerRunMatch[1]) } }, 201);
        }
        const screenerRunDetailMatch = path.match(/\/api\/screener-runs\/(\d+)$/);
        if (screenerRunDetailMatch && method === 'GET' && screenerRun) {
            return json(route, { data: screenerRun });
        }
        const runsMatch = path.match(/\/api\/screeners\/(\d+)\/runs$/);
        if (runsMatch && method === 'GET') {
            if (!screenerRun || !hasScreenerRun) return json(route, { data: [] });
            const { hits, ...summary } = screenerRun;
            return json(route, { data: [summary], total: 1, limit: 30 });
        }
        const backtestMatrixMatch = path.match(/\/api\/screeners\/(\d+)\/backtest\/matrix$/);
        if (backtestMatrixMatch && method === 'GET') {
            return json(route, { data: { windows: [], matrix: [] } });
        }

        return json(route, { success: false, error: { code: 'UNMOCKED', message: `${method} ${path}` } }, 501);
    });
}
