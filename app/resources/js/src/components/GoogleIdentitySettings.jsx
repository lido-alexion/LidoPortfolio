import React, { useEffect, useRef, useState } from 'react';
import api from '../api';
import { ensureCsrfCookie } from '../auth/csrf';
import { getAuthTransitionId, noteAuthTransition } from '../auth/transition';

export default function GoogleIdentitySettings() {
    const button = useRef(null);
    const password = useRef('');
    const linkAttempt = useRef(0);
    const [passwordValue, setPasswordValue] = useState('');
    const [enabled, setEnabled] = useState(false);
    const [identity, setIdentity] = useState({ linked: false, email: null });
    const [message, setMessage] = useState('');
    const [passwordError, setPasswordError] = useState('');
    const [busy, setBusy] = useState(false);
    const [linkReady, setLinkReady] = useState(false);
    const reload = async () => setIdentity((await api.get('/auth/google/identity')).data);

    useEffect(() => {
        api.get('/auth/google/config').then(({ data }) => setEnabled(Boolean(data.enabled))).catch(() => setEnabled(false));
        reload().catch(() => {});
        return () => { linkAttempt.current += 1; };
    }, []);

    const startLink = async () => {
        if (!password.current.trim()) {
            setPasswordError('Enter your StoX password before linking Google.');
            document.getElementById('google-link-password')?.focus();
            return;
        }
        const attempt = ++linkAttempt.current;
        const current = () => attempt === linkAttempt.current && Boolean(password.current.trim());
        setBusy(true); setMessage('');
        setPasswordError('');
        try {
            const { data } = await api.post('/auth/google/challenge', { transition_id: getAuthTransitionId() });
            noteAuthTransition(data);
            if (!current()) return;
            if (!data.enabled) throw new Error('Google sign-in is not available.');
            if (!window.google?.accounts?.id) {
                await new Promise((resolve, reject) => {
                    const existing = document.querySelector('script[data-google-identity]');
                    if (existing?.dataset.loaded === 'true') { resolve(); return; }
                    if (existing?.dataset.failed === 'true') { reject(new Error('Google sign-in could not load.')); return; }
                    if (existing) { existing.addEventListener('load', resolve, { once: true }); existing.addEventListener('error', reject, { once: true }); return; }
                    const script = document.createElement('script');
                    script.src = 'https://accounts.google.com/gsi/client'; script.async = true; script.defer = true;
                    script.dataset.googleIdentity = 'true';
                    script.onload = () => { script.dataset.loaded = 'true'; resolve(); };
                    script.onerror = () => { script.dataset.failed = 'true'; reject(new Error('Google sign-in could not load.')); };
                    document.head.appendChild(script);
                });
            }
            if (!current()) return;
            if (!window.google?.accounts?.id || !button.current) throw new Error('Google sign-in could not load.');
            window.google.accounts.id.initialize({ client_id: data.client_id, nonce: data.nonce, callback: async ({ credential }) => {
                if (!current()) return;
                setBusy(true); setMessage('');
                try {
                    await ensureCsrfCookie({ force: true });
                    if (!current()) return;
                    await api.post('/auth/google/link', { credential, challenge_id: data.challenge_id, password: password.current });
                    password.current = '';
                    setPasswordValue('');
                    await reload();
                    setLinkReady(false);
                    setMessage('Google sign-in linked to this account.');
                } catch (error) {
                    if (!current()) return;
                    const errorMessage = error?.response?.data?.message || 'Google linking failed.';
                    const passwordValidation = error?.response?.data?.errors?.password?.[0];
                    if (passwordValidation || (error?.response?.status === 422 && /password/i.test(errorMessage))) {
                        setPasswordError(passwordValidation || errorMessage);
                    } else {
                        setMessage(errorMessage);
                    }
                    setLinkReady(false); // The credential may have consumed the nonce; request a fresh one to retry.
                } finally { setBusy(false); }
            } });
            button.current.innerHTML = '';
            window.google.accounts.id.renderButton(button.current, { theme: 'outline', size: 'medium', width: 260, text: 'continue_with' });
            setLinkReady(true);
        } catch (error) { setMessage(error?.message || 'Google linking could not be started.'); }
        finally { setBusy(false); }
    };

    const unlink = async () => {
        if (!window.confirm('Unlink Google sign-in from this account?')) return;
        setBusy(true); setMessage('');
        try {
            await ensureCsrfCookie({ force: true });
            await api.delete('/auth/google/link', { data: { password: password.current } });
            password.current = '';
            setPasswordValue('');
            await reload();
            setMessage('Google sign-in unlinked. Your StoX password remains available.');
        } catch (error) {
            const errorMessage = error?.response?.data?.message || 'Google unlinking failed.';
            const passwordValidation = error?.response?.data?.errors?.password?.[0];
            if (passwordValidation || (error?.response?.status === 422 && /password/i.test(errorMessage))) setPasswordError(passwordValidation || errorMessage);
            else setMessage(errorMessage);
        }
        finally { setBusy(false); }
    };

    return <section className={`card mt-3 google-identity-settings${enabled ? '' : ' d-none'}`} aria-label="Google sign-in settings">
        <div className="card-header"><h2 className="h6 mb-0">Google sign-in</h2></div>
        <div className="card-body d-grid gap-2">
            <p className="small mb-0">{identity.linked ? `Linked account: ${identity.email}` : 'No Google account is linked.'}</p>
            <label className="form-label mb-0" htmlFor="google-link-password">Confirm your StoX password</label>
            <input id="google-link-password" className={`form-control${passwordError ? ' is-invalid' : ''}`} type="password" autoComplete="current-password" value={passwordValue} aria-invalid={passwordError ? 'true' : 'false'} aria-describedby={passwordError ? 'google-link-password-error' : undefined} onChange={(event) => { password.current = event.target.value; setPasswordValue(event.target.value); setPasswordError(''); linkAttempt.current += 1; setLinkReady(false); if (button.current) button.current.innerHTML = ''; }} />
            {passwordError && <p id="google-link-password-error" className="small text-danger mb-0" role="alert">{passwordError}</p>}
            {identity.linked ? <button className="btn btn-outline-danger btn-sm" type="button" disabled={busy} onClick={unlink}>{busy ? 'Please wait…' : 'Unlink Google'}</button> : <>
                {!linkReady && <button className="btn btn-outline-primary btn-sm" type="button" disabled={busy || !passwordValue.trim()} onClick={startLink}>{busy ? 'Preparing…' : 'Link Google account'}</button>}
                <div ref={button} className={`google-identity-provider${linkReady ? '' : ' d-none'}`} />
            </>}
            {message && <p className="small mb-0" role="status">{message}</p>}
        </div>
    </section>;
}
