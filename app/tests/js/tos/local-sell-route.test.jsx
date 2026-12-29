import React from 'react';
import { afterEach, beforeEach, expect, it, vi } from 'vitest';
import { act, cleanup, fireEvent, render, screen, waitFor, within } from '@testing-library/react';
import { MemoryRouter, Routes, Route, useLocation, useNavigate } from 'react-router-dom';
import api from '../../../resources/js/src/api';
import AuthContext from '../../../resources/js/src/context/AuthContext';
import { PortfolioProvider, usePortfolio } from '../../../resources/js/src/context/PortfolioContext';
import { NotificationProvider } from '../../../resources/js/src/context/NotificationContext';
import { KiteConnectionProvider } from '../../../resources/js/src/context/KiteConnectionContext';
import ContextualNotesContent from '../../../resources/js/src/components/ContextualNotesContent';
import ExecutionSafetyControls from '../../../resources/js/src/components/ExecutionSafetyControls';
import HoldingsPage from '../../../resources/js/src/pages/HoldingsPage';
import TransactionsPage from '../../../resources/js/src/pages/TransactionsPage';
import { clearPendingTransactionRequest } from '../../../resources/js/src/utils/transactionRequestIdentity';
import { isLocalSellOpen, discardLocalSellDraft } from '../../../resources/js/src/utils/localSellActivity';
import usePageVisitHistory from '../../../resources/js/src/hooks/usePageVisitHistory';

vi.mock('../../../resources/js/src/components/DataTable', () => ({
    DataTableColumnMenu: () => null,
    useDataTableController: (props) => props,
    DataTableCard: () => <p>Transaction history loaded</p>,
    DataTableView: ({ controller, loading }) => controller.storageKey !== 'holdings' ? null : <section>{loading ? 'Holdings loading' : controller.data.map((row) => <div key={row.id}><span>{row.stock.symbol}</span>{controller.columns.at(-1).cell({ row: { original: row } })}</div>)}</section>,
}));
vi.mock('../../../resources/js/src/components/AnalyseStockButton', () => ({ default: () => null }));
vi.mock('../../../resources/js/src/components/ComboButton', () => ({ default: ({ label, onPrimaryClick, disabled, primaryDisabled }) => <button disabled={disabled || primaryDisabled} onClick={onPrimaryClick}>{label}</button> }));
const user = { id: 7, default_portfolio_id: 1 };
const portfolios = [{ id: 1, name: 'Main', is_default: true }, { id: 2, name: 'Research' }];
const holding = { id: 11, stock_id: 42, stock: { id: 42, symbol: 'AAA', name: 'Alpha', exchange: 'BSE', is_dual_listed: false }, owner_key: 'strategy:9', strategy_id: 9, quantity: 4, stoploss_summary: { latest_close: 14 } };
function Probe() {
    const location = useLocation();
    const navigate = useNavigate();
    const { setActivePortfolio } = usePortfolio();
    usePageVisitHistory(user);
    return <><output data-testid="path">{location.pathname}</output><output data-testid="route-state">{JSON.stringify(location.state)}</output><button onClick={() => navigate(-1)}>History back</button><button onClick={() => navigate('/other')}>Leave sale page</button><button onClick={() => navigate('/transactions')}>Ordinary Transactions</button><button onClick={() => navigate('/transactions/pending')}>Pending route</button><button onClick={() => navigate('/holdings')}>Ordinary Holdings</button><button onClick={() => setActivePortfolio(2)}>Switch scope</button></>;
}
function mount(initial = '/holdings', actor = user) {
    return render(<MemoryRouter initialEntries={[initial]}><AuthContext.Provider value={{ loading: false, isAuthenticated: true, user: actor }}>
        <PortfolioProvider><NotificationProvider><KiteConnectionProvider user={actor}>
            <Probe /><ExecutionSafetyControls user={actor} /><ContextualNotesContent /><Routes>
                <Route path="/other" element={<p>Other page</p>} /><Route path="/holdings" element={<HoldingsPage />} />
                <Route path="/transactions" element={<TransactionsPage />} /><Route path="/transactions/pending" element={<TransactionsPage />} />
            </Routes>
        </KiteConnectionProvider></NotificationProvider></PortfolioProvider>
    </AuthContext.Provider></MemoryRouter>);
}
beforeEach(() => {
    holding.stock.exchange = 'BSE'; holding.stock.is_dual_listed = false;
    clearPendingTransactionRequest(7, 1); clearPendingTransactionRequest(7, 2);
    sessionStorage.setItem('portfolio_active_id', '1');
    Element.prototype.scrollIntoView = vi.fn();
    api.get.mockImplementation(async (path) => {
        if (path === '/portfolios') return { data: { data: portfolios } };
        if (path === '/holdings') return { data: { data: [holding] } };
        if (path === '/v1/execution/state') return { data: { data: { execution_state: 'normal' } } };
        if (path === '/v1/execution/mode') return { data: { data: { execution_mode: 'manual' } } };
        if (path === '/contextual-notes') return { data: { data: [{ id: 6, body: 'Keep holdings note' }] } };
        if (path === '/v1/broker/status') return { data: { data: { configured: true, connected: true, usable: true } } };
        return { data: { data: [] } };
    });
});
afterEach(() => { cleanup(); vi.useRealTimers(); });

