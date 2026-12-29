import { afterEach, expect, it, vi } from 'vitest';

afterEach(() => {
    vi.useRealTimers(); vi.unstubAllGlobals(); vi.restoreAllMocks();
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT';
});

it('serializes application log writes and retains later items until Finish across delayed responses', async () => {
    vi.resetModules(); vi.useFakeTimers();
    document.cookie = 'XSRF-TOKEN=synthetic';
    vi.spyOn(console, 'warn').mockImplementation(() => {});
    let complete;
    const fetch = vi.fn().mockImplementationOnce(() => new Promise(resolve => { complete = resolve; }))
        .mockResolvedValue({ status: 202 });
    vi.stubGlobal('fetch', fetch);
    const { logger } = await import('../../../resources/js/src/services/logger');
    const activity = await import('../../../resources/js/src/utils/localSellActivity');
    const work = await import('../../../resources/js/src/utils/operationRequests');
    logger.warn('first'); logger.warn('second');
    await vi.advanceTimersByTimeAsync(300);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(work.outstandingOperationWork()).toBe(0);
    expect(work.outstandingDiagnosticWork()).toBe(1);
    const id = activity.createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy();
    logger.warn('third'); // another timer cannot start a parallel flush
    await vi.advanceTimersByTimeAsync(300);
    expect(fetch).toHaveBeenCalledTimes(1);
    const release = activity.pauseForLocalSell(id);
    logger.warn('fourth');
    const later = Array.from({ length: 18 }, (_, index) => `later-${index}`);
    later.forEach(message => logger.warn(message)); // fill new queue without evicting the accepted batch
    complete({ status: 202 });
    await vi.advanceTimersByTimeAsync(1000);
    expect(fetch).toHaveBeenCalledTimes(1);
    expect(work.outstandingOperationWork()).toBe(0);
    release(); activity.discardLocalSellDraft(id);
    await vi.advanceTimersByTimeAsync(301);
    expect(fetch.mock.calls.map(([, options]) => JSON.parse(options.body).message))
        .toEqual(['first', 'second', 'third', 'fourth', ...later]);
    for (const [, options] of fetch.mock.calls) expect(options.headers['X-XSRF-TOKEN']).toBe('synthetic');
});
