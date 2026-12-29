import React from 'react';
import { expect, it, vi } from 'vitest';
import { act, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter } from 'react-router-dom';
import api from '../../../resources/js/src/api';
import AuthContext from '../../../resources/js/src/context/AuthContext';
import { PortfolioProvider } from '../../../resources/js/src/context/PortfolioContext';
import HoldingsPage from '../../../resources/js/src/pages/HoldingsPage';
import { trackOperationWork } from '../../../resources/js/src/utils/operationRequests';

// Exercise the real table, cells, ComboButton and AI surface: direct invocation
// of cell renderers in the route harness cannot detect React remounts.
it('preserves an open insight and position menu across request start and completion', async () => {
    sessionStorage.setItem('portfolio_active_id', '1');
    api.get.mockImplementation(async path => ({ data: { data: path === '/portfolios'
        ? [{ id: 1, name: 'Main', is_default: true }]
        : path === '/holdings' ? [{ id: 11, stock_id: 42, stock: { id: 42, symbol: 'AAA' }, quantity: 4, stoploss_summary: {} }]
        : path === '/v1/execution/mode' ? { execution_mode: 'manual' } : [] } }));
    let finish, resolve;
    api.post.mockImplementation(() => {
        finish = trackOperationWork();
        return new Promise(yes => { resolve = value => { finish(); yes(value); }; });
    });
    const view = render(<MemoryRouter><AuthContext.Provider value={{ user: { id: 7 }, isAuthenticated: true }}>
        <PortfolioProvider><HoldingsPage /></PortfolioProvider>
    </AuthContext.Provider></MemoryRouter>);
    try {
        const open = (await screen.findAllByRole('button', { name: 'Open AI Insights' }))[0];
        fireEvent.click(open);
        await waitFor(() => expect(api.post).toHaveBeenCalledTimes(1));
        const dialog = screen.getByRole('dialog', { name: 'AI Insights — AAA' });
        expect(open).toBeInTheDocument();
        fireEvent.click(screen.getAllByRole('button', { name: 'Sell menu' })[0]);
        const menu = screen.getByRole('menu');
        expect(screen.getAllByRole('button', { name: 'Sell', exact: true })[0]).toBeDisabled();
        expect(screen.getAllByRole('button', { name: 'Sell menu' })[0]).toBeEnabled();
        await act(async () => resolve({ data: { data: { status: 'ready', response: { summary: 'Stable insight' } } } }));
        expect(dialog).toBeInTheDocument();
        expect(within(dialog).getByText('Stable insight')).toBeVisible();
        expect(menu).toBeInTheDocument();
        expect(screen.getAllByRole('button', { name: 'Sell', exact: true })[0]).toBeEnabled();
        let done;
        act(() => { done = trackOperationWork(); });
        expect(menu).toBeInTheDocument();
        expect(dialog).toBeInTheDocument();
        act(() => done());
        expect(menu).toBeInTheDocument();
        expect(api.post).toHaveBeenCalledTimes(1);
    } finally { finish?.(); view.unmount(); }
});