async function openSale(confirm = true) {
    await screen.findByText('AAA');
    fireEvent.click(screen.getByRole('button', { name: 'Sell', exact: true }));
    expect(await screen.findByText('Add Transaction')).toBeVisible();
    expect(screen.getByTestId('path')).toHaveTextContent('/transactions');
    expect(screen.getByLabelText('Stock')).toHaveValue('AAA — Alpha');
    const checkbox = screen.getByRole('checkbox', { name: 'I confirm the execution venue from my contract note' });
    if (confirm && !checkbox.disabled) fireEvent.click(checkbox);
}

it('navigates into the existing form with zero new requests or draft-storage writes through polling, focus and edits', async () => {
    vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] });
    mount(); await screen.findByText('AAA');
    await waitFor(() => expect(screen.getByLabelText('Contextual note')).toHaveValue('Keep holdings note'));
    const calls = api.get.mock.calls.length;
    const storage = JSON.stringify({ ...sessionStorage });
    await openSale();
    expect(isLocalSellOpen()).toBe(true);
    expect(screen.getByText('Last known: Normal')).toBeVisible();
    expect(screen.getByRole('button', { name: 'Emergency Kite disconnect' })).toBeEnabled();
    expect(screen.getByLabelText('Quantity')).toHaveValue('4');
    expect(screen.getByLabelText('Price')).toHaveValue('14');
    expect(screen.getByText(/Owner: Strategy 9/)).toBeVisible();
    expect(screen.getByText('Calculated on submit')).toBeVisible();
    expect(screen.queryByText('Transaction history loaded')).toBeNull();
    expect(screen.queryByLabelText('Contextual note')).toBeNull();
    expect(screen.getByRole('button', { name: 'Bulk (CSV)' })).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'Execution notes' } });
    await act(async () => {
        vi.advanceTimersByTime(180000);
        window.dispatchEvent(new Event('focus'));
        document.dispatchEvent(new Event('visibilitychange'));
        window.dispatchEvent(new Event('kite-connection-refresh'));
    });
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
    expect(api.post).not.toHaveBeenCalled(); expect(api.put).not.toHaveBeenCalled(); expect(api.delete).not.toHaveBeenCalled();
    expect(JSON.stringify({ ...sessionStorage })).toBe(storage);
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    await screen.findByText('AAA');
    expect(isLocalSellOpen()).toBe(true);
    expect(screen.getByRole('region', { name: 'Holdings snapshot' })).toBeVisible();
    expect(screen.queryByLabelText('Contextual note')).toBeNull();
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
    expect(api.post).not.toHaveBeenCalled();
});

