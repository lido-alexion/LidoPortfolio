import React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { act, cleanup, render, screen } from '@testing-library/react';
import api from '../../../resources/js/src/api';
import { AuthProvider } from '../../../resources/js/src/context/AuthContext';
import { PortfolioProvider, usePortfolio } from '../../../resources/js/src/context/PortfolioContext';
import { pauseForLocalSell } from '../../../resources/js/src/utils/localSellActivity';
const listeners = new Set();
vi.stubGlobal('BroadcastChannel', class {
    addEventListener(_type, fn) { listeners.add(fn); }
    removeEventListener(_type, fn) { listeners.delete(fn); }
    postMessage() {}
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });
const bootstrap = { user: { id: 7, default_portfolio_id: 1 }, portfolios: [{ id: 1, name: 'Main', is_default: true }, { id: 2, name: 'Other' }] };
function Probe() {
    const { activePortfolio, portfolios } = usePortfolio();
    return <output>{activePortfolio?.name || 'No selection'}:{portfolios.map(p => p.name).join(',')}</output>;
}
it('invalidates a deleted active portfolio after resume without reusing cached bootstrap or making GETs', async () => {
    sessionStorage.setItem('portfolio_active_id', '1');
    const release = pauseForLocalSell('resumed-sale');
    try {
        render(<AuthProvider initialBootstrap={bootstrap}><PortfolioProvider initialBootstrap={bootstrap}><Probe /></PortfolioProvider></AuthProvider>);
        expect(await screen.findByText('Main:Main,Other')).toBeVisible();
        act(() => listeners.forEach(fn => fn({ data: { userId: '8', type: 'deleted', portfolioId: '1' } })));
        expect(screen.getByText('Main:Main,Other')).toBeVisible();
        act(() => listeners.forEach(fn => fn({ data: { userId: '7', type: 'deleted', portfolioId: '1' } })));
        expect(screen.getByText('No selection:Other')).toBeVisible();
        expect(sessionStorage.getItem('portfolio_active_id')).toBeNull();
        expect(api.get).not.toHaveBeenCalled();
    } finally { release(); }
});
