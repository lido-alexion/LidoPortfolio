import { afterEach, expect, it, vi } from 'vitest';
import axios from 'axios';
vi.unmock('../../../resources/js/src/api');
const { default: api } = await vi.importActual('../../../resources/js/src/api');
import { setAuthSessionUserId } from '../../../resources/js/src/auth/sessionContext';
import * as csrf from '../../../resources/js/src/auth/csrf';

afterEach(() => {
    setAuthSessionUserId(null);
    vi.restoreAllMocks();
});

it.each([401, 419])('does not run stale %s response recovery or retry after identity changes', async (status) => {
    setAuthSessionUserId(7);
    const resetCsrf = vi.spyOn(csrf, 'resetCsrfCookie');
    const unauthorized = vi.fn();
    window.addEventListener('portfolio-unauthorized', unauthorized);
    let attempts = 0;

    const request = api.get('/portfolio/stale-check', {
        adapter: async (config) => {
            attempts += 1;
            setAuthSessionUserId(8);
            throw new axios.AxiosError('stale response', undefined, config, null, {
                status,
                data: { message: 'expired session' },
                headers: {},
                config,
            });
        },
    });

    await expect(request).rejects.toMatchObject({ code: 'ERR_CANCELED' });
    expect(attempts).toBe(1);
    expect(resetCsrf).not.toHaveBeenCalled();
    expect(unauthorized).not.toHaveBeenCalled();
    window.removeEventListener('portfolio-unauthorized', unauthorized);
});

it.each(['portfolio', 'account'])('refuses to retarget a Sell POST after a synchronous %s switch', async (scope) => {
    setAuthSessionUserId(7);
    sessionStorage.setItem('portfolio_active_id', '1');
    const adapter = vi.fn();
    const request = api.post('/transactions', { type: 'sell', quantity: 1 }, {
        expectedScope: { userId: 7, portfolioId: 1 }, adapter,
    });
    if (scope === 'portfolio') sessionStorage.setItem('portfolio_active_id', '2');
    else setAuthSessionUserId(8);
    await expect(request).rejects.toMatchObject({ code: 'ERR_CANCELED' });
    expect(adapter).not.toHaveBeenCalled();
});

it('preserves normal identity, profile and CSRF headers on a scoped Sell submission', async () => {
    setAuthSessionUserId(7);
    sessionStorage.setItem('portfolio_active_id', '1');
    let sent;
    await api.post('/transactions', { type: 'sell', quantity: 1 }, {
        expectedScope: { userId: 7, portfolioId: 1 }, headers: { 'Idempotency-Key': 'scoped-retry-123456' },
        adapter: async (config) => { sent = config; return { config, status: 201, data: { data: { id: 1 } }, headers: {} }; },
    });
    expect(sent.headers['X-Profile-Id']).toBe('1');
    expect(sent.headers['X-Stox-Auth-User']).toBe('7');
    expect(sent.headers['X-CSRF-TOKEN']).toBe('test-csrf');
    expect(sent.headers['Idempotency-Key']).toBe('scoped-retry-123456');
});

it.each([401, 419, 404])('sale %s requires explicit recovery without bootstrap GET or transaction retry', async (status) => {
    const { pauseForLocalSell } = await import('../../../resources/js/src/utils/localSellActivity');
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    const release = pauseForLocalSell('recovery');
    const recovery = vi.fn();
    const ensure = vi.spyOn(csrf, 'ensureCsrfCookie');
    window.addEventListener('local-sell-recovery-required', recovery);
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    const reports = vi.fn(async config => ({ config, status: 202, data: {}, headers: {} }));
    api.defaults.adapter = reports;
    const adapter = vi.fn(async config => {
        throw new axios.AxiosError('requires recovery', undefined, config, null, { status, data: {}, headers: {}, config });
    });
    try {
        await expect(api.post('/transactions', { type: 'sell', notes: 'exact payload' }, {
            sellOperation: true, adapter,
        })).rejects.toMatchObject({ response: { status } });
        expect(adapter).toHaveBeenCalledTimes(1);
        expect(ensure).not.toHaveBeenCalled();
        expect(recovery).toHaveBeenCalledTimes(1);
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
        expect(reports).toHaveBeenCalledTimes(1);
        expect(reports.mock.calls[0][0].url).toBe('/ops/api-failures');
        const read = vi.fn();
        await expect(api.get('/guided-tour', { adapter: read })).rejects.toMatchObject({ code: 'ERR_CANCELED' });
        expect(read).not.toHaveBeenCalled();
    } finally { api.defaults.adapter = originalAdapter; release(); window.removeEventListener('local-sell-recovery-required', recovery); }
});

