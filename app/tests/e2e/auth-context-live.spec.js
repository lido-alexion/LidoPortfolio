import { test, expect } from '@playwright/test';
import { execFileSync } from 'node:child_process';
import path from 'node:path';

const password = 'Disposable-E2E-Password-418!';
const apiTimeoutMs = 10_000;
const apiCall = (page, path, { method = 'GET', context = 'investor', body, token, profile, user, selector = true, transition = false } = {}) => page.evaluate(async (args) => {
    const headers = { Accept: 'application/json', 'X-Stox-Auth-Context': args.context };
    if (args.selector) {
        const transitionId = localStorage.getItem('stox_auth_transition_id');
        const transitionGeneration = localStorage.getItem(`stox_auth_transition_generation_${args.context}`);
        const lease = JSON.parse(localStorage.getItem(`stox_auth_transition_lease_${args.context}`) || 'null');
        if (transitionId && transitionGeneration && lease) headers['X-Stox-Session-Selector'] = `v2.${transitionId}.${lease.expires}.${lease.signature}.${transitionGeneration}`;
    }
    if (args.transition) headers['X-Stox-Session-Mode'] = 'transition';
    if (args.token) headers['X-CSRF-TOKEN'] = args.token;
    if (args.profile) headers['X-Profile-Id'] = String(args.profile);
    if (args.user) headers['X-Stox-Auth-User'] = String(args.user);
    if (args.body) headers['Content-Type'] = 'application/json';
    const response = await fetch(args.path, {
        method: args.method,
        credentials: 'same-origin',
        headers,
        body: args.body ? JSON.stringify(args.body) : undefined,
        signal: AbortSignal.timeout(args.timeoutMs),
    });
    return { status: response.status, body: await response.json().catch(() => null) };
}, { path, method, context, body, token, profile, user, selector, transition, timeoutMs: apiTimeoutMs });

async function csrf(page, context, transition = false) {
    await page.evaluate(({ authContext, transition }) => {
        const headers = { 'X-Stox-Auth-Context': authContext };
        const id = localStorage.getItem('stox_auth_transition_id');
        const generation = localStorage.getItem(`stox_auth_transition_generation_${authContext}`);
        const lease = JSON.parse(localStorage.getItem(`stox_auth_transition_lease_${authContext}`) || 'null');
        if (id && generation && lease) headers['X-Stox-Session-Selector'] = `v2.${id}.${lease.expires}.${lease.signature}.${generation}`;
        if (transition) headers['X-Stox-Session-Mode'] = 'transition';
        return fetch('/sanctum/csrf-cookie', {
            credentials: 'same-origin', headers, signal: AbortSignal.timeout(10_000),
        });
    }, { authContext: context, transition });
    const result = await apiCall(page, '/api/auth/csrf-token', { context, transition });
    expect(result.status).toBe(200);
    return result.body.token;
}

async function login(page, email, context = 'investor', remember = false) {
    let token = await csrf(page, context);
    const transitionId = await page.evaluate(() => {
        let id = localStorage.getItem('stox_auth_transition_id');
        if (!/^[a-f0-9]{64}$/.test(id || '')) {
            id = Array.from(crypto.getRandomValues(new Uint8Array(32)), (byte) => byte.toString(16).padStart(2, '0')).join('');
            localStorage.setItem('stox_auth_transition_id', id);
        }
        return id;
    });
    const transition = await apiCall(page, '/api/auth/transition', {
        method: 'POST', context, token, body: { transition_id: transitionId },
    });
    expect(transition.status, JSON.stringify(transition.body)).toBe(200);
    await page.evaluate(({ transition, role }) => {
        localStorage.setItem(`stox_auth_transition_generation_${role}`, String(transition.transition_generation));
        localStorage.setItem(`stox_auth_transition_lease_${role}`, JSON.stringify({ expires: transition.transition_lease_expires, signature: transition.transition_lease_signature }));
    }, { transition: transition.body, role: context });
    token = await csrf(page, context, true);
    const result = await apiCall(page, '/api/auth/login', {
        method: 'POST', context, token,
        body: { email, password, remember, ...transition.body },
    });
    expect(result.status, JSON.stringify(result.body)).toBe(200);
    return result.body.user;
}

async function openApiOnlyPage(page) {
    // These isolated contexts exercise Laravel's real cookie/CSRF endpoints,
    // but do not need the SPA. Loading the SPA starts its own background CSRF
    // bootstrap requests; those can rotate the same guest session cookie while
    // this fixture is acquiring a token, making the later login nondeterministic.
    await page.route('**/', (route) => route.fulfill({
        status: 200,
        contentType: 'text/html',
        body: '<!doctype html><html><head><meta name="csrf-token" content=""></head><body></body></html>',
    }));
    await page.goto('/');
}

