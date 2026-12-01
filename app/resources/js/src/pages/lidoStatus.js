const MAX_SNAPSHOT_AGE_SECONDS = 120;
const MAX_RECONCILIATION_AGE_SECONDS = 450;

function timestamp(value) {
    return typeof value === 'number' && Number.isFinite(value) ? value : null;
}

export function currentLidoStatus(status, nowMs = Date.now(), evaluatedAt = null) {
    const unavailable = { availability: 'unavailable', service: 'unknown', boot: 'unknown', reconciliation: 'unknown', serviceCycle: 'unknown', processLiveness: 'unknown', snapshot: null };
    if (!status || status.availability !== 'available' || status.schema_version !== 3 || !(status.snapshot || status.display_snapshot)) return unavailable;
    const now = nowMs / 1000;
    const evaluated = timestamp(status.evaluated_at) ?? timestamp(evaluatedAt);
    if (evaluated !== null && now < evaluated) return unavailable;
    const observed = timestamp(status.observed_at);
    const topUntil = timestamp(status.valid_until) ?? (observed === null ? null : observed + MAX_SNAPSHOT_AGE_SECONDS);
    if (observed === null || observed > now || now - observed > MAX_SNAPSHOT_AGE_SECONDS || topUntil === null || now > topUntil) return unavailable;
    const evidence = status.snapshot || status.display_snapshot;
    const { service = {}, boot = {}, reconciliation = {} } = evidence;
    const sourceFresh = (item, limit) => {
        const at = timestamp(item.observed_at);
        return at !== null && at <= observed && at <= now && now - at <= limit &&
            item.freshness === 'fresh' && Number.isInteger(item.age_seconds) && item.age_seconds === Math.trunc(observed - at);
    };
    const serviceFresh = sourceFresh(service, MAX_SNAPSHOT_AGE_SECONDS) && now <= (timestamp(status.service_valid_until) ?? (timestamp(service.observed_at) + MAX_SNAPSHOT_AGE_SECONDS));
    const bootFresh = sourceFresh(boot, MAX_SNAPSHOT_AGE_SECONDS) && now <= (timestamp(status.boot_valid_until) ?? (timestamp(boot.observed_at) + MAX_SNAPSHOT_AGE_SECONDS));
    const reconciliationFresh = sourceFresh(reconciliation, MAX_RECONCILIATION_AGE_SECONDS) && now <= (timestamp(status.reconciliation_valid_until) ?? (timestamp(reconciliation.observed_at) + MAX_RECONCILIATION_AGE_SECONDS));
    const serviceState = serviceFresh && ['active', 'inactive', 'failed'].includes(service.state) ? service.state : 'unknown';
    const bootState = bootFresh && ((boot.state === 'healthy' && boot.enabled === true) || (boot.state === 'inactive' && boot.enabled === false)) ? boot.state : 'unknown';
    const lastSuccess = timestamp(reconciliation.last_success_at);
    const lastSuccessFresh = reconciliationFresh && lastSuccess !== null && lastSuccess <= now && lastSuccess <= observed && lastSuccess <= reconciliation.observed_at && now - lastSuccess <= MAX_RECONCILIATION_AGE_SECONDS && now <= (timestamp(status.last_success_valid_until) ?? (lastSuccess + MAX_RECONCILIATION_AGE_SECONDS));
    let reconciliationState = reconciliationFresh && ['healthy', 'failed'].includes(reconciliation.state) ? reconciliation.state : 'unknown';
    if (reconciliationState === 'healthy' && !lastSuccessFresh) reconciliationState = 'unknown';
    const identityErrors = ['service_release_identity_unavailable', 'service_release_attestation_invalid', 'service_release_attestation_mismatch'];
    const releaseVerified = serviceState === 'active' && reconciliationFresh && reconciliation.version === 'c8007328dd5429d2ee4a6d9fd667866baca5031c' && !evidence.errors?.some((error) => identityErrors.includes(error));
    const restartValid = Number.isInteger(service.restart_count) && service.restart_count >= 0;
    const cycleValid = Number.isInteger(reconciliation.cycle_count) && reconciliation.cycle_count > 0;
    let serviceCycle = 'unknown';
    if (serviceState === 'inactive' || serviceState === 'failed') serviceCycle = serviceState;
    else if (serviceState === 'active' && reconciliationState === 'failed') serviceCycle = 'failed';
    else if (serviceState === 'active' && reconciliationState === 'healthy' && lastSuccessFresh && restartValid && cycleValid && releaseVerified) serviceCycle = 'healthy';
    const expired = !serviceFresh || !bootFresh || !reconciliationFresh || (status.last_success_fresh === true && !lastSuccessFresh);
    const displaySnapshot = structuredClone(evidence);
    for (const [section, fresh] of [['service', serviceFresh], ['boot', bootFresh], ['reconciliation', reconciliationFresh]]) {
        if (!fresh) {
            Object.assign(displaySnapshot[section], { state: 'unknown', observed_at: null, age_seconds: null, freshness: 'unknown' });
            if (section === 'service') displaySnapshot.service.restart_count = null;
            if (section === 'reconciliation') Object.assign(displaySnapshot.reconciliation, { last_success_at: null, cycle_count: null, version: null });
        }
    }
    if (!lastSuccessFresh) displaySnapshot.reconciliation.last_success_at = null;
    return { availability: 'available', service: serviceState, serviceFresh, boot: bootState,
        bootFresh, reconciliation: reconciliationState, reconciliationFresh, lastSuccessFresh,
        releaseIdentity: releaseVerified ? 'verified' : 'unknown', serviceCycle,
        processLiveness: 'unknown', snapshot: expired ? null : evidence, displaySnapshot,
        validUntil: Math.min(topUntil, timestamp(status.service_valid_until) ?? Infinity,
            timestamp(status.boot_valid_until) ?? Infinity, timestamp(status.reconciliation_valid_until) ?? Infinity,
            timestamp(status.last_success_valid_until) ?? Infinity) };
}

export function scheduleLidoExpiry(status, callback, timers = window, nowMs = Date.now()) {
    if (!status || status.availability !== 'available') return () => {};
    const deadlines = ['valid_until', 'service_valid_until', 'boot_valid_until', 'reconciliation_valid_until', 'last_success_valid_until']
        .map((key) => timestamp(status[key])).filter((value) => value !== null && value * 1000 > nowMs);
    if (!deadlines.length) return () => {};
    const delay = Math.max(0, Math.min(...deadlines) * 1000 - nowMs + 1);
    const id = timers.setTimeout(callback, Math.min(delay, 2_147_000_000));
    return () => timers.clearTimeout(id);
}

export class RequestSequence {
    value = 0;
    next() { this.value += 1; return this.value; }
    isCurrent(request) { return request === this.value; }
    accept(request, response, receivedAtMs) {
        if (!this.isCurrent(request)) return null;
        return { data: response?.data?.data ?? null, receivedAtMs };
    }
}

export function withTimeout(promise, milliseconds, timers = window) {
    return new Promise((resolve, reject) => {
        const id = timers.setTimeout(() => reject(new Error('request_timeout')), milliseconds);
        Promise.resolve(promise).then(resolve, reject).finally(() => timers.clearTimeout(id));
    });
}

export function formatLidoAge(value, nowMs = Date.now()) {
    const at = timestamp(value);
    if (at === null) return 'Unavailable';
    const age = Math.max(0, Math.floor(nowMs / 1000 - at));
    return age < 60 ? `${age}s ago` : `${Math.floor(age / 60)}m ago`;
}
