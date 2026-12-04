import { test, expect } from '@playwright/test';
import { journeyId, seedDeterministicJourney } from './journeyTestUtils.js';
import { installInvestorWorkflowApiMocks } from './investorWorkflowApiMocks.js';
import { TEST_PORTFOLIO } from '../js/tos/fixtures/tosApi.js';
import { createApiFailureDiagnosticCollector, installApiFailureDiagnosticBoundary, handleApiFailureDiagnostic, registerApiFailureDiagnosticAfterEach } from './apiFailureDiagnosticBoundary.js';

registerApiFailureDiagnosticAfterEach(test);



const VIEWPORTS = [{ name: 'mobile', width: 390, height: 844 }, { name: 'desktop', width: 1440, height: 900 }];
async function prepare(page, viewport, allowed) {
    await seedDeterministicJourney(page, `portfolio-cash-${viewport.name}`);
    await page.setViewportSize({ width: viewport.width, height: viewport.height });
    await installInvestorWorkflowApiMocks(page);
    const blocked = [];
    const writes = [];
    const diagnosticReports = createApiFailureDiagnosticCollector(page);
    await installApiFailureDiagnosticBoundary(page, { origin: 'http://127.0.0.1:4177', collector: diagnosticReports });
    const seal = () => page.route('**/*', async route => {
        const request = route.request(); const url = new URL(request.url());
        if (await handleApiFailureDiagnostic(route, { origin: 'http://127.0.0.1:4177', collector: diagnosticReports })) return;
        if (url.origin !== 'http://127.0.0.1:4177' || (/^(POST|PUT|PATCH|DELETE)$/.test(request.method()) && !allowed(request.method(), url.pathname))) {
            blocked.push(`${request.method()} ${url.origin}${url.pathname}`); return route.abort();
        }
        if (/^(POST|PUT|PATCH|DELETE)$/.test(request.method()) && !url.pathname.endsWith('/logs/frontend')) writes.push({ method: request.method(), path: url.pathname, payload: request.postDataJSON() });
        return route.fallback();
    });
    await page.route('**/api/replays', route => route.fulfill({ json: { data: [] } }));
    return { blocked, writes, seal };
}
function portfolioWrites(method, path) {
    return path === '/api/logs/frontend' || (method === 'POST' && /^\/api\/portfolios(?:$|\/1\/clone-as-paper$|\/2\/set-default$|\/[34]\/simulation\/(?:pause|resume)$)/.test(path)) || (method === 'PUT' && path === '/api/portfolios/3') || (method === 'DELETE' && path === '/api/portfolios/3');
}
const rowFor = (page, name) => page.locator('li.list-group-item').filter({ has: page.getByText(name, { exact: true }) });

