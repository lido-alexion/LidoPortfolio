import { afterEach, expect, it, vi } from 'vitest';
import axios from 'axios';
vi.unmock('../../../resources/js/src/auth/csrf');
import { ensureCsrfCookie, resetCsrfCookie } from '../../../resources/js/src/auth/csrf';
import { createLocalSellDraft, discardLocalSellDraft, pauseForLocalSell } from '../../../resources/js/src/utils/localSellActivity';
import { outstandingOperationWork } from '../../../resources/js/src/utils/operationRequests';
afterEach(() => { resetCsrfCookie(); vi.restoreAllMocks(); });
it('does not clear cookies or issue CSRF GETs while a sale needs explicit recovery', async () => {
    const get = vi.spyOn(axios, 'get');
    const release = pauseForLocalSell('csrf-boundary');
    const before = document.cookie;
    try {
        await expect(ensureCsrfCookie({ force: true })).rejects.toThrow('Finish the sale workflow');
        expect(document.cookie).toBe(before);
        expect(get).not.toHaveBeenCalled();
        expect(outstandingOperationWork()).toBe(0);
    } finally { release(); }
});
it('holds Sell until the entire existing CSRF bootstrap sequence settles', async () => {
    let resolve;
    vi.spyOn(axios, 'get').mockImplementationOnce(() => new Promise(done => { resolve = done; }))
        .mockResolvedValueOnce({ data: { token: 'new-plain-token' } });
    const request = ensureCsrfCookie();
    expect(outstandingOperationWork()).toBe(1);
    expect(createLocalSellDraft({}, 7, 1)).toBeNull();
    resolve({}); await request;
    expect(outstandingOperationWork()).toBe(0);
    const id = createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy(); discardLocalSellDraft(id);
});
