import React, { useEffect, useLayoutEffect, useRef, useState } from 'react';
import axios from 'axios';
import { pauseForLocalSell, sellIdFromSearch } from '../utils/localSellActivity';
import { pendingBrowserDiagnostics } from '../telemetry/browserErrorReporter';
import { appUrl } from '../appBase';
import { getAuthSessionContext, getAuthSessionUserId } from '../auth/sessionContext';
import { getAuthSessionSelector } from '../auth/transition';
import { acceptResumedCsrfToken, getRequestCsrfToken, isPlainCsrfToken } from '../auth/csrf';

// No providers/pollers/reporters mount until this explicit authorization.
export default function SellResumeGate({ onResume, saleId = null }) {
    useLayoutEffect(() => pauseForLocalSell(saleId || sellIdFromSearch(window.location.search) || 'expired-sell-draft'), [saleId]);
    const busy = useRef(false);
    const [pending, setPending] = useState(false);
    const [error, setError] = useState('');
    const [diagnostics, setDiagnostics] = useState(pendingBrowserDiagnostics);
    useEffect(() => {
        const update = () => setDiagnostics(pendingBrowserDiagnostics());
        window.addEventListener('stox-diagnostics-pending', update);
        return () => window.removeEventListener('stox-diagnostics-pending', update);
    }, []);
    const resume = async () => {
        if (busy.current) return;
        busy.current = true; setPending(true); setError('');
        try {
            const token = getRequestCsrfToken();
            const context = getAuthSessionContext();
            const headers = { Accept: 'application/json', 'X-Stox-Auth-Context': context };
            const selector = getAuthSessionSelector();
            if (selector) headers['X-Stox-Session-Selector'] = selector;
            const userId = getAuthSessionUserId();
            if (userId) headers['X-Stox-Auth-User'] = userId;
            if (token) headers[isPlainCsrfToken() ? 'X-CSRF-TOKEN' : 'X-XSRF-TOKEN'] = token;
            const diagnostic = new URLSearchParams(window.location.hash.slice(1)).get('sell-diagnostic');
            const { data } = await axios.post(appUrl('/api/auth/sell-resume'), diagnostic ? { shell_diagnostic: diagnostic } : {}, { withCredentials: true, headers });
            if (context !== getAuthSessionContext() || selector !== getAuthSessionSelector() || userId !== getAuthSessionUserId()) {
                throw new Error('Authentication changed during verification.');
            }
            if (!data?.user?.id || !Array.isArray(data.portfolios)) throw new Error('Invalid session verification response.');
            acceptResumedCsrfToken(data.token);
            if (diagnostic) window.history.replaceState(window.history.state, '', window.location.pathname + window.location.search);
            onResume(data);
        } catch (failure) {
            // This response is displayed, never silently retried as a writing GET.
            const status = failure?.response?.status;
            const requestId = failure?.response?.headers?.['x-request-id'];
            setError(`Session verification failed${status ? ` (${status})` : ''}.${requestId ? ` Reference: ${requestId}.` : ''} Sign in again if your session expired. No transaction was submitted.`);
        } finally { busy.current = false; setPending(false); }
    };
    return <main className="container py-4" style={{ maxWidth: 680 }}>
        <h1>Add Transaction</h1>
        <p>Refreshing this sale has not renewed your session or loaded account data.</p>
        <p>Verify your session to resume. This explicit action renews session/security state and may record diagnostics. It does not record a transaction. Unsaved drafts are unavailable after refresh; an unconfirmed submission retains its exact retry.</p>
        <p>New automatic browser diagnostics remain buffered until you explicitly finish the sale workflow. A sealed shell report is sent with verification. {diagnostics > 0 ? `${diagnostics} browser diagnostic(s) are pending in memory.` : ''}</p>
        {error && <p role="alert">{error}</p>}
        <button type="button" className="btn btn-primary" disabled={pending} onClick={resume}>Verify session and resume</button>
        <p className="mt-3"><a href={appUrl('/login')}>Finish sale workflow and sign in</a></p>
    </main>;
}