it.each(['/ops/api-failures', '/ops/browser-errors', '/logs/frontend', '/telemetry/route-view'])
('tracks %s as an application write rather than a collector export', async path => {
    const { outstandingOperationWork, outstandingDiagnosticWork } = await import('../../../resources/js/src/utils/operationRequests');
    const { createLocalSellDraft } = await import('../../../resources/js/src/utils/localSellActivity');
    let complete;
    const adapter = vi.fn(config => new Promise(resolve => {
        complete = () => resolve({ config, status: 202, data: {}, headers: {} });
    }));
    const request = api.post(path, { synthetic: true }, { adapter });
    await vi.waitFor(() => expect(adapter).toHaveBeenCalledTimes(1));
    try {
        expect(outstandingOperationWork()).toBe(1);
        expect(outstandingDiagnosticWork()).toBe(0);
        expect(createLocalSellDraft({}, 7, 1)).toBeNull();
    } finally { complete(); await request; }
    expect(outstandingOperationWork()).toBe(0);
});

it.each([500, null])('defers a late earlier GET failure (%s) through Sell and delivers it after Finish', async status => {
    const { pauseForLocalSell, createLocalSellDraft, discardLocalSellDraft } = await import('../../../resources/js/src/utils/localSellActivity');
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    let fail;
    const reports = vi.fn(async config => ({ config, status: 202, data: {}, headers: {} }));
    api.defaults.adapter = reports;
    const read = api.get('/holdings', { skipErrorToast: true, adapter: config => new Promise((resolve, reject) => {
        fail = () => reject(new axios.AxiosError('delayed failure', undefined, config, null,
            status ? { status, data: {}, headers: {}, config } : undefined));
    }) });
    const rejected = expect(read).rejects.toMatchObject({ message: 'delayed failure' });
    await vi.waitFor(() => expect(fail).toBeTypeOf('function'));
    const id = createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy();
    const release = pauseForLocalSell(id);
    try {
        fail(); await rejected;
        expect(outstandingOperationWork()).toBe(0);
        expect(reports).not.toHaveBeenCalled();
        release();
        await vi.waitFor(() => expect(reports).toHaveBeenCalledTimes(1));
        expect(reports.mock.calls[0][0].url).toBe('/ops/api-failures');
        expect(JSON.parse(reports.mock.calls[0][0].data)).toMatchObject({ endpoint: '/api/holdings', status });
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
    } finally { release(); discardLocalSellDraft(id); api.defaults.adapter = originalAdapter; }
});

