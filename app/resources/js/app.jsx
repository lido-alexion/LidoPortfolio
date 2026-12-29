import './src/themeInit';
import 'bootstrap/dist/css/bootstrap.min.css';
import 'bootstrap-icons/font/bootstrap-icons.css';
import 'bootstrap/dist/js/bootstrap.bundle.min.js';
import './src/styles/lido-app.css';
import React from 'react';
import SellResumeGate from './src/components/SellResumeGate';
import { isSellRefreshDocument, isLocalSellLocation, getActiveLocalSellId } from './src/utils/localSellActivity';
import { createRoot } from 'react-dom/client';
import { BrowserRouter, useLocation } from 'react-router-dom';
import { QueryClientProvider } from '@tanstack/react-query';
import App from './src/App';
import { AuthProvider } from './src/context/AuthContext';
import { PortfolioProvider } from './src/context/PortfolioContext';
import { ThemeProvider } from './src/context/ThemeContext';
import { getAppBase } from './src/appBase';
import { appQueryClient } from './src/queryClient';
import { registerBrowserOpenTelemetry } from './src/telemetry/otelBrowser';
import { registerBrowserErrorReporter, resumeBrowserErrorReporting } from './src/telemetry/browserErrorReporter';

const routerBasename = getAppBase() || undefined;

const needsSellResume = isSellRefreshDocument();
registerBrowserErrorReporter({ defer: needsSellResume });
if (!needsSellResume) {
    registerBrowserOpenTelemetry();
}

function showBootFailure(message, error) {
    const lines = [
        message,
        error?.stack || error?.message || String(error),
        `URL: ${window.location.href}`,
        `UA: ${navigator.userAgent}`,
    ].filter(Boolean);
    if (typeof window.__lidoBootFail === 'function') {
        window.__lidoBootFail('App failed to start', lines.join('\n'));
    } else if (typeof window.__lidoBootLog === 'function') {
        lines.forEach((line) => window.__lidoBootLog(line));
    }
    const root = document.getElementById('app');
    if (root) {
        root.innerHTML = `
            <div style="padding:1rem;font-family:system-ui,sans-serif;max-width:640px;margin:0 auto;color:#e5e7eb;background:#1a1a1a;min-height:100vh">
                <h1 style="font-size:1.1rem">App failed to start</h1>
                <pre style="white-space:pre-wrap;word-break:break-word;font-size:.75rem">${lines.join('\n')}</pre>
                <p style="font-size:.85rem"><a href="mobile-debug.html" style="color:#7ec8ff">mobile-debug.html</a></p>
            </div>`;
    }
}

function ApplicationEntry() {
    const [bootstrap, setBootstrap] = React.useState(null);
    const [recoveryId, setRecoveryId] = React.useState(null);
    const [requiresResume, setRequiresResume] = React.useState(needsSellResume);
    React.useEffect(() => {
        const requireResume = () => { setRecoveryId(getActiveLocalSellId()); setBootstrap(null); setRequiresResume(true); };
        window.addEventListener('local-sell-recovery-required', requireResume);
        return () => window.removeEventListener('local-sell-recovery-required', requireResume);
    }, []);
    const location = useLocation();
    React.useEffect(() => {
        if (bootstrap && !isLocalSellLocation(location)) registerBrowserOpenTelemetry();
    }, [bootstrap, location]);
    if (requiresResume && !bootstrap) return <SellResumeGate saleId={recoveryId} onResume={(data) => {
        resumeBrowserErrorReporting();
        // Route telemetry/polling remain paused by the local sale workflow.
        setBootstrap(data);
    }} />;
    return <AuthProvider initialBootstrap={bootstrap}>
        <PortfolioProvider initialBootstrap={bootstrap}><App /></PortfolioProvider>
    </AuthProvider>;
}

try {
    const rootEl = document.getElementById('app');
    createRoot(rootEl).render(
        <React.StrictMode>
            <QueryClientProvider client={appQueryClient}>
              <BrowserRouter basename={routerBasename}>
                <ThemeProvider>
                    <ApplicationEntry />
                </ThemeProvider>
              </BrowserRouter>
            </QueryClientProvider>
        </React.StrictMode>,
    );
} catch (error) {
    showBootFailure('React mount failed', error);
}