it.each([['NSE', false], ['BSE', false], ['BSE', true]])('retains %s venue (dual listed: %s) from navigation through submit and retry', async (exchange, dual) => {
    holding.stock.exchange = exchange; holding.stock.is_dual_listed = dual;
    api.post.mockRejectedValueOnce(new Error('lost response')).mockResolvedValueOnce({ data: { data: { id: 51, fees: '2.50' } } });
    mount(); await openSale();
    expect(within(screen.getByRole('group', { name: 'Execution venue' })).getByRole('button', { name: exchange })).toHaveAttribute('aria-pressed', 'true');
    const calls = api.get.mock.calls.length;
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'Execution notes' } });
    fireEvent.change(screen.getByLabelText('Quantity'), { target: { value: '2' } });
    fireEvent.change(screen.getByLabelText('Price'), { target: { value: '17.25' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    const retry = await screen.findByRole('button', { name: 'Retry same transaction' });
    await waitFor(() => expect(retry).toBeEnabled());
    const first = api.post.mock.calls[0];
    expect(first[1]).toMatchObject({ stock_id: 42, owner_key: 'strategy:9', type: 'sell', quantity: 2, price: 17.25, execution_exchange: exchange, notes: 'Execution notes' });
    expect(first[1]).not.toHaveProperty('fees');
    expect(first[2]).toMatchObject({ expectedScope: { userId: '7', portfolioId: '1' } });
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    fireEvent.click(retry);
    await screen.findByText(/Transaction recorded. Fees: 2.50/);
    expect(api.post.mock.calls[1]).toEqual(first);
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
});

it('invalidates the form on a portfolio switch without loading transaction data or submitting stale values', async () => {
    mount(); await openSale(); const calls = api.get.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Switch scope' }));
    expect(await screen.findByText(/This sale draft expired/)).toBeVisible();
    expect(screen.queryByLabelText('Notes')).toBeNull();
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
    expect(api.post).not.toHaveBeenCalled();
});

it('does not turn an expired history handle into ordinary Transactions reads', async () => {
    mount({ pathname: '/transactions', state: { localSellId: 'expired' } });
    expect(await screen.findByText(/This sale draft expired/)).toBeVisible();
    await act(async () => {});
    expect(api.get.mock.calls.some(([path]) => ['/transactions', '/holdings', '/settings', '/contextual-notes'].includes(path))).toBe(false);
    expect(api.post).not.toHaveBeenCalled();
});

it('keeps the synchronous submit guard and unlocks editable details after definitive validation failure', async () => {
    let reject;
    api.post.mockImplementationOnce(() => new Promise((_, no) => { reject = no; }));
    mount(); await openSale();
    const form = screen.getByRole('button', { name: 'Save Transaction' }).closest('form');
    fireEvent.submit(form); fireEvent.submit(form);
    expect(api.post).toHaveBeenCalledTimes(1);
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    await act(async () => { reject({ response: { status: 422, data: { message: 'Quantity no longer available.' } } }); });
    expect(await screen.findByRole('alert')).toHaveTextContent('Quantity no longer available.');
    expect(screen.getByLabelText('Notes')).toBeEnabled();
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeEnabled();
});

it.each([undefined, 'NSE/BSE', 'UNKNOWN'])('requires an explicit venue for unresolved holding exchange %s', async (exchange) => {
    holding.stock.exchange = exchange;
    api.post.mockResolvedValueOnce({ data: { data: { id: 52, fees: '1.25' } } });
    mount(); await openSale();
    const venue = within(screen.getByRole('group', { name: 'Execution venue' }));
    for (const label of ['NSE', 'BSE']) expect(venue.getByRole('button', { name: label })).toHaveAttribute('aria-pressed', 'false');
    const submit = screen.getByRole('button', { name: 'Save Transaction' });
    expect(submit).toBeDisabled();
    fireEvent.submit(submit.closest('form'));
    expect(api.post).not.toHaveBeenCalled();
    fireEvent.click(venue.getByRole('button', { name: 'BSE' }));
    expect(submit).toBeDisabled();
    fireEvent.click(screen.getByRole('checkbox', { name: 'I confirm the execution venue from my contract note' }));
    expect(submit).toBeEnabled();
    fireEvent.click(submit);
    await screen.findByText(/Transaction recorded/);
    expect(api.post.mock.calls[0][1].execution_exchange).toBe('BSE');
});

it('requires venue confirmation and invalidates it when the suggested listing venue changes', async () => {
    holding.stock.exchange = 'NSE'; holding.stock.is_dual_listed = true;
    api.post.mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale(false);
    const save = screen.getByRole('button', { name: 'Save Transaction' });
    expect(save).toBeDisabled(); fireEvent.submit(save.closest('form'));
    expect(api.post).not.toHaveBeenCalled();
    const confirm = screen.getByRole('checkbox', { name: 'I confirm the execution venue from my contract note' });
    fireEvent.click(confirm); expect(save).toBeEnabled();
    fireEvent.click(within(screen.getByRole('group', { name: 'Execution venue' })).getByRole('button', { name: 'BSE' }));
    expect(confirm).not.toBeChecked(); expect(save).toBeDisabled();
    fireEvent.click(confirm); fireEvent.click(save);
    await screen.findByText(/Transaction recorded/);
    expect(api.post.mock.calls[0][1]).toMatchObject({ execution_exchange: 'BSE' });
    expect(api.post.mock.calls[0][1]).not.toHaveProperty('execution_venue_confirmed');
});

it('retains saved partial-sale guards across ordinary same-route and pending navigation', async () => {
    api.post.mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale();
    fireEvent.change(screen.getByLabelText('Quantity'), { target: { value: '2' } });
    const calls = api.get.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await screen.findByText(/Transaction recorded/);
    for (const name of ['Ordinary Transactions', 'Pending route']) {
        fireEvent.click(screen.getByRole('button', { name }));
        expect(screen.getByTestId('path')).toHaveTextContent('/transactions');
        const save = screen.getByRole('button', { name: 'Save Transaction' });
        expect(save).toBeDisabled();
        fireEvent.submit(save.closest('form'));
    }
    expect(api.post).toHaveBeenCalledTimes(1); expect(api.get.mock.calls.slice(calls)).toEqual([]);
    fireEvent.click(screen.getByRole('button', { name: 'Ordinary Holdings' }));
    expect(screen.getByRole('region', { name: 'Holdings snapshot' })).toHaveTextContent('does not include its effects');
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
    fireEvent.click(screen.getByRole('button', { name: 'Return to sale' }));
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
    expect(screen.getByLabelText('Quantity')).toHaveValue('2');
});

it('keeps exact pending payload through same-route navigation, snapshot cancellation and reload restoration', async () => {
    api.post.mockRejectedValueOnce(new Error('committed but response lost')).mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale();
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'Exact retry note' } });
    fireEvent.click(screen.getByRole('button', { name: 'Ordinary Transactions' }));
    expect(screen.getByLabelText('Notes')).toHaveValue('Exact retry note');
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await screen.findByRole('button', { name: 'Retry same transaction' });
    const first = api.post.mock.calls[0];
    const state = JSON.parse(screen.getByTestId('route-state').textContent);
    fireEvent.click(screen.getByRole('button', { name: 'Ordinary Transactions' }));
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    expect(screen.getByRole('region', { name: 'Holdings snapshot' })).toBeVisible();
    cleanup(); discardLocalSellDraft(state.localSellId);
    mount({ pathname: '/transactions', state });
    await screen.findByRole('button', { name: 'Retry same transaction' });
    expect(screen.getByLabelText('Notes')).toHaveValue('Exact retry note');
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Retry same transaction' }));
    await screen.findByText(/Transaction recorded/);
    expect(api.post.mock.calls[1]).toEqual(first);
});

