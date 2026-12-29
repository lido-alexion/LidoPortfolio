// Outstanding writes/session transitions which must settle before a sale opens.
// Ordinary earlier GETs may finish independently; Sell prevents new reads.
// Optional diagnostics are observed separately and never gate business work.
// Their callers must defer new application diagnostic dispatch while Sell is open.
// These counters describe client waits, never proof that server work stopped.
let outstanding = 0;
let diagnostics = 0;
export const outstandingDiagnosticWork = () => diagnostics;
const listeners = new Set();
export const outstandingOperationWork = () => outstanding;
export function subscribeOperationWork(listener) { listeners.add(listener); return () => listeners.delete(listener); }
export function trackOperationWork({ diagnostic = false } = {}) {
    if (diagnostic) {
        diagnostics += 1;
        let done = false;
        return () => { if (!done) { done = true; diagnostics -= 1; } };
    }
    outstanding += 1;
    listeners.forEach(listener => listener());
    let done = false;
    return () => {
        if (done) return;
        done = true;
        outstanding -= 1;
        listeners.forEach(listener => listener());
    };
}
export async function trackedApplicationFetch(...args) {
    const done = trackOperationWork();
    try { return await fetch(...args); } finally { done(); }
}

// Bound optional delivery even if a transport ignores abort. Aborting releases
// client resources; it does not undo an already dispatched server request.
export const OPTIONAL_DIAGNOSTIC_TIMEOUT_MS = 2000;
export async function optionalDiagnosticRequest(send) {
    const done = trackOperationWork({ diagnostic: true });
    const controller = new AbortController();
    let timer;
    try {
        const deadline = new Promise((_, reject) => {
            timer = setTimeout(() => {
                controller.abort();
                reject(new Error('Optional diagnostic delivery timed out.'));
            }, OPTIONAL_DIAGNOSTIC_TIMEOUT_MS);
        });
        return await Promise.race([send(controller.signal), deadline]);
    } finally {
        clearTimeout(timer);
        done();
    }
}
export function optionalDiagnosticFetch(url, options) {
    return optionalDiagnosticRequest(signal => fetch(url, { ...options, signal }));
}