test('real cookie sessions, independent role contexts, CSRF writes and portfolio ownership', async ({ browser }, testInfo) => {
    // The journey covers multiple independent browser sessions and real UI
    // flows; give it a bounded but realistic end-to-end budget. Individual
    // API calls have a shorter timeout so a saturated fixture server is
    // reported at the request that stalled.
    test.setTimeout(120_000);
    const context = await browser.newContext();
    const tabA = await context.newPage();
    const tabB = await context.newPage();
    // This case drives the transition protocol directly so it can assert the
    // exact stale-selector and cookie behavior. Loading the SPA in both tabs
    // would also run AuthContext's real bootstrap (CSRF + beginAuthTransition)
    // twice in the shared localStorage namespace, racing this controlled flow.
    // The real login UI and its bootstrap remain exercised by the Google
    // supersession case below.
    await Promise.all([tabA.goto('/auth-blank.html'), tabB.goto('/auth-blank.html')]);

    const investor = await login(tabA, 'investor-a@auth-e2e.example.test');
    const admin = await login(tabB, 'admin@auth-e2e.example.test', 'admin');
    expect(investor.is_admin).toBeFalsy();
    expect(admin.is_admin).toBeTruthy();

    // Both independently named cookies must coexist in the same browser jar.
    const cookies = await context.cookies();
    const investorSession = cookies.find((cookie) => /-session-v2-[a-f0-9]{20}-g[0-9]+$/.test(cookie.name));
    const adminSession = cookies.find((cookie) => /-session-admin-v2-[a-f0-9]{20}-g[0-9]+$/.test(cookie.name));
    expect(investorSession).toBeTruthy();
    expect(adminSession).toBeTruthy();
    expect(investorSession.httpOnly).toBeTruthy();
    expect(adminSession.httpOnly).toBeTruthy();
    expect((await apiCall(tabA, '/api/auth/me')).body.user.id).toBe(investor.id);
    expect((await apiCall(tabB, '/api/auth/me', { context: 'admin' })).body.user.id).toBe(admin.id);

    // Advancing investor generations must not evict the independently active
    // administrator alias or its identity.
    await login(tabA, 'investor-a@auth-e2e.example.test');
    expect((await apiCall(tabB, '/api/auth/me', { context: 'admin' })).body.user.id).toBe(admin.id);
    expect((await context.cookies()).some((cookie) => cookie.name === adminSession.name)).toBeTruthy();

    // A same-browser login advances shared localStorage generation. The other
    // tab must select that generation and observe the newly active identity.
    await login(tabA, 'investor-b@auth-e2e.example.test');
    const crossTabIdentity = await apiCall(tabB, '/api/auth/me');
    expect(crossTabIdentity.status).toBe(200);
    expect(crossTabIdentity.body.user.email).toBe('investor-b@auth-e2e.example.test');
    await login(tabA, 'investor-a@auth-e2e.example.test');

    const investorList = await apiCall(tabA, '/api/portfolios', { user: investor.id });
    expect(investorList.status).toBe(200);
    expect(investorList.body.data.map((portfolio) => portfolio.name)).toEqual([
        'Investor A Default',
        'Investor A Secondary',
    ]);
    const ownedProfile = investorList.body.data[0].id;
    const secondOwnedProfile = investorList.body.data[1].id;

    // Drive the real switcher in both same-identity tabs. Selection is
    // sessionStorage state, so choosing a portfolio in one tab stays local.
    await tabA.evaluate(() => sessionStorage.setItem('stox_auth_session_context', 'investor'));
    await tabB.evaluate(() => sessionStorage.setItem('stox_auth_session_context', 'investor'));
    await Promise.all([tabA.goto('/holdings'), tabB.goto('/holdings')]);
    // Fresh disposable investors are eligible for the real guided-tour welcome
    // prompt. Dismiss it through its normal control before exercising the
    // portfolio switcher; a force click here would bypass the modal contract.
    const welcomeA = tabA.getByRole('dialog', { name: 'Welcome to StoX' });
    const welcomeB = tabB.getByRole('dialog', { name: 'Welcome to StoX' });
    await expect(welcomeA).toBeVisible();
    await expect(welcomeB).toBeVisible();
    await welcomeA.getByRole('button', { name: 'Skip for now', exact: true }).click();
    await welcomeB.getByRole('button', { name: 'Skip for now', exact: true }).click();
    await expect(welcomeA).toBeHidden();
    await expect(welcomeB).toBeHidden();
    const switcherA = tabA.locator('.lido-portfolio-switcher');
    const switcherB = tabB.locator('.lido-portfolio-switcher');
    await expect(switcherA).toBeVisible();
    await expect(switcherB).toBeVisible();
    await switcherA.click();
    await tabA.locator('.lido-portfolio-menu').getByRole('button', { name: /Investor A Secondary/ }).click();
    await expect(switcherA).toContainText('Investor A Secondary');
    await expect(switcherB).toContainText('Investor A Default');
    await tabA.reload();
    await expect(switcherA).toContainText('Investor A Secondary');
    await tabB.evaluate(() => window.open(location.href, '_blank'));
    const duplicateTab = context.pages().at(-1);
    await expect(duplicateTab.locator('.lido-portfolio-switcher')).toContainText('Investor A Default');

    const csrfToken = await csrf(tabA, 'investor');
    const profileBeforeCsrfChecks = (await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        profile: ownedProfile, user: investor.id,
    })).body.data.name;
    const missingCsrf = await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        method: 'PUT', profile: ownedProfile, user: investor.id,
        body: { name: 'Missing CSRF' },
    });
    expect([419, 403]).toContain(missingCsrf.status);
    expect((await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        profile: ownedProfile, user: investor.id,
    })).body.data.name).toBe(profileBeforeCsrfChecks);

    // The selected admin session has a different CSRF token. An investor
    // token must not authorize a write under that session, even in the same
    // browser context and with Chromium's same-origin Fetch Metadata header.
    const wrongContextCsrf = await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        method: 'PUT', context: 'admin', token: csrfToken, profile: ownedProfile,
        user: investor.id, body: { name: 'Wrong context CSRF' },
    });
    expect([401, 403, 419]).toContain(wrongContextCsrf.status);
    expect((await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        profile: ownedProfile, user: investor.id,
    })).body.data.name).toBe(profileBeforeCsrfChecks);

    const validCsrfWrite = await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        method: 'PUT', context: 'investor', token: csrfToken, profile: ownedProfile,
        user: investor.id, body: { name: 'E2E CSRF Valid Write' },
    });
    expect(validCsrfWrite.status).toBe(200);
    expect((await apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
        profile: ownedProfile, user: investor.id,
    })).body.data.name).toBe('E2E CSRF Valid Write');

    // A second independent login is revocable from the active browser session.
    const revocationContext = await browser.newContext();
    const revocationPage = await revocationContext.newPage();
    await openApiOnlyPage(revocationPage);
    await login(revocationPage, 'investor-a@auth-e2e.example.test');
    const sessions = await apiCall(tabA, '/api/auth/sessions', { user: investor.id });
    expect(sessions.status).toBe(200);
    const remoteSession = sessions.body.data.find((session) => !session.is_current);
    expect(remoteSession).toBeTruthy();
    const revokeToken = await csrf(tabA, 'investor');
    const revoked = await apiCall(tabA, `/api/auth/sessions/${remoteSession.id}`, {
        method: 'DELETE', token: revokeToken, user: investor.id,
    });
    expect(revoked.status).toBe(200);
    expect((await apiCall(revocationPage, '/api/portfolios')).status).toBe(401);
    await revocationContext.close();

    // Real browser requests share one investor cookie and CSRF session, while
    // independent tabs send overlapping writes scoped to their selected profile.
    const concurrentToken = await csrf(tabA, 'investor');
    const concurrentWrites = await Promise.all([
        apiCall(tabA, `/api/portfolios/${ownedProfile}`, {
            method: 'PUT', token: concurrentToken, profile: ownedProfile, user: investor.id,
            body: { name: 'E2E Concurrent Alpha' },
        }),
        apiCall(tabB, `/api/portfolios/${secondOwnedProfile}`, {
            method: 'PUT', token: concurrentToken, profile: secondOwnedProfile, user: investor.id,
            body: { name: 'E2E Concurrent Beta' },
        }),
    ]);
    expect(concurrentWrites.map((response) => response.status)).toEqual([200, 200]);
    await tabB.reload();
    expect((await apiCall(tabB, '/api/auth/me')).body.user.id).toBe(investor.id);

    // Deleting a portfolio in one tab must recover another same-user tab whose
    // tab-local selection points at the deleted profile. The broadcast is
    // user-scoped, so an unrelated account tab does not consume this event.
    expect(await tabA.evaluate(() => sessionStorage.getItem('portfolio_active_id')))
        .toBe(String(secondOwnedProfile));
    await tabB.goto('/portfolios');
    const secondaryRow = tabB.locator('.list-group-item').filter({ hasText: 'E2E Concurrent Beta' });
    const acceptDelete = tabB.waitForEvent('dialog').then((dialog) => dialog.accept());
    await secondaryRow.getByRole('button', { name: 'Delete', exact: true }).click();
    await acceptDelete;
    await expect.poll(() => tabA.evaluate(() => sessionStorage.getItem('portfolio_active_id')))
        .toBe(String(ownedProfile));
    // Only the default portfolio remains, so the switcher correctly disappears.
    await expect(tabA.locator('.lido-portfolio-switcher')).toHaveCount(0);
    await expect(tabB.locator('.list-group-item').filter({ hasText: 'E2E Concurrent Beta' })).toHaveCount(0);
    await tabA.screenshot({ path: testInfo.outputPath('same-user-deletion-recovery.png'), fullPage: true });
    await tabB.screenshot({ path: testInfo.outputPath('deleted-portfolio-list.png'), fullPage: true });

    const otherUser = await login(tabA, 'investor-b@auth-e2e.example.test');
    // Confirm the shared cookie now resolves to B before probing A's portfolio.
    // This distinguishes a stale browser/header race from ownership behavior.
    const switchedIdentity = await apiCall(tabA, '/api/auth/me');
    expect(switchedIdentity.status, JSON.stringify(switchedIdentity.body)).toBe(200);
    expect(switchedIdentity.body.user.id).toBe(otherUser.id);
    const otherList = await apiCall(tabA, '/api/portfolios', { user: otherUser.id });
    const foreignProfile = investorList.body.data[0].id;
    const denied = await apiCall(tabA, `/api/portfolios/${foreignProfile}`, { user: otherUser.id });
    expect(denied.status).toBe(404);

    // The shared investor cookie now belongs to investor B, so an explicitly
    // stale investor-A mutation from the other tab must be rejected.
    const staleToken = await csrf(tabB, 'investor');
    const staleWrite = await apiCall(tabB, '/api/portfolios', {
        method: 'POST', token: staleToken, profile: ownedProfile,
        user: investor.id, body: { name: 'Stale identity write' },
    });
    expect(staleWrite.status).toBe(401);

    expect((await apiCall(tabB, '/api/auth/me')).body.user.id).toBe(otherUser.id);
    const adminStillActive = await apiCall(tabB, '/api/auth/me', { context: 'admin' });
    expect(adminStillActive.body.user.id).toBe(admin.id);
    const adminNoInvestorRoute = await apiCall(tabB, '/api/portfolios', { context: 'admin', user: admin.id });
    expect([401, 403]).toContain(adminNoInvestorRoute.status);

    // Logout affects the selected investor context only; admin remains live.
    const investorLogoutToken = await csrf(tabA, 'investor');
    const investorTransitionId = await tabA.evaluate(() => localStorage.getItem('stox_auth_transition_id'));
    const logoutTransition = await apiCall(tabA, '/api/auth/transition', {
        method: 'POST', token: investorLogoutToken,
        body: { transition_id: investorTransitionId },
    });
    expect(logoutTransition.status).toBe(200);
    await tabA.evaluate((transition) => { localStorage.setItem('stox_auth_transition_generation_investor', String(transition.transition_generation)); localStorage.setItem('stox_auth_transition_lease_investor', JSON.stringify({ expires: transition.transition_lease_expires, signature: transition.transition_lease_signature })); }, logoutTransition.body);
    const logout = await apiCall(tabA, '/api/auth/logout', {
        method: 'POST', token: investorLogoutToken, body: logoutTransition.body,
    });
    expect(logout.status).toBe(200);
    const investorAfterLogout = await apiCall(tabB, '/api/auth/me');
    expect(investorAfterLogout.status).toBe(401);
    expect(investorAfterLogout.body.user).toBeNull();
    expect((await apiCall(tabB, '/api/portfolios')).status).toBe(401);
    expect((await apiCall(tabB, '/api/auth/me', { context: 'admin' })).body.user.id).toBe(admin.id);

    // Age the real disposable database session row so the next request proves
    // server-side expiry instead of merely deleting a browser cookie.
    const expiryContext = await browser.newContext();
    const expiryPage = await expiryContext.newPage();
    await openApiOnlyPage(expiryPage);
    const expiryUser = await login(expiryPage, 'investor-b@auth-e2e.example.test');
    const expiringSession = await apiCall(expiryPage, '/api/auth/sessions', { user: expiryUser.id });
    expect(expiringSession.status).toBe(200);
    const currentSession = expiringSession.body.data.find((session) => session.is_current);
    expect(currentSession).toBeTruthy();
    execFileSync('php', [
        path.resolve('tests/e2e/authFixture.php'), 'expire-session', currentSession.id,
    ], { cwd: path.resolve('.') });
    expect((await apiCall(expiryPage, '/api/portfolios', { user: expiryUser.id })).status).toBe(401);
    expect((await apiCall(tabA, '/api/auth/me', { context: 'admin' })).body.user.id).toBe(admin.id);

    // Signing out of the administrator context must preserve the active
    // investor session just as investor logout above preserved administrator.
    // Restore B in the original shared browser after the explicit investor
    // logout above, rather than treating the separate expiry jar as a login.
    const restoredInvestor = await login(tabA, 'investor-b@auth-e2e.example.test');
    expect(restoredInvestor.id).toBe(otherUser.id);
    const adminLogoutToken = await csrf(tabB, 'admin');
    const adminLogout = await apiCall(tabB, '/api/auth/logout', {
        method: 'POST', context: 'admin', token: adminLogoutToken,
    });
    expect(adminLogout.status).toBe(200);
    const adminAfterLogout = await apiCall(tabB, '/api/auth/me', { context: 'admin' });
    expect(adminAfterLogout.status).toBe(401);
    expect(adminAfterLogout.body.user).toBeNull();
    const legacyAdminAfterLogout = await apiCall(tabB, '/api/auth/me', { context: 'admin', selector: false });
    expect(legacyAdminAfterLogout.status).toBe(200);
    expect(legacyAdminAfterLogout.body.user).toBeNull();
    expect((await apiCall(tabB, '/api/admin/stocks', { context: 'admin' })).status).toBe(401);
    expect((await apiCall(tabB, '/api/auth/me', { context: 'investor' })).body.user.id).toBe(otherUser.id);

    // Remember-me restores an expired server session by issuing a fresh
    // session. Revoke that renewed device through SessionManagementService;
    // shared account-token rotation is not the device revocation contract.
    const rememberContext = await browser.newContext();
    const rememberPage = await rememberContext.newPage();
    await openApiOnlyPage(rememberPage);
    const rememberedUser = await login(rememberPage, 'investor-a@auth-e2e.example.test', 'investor', true);
    const recaller = (await rememberContext.cookies()).find((cookie) => cookie.name.startsWith('remember_web_'));
    expect(recaller).toBeTruthy();
    const rememberedSessions = await apiCall(rememberPage, '/api/auth/sessions', { user: rememberedUser.id });
    const priorRememberSession = rememberedSessions.body.data.find((session) => session.is_current);
    execFileSync('php', [path.resolve('tests/e2e/authFixture.php'), 'expire-session', priorRememberSession.id], { cwd: path.resolve('.') });
    expect((await apiCall(rememberPage, '/api/auth/me')).body.user.id).toBe(rememberedUser.id);
    const renewedSessions = await apiCall(rememberPage, '/api/auth/sessions', { user: rememberedUser.id });
    const renewedSession = renewedSessions.body.data.find((session) => session.is_current);
    expect(renewedSession.id).not.toBe(priorRememberSession.id);
    execFileSync('php', [path.resolve('tests/e2e/authFixture.php'), 'revoke-device-session', 'investor-a@auth-e2e.example.test', renewedSession.id], { cwd: path.resolve('.') });
    // The browser login uses a generation-scoped alias, not the legacy base
    // session cookie. Clear all session aliases so this probe actually tests
    // remember-token revocation rather than reusing the live session.
    const sessionCookieNames = (await rememberContext.cookies())
        .map((cookie) => cookie.name)
        .filter((name) => name.startsWith('stox-auth-e2e-session'));
    for (const name of sessionCookieNames) await rememberContext.clearCookies({ name });
    const revokedRememberProbe = await apiCall(rememberPage, '/api/auth/me');
    expect(revokedRememberProbe.status).toBe(401);
    expect(revokedRememberProbe.body.user).toBeNull();
    expect((await apiCall(rememberPage, '/api/portfolios')).status).toBe(401);
    expect((await apiCall(tabB, '/api/auth/me')).body.user.id).toBe(otherUser.id);
    await rememberContext.close();

    await expiryContext.close();
    await context.close();
});

