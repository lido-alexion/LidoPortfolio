import React from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { Link, MemoryRouter, Route, Routes } from 'react-router-dom';
import api from '../../../resources/js/src/api';
import AuthContext from '../../../resources/js/src/context/AuthContext';
import { PortfolioProvider } from '../../../resources/js/src/context/PortfolioContext';
import HoldingsPage from '../../../resources/js/src/pages/HoldingsPage';
import TransactionsPage from '../../../resources/js/src/pages/TransactionsPage';
import { buildSellPrefillFromHolding } from '../../../resources/js/src/utils/sellTransactionPrefill';

vi.mock('../../../resources/js/src/api', async (load) => ({ ...(await load()), default: { get: vi.fn(), post: vi.fn(), put: vi.fn(), delete: vi.fn() } }));
vi.mock('../../../resources/js/src/toast', () => ({ showToast: vi.fn() }));
let holding;
const group = (name) => within(screen.getByRole('group', { name }));
function mount() {
    return render(<MemoryRouter initialEntries={['/holdings']}>
        <AuthContext.Provider value={{ loading: false, isAuthenticated: true, user: { id: 7, default_portfolio_id: 1 } }}>
            <PortfolioProvider><Link to="/holdings">Holdings navigation</Link><Link to="/transactions">Transactions navigation</Link>
                <Routes><Route path="/holdings" element={<HoldingsPage />} /><Route path="/transactions" element={<TransactionsPage />} /></Routes>
            </PortfolioProvider>
        </AuthContext.Provider>
    </MemoryRouter>);
}
async function openSell() {
    mount();
    fireEvent.click((await screen.findAllByRole('button', { name: 'Sell', exact: true }))[0]);
    await screen.findByText('Add Transaction');
    await waitFor(() => expect(screen.getByLabelText('Price')).toHaveValue('230'));
}
beforeEach(() => {
    sessionStorage.clear(); localStorage.clear(); sessionStorage.setItem('portfolio_active_id', '1');
    Element.prototype.scrollIntoView = vi.fn();
    holding = { id: 1, stock_id: 3, owner_key: 'unmanaged', is_unmanaged: true, quantity: 10,
        avg_buy_price: 100, invested_amount: 1000, sell_price: 230,
        stock: { id: 3, symbol: 'INFY', name: 'Infosys', exchange: 'NSE', is_dual_listed: true },
        stoploss_summary: { latest_close: 230 }, sell_venue: { status: 'known', execution_exchange: 'BSE' } };
    api.get.mockReset(); api.post.mockReset(); api.put.mockReset(); api.delete.mockReset();
    api.get.mockImplementation(async (path) => {
        if (path === '/portfolios') return { data: { data: [{ id: 1, name: 'Main', is_default: true }] } };
        if (path === '/holdings') return { data: { data: [holding] } };
        if (path === '/settings') return { data: { data: {} } };
        if (path === '/v1/execution/mode') return { data: { data: { execution_mode: 'manual' } } };
        return { data: { data: [] } };
    });
    api.post.mockResolvedValue({ data: { data: { id: 44 } } });
});
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

it.each(['NSE', 'BSE'])('prefills known %s purchase venue and does not write until Save', async (venue) => {
    holding.sell_venue.execution_exchange = venue;
    await openSell();
    expect(screen.getByLabelText('Quantity')).toHaveValue('10');
    expect(group('Execution venue').getByRole('button', { name: venue, exact: true })).toHaveAttribute('aria-pressed', 'true');
    expect(group('Transaction type').getByRole('button', { name: 'Sell' })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.queryByText(/Cancel Sell|Finish.*Sell|Resume.*Sell|confirm.*venue/i)).toBeNull();
    expect(screen.queryByRole('checkbox')).toBeNull();
    fireEvent.click(screen.getByText('Holdings navigation'));
    await screen.findAllByRole('button', { name: 'Sell', exact: true });
    expect(api.post).not.toHaveBeenCalled(); expect(api.put).not.toHaveBeenCalled(); expect(api.delete).not.toHaveBeenCalled();
    fireEvent.click(screen.getAllByRole('button', { name: 'Sell', exact: true })[0]);
    fireEvent.click(await screen.findByRole('button', { name: 'Save Transaction' }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/transactions', expect.objectContaining({
        stock_id: 3, type: 'sell', owner_key: 'unmanaged', quantity: 10, price: 230, execution_exchange: venue,
    }), expect.any(Object)));
});