it('pauses a deferred Axios batch again on history entry and never sends it under a different identity', async () => {
    const { pauseForLocalSell } = await import('../../../resources/js/src/utils/localSellActivity');
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    const failures = [];
    const reads = ['/holdings', '/stocks'].map(url => {
        const read = api.get(url, { skipErrorToast: true, adapter: config => new Promise((resolve, reject) => {
            failures.push(() => reject(new axios.AxiosError('failure', undefined, config, null, { status: 500, data: {}, headers: {}, config })));
        }) });
        return expect(read).rejects.toMatchObject({ message: 'failure' });
    });
    await vi.waitFor(() => expect(failures).toHaveLength(2));
    let complete;
    api.defaults.adapter = vi.fn(config => new Promise(resolve => {
        complete = () => resolve({ config, status: 202, data: {}, headers: {} });
    }));
    const reports = api.defaults.adapter;
    const release = pauseForLocalSell('first');
    let releaseAgain = () => {};
    try {
        failures.forEach(fail => fail()); await Promise.all(reads);
        expect(reports).not.toHaveBeenCalled();
        release();
        await vi.waitFor(() => expect(reports).toHaveBeenCalledTimes(1));
        expect(outstandingOperationWork()).toBe(0);
        releaseAgain = pauseForLocalSell('second');
        complete();
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
        expect(reports).toHaveBeenCalledTimes(1);
        setAuthSessionUserId(8);
        releaseAgain();
        await new Promise(resolve => setTimeout(resolve, 0));
        expect(reports).toHaveBeenCalledTimes(1);
    } finally { release(); releaseAgain(); api.defaults.adapter = originalAdapter; }
});

it('rechecks Sell at Axios diagnostic dispatch and retains a report cancelled before the adapter', async () => {
    const { pauseForLocalSell } = await import('../../../resources/js/src/utils/localSellActivity');
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    const reports = vi.fn(async config => ({ config, status: 202, data: {}, headers: {} }));
    api.defaults.adapter = reports;
    let release = () => {};
    const interceptor = api.interceptors.request.use(config => {
        if (config.deferredFailureIdentity) release = pauseForLocalSell('dispatch-race');
        return config;
    });
    try {
        await expect(api.get('/holdings', { skipErrorToast: true, adapter: async config => {
            throw new axios.AxiosError('failure', undefined, config, null, { status: 500, data: {}, headers: {}, config });
        } })).rejects.toMatchObject({ message: 'failure' });
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
        expect(reports).not.toHaveBeenCalled();
        api.interceptors.request.eject(interceptor);
        release();
        await vi.waitFor(() => expect(reports).toHaveBeenCalledTimes(1));
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
    } finally { api.interceptors.request.eject(interceptor); release(); api.defaults.adapter = originalAdapter; }
});

it('does not wait for diagnostic transport or replace the original GET error', async () => {
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    let rejectReport;
    const reports = vi.fn(config => new Promise((resolve, reject) => {
        rejectReport = () => reject(new axios.AxiosError('report transport failed', undefined, config));
    }));
    api.defaults.adapter = reports;
    try {
        await expect(api.get('/holdings', { skipErrorToast: true, adapter: async config => {
            throw new axios.AxiosError('original error', undefined, config, null, { status: 500, data: {}, headers: {}, config });
        } })).rejects.toMatchObject({ message: 'original error' });
        await vi.waitFor(() => expect(reports).toHaveBeenCalledTimes(1));
        // Originating failure has already reached the caller despite this hold.
        expect(outstandingOperationWork()).toBe(0);
        rejectReport();
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
        expect(reports).toHaveBeenCalledTimes(1);
    } finally { api.defaults.adapter = originalAdapter; }
});