test('versioned migration retires a captured legacy cookie without ending another device session', async ({ browser }) => {
    test.setTimeout(45_000);
    const migratedContext = await browser.newContext();
    const otherContext = await browser.newContext();
    const migratedPage = await migratedContext.newPage();
    const otherPage = await otherContext.newPage();
    await Promise.all([openApiOnlyPage(migratedPage), openApiOnlyPage(otherPage)]);

    const loginLegacy = async (page) => {
        const token = await csrf(page, 'investor');
        const response = await apiCall(page, '/api/auth/login', {
            method: 'POST', context: 'investor', selector: false, token,
            body: { email: 'investor-a@auth-e2e.example.test', password, remember: false },
        });
        expect(response.status, JSON.stringify(response.body)).toBe(200);
        return response.body.user;
    };
    const principal = await loginLegacy(migratedPage);
    await loginLegacy(otherPage);
    const legacyCookie = (await migratedContext.cookies()).find((cookie) => /-session$/.test(cookie.name));
    expect(legacyCookie).toBeTruthy();

    const csrfToken = await csrf(migratedPage, 'investor');
    const transitionId = await migratedPage.evaluate(() => Array.from(
        crypto.getRandomValues(new Uint8Array(32)), (byte) => byte.toString(16).padStart(2, '0'),
    ).join(''));
    const transition = await apiCall(migratedPage, '/api/auth/transition', {
        method: 'POST', context: 'investor', selector: false, token: csrfToken,
        body: { transition_id: transitionId },
    });
    expect(transition.status, JSON.stringify(transition.body)).toBe(200);
    await migratedPage.evaluate(({ result }) => {
        localStorage.setItem('stox_auth_transition_id', result.transition_id);
        localStorage.setItem('stox_auth_transition_generation_investor', String(result.transition_generation));
        localStorage.setItem('stox_auth_transition_lease_investor', JSON.stringify({
            expires: result.transition_lease_expires, signature: result.transition_lease_signature,
        }));
    }, { result: transition.body });

    const logout = await apiCall(migratedPage, '/api/auth/logout', {
        method: 'POST', context: 'investor', token: csrfToken,
        body: transition.body,
    });
    expect(logout.status, JSON.stringify(logout.body)).toBe(200);

    // Reinstall the captured pre-upgrade cookie after logout expired its local
    // copy. Headerless auth/me keeps its native guest payload contract.
    await migratedContext.addCookies([legacyCookie]);
    const replay = await apiCall(migratedPage, '/api/auth/me', { selector: false });
    expect(replay.status).toBe(200);
    expect(replay.body).toEqual({ user: null });
    const protectedReplay = await apiCall(migratedPage, '/api/portfolios', { selector: false });
    expect(protectedReplay.status).toBe(401);

    const otherDevice = await apiCall(otherPage, '/api/auth/me', { selector: false });
    expect(otherDevice.status).toBe(200);
    expect(otherDevice.body.user.id).toBe(principal.id);
    await migratedContext.close();
    await otherContext.close();
});

