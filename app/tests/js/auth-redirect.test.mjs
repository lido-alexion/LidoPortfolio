import test from 'node:test';
import assert from 'node:assert/strict';
import { consumeRedirectPath, saveRedirectPath } from '../../resources/js/src/auth/redirect.js';

test('saveRedirectPath stores path in sessionStorage', () => {
    global.sessionStorage = {
        store: {},
        setItem(k, v) { this.store[k] = v; },
        getItem(k) { return this.store[k] ?? null; },
        removeItem(k) { delete this.store[k]; },
    };

    saveRedirectPath('/holdings');
    assert.equal(sessionStorage.getItem('portfolio_auth_redirect'), '/holdings');
});

test('consumeRedirectPath returns and clears stored path', () => {
    global.sessionStorage = {
        store: { portfolio_auth_redirect: '/explorer' },
        setItem(k, v) { this.store[k] = v; },
        getItem(k) { return this.store[k] ?? null; },
        removeItem(k) { delete this.store[k]; },
    };

    assert.equal(consumeRedirectPath(), '/explorer');
    assert.equal(sessionStorage.getItem('portfolio_auth_redirect'), null);
});

test('consumeRedirectPath defaults to home', () => {
    global.sessionStorage = {
        store: {},
        setItem(k, v) { this.store[k] = v; },
        getItem(k) { return this.store[k] ?? null; },
        removeItem(k) { delete this.store[k]; },
    };

    assert.equal(consumeRedirectPath(), '/');
});

test('auth context selector is never replayed as an authenticated redirect', () => {
    global.window = { location: { origin: 'https://stox.example.test' } };
    global.sessionStorage = {
        store: {},
        setItem(k, v) { this.store[k] = v; },
        getItem(k) { return this.store[k] ?? null; },
        removeItem(k) { delete this.store[k]; },
    };

    saveRedirectPath('/?auth_context=investor');
    assert.equal(sessionStorage.getItem('portfolio_auth_redirect'), null);
    sessionStorage.setItem('portfolio_auth_redirect', '/holdings?auth_context=admin&view=all#positions');
    assert.equal(consumeRedirectPath(), '/holdings?view=all#positions');
    assert.equal(sessionStorage.getItem('portfolio_auth_redirect'), null);
    delete global.window;
});

test('redirect destinations stay local and preserve query and hash', () => {
    global.window = { location: { origin: 'https://stox.example.test' } };
    global.sessionStorage = {
        store: {},
        setItem(k, v) { this.store[k] = v; },
        getItem(k) { return this.store[k] ?? null; },
        removeItem(k) { delete this.store[k]; },
    };

    saveRedirectPath('/holdings?view=all#positions');
    assert.equal(consumeRedirectPath(), '/holdings?view=all#positions');

    saveRedirectPath('/safe/..//attacker.example/path');
    assert.equal(sessionStorage.getItem('portfolio_auth_redirect'), null);
    sessionStorage.setItem('portfolio_auth_redirect', '/safe/..//attacker.example/path');
    assert.equal(consumeRedirectPath(), '/');
    sessionStorage.setItem('portfolio_auth_redirect', '//attacker.example/path');
    assert.equal(consumeRedirectPath(), '/');
    sessionStorage.setItem('portfolio_auth_redirect', '/\\\\attacker.example/path');
    assert.equal(consumeRedirectPath(), '/');
    delete global.window;
});
