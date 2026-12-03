import React from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import api from '../../../resources/js/src/api';
import { ensureCsrfCookie } from '../../../resources/js/src/auth/csrf';
import GoogleIdentitySettings from '../../../resources/js/src/components/GoogleIdentitySettings';

vi.mock('../../../resources/js/src/api', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }));
vi.mock('../../../resources/js/src/auth/csrf', () => ({ ensureCsrfCookie: vi.fn().mockResolvedValue(undefined) }));

beforeEach(() => {
    cleanup(); vi.clearAllMocks();
    document.querySelectorAll('script[data-google-identity]').forEach(script => script.remove());
    delete window.google;
    api.get.mockImplementation(path => Promise.resolve({ data: path.endsWith('/config') ? { enabled: true } : { linked: false, email: null } }));
});

it('hides all controls while Google sign-in is disabled', async () => {
    api.get.mockImplementation(path => Promise.resolve({ data: path.endsWith('/config') ? { enabled: false } : { linked: false } }));
    render(<GoogleIdentitySettings />);
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.queryByRole('region', { name: 'Google sign-in settings' })).not.toBeInTheDocument();
    expect(document.querySelector('script[data-google-identity]')).toBeNull();
});

it('reveals password verification, explains the disabled reason, then clears password after successful verification', async () => {
    api.post.mockResolvedValue({ data: { authorization: 'a'.repeat(64) } });
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    const verify = screen.getByRole('button', { name: 'Verify' });
    expect(verify).toBeDisabled();
    expect(verify.parentElement).toHaveAttribute('aria-describedby', 'google-identity-action-tooltip-text');
    expect(screen.getByRole('tooltip')).toHaveTextContent('at least 8 characters');
    expect(screen.getByRole('tooltip')).toBeVisible();
    const field = screen.getByLabelText('Confirm your StoX password');
    fireEvent.change(field, { target: { value: '1234567' } });
    expect(verify).toBeDisabled();
    expect(screen.getByRole('tooltip')).toHaveTextContent('at least 8 characters');
    fireEvent.change(field, { target: { value: '!@#$%^&*' } });
    expect(verify).toBeEnabled();
    fireEvent.click(verify);
    await screen.findByText('Password verified. Continue with Google to finish linking.');
    expect(screen.queryByLabelText('Confirm your StoX password')).not.toBeInTheDocument();
    expect(api.post).toHaveBeenCalledWith('/auth/google/link/verify', { password: '!@#$%^&*' }, { skipErrorToast: true });
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/link', expect.objectContaining({ password: expect.anything() }));
});