test('real UI logout ends investor session and leaves the independent admin session live', async ({ browser }) => {
    const context = await browser.newContext();
    const adminTab = await context.newPage();
    await adminTab.goto('/auth-blank.html');
    const admin = await login(adminTab, 'admin@auth-e2e.example.test', 'admin');

    const investorTab = await context.newPage();
    await investorTab.goto('/login');
    await investorTab.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await investorTab.getByLabel('Password').fill(password);
    await investorTab.getByRole('button', { name: 'Login' }).click();
    await expect(investorTab).toHaveURL(/\/$/);
    expect((await apiCall(investorTab, '/api/auth/me')).body.user.is_admin).toBeFalsy();

    await investorTab.getByRole('button', { name: /Profile menu for/ }).click();
    const logoutNavigation = investorTab.waitForNavigation({ waitUntil: 'domcontentloaded' });
    await investorTab.getByRole('button', { name: 'Logout' }).click();
    await logoutNavigation;
    // Logout deliberately performs a full-document navigation after its API
    // request. Prove the guest UI rendered, then probe the shared cookie jar
    // from the stable admin tab so page.evaluate cannot race that navigation.
    await expect(investorTab.getByRole('button', { name: 'Login' })).toBeVisible();
    await expect(investorTab.getByRole('button', { name: /Profile menu for/ })).toHaveCount(0);
    await expect.poll(async () => (await apiCall(adminTab, '/api/auth/me', { context: 'investor' })).status).toBe(401);
    const survivingAdmin = await apiCall(adminTab, '/api/auth/me', { context: 'admin' });
    expect(survivingAdmin.status).toBe(200);
    expect(survivingAdmin.body.user.id).toBe(admin.id);
    await context.close();
});

