import axios from 'axios';
import { trackOperationWork, optionalDiagnosticRequest, OPTIONAL_DIAGNOSTIC_TIMEOUT_MS } from './utils/operationRequests';
import { isLocalSellOpen, requireLocalSellRecovery, subscribeLocalSellActivity } from './utils/localSellActivity';
import { ensureCsrfCookie, getRequestCsrfToken, isPlainCsrfToken, resetCsrfCookie } from './auth/csrf';
import { getActivePortfolioId } from './portfolio/activePortfolioStorage';
import {
    isPortfolioNotFoundError,
    recoverStaleActivePortfolio,
} from './portfolio/portfolioRecovery';
import logger, { createRequestId } from './services/logger';
import { isBrowserOpenTelemetryRegistered } from './telemetry/otelBrowser';
import { getTraceparent } from './telemetry/lidoTelemetry';
import { showToast } from './toast';
import { appUrl } from './appBase';
import { getAuthSessionContext, getAuthSessionUserId, isCurrentAuthSessionUserId } from './auth/sessionContext';
import { getAuthSessionSelector } from './auth/transition';

const api = axios.create({
    headers: {
        Accept: 'application/json',
        'X-Requested-With': 'XMLHttpRequest',
    },
    withCredentials: true,
});

// Supplemental observations remain in memory while Sell owns the UI. The
// original failure still rejects immediately; reporting never replaces it.
const pendingFailureReports = [];
let flushingFailureReports = false;
const currentReportIdentity = report =>
    isCurrentAuthSessionUserId(report.identity.authSessionUserId)
    && report.identity.authSessionContext === getAuthSessionContext();
async function flushFailureReports() {
    if (flushingFailureReports || isLocalSellOpen()) return;
    flushingFailureReports = true;
    try {
        while (pendingFailureReports.length && !isLocalSellOpen()) {
            const report = pendingFailureReports.shift();
            // Never authenticate an earlier account's queued report as a new user.
            if (!currentReportIdentity(report)) continue;
            try {
                await sendFailureReport(report.payload, {
                    ...report.config, deferredFailureIdentity: report.identity,
                });
            } catch (error) {
                if (error?.localSellDeferred) {
                    pendingFailureReports.unshift(report);
                    break;
                }
                // Preserve the existing best-effort policy: no recursive report or
                // automatic retry of a POST with an ambiguous server outcome.
            }
        }
    } finally {
        flushingFailureReports = false;
        // Finish may have fired while a pre-dispatch cancellation was settling.
        if (pendingFailureReports.length && !isLocalSellOpen()) queueMicrotask(flushFailureReports);
    }
}
subscribeLocalSellActivity(active => { if (!active) void flushFailureReports(); });

function sendFailureReport(payload, config) {
    return optionalDiagnosticRequest(signal => api.post('/ops/api-failures', payload, {
        ...config, optionalFailureReport: true, signal, timeout: OPTIONAL_DIAGNOSTIC_TIMEOUT_MS,
    }));
}

function getCsrfToken() {
    return getRequestCsrfToken();
}

function shouldAttachProfileHeader(url, method) {
    if (!url) {
        return true;
    }
    const path = url.split('?')[0];
    const verb = (method || 'get').toLowerCase();
    if (path === '/portfolios' && (verb === 'get' || verb === 'post')) {
        return false;
    }
    return true;
}

api.interceptors.request.use((config) => {
    if (config.deferredFailureIdentity) {
        if (!currentReportIdentity({ identity: config.deferredFailureIdentity })) {
            throw new axios.CanceledError('Discarded diagnostic from a previous sign-in identity.');
        }
        // Recheck at dispatch, not just enqueue: history can enter Sell between
        // creating the Axios promise and running this interceptor.
        if (isLocalSellOpen()) {
            const deferred = new axios.CanceledError('Diagnostic deferred until Finish.');
            deferred.localSellDeferred = true;
            throw deferred;
        }
    }
    // A local Sell submission (including recovery/retry) must never be retargeted
    // by a portfolio or account switch between the click and Axios dispatch.
    if (config.expectedScope && (
        String(getAuthSessionUserId()) !== String(config.expectedScope.userId)
        || String(getActivePortfolioId()) !== String(config.expectedScope.portfolioId)
    )) {
        throw new axios.CanceledError('Transaction scope changed before dispatch.');
    }
    if (isLocalSellOpen() && (config.method || 'get').toLowerCase() === 'get') {
        throw new axios.CanceledError('Reads are paused during this sale. Finish the workflow to refresh.');
    }
    config.baseURL = appUrl('/api');
    config.headers['X-Stox-Auth-Context'] = getAuthSessionContext();
    // A transition advances from the currently selected session. Before the
    // first transition this remains the legacy cookie; later transitions use
    // the prior generation, then the client bootstraps CSRF on the new alias.
    const selector = config.skipAuthSessionSelector ? null : getAuthSessionSelector();
    if (selector) config.headers['X-Stox-Session-Selector'] = selector;

    const csrf = getCsrfToken();
    if (csrf) {
        if (isPlainCsrfToken()) {
            config.headers['X-CSRF-TOKEN'] = csrf;
        } else {
            config.headers['X-XSRF-TOKEN'] = csrf;
        }
    }

    const requestId = createRequestId();
    config.headers['X-Request-ID'] = requestId;
    const authSessionUserId = getAuthSessionUserId();
    config.headers['X-Stox-Auth-User'] = authSessionUserId ?? 'guest';
    if (isBrowserOpenTelemetryRegistered()) {
        // XHR setRequestHeader appends: let the SDK inject the actual client
        // span once, including on Axios retries or caller-supplied headers.
        config.headers.delete('traceparent');
        config.headers.delete('tracestate');
    } else {
        const traceparent = getTraceparent();
        if (traceparent) config.headers.traceparent = traceparent;
    }
    config.metadata = { requestId, authSessionUserId, authSessionContext: getAuthSessionContext() };

    const portfolioId = getActivePortfolioId();
    if (portfolioId && shouldAttachProfileHeader(config.url, config.method)) {
        config.headers['X-Profile-Id'] = portfolioId;
    }

    logger.debug('API request', {
        category: 'API',
        requestId,
        method: config.method,
        url: config.url,
    });

    // Earlier reads may finish independently of Sell. New reads are paused above;
    // their late failures cannot initiate GET recovery while Sell is open. Keep
    // writes tracked so an ambiguous financial operation cannot be submitted twice.
    if (!config.optionalFailureReport && (config.method || 'get').toLowerCase() !== 'get') config._finishOperationWork = trackOperationWork();
    return config;
});

