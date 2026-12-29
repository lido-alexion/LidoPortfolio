import React, { StrictMode } from 'react';
import { MemoryRouter } from 'react-router-dom';
import { act, fireEvent, render, screen, waitFor } from '@testing-library/react';
import userEvent from '@testing-library/user-event';
import { beforeEach, expect, it, vi } from 'vitest';
import StockExplorerPage from '../../../resources/js/src/pages/StockExplorerPage.jsx';
import { apiMock } from './helpers/mockApi.js';

vi.mock('../../../resources/js/src/components/AnalyseStockButton', () => ({ default: () => null }));

beforeEach(() => {
    apiMock.get.mockImplementation(async path => ({ data: { data: path === '/indexes'
        ? { primary_symbol: 'NIFTY50', indexes: [{ symbol: 'NIFTY50', name: 'Nifty 50', exchange: 'NSE' }] }
        : [{ id: 42, symbol: 'TCS', exchange: 'NSE', name: 'Tata Consultancy Services' }] } }));
    apiMock.post.mockRejectedValue({ response: { status: 422, data: { message: 'History unavailable.' } } });
});

it('auto-runs a deep link after StrictMode cancels the first stock resolution and allows retry', async () => {
    render(<StrictMode><MemoryRouter initialEntries={['/explorer?symbol=TCS&benchmark=NIFTY50']}><StockExplorerPage /></MemoryRouter></StrictMode>);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledWith('/analytics/explore', {
        symbol: 'TCS', exchange: 'NSE', benchmark_symbol: 'NIFTY50', periods: [1, 3, 6, 12],
    }, { skipErrorToast: true }));
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    expect(await screen.findByText('Manual Relative Strength Input')).toBeVisible();
    await userEvent.click(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
});

it.each(['NSE', 'BSE'])('submits a newly typed %s symbol once and keeps an explicit same-symbol retry available', async (exchange) => {
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => path === '/stocks/search'
        ? Promise.resolve({ data: { data: [{ id: 42, symbol: 'TCS', exchange }] } })
        : normalGet(path, config));
    let rejectAnalysis;
    apiMock.post.mockImplementation(() => new Promise((resolve, reject) => { rejectAnalysis = reject; }));
    render(<MemoryRouter initialEntries={['/explorer']}><StockExplorerPage /></MemoryRouter>);
    fireEvent.change(screen.getByPlaceholderText('Search symbol or company (min 2 chars)'), { target: { value: 'TCS' } });
    await act(async () => {
        fireEvent.submit(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }).closest('form'));
    });
    expect(apiMock.post).toHaveBeenCalledTimes(1);
    expect(apiMock.post).toHaveBeenCalledWith('/analytics/explore', {
        symbol: 'TCS', exchange, benchmark_symbol: 'NIFTY50', periods: [1, 3, 6, 12],
    }, { skipErrorToast: true });
    await act(async () => {
        rejectAnalysis({ response: { status: 422, data: { message: 'Synthetic unavailable history.' } } });
    });
    await userEvent.click(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }));
    expect(apiMock.post).toHaveBeenCalledTimes(2);
});

it.each(['success', '422'])('reruns a deep link after %s once when the form adds its default benchmark to the URL', async (outcome) => {
    if (outcome === 'success') {
        apiMock.post.mockResolvedValue({ data: { data: {
            stock: { id: 42, symbol: 'TCS' }, benchmark: { symbol: 'NIFTY50' },
            period_closes: {}, chart: [], normalized_gain_chart: [],
        } } });
    }
    render(<MemoryRouter initialEntries={['/explorer?symbol=TCS']}><StockExplorerPage /></MemoryRouter>);
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(1));
    await userEvent.click(await screen.findByRole('button', { name: 'Calculate relative strength', exact: true }));
    await waitFor(() => expect(apiMock.post).toHaveBeenCalledTimes(2));
    await act(async () => {});
    expect(apiMock.post).toHaveBeenCalledTimes(2);
});

it('does not start another analysis while the submitted symbol is still resolving', async () => {
    let resolveStock;
    const normalGet = apiMock.get.getMockImplementation();
    apiMock.get.mockImplementation((path, config) => path === '/stocks/search'
        ? new Promise(resolve => { resolveStock = resolve; })
        : normalGet(path, config));
    render(<MemoryRouter initialEntries={['/explorer']}><StockExplorerPage /></MemoryRouter>);
    fireEvent.change(screen.getByPlaceholderText('Search symbol or company (min 2 chars)'), { target: { value: 'TCS' } });
    await act(async () => {
        fireEvent.submit(screen.getByRole('button', { name: 'Calculate relative strength', exact: true }).closest('form'));
    });
    expect(resolveStock).toBeTypeOf('function');
    expect(screen.getByRole('button', { name: 'Calculating…', exact: true })).toBeDisabled();
    await act(async () => {
        fireEvent.submit(screen.getByPlaceholderText('Search symbol or company (min 2 chars)').closest('form'));
    });
    expect(apiMock.post).not.toHaveBeenCalled();
    await act(async () => {
        resolveStock({ data: { data: [{ id: 42, symbol: 'TCS', exchange: 'NSE' }] } });
    });
    expect(apiMock.post).toHaveBeenCalledTimes(1);
});