test('authenticated account menu opens the other role in a separate tab and normal tabs stay investor by default', async ({ browser }) => {
    const context = await browser.newContext();
    const adminTab = await context.newPage();

    // Reproduce admin login from a genuinely logged-out UI entry, including
    // the explicit role selector that must win over the normal investor default.
    await adminTab.goto('/login?auth_context=admin');
    await expect(adminTab.getByText('Administrator sign-in', { exact: true })).toBeVisible();
    await adminTab.getByLabel('Email').fill('admin@auth-e2e.example.test');
    await adminTab.getByLabel('Password').fill(password);
    await adminTab.getByRole('button', { name: 'Login' }).click();
    await expect(adminTab).toHaveURL(/\/settings\/users$/);
    await expect(adminTab.getByRole('button', { name: /Profile menu for .*Administrator account/ })).toBeVisible();
    await adminTab.reload();
    expect((await apiCall(adminTab, '/api/auth/me', { context: 'admin' })).body.user.is_admin).toBeTruthy();
    expect((await apiCall(adminTab, '/api/portfolios', { context: 'admin' })).status).toBe(403);

    // From the signed-in admin UI, open investor sign-in without ending or
    // replacing the administrator session. Authenticate through the real form.
    await adminTab.getByRole('button', { name: /Profile menu for .*Administrator account/ }).click();
    const investorPopupPromise = adminTab.waitForEvent('popup');
    await adminTab.getByRole('link', { name: 'Open Investor account in a new tab' }).click();
    const investorTab = await investorPopupPromise;
    await expect(investorTab.getByText('Investor sign-in', { exact: true })).toBeVisible();
    await investorTab.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await investorTab.getByLabel('Password').fill(password);
    await investorTab.getByRole('button', { name: 'Login' }).click();
    await expect(investorTab).toHaveURL(/\/$/);
    await expect(investorTab.getByRole('button', { name: /Profile menu for .*Investor account/ })).toBeVisible();
    const investor = (await apiCall(investorTab, '/api/auth/me')).body.user;
    expect(investor.is_admin).toBeFalsy();
    const investorPortfolios = await apiCall(investorTab, '/api/portfolios', { user: investor.id });
    expect(investorPortfolios.status).toBe(200);
    // Earlier journeys may rename A's default and delete its secondary
    // portfolio in the shared disposable fixture. This menu test needs an
    // owned portfolio, not a particular name or count; strict multi-portfolio
    // coverage remains in the portfolio isolation journey above.
    expect(investorPortfolios.body.data.length).toBeGreaterThan(0);
    const investorPortfolioId = investorPortfolios.body.data[0].id;
    // Named foreign portfolios deliberately return 404; the collection remains 403.
    expect((await apiCall(adminTab, `/api/portfolios/${investorPortfolioId}`, { context: 'admin' })).status).toBe(404);

    // A fresh ordinary browser tab selects investor, while the explicit role
    // URL is the only thing that opens the admin context from that same UI.
    const ordinaryTab = await context.newPage();
    await ordinaryTab.goto('/');
    await expect(ordinaryTab.getByRole('button', { name: /Profile menu for .*Investor account/ })).toBeVisible();
    expect((await apiCall(ordinaryTab, '/api/auth/me')).body.user.id).toBe(investor.id);
    await investorTab.reload();
    expect((await apiCall(investorTab, '/api/auth/me')).body.user.id).toBe(investor.id);
    expect((await apiCall(investorTab, `/api/portfolios/${investorPortfolioId}`, {
        profile: investorPortfolioId, user: investor.id,
    })).status).toBe(200);

    // These pages have completed their assertions. Close their dashboard/admin
    // polling before opening another full SPA tab so startup remains isolated
    // from fixture work; the remaining admin session is checked through the
    // second tab below.
    await ordinaryTab.close();
    await adminTab.close();

    await investorTab.getByRole('button', { name: /Profile menu for .*Investor account/ }).click();
    const adminPopupPromise = investorTab.waitForEvent('popup');
    await investorTab.getByRole('link', { name: 'Open Administrator account in a new tab' }).click();
    const secondAdminTab = await adminPopupPromise;
    await expect(secondAdminTab.getByRole('button', { name: /Profile menu for .*Administrator account/ })).toBeVisible();
    expect((await apiCall(secondAdminTab, '/api/auth/me', { context: 'admin' })).body.user.is_admin).toBeTruthy();
    expect((await apiCall(secondAdminTab, '/api/portfolios', { context: 'admin' })).status).toBe(403);

    // Logout in the investor tab is role-local and does not sign out admin.
    await investorTab.getByRole('button', { name: /Profile menu for .*Investor account/ }).click();
    const logoutNavigation = investorTab.waitForNavigation({ waitUntil: 'domcontentloaded' });
    await investorTab.getByRole('button', { name: 'Logout' }).click();
    await logoutNavigation;
    await expect(investorTab.getByRole('button', { name: 'Login' })).toBeVisible();
    expect((await apiCall(secondAdminTab, '/api/auth/me', { context: 'admin' })).status).toBe(200);
    await context.close();
});

test('login role choice recovers from a verified role mismatch without disclosing roles for wrong credentials', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto('/login');
    await expect(page.getByRole('navigation', { name: 'Choose sign-in context' })).toBeVisible();

    // Incorrect credentials keep the generic failure and do not reveal whether
    // the account exists or which role it has.
    await page.getByLabel('Email').fill('admin@auth-e2e.example.test');
    await page.getByLabel('Password').fill('Incorrect-Disposable-Password!');
    await page.getByRole('button', { name: 'Login' }).click();
    await expect(page.getByRole('alert')).toContainText('The provided credentials are incorrect.');
    await expect(page.getByRole('alert')).not.toContainText('matching sign-in context');
    await expect(page.getByRole('link', { name: 'Continue to Administrator sign-in' })).toHaveCount(0);

    // Correct credentials in the wrong explicit context return actionable
    // recovery, then the same user can choose admin and authenticate normally.
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Login' }).click();
    await expect(page.getByRole('alert')).toContainText('Use the matching sign-in context for this account.');
    await page.getByRole('link', { name: 'Continue to Administrator sign-in' }).click();
    await expect(page).toHaveURL(/\/login\?auth_context=admin$/);
    await page.getByLabel('Email').fill('admin@auth-e2e.example.test');
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Login' }).click();
    await expect(page).toHaveURL(/\/settings\/users$/);
    await expect(page.getByRole('button', { name: /Profile menu for .*Administrator account/ })).toBeVisible();

    // The opposite entry direction follows the same explicit choice and keeps
    // administrator credentials from silently switching the active context.
    await page.getByRole('button', { name: /Profile menu for .*Administrator account/ }).click();
    const investorPopupPromise = page.waitForEvent('popup');
    await page.getByRole('link', { name: 'Open Investor account in a new tab' }).click();
    const investorPage = await investorPopupPromise;
    await investorPage.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await investorPage.getByLabel('Password').fill(password);
    await investorPage.getByRole('button', { name: 'Login' }).click();
    await expect(investorPage).toHaveURL(/\/$/);
    await expect(investorPage.getByRole('button', { name: /Profile menu for .*Investor account/ })).toBeVisible();
    const isolatedContext = await browser.newContext();
    const wrongInvestorContext = await isolatedContext.newPage();
    await wrongInvestorContext.goto('/login?auth_context=admin');
    await wrongInvestorContext.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await wrongInvestorContext.getByLabel('Password').fill(password);
    await wrongInvestorContext.getByRole('button', { name: 'Login' }).click();
    await expect(wrongInvestorContext.getByRole('alert')).toContainText('Use the matching sign-in context for this account.');
    await wrongInvestorContext.getByRole('link', { name: 'Continue to Investor sign-in' }).click();
    await expect(wrongInvestorContext).toHaveURL(/\/login\?auth_context=investor$/);
    await wrongInvestorContext.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await wrongInvestorContext.getByLabel('Password').fill(password);
    await wrongInvestorContext.getByRole('button', { name: 'Login' }).click();
    await expect(wrongInvestorContext).toHaveURL(/\/$/);
    await expect(wrongInvestorContext.getByRole('button', { name: /Profile menu for .*Investor account/ })).toBeVisible();
    await isolatedContext.close();
    await context.close();
});