export function getApiErrorMessage(error, fallback = 'Something went wrong. Please try again.') {
    const msg = resolveApiErrorMessage(error);
    if (msg && msg !== 'Something went wrong. Please try again.') {
        return msg;
    }
    const nested = error?.response?.data?.error?.message;
    if (typeof nested === 'string' && nested.trim()) {
        return nested.trim();
    }
    if (typeof error?.message === 'string' && error.message.trim()) {
        return error.message.trim();
    }
    return fallback;
}

function resolveApiErrorMessage(error) {
    const status = error?.response?.status;
    const data = error?.response?.data ?? {};
    let msg = null;

    if (data.error?.message) {
        msg = data.error.message;
    }

    const validationErrors = data.errors;
    if (validationErrors && typeof validationErrors === 'object') {
        const first = Object.values(validationErrors).flat().find(Boolean);
        if (first) {
            msg = first;
        }
    }

    if (!msg && Array.isArray(data.errors?.sync)) {
        msg = data.errors.sync[0];
    }

    if (!msg && data.message) {
        msg = data.message;
    }

    const trimmed = typeof msg === 'string' ? msg.trim() : '';
    const isGenericAuth = trimmed === '' || /^unauthor/i.test(trimmed);

    if (status === 403) {
        return isGenericAuth
            ? "You don't have permission to perform this action. Try signing out and back in if this seems wrong."
            : trimmed;
    }

    if (status === 404) {
        return trimmed || 'The requested item could not be found.';
    }

    if (status === 422 && trimmed) {
        return trimmed;
    }

    if (status === 405) {
        return 'This request could not be completed. Please reload the page and try again.';
    }

    if (status >= 500) {
        const requestId = error?.response?.data?.request_id
            || error?.response?.headers?.['x-request-id'];
        if (trimmed && trimmed !== 'Server Error') {
            return requestId ? `${trimmed} (request ${requestId})` : trimmed;
        }
        return requestId
            ? `Server error (request ${requestId}). Check server logs or run migrations.`
            : 'Server error. Check server logs or run migrations.';
    }

    return trimmed || 'Something went wrong. Please try again.';
}