it('resumes a pre-dispatch deferred report if Finish fires before cancellation settles', async () => {
    const { pauseForLocalSell } = await import('../../../resources/js/src/utils/localSellActivity');
    const { outstandingOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    setAuthSessionUserId(7);
    const originalAdapter = api.defaults.adapter;
    const reports = vi.fn(async config => ({ config, status: 202, data: {}, headers: {} }));
    api.defaults.adapter = reports;
    let release = () => {};
    const interceptor = api.interceptors.request.use(config => {
        if (config.deferredFailureIdentity) {
            api.interceptors.request.eject(interceptor);
            release = pauseForLocalSell('brief-history-entry');
        }
        return config;
    });
    const responseInterceptor = api.interceptors.response.use(undefined, error => {
        if (error.localSellDeferred) release();
        return Promise.reject(error);
    });
    try {
        await expect(api.get('/holdings', { skipErrorToast: true, adapter: async config => {
            throw new axios.AxiosError('failure', undefined, config, null, { status: 500, data: {}, headers: {}, config });
        } })).rejects.toMatchObject({ message: 'failure' });
        await vi.waitFor(() => expect(reports).toHaveBeenCalledTimes(1));
        await vi.waitFor(() => expect(outstandingOperationWork()).toBe(0));
    } finally {
        api.interceptors.request.eject(interceptor);
        api.interceptors.response.eject(responseInterceptor);
        release(); api.defaults.adapter = originalAdapter;
    }
});

it.each([
    [404, 'Resource not found.', '1', '1', null],
    [404, 'Resource not found.', '1', '2', null],
    [404, 'Portfolio not found.', '1', '2', null],
    [404, 'Portfolio not found.', null, '2', null],
    [404, 'Portfolio not found.', '2', '2', 'portfolio'],
    [401, 'Unauthenticated.', '1', '2', 'authentication'],
    [419, 'CSRF token mismatch.', '1', '2', 'authentication'],
])('late %s (%s), requested portfolio %s, active %s: recovery %s', async (status, message, requested, active, reason) => {
    const { createLocalSellDraft, discardLocalSellDraft } = await import('../../../resources/js/src/utils/localSellActivity');
    const { registerPortfolioRecovery } = await import('../../../resources/js/src/portfolio/portfolioRecovery');
    setAuthSessionUserId(7);
    if (requested) sessionStorage.setItem('portfolio_active_id', requested);
    else sessionStorage.removeItem('portfolio_active_id');
    const previous = api.defaults.adapter;
    const dispatched = [];
    let fail;
    api.defaults.adapter = config => {
        dispatched.push(config.url);
        if (config.url !== '/v1/protections') return Promise.resolve({ config, status: 202, data: {}, headers: {} });
        expect(config.headers['X-Profile-Id'] ?? null).toBe(requested);
        return new Promise((resolve, reject) => {
            fail = () => reject(new axios.AxiosError('late read', undefined, config, null, {
                config, status, data: { message }, headers: {},
            }));
        });
    };
    const recoverPortfolio = vi.fn();
    registerPortfolioRecovery(recoverPortfolio);
    const ensure = vi.spyOn(csrf, 'ensureCsrfCookie');
    const reset = vi.spyOn(csrf, 'resetCsrfCookie');
    const recovery = vi.fn();
    const unauthorized = vi.fn();
    window.addEventListener('local-sell-recovery-required', recovery);
    window.addEventListener('portfolio-unauthorized', unauthorized);
    let id;
    try {
        const read = api.get('/v1/protections', { skipErrorToast: true });
        const rejected = expect(read).rejects.toMatchObject({ response: { status } });
        await vi.waitFor(() => expect(fail).toBeTypeOf('function'));
        sessionStorage.setItem('portfolio_active_id', active);
        id = createLocalSellDraft({ quantity: 4 }, 7, active);
        expect(id).toBeTruthy();
        fail(); await rejected;
        expect(recovery).toHaveBeenCalledTimes(reason ? 1 : 0);
        if (reason) expect(recovery.mock.calls[0][0].detail.reason).toBe(reason);
        expect(unauthorized).toHaveBeenCalledTimes(status === 401 ? 1 : 0);
        expect(reset).toHaveBeenCalledTimes(status === 419 ? 1 : 0);
        expect(ensure).not.toHaveBeenCalled();
        expect(recoverPortfolio).not.toHaveBeenCalled();
        expect(dispatched).toEqual(['/v1/protections']);
        discardLocalSellDraft(id);
        await vi.waitFor(() => expect(dispatched).toEqual(['/v1/protections', '/ops/api-failures']));
    } finally {
        discardLocalSellDraft(id); api.defaults.adapter = previous;
        registerPortfolioRecovery(null);
        window.removeEventListener('local-sell-recovery-required', recovery);
        window.removeEventListener('portfolio-unauthorized', unauthorized);
    }
});
