import React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, waitFor } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import api from '../../../resources/js/src/api';
import { ensureCsrfCookie } from '../../../resources/js/src/auth/csrf';
import LoginPage from '../../../resources/js/src/pages/LoginPage';

const { auth } = vi.hoisted(() => ({ auth: { login: vi.fn(), acceptGoogleLogin: vi.fn(), sessionExpired: false, consumeRedirectPath: vi.fn(() => null) } }));
let callback;

vi.mock('../../../resources/js/src/api', () => ({ default: { get: vi.fn(), post: vi.fn() }, getApiErrorMessage: (_error, fallback) => fallback }));
vi.mock('../../../resources/js/src/auth/csrf', () => ({ ensureCsrfCookie: vi.fn().mockResolvedValue(undefined) }));
vi.mock('../../../resources/js/src/context/AuthContext', () => ({ useAuth: () => auth }));

afterEach(() => {
    cleanup();
    vi.clearAllMocks();
    delete window.google;
});

it('discards a Google login response after the login page unmounts', async () => {
    let resolveLogin;
    api.post.mockResolvedValueOnce({ data: { transition_id: 'a'.repeat(64), transition_generation: 1 } })
        .mockResolvedValueOnce({ data: { enabled: true, client_id: 'fixture-client', nonce: 'nonce', challenge_id: 'c'.repeat(40), transition_id: 'a'.repeat(64), transition_generation: 1 } })
        .mockImplementationOnce(() => new Promise(resolve => { resolveLogin = resolve; }));
    api.get.mockResolvedValueOnce({ data: { enabled: true } });
    window.google = { accounts: { id: {
        initialize: options => { callback = options.callback; },
        renderButton: vi.fn(),
    } } };

    const view = render(<MemoryRouter><LoginPage /></MemoryRouter>);
    await waitFor(() => expect(callback).toBeTypeOf('function'));
    let pending;
    await act(async () => {
        pending = callback({ credential: 'fixture-token' });
        await Promise.resolve();
    });
    await waitFor(() => expect(resolveLogin).toBeTypeOf('function'));
    view.unmount();

    await act(async () => {
        resolveLogin({ data: { user: { id: 42 } } });
        await pending;
    });
    expect(auth.acceptGoogleLogin).not.toHaveBeenCalled();
    expect(ensureCsrfCookie).toHaveBeenCalledTimes(3);
});

it('does not let a pending Google bootstrap supersede an explicitly submitted native login', async () => {
    let releaseInitialCsrf;
    const initialCsrf = new Promise(resolve => { releaseInitialCsrf = resolve; });
    ensureCsrfCookie.mockImplementationOnce(() => initialCsrf);
    api.get.mockResolvedValueOnce({ data: { enabled: true } });
    auth.login.mockResolvedValueOnce({ id: 7 });

    const view = render(<MemoryRouter><LoginPage /></MemoryRouter>);
    await waitFor(() => expect(ensureCsrfCookie).toHaveBeenCalledTimes(1));
    fireEvent.change(view.getByLabelText('Email'), { target: { value: 'investor@example.test' } });
    fireEvent.change(view.getByLabelText('Password'), { target: { value: 'synthetic-password' } });
    fireEvent.click(view.getByRole('button', { name: 'Login' }));
    await waitFor(() => expect(auth.login).toHaveBeenCalledWith({
        email: 'investor@example.test', password: 'synthetic-password', remember: true,
    }));

    await act(async () => { releaseInitialCsrf(); await initialCsrf; });
    expect(api.post).not.toHaveBeenCalled();
});