api.interceptors.response.use(
    (response) => {
        response.config?._finishOperationWork?.();
        if (!isCurrentAuthSessionUserId(response.config?.metadata?.authSessionUserId)
            || response.config?.metadata?.authSessionContext !== getAuthSessionContext()) {
            return Promise.reject(new axios.CanceledError('Discarded response from a previous sign-in identity.'));
        }
        logger.debug('API response', {
            category: 'API',
            requestId: response.config?.metadata?.requestId,
            status: response.status,
            url: response.config?.url,
        });
        return response;
    },
    async (error) => {
        try {
            if (axios.isCancel(error)) return Promise.reject(error);
            // Optional delivery must not initiate CSRF/portfolio GET recovery,
            // change sale state, retry an ambiguous POST, or report recursively.
            if (error?.config?.optionalFailureReport) return Promise.reject(error);
            if (!isCurrentAuthSessionUserId(error?.config?.metadata?.authSessionUserId)
                || error?.config?.metadata?.authSessionContext !== getAuthSessionContext()) {
                return Promise.reject(new axios.CanceledError('Discarded response from a previous sign-in identity.'));
            }
            const requestId = error?.config?.metadata?.requestId;
            const status = error?.response?.status;
            const url = error?.config?.url || '';
            let stoxApiPath = null;
            try {
                const requestConfig = error?.config;
                const baseURL = requestConfig?.baseURL || appUrl('/api');
                const apiBase = new URL(baseURL, window.location.origin);
                // Axios joins leading-slash request paths to baseURL. Use the instance's
                // resolver here too; native URL resolution would discard the /api prefix.
                const resolvedRequestUrl = api.getUri({ ...requestConfig, baseURL });
                const requestUrl = new URL(resolvedRequestUrl, window.location.origin);
                const apiBasePath = apiBase.pathname.replace(/\/$/, '');
                if (requestUrl.origin === apiBase.origin
                    && (requestUrl.pathname === apiBasePath || requestUrl.pathname.startsWith(`${apiBasePath}/`))) {
                    stoxApiPath = `/api${requestUrl.pathname.slice(apiBasePath.length)}`;
                }
            } catch {
                // Malformed and non-URL requests are not StoX API observations.
            }
            const shouldReportFailure = Boolean(stoxApiPath)
                && ((status !== undefined && (status < 200 || status >= 300)) || !error?.response)
                && !url.includes('/ops/api-failures')
                && !url.includes('/auth/')
                && !error?.config?._apiFailureReported;

            if (shouldReportFailure) {
                const reportConfig = {
                    _apiFailureReported: true,
                    skipErrorToast: true,
                    headers: { 'X-StoX-Skip-Api-Failure-Reporting': '1' },
                };
                const payload = {
                    method: error?.config?.method || 'GET',
                    endpoint: stoxApiPath,
                    status: status || null,
                    message: typeof error?.message === 'string' ? error.message.slice(0, 500) : null,
                    request_id: requestId || null,
                };
                if (error?.config?.sellOperation) {
                    // An explicit financial submission retains its failure reporting.
                    void sendFailureReport(payload, reportConfig).catch(() => {});
                } else {
                    // Bound unsent supplemental reports just like browser diagnostics.
                    if (pendingFailureReports.length >= 20) pendingFailureReports.shift();
                    pendingFailureReports.push({ payload, config: reportConfig, identity: error.config.metadata });
                    void flushFailureReports();
                }
            }
            const isPublicAuthRoute = url.includes('/auth/login')
                || url.includes('/auth/me')
                || url.includes('/invites/')
                || url.includes('/reset-password/');

            // An earlier read may belong to another portfolio or report a missing
            // resource, neither of which revokes the active sale's portfolio.
            // Auth failures remain session-wide; explicit submission failures
            // retain their conservative recovery boundary.
            const requestPortfolioId = error?.config?.headers?.['X-Profile-Id'];
            const activePortfolioMissing = isPortfolioNotFoundError(error)
                && requestPortfolioId != null
                && String(requestPortfolioId) === String(getActivePortfolioId());
            if ((error?.config?.sellOperation || isLocalSellOpen())
                && ([401, 419].includes(status)
                    || (status === 404 && (error?.config?.sellOperation || activePortfolioMissing)))) {
                if (status === 419) resetCsrfCookie();
                requireLocalSellRecovery(status === 404 ? 'portfolio' : 'authentication');
                // Preserve the exact pending transaction. Verification does not
                // automatically retry or enter any GET-based recovery pipeline.
                if (status === 401) window.dispatchEvent(new CustomEvent('portfolio-unauthorized'));
                return Promise.reject(error);
            }

            if (
                isPortfolioNotFoundError(error)
                && !isLocalSellOpen()
                && error?.config
                && !error.config._portfolioRecoveryAttempted
                && shouldAttachProfileHeader(url, error.config.method)
            ) {
                error.config._portfolioRecoveryAttempted = true;
                const recovered = await recoverStaleActivePortfolio();
                if (recovered) {
                    return api.request(error.config);
                }
            }

            if (status === 401 && !isPublicAuthRoute) {
                window.dispatchEvent(new CustomEvent('portfolio-unauthorized'));
                return Promise.reject(error);
            }

            if (status === 419) {
                if (error?.config && !error.config._csrfRetried) {
                    error.config._csrfRetried = true;
                    resetCsrfCookie();
                    try {
                        await ensureCsrfCookie({ force: true });
                        return api.request(error.config);
                    } catch {
                        // Fall through to user-visible handling below.
                    }
                }

                const isAuthMutation = url.includes('/auth/login')
                    || url.includes('/auth/logout')
                    || url.includes('/invites/accept')
                    || url.includes('/reset-password/accept');

                resetCsrfCookie();
                if (!isAuthMutation) {
                    showToast('Security token error. Please try again.', 'warning');
                }
                return Promise.reject(error);
            }

            const msg = resolveApiErrorMessage(error);

            const skipErrorToast = Boolean(error?.config?.skipErrorToast);

            if (!isPublicAuthRoute && !skipErrorToast) {
                logger.error('API request failed', {
                    category: 'API',
                    requestId,
                    status,
                    api: url,
                    message: msg,
                });
                showToast(msg, 'danger');
            }

            return Promise.reject(error);
        } finally {
            // Keep the original lease until recovery/report scheduling finishes.
            error?.config?._finishOperationWork?.();
        }
    },
);

export default api;
