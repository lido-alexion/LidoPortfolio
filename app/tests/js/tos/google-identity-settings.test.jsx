import React from 'react';
import { beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import api from '../../../resources/js/src/api';
import { ensureCsrfCookie } from '../../../resources/js/src/auth/csrf';
import GoogleIdentitySettings from '../../../resources/js/src/components/GoogleIdentitySettings';

vi.mock('../../../resources/js/src/api', () => ({ default: { get: vi.fn(), post: vi.fn(), delete: vi.fn() } }));
vi.mock('../../../resources/js/src/auth/csrf', () => ({ ensureCsrfCookie: vi.fn().mockResolvedValue(undefined) }));

beforeEach(() => {
    cleanup();
    vi.clearAllMocks();
    document.querySelectorAll('script[data-google-identity]').forEach(script => script.remove());
    delete window.google;
});

it('keeps Google identity controls and the provider script absent while disabled', async () => {
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: false } }
        : { data: { linked: false, email: null } });
    render(<GoogleIdentitySettings />);
    await waitFor(() => expect(api.get).toHaveBeenCalledTimes(2));
    expect(screen.getByRole('region', { name: 'Google sign-in settings', hidden: true })).toHaveClass('d-none');
    expect(document.querySelector('script[data-google-identity]')).toBeNull();
});

it('keeps linking disabled until a nonempty password is entered', async () => {
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: true } }
        : { data: { linked: false, email: null } });
    render(<GoogleIdentitySettings />);
    const link = await screen.findByRole('button', { name: 'Link Google account' });
    expect(link).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: '   ' } });
    expect(link).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'synthetic-password' } });
    expect(link).toBeEnabled();
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: '' } });
    expect(link).toBeDisabled();
    expect(api.post).not.toHaveBeenCalled();
});

it('completes Google linking only after password reauthentication', async () => {
    let callback;
    window.google = { accounts: { id: {
        initialize: options => { callback = options.callback; },
        renderButton: element => { element.textContent = 'Continue with Google'; },
    } } };
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: true } }
        : { data: { linked: false, email: null } });
    api.post.mockResolvedValue({ data: { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce', enabled: true } });
    render(<GoogleIdentitySettings />);
    fireEvent.change(await screen.findByLabelText('Confirm your StoX password'), { target: { value: 'synthetic-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Link Google account' }));
    await screen.findByText('Continue with Google');
    const staleProviderCallback = callback;
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: '' } });
    expect(screen.queryByText('Continue with Google')).not.toBeInTheDocument();
    expect(screen.getByRole('button', { name: 'Link Google account' })).toBeDisabled();
    await staleProviderCallback({ credential: 'credential-after-password-clear' });
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/link', expect.anything());
    fireEvent.change(screen.getByLabelText('Confirm your StoX password'), { target: { value: 'synthetic-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Link Google account' }));
    await screen.findByText('Continue with Google');
    await staleProviderCallback({ credential: 'credential-from-cancelled-attempt' });
    expect(api.post).not.toHaveBeenCalledWith('/auth/google/link', expect.anything());
    expect(api.post).toHaveBeenCalledWith('/auth/google/challenge');
    await callback({ credential: 'synthetic-google-credential' });
    expect(ensureCsrfCookie).toHaveBeenCalledWith({ force: true });
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/auth/google/link', expect.objectContaining({
        credential: 'synthetic-google-credential', password: 'synthetic-password', challenge_id: 'challenge',
    })));
});

it('renders field-specific password validation inline with invalid state', async () => {
    let callback;
    window.google = { accounts: { id: {
        initialize: options => { callback = options.callback; },
        renderButton: element => { element.textContent = 'Continue with Google'; },
    } } };
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: true } }
        : { data: { linked: false, email: null } });
    api.post.mockImplementation(async path => path.endsWith('/challenge')
        ? { data: { challenge_id: 'challenge', client_id: 'client', nonce: 'nonce', enabled: true } }
        : Promise.reject({ response: { status: 422, data: { message: 'The given data was invalid.', errors: { password: ['Password does not match the current account.'] } } } }));
    render(<GoogleIdentitySettings />);
    const password = await screen.findByLabelText('Confirm your StoX password');
    fireEvent.change(password, { target: { value: 'wrong-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Link Google account' }));
    await screen.findByText('Continue with Google');
    await callback({ credential: 'synthetic-google-credential' });
    expect(await screen.findByRole('alert')).toHaveTextContent('Password does not match the current account.');
    expect(password).toHaveAttribute('aria-invalid', 'true');
});


it('does not render a provider flow when the password is cleared while the challenge is pending', async () => {
    let resolveChallenge;
    window.google = { accounts: { id: { initialize: vi.fn(), renderButton: vi.fn() } } };
    api.get.mockImplementation(async path => path.endsWith('/config')
        ? { data: { enabled: true } }
        : { data: { linked: false, email: null } });
    api.post.mockImplementation(() => new Promise(resolve => { resolveChallenge = resolve; }));
    render(<GoogleIdentitySettings />);
    const password = await screen.findByLabelText('Confirm your StoX password');
    fireEvent.change(password, { target: { value: 'synthetic-password' } });
    fireEvent.click(screen.getByRole('button', { name: 'Link Google account' }));
    fireEvent.change(password, { target: { value: '' } });
    resolveChallenge({ data: { challenge_id: 'cancelled', client_id: 'client', nonce: 'nonce', enabled: true } });
    await screen.findByRole('button', { name: 'Link Google account' });
    expect(screen.getByRole('button', { name: 'Link Google account' })).toBeDisabled();
    expect(window.google.accounts.id.renderButton).not.toHaveBeenCalled();
});