it('does not reset the in-flight guard or response ownership on same-route state removal', async () => {
    let resolve;
    api.post.mockImplementationOnce(() => new Promise((yes) => { resolve = yes; }));
    mount(); await openSale();
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    const calls = api.get.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Ordinary Transactions' }));
    fireEvent.click(screen.getByRole('button', { name: 'Pending route' }));
    const form = screen.getByLabelText('Notes').closest('form');
    fireEvent.submit(form);
    expect(api.post).toHaveBeenCalledTimes(1);
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    await act(async () => resolve({ data: { data: { id: 51, fees: '1.25' } } }));
    expect(await screen.findByText(/Transaction recorded/)).toBeVisible();
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
});

it('hides the retained holdings snapshot after a portfolio change', async () => {
    mount(); await openSale();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    expect(screen.getByRole('region', { name: 'Holdings snapshot' })).toHaveTextContent('AAA');
    const calls = api.get.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Switch scope' }));
    expect(screen.getByRole('region', { name: 'Holdings snapshot' })).not.toHaveTextContent('AAA');
    expect(screen.queryByRole('button', { name: 'Return to sale' })).toBeNull();
    expect(api.get.mock.calls.slice(calls)).toEqual([]);
});

it('finishes cancellation directly into normal Holdings, including after invalidation', async () => {
    mount(); await openSale();
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    fireEvent.click(screen.getByRole('button', { name: 'Switch scope' }));
    expect(screen.queryByRole('button', { name: 'Return to sale' })).toBeNull();
    const calls = api.get.mock.calls.length;
    fireEvent.click(screen.getByRole('button', { name: 'Finish and open Holdings' }));
    await screen.findByRole('button', { name: 'Sell', exact: true });
    expect(isLocalSellOpen()).toBe(false);
    expect(api.get.mock.calls.slice(calls).some(([path]) => path === '/holdings')).toBe(true);
    expect(api.post).not.toHaveBeenCalled();
});

