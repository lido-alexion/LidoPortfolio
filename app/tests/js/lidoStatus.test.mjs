import assert from 'node:assert/strict';
import test from 'node:test';
import { currentLidoStatus, RequestSequence, scheduleLidoExpiry, withTimeout } from '../../resources/js/src/pages/lidoStatus.js';

const RELEASE = 'c8007328dd5429d2ee4a6d9fd667866baca5031c';
function status({ observed = 1000, serviceAt = observed, recState = 'healthy', lastSuccess = observed, release = RELEASE } = {}) {
    return { schema_version: 3, availability: 'available', observed_at: observed,
        evaluated_at: observed, valid_until: observed + 120, service_valid_until: serviceAt + 120,
        boot_valid_until: observed + 120, reconciliation_valid_until: observed + 450,
        last_success_valid_until: lastSuccess + 450, service_cycle_valid_until: Math.min(serviceAt + 120, observed + 450, lastSuccess + 450),
        snapshot: { observed_at: observed, errors: [],
            service: { state: 'active', observed_at: serviceAt, age_seconds: Math.trunc(observed - serviceAt), freshness: 'fresh', restart_count: 0 },
            boot: { state: 'healthy', observed_at: observed, age_seconds: 0, freshness: 'fresh', enabled: true },
            reconciliation: { state: recState, observed_at: observed, age_seconds: 0, freshness: 'fresh', last_success_at: lastSuccess, cycle_count: 2, version: release },
            supervisors: [] } };
}

test('fresh service-cycle evidence never infers process liveness', () => {
    const result = currentLidoStatus(status(), 1000_000);
    assert.equal(result.serviceCycle, 'healthy');
    assert.equal(result.processLiveness, 'unknown');
});

test('fresh failed reconciliation remains failed despite prior success', () => {
    assert.equal(currentLidoStatus(status({ recState: 'failed', lastSuccess: 900 }), 1000_000).serviceCycle, 'failed');
});

test('service and top-level freshness expire independently', () => {
    const expiredService = currentLidoStatus(status({ serviceAt: 800 }), 1000_000);
    assert.equal(expiredService.service, 'unknown');
    assert.equal(expiredService.serviceCycle, 'unknown');
    assert.equal(currentLidoStatus(status(), 1121_000).availability, 'unavailable');
});

test('exact release identity is required and absent observations are unavailable', () => {
    assert.equal(currentLidoStatus(status({ release: 'c8007328' }), 1000_000).releaseIdentity, 'unknown');
    assert.equal(currentLidoStatus(null, 1000_000).availability, 'unavailable');
});

test('a browser clock rollback before the API evaluation clears cached evidence', () => {
    assert.equal(currentLidoStatus(status(), 999_000, 1000).availability, 'unavailable');
});

test('source deadlines expire independently and remove raw snapshot evidence', () => {
    const result = currentLidoStatus(status(), 1121_000);
    assert.equal(result.availability, 'unavailable');
    const recStatus = status();
    recStatus.snapshot.reconciliation.observed_at = 600.25;
    recStatus.snapshot.reconciliation.age_seconds = 400;
    recStatus.snapshot.reconciliation.last_success_at = 600.25;
    recStatus.reconciliation_valid_until = 1050.25;
    recStatus.last_success_valid_until = 1050.25;
    const recExpired = currentLidoStatus(recStatus, 1051_000);
    assert.equal(recExpired.availability, 'available');
    assert.equal(recExpired.service, 'active');
    assert.equal(recExpired.reconciliation, 'unknown');
    assert.equal(recExpired.snapshot, null);
    assert.equal(recExpired.displaySnapshot.service.restart_count, 0);
    assert.equal(recExpired.displaySnapshot.reconciliation.version, null);
    assert.equal(recExpired.displaySnapshot.reconciliation.cycle_count, null);
    const serviceStatus = status({ serviceAt: 900 });
    const serviceExpired = currentLidoStatus(serviceStatus, 1021_000);
    assert.equal(serviceExpired.availability, 'available');
    assert.equal(serviceExpired.service, 'unknown');
    assert.equal(serviceExpired.snapshot, null);
});

test('timer schedules a render at the earliest cached deadline', () => {
    let delay = null; let callback = null; let cleared = false;
    const observed = Math.floor(Date.now() / 1000);
    const cleanup = scheduleLidoExpiry(status({ observed }), () => {}, {
        setTimeout(fn, milliseconds) { callback = fn; delay = milliseconds; return 9; },
        clearTimeout(id) { cleared = id === 9; },
    });
    assert.ok(delay > 0 && delay <= 120_001);
    assert.equal(typeof callback, 'function');
    cleanup(); assert.equal(cleared, true);
});

test('timer can be rescheduled after one deadline and skips already expired deadlines', () => {
    const observed = 10_000;
    const value = status({ observed });
    value.service_valid_until = observed + 10;
    let delay = null;
    scheduleLidoExpiry(value, () => {}, { setTimeout(_fn, ms) { delay = ms; return 1; }, clearTimeout() {} }, (observed + 10.001) * 1000);
    assert.ok(delay > 0 && delay <= 110_001);
});

