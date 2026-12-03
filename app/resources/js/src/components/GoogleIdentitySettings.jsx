import React, { useEffect, useRef, useState } from 'react';
import api from '../api';
import { ensureCsrfCookie } from '../auth/csrf';

export default function GoogleIdentitySettings() {
    const button = useRef(null);
    const attempt = useRef(0);
    const verificationInFlight = useRef(false);
    const authorization = useRef('');
    const challenge = useRef('');
    const [password, setPassword] = useState('');
    const [enabled, setEnabled] = useState(false);
    const [identity, setIdentity] = useState({ linked: false, email: null });
    const [mode, setMode] = useState('idle');
    const [message, setMessage] = useState('');
    const [passwordError, setPasswordError] = useState('');
    const [busy, setBusy] = useState(false);
    const [verificationPending, setVerificationPending] = useState(false);
    const reload = async () => setIdentity((await api.get('/auth/google/identity')).data);
    const clearSecrets = () => { authorization.current = ''; challenge.current = ''; setPassword(''); };

    useEffect(() => {
        api.get('/auth/google/config').then(({ data }) => setEnabled(Boolean(data.enabled))).catch(() => setEnabled(false));
        reload().catch(() => {});
        return () => { attempt.current += 1; };
    }, []);

    useEffect(() => {
        if (mode === 'connect' && !challenge.current && authorization.current) void connect();
    }, [mode]);

    const startVerification = async () => {
        if (verificationInFlight.current || password.length < 8) return;
        verificationInFlight.current = true;
        setVerificationPending(true);
        const id = ++attempt.current;
        setBusy(true); setMessage(''); setPasswordError('');
        try {
            await ensureCsrfCookie({ force: true });
            if (id !== attempt.current) return;
            const { data } = await api.post('/auth/google/link/verify', { password }, { skipErrorToast: true });
            if (id !== attempt.current) {
                await ensureCsrfCookie({ force: true }).catch(() => {});
                await api.delete('/auth/google/link/authorization', { data: { link_authorization: data.authorization }, skipErrorToast: true }).catch(() => {});
                return;
            }
            authorization.current = data.authorization;
            setPassword(''); challenge.current = ''; setMode('connect');
        } catch (error) {
            if (id !== attempt.current) return;
            setPasswordError(error?.response?.data?.errors?.password?.[0] || error?.response?.data?.message || 'Password verification failed.');
        } finally {
            verificationInFlight.current = false;
            setVerificationPending(false);
            if (id === attempt.current) setBusy(false);
        }
    };

    const loadGoogle = async () => {
        if (!window.google?.accounts?.id) await new Promise((resolve, reject) => {
            const existing = document.querySelector('script[data-google-identity]');
            if (existing?.dataset.loaded === 'true') { resolve(); return; }
            if (existing?.dataset.failed === 'true') { reject(new Error('Google sign-in could not load.')); return; }
            if (existing) { existing.addEventListener('load', resolve, { once: true }); existing.addEventListener('error', reject, { once: true }); return; }
            const script = document.createElement('script');
            script.src = 'https://accounts.google.com/gsi/client'; script.async = true; script.defer = true; script.dataset.googleIdentity = 'true';
            script.onload = () => { script.dataset.loaded = 'true'; resolve(); };
            script.onerror = () => { script.dataset.failed = 'true'; reject(new Error('Google sign-in could not load.')); };
            document.head.appendChild(script);
        });
        if (!window.google?.accounts?.id) throw new Error('Google sign-in could not load.');
    };

    const connect = async (keepMessage = false) => {
        const id = ++attempt.current;
        setBusy(true); if (!keepMessage) setMessage('');
        try {
            await ensureCsrfCookie({ force: true });
            const { data } = await api.post('/auth/google/challenge', { link_authorization: authorization.current }, { skipErrorToast: true });
            if (id !== attempt.current) return;
            challenge.current = data.challenge_id;
            await loadGoogle();
            if (id !== attempt.current) return;
            window.google.accounts.id.initialize({ client_id: data.client_id, nonce: data.nonce, callback: async ({ credential }) => {
                if (id !== attempt.current || !authorization.current) return;
                setBusy(true); setMessage('');
                try {
                    await ensureCsrfCookie({ force: true });
                    if (id !== attempt.current || !authorization.current) return;
                    await api.post('/auth/google/link', { credential, challenge_id: data.challenge_id, link_authorization: authorization.current }, { skipErrorToast: true });
                    clearSecrets(); setMode('idle'); await reload(); setMessage('Google sign-in linked to this account.');
                } catch (error) {
                    const status = error?.response?.status;
                    const responseMessage = error?.response?.data?.message || 'Google linking failed.';
                    challenge.current = '';
                    // The currently rendered GIS button still closes over this
                    // consumed challenge. Remove it before preparing the next
                    // challenge so it cannot look ready while retry setup races.
                    if (button.current) button.current.innerHTML = '';
                    if (status === 422 && responseMessage.includes('email must match')) {
                        // Keep only the server-side, expiring password proof.
                        // The next provider attempt obtains a brand-new nonce.
                        setMode('connect'); setMessage(`${responseMessage} Choose the Google account that matches your StoX email, then try again.`);
                        // Prepare a new challenge immediately. The user only
                        // needs to choose the correct account in GIS again.
                        void connect(true);
                    } else if (status === 401 || status === 403 || status === 409) {
                        clearSecrets(); setMode('verify');
                        setMessage('Google verification expired or could not be validated. Verify your password to try again.');
                    } else {
                        // Retryable provider/server failures retain the short-lived
                        // proof and prepare a new nonce before another selection.
                        setMode('connect'); setMessage(responseMessage);
                        void connect(true);
                    }
                } finally { if (id === attempt.current) setBusy(false); }
            } });
            if (!button.current) return;
            button.current.innerHTML = '';
            // GIS treats width as a minimum; its localized standard button can
            // render wider. Request a 200px minimum and let the
            // provider wrapper size to the rendered iframe.
            window.google.accounts.id.renderButton(button.current, { theme: 'outline', size: 'medium', width: 200, text: 'continue_with' });
        } catch (error) {
            if (id !== attempt.current) return;
            setMessage(error?.response?.data?.message || error?.message || 'Google sign-in could not be started.');
            clearSecrets(); setMode('verify');
        } finally { if (id === attempt.current) setBusy(false); }
    };

    const cancel = async () => {
        attempt.current += 1;
        if (authorization.current) {
            try {
                await ensureCsrfCookie({ force: true });
                await api.delete('/auth/google/link/authorization', { data: { link_authorization: authorization.current, challenge_id: challenge.current || undefined }, skipErrorToast: true });
            } catch { /* The short-lived proof may already have expired. */ }
        }
        clearSecrets(); setMode('idle'); setBusy(false); setMessage(''); setPasswordError('');
        if (button.current) button.current.innerHTML = '';
    };

    const unlink = async () => {
        setBusy(true); setMessage(''); setPasswordError('');
        try {
            await ensureCsrfCookie({ force: true });
            await api.delete('/auth/google/link', { data: { password }, skipErrorToast: true });
            setPassword(''); await reload(); setMessage('Google sign-in unlinked.');
        } catch (error) {
            setPasswordError(error?.response?.data?.errors?.password?.[0] || error?.response?.data?.message || 'Google unlinking failed.');
        } finally { setBusy(false); }
    };

    if (!enabled) return null;
    const needsPassword = mode === 'verify' || identity.linked;
    const passwordActionBusy = busy || verificationPending;
    const verifyDisabledReason = password.length >= 8 ? '' : 'Enter at least 8 characters to enable Verify.';
    const unlinkDisabledReason = password.length >= 8 ? '' : 'Enter at least 8 characters to enable Unlink Google.';

    return <section className="card mt-3 google-identity-settings" aria-label="Google sign-in settings">
        <div className="card-header"><h2 className="h6 mb-0 d-flex align-items-center">{identity.linked && <span className="google-identity-linked-indicator me-2" role="img" aria-label="Linked"><svg aria-hidden="true" viewBox="0 0 16 16" focusable="false"><path d="m3.25 8.1 3.05 3.05 6.45-6.45" /></svg></span>}Google sign-in</h2></div>
        <div className="card-body d-grid gap-2">
            <p className="small mb-0">{identity.linked ? `Linked account: ${identity.email}` : 'Link your existing Google account to sign in to StoX.'}</p>
            {!identity.linked && mode === 'idle' && <button className="btn btn-outline-primary btn-sm justify-self-start" type="button" onClick={() => { setMode('verify'); setMessage(''); }}>Link with Google</button>}
            {needsPassword && <>
                <label className="form-label mb-0" htmlFor="google-link-password">Confirm your StoX password</label>
                {passwordError && <p id="google-link-password-error" className="small text-danger mb-0" role="alert">{passwordError}</p>}
                <div className="d-flex flex-wrap gap-2 align-items-center">
                    <div className="input-group input-group-sm google-identity-password-action">
                        <input id="google-link-password" className={`form-control${passwordError ? ' is-invalid' : ''}`} aria-label="Confirm your StoX password" type="password" autoComplete="current-password" value={password} aria-invalid={passwordError ? 'true' : 'false'} aria-describedby={passwordError ? 'google-link-password-error' : undefined} onChange={event => { if (mode === 'verify' && verificationInFlight.current) { attempt.current += 1; setBusy(false); } setPassword(event.target.value); setPasswordError(''); }} />
                        <span className="google-identity-action-tooltip" tabIndex={passwordActionBusy || password.length < 8 ? 0 : -1} aria-describedby={passwordActionBusy || password.length < 8 ? 'google-identity-action-tooltip-text' : undefined}>
                            {identity.linked
                                ? <button className="btn btn-sm btn-outline-danger" type="button" disabled={passwordActionBusy || password.length < 8} onClick={unlink}>Unlink Google</button>
                                : <button className="btn btn-sm btn-primary" type="button" disabled={passwordActionBusy || password.length < 8} onClick={startVerification}>Verify</button>}
                            {(passwordActionBusy || password.length < 8) && <span id="google-identity-action-tooltip-text" className="google-identity-action-tooltip-text" role="tooltip">{passwordActionBusy && password.length >= 8 ? 'Please wait for the current request to finish.' : identity.linked ? unlinkDisabledReason : verifyDisabledReason}</span>}
                        </span>
                    </div>
                    {!identity.linked && <span id="google-verify-reason" className="small text-muted" aria-live="polite">{verifyDisabledReason}</span>}
                    {mode === 'verify' && !identity.linked && <button className="btn btn-outline-secondary btn-sm" type="button" onClick={cancel}>Cancel Linking</button>}
                </div>
            </>}
            {mode === 'connect' && !identity.linked && <>
                <p className="small mb-0">Password verified. Continue with Google to finish linking.</p>
                <div className="google-identity-connect-actions">
                    <div ref={button} className="google-identity-provider" aria-label="Connect with Google" />
                    <button className="btn btn-outline-secondary btn-sm" type="button" aria-label="Cancel Linking" onClick={cancel}>Cancel</button>
                </div>
            </>}
            {message && <p className="small mb-0" role="status">{message}</p>}
        </div>
    </section>;
}
