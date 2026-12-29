import { afterEach, expect, it, vi } from 'vitest';
import axios from 'axios';
vi.unmock('../../../resources/js/src/api');
const { default: api } = await vi.importActual('../../../resources/js/src/api');
import { setAuthSessionUserId } from '../../../resources/js/src/auth/sessionContext';
import { createLocalSellDraft, discardLocalSellDraft } from '../../../resources/js/src/utils/localSellActivity';
import { optionalDiagnosticFetch, OPTIONAL_DIAGNOSTIC_TIMEOUT_MS, outstandingOperationWork, outstandingDiagnosticWork } from '../../../resources/js/src/utils/operationRequests';
import * as csrf from '../../../resources/js/src/auth/csrf';

afterEach(() => { vi.useRealTimers(); vi.unstubAllGlobals(); vi.restoreAllMocks(); setAuthSessionUserId(null); });

it('admits Sell with a hung automatic POST, times it out, and delivers remaining reports only after Finish', async () => {
    vi.useFakeTimers(); setAuthSessionUserId(7);
    const previous = api.defaults.adapter;
    const reports = vi.fn().mockImplementationOnce(() => new Promise(() => {}))
        .mockImplementation(async config => ({ config, status: 202, data: {}, headers: {} }));
    api.defaults.adapter = reports;
    let id;
    try {
        for (const url of ['/holdings', '/stocks']) {
            await expect(api.get(url, { skipErrorToast: true, adapter: async config => {
                throw new axios.AxiosError('original failure', undefined, config, null, { status: 500, data: {}, headers: {}, config });
            } })).rejects.toMatchObject({ message: 'original failure' });
        }
        expect(reports).toHaveBeenCalledTimes(1);
        expect(outstandingOperationWork()).toBe(0);
        expect(outstandingDiagnosticWork()).toBe(1);
        id = createLocalSellDraft({}, 7, 1);
        expect(id).toBeTruthy();
        const read = vi.fn();
        await expect(api.get('/holdings', { adapter: read })).rejects.toMatchObject({ code: 'ERR_CANCELED' });
        expect(read).not.toHaveBeenCalled();
        await vi.advanceTimersByTimeAsync(OPTIONAL_DIAGNOSTIC_TIMEOUT_MS);
        expect(reports.mock.calls[0][0].signal.aborted).toBe(true);
        expect(outstandingDiagnosticWork()).toBe(0);
        expect(reports).toHaveBeenCalledTimes(1);
        discardLocalSellDraft(id);
        await vi.advanceTimersByTimeAsync(0);
        expect(reports).toHaveBeenCalledTimes(2);
        expect(JSON.parse(reports.mock.calls[1][0].data).endpoint).toBe('/api/stocks');
    } finally { discardLocalSellDraft(id); api.defaults.adapter = previous; }
});

it.each([401, 419, 404, 500])('a late automatic report failure (%s) cannot trigger GET recovery, retries or sale recovery', async status => {
    setAuthSessionUserId(7);
    const previous = api.defaults.adapter;
    let fail;
    const reports = vi.fn(config => new Promise((resolve, reject) => {
        fail = () => reject(new axios.AxiosError('diagnostic failed', undefined, config, null, { config, status, data: {}, headers: {} }));
    }));
    api.defaults.adapter = reports;
    const recovery = vi.fn();
    window.addEventListener('local-sell-recovery-required', recovery);
    const ensure = vi.spyOn(csrf, 'ensureCsrfCookie');
    let id;
    try {
        await expect(api.get('/holdings', { skipErrorToast: true, adapter: async config => {
            throw new axios.AxiosError('original', undefined, config);
        } })).rejects.toMatchObject({ message: 'original' });
        await vi.waitFor(() => expect(fail).toBeTypeOf('function'));
        id = createLocalSellDraft({}, 7, 1);
        expect(id).toBeTruthy();
        fail();
        await vi.waitFor(() => expect(outstandingDiagnosticWork()).toBe(0));
        expect(ensure).not.toHaveBeenCalled();
        expect(recovery).not.toHaveBeenCalled();
        expect(reports).toHaveBeenCalledTimes(1);
        expect(outstandingOperationWork()).toBe(0);
    } finally { discardLocalSellDraft(id); api.defaults.adapter = previous; window.removeEventListener('local-sell-recovery-required', recovery); }
});

it('bounds fetch diagnostics even when abort is ignored and tolerates a late rejection', async () => {
    vi.useFakeTimers();
    let rejectLate;
    const fetch = vi.fn(() => new Promise((resolve, reject) => { rejectLate = reject; }));
    vi.stubGlobal('fetch', fetch);
    const request = optionalDiagnosticFetch('/api/logs/frontend', { method: 'POST' });
    const rejected = expect(request).rejects.toThrow('timed out');
    const id = createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy();
    try {
        await vi.advanceTimersByTimeAsync(OPTIONAL_DIAGNOSTIC_TIMEOUT_MS);
        await rejected;
        expect(fetch.mock.calls[0][1].signal.aborted).toBe(true);
        expect(outstandingDiagnosticWork()).toBe(0);
        rejectLate(new Error('late network failure'));
        await vi.advanceTimersByTimeAsync(0);
        expect(outstandingDiagnosticWork()).toBe(0);
        expect(fetch).toHaveBeenCalledTimes(1);
    } finally { discardLocalSellDraft(id); }
});

it.each([200, 401, 419, 404, 500])('admits Sell during an earlier GET and prevents late %s from starting background recovery', async status => {
    setAuthSessionUserId(7);
    const previous = api.defaults.adapter;
    const dispatched = [];
    let settle;
    api.defaults.adapter = config => {
        dispatched.push(config.url);
        if (config.url !== '/holdings') return Promise.resolve({ config, status: 202, data: {}, headers: {} });
        return new Promise((resolve, reject) => { settle = () => {
            const response = { config, status, data: {}, headers: {} };
            if (status === 200) resolve(response);
            else reject(new axios.AxiosError('late read', undefined, config, null, response));
        }; });
    };
    const ensure = vi.spyOn(csrf, 'ensureCsrfCookie');
    let id;
    try {
        const read = api.get('/holdings', { skipErrorToast: true }).catch(error => error);
        await vi.waitFor(() => expect(settle).toBeTypeOf('function'));
        id = createLocalSellDraft({ stock: { id: 42 }, quantity: 4 }, 7, 1);
        expect(id).toBeTruthy();
        await expect(api.get('/settings')).rejects.toMatchObject({ code: 'ERR_CANCELED' });
        settle(); await read;
        expect(ensure).not.toHaveBeenCalled();
        expect(dispatched).toEqual(['/holdings']);
        discardLocalSellDraft(id);
        await vi.waitFor(() => expect(dispatched).toHaveLength(status === 200 ? 1 : 2));
        if (status !== 200) expect(dispatched[1]).toBe('/ops/api-failures');
    } finally { discardLocalSellDraft(id); api.defaults.adapter = previous; }
});
