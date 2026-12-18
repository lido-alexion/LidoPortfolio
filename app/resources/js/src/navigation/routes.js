/**
 * Canonical app route paths for navigation, quick actions, and deep links.
 * Prefer importing ROUTES over string literals in nav-related code.
 */

export const ROUTES = Object.freeze({
    HOME: '/',
    HOLDINGS: '/holdings',
    WATCHLIST: '/watchlist',
    FUNDAMENTAL_INSIGHTS: '/fundamentals/insights',
    TRANSACTIONS: '/transactions',
    TRANSACTIONS_PENDING: '/transactions/pending',
    TRANSACTIONS_CLOSED: '/transactions/closed',
    CASH: '/cash',
    PORTFOLIO_HISTORICAL_HOLDINGS: '/portfolio/historical-holdings',
    PORTFOLIO_COMPARE: '/portfolio/compare',
    PERFORMANCE_TAX: '/portfolio/performance-tax',
    PORTFOLIO_SNAPSHOTS: '/portfolio/snapshots',
    CORPORATE_ACTION: '/corporate-action',
    CANDIDATES: '/candidates',
    EVALUATIONS: '/evaluations',
    EXPLORER: '/explorer',
    PATTERNS: '/patterns',
    INDICES: '/indices',
    CALENDAR: '/calendar',
    MARKET_DEPTH: '/market-depth',
    RECOMMENDATIONS: '/recommendations',
    REVIEW: '/review',
    REVIEW_REPORTS: '/review/reports',
    STRATEGY: '/strategy',
    STRATEGY_REGISTRY: '/strategy/registry',
    ARTIFACT_LIBRARY: '/artifact-library',
    BACKTESTS: '/backtests',
    SCREENERS: '/screeners',
    SCREENER_REGISTRY: '/screeners/registry',
    KNOWLEDGE_BOARD: '/knowledge-board',
    KNOWLEDGE_TAGS: '/knowledge-board/tags',
    KNOWLEDGE_WIKI: '/knowledge-board/wiki',
    SETTINGS: '/settings',
    SETTINGS_GLOBAL: '/settings/global',
    SETTINGS_PORTFOLIO: '/settings/portfolio',
    SETTINGS_ACCOUNT: '/settings/account',
    SETTINGS_ALERT_POLICIES: '/settings/alert-policies',
    SETTINGS_USERS: '/settings/users',
    SETTINGS_STOCKS: '/settings/stocks',
    SETTINGS_SYNC_LOGS: '/settings/sync-logs',
    SETTINGS_DATA_QUALITY: '/settings/data-quality',
    SETTINGS_INDICATORS: '/settings/indicators',
    SETTINGS_ADMIN_ALERTS: '/settings/admin-alerts',
    SETTINGS_AUDIT: '/settings/audit',
    SETTINGS_UNIVERSE_PRICE_SYNC: '/settings/universe-price-sync',
    SETTINGS_FUNDAMENTALS: '/settings/fundamentals',
    SETTINGS_ML_SCORING: '/settings/ml-scoring',
    SETTINGS_FORWARD_DATA: '/settings/forward-data',
    SETTINGS_VPS_HEALTH: '/settings/vps-health',
    SETTINGS_CHATGPT_SUPERVISOR: '/settings/chatgpt-supervisor',
    SETTINGS_SCREENER_REGISTRY: '/settings/screener-registry',
    SETTINGS_STRATEGY_REGISTRY: '/settings/strategy-registry',
    NOTIFICATION_HISTORY: '/notification-history',
    NOTIFICATION_SETTINGS: '/settings/notifications',
    PORTFOLIOS: '/portfolios',
    PROFILE: '/profile',
    DOCUMENTATION: '/documentation',
});

/**
 * @param {string} pathname
 * @param {string} route
 */
export function pathEquals(pathname, route) {
    if (route === ROUTES.HOME) {
        return pathname === '/' || pathname === '';
    }
    return pathname === route;
}

/**
 * @param {string} pathname
 * @param {string} route
 */
export function pathStartsWith(pathname, route) {
    if (route === ROUTES.HOME) {
        return pathEquals(pathname, route);
    }
    return pathname === route || pathname.startsWith(`${route}/`);
}

/**
 * @param {string} stockId
 */
export function holdingsPricesPath(stockId) {
    return `${ROUTES.HOLDINGS}/${stockId}/prices`;
}

/**
 * @param {string} screenerId
 */
export function screenerEditorPath(screenerId) {
    return `${ROUTES.SCREENERS}/${screenerId}`;
}

/**
 * @param {string|number} id
 */
export function backtestDetailPath(id) {
    return `${ROUTES.BACKTESTS}/${id}`;
}

/**
 * @param {string|number} id
 */
export function reviewReportDetailPath(id) {
    return `${ROUTES.REVIEW_REPORTS}/${id}`;
}