it('finishes to a clean normal Transactions form while keeping an exact retry reachable', async () => {
    api.post.mockRejectedValueOnce(new Error('response lost')).mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale();
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'Original confirmed sale' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await screen.findByRole('button', { name: 'Retry same transaction' });
    const first = api.post.mock.calls[0];
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    fireEvent.click(screen.getByRole('button', { name: 'Finish and open Transactions' }));
    expect(isLocalSellOpen()).toBe(false);
    expect(screen.getByLabelText('Notes')).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Resume exact sale retry' }));
    expect(screen.getByLabelText('Notes')).toHaveValue('Original confirmed sale');
    expect(screen.getByLabelText('Notes')).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Retry same transaction' }));
    await screen.findByText(/Transaction recorded/);
    expect(api.post.mock.calls[1]).toEqual(first);
});

it('keeps Sell disabled until earlier business responses settle', async () => {
    const { trackOperationWork } = await import('../../../resources/js/src/utils/operationRequests');
    const finish = trackOperationWork();
    try {
        mount(); await screen.findByText('AAA');
        expect(screen.getByRole('button', { name: 'Sell', exact: true })).toBeDisabled();
        fireEvent.click(screen.getByRole('button', { name: 'Sell', exact: true }));
        expect(screen.getByTestId('path')).toHaveTextContent('/holdings');
        act(() => finish());
        await openSale();
    } finally { finish(); }
});