it('cancels pending authorization and ignores a stale Google callback', async () => {
    let callback;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    api.post.mockImplementation(path => Promise.resolve({ data: path.endsWith('/verify') ? { authorization: 'a'.repeat(64) } : { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce', enabled: true } }));
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'synthetic-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    fireEvent.click(screen.getByRole('button', { name: 'Cancel Linking' }));
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/auth/google/link/authorization', { data: { link_authorization: 'a'.repeat(64), challenge_id: 'challenge' }, skipErrorToast: true }));
    await callback({ credential: 'stale-credential' });
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/link', expect.anything());
    expect(screen.getByRole('button', { name: 'Link with Google' })).toBeVisible();
});

it('cancellation during a pending callback CSRF refresh prevents the link request', async () => {
    let callback;
    let finishCsrf;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    api.post.mockImplementation(path => Promise.resolve({ data: path.endsWith('/verify')
        ? { authorization: 'c'.repeat(64) }
        : { challenge_id: 'fresh-challenge', client_id: 'client', nonce: 'nonce', enabled: true } }));
    ensureCsrfCookie.mockImplementationOnce(() => Promise.resolve())
        .mockImplementationOnce(() => Promise.resolve())
        .mockImplementationOnce(() => new Promise(resolve => { finishCsrf = resolve; }))
        .mockImplementation(() => Promise.resolve());
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'synthetic-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    const pendingCallback = callback({ credential: 'synthetic-provider-token' });
    await waitFor(() => expect(finishCsrf).toBeDefined());
    fireEvent.click(screen.getByRole('button', { name: 'Cancel Linking' }));
    finishCsrf();
    await pendingCallback;
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/link', expect.anything(), expect.anything());
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/auth/google/link/authorization', { data: { link_authorization: 'c'.repeat(64), challenge_id: 'fresh-challenge' }, skipErrorToast: true }));
    expect(await screen.findByRole('button', { name: 'Link with Google' })).toBeVisible();
});

it('shows wrong password inline without creating a toast and preserves Google errors inline for retry', async () => {
    let callback;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    api.post.mockImplementation(path => {
        if (path.endsWith('/verify')) return Promise.reject({ response: { status: 422, data: { message: 'Password does not match the current account.' } } });
        if (path.endsWith('/challenge')) return Promise.resolve({ data: { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce', enabled: true } });
        return Promise.reject({ response: { status: 422, data: { message: 'The verified Google email must match this StoX account.' } } });
    });
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'wrong-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    const alert = await screen.findByRole('alert');
    expect(alert).toHaveTextContent('Password does not match');
    expect(screen.getByLabelText('Confirm your StoX password')).toHaveClass('is-invalid');
    expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument();
    api.post.mockImplementation(path => {
        if (path.endsWith('/verify')) return Promise.resolve({ data: { authorization: 'b'.repeat(64) } });
        if (path.endsWith('/challenge')) return Promise.resolve({ data: { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce' } });
        return Promise.reject({ response: { status: 422, data: { message: 'The verified Google email must match this StoX account.' } } });
    });
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'correct-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    await callback({ credential: 'synthetic-google-credential' });
    await waitFor(() => expect(screen.getByRole('status')).toHaveTextContent('verified Google email must match'));
    expect(screen.queryByRole('button', { name: 'Connect with Google' })).not.toBeInTheDocument();
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/google/challenge', { link_authorization: 'b'.repeat(64) }, { skipErrorToast: true }));
    expect(screen.queryByLabelText('Confirm your StoX password')).not.toBeInTheDocument();
});

it('gates unlink on a nonempty password and displays a green linked check', async () => {
    api.get.mockImplementation(path => Promise.resolve({ data: path.endsWith('/config') ? { enabled: true } : { linked: true, email: 'linked@example.test' } }));
    api.delete.mockRejectedValue({ response: { status: 422, data: { message: 'Current password is incorrect.' } } });
    render(<GoogleIdentitySettings />);
    const linkedIndicator = await screen.findByLabelText('Linked');
    expect(linkedIndicator).toHaveClass('google-identity-linked-indicator');
    expect(linkedIndicator.querySelector('svg path')).toHaveAttribute('d', 'm3.25 8.1 3.05 3.05 6.45-6.45');
    const unlink = screen.getByRole('button', { name: 'Unlink Google' });
    expect(unlink).toBeDisabled();
    expect(unlink.parentElement).toHaveAttribute('aria-describedby', 'google-identity-action-tooltip-text');
    expect(screen.getByRole('tooltip')).toHaveTextContent('at least 8 characters');
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: '1234567' } });
    expect(unlink).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: '!@#$%^&*' } });
    expect(unlink).toBeEnabled();
    fireEvent.click(unlink);
    expect(await screen.findByRole('alert')).toHaveTextContent('Current password is incorrect.');
    expect(screen.getByLabelText('Confirm your StoX password')).toHaveClass('is-invalid');
    expect(screen.queryByRole('status')).not.toBeInTheDocument();
});

it('invalidates an in-flight password verification when the displayed password changes', async () => {
    let resolveVerification;
    api.post.mockImplementation(path => path.endsWith('/verify')
        ? new Promise(resolve => { resolveVerification = resolve; })
        : Promise.resolve({ data: { challenge_id: 'unexpected', client_id: 'client', nonce: 'nonce' } }));
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    const field = screen.getByLabelText('Confirm your StoX password');
    fireEvent.change(field, { target: { value: 'valid-old-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await waitFor(() => expect(resolveVerification).toBeDefined());
    fireEvent.change(field, { target: { value: 'new-wrong-password' } });
    expect(screen.getByRole('button', { name: 'Verify' })).toBeDisabled();
    resolveVerification({ data: { authorization: 'z'.repeat(64) } });
    await waitFor(() => expect(api.delete).toHaveBeenCalledWith('/auth/google/link/authorization', {
        data: { link_authorization: 'z'.repeat(64) }, skipErrorToast: true,
    }));
    await waitFor(() => expect(screen.getByRole('button', { name: 'Verify' })).toBeEnabled());
    expect(screen.getByLabelText('Confirm your StoX password')).toHaveValue('new-wrong-password');
    expect(screen.queryByText('Password verified. Continue with Google to finish linking.')).not.toBeInTheDocument();
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/challenge', expect.anything(), expect.anything());
    api.post.mockRejectedValueOnce({ response: { status: 422, data: { message: 'Password does not match the current account.' } } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('Password does not match');
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/challenge', expect.anything(), expect.anything());
});

it('keeps retryable provider failures on the single GIS control with a fresh challenge', async () => {
    let callback;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    let challenges = 0;
    api.post.mockImplementation(path => {
        if (path.endsWith('/verify')) return Promise.resolve({ data: { authorization: 'd'.repeat(64) } });
        if (path.endsWith('/challenge')) return Promise.resolve({ data: { challenge_id: `challenge-${++challenges}`, client_id: 'client', nonce: `nonce-${challenges}` } });
        return Promise.reject({ response: { status: 503, data: { message: 'Google linking is temporarily unavailable.' } } });
    });
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'correct-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    await callback({ credential: 'synthetic-provider-token' });
    await waitFor(() => expect(challenges).toBe(2));
    expect(screen.getByRole('button', { name: 'Cancel Linking' })).toBeVisible();
    expect(screen.queryByLabelText('Confirm your StoX password')).not.toBeInTheDocument();
    expect(screen.queryByRole('button', { name: 'Connect with Google' })).not.toBeInTheDocument();
    expect(api.post).toHaveBeenCalledWith('/auth/google/challenge', { link_authorization: 'd'.repeat(64) }, { skipErrorToast: true });
});

it('removes a consumed GIS control until the fresh retry challenge is ready', async () => {
    let callback;
    let resolveRetryChallenge;
    let challenges = 0;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    api.post.mockImplementation(path => {
        if (path.endsWith('/verify')) return Promise.resolve({ data: { authorization: 'f'.repeat(64) } });
        if (path.endsWith('/challenge')) {
            challenges += 1;
            if (challenges === 1) return Promise.resolve({ data: { challenge_id: 'consumed', client_id: 'client', nonce: 'nonce-1' } });
            return new Promise(resolve => { resolveRetryChallenge = resolve; });
        }
        if (path.endsWith('/link')) return Promise.reject({ response: { status: 422, data: { message: 'The verified Google email must match this StoX account.' } } });
        return Promise.resolve({ data: {} });
    });
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'correct-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    const consumedCallback = callback;
    await consumedCallback({ credential: 'mismatched-provider-token' });
    await waitFor(() => expect(challenges).toBe(2));
    expect(screen.queryByText('Google provider')).not.toBeInTheDocument();
    expect(screen.getByRole('status')).toHaveTextContent('verified Google email must match');

    resolveRetryChallenge({ data: { challenge_id: 'fresh', client_id: 'client', nonce: 'nonce-2' } });
    await screen.findByText('Google provider');
    expect(callback).not.toBe(consumedCallback);
    api.post.mockImplementation(path => path.endsWith('/challenge')
        ? Promise.resolve({ data: { challenge_id: 'unexpected', client_id: 'client', nonce: 'nonce-3' } })
        : Promise.resolve({ data: { linked: true } }));
    await callback({ credential: 'matching-provider-token' });
    await screen.findByText('Google sign-in linked to this account.');
});

it('returns expired proof failures to password verification', async () => {
    let callback;
    window.google = { accounts: { id: { initialize: options => { callback = options.callback; }, renderButton: el => { el.textContent = 'Google provider'; } } } };
    api.post.mockImplementation(path => {
        if (path.endsWith('/verify')) return Promise.resolve({ data: { authorization: 'e'.repeat(64) } });
        if (path.endsWith('/challenge')) return Promise.resolve({ data: { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce' } });
        return Promise.reject({ response: { status: 401, data: { message: 'Authorization expired.' } } });
    });
    render(<GoogleIdentitySettings />);
    fireEvent.click(await screen.findByRole('button', { name: 'Link with Google' }));
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'correct-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Verify' }));
    await screen.findByText('Google provider');
    await callback({ credential: 'synthetic-provider-token' });
    expect(await screen.findByLabelText('Confirm your StoX password')).toBeVisible();
    expect(screen.getByRole('status')).toHaveTextContent('Verify your password');
});