test('expiry callback advances the page clock and schedules the next source deadline', () => {
    let nowMs = 1000_000;
    let callback;
    let delay;
    const timers = {
        setTimeout(fn, milliseconds) { callback = fn; delay = milliseconds; return 1; },
        clearTimeout() {},
    };
    const value = status({ observed: 1000 });
    value.service_valid_until = 1010;
    scheduleLidoExpiry(value, () => { nowMs += delay; }, timers, nowMs);
    assert.equal(delay, 10_001);
    callback();
    assert.equal(currentLidoStatus(value, nowMs).service, 'unknown');
    scheduleLidoExpiry(value, () => {}, timers, nowMs);
    assert.equal(delay, 110_000);
});

test('fractional timestamp boundaries retain subsecond precision', () => {
    const value = status({ observed: 1000.75, serviceAt: 999.25, lastSuccess: 1000.5 });
    value.snapshot.service.age_seconds = 1;
    const atDeadline = currentLidoStatus(value, 1120_749);
    assert.equal(atDeadline.availability, 'available');
    assert.equal(currentLidoStatus(value, 1120_751).availability, 'unavailable');
});

test('latest request gate prevents an older asynchronous response from winning', () => {
    const gate = new RequestSequence();
    const older = gate.next(); const newer = gate.next();
    assert.equal(gate.isCurrent(older), false);
    assert.equal(gate.isCurrent(newer), true);
});

test('initial delayed response is evaluated against receipt time and schedules from its deadlines', async () => {
    const sequence = new RequestSequence();
    const request = sequence.next();
    let browserNowMs = 900_000;
    let resolveResponse;
    const pending = new Promise((resolve) => { resolveResponse = resolve; });
    const responseStatus = status({ observed: 1000.25 });
    responseStatus.evaluated_at = 1000.75;
    const healthData = { evaluated_at: 1000.75, latest: { metrics: { lido_status: responseStatus } } };
    assert.equal(currentLidoStatus(responseStatus, browserNowMs).availability, 'unavailable');
    resolveResponse({ data: { data: healthData } });
    const response = await pending;
    browserNowMs = 1001_000; // Synthetic response latency advances the browser clock.
    const receiptMs = browserNowMs;
    const accepted = sequence.accept(request, response, receiptMs);
    assert.equal(accepted.data, healthData);
    assert.equal(currentLidoStatus(accepted.data.latest.metrics.lido_status, accepted.receivedAtMs, accepted.data.evaluated_at).availability, 'available');
    let scheduledDelay;
    scheduleLidoExpiry(responseStatus, () => {}, {
        setTimeout(_callback, delay) { scheduledDelay = delay; return 1; }, clearTimeout() {},
    }, receiptMs);
    assert.equal(scheduledDelay, 119_251);
    assert.equal(currentLidoStatus(responseStatus, responseStatus.valid_until * 1000 + 1).availability, 'unavailable');
});

test('each repeated delayed response advances receipt clock and expiry countdown', () => {
    const sequence = new RequestSequence();
    const first = sequence.accept(sequence.next(), { data: { data: { evaluated_at: 1000.5 } } }, 1001_000);
    assert.equal(first.receivedAtMs, 1001_000);

    const request = sequence.next();
    const secondStatus = status({ observed: 1060.5 });
    secondStatus.evaluated_at = 1060.75;
    const second = sequence.accept(request, { data: { data: { evaluated_at: 1060.75, latest: { metrics: { lido_status: secondStatus } } } } }, 1061_000);
    assert.equal(currentLidoStatus(second.data.latest.metrics.lido_status, second.receivedAtMs, second.data.evaluated_at).availability, 'available');
    let delay;
    scheduleLidoExpiry(secondStatus, () => {}, {
        setTimeout(_callback, value) { delay = value; return 2; }, clearTimeout() {},
    }, second.receivedAtMs);
    assert.equal(delay, 119_501);
});

test('out-of-order refresh responses cannot replace newer data or its receipt clock', () => {
    const sequence = new RequestSequence();
    const olderRequest = sequence.next();
    const newerRequest = sequence.next();
    const newerData = { evaluated_at: 2000.5, marker: 'newer' };
    const acceptedNewer = sequence.accept(newerRequest, { data: { data: newerData } }, 2001_000);
    const rejectedOlder = sequence.accept(olderRequest, { data: { data: { evaluated_at: 1900, marker: 'older' } } }, 2010_000);
    assert.equal(acceptedNewer.data, newerData);
    assert.equal(acceptedNewer.receivedAtMs, 2001_000);
    assert.equal(rejectedOlder, null);
});

test('request timeout clears a hung refresh so callers can mark the card unavailable', async () => {
    let fire;
    const timers = { setTimeout(callback) { fire = callback; return 1; }, clearTimeout() {} };
    const request = withTimeout(new Promise(() => {}), 8_000, timers);
    fire();
    await assert.rejects(request, /request_timeout/);
});