it('blocks retry admission and history re-entry until a real delayed business write settles', async () => {
    const { default: realApi } = await vi.importActual('../../../resources/js/src/api');
    api.post.mockRejectedValueOnce(new Error('response lost')).mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale();
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'Preserve admission retry' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    await screen.findByRole('button', { name: 'Retry same transaction' });
    const first = api.post.mock.calls[0];
    fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
    fireEvent.click(screen.getByRole('button', { name: 'Finish and open Transactions' }));
    let finish;
    const pendingRead = realApi.post('/transactions', {}, { adapter: config => new Promise(resolve => {
        finish = () => resolve({ config, data: { data: [] }, headers: {}, status: 200 });
    }) });
    await waitFor(() => expect(finish).toBeDefined());
    expect(screen.getByRole('button', { name: 'Resume exact sale retry' })).toBeDisabled();
    fireEvent.click(screen.getByRole('button', { name: 'Resume exact sale retry' }));
    expect(screen.getByLabelText('Notes')).toHaveValue('');
    fireEvent.click(screen.getByRole('button', { name: 'History back' }));
    expect(screen.getByRole('region', { name: 'Preparing sale' })).toBeVisible();
    expect(screen.queryByRole('button', { name: 'Retry same transaction' })).toBeNull();
    expect(api.post).toHaveBeenCalledTimes(1);
    await act(async () => { finish(); await pendingRead; });
    expect(await screen.findByRole('button', { name: 'Retry same transaction' })).toBeEnabled();
    expect(screen.getByLabelText('Notes')).toHaveValue('Preserve admission retry');
    fireEvent.click(screen.getByRole('button', { name: 'Retry same transaction' }));
    await screen.findByText(/Transaction recorded/);
    expect(api.post.mock.calls[1]).toEqual(first);
});

it.each(['confirmed', 'uncertain'])('keeps a %s write safe when its form unmounts and history returns before settlement', async outcome => {
    let resolve, reject;
    api.post.mockImplementationOnce(() => new Promise((yes, no) => { resolve = yes; reject = no; }))
        .mockResolvedValueOnce({ data: { data: { id: 51, fees: '1.25' } } });
    mount(); await openSale();
    fireEvent.change(screen.getByLabelText('Quantity'), { target: { value: '2' } });
    fireEvent.change(screen.getByLabelText('Notes'), { target: { value: 'One partial sale' } });
    fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
    const first = api.post.mock.calls[0];
    fireEvent.click(screen.getByRole('button', { name: 'Leave sale page' }));
    fireEvent.click(screen.getByRole('button', { name: 'History back' }));
    expect(screen.getByRole('region', { name: 'Preparing sale' })).toBeVisible();
    expect(screen.queryByLabelText('Notes')).toBeNull();
    await act(async () => outcome === 'confirmed'
        ? resolve({ data: { data: { id: 51, fees: '1.25' } } }) : reject(new Error('response lost')));
    if (outcome === 'confirmed') {
        expect(await screen.findByText(/Transaction recorded/)).toBeVisible();
        expect(screen.getByRole('button', { name: 'Save Transaction' })).toBeDisabled();
        fireEvent.submit(screen.getByLabelText('Notes').closest('form'));
        expect(api.post).toHaveBeenCalledTimes(1);
    } else {
        fireEvent.click(await screen.findByRole('button', { name: 'Retry same transaction' }));
        await screen.findByText(/Transaction recorded/);
        expect(api.post.mock.calls[1]).toEqual(first);
    }
    expect(screen.getByLabelText('Notes')).toHaveValue('One partial sale');
});

it('does not disable Sell or exact retry because collector-only delivery is pending', async () => {
    const { trackOperationWork, outstandingDiagnosticWork } = await import('../../../resources/js/src/utils/operationRequests');
    const finish = trackOperationWork({ diagnostic: true });
    try {
        api.post.mockRejectedValueOnce(new Error('response lost'));
        mount(); await openSale();
        expect(outstandingDiagnosticWork()).toBe(1);
        fireEvent.click(screen.getByRole('button', { name: 'Save Transaction' }));
        await screen.findByRole('button', { name: 'Retry same transaction' });
        fireEvent.click(screen.getByRole('button', { name: 'Cancel sell' }));
        fireEvent.click(screen.getByRole('button', { name: 'Finish and open Transactions' }));
        expect(screen.getByRole('button', { name: 'Resume exact sale retry' })).toBeEnabled();
        fireEvent.click(screen.getByRole('button', { name: 'Resume exact sale retry' }));
        expect(screen.getByRole('button', { name: 'Retry same transaction' })).toBeEnabled();
        expect(outstandingDiagnosticWork()).toBe(1);
    } finally { finish(); }
});
