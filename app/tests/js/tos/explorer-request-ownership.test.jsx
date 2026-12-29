import React from 'react';
import { Link, MemoryRouter, useLocation } from 'react-router-dom';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vitest';
import StockExplorerPage from '../../../resources/js/src/pages/StockExplorerPage.jsx';
import { apiMock } from './helpers/mockApi.js';

vi.mock('../../../resources/js/src/components/AnalyseStockButton', () => ({ default: () => null }));

const stocks = [
    { id: 42, symbol: 'TCS', exchange: 'NSE', name: 'Synthetic NSE listing' },
    { id: 43, symbol: 'TCS', exchange: 'BSE', name: 'Synthetic BSE listing' },
    { id: 44, symbol: 'OTHER', exchange: 'NSE', name: 'Synthetic other stock' },
];
const deferred = () => {
    let resolve, reject;
    const promise = new Promise((yes, no) => { resolve = yes; reject = no; });
    return { promise, resolve, reject };
};
const result = (symbol, benchmark, close) => ({ data: { data: {
    stock: { id: 42, symbol }, benchmark: { symbol: benchmark, latest_close: 100 }, latest_close: close,
    period_closes: Object.fromEntries([1, 3, 6, 12].map(month => [`${month}m`, { stock_start_close: 100, benchmark_start_close: 100 }])),
    chart: [], normalized_gain_chart: [],
} } });
const failure = { response: { status: 422, data: { message: 'Obsolete synthetic failure' } } };
function Location() { return <output data-testid="location">{useLocation().search}</output>; }
const mount = (entry = '/explorer?symbol=TCS&benchmark=NIFTY50') => render(
    <MemoryRouter initialEntries={[entry]}>
        <Location />
        <Link to="/explorer?symbol=OTHER&benchmark=NIFTY50">Other symbol</Link>
        <Link to="/explorer?symbol=TCS&benchmark=NIFTY50">Original symbol</Link>
        <Link to="/explorer">Empty explorer</Link>
        <StockExplorerPage />
    </MemoryRouter>,
);

beforeEach(() => {
    apiMock.get.mockImplementation(async (path, config) => ({ data: { data: path === '/indexes'
        ? { primary_symbol: 'NIFTY50', indexes: [
            { symbol: 'NIFTY50', name: 'Nifty 50', exchange: 'NSE' },
            { symbol: 'SENSEX', name: 'Sensex', exchange: 'BSE' },
        ] }
        : stocks.filter(stock => stock.symbol === config?.params?.q) } }));
    apiMock.post.mockRejectedValue(failure);
});

it.each([
    ['navigation', 'success', 'before'], ['navigation', 'success', 'after'],
    ['navigation', '422', 'before'], ['navigation', '422', 'after'],
    ['benchmark', 'success', 'before'], ['benchmark', 'success', 'after'],
    ['benchmark', '422', 'before'], ['benchmark', '422', 'after'],
])('ignores stale %s %s completion %s the new result', async (change, outcome, order) => {
    const old = deferred(), current = deferred();
    apiMock.post.mockReturnValueOnce(old.promise).mockReturnValueOnce(current.promise);
    const toast = vi.fn();
    window.addEventListener('portfolio-toast', toast);
    try {
        mount();
        await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
        if (change === 'navigation') await userEvent.click(screen.getByText('Other symbol'));
        else fireEvent.change(screen.getByLabelText('Benchmark index'), { target: { value: 'SENSEX' } });
        await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
        const completeOld = async () => act(async () => {
            if (outcome === 'success') old.resolve(result('TCS', 'NIFTY50', 111));
            else old.reject(failure);
        });
        if (order === 'before') {
            await completeOld();
            expect(screen.getByText('Running analysis…')).toBeVisible();
            expect(screen.queryByText('Latest close')).not.toBeInTheDocument();
        }
        await act(async () => current.resolve(result(change === 'navigation' ? 'OTHER' : 'TCS', change === 'benchmark' ? 'SENSEX' : 'NIFTY50', 222)));
        if (order === 'after') await completeOld();
        expect(screen.getByText('Latest close').parentElement).toHaveTextContent('222.00');
        expect(screen.queryByText('Running analysis…')).not.toBeInTheDocument();
        expect(screen.queryByText('Manual Relative Strength Input')).not.toBeInTheDocument();
        expect(toast).not.toHaveBeenCalled();
    } finally {
        window.removeEventListener('portfolio-toast', toast);
    }
});

