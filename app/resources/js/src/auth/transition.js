import api from '../api';
import { getAuthSessionContext } from './sessionContext';

const KEY = 'stox_auth_transition_id';
const generationKey = () => `stox_auth_transition_generation_${getAuthSessionContext()}`;
const leaseKey = () => `stox_auth_transition_lease_${getAuthSessionContext()}`;
const commitKey = () => `stox_auth_transition_commit_${getAuthSessionContext()}`;

export function getAuthTransitionId() {
    let id = localStorage.getItem(KEY);
    if (!/^[a-f0-9]{64}$/.test(id || '')) {
        const bytes = new Uint8Array(32);
        crypto.getRandomValues(bytes);
        id = Array.from(bytes, (b) => b.toString(16).padStart(2, '0')).join('');
        localStorage.setItem(KEY, id);
    }
    return id;
}

export function getAuthSessionSelector() {
    const generation = localStorage.getItem(generationKey());
    let lease = null;
    try { lease = JSON.parse(localStorage.getItem(leaseKey()) || 'null'); } catch { lease = null; }
    const id = getAuthTransitionId();
    if (!/^[1-9][0-9]{0,18}$/.test(generation || '')) return null;
    if (!Number.isSafeInteger(lease?.expires) || !/^[a-f0-9]{64}$/.test(lease.signature || '')) return 'v2.invalid';
    return `v2.${id}.${lease.expires}.${lease.signature}.${generation}`;
}

export function isAuthTransitionLeaseExpired() {
    let lease = null;
    try { lease = JSON.parse(localStorage.getItem(leaseKey()) || 'null'); } catch { lease = null; }
    if (!localStorage.getItem(generationKey())) return false;
    return !Number.isSafeInteger(lease?.expires) || !/^[a-f0-9]{64}$/.test(lease.signature || '')
        || lease.expires <= Math.floor(Date.now() / 1000);
}

export async function beginAuthTransition({ authenticated = false } = {}) {
    const response = await api.post('/auth/transition', {
        transition_id: getAuthTransitionId(),
    }, {
        // Guest login/Google flows recover stale shared generations without
        // selecting an old session. Logout must select the authenticated,
        // role-local versioned cookie before advancing its generation.
        ...(authenticated ? {} : { skipAuthSessionSelector: true }),
        headers: { 'X-Stox-Auth-Context': getAuthSessionContext() },
    });
    noteAuthTransition(response.data);
    return response.data;
}

export function noteAuthTransition(transition) {
    const incoming = Number(transition?.transition_generation);
    const current = Number(localStorage.getItem(generationKey()) || 0);
    if (Number.isInteger(incoming) && incoming >= current) {
        localStorage.setItem(leaseKey(), JSON.stringify({ expires: Number(transition.transition_lease_expires), signature: transition.transition_lease_signature }));
        localStorage.setItem(generationKey(), String(incoming));
    }
}

export function isCurrentAuthTransition(transition) {
    return String(localStorage.getItem(generationKey()) || '') === String(transition?.transition_generation ?? '');
}

/** Notify same-browser tabs to revalidate only after a transition commits. */
export function publishAuthTransitionCommitted() {
    localStorage.setItem(commitKey(), `${Date.now()}-${crypto.randomUUID()}`);
}
