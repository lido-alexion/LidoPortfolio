import React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, render, act } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import { BasicTracerProvider } from '@opentelemetry/sdk-trace-base';
import api from '../../../resources/js/src/api';
import { GuidedTourProvider } from '../../../resources/js/src/guidedTour/GuidedTourProvider';
import { createLocalSellDraft, discardLocalSellDraft, pauseForLocalSell } from '../../../resources/js/src/utils/localSellActivity';
import { outstandingOperationWork, outstandingDiagnosticWork, trackOperationWork } from '../../../resources/js/src/utils/operationRequests';
import { saleAwareSpanProcessor } from '../../../resources/js/src/telemetry/saleAwareSpanProcessor';
vi.mock('../../../resources/js/src/context/SidebarContext', () => ({ useSidebar: () => ({ openOverlay: vi.fn(), closeOverlay: vi.fn(), isLayoutMode: false }) }));
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

it('does not initialize guided-tour GET or welcome PUT on a resumed sale', async () => {
    const release = pauseForLocalSell('test');
    try {
        render(<MemoryRouter initialEntries={['/transactions?sell=test']}><GuidedTourProvider user={{ id: 7 }}><div>Sale</div></GuidedTourProvider></MemoryRouter>);
        await act(async () => {});
        expect(api.get).not.toHaveBeenCalled();
        expect(api.put).not.toHaveBeenCalled();
    } finally { release(); }
});

it('refuses navigation while earlier work is outstanding, then latches the pause synchronously', () => {
    const done = trackOperationWork();
    expect(createLocalSellDraft({}, 7, 1)).toBeNull();
    done(); done();
    expect(outstandingOperationWork()).toBe(0);
    const id = createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy();
    discardLocalSellDraft(id);
});

it('does not gate Sell on an in-flight collector, buffers new sale spans, and preserves their export', async () => {
    let complete;
    const batches = [];
    const exporter = { export: vi.fn((spans, callback) => { batches.push(spans); complete = callback; }), shutdown: vi.fn(async () => {}) };
    const processor = saleAwareSpanProcessor(exporter);
    const provider = new BasicTracerProvider({ spanProcessors: [processor] });
    const tracer = provider.getTracer('sale-boundary-test');
    tracer.startSpan('before sale').end();
    const flush = processor.forceFlush();
    await vi.waitFor(() => expect(exporter.export).toHaveBeenCalledTimes(1));
    expect(outstandingOperationWork()).toBe(0);
    expect(outstandingDiagnosticWork()).toBe(1);
    const id = createLocalSellDraft({}, 7, 1);
    expect(id).toBeTruthy();
    // A technical export dispatched before the click may still complete.
    // This proves fail-open availability, not strict export purity.
    complete({ code: 0 }); await flush;
    expect(outstandingDiagnosticWork()).toBe(0);
    const release = pauseForLocalSell(id);
    tracer.startSpan('during sale').end();
    await expect(processor.forceFlush()).rejects.toThrow('deferred');
    expect(exporter.export).toHaveBeenCalledTimes(1);
    release(); discardLocalSellDraft(id);
    await Promise.resolve();
    const resumed = processor.forceFlush();
    await vi.waitFor(() => expect(exporter.export).toHaveBeenCalledTimes(2));
    expect(batches[1].map(span => span.name)).toEqual(['during sale']);
    complete({ code: 0 }); await resumed;
    expect(outstandingOperationWork()).toBe(0);
    await provider.shutdown();
});