it('invalidates an old POST while the new symbol lookup is still pending', async () => {
    const old = deferred(), lookup = deferred();
    apiMock.post.mockReturnValue(old.promise);
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => config?.params?.q === 'OTHER' ? lookup.promise : normalGet(path, config));
    mount();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    await userEvent.click(screen.getByText('Other symbol'));
    await act(async () => old.resolve(result('TCS', 'NIFTY50', 111)));
    expect(screen.queryByText('Latest close')).not.toBeInTheDocument();
    expect(screen.getByText('Running analysis…')).toBeVisible();
});

it('clears scope and rejects late results when navigating to an empty Explorer', async () => {
    const old = deferred();
    apiMock.post.mockReturnValue(old.promise);
    mount();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    await userEvent.click(screen.getByText('Empty explorer'));
    await act(async () => old.resolve(result('TCS', 'NIFTY50', 111)));
    expect(screen.queryByText('Latest close')).not.toBeInTheDocument();
    expect(screen.queryByText('Running analysis…')).not.toBeInTheDocument();
    expect(screen.getByPlaceholderText('Search symbol or company (min 2 chars)')).toHaveValue('');
});

it('ignores an obsolete request even after navigating back to the same symbol', async () => {
    const first = deferred(), second = deferred(), third = deferred();
    apiMock.post.mockReturnValueOnce(first.promise).mockReturnValueOnce(second.promise).mockReturnValueOnce(third.promise);
    mount();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    await userEvent.click(screen.getByText('Other symbol'));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    await userEvent.click(screen.getByText('Original symbol'));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(3));
    await act(async () => third.resolve(result('TCS', 'NIFTY50', 333)));
    await act(async () => first.resolve(result('TCS', 'NIFTY50', 111)));
    expect(screen.getByText('Latest close').parentElement).toHaveTextContent('333.00');
});

it('preserves an explicitly selected BSE listing across analysis, benchmark changes and retries', async () => {
    mount('/explorer');
    fireEvent.change(screen.getByPlaceholderText('Search symbol or company (min 2 chars)'), { target: { value: 'TCS' } });
    await userEvent.click(await screen.findByRole('button', { name: /TCS BSE Synthetic BSE listing/ }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    expect(apiMock.post.mock.calls[0][1].exchange).toBe('BSE');
    expect(screen.getByTestId('location')).toHaveTextContent('exchange=BSE');
    fireEvent.change(screen.getByLabelText('Benchmark index'), { target: { value: 'SENSEX' } });
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(apiMock.post.mock.calls[1][1]).toMatchObject({ exchange: 'BSE', benchmark_symbol: 'SENSEX' });
    await userEvent.click(await screen.findByRole('button', { name: 'Calculate relative strength', exact: true }));
    expect(apiMock.post).toHaveBeenCalledTimes(3);
    expect(apiMock.post.mock.calls[2][1].exchange).toBe('BSE');
});

it.each([['', 'NSE'], ['&exchange=BSE', 'BSE']])('restores a deep link with exchange hint %s as %s', async (query, exchange) => {
    mount(`/explorer?symbol=TCS&benchmark=NIFTY50${query}`);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    expect(apiMock.post.mock.calls[0][1].exchange).toBe(exchange);
});

it('does not toast a late failure after unmount', async () => {
    const old = deferred(), toast = vi.fn();
    apiMock.post.mockReturnValue(old.promise);
    const view = mount();
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    view.unmount();
    window.addEventListener('portfolio-toast', toast);
    try {
        await act(async () => old.reject(failure));
        expect(toast).not.toHaveBeenCalled();
    } finally {
        window.removeEventListener('portfolio-toast', toast);
    }
});

it.each(['success', '422'])('invalidates a direct same-scope retry on navigation, including late %s', async (outcome) => {
    const retry = deferred(), next = deferred();
    apiMock.post.mockResolvedValueOnce(result('TCS', 'NIFTY50', 100)).mockReturnValueOnce(retry.promise).mockReturnValueOnce(next.promise);
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=NSE');
    await screen.findByText('Latest close');
    await userEvent.click(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }));
    expect(apiMock.post).toHaveBeenCalledTimes(2);
    await userEvent.click(screen.getByText('Other symbol'));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(3));
    const toast = vi.fn();
    window.addEventListener('portfolio-toast', toast);
    try {
        await act(async () => {
            if (outcome === 'success') retry.resolve(result('TCS', 'NIFTY50', 111));
            else retry.reject(failure);
        });
        expect(toast).not.toHaveBeenCalled();
        expect(screen.getByText('Running analysis…')).toBeVisible();
        expect(screen.queryByText('Latest close')).not.toBeInTheDocument();
        await act(async () => next.resolve(result('OTHER', 'NIFTY50', 222)));
        expect(screen.getByText('Latest close').parentElement).toHaveTextContent('222.00');
    } finally {
        window.removeEventListener('portfolio-toast', toast);
    }
});

