import { test, expect } from '@playwright/test';
import { TEST_USER, TEST_PORTFOLIO } from '../js/tos/fixtures/tosApi.js';
import { installInvestorWorkflowApiMocks } from './investorWorkflowApiMocks.js';
import {
    createApiFailureDiagnosticCollector, installApiFailureDiagnosticBoundaryForPage,
    isApiFailureDiagnosticRequest, verifyApiFailureDiagnostics,
} from './apiFailureDiagnosticBoundary.js';

// Real shell/routes, synthetic APIs. These tests observe client requests, not SQL,
// cookie persistence or server termination hooks. PHP boundary tests cover the document separately.
async function fixture(page, width, exchange, loseFirstResponse = false) {
    await page.setViewportSize({ width, height: 900 });
    await page.clock.install();
    await installInvestorWorkflowApiMocks(page);
    await installApiFailureDiagnosticBoundaryForPage(page);
    // Ordinary pages reached via Finish must succeed unless a case explicitly
    // overrides a read. The shared screener fixture returns 501 for these APIs,
    // which otherwise creates unrelated failure reports before history re-entry.
    await page.route(/\/api\/settings(?:\?.*)?$/, route => route.request().method() === 'GET'
        ? route.fulfill({ json: { data: { fee_components: [] } } }) : route.fallback());
    await page.route(/\/api\/transactions(?:\?.*)?$/, route => route.request().method() === 'GET'
        ? route.fulfill({ json: { data: [] } }) : route.fallback());
    await page.route('**/api/notification-center?*', route => route.fulfill({ json: { data: [], meta: { unread_count: 0, active_critical_count: 0 } } }));
    await page.route('**/api/holdings', route => route.fulfill({ json: { data: [{
        id: 11, stock_id: 42, stock: { id: 42, symbol: 'TCS', name: 'Tata Consultancy Services', exchange, is_dual_listed: true },
        owner_key: 'unmanaged', is_unmanaged: true, quantity: 4, avg_buy_price: 100, invested_amount: 400,
        stoploss_summary: { latest_close: 125, quantity: 4, has_price_history: true },
    }] } }));
    await page.route('**/api/v1/execution/mode', route => route.fulfill({ json: { data: { execution_mode: 'manual' } } }));
    await page.route('**/api/v1/protections', route => route.fulfill({ json: { data: [] } }));
    await page.route('**/api/contextual-notes?*', route => route.fulfill({ json: { data: [{ id: 81, body: 'Existing holdings note' }] } }));
    await page.route('**/api/auth/sell-resume', route => {
        expect(route.request().method()).toBe('POST');
        return route.fulfill({ json: { user: TEST_USER, portfolios: [TEST_PORTFOLIO], token: 'synthetic-resumed-csrf-token' } });
    });
    const posts = [];
    await page.route('**/api/transactions', route => {
        const request = route.request();
        if (request.method() !== 'POST') return route.fallback();
        posts.push({ body: request.postDataJSON(), key: request.headers()['idempotency-key'] });
        // Models a committed transaction whose response never reaches the browser.
        // Backend receipt tests separately establish no duplicate financial effects.
        if (loseFirstResponse && posts.length === 1) return route.abort('failed');
        return route.fulfill({ status: posts.length > 1 ? 200 : 201, json: { data: { id: 91, fees: '1.25', ...request.postDataJSON() } } });
    });
    return posts;
}
const unmockedResponses = new WeakMap();
const diagnosticEvidence = new WeakMap();
test.beforeEach(async ({ page, baseURL }) => {
    const origin = new URL(baseURL).origin;
    const collector = createApiFailureDiagnosticCollector(page, origin);
    const evidence = { origin, collector, requests: [], reports: [], expectedReports: 0 };
    diagnosticEvidence.set(page, evidence);
    page.on('request', request => {
        evidence.requests.push(request);
        if (new URL(request.url()).pathname === '/api/ops/api-failures') evidence.reports.push(request);
    });
    const unmocked = [];
    unmockedResponses.set(page, unmocked);
    page.on('response', response => {
        if (response.status() === 501 && new URL(response.url()).pathname.startsWith('/api/')) {
            unmocked.push(`${response.request().method()} ${new URL(response.url()).pathname}`);
        }
    });
});
test.afterEach(async ({ page }) => {
    // Keep fixture omissions visible; never filter unexpected reports out of the
    // no-request/no-write assertions below.
    expect(unmockedResponses.get(page), 'Every ordinary API needs an explicit fixture').toEqual([]);
    await verifyApiFailureDiagnostics(page);
    const evidence = diagnosticEvidence.get(page);
    expect(evidence.reports).toHaveLength(evidence.expectedReports);
    for (const report of evidence.reports) {
        expect(isApiFailureDiagnosticRequest(report, evidence.origin)).toBe(true);
    }
});
// Call before recovery/navigation for submissions, or after Finish for deferred reads.
async function expectFailureDiagnostic(page, method, status) {
    const evidence = diagnosticEvidence.get(page);
    evidence.expectedReports = 1;
    await expect.poll(() => evidence.collector.receipts.length).toBe(1);
    expect(evidence.reports).toHaveLength(1);
    const report = evidence.reports[0];
    expect(isApiFailureDiagnosticRequest(report, evidence.origin)).toBe(true);
    const failedRequests = evidence.requests.filter(request => request.method() === method.toUpperCase()
        && new URL(request.url()).pathname === '/api/transactions');
    expect(failedRequests.length).toBeGreaterThan(0);
    const failedRequest = failedRequests[0];
    expect(new URL(failedRequest.url()).origin).toBe(evidence.origin);
    if (status === null) {
        expect(failedRequest.failure()).not.toBeNull();
    } else {
        expect((await failedRequest.response()).status()).toBe(status);
    }
    const requestId = failedRequest.headers()['x-request-id'];
    expect(requestId).toBeTruthy();
    expect(report.postDataJSON()).toMatchObject({ method, endpoint: '/api/transactions', status, request_id: requestId });
    expect(evidence.requests.indexOf(report)).toBeGreaterThan(evidence.requests.indexOf(failedRequest));
    expect(evidence.collector.receipts).toEqual([{
        method, endpoint: '/api/transactions', status, responseStatus: 202, finished: true, accepted: true,
    }]);
}

