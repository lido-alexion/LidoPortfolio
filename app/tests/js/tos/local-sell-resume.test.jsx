import React from 'react';
import { afterEach, expect, it, vi } from 'vitest';
import { cleanup, fireEvent, render, screen, waitFor } from '@testing-library/react';
import axios from 'axios';
import api from '../../../resources/js/src/api';
import SellResumeGate from '../../../resources/js/src/components/SellResumeGate';
import { AuthProvider, useAuth } from '../../../resources/js/src/context/AuthContext';
import { PortfolioProvider, usePortfolio } from '../../../resources/js/src/context/PortfolioContext';
import { pauseForLocalSell } from '../../../resources/js/src/utils/localSellActivity';

vi.unmock('../../../resources/js/src/auth/csrf');

const bootstrap = { user: { id: 7, default_portfolio_id: 1 }, portfolios: [{ id: 1, name: 'Main', is_default: true }], token: 'resumed-token' };
afterEach(() => { cleanup(); vi.restoreAllMocks(); });

it('requires explicit authorization and prevents double session-renewal posts', async () => {
    let resolve;
    const post = vi.spyOn(axios, 'post').mockImplementation(() => new Promise(done => { resolve = done; }));
    const resumed = vi.fn();
    render(<SellResumeGate onResume={resumed} />);
    expect(post).not.toHaveBeenCalled();
    expect(api.get).not.toHaveBeenCalled();
    const button = screen.getByRole('button', { name: 'Verify session and resume' });
    fireEvent.click(button); fireEvent.click(button);
    expect(post).toHaveBeenCalledTimes(1);
    expect(post.mock.calls[0][0]).toMatch(/\/api\/auth\/sell-resume$/);
    resolve({ data: bootstrap });
    await waitFor(() => expect(resumed).toHaveBeenCalledWith(bootstrap));
});

it('shows failed renewal and does not fall back to mutating GET bootstrap', async () => {
    vi.spyOn(axios, 'post').mockRejectedValue({ response: { status: 419, headers: { 'x-request-id': 'synthetic-ref' } } });
    const resumed = vi.fn();
    render(<SellResumeGate onResume={resumed} />);
    fireEvent.click(screen.getByRole('button', { name: 'Verify session and resume' }));
    expect(await screen.findByRole('alert')).toHaveTextContent('419');
    expect(screen.getByRole('alert')).toHaveTextContent('synthetic-ref');
    expect(resumed).not.toHaveBeenCalled();
    expect(api.get).not.toHaveBeenCalled();
});

it('hydrates real auth and portfolio providers from authorized bootstrap without further GETs', async () => {
    const release = pauseForLocalSell('resume-test');
    sessionStorage.setItem('portfolio_active_id', '1');
    function Probe() {
        const { user, loading } = useAuth();
        const { activePortfolio } = usePortfolio();
        return <output>{!loading && user?.id}:{activePortfolio?.name}</output>;
    }
    try {
        render(<AuthProvider initialBootstrap={bootstrap}><PortfolioProvider initialBootstrap={bootstrap}><Probe /></PortfolioProvider></AuthProvider>);
        expect(await screen.findByText('7:Main')).toBeVisible();
        expect(api.get).not.toHaveBeenCalled();
    } finally { release(); }
});

it('rejects a resume response when account identity changes while it is in flight', async () => {
    sessionStorage.setItem('stox_auth_session_user_id', '7');
    let resolve;
    vi.spyOn(axios, 'post').mockImplementation(() => new Promise(done => { resolve = done; }));
    const resumed = vi.fn();
    render(<SellResumeGate onResume={resumed} />);
    fireEvent.click(screen.getByRole('button', { name: 'Verify session and resume' }));
    sessionStorage.setItem('stox_auth_session_user_id', '8');
    resolve({ data: bootstrap });
    expect(await screen.findByRole('alert')).toHaveTextContent('Session verification failed');
    expect(resumed).not.toHaveBeenCalled();
    expect(api.get).not.toHaveBeenCalled();
});