it('includes the exchange in same-symbol request identity and rejects the old listing response', async () => {
    const bse = deferred(), nse = deferred();
    apiMock.post.mockReturnValueOnce(bse.promise).mockReturnValueOnce(nse.promise);
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    const input = screen.getByPlaceholderText('Search symbol or company (min 2 chars)');
    await userEvent.clear(input);
    await userEvent.type(input, 'TCS');
    await userEvent.click(await screen.findByRole('button', { name: /TCS NSE Synthetic NSE listing/ }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(apiMock.post.mock.calls.map(call => call[1].exchange)).toEqual(['BSE', 'NSE']);
    await act(async () => nse.resolve(result('TCS', 'NIFTY50', 222)));
    await act(async () => bse.resolve(result('TCS', 'NIFTY50', 111)));
    expect(screen.getByText('Latest close').parentElement).toHaveTextContent('222.00');
});

it('does not silently substitute NSE when an explicitly requested BSE listing is absent from search', async () => {
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => path === '/stocks/search'
        ? Promise.resolve({ data: { data: [stocks[0]] } }) : normalGet(path, config));
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    expect(apiMock.post.mock.calls[0][1].exchange).toBe('BSE');
});

it('preserves a typed symbol when a late catalog response changes the primary benchmark', async () => {
    const catalog = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => path === '/indexes' ? catalog.promise : normalGet(path, config));
    mount('/explorer');
    fireEvent.change(screen.getByPlaceholderText('Search symbol or company (min 2 chars)'), { target: { value: 'TCS' } });
    await act(async () => catalog.resolve({ data: { data: { primary_symbol: 'SENSEX', indexes: [{ symbol: 'SENSEX', name: 'Sensex', exchange: 'BSE' }] } } }));
    expect(screen.getByPlaceholderText('Search symbol or company (min 2 chars)')).toHaveValue('TCS');
    expect(apiMock.post).not.toHaveBeenCalled();
});