for (const viewport of VIEWPORTS) {
    test.describe(`Portfolio and cash ${viewport.name}`, () => {
        test.use({ hasTouch: viewport.name === 'mobile' });
        test(`E2E-20 recovers portfolio creation, rename, default and confirmed deletion (${viewport.name})`, async ({ page }, testInfo) => {
            test.setTimeout(60000); journeyId(testInfo, 'E2E-20');
            const evidence = await prepare(page, viewport, portfolioWrites);
            let portfolios = [{ ...TEST_PORTFOLIO, portfolio_type: 'live' }, { id: 2, name: 'Retirement', portfolio_type: 'live', is_default: false }];
            let createFails = true; let renameFails = true; let defaultFails = true; let deleteFails = true;
            await page.route('**/api/portfolios', route => {
                if (route.request().method() === 'GET') return route.fulfill({ json: { data: portfolios } });
                expect(route.request().postDataJSON()).toEqual({ name: 'Research', portfolio_type: 'live' });
                if (createFails) { createFails = false; return route.fulfill({ status: 503, json: { message: 'Synthetic portfolio create unavailable.' } }); }
                portfolios.push({ id: 3, name: 'Research', portfolio_type: 'live', is_default: false });
                return route.fulfill({ status: 201, json: { data: portfolios[2] } });
            });
            await page.route('**/api/portfolios/3', route => {
                if (route.request().method() === 'PUT') {
                    expect(route.request().postDataJSON()).toEqual({ name: 'Research Long Term' });
                    if (renameFails) { renameFails = false; return route.fulfill({ status: 503, json: { message: 'Synthetic rename unavailable.' } }); }
                    portfolios = portfolios.map(p => p.id === 3 ? { ...p, name: 'Research Long Term' } : p);
                    return route.fulfill({ json: { data: portfolios.find(p => p.id === 3) } });
                }
                expect(route.request().method()).toBe('DELETE');
                if (deleteFails) { deleteFails = false; return route.fulfill({ status: 503, json: { message: 'Synthetic delete unavailable.' } }); }
                portfolios = portfolios.filter(p => p.id !== 3); return route.fulfill({ status: 204, body: '' });
            });
            await page.route('**/api/portfolios/2/set-default', route => {
                if (defaultFails) { defaultFails = false; return route.fulfill({ status: 503, json: { message: 'Synthetic default unavailable.' } }); }
                portfolios = portfolios.map(p => ({ ...p, is_default: p.id === 2 })); return route.fulfill({ json: { data: portfolios[1] } });
            });
            await evidence.seal(); await page.goto('/portfolios');
            const create = page.getByRole('button', { name: 'Create', exact: true });
            await page.getByLabel('Name', { exact: true }).fill('Invalid!'); await expect(create).toBeDisabled(); expect(evidence.writes).toEqual([]);
            await page.getByLabel('Name', { exact: true }).fill('Research'); await create.click();
            await expect(page.getByText('Synthetic portfolio create unavailable.', { exact: true })).toBeVisible();
            await expect(page.getByLabel('Name', { exact: true })).toHaveValue('Research'); await expect(rowFor(page, 'Research')).toHaveCount(0);
            await create.click(); await expect(rowFor(page, 'Research')).toBeVisible();
            await rowFor(page, 'Research').getByRole('button', { name: 'Rename', exact: true }).click();
            await page.getByLabel('New name for Research', { exact: true }).fill('Research Long Term');
            const editor = page.locator('li.list-group-item').filter({ has: page.getByLabel('New name for Research', { exact: true }) });
            await editor.getByRole('button', { name: 'Save', exact: true }).click();
            await expect(page.getByText('Synthetic rename unavailable.', { exact: true })).toBeVisible(); await expect(page.getByLabel('New name for Research', { exact: true })).toHaveValue('Research Long Term');
            await editor.getByRole('button', { name: 'Cancel', exact: true }).click(); await expect(rowFor(page, 'Research')).toBeVisible();
            await rowFor(page, 'Research').getByRole('button', { name: 'Rename', exact: true }).click(); await page.getByLabel('New name for Research', { exact: true }).fill('Research Long Term'); await editor.getByRole('button', { name: 'Save', exact: true }).click();
            const retirement = rowFor(page, 'Retirement'); await retirement.getByRole('button', { name: 'Set default' }).click();
            await expect(page.getByText('Synthetic default unavailable.', { exact: true })).toBeVisible(); await expect(rowFor(page, 'Main').getByText('Default', { exact: true })).toBeVisible();
            await retirement.getByRole('button', { name: 'Set default' }).click(); await expect(retirement.getByText('Default', { exact: true })).toBeVisible();
            await rowFor(page, 'Research Long Term').getByRole('button', { name: 'Use in this tab' }).click(); await expect(rowFor(page, 'Research Long Term').getByText('Active in this tab')).toBeVisible(); await expect(rowFor(page, 'Research Long Term').getByRole('button', { name: 'Delete', exact: true })).toHaveCount(0);
            await rowFor(page, 'Main').getByRole('button', { name: 'Use in this tab' }).click();
            page.once('dialog', async dialog => { expect(dialog.message()).toContain('cannot be undone'); await dialog.dismiss(); });
            await rowFor(page, 'Research Long Term').getByRole('button', { name: 'Delete', exact: true }).click(); expect(evidence.writes.filter(w => w.method === 'DELETE')).toEqual([]);
            page.once('dialog', dialog => dialog.accept()); await rowFor(page, 'Research Long Term').getByRole('button', { name: 'Delete', exact: true }).click();
            await expect(page.getByText('Synthetic delete unavailable.', { exact: true })).toBeVisible(); await expect(rowFor(page, 'Research Long Term')).toBeVisible();
            page.once('dialog', dialog => dialog.accept()); await rowFor(page, 'Research Long Term').getByRole('button', { name: 'Delete', exact: true }).click();
            await expect(rowFor(page, 'Research Long Term')).toHaveCount(0); await page.reload(); await expect(retirement.getByText('Default', { exact: true })).toBeVisible();
            expect(portfolios.map(p => p.id)).toEqual([1, 2]); expect(evidence.blocked).toEqual([]); expect(evidence.writes.map(w => `${w.method} ${w.path}`)).toEqual(['POST /api/portfolios', 'POST /api/portfolios', 'PUT /api/portfolios/3', 'PUT /api/portfolios/3', 'POST /api/portfolios/2/set-default', 'POST /api/portfolios/2/set-default', 'DELETE /api/portfolios/3', 'DELETE /api/portfolios/3']);
        });

        test(`E2E-21 clones separate paper evidence and retries pause without touching the live source (${viewport.name})`, async ({ page }, testInfo) => {
            journeyId(testInfo, 'E2E-21'); const evidence = await prepare(page, viewport, portfolioWrites);
            const source = { ...TEST_PORTFOLIO, portfolio_type: 'live' };
            const sourceSnapshot = structuredClone(source);
            let portfolios = [source]; let cloneRequests = 0; let cloneFails = true; let pauseFails = true; let resumeFails = true;
            await page.route('**/api/portfolios', route => route.fulfill({ json: { data: portfolios } }));
            await page.route('**/api/portfolios/1/clone-as-paper', route => {
                cloneRequests += 1;
                if (cloneRequests <= 2) {
                    expect(route.request().postDataJSON()).toEqual({ name: 'Main Paper', copy_holdings: false, starting_cash: 75000, simulation_price_method: 'next_close' });
                    if (cloneFails) { cloneFails = false; return route.fulfill({ status: 503, json: { message: 'Synthetic clone unavailable.' } }); }
                    const paper = { id: 3, name: 'Main Paper', is_default: false, portfolio_type: 'paper', simulation_state: 'active' };
                    portfolios.push(paper); return route.fulfill({ status: 201, json: { data: paper } });
                }
                expect(cloneRequests).toBe(3);
                expect(route.request().postDataJSON()).toEqual({ name: 'Main Paused Paper', copy_holdings: false, initially_paused: true, starting_cash: 75000, simulation_price_method: 'next_close' });
                const paper = { id: 4, name: 'Main Paused Paper', is_default: false, portfolio_type: 'paper', simulation_state: 'paused' };
                portfolios.push(paper); return route.fulfill({ status: 201, json: { data: paper } });
            });
            await page.route(/\/api\/portfolios\/[34]\/simulation\/(pause|resume)$/, route => {
                const request = route.request();
                const pathname = new URL(request.url()).pathname;
                const [, portfolioIdText, action] = pathname.match(/\/api\/portfolios\/(\d+)\/simulation\/(pause|resume)$/) ?? [];
                const portfolioId = Number(portfolioIdText);
                const portfolio = portfolios.find(p => p.id === portfolioId);
                expect(request.method()).toBe('POST');
                expect(request.postData()).toBeNull();
                expect(portfolio).toBeDefined();
                expect(portfolio?.portfolio_type).toBe('paper');
                expect(portfolio?.simulation_state).toBe(action === 'pause' ? 'active' : 'paused');

                if (action === 'pause' && pauseFails) {
                    pauseFails = false;
                    return route.fulfill({ status: 503, json: { message: 'Synthetic pause unavailable.' } });
                }
                if (portfolioId === 4 && action === 'resume' && resumeFails) {
                    resumeFails = false;
                    return route.fulfill({ status: 503, json: { message: 'Synthetic resume unavailable.' } });
                }

                const state = action === 'pause' ? 'paused' : 'active';
                portfolios = portfolios.map(p => p.id === portfolioId ? { ...p, simulation_state: state } : p);
                return route.fulfill({ json: { data: {
                    portfolio_id: portfolioId,
                    portfolio_type: 'paper',
                    state,
                    price_method: 'next_close',
                    checkpoint_date: null,
                    manual_interventions_allowed: state === 'active',
                    events: [],
                } } });
            });
            await evidence.seal(); await page.goto('/portfolios'); const main = rowFor(page, 'Main');
            await main.getByRole('button', { name: 'Clone as Paper' }).click(); await main.getByRole('button', { name: 'Cancel', exact: true }).click(); expect(evidence.writes).toEqual([]);
            await main.getByRole('button', { name: 'Clone as Paper' }).click(); await main.getByLabel('Simulated cash').fill('75000'); await main.getByLabel('Fill price').selectOption('next_close'); await main.getByLabel('Copy holdings').uncheck();
            await expect(main.getByLabel('Start paused')).not.toBeChecked();
            await main.getByRole('button', { name: 'Clone', exact: true }).click(); await expect(page.getByText('Synthetic clone unavailable.', { exact: true })).toBeVisible(); await expect(main.getByLabel('Simulated cash')).toHaveValue('75000');
            await main.getByRole('button', { name: 'Clone', exact: true }).click(); const paper = rowFor(page, 'Main Paper'); await expect(paper.getByText('PAPER', { exact: true })).toBeVisible(); await expect(main.getByText('LIVE', { exact: true })).toBeVisible();
            await paper.getByRole('button', { name: 'Pause simulation' }).click(); await expect(page.getByText('Synthetic pause unavailable.', { exact: true })).toBeVisible(); await expect(paper.getByRole('button', { name: 'Pause simulation' })).toBeVisible(); expect(portfolios.find(p => p.id === 3)?.simulation_state).toBe('active');
            await paper.getByRole('button', { name: 'Pause simulation' }).click(); await expect(paper.getByRole('button', { name: 'Resume simulation' })).toBeVisible(); expect(portfolios.find(p => p.id === 3)?.simulation_state).toBe('paused'); await paper.getByRole('button', { name: 'Resume simulation' }).click();
            await page.reload(); await expect(paper.getByRole('button', { name: 'Pause simulation' })).toBeVisible();
            await main.getByRole('button', { name: 'Clone as Paper' }).click();
            await main.getByLabel('Paper name').fill('Main Paused Paper');
            await main.getByLabel('Simulated cash').fill('75000');
            await main.getByLabel('Fill price').selectOption('next_close');
            await main.getByLabel('Copy holdings').uncheck();
            await main.getByLabel('Start paused').check();
            await main.getByRole('button', { name: 'Clone', exact: true }).click();
            const initiallyPausedPaper = rowFor(page, 'Main Paused Paper');
            await expect(initiallyPausedPaper.getByText('PAPER', { exact: true })).toBeVisible();
            await expect(initiallyPausedPaper.getByRole('button', { name: 'Resume simulation' })).toBeVisible();
            await expect(initiallyPausedPaper.getByRole('button', { name: 'Pause simulation' })).toHaveCount(0);
            await initiallyPausedPaper.getByRole('button', { name: 'Resume simulation' }).click();
            await expect(page.getByText('Synthetic resume unavailable.', { exact: true })).toBeVisible();
            await expect(initiallyPausedPaper.getByRole('button', { name: 'Resume simulation' })).toBeVisible();
            expect(portfolios.find(p => p.id === 4)?.simulation_state).toBe('paused');
            await initiallyPausedPaper.getByRole('button', { name: 'Resume simulation' }).click();
            await expect(initiallyPausedPaper.getByRole('button', { name: 'Pause simulation' })).toBeVisible();
            expect(portfolios.find(p => p.id === 4)?.simulation_state).toBe('active');
            await page.reload();
            await expect(initiallyPausedPaper.getByRole('button', { name: 'Pause simulation' })).toBeVisible();
            expect(cloneRequests).toBe(3); expect(portfolios[0]).toEqual(sourceSnapshot); expect(evidence.blocked).toEqual([]);
            expect(evidence.writes.map(write => `${write.method} ${write.path}`)).toEqual([
                'POST /api/portfolios/1/clone-as-paper', 'POST /api/portfolios/1/clone-as-paper',
                'POST /api/portfolios/3/simulation/pause', 'POST /api/portfolios/3/simulation/pause',
                'POST /api/portfolios/3/simulation/resume', 'POST /api/portfolios/1/clone-as-paper',
                'POST /api/portfolios/4/simulation/resume', 'POST /api/portfolios/4/simulation/resume',
            ]);
        });

        test(`E2E-22 preserves cash drafts on failure and distinguishes reservations from ledger records (${viewport.name})`, async ({ page }, testInfo) => {
            test.setTimeout(60000); journeyId(testInfo, 'E2E-22');
            const evidence = await prepare(page, viewport, (method, path) => path === '/api/logs/frontend' || (method === 'POST' && /^\/api\/cash\/(deposit|withdraw|adjust)$/.test(path)));
            let balance = 10000; const reserved = 2000; let entries = []; const fail = { deposit: true, withdraw: true, adjust: true };
            await page.route(/\/api\/cash(?:\?.*)?$/, route => route.fulfill({ json: { data: { cash_balance: balance, reserved_cash: reserved, available_physical_cash: balance - reserved, available_investable_cash: balance - reserved, reserve_shortfall_exists: true, strategies: [], reservations: [{ recommendation_id: 41, symbol: 'INFY', ui_label: 'Open', reserved_amount: reserved, suggested_quantity: 2, reference_price: 1000 }] } } }));
            await page.route('**/api/cash/statement*', route => route.fulfill({ json: { data: { entries, opening_balance: 10000, closing_balance: balance } } }));
            for (const resource of ['recalls', 'bridge-loans', 'pending-sale-proceeds']) await page.route(`**/api/v1/capital/${resource}*`, route => route.fulfill({ json: { data: [] } }));
            for (const operation of ['deposit', 'withdraw', 'adjust']) await page.route(`**/api/cash/${operation}`, route => {
                const payload = route.request().postDataJSON(); expect({ ...payload, amount: Number(payload.amount) }).toEqual({ amount: operation === 'deposit' ? 3000 : operation === 'withdraw' ? 1000 : -500, remarks: `Synthetic ${operation}`, transaction_date: '2026-10-10' });
                if (fail[operation]) { fail[operation] = false; return route.fulfill({ status: 503, json: { message: `Synthetic ${operation} unavailable.` } }); }
                const signedAmount = Number(operation === 'withdraw' ? -payload.amount : payload.amount); balance += signedAmount; entries.push({ id: entries.length + 1, entry_date: payload.transaction_date, entry_type: operation === 'withdraw' ? 'withdrawal' : operation === 'adjust' ? 'adjustment' : 'deposit', amount: signedAmount, running_balance: balance, reason: payload.remarks }); return route.fulfill({ status: 201, json: { data: entries.at(-1) } });
            });
            await evidence.seal(); await page.goto('/cash'); await page.getByRole('button', { name: 'See reservation details' }).click(); await expect(page.getByRole('link', { name: '#41', exact: true })).toBeVisible();
            const form = page.locator('form').filter({ has: page.getByLabel('Amount', { exact: true }) });
            for (const operation of ['deposit', 'withdraw', 'adjust']) {
                const label = operation[0].toUpperCase() + operation.slice(1);
                await page.getByRole('group', { name: 'Cash operation' }).getByRole('button', { name: label, exact: true }).click();
                if (operation === 'withdraw') { await page.getByLabel('Amount', { exact: true }).fill('12000'); await form.getByRole('button', { name: label, exact: true }).click(); expect(evidence.writes.filter(w => w.path.endsWith('/withdraw'))).toHaveLength(0); }
                await page.getByLabel('Amount', { exact: true }).fill(operation === 'deposit' ? '3000' : operation === 'withdraw' ? '1000' : '-500');
                await page.getByLabel('Transaction date', { exact: true }).fill('10-Oct-2026'); await page.getByLabel('Transaction date', { exact: true }).press('Tab');
                if (operation === 'adjust') { await page.getByLabel('Remarks (required)', { exact: true }).fill(''); await form.getByRole('button', { name: label, exact: true }).click(); expect(evidence.writes.filter(w => w.path.endsWith('/adjust'))).toHaveLength(0); }
                await page.getByLabel(operation === 'adjust' ? 'Remarks (required)' : 'Remarks', { exact: true }).fill(`Synthetic ${operation}`);
                await form.getByRole('button', { name: label, exact: true }).click(); await expect(page.getByText(`Synthetic ${operation} unavailable.`, { exact: true })).toBeVisible(); await expect(page.getByLabel('Amount', { exact: true })).toHaveValue(operation === 'deposit' ? '3000' : operation === 'withdraw' ? '1000' : '-500');
                await form.getByRole('button', { name: label, exact: true }).click(); await expect(page.getByRole('cell', { name: `Synthetic ${operation}`, exact: true })).toBeVisible();
            }
            await page.reload(); for (const operation of ['deposit', 'withdraw', 'adjust']) await expect(page.getByRole('cell', { name: `Synthetic ${operation}`, exact: true })).toBeVisible();
            expect(balance).toBe(11500); expect(entries).toHaveLength(3); expect(evidence.writes).toHaveLength(6); expect(evidence.blocked).toEqual([]);
        });

        test(`cash provenance is explicit per movement and omitted for unattributed transfers (${viewport.name})`, async ({ page }, testInfo) => {
            journeyId(testInfo, 'E2E-22');
            const evidence = await prepare(page, viewport, (method, path) => path === '/api/logs/frontend' || (method === 'POST' && path === '/api/cash/deposit'));
            const payloads = [];
            let balance = 10000;
            let entries = [];
            await page.route(/\/api\/cash(?:\?.*)?$/, route => route.fulfill({ json: { data: {
                cash_balance: balance, reserved_cash: 0, available_physical_cash: balance,
                available_investable_cash: balance, strategies: [], reservations: [],
            } } }));
            await page.route('**/api/cash/statement*', route => route.fulfill({ json: { data: { entries, opening_balance: 0, closing_balance: balance } } }));
            await page.route('**/api/cash/kite-funds', route => route.fulfill({ json: { data: {
                automatic_adjustments_enabled: false, payout_semantics_verified: false, snapshots: [], reconciliations: [],
                broker_accounts: [{ id: 'KITE-A', label: 'Kite account KITE-A' }, { id: 'KITE-B', label: 'Kite account KITE-B' }],
            } } }));
            for (const resource of ['recalls', 'bridge-loans', 'pending-sale-proceeds']) await page.route(`**/api/v1/capital/${resource}*`, route => route.fulfill({ json: { data: [] } }));
            await page.route('**/api/cash/deposit', route => {
                const payload = route.request().postDataJSON();
                expect(route.request().headers()['x-profile-id']).toBe(String(TEST_PORTFOLIO.id));
                payloads.push(payload);
                balance += Number(payload.amount);
                entries.push({ id: entries.length + 1, entry_type: 'deposit', amount: Number(payload.amount), running_balance: balance, entry_date: payload.transaction_date, reason: payload.remarks });
                return route.fulfill({ status: 201, json: { data: { entry: entries.at(-1) } } });
            });
            await evidence.seal(); await page.goto('/cash');
            const form = page.locator('form').filter({ has: page.getByLabel('Amount', { exact: true }) });
            const account = page.getByLabel('Kite broker account', { exact: true });
            await expect(account).toHaveValue('');
            await account.selectOption('KITE-A');
            await page.getByLabel('Amount', { exact: true }).fill('100');
            await page.getByLabel('Remarks', { exact: true }).fill('Tagged transfer');
            await form.getByRole('button', { name: 'Deposit', exact: true }).click();
            await expect.poll(() => payloads.length).toBe(1);
            expect(payloads[0]).toEqual({ amount: '100', remarks: 'Tagged transfer', transaction_date: expect.any(String), broker_account_id: 'KITE-A' });
            await expect(account).toHaveValue('');

            await page.getByLabel('Amount', { exact: true }).fill('50');
            await page.getByLabel('Remarks', { exact: true }).fill('Unattributed transfer');
            await form.getByRole('button', { name: 'Deposit', exact: true }).click();
            await expect.poll(() => payloads.length).toBe(2);
            expect(payloads[1]).toEqual({ amount: '50', remarks: 'Unattributed transfer', transaction_date: expect.any(String) });
            expect(evidence.writes).toHaveLength(2);
            expect(evidence.blocked).toEqual([]);
        });

        test(`cash withdrawal bounds restore the edited amount and preview partial decimals (${viewport.name})`, async ({ page }, testInfo) => {
            journeyId(testInfo, 'E2E-22');
            const evidence = await prepare(page, viewport, (method, path) => path === '/api/logs/frontend' || (method === 'PUT' && path === '/api/cash/ledger/2') || (method === 'POST' && path === '/api/cash/withdraw'));
            let entries = [
                { id: 2, entry_type: 'withdrawal', amount: -60, running_balance: 40, entry_date: '2026-10-10', reason: 'Original withdrawal' },
                { id: 1, entry_type: 'deposit', amount: 100, running_balance: 100, entry_date: '2026-10-09', reason: 'Opening deposit' },
            ];
            const summary = { cash_balance: 40, reserved_cash: 10, available_physical_cash: 40, available_investable_cash: 30, strategies: [], reservations: [] };
            await page.route(/\/api\/cash(?:\?.*)?$/, route => route.fulfill({ json: { data: summary } }));
            await page.route('**/api/cash/statement*', route => route.fulfill({ json: { data: { entries, opening_balance: 0, closing_balance: 40 } } }));
            for (const resource of ['recalls', 'bridge-loans', 'pending-sale-proceeds']) await page.route(`**/api/v1/capital/${resource}*`, route => route.fulfill({ json: { data: [] } }));
            await page.route('**/api/cash/withdraw', route => route.fulfill({ status: 201, json: { data: { entry: { id: 3, entry_type: 'withdrawal', amount: -30, balance_after: 10, entry_date: '2026-10-10' } } } }));
            await page.route('**/api/cash/ledger/2', route => {
                const payload = route.request().postDataJSON();
                expect(route.request().headers()['x-profile-id']).toBe(String(TEST_PORTFOLIO.id));
                return route.fulfill({ status: 201, json: { data: { id: 4, entry_type: 'withdrawal', amount: -Number(payload.amount), balance_after: Number((40 + 60 - Number(payload.amount)).toFixed(4)), entry_date: payload.transaction_date } } });
            });
            await evidence.seal(); await page.goto('/cash');
            const amount = page.getByLabel('Amount', { exact: true });
            const form = page.locator('form').filter({ has: amount });
            const operations = page.getByRole('group', { name: 'Cash operation' });
            const plus = amount.locator('xpath=..').getByRole('button', { name: 'Increase value' });
            await operations.getByRole('button', { name: 'Withdraw', exact: true }).click();
            await amount.fill('30');
            await expect(plus).toBeDisabled();
            await expect(amount).toHaveValue('30');
            await amount.fill('40.0001'); await form.getByRole('button', { name: 'Withdraw', exact: true }).click();
            expect(evidence.writes.filter(write => write.path === '/api/cash/withdraw')).toHaveLength(0);
            await expect(page.getByText('Withdrawal cannot exceed available cash', { exact: false })).toBeVisible();
            await page.getByRole('row').filter({ hasText: 'Original withdrawal' }).getByRole('button', { name: 'Edit', exact: true }).click();
            await expect(page.getByLabel('Transaction date', { exact: true })).toHaveValue('10-Oct-2026');
            await amount.focus(); await amount.press('Control+A'); await amount.fill('60');
            await plus.click();
            await expect(amount).toHaveValue('60.0001');
            await expect(page.getByRole('status')).toContainText('(lower)');
            await amount.fill('90');
            await expect(plus).toBeDisabled();
            await amount.fill('90.0001'); await form.getByRole('button', { name: 'Save edit', exact: true }).click();
            expect(evidence.writes.filter(write => write.path === '/api/cash/ledger/2')).toHaveLength(0);
            await amount.fill('70.0001');
            await expect(page.getByRole('status')).toContainText(/Updated balance:\s*₹\s*29\.9999 \(lower\)/);
            const saveResponsePromise = page.waitForResponse(response => new URL(response.url()).pathname === '/api/cash/ledger/2' && response.status() === 201);
            await form.getByRole('button', { name: 'Save edit', exact: true }).click();
            const saveResponse = await saveResponsePromise;
            expect(await saveResponse.json()).toEqual({ data: { id: 4, entry_type: 'withdrawal', amount: -70.0001, balance_after: 29.9999, entry_date: '2026-10-10' } });
            expect(saveResponse.request().headers()['x-profile-id']).toBe(String(TEST_PORTFOLIO.id));
            expect(saveResponse.request().postDataJSON()).toEqual({ amount: '70.0001', remarks: 'Original withdrawal', transaction_date: '2026-10-10' });
            expect(evidence.writes.map(write => `${write.method} ${write.path}`)).toEqual(['PUT /api/cash/ledger/2']);
            expect(evidence.blocked).toEqual([]);
        });

        test(`Kite adjustment classification remains visible and filterable in the cash statement (${viewport.name})`, async ({ page }, testInfo) => {
            journeyId(testInfo, 'E2E-22');
            const evidence = await prepare(page, viewport, (method, path) => path === '/api/logs/frontend');
            const entries = [
                { id: 91, entry_type: 'adjustment', entry_classification: 'kite_net_adjustment', amount: 4000, running_balance: 4000, entry_date: '2026-11-20', reason: 'Kite net bank-transfer adjustment' },
                { id: 90, entry_type: 'deposit', amount: 1500, running_balance: 1500, entry_date: '2026-11-19', reason: 'Manual deposit' },
            ];
            const seenClassification = [];
            await page.route(/\/api\/cash(?:\?.*)?$/, route => route.fulfill({ json: { data: { cash_balance: 4000, reserved_cash: 0, available_physical_cash: 4000, available_investable_cash: 4000, strategies: [], reservations: [] } } }));
            await page.route('**/api/cash/statement*', route => {
                const url = new URL(route.request().url());
                seenClassification.push(url.searchParams.get('classification'));
                const selected = url.searchParams.get('classification') === 'kite_net_adjustment'
                    ? entries.filter(row => row.entry_classification === 'kite_net_adjustment') : entries;
                return route.fulfill({ json: { data: { entries: selected, opening_balance: 0, closing_balance: 4000, pagination: { current_page: 1, last_page: 1 } } } });
            });
            await page.route('**/api/cash/kite-funds', route => route.fulfill({ json: { data: {
                automatic_adjustments_enabled: false, payout_semantics_verified: false, snapshots: [],
                reconciliations: [{ id: 1, trading_date: '2026-11-20', status: 'adjustment_disabled', snapshot_net_flow: '4000.0000', manual_net_flow: null, evaluated_at: '2026-11-23T03:50:00Z' }],
            } } }));
            for (const resource of ['recalls', 'bridge-loans', 'pending-sale-proceeds']) await page.route(`**/api/v1/capital/${resource}*`, route => route.fulfill({ json: { data: [] } }));
            await evidence.seal(); await page.goto('/cash');
            await expect(page.getByRole('cell', { name: 'Kite net cash adjustment', exact: true })).toBeVisible();
            await expect(page.getByText('adjustment disabled', { exact: true })).toBeVisible();
            await page.getByLabel('Filter cash statement by classification', { exact: true }).selectOption('kite_net_adjustment');
            await expect(page.getByRole('cell', { name: 'Kite net cash adjustment', exact: true })).toBeVisible();
            await expect(page.getByRole('cell', { name: 'Manual deposit', exact: true })).toHaveCount(0);
            expect(seenClassification).toContain('kite_net_adjustment');
            expect(evidence.writes).toEqual([]); expect(evidence.blocked).toEqual([]);
        });
    });
}
