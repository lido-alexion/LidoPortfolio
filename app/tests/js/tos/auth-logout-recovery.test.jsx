import React from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import { AuthProvider, useAuth } from '../../../resources/js/src/context/AuthContext';
import api from '../../../resources/js/src/api';
import { resetCsrfCookie } from '../../../resources/js/src/auth/csrf';
import { clearDashboardCachesForUser } from '../../../resources/js/src/utils/dashboardCache';

vi.mock('../../../resources/js/src/api', () => ({ default: { get: vi.fn(), post: vi.fn() } }));
vi.mock('../../../resources/js/src/auth/csrf', () => ({ ensureCsrfCookie: vi.fn().mockResolvedValue(undefined), resetCsrfCookie: vi.fn() }));
vi.mock('../../../resources/js/src/utils/dashboardCache', () => ({ clearDashboardCachesForUser: vi.fn() }));

function AuthProbe() {
    const { user, logout, refreshUser, sessionExpired } = useAuth();
    const [result, setResult] = React.useState('');
    return (
        <div>
            <span data-testid="identity">{user?.email || 'signed out'}</span>
            <span data-testid="expired">{String(sessionExpired)}</span>
            <span data-testid="result">{result}</span>
            <button type="button" onClick={async () => {
                try {
                    await logout();
                    setResult('resolved');
                } catch {
                    setResult('rejected');
                }
            }}>Invoke logout</button>
            <button type="button" onClick={() => refreshUser()}>Refresh identity</button>
        </div>
    );
}

function renderProvider() {
    return render(<AuthProvider><AuthProbe /></AuthProvider>);
}

beforeEach(() => {
    cleanup();
    vi.clearAllMocks();
    localStorage.clear();
    api.get.mockResolvedValue({ data: { user: { id: 7, email: 'investor@example.test' } } });
api.post.mockImplementation((path, body) => path === '/auth/transition'
        ? Promise.resolve({ data: { transition_id: body.transition_id, transition_generation: 1, transition_lease_expires: 1999999999, transition_lease_signature: 'a'.repeat(64) } })
        : Promise.resolve({ status: 204 }));
});

it('clears local auth and user caches only after confirmed logout', async () => {
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Invoke logout' }));

    expect(await screen.findByText('resolved', { exact: true })).toBeVisible();
    expect(screen.getByTestId('identity')).toHaveTextContent('signed out');
    expect(api.post).toHaveBeenCalledTimes(2);
    expect(api.post.mock.calls[0][0]).toBe('/auth/transition');
    expect(api.post.mock.calls[1][0]).toBe('/auth/logout');
    expect(api.post.mock.calls[1][1]).toMatchObject({ transition_id: expect.any(String), transition_generation: 1 });
    expect(api.post.mock.calls[1][1]).toMatchObject({ transition_lease_expires: 1999999999, transition_lease_signature: 'a'.repeat(64) });
    expect(api.post.mock.calls[1][2]).toEqual({ skipErrorToast: true });
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(resetCsrfCookie).toHaveBeenCalledTimes(1);
    expect(clearDashboardCachesForUser).toHaveBeenCalledWith(7);
    expect(clearDashboardCachesForUser).toHaveBeenCalledTimes(1);
});

it('treats a definitive 401 as already unauthenticated and clears local auth', async () => {
    api.post.mockImplementation((path, body) => path === '/auth/transition'
        ? Promise.resolve({ data: { transition_id: body.transition_id, transition_generation: 1 } })
        : Promise.reject({ response: { status: 401 } }));
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Invoke logout' }));

    expect(await screen.findByText('resolved', { exact: true })).toBeVisible();
    expect(screen.getByTestId('identity')).toHaveTextContent('signed out');
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(resetCsrfCookie).toHaveBeenCalledTimes(1);
    expect(clearDashboardCachesForUser).toHaveBeenCalledWith(7);
    expect(clearDashboardCachesForUser).toHaveBeenCalledTimes(1);
});

it.each([
    ['503', { response: { status: 503 } }],
    ['403', { response: { status: 403 } }],
    ['unresolved 419', { response: { status: 419 } }],
    ['network failure', new Error('synthetic network failure')],
])('preserves auth state and propagates %s without an identity probe', async (_label, error) => {
    api.post.mockImplementation((path, body) => path === '/auth/transition'
        ? Promise.resolve({ data: { transition_id: body.transition_id, transition_generation: 1 } })
        : Promise.reject(error));
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Invoke logout' }));

    expect(await screen.findByText('rejected', { exact: true })).toBeVisible();
    expect(screen.getByTestId('identity')).toHaveTextContent('investor@example.test');
    expect(api.post).toHaveBeenCalledTimes(2);
    expect(api.get).toHaveBeenCalledTimes(1);
    expect(resetCsrfCookie).not.toHaveBeenCalled();
    expect(clearDashboardCachesForUser).not.toHaveBeenCalled();
});

it('keeps auth state until a pending logout is confirmed', async () => {
    let finishLogout;
    api.post.mockImplementation((path, body) => path === '/auth/transition'
        ? Promise.resolve({ data: { transition_id: body.transition_id, transition_generation: 1 } })
        : new Promise(resolve => { finishLogout = resolve; }));
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();

    fireEvent.click(screen.getByRole('button', { name: 'Invoke logout' }));
    expect(api.post).toHaveBeenCalledTimes(1);
    await waitFor(() => expect(api.post).toHaveBeenCalledTimes(2));
    expect(screen.getByTestId('identity')).toHaveTextContent('investor@example.test');
    expect(resetCsrfCookie).not.toHaveBeenCalled();
    expect(clearDashboardCachesForUser).not.toHaveBeenCalled();
    expect(screen.queryByText('resolved', { exact: true })).toBeNull();

    await act(async () => finishLogout({ status: 204 }));
    expect(await screen.findByText('resolved', { exact: true })).toBeVisible();
    expect(api.post).toHaveBeenCalledTimes(2);
    expect(screen.getByTestId('identity')).toHaveTextContent('signed out');
    expect(resetCsrfCookie).toHaveBeenCalledTimes(1);
    expect(clearDashboardCachesForUser).toHaveBeenCalledWith(7);
    expect(clearDashboardCachesForUser).toHaveBeenCalledTimes(1);
});

it('does not adopt another same-role principal during a background identity refresh', async () => {
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();
    api.get.mockResolvedValueOnce({ data: { user: { id: 8, email: 'different@example.test' } } });

    fireEvent.click(screen.getByRole('button', { name: 'Refresh identity' }));

    expect(await screen.findByTestId('identity')).toHaveTextContent('signed out');
    expect(screen.getByTestId('expired')).toHaveTextContent('true');
});

it('revalidates identity in another tab after a committed auth transition', async () => {
    renderProvider();
    expect(await screen.findByText('investor@example.test')).toBeVisible();
    api.get.mockResolvedValueOnce({ data: { user: { id: 8, email: 'different@example.test' } } });

    await act(async () => {
        window.dispatchEvent(new StorageEvent('storage', {
            key: 'stox_auth_transition_commit_investor',
            newValue: 'synthetic-commit',
        }));
    });

    expect(screen.getByTestId('identity')).toHaveTextContent('signed out');
    expect(screen.getByTestId('expired')).toHaveTextContent('true');
    expect(resetCsrfCookie).toHaveBeenCalled();
});