it.each(['submit', 'benchmark'])('keeps newer typed input authoritative after an old lookup completes, then %s', async (action) => {
    const lookup = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => config?.params?.q === 'TCS'
        ? lookup.promise : normalGet(path, config));
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    await waitFor(() => expect(apiMock.get).toHaveBeenCalledWith('/stocks/search', expect.objectContaining({ params: { q: 'TCS', limit: 20 } })));
    const input = screen.getByPlaceholderText('Search symbol or company (min 2 chars)');
    fireEvent.change(input, { target: { value: 'OTHER' } });
    await act(async () => lookup.resolve({ data: { data: stocks.filter(stock => stock.symbol === 'TCS') } }));
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    expect(input).toHaveValue('OTHER');
    if (action === 'submit') await userEvent.click(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }));
    else fireEvent.change(screen.getByLabelText('Benchmark index'), { target: { value: 'SENSEX' } });
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(apiMock.post.mock.calls.map(call => call[1].symbol)).toEqual(['TCS', 'OTHER']);
    expect(apiMock.post.mock.calls[1][1]).toMatchObject({
        symbol: 'OTHER', exchange: 'NSE', benchmark_symbol: action === 'benchmark' ? 'SENSEX' : 'NIFTY50',
    });
    expect(input).toHaveValue('OTHER');
});

it('does not restore a cleared selection when its old lookup completes', async () => {
    const lookup = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => config?.params?.q === 'TCS'
        ? lookup.promise : normalGet(path, config));
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    const input = screen.getByPlaceholderText('Search symbol or company (min 2 chars)');
    await userEvent.clear(input);
    await act(async () => lookup.resolve({ data: { data: stocks } }));
    expect(input).toHaveValue('');
    expect(screen.getByRole('button', { name: 'Calculate relative strength', exact: true })).toBeDisabled();
    fireEvent.change(screen.getByLabelText('Benchmark index'), { target: { value: 'SENSEX' } });
    await act(async () => {});
    expect(apiMock.post).toHaveBeenCalledTimes(1);
});

it('does not restore selection after edits return to the same symbol during lookup', async () => {
    const lookup = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => config?.params?.q === 'TCS'
        ? lookup.promise : normalGet(path, config));
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    const input = screen.getByPlaceholderText('Search symbol or company (min 2 chars)');
    fireEvent.change(input, { target: { value: 'OTHER' } });
    fireEvent.change(input, { target: { value: 'TCS' } });
    await act(async () => lookup.resolve({ data: { data: stocks } }));
    expect(input).toHaveValue('TCS');
    expect(screen.queryByText('TCS · BSE')).not.toBeInTheDocument();
});

it('does not restore the URL stock when a catalog change restarts lookup after a newer edit', async () => {
    const catalog = deferred(), firstLookup = deferred(), secondLookup = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    let lookupCount = 0;
    apiMock.get.mockImplementation((path, config) => {
        if (path === '/indexes') return catalog.promise;
        if (config?.params?.q === 'TCS') return ++lookupCount === 1 ? firstLookup.promise : secondLookup.promise;
        return normalGet(path, config);
    });
    mount('/explorer?symbol=TCS&exchange=BSE');
    await waitFor(() => expect(lookupCount).toBe(1));
    const input = screen.getByPlaceholderText('Search symbol or company (min 2 chars)');
    fireEvent.change(input, { target: { value: 'OTHER' } });
    await act(async () => catalog.resolve({ data: { data: { primary_symbol: 'SENSEX', indexes: [{ symbol: 'SENSEX', name: 'Sensex', exchange: 'BSE' }] } } }));
    await waitFor(() => expect(lookupCount).toBe(2));
    await act(async () => {
        firstLookup.resolve({ data: { data: stocks } });
        secondLookup.resolve({ data: { data: stocks } });
    });
    expect(input).toHaveValue('OTHER');
    await userEvent.click(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    expect(apiMock.post.mock.calls[1][1]).toMatchObject({ symbol: 'OTHER', exchange: 'NSE', benchmark_symbol: 'SENSEX' });
});

it('still resolves the selected listing when the input has not been edited during lookup', async () => {
    const lookup = deferred();
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => config?.params?.q === 'TCS'
        ? lookup.promise : normalGet(path, config));
    mount('/explorer?symbol=TCS&benchmark=NIFTY50&exchange=BSE');
    await act(async () => lookup.resolve({ data: { data: stocks } }));
    expect(screen.getByText('TCS · BSE')).toBeVisible();
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    expect(apiMock.post.mock.calls[0][1]).toMatchObject({ symbol: 'TCS', exchange: 'BSE' });
});
