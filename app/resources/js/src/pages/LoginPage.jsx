import React, { useEffect, useRef, useState } from 'react';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { saveRedirectPath } from '../auth/redirect';
import { appUrl } from '../appBase';
import api, { getApiErrorMessage } from '../api';
import { getAuthSessionContext } from '../auth/sessionContext';
import { ensureCsrfCookie } from '../auth/csrf';
import { beginAuthTransition, noteAuthTransition, isCurrentAuthTransition } from '../auth/transition';

export default function LoginPage() {
    const { login, acceptGoogleLogin, sessionExpired, consumeRedirectPath } = useAuth();
    const adminContext = getAuthSessionContext() === 'admin';
    const navigate = useNavigate();
    const { pathname, search } = useLocation();
    const [form, setForm] = useState({ email: '', password: '', remember: true });
    const [message, setMessage] = useState('');
    const [roleMismatch, setRoleMismatch] = useState(false);
    const [submitting, setSubmitting] = useState(false);
    const [googleEnabled, setGoogleEnabled] = useState(false);
    const [googleMessage, setGoogleMessage] = useState('');
    const googleButton = useRef(null);
    const cancelGoogleBootstrap = useRef(null);
    const passwordRef = useRef('');
    const rememberRef = useRef(form.remember);
    passwordRef.current = form.password;
    rememberRef.current = form.remember;

    useEffect(() => {
        const query = new URLSearchParams(search || '');
        query.delete('auth_context');
        const queryString = query.toString();
        const path = `${pathname}${queryString ? `?${queryString}` : ''}`;
        if (pathname === '/login' && !queryString) return;
        if (
            path
            && path !== '/'
            && !path.startsWith('/documentation')
            && !path.startsWith('/docs')
            && !path.startsWith('/invite/')
            && !path.startsWith('/reset-password/')
        ) {
            saveRedirectPath(path);
        }
    }, [pathname, search]);

    useEffect(() => {
        let cancelled = false;
        const cancelBootstrap = () => { cancelled = true; };
        cancelGoogleBootstrap.current = cancelBootstrap;
        const configureButton = (data) => {
            if (cancelled || !isCurrentAuthTransition(data) || !googleButton.current || !window.google?.accounts?.id) return;
            window.google.accounts.id.initialize({
                client_id: data.client_id,
                nonce: data.nonce,
                callback: async ({ credential }) => {
                    if (cancelled) return;
                    setGoogleMessage('');
                    try {
                        await ensureCsrfCookie({ force: true, transition: true });
                        if (cancelled || !isCurrentAuthTransition(data)) return;
                        const response = await api.post('/auth/google/login', { credential, challenge_id: data.challenge_id, password: passwordRef.current || undefined, remember: rememberRef.current, ...data });
                        // A GIS callback can outlive this route (or its challenge
                        // can be replaced by a later render). Never let that
                        // response authenticate an unmounted/stale login page.
                        if (cancelled || !isCurrentAuthTransition(data)) return;
                        acceptGoogleLogin(response.data.user);
                        navigate(consumeRedirectPath() || '/');
                    } catch (error) {
                        if (cancelled) return;
                        setGoogleMessage(error?.response?.data?.message || getApiErrorMessage(error, 'Google sign-in failed.'));
                        if (!isCurrentAuthTransition(data)) return;
                        // A presented credential consumes its nonce. Prepare a fresh button for retry.
                        try {
                            const retry = await api.post('/auth/google/challenge', { ...data });
                            if (!cancelled && retry.data.enabled && googleButton.current) {
                                noteAuthTransition(retry.data);
                                googleButton.current.innerHTML = '';
                                configureButton(retry.data);
                            }
                        } catch { /* The visible error remains; a page refresh obtains a new challenge. */ }
                    }
                },
            });
            googleButton.current.innerHTML = '';
            window.google.accounts.id.renderButton(googleButton.current, { theme: 'outline', size: 'large', width: 300, text: 'signin_with' });
        };
        (async () => {
            const config = await api.get('/auth/google/config', { skipAuthSessionSelector: true });
            if (cancelled || !config.data.enabled) return null;
            await ensureCsrfCookie({ force: true });
            if (cancelled) return;
            const transition = await beginAuthTransition();
            await ensureCsrfCookie({ force: true, transition: true });
            if (cancelled) return;
            return api.post('/auth/google/challenge', { ...transition });
        })().then(async ({ data } = {}) => {
            if (!data) return;
            if (cancelled || !data.enabled) return;
            noteAuthTransition(data);
            if (!isCurrentAuthTransition(data)) return;
            setGoogleEnabled(true);
            if (!window.google?.accounts?.id) {
                await new Promise((resolve, reject) => {
                    const existing = document.querySelector('script[data-google-identity]');
                    if (existing) { existing.addEventListener('load', resolve, { once: true }); existing.addEventListener('error', reject, { once: true }); return; }
                    const script = document.createElement('script');
                    script.src = 'https://accounts.google.com/gsi/client';
                    script.async = true;
                    script.defer = true;
                    script.dataset.googleIdentity = 'true';
                    script.onload = resolve;
                    script.onerror = reject;
                    document.head.appendChild(script);
                });
            }
            configureButton(data);
        }).catch(() => { if (!cancelled) setGoogleEnabled(false); });
        return () => {
            cancelBootstrap();
            if (cancelGoogleBootstrap.current === cancelBootstrap) cancelGoogleBootstrap.current = null;
        };
    }, [acceptGoogleLogin, consumeRedirectPath, navigate]);

    const submit = async (e) => {
        e.preventDefault();
        // A guest Google challenge starts its own auth transition. If its
        // asynchronous CSRF bootstrap is still pending, let the explicit
        // native sign-in own the next generation instead of allowing that
        // background work to supersede the user's submitted login.
        cancelGoogleBootstrap.current?.();
        setMessage('');
        setRoleMismatch(false);
        setSubmitting(true);
        try {
            const authenticatedUser = await login({
                email: form.email,
                password: form.password,
                remember: form.remember,
            });
            if (authenticatedUser) navigate(consumeRedirectPath() || '/');
        } catch (error) {
            const data = error?.response?.data;
            const isRoleMismatch = error?.response?.status === 403
                && data?.message === 'Use the matching sign-in context for this account.';
            setRoleMismatch(isRoleMismatch);
            if (data?.invite_setup_required) {
                setMessage(
                    data?.message
                    || 'An invitation is pending for this email. Please use the invitation link provided by your administrator.'
                );
                return;
            }
            setMessage(data?.message
                || data?.errors?.email?.[0]
                || getApiErrorMessage(error, 'Could not sign in. Please check your email and password, then try again.'));
        } finally {
            setSubmitting(false);
        }
    };

    return (
        <div className="login-shell px-3">
            <div className="login-card shadow p-4">
                <p className="text-muted small text-center mb-4">Indian stock portfolio tracker</p>
                <h2 className="h6 mb-3 text-center">Login</h2>
                <p className="small text-muted text-center">{adminContext ? 'Administrator sign-in' : 'Investor sign-in'}</p>
                <nav className="d-flex gap-2 mb-3" aria-label="Choose sign-in context">
                    <a
                        className={`btn btn-sm flex-fill ${adminContext ? 'btn-outline-secondary' : 'btn-info'}`}
                        href={appUrl('/login?auth_context=investor')}
                        aria-current={adminContext ? undefined : 'page'}
                    >Investor</a>
                    <a
                        className={`btn btn-sm flex-fill ${adminContext ? 'btn-info' : 'btn-outline-secondary'}`}
                        href={appUrl('/login?auth_context=admin')}
                        aria-current={adminContext ? 'page' : undefined}
                    >Administrator</a>
                </nav>
                {sessionExpired && (
                    <div className="alert alert-warning py-2">
                        Your session expired. Please sign in again.
                    </div>
                )}
                <form onSubmit={submit}>
                    <div className="mb-3">
                        <label className="form-label" htmlFor="login-email">Email</label>
                        <input
                            type="email"
                            id="login-email"
                            className="form-control"
                            required
                            autoComplete="email"
                            value={form.email}
                            onChange={(e) => setForm({ ...form, email: e.target.value })}
                        />
                    </div>
                    <div className="mb-3">
                        <label className="form-label" htmlFor="login-password">Password</label>
                        <input
                            type="password"
                            id="login-password"
                            className="form-control"
                            required
                            autoComplete="current-password"
                            value={form.password}
                            onChange={(e) => setForm({ ...form, password: e.target.value })}
                        />
                    </div>
                    <div className="form-check mb-3">
                        <input
                            className="form-check-input"
                            type="checkbox"
                            id="rememberMe"
                            checked={form.remember}
                            onChange={(e) => setForm({ ...form, remember: e.target.checked })}
                        />
                        <label className="form-check-label" htmlFor="rememberMe">
                            Remember me on this device
                        </label>
                    </div>
                    {message && <div className="alert alert-danger py-2" role="alert">
                        {message}
                        {roleMismatch && (
                            <div className="mt-2">
                                <a href={appUrl(`/login?auth_context=${adminContext ? 'investor' : 'admin'}`)}>
                                    Continue to {adminContext ? 'Investor' : 'Administrator'} sign-in
                                </a>
                            </div>
                        )}
                    </div>}
                    <button className="btn btn-info w-100" type="submit" disabled={submitting}>
                        {submitting ? 'Please wait…' : 'Login'}
                    </button>
                </form>
                <div className={`mt-3 text-center${googleEnabled ? '' : ' d-none'}`}>
                    <div ref={googleButton} className="d-flex justify-content-center" />
                    <p className="form-text mb-0">For first-time linking, enter your StoX password above.</p>
                    {googleMessage && <div className="alert alert-danger py-2 mt-2" role="alert">{googleMessage}</div>}
                </div>
                <p className="text-muted small mt-3 mb-0 text-center">
                    New accounts are invite-only.
                    <Link to="/request-account" className="ms-1">Request an account</Link>
                </p>
                <p className="text-center mt-2 mb-0">
                    <a href={appUrl('/docs/index.html')} className="small">
                        Browse documentation (no login required)
                    </a>
                </p>
            </div>
        </div>
    );
}
