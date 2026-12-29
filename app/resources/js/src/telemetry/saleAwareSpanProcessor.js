import { BatchSpanProcessor } from '@opentelemetry/sdk-trace-base';
import { isLocalSellOpen, subscribeLocalSellActivity } from '../utils/localSellActivity';
import { trackOperationWork } from '../utils/operationRequests';

// Same bounded capacity as the SDK processor. Never acknowledge collector
// success for a deferred export: keep the spans before the batch processor.
export function saleAwareSpanProcessor(exporter) {
    const pending = new Map();
    const deferred = [];
    let dropped = 0;
    const batch = new BatchSpanProcessor({
        export(spans, callback) {
            const complete = result => {
                spans.forEach(span => { pending.get(span)?.(); pending.delete(span); });
                callback(result);
            };
            try { exporter.export(spans, complete); }
            catch (error) { complete({ code: 1, error }); }
        },
        shutdown: () => exporter.shutdown(),
    });
    const accept = span => {
        if (pending.size >= 2048) { dropped += 1; return; }
        pending.set(span, trackOperationWork({ diagnostic: true }));
        batch.onEnd(span);
    };
    const unsubscribe = subscribeLocalSellActivity(active => {
        if (active) return;
        deferred.splice(0).forEach(accept);
        if (dropped) {
            // Visible bounded-buffer loss, no fabricated export-success claim.
            console.warn(`Sale telemetry buffer capacity exceeded: ${dropped} spans could not be retained.`);
            dropped = 0;
        }
    });
    return {
        onStart: (span, context) => batch.onStart(span, context),
        onEnd(span) {
            if (!(span.spanContext().traceFlags & 1)) return;
            if (isLocalSellOpen()) {
                if (deferred.length < 2048) deferred.push(span);
                else dropped += 1;
                return;
            }
            accept(span);
        },
        forceFlush: () => isLocalSellOpen()
            ? Promise.reject(new Error('Telemetry is deferred until the sale workflow finishes.'))
            : batch.forceFlush(),
        shutdown: () => {
            if (isLocalSellOpen()) return Promise.reject(new Error('Telemetry is deferred until the sale workflow finishes.'));
            unsubscribe();
            return batch.shutdown();
        },
    };
}