test('versioned-session browser rejects an in-flight synthetic Google login superseded by native login', async ({ browser }) => {
    const context = await browser.newContext();
    const googleTab = await context.newPage();
    const nativeTab = await context.newPage();
    await context.route('https://accounts.google.com/gsi/client', (route) => route.fulfill({
        status: 200,
        contentType: 'application/javascript',
        body: `window.google={accounts:{id:{initialize(o){window.__gisCallback=o.callback;window.__firstGoogleCallback=window.__firstGoogleCallback||o.callback},renderButton(el){const b=document.createElement('button');b.textContent='Synthetic Google';b.onclick=()=>window.__gisPromise=window.__gisCallback({credential:'synthetic-google-token-418'});el.appendChild(b)}}}};`,
    }));

    await googleTab.goto('/login');
    await googleTab.getByRole('button', { name: 'Synthetic Google' }).waitFor();
    let signalRequest;
    let signaled = false;
    const requestStarted = new Promise((resolve) => { signalRequest = resolve; });
    let releaseRequests;
    const requestGate = new Promise((resolve) => { releaseRequests = resolve; });
    await context.route('**/api/auth/google/login', async (route) => {
        if (!signaled) { signaled = true; signalRequest(); }
        await requestGate;
        await route.continue();
    });
    await googleTab.getByRole('button', { name: 'Synthetic Google' }).click();
    await requestStarted;
    await nativeTab.goto('/auth-blank.html');
    const nativeUser = await login(nativeTab, 'investor-a@auth-e2e.example.test');
    releaseRequests();
    await googleTab.evaluate(() => window.__gisPromise);

    // AuthContext can show both its inline error and a toast. Scope the check
    // to the login card's persistent inline alert to avoid matching the toast.
    await expect(googleTab.locator('.login-card').getByRole('alert').filter({
        hasText: /This session selector is stale/i,
    })).toBeVisible();
    expect((await apiCall(googleTab, '/api/auth/me')).body.user.id).toBe(nativeUser.id);
    await googleTab.evaluate(() => window.__firstGoogleCallback({ credential: 'synthetic-google-token-418' }));
    expect((await apiCall(nativeTab, '/api/auth/me')).body.user.id).toBe(nativeUser.id);
    await context.close();
});

