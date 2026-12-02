import { beforeEach, describe, expect, it, vi } from 'vitest';

vi.mock('../../../resources/js/src/api', () => ({ default: { post: vi.fn() } }));

import api from '../../../resources/js/src/api';
import { beginAuthTransition, getAuthSessionSelector, isAuthTransitionLeaseExpired, noteAuthTransition } from '../../../resources/js/src/auth/transition';

describe('auth namespace lease selectors', () => {
    beforeEach(() => {
        api.post.mockReset();
        localStorage.clear();
        sessionStorage.clear();
        window.history.replaceState({}, '', '/login');
    });

    it('stores independent role leases and keeps expired selectors fail-closed', () => {
        const now = Math.floor(Date.now() / 1000);
        noteAuthTransition({ transition_generation: 1, transition_lease_expires: now + 100, transition_lease_signature: 'a'.repeat(64) });
        const investorSelector = getAuthSessionSelector();
        expect(investorSelector).toBe(`v2.${localStorage.getItem('stox_auth_transition_id')}.${now + 100}.${'a'.repeat(64)}.1`);

        window.history.replaceState({}, '', '/login?auth_context=admin');
        noteAuthTransition({ transition_generation: 1, transition_lease_expires: now + 200, transition_lease_signature: 'b'.repeat(64) });
        expect(getAuthSessionSelector()).toBe(`v2.${localStorage.getItem('stox_auth_transition_id')}.${now + 200}.${'b'.repeat(64)}.1`);
        expect(localStorage.getItem('stox_auth_transition_lease_investor')).toContain('"signature":"' + 'a'.repeat(64) + '"');

        vi.useFakeTimers();
        vi.setSystemTime((now + 201) * 1000);
        expect(getAuthSessionSelector()).toContain(`.${now + 200}.`);
        expect(isAuthTransitionLeaseExpired()).toBe(true);
        vi.useRealTimers();
    });

    it('omits the cached selector while a guest establishes a recoverable generation', async () => {
        localStorage.setItem('stox_auth_transition_id', 'a'.repeat(64));
        localStorage.setItem('stox_auth_transition_generation_investor', '2');
        const expires = Math.floor(Date.now() / 1000) + 100;
        localStorage.setItem('stox_auth_transition_lease_investor', JSON.stringify({ expires, signature: 'b'.repeat(64) }));
        api.post.mockResolvedValueOnce({ data: { transition_id: 'a'.repeat(64), transition_generation: 3, transition_lease_expires: expires, transition_lease_signature: 'c'.repeat(64) } });
        await beginAuthTransition();
        expect(api.post.mock.calls[0][2].skipAuthSessionSelector).toBe(true);
        expect(getAuthSessionSelector()).toContain(`.${expires}.`);
        expect(getAuthSessionSelector()).toContain('.3');
    });

    it('selects the current role-local session when an authenticated user advances logout', async () => {
        localStorage.setItem('stox_auth_transition_id', 'a'.repeat(64));
        const expires = Math.floor(Date.now() / 1000) + 100;
        localStorage.setItem('stox_auth_transition_generation_investor', '2');
        localStorage.setItem('stox_auth_transition_lease_investor', JSON.stringify({ expires, signature: 'b'.repeat(64) }));
        api.post.mockResolvedValueOnce({ data: { transition_id: 'a'.repeat(64), transition_generation: 3, transition_lease_expires: expires, transition_lease_signature: 'c'.repeat(64) } });
        await beginAuthTransition({ authenticated: true });
        expect(api.post.mock.calls[0][2].skipAuthSessionSelector).toBeUndefined();
        expect(getAuthSessionSelector()).toContain('.3');
    });
});