async function openSale(page) {
    await page.goto('/holdings');
    await expect(page.getByRole('button', { name: 'Sell', exact: true }).first()).toBeVisible();
    await page.getByRole('button', { name: 'Open contextual notes', exact: true }).filter({ visible: true }).click();
    await expect(page.getByLabel('Contextual note', { exact: true })).toHaveValue('Existing holdings note');
    // Notes overlays the actions at desktop as well as mobile widths. Use the
    // real Close control before clicking Sell; never force a click through it.
    await page.getByRole('button', { name: 'Close notes', exact: true }).filter({ visible: true }).click();
    const requests = [];
    page.on('request', request => {
        const url = new URL(request.url());
        if (['fetch', 'xhr', 'document', 'ping', 'other'].includes(request.resourceType()) || url.origin !== new URL(page.url()).origin) {
            requests.push(`${request.method()} ${url.pathname}`);
        }
    });
    await page.getByRole('button', { name: 'Sell', exact: true }).first().click();
    await expect(page).toHaveURL(/\/transactions\?sell=[^&]+$/);
    await expect(page.getByRole('heading', { name: 'Add Transaction', exact: true })).toBeVisible();
    await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
    return requests;
}
async function confirmVenue(page, exchange) {
    const venue = page.getByRole('group', { name: 'Execution venue' });
    await expect(page.getByRole('button', { name: 'Save Transaction', exact: true })).toBeDisabled();
    if (exchange) {
        await expect(venue.getByRole('button', { name: exchange, exact: true })).toHaveAttribute('aria-pressed', 'true');
    } else {
        for (const label of ['NSE', 'BSE']) await expect(venue.getByRole('button', { name: label, exact: true })).toHaveAttribute('aria-pressed', 'false');
        await venue.getByRole('button', { name: 'BSE', exact: true }).click();
    }
    await page.getByRole('checkbox', { name: 'I confirm the execution venue from my contract note' }).check();
}
async function ordinaryTransactionsLink(page, width) {
    const notification = page.getByRole('button', { name: 'Close notification', exact: true });
    if (await notification.isVisible()) await notification.click();
    if (width === 390) await page.getByRole('button', { name: 'Open navigation', exact: true }).click();
    await page.locator('#lido-primary-sidebar .lido-sidebar-nav-region').getByRole('link', { name: 'Transactions', exact: true }).click();
}
for (const width of [390, 1440]) for (const exchange of ['NSE', 'BSE', null]) {
    test(`Sell, Notes, confirmation, same-route navigation and snapshot return (${width}px, ${exchange || 'unresolved'})`, async ({ page }) => {
        const posts = await fixture(page, width, exchange);
        const requests = await openSale(page);
        await expect(page.getByLabel('Quantity', { exact: true })).toHaveValue('4');
        await expect(page.getByLabel('Price', { exact: true })).toHaveValue('125');
        await expect(page.getByText('Calculated on submit', { exact: true })).toBeVisible();
        await page.getByRole('button', { name: 'Open contextual notes', exact: true }).filter({ visible: true }).click();
        await expect(page.getByText(/Contextual notes are paused while preparing this sale/)).toBeVisible();
        await expect(page.getByLabel('Contextual note', { exact: true })).toHaveCount(0);
        await page.getByRole('button', { name: 'Close notes', exact: true }).filter({ visible: true }).click();
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Holdings snapshot' })).toContainText('has not been refreshed');
        expect(requests).toEqual([]); expect(posts).toEqual([]);
        await page.getByRole('button', { name: 'Return to sale', exact: true }).click();
        await expect(page.getByRole('heading', { name: 'Add Transaction', exact: true })).toBeVisible();
        await confirmVenue(page, exchange);
        await page.getByLabel('Quantity', { exact: true }).fill('2');
        await page.getByLabel('Notes', { exact: true }).fill('Recorded from contract note');
        await page.clock.fastForward(180000);
        await page.evaluate(() => {
            window.dispatchEvent(new Event('focus'));
            document.dispatchEvent(new Event('visibilitychange'));
            window.dispatchEvent(new Event('kite-connection-refresh'));
        });
        expect(requests).toEqual([]); expect(posts).toEqual([]);
        await page.getByRole('button', { name: 'Save Transaction', exact: true }).click();
        await expect(page.getByText(/Transaction recorded. Fees: 1.25/)).toBeVisible();
        await ordinaryTransactionsLink(page, width);
        await expect(page.getByRole('button', { name: 'Save Transaction', exact: true })).toBeDisabled();
        await page.getByRole('button', { name: 'Return to Holdings', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Holdings snapshot' })).toContainText('does not include its effects');
        await expect(page.getByRole('button', { name: 'Sell', exact: true })).toHaveCount(0);
        expect(posts).toHaveLength(1);
        expect(posts[0].body).toMatchObject({ stock_id: 42, type: 'sell', owner_key: 'unmanaged', quantity: 2, price: 125, execution_exchange: exchange || 'BSE', notes: 'Recorded from contract note' });
        expect(posts[0].body).not.toHaveProperty('fees'); expect(posts[0].key).toBeTruthy();
        expect(requests).toEqual(['POST /api/transactions']);
        await page.getByRole('button', { name: 'Finish and open Holdings', exact: true }).click();
        await expect(page).toHaveURL('/holdings');
        await expect(page.getByRole('button', { name: 'Sell', exact: true }).first()).toBeVisible();
        expect(posts).toHaveLength(1);
    });
}
for (const width of [390, 1440]) {
    test(`cancel and reload restore the exact unconfirmed full-sale retry (${width}px)`, async ({ page }) => {
        const posts = await fixture(page, width, 'NSE', true);
        const requests = await openSale(page);
        // Cross-listed execution differs from the stock master listing.
        await page.getByRole('group', { name: 'Execution venue' }).getByRole('button', { name: 'BSE', exact: true }).click();
        await confirmVenue(page, 'BSE');
        await page.getByLabel('Notes', { exact: true }).fill('Preserve this full sale');
        expect(requests).toEqual([]); expect(posts).toEqual([]);
        await page.getByRole('button', { name: 'Save Transaction', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
        await expectFailureDiagnostic(page, 'post', null);
        await ordinaryTransactionsLink(page, width);
        await expect(page.getByLabel('Notes', { exact: true })).toBeDisabled();
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        await expect(page.getByRole('region', { name: 'Holdings snapshot' })).toBeVisible();
        await expect.poll(() => requests.filter(value => value === 'POST /api/ops/api-failures').length).toBe(1);
        expect(requests).toEqual(['POST /api/transactions', 'POST /api/ops/api-failures']);
        expect(posts).toHaveLength(1);
        await page.getByRole('button', { name: 'Return to sale', exact: true }).click();
        const reloadStart = requests.length;
        await page.reload();
        await expect(page.getByRole('button', { name: 'Verify session and resume', exact: true })).toBeVisible();
        expect(requests.slice(reloadStart)).toEqual(['GET /transactions']);
        await page.getByRole('button', { name: 'Verify session and resume', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
        await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Preserve this full sale');
        await expect(page.getByLabel('Notes', { exact: true })).toBeDisabled();
        // Authentication/renewal is an explicit POST; never an automatic GET.
        expect(requests.slice(reloadStart)).toEqual(['GET /transactions', 'POST /api/auth/sell-resume']);
        expect(requests.slice(reloadStart).some(value => /^GET \/api\/(holdings|transactions|settings)$/.test(value))).toBe(false);
        await page.getByRole('button', { name: 'Retry same transaction', exact: true }).click();
        await expect(page.getByText(/Transaction recorded. Fees: 1.25/)).toBeVisible();
        expect(posts).toHaveLength(2); expect(posts[1]).toEqual(posts[0]);
    });
}

for (const width of [390, 1440]) for (const status of [401, 419, 404]) {
    test(`explicit session recovery retains exact sale after ${status} (${width}px)`, async ({ page }) => {
        await fixture(page, width, 'BSE');
        const sent = [];
        await page.route('**/api/transactions', route => {
            if (route.request().method() !== 'POST') return route.fallback();
            sent.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
            if (sent.length === 1) return route.fulfill({ status, json: { message: 'Synthetic session/scope recovery required' } });
            return route.fulfill({ status: 201, json: { data: { id: 92, fees: '1.25', ...sent[0].body } } });
        });
        const requests = await openSale(page);
        await confirmVenue(page, 'BSE');
        await page.getByLabel('Notes', { exact: true }).fill('Exact recovery notes');
        // Exercise recovery after a same-route navigation without the query handle.
        await ordinaryTransactionsLink(page, width);
        expect(requests).toEqual([]); expect(sent).toEqual([]);
        await page.getByRole('button', { name: 'Save Transaction', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Verify session and resume', exact: true })).toBeVisible();
        await expectFailureDiagnostic(page, 'post', status);
        await expect.poll(() => requests.filter(x => x === 'POST /api/ops/api-failures').length).toBe(1);
        expect(requests).toEqual(['POST /api/transactions', 'POST /api/ops/api-failures']);
        await page.getByRole('button', { name: 'Verify session and resume', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
        expect(requests).toEqual(['POST /api/transactions', 'POST /api/ops/api-failures', 'POST /api/auth/sell-resume']);
        await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Exact recovery notes');
        await page.getByRole('button', { name: 'Retry same transaction', exact: true }).click();
        await expect(page.getByText(/Transaction recorded. Fees: 1.25/)).toBeVisible();
        expect(sent).toHaveLength(2); expect(sent[1]).toEqual(sent[0]);
        expect(requests).toEqual(['POST /api/transactions', 'POST /api/ops/api-failures', 'POST /api/auth/sell-resume', 'POST /api/transactions']);
    });
}

for (const width of [390, 1440]) {
    test(`cross-tab logout enters explicit recovery without login GETs (${width}px)`, async ({ page }) => {
        await fixture(page, width, 'NSE');
        const requests = await openSale(page);
        await page.evaluate(() => window.dispatchEvent(new StorageEvent('storage', {
            key: 'stox_auth_transition_commit_investor', newValue: 'synthetic-logout',
        })));
        await expect(page.getByRole('button', { name: 'Verify session and resume', exact: true })).toBeVisible();
        await page.clock.fastForward(180000);
        expect(requests).toEqual([]);
        await expect(page.getByRole('link', { name: 'Finish sale workflow and sign in', exact: true })).toBeVisible();
    });
}

for (const width of [390, 1440]) {
    test(`retry and browser Back remain available during earlier reads (${width}px)`, async ({ page }) => {
        const posts = await fixture(page, width, 'BSE', true);
        const requests = await openSale(page); await confirmVenue(page, 'BSE');
        await page.getByLabel('Notes', { exact: true }).fill('Exact delayed-admission retry');
        expect(requests).toEqual([]); expect(posts).toEqual([]);
        await page.getByRole('button', { name: 'Save Transaction', exact: true }).click();
        await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
        await expectFailureDiagnostic(page, 'post', null);
        expect(requests).toEqual(['POST /api/transactions', 'POST /api/ops/api-failures']);
        const notification = page.getByRole('button', { name: 'Close notification', exact: true });
        if (await notification.isVisible()) await notification.click();
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        let release, readStarted = false;
        const delayed = new Promise(resolve => { release = resolve; });
        await page.route('**/api/transactions**', async route => {
            if (route.request().method() === 'GET') { readStarted = true; await delayed; }
            await route.fallback();
        });
        try {
            await page.getByRole('button', { name: 'Finish and open Transactions', exact: true }).click();
            await expect.poll(() => readStarted).toBe(true);
            await expect(page.getByRole('button', { name: 'Resume exact sale retry', exact: true })).toBeEnabled();
            const beforeBack = [...requests];
            await page.goBack();
            await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
            await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Exact delayed-admission retry');
            expect(requests).toEqual(beforeBack);
            expect(posts).toHaveLength(1);
        } finally { release(); }
        await expect(page.getByRole('button', { name: 'Retry same transaction', exact: true })).toBeEnabled();
        await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Exact delayed-admission retry');
        await page.getByRole('button', { name: 'Retry same transaction', exact: true }).click();
        await expect(page.getByText(/Transaction recorded. Fees: 1.25/)).toBeVisible();
        expect(posts).toHaveLength(2); expect(posts[1]).toEqual(posts[0]);
    });
}

for (const width of [390, 1440]) {
    test(`late confirmation across sidebar navigation and Back cannot submit twice (${width}px)`, async ({ page }) => {
        await fixture(page, width, 'NSE');
        let release;
        const delayed = new Promise(resolve => { release = resolve; });
        const posts = [];
        await page.route('**/api/transactions', async route => {
            if (route.request().method() !== 'POST') return route.fallback();
            posts.push({ body: route.request().postDataJSON(), key: route.request().headers()['idempotency-key'] });
            await delayed;
            await route.fulfill({ status: 201, json: { data: { id: 93, fees: '1.25', ...posts[0].body } } });
        });
        const requests = await openSale(page); await confirmVenue(page, 'NSE');
        await page.getByLabel('Quantity', { exact: true }).fill('2');
        await page.getByLabel('Notes', { exact: true }).fill('One confirmed partial sale');
        await page.getByRole('button', { name: 'Save Transaction', exact: true }).click();
        await expect.poll(() => posts.length).toBe(1);
        try {
            if (width === 390) await page.getByRole('button', { name: 'Open navigation', exact: true }).click();
            await page.locator('#lido-primary-sidebar .lido-sidebar-nav-region').getByRole('link', { name: 'Holdings', exact: true }).click();
            await expect(page.getByRole('region', { name: 'Preparing sale' })).toBeVisible();
            await page.goBack();
            await expect(page.getByRole('region', { name: 'Preparing sale' })).toBeVisible();
            await expect(page.getByLabel('Notes', { exact: true })).toHaveCount(0);
            expect(posts).toHaveLength(1);
        } finally { release(); }
        await expect(page.getByText(/Transaction recorded. Fees: 1.25/)).toBeVisible();
        await expect(page.getByRole('button', { name: 'Save Transaction', exact: true })).toBeDisabled();
        await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('One confirmed partial sale');
        expect(posts).toHaveLength(1);
        expect(posts[0].body).toMatchObject({ quantity: 2, execution_exchange: 'NSE', notes: 'One confirmed partial sale' });
        expect(requests).toEqual(['POST /api/transactions']);
    });
}

for (const width of [390, 1440]) {
    test(`earlier diagnostic does not block Sell and remaining batch waits until Finish (${width}px)`, async ({ page }) => {
        const posts = await fixture(page, width, 'BSE');
        await openSale(page);
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        await page.getByRole('button', { name: 'Finish and open Transactions', exact: true }).click();
        await expect(page.getByRole('heading', { name: 'Add Transaction', exact: true })).toBeVisible();
        let release;
        const delayed = new Promise(resolve => { release = resolve; });
        const reports = [];
        await page.route('**/api/ops/browser-errors', async route => {
            reports.push(route.request().postDataJSON());
            if (reports.length === 1) await delayed;
            await route.fulfill({ status: 202, json: { data: { accepted: true } } });
        });
        await page.evaluate(() => {
            window.dispatchEvent(new ErrorEvent('error', {
                error: new Error('Synthetic first fault'), filename: `${location.origin}/build/app.js`,
            }));
            const rejection = new Event('unhandledrejection');
            Object.defineProperty(rejection, 'reason', { value: new Error('Synthetic second fault') });
            window.dispatchEvent(rejection);
        });
        await page.clock.fastForward(250);
        await expect.poll(() => reports.length).toBe(1);
        try {
            await page.goBack();
            // This POST started before Sell. Its unsettled response must not
            // block admission, but no subsequent batch item may start in Sell.
            await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
            expect(reports).toEqual([{ type: 'uncaught_exception' }]);
            expect(posts).toEqual([]);
        } finally { release(); }
        await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
        await page.clock.fastForward(5000);
        expect(reports).toEqual([{ type: 'uncaught_exception' }]);
        expect(posts).toEqual([]);
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        await page.getByRole('button', { name: 'Finish and open Transactions', exact: true }).click();
        await page.clock.fastForward(500);
        await expect.poll(() => reports).toEqual([{ type: 'uncaught_exception' }, { type: 'unhandled_rejection' }]);
        expect(posts).toEqual([]);
    });
}

for (const width of [390, 1440]) for (const scenario of [
    { status: 500, message: 'Synthetic earlier read failure', recovery: false },
    { status: 404, message: 'Resource not found.', recovery: false },
    { status: 404, message: 'Portfolio not found.', recovery: true },
]) {
    const { status, message, recovery } = scenario;
    test(`earlier GET ${status} ${recovery ? 'revokes the invalid active portfolio' : 'preserves the draft'} and defers diagnostics until Finish (${width}px)`, async ({ page }) => {
        const posts = await fixture(page, width, 'NSE');
        await openSale(page);
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        let release, readStarted = false, requestsAtRelease;
        const delayed = new Promise(resolve => { release = resolve; });
        const reports = diagnosticEvidence.get(page).reports;
        let failOnce = true;
        await page.route('**/api/transactions**', async route => {
            if (route.request().method() !== 'GET' || !failOnce) return route.fallback();
            failOnce = false;
            readStarted = true;
            await delayed;
            await route.fulfill({ status, json: { message } });
        });
        const response = page.waitForResponse(r => new URL(r.url()).pathname === '/api/transactions' && r.status() === status);
        try {
            await page.getByRole('button', { name: 'Finish and open Transactions', exact: true }).click();
            await expect.poll(() => readStarted).toBe(true);
            await page.goBack();
            await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
            await confirmVenue(page, 'NSE');
            await page.getByLabel('Quantity', { exact: true }).fill('2');
            await page.getByLabel('Price', { exact: true }).fill('130');
            await page.getByLabel('Notes', { exact: true }).fill('Unsaved sale edits survive');
            expect(reports).toEqual([]);
            expect(posts).toEqual([]);
            requestsAtRelease = diagnosticEvidence.get(page).requests.length;
        } finally { release(); }
        expect(await (await response).finished()).toBeNull();
        await page.clock.fastForward(5000);
        expect(diagnosticEvidence.get(page).requests).toHaveLength(requestsAtRelease);
        if (recovery) {
            await expect(page.getByRole('button', { name: 'Verify session and resume', exact: true })).toBeVisible();
            await expect(page.getByLabel('Notes', { exact: true })).toHaveCount(0);
            expect(reports).toEqual([]);
            expect(posts).toEqual([]);
            await page.getByRole('button', { name: 'Verify session and resume', exact: true }).click();
            await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
        } else {
            await expect(page.getByLabel('Quantity', { exact: true })).toHaveValue('2');
            await expect(page.getByLabel('Price', { exact: true })).toHaveValue('130');
            await expect(page.getByLabel('Notes', { exact: true })).toHaveValue('Unsaved sale edits survive');
            await expect(page.getByRole('checkbox', { name: 'I confirm the execution venue from my contract note' })).toBeChecked();
            await expect(page.getByRole('button', { name: 'Save Transaction', exact: true })).toBeEnabled();
            await expect(page.getByRole('button', { name: 'Verify session and resume', exact: true })).toHaveCount(0);
        }
        expect(reports).toEqual([]);
        expect(posts).toEqual([]);
        const notification = page.getByRole('button', { name: 'Close notification', exact: true });
        if (await notification.isVisible()) await notification.click();
        await page.getByRole('button', { name: 'Cancel sell', exact: true }).click();
        await page.getByRole('button', { name: 'Finish and open Transactions', exact: true }).click();
        await expect.poll(() => reports.length).toBe(1);
        await expectFailureDiagnostic(page, 'get', status);
        expect(reports[0].postDataJSON()).toMatchObject({ method: 'get', status });
        expect(reports[0].postDataJSON().endpoint).toMatch(/^\/api\/transactions/);
        expect(posts).toEqual([]);
    });
}

for (const width of [390, 1440]) {
    test(`Sell opens prefilled while an earlier notification read remains pending (${width}px)`, async ({ page }) => {
        const posts = await fixture(page, width, 'BSE');
        let release, started = false;
        const delayed = new Promise(resolve => { release = resolve; });
        await page.route('**/api/notification-center?*', async route => {
            started = true;
            await delayed;
            await route.fulfill({ json: { data: [], meta: { unread_count: 0, active_critical_count: 0 } } });
        });
        try {
            const requests = await openSale(page);
            expect(started).toBe(true);
            await expect(page.getByLabel('Quantity', { exact: true })).toHaveValue('4');
            await expect(page.getByLabel('Price', { exact: true })).toHaveValue('125');
            await confirmVenue(page, 'BSE');
            await page.clock.fastForward(180000);
            expect(requests).toEqual([]);
            expect(posts).toEqual([]);
            const response = page.waitForResponse(r => new URL(r.url()).pathname === '/api/notification-center');
            release();
            expect(await (await response).finished()).toBeNull();
            await expect(page.getByLabel('Stock', { exact: true })).toHaveValue('TCS — Tata Consultancy Services');
            expect(requests).toEqual([]);
            expect(posts).toEqual([]);
        } finally { release(); }
    });
}