it('hides mixed venue warning, leaves quantity empty, and permits manual quantity and venue before saving', async () => {
    holding.sell_venue = { status: 'mixed', execution_exchange: null };
    await openSell();
    expect(screen.queryByText(/purchased on multiple platforms|purchase venue could not be identified/)).toBeNull();
    expect(screen.getByLabelText('Quantity')).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
    fireEvent.click(group('Execution venue').getByRole('button', { name: 'BSE' }));
    fireEvent.change(screen.getByLabelText('Quantity'), { target: { value: '4' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/transactions', expect.objectContaining({ quantity: 4, execution_exchange: 'BSE' }), expect.any(Object)));
});

it('hides unknown venue warning and preserves default venue, quantity, and saving', async () => {
    holding.sell_venue = { status: 'unknown', execution_exchange: null };
    await openSell();
    expect(screen.queryByText(/purchased on multiple platforms|purchase venue could not be identified/)).toBeNull();
    expect(screen.getByLabelText('Quantity')).toHaveValue('10');
    expect(group('Execution venue').getByRole('button', { name: 'NSE', exact: true })).toHaveAttribute('aria-pressed', 'true');
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeEnabled();
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/transactions', expect.objectContaining({
        quantity: 10, execution_exchange: 'NSE',
    }), expect.any(Object)));
});

it('resets execution venue on BSE then NSE+ exchange selection', async () => {
    await openSell();
    fireEvent.click(group('Fee exchange').getByRole('button', { name: 'BSE' }));
    expect(group('Execution venue').getByRole('button', { name: 'BSE' })).toHaveAttribute('aria-pressed', 'true');
    fireEvent.click(group('Fee exchange').getByRole('button', { name: 'NSE+' }));
    expect(group('Execution venue').getByRole('button', { name: 'NSE', exact: true })).toHaveAttribute('aria-pressed', 'true');
});

it('retains BSE-only stock restriction on save after NSE+ selection', async () => {
    holding.stock.exchange = 'BSE'; holding.stock.is_dual_listed = false;
    await openSell();
    fireEvent.click(group('Fee exchange').getByRole('button', { name: 'NSE+' }));
    expect(screen.queryByRole('group', { name: 'Execution venue' })).toBeNull();
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await waitFor(() => expect(api.post).toHaveBeenCalledWith('/transactions', expect.objectContaining({ execution_exchange: 'BSE' }), expect.any(Object)));
});

it('never substitutes buy price when latest price is missing or invalid', () => {
    for (const price of [null, '', 0, -5, Infinity, 'invalid']) {
        expect(buildSellPrefillFromHolding({ ...holding, sell_price: price }).price).toBeNull();
    }
    expect(buildSellPrefillFromHolding({ ...holding, owner_key: 'strategy:9' }).owner_key).toBe('strategy:9');
});

it('keeps unknown venue warning hidden when the selected venue is clicked again', async () => {
    holding.sell_venue = { status: 'unknown' };
    await openSell();
    fireEvent.click(group('Execution venue').getByRole('button', { name: 'NSE', exact: true }));
    expect(screen.queryByText(/could not be identified/)).toBeNull();
    expect(api.post).not.toHaveBeenCalled();
});

it('leaves missing latest price empty in the existing form', async () => {
    holding.sell_price = null;
    mount();
    fireEvent.click((await screen.findAllByRole('button', { name: 'Sell', exact: true }))[0]);
    await screen.findByText('Add Transaction');
    expect(screen.getByLabelText('Price')).toHaveValue('');
    expect(screen.getByLabelText('Quantity')).toHaveValue('10');
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
    expect(api.post).not.toHaveBeenCalled();
});