test('admin profile exposes Google linking in admin context without investor portfolio access', async ({ browser }) => {
    const context = await browser.newContext({ viewport: { width: 390, height: 844 } });
    const page = await context.newPage();
    await page.goto('/auth-blank.html');
    const investor = await login(page, 'investor-a@auth-e2e.example.test');
    const admin = await login(page, 'admin@auth-e2e.example.test', 'admin');
    expect(investor.is_admin).toBeFalsy();
    expect(admin.is_admin).toBeTruthy();

    await page.route('https://accounts.google.com/gsi/client', route => route.fulfill({
        status: 200,
        contentType: 'application/javascript',
        body: `window.google={accounts:{id:{initialize(o){window.__gisCallback=o.callback},renderButton(el,options){window.__gisRequestedWidth=options.width;const frame=document.createElement('iframe');frame.title='Synthetic Google';frame.width='240';frame.height='40';frame.style.border='0';frame.srcdoc='<!doctype html><style>html,body{margin:0}</style><button style="box-sizing:border-box;width:240px;height:40px" type="button">Synthetic Google</button>';frame.onload=()=>{frame.contentDocument.querySelector('button').onclick=()=>window.parent.__gisCallback({credential:'synthetic-google-token-418'})};el.appendChild(frame)}}}};`,
    }));
    // Select the active account through the same explicit role URL the app
    // offers, so AuthContext and API requests initialize from a real browser
    // entry instead of test code mutating private sessionStorage keys.
    await page.goto('/profile?auth_context=admin');
    await expect(page).toHaveURL(/\/profile\?auth_context=admin$/);
    const adminGoogleConfig = await apiCall(page, '/api/auth/google/config', { context: 'admin', user: admin.id });
    expect(adminGoogleConfig.status, JSON.stringify(adminGoogleConfig.body)).toBe(200);
    expect(adminGoogleConfig.body).toEqual({ enabled: true, client_id: 'synthetic-client-418.apps.example.test' });
    await expect(page.getByRole('region', { name: 'Google sign-in settings' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Link with Google' })).toBeVisible();
    expect((await apiCall(page, '/api/profile', { context: 'admin', user: admin.id })).status).toBe(200);
    expect((await apiCall(page, '/api/auth/google/identity', { context: 'admin', user: admin.id })).body.linked).toBeFalsy();
    expect((await apiCall(page, '/api/portfolios', { context: 'admin', user: admin.id })).status).toBe(403);

    await page.getByRole('button', { name: 'Link with Google' }).click();
    await expect(page.getByRole('button', { name: 'Cancel Linking' })).toBeVisible();
    await page.getByRole('button', { name: 'Cancel Linking' }).click();
    await expect(page.getByRole('button', { name: 'Link with Google' })).toBeVisible();
    await page.getByRole('button', { name: 'Link with Google' }).click();
    const passwordField = page.getByLabel('Confirm your StoX password');
    await expect(passwordField).toBeVisible();
    const verify = page.getByRole('button', { name: 'Verify' });
    await expect(verify).toBeDisabled();
    await expect(page.locator('#google-verify-reason')).toHaveText('Enter at least 8 characters to enable Verify.');
    // Disabled buttons cannot receive keyboard focus or reliably expose
    // descriptions, so the focusable wrapper owns the accessible tooltip.
    const actionTooltip = verify.locator('..');
    await expect(actionTooltip).toHaveAttribute('tabindex', '0');
    await expect(actionTooltip).toHaveAttribute('aria-describedby', 'google-identity-action-tooltip-text');
    await expect(page.getByRole('tooltip')).toHaveText('Enter at least 8 characters to enable Verify.');
    await actionTooltip.hover();
    await actionTooltip.focus();
    await expect(page.getByRole('tooltip')).toHaveCSS('opacity', '1');
    const checkAttachedGeometry = async () => {
        const geometry = await passwordField.evaluate(input => {
            const button = input.parentElement.querySelector('button');
            const a = input.getBoundingClientRect(); const b = button.getBoundingClientRect();
            const inputStyle = getComputedStyle(input); const buttonStyle = getComputedStyle(button);
            return { inputHeight: a.height, buttonHeight: b.height, gap: b.left - a.right,
                inputLeftRadius: parseFloat(inputStyle.borderTopLeftRadius), inputRightRadius: parseFloat(inputStyle.borderTopRightRadius),
                buttonLeftRadius: parseFloat(buttonStyle.borderTopLeftRadius), buttonRightRadius: parseFloat(buttonStyle.borderTopRightRadius) };
        });
        expect(geometry.inputHeight).toBeCloseTo(geometry.buttonHeight, 0);
        expect(Math.abs(geometry.gap)).toBeLessThanOrEqual(1);
        expect(geometry.inputLeftRadius).toBeGreaterThan(0);
        expect(geometry.inputRightRadius).toBe(0);
        expect(geometry.buttonLeftRadius).toBe(0);
        expect(geometry.buttonRightRadius).toBeGreaterThan(0);
    };
    await checkAttachedGeometry();
    await page.setViewportSize({ width: 1440, height: 900 });
    await checkAttachedGeometry();
    await page.setViewportSize({ width: 390, height: 844 });
    await passwordField.fill('1234567');
    await expect(verify).toBeDisabled();
    await passwordField.fill('12345678');
    await expect(verify).toBeEnabled();
    await passwordField.fill('wrong-password-418');
    await verify.click();
    await expect(page.getByRole('alert')).toContainText('Password');
    await expect(passwordField).toHaveClass(/is-invalid/);
    await passwordField.fill(password);
    await verify.focus();
    await expect(verify).toBeFocused();
    await verify.hover();
    await expect(verify).toBeEnabled();
    await verify.click();
    await expect(page.getByLabel('Confirm your StoX password')).toHaveCount(0);
    await page.frameLocator('.google-identity-provider iframe').getByRole('button', { name: 'Synthetic Google' }).waitFor();
    await expect(page.getByRole('button', { name: 'Cancel Linking' })).toBeVisible();
    await expect(page.getByRole('button', { name: 'Connect with Google' })).toHaveCount(0);
    const checkProviderCancelGeometry = async () => {
        const geometry = await page.evaluate(() => {
            const providerElement = document.querySelector('.google-identity-provider');
            const frameElement = providerElement.querySelector('iframe');
            const provider = providerElement.getBoundingClientRect();
            const frame = frameElement.getBoundingClientRect();
            const cancelButton = document.querySelector('button[aria-label="Cancel Linking"]');
            const cancel = cancelButton.getBoundingClientRect();
            const actions = document.querySelector('.google-identity-connect-actions').getBoundingClientRect();
            const card = document.querySelector('.google-identity-settings .card-body').getBoundingClientRect();
            const viewportWidth = document.documentElement.clientWidth;
            const child = frameElement.contentDocument.querySelector('button').getBoundingClientRect();
            const providerStyle = getComputedStyle(providerElement);
            return {
                gap: cancel.left - provider.right,
                providerBottom: provider.bottom,
                cancelTop: cancel.top,
                sameRow: provider.top < cancel.bottom && provider.bottom > cancel.top,
                centerDelta: Math.abs((provider.top + provider.bottom) / 2 - (cancel.top + cancel.bottom) / 2),
                buttonCancelOverlap: frame.right > cancel.left && frame.left < cancel.right
                    && frame.bottom > cancel.top && frame.top < cancel.bottom,
                withinViewport: frame.left >= 0 && frame.right <= viewportWidth && cancel.left >= 0 && cancel.right <= viewportWidth,
                cardBodyWithinViewport: card.left >= 0 && card.right <= viewportWidth,
                noDocumentOverflow: document.documentElement.scrollWidth <= viewportWidth,
                frameFitsProvider: frame.left >= provider.left && frame.right <= provider.right,
                childFitsFrame: child.left >= 0 && child.right <= frame.width,
                providerOverflow: providerStyle.overflowX,
                requestedWidth: window.__gisRequestedWidth,
                providerWidth: provider.width,
                gisFrameWidth: frame.width,
                cancelWidth: cancel.width,
                actionsWidth: actions.width,
                cardBodyWidth: card.width,
            };
        });
        if (geometry.sameRow) {
            expect(geometry.gap).toBeGreaterThanOrEqual(0);
            expect(geometry.centerDelta).toBeLessThanOrEqual(2);
        } else {
            expect(geometry.providerBottom).toBeLessThanOrEqual(geometry.cancelTop);
        }
        expect(geometry.buttonCancelOverlap).toBeFalsy();
        expect(geometry.withinViewport).toBeTruthy();
        expect(geometry.cardBodyWithinViewport).toBeTruthy();
        expect(geometry.noDocumentOverflow).toBeTruthy();
        expect(geometry.frameFitsProvider).toBeTruthy();
        expect(geometry.childFitsFrame).toBeTruthy();
        expect(geometry.providerOverflow).toBe('visible');
        expect(geometry.requestedWidth).toBe(200);
        expect(geometry.gisFrameWidth).toBe(240);
        expect(geometry.providerWidth).toBeGreaterThanOrEqual(geometry.gisFrameWidth);
        expect(geometry.actionsWidth).toBeGreaterThanOrEqual(geometry.providerWidth);
        if (geometry.sameRow) {
            expect(geometry.actionsWidth).toBeGreaterThanOrEqual(geometry.providerWidth + geometry.cancelWidth);
        }
        expect(geometry.cardBodyWidth).toBeGreaterThanOrEqual(geometry.actionsWidth);
    };
    const resizeAndSettle = async (viewportSize) => {
        await page.setViewportSize(viewportSize);
        await page.waitForFunction(() => {
            const layoutElements = document.querySelectorAll('.lido-header, .lido-main, .google-identity-settings, .google-identity-settings .card-body');
            return [...layoutElements].every(element => element.getAnimations().every(animation => animation.playState !== 'running'));
        });
        await page.evaluate(() => new Promise(resolve => requestAnimationFrame(() => requestAnimationFrame(resolve))));
    };
    await checkProviderCancelGeometry();
    await resizeAndSettle({ width: 1440, height: 900 });
    await checkProviderCancelGeometry();
    await resizeAndSettle({ width: 390, height: 844 });
    await checkProviderCancelGeometry();
    await resizeAndSettle({ width: 320, height: 760 });
    await checkProviderCancelGeometry();
    await page.frameLocator('.google-identity-provider iframe').getByRole('button', { name: 'Synthetic Google' }).click();
    await expect(page.getByRole('status')).toContainText('verified Google email must match');
    expect((await apiCall(page, '/api/auth/google/identity', { context: 'admin', user: admin.id })).body.linked).toBeFalsy();
    await expect(page.getByLabel('Confirm your StoX password')).toHaveCount(0);
    await page.frameLocator('.google-identity-provider iframe').getByRole('button', { name: 'Synthetic Google' }).waitFor();
    await page.evaluate(() => window.__gisCallback({ credential: 'synthetic-google-admin-token-418' }));
    await expect(page.getByText('Google sign-in linked to this account.')).toBeVisible();
    expect((await apiCall(page, '/api/auth/google/identity', { context: 'admin', user: admin.id })).body)
        .toMatchObject({ linked: true, email: 'admin@auth-e2e.example.test' });

    await page.reload();
    await expect(page.getByRole('button', { name: 'Unlink Google' })).toBeDisabled();
    const unlinkGeometry = await page.evaluate(() => {
        const input = document.querySelector('#google-link-password').getBoundingClientRect();
        const button = [...document.querySelectorAll('button')].find(item => item.textContent === 'Unlink Google').getBoundingClientRect();
        return { gap: button.left - input.right, inputTop: input.top, buttonTop: button.top, inputBottom: input.bottom, buttonBottom: button.bottom };
    });
    expect(Math.abs(unlinkGeometry.gap)).toBeLessThanOrEqual(1);
    expect(Math.abs(unlinkGeometry.inputTop - unlinkGeometry.buttonTop)).toBeLessThanOrEqual(1);
    expect(Math.abs(unlinkGeometry.inputBottom - unlinkGeometry.buttonBottom)).toBeLessThanOrEqual(1);

    await page.goto('/profile?auth_context=investor');
    await expect(page).toHaveURL(/\/profile\?auth_context=investor$/);
    await expect(page.getByRole('region', { name: 'Google sign-in settings' })).toBeVisible();
    expect((await apiCall(page, '/api/profile', { context: 'investor', user: investor.id })).status).toBe(200);
    expect((await apiCall(page, '/api/auth/google/config', { context: 'investor', user: investor.id })).body.enabled).toBeTruthy();
    expect((await apiCall(page, '/api/auth/google/identity', { context: 'investor', user: investor.id })).body)
        .toMatchObject({ linked: true, email: 'investor-a@auth-e2e.example.test' });
    expect((await apiCall(page, '/api/portfolios', { context: 'investor', user: investor.id })).status).toBe(200);
    await context.close();
});

test('native UI login survives a stale Google bootstrap in another SPA request', async ({ browser }) => {
    const context = await browser.newContext();
    const page = await context.newPage();
    await context.route('https://accounts.google.com/gsi/client', (route) => route.fulfill({
        status: 200,
        contentType: 'application/javascript',
        body: `window.google={accounts:{id:{initialize(){},renderButton(){}}}};`,
    }));

    let releaseBootstrap;
    let bootstrapStarted;
    const bootstrapGate = new Promise((resolve) => { releaseBootstrap = resolve; });
    const bootstrapSeen = new Promise((resolve) => { bootstrapStarted = resolve; });
    let heldBootstrap = false;
    await context.route('**/api/auth/csrf-token', async (route) => {
        if (!heldBootstrap && route.request().headers()['x-stox-session-mode'] === 'transition') {
            heldBootstrap = true;
            bootstrapStarted();
            await bootstrapGate;
        }
        await route.continue();
    });

    await page.goto('/login');
    await bootstrapSeen;
    await page.getByLabel('Email').fill('investor-a@auth-e2e.example.test');
    await page.getByLabel('Password').fill(password);
    await page.getByRole('button', { name: 'Login' }).click();
    await expect(page).toHaveURL(/\/$/);
    const signedIn = await apiCall(page, '/api/auth/me');
    expect(signedIn.status).toBe(200);
    expect(signedIn.body.user.email).toBe('investor-a@auth-e2e.example.test');

    // The page's older Google bootstrap must be rejected after native login
    // advances the generation; releasing it cannot undo the native identity.
    const staleBootstrapResponse = page.waitForResponse((response) =>
        new URL(response.url()).pathname === '/api/auth/csrf-token'
        && response.request().headers()['x-stox-session-mode'] === 'transition'
    );
    releaseBootstrap();
    expect((await staleBootstrapResponse).status()).toBe(409);
    expect((await apiCall(page, '/api/auth/me')).body.user.email).toBe('investor-a@auth-e2e.example.test');
    await context.close();
});

test('late older Set-Cookie cannot replace the newer session or recaller', async ({ browser }) => {
    const context = await browser.newContext();
    const olderTab = await context.newPage();
    const newerTab = await context.newPage();
    await Promise.all([olderTab.goto('/auth-blank.html'), newerTab.goto('/auth-blank.html')]);

    let responseReady;
    const generated = new Promise((resolve) => { responseReady = resolve; });
    let deliverOlder;
    const deliveryGate = new Promise((resolve) => { deliverOlder = resolve; });
    let held = false;
    await context.route('**/api/auth/login', async (route) => {
        const request = route.request();
        const email = request.postDataJSON()?.email;
        if (email !== 'investor-a@auth-e2e.example.test' || held) return route.continue();

        held = true;
        // Ask the real server to generate the complete successful response,
        // including Set-Cookie, then withhold that response from the browser.
        const response = await route.fetch();
        responseReady({ status: response.status(), headers: response.headers() });
        await deliveryGate;
        await route.fulfill({ response });
    });

    const olderLogin = login(olderTab, 'investor-a@auth-e2e.example.test', 'investor', true);
    const olderResponse = await generated;
    expect(olderResponse.status).toBe(200);
    expect(olderResponse.headers['set-cookie']).toMatch(/stox-auth-e2e-session-v2-[a-f0-9]{20}-g[0-9]+=/);
    expect(olderResponse.headers['set-cookie']).toMatch(/remember_web_[a-f0-9]{40}_v2_[a-f0-9]{20}_g[0-9]+=/);

    const newerUser = await login(newerTab, 'investor-b@auth-e2e.example.test', 'investor', true);
    expect((await apiCall(newerTab, '/api/auth/me')).body.user.id).toBe(newerUser.id);
    deliverOlder();
    await olderLogin;

    const lateSession = await apiCall(newerTab, '/api/auth/me');
    expect(lateSession.status).toBe(200);
    expect(lateSession.body.user.id).toBe(newerUser.id);
    const rememberCookies = await context.cookies();
    const activeGeneration = await newerTab.evaluate(() => localStorage.getItem('stox_auth_transition_generation_investor'));
    expect(rememberCookies.some((cookie) => cookie.name.startsWith('remember_web_') && cookie.name.includes('_v2_') && cookie.name.endsWith(`_g${activeGeneration}`))).toBeTruthy();

    // Logout is also a response that can arrive after a later login. Its
    // generation-specific session and recaller cookies must not affect the
    // newer selected aliases.
    let logoutReady;
    const logoutGenerated = new Promise((resolve) => { logoutReady = resolve; });
    let releaseLogout;
    const logoutGate = new Promise((resolve) => { releaseLogout = resolve; });
    await context.route('**/api/auth/logout', async (route) => {
        const response = await route.fetch();
        logoutReady({ status: response.status(), headers: response.headers() });
        await logoutGate;
        await route.fulfill({ response });
    });
    const staleLogout = apiCall(newerTab, '/api/auth/transition', {
        method: 'POST', body: { transition_id: await newerTab.evaluate(() => localStorage.getItem('stox_auth_transition_id')) },
        token: await csrf(newerTab, 'investor'),
    }).then(async (transition) => {
        expect(transition.status).toBe(200);
        await newerTab.evaluate((value) => { localStorage.setItem('stox_auth_transition_generation_investor', String(value.transition_generation)); localStorage.setItem('stox_auth_transition_lease_investor', JSON.stringify({ expires: value.transition_lease_expires, signature: value.transition_lease_signature })); }, transition.body);
        const logoutToken = await csrf(newerTab, 'investor');
        return apiCall(newerTab, '/api/auth/logout', {
            method: 'POST', body: {
                ...transition.body,
            }, token: logoutToken,
        });
    });
    const olderLogoutResponse = await logoutGenerated;
    expect(olderLogoutResponse.status).toBe(200);
    expect(olderLogoutResponse.headers['set-cookie']).toMatch(/stox-auth-e2e-session-v2-[a-f0-9]{20}-g[0-9]+/);
    const newestUser = await login(newerTab, 'investor-a@auth-e2e.example.test', 'investor', true);
    releaseLogout();
    await staleLogout;
    const afterLogout = await apiCall(newerTab, '/api/auth/me');
    expect(afterLogout.status).toBe(200);
    expect(afterLogout.body.user.id).toBe(newestUser.id);
    const afterStaleLogoutCookies = await context.cookies();
    const finalGeneration = await newerTab.evaluate(() => localStorage.getItem('stox_auth_transition_generation_investor'));
    expect(afterStaleLogoutCookies.some((cookie) => cookie.name.startsWith('remember_web_') && cookie.name.endsWith(`_g${finalGeneration}`))).toBeTruthy();
    await context.close();
});
