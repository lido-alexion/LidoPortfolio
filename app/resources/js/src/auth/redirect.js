const REDIRECT_KEY = 'portfolio_auth_redirect';

function withoutAuthContext(path) {
    if (typeof path !== 'string' || !path.startsWith('/') || path.startsWith('//') || path.includes('\\')) {
        return null;
    }

    try {
        const origin = globalThis.window?.location?.origin || 'http://localhost';
        const url = new URL(path, origin);
        if (url.origin !== origin || url.pathname.startsWith('//')) return null;
        url.searchParams.delete('auth_context');
        return `${url.pathname}${url.search}${url.hash}`;
    } catch {
        return null;
    }
}

export function saveRedirectPath(pathname) {
    if (!pathname || pathname.startsWith('/login')) {
        return;
    }
    const target = withoutAuthContext(pathname);
    if (!target || target === '/') {
        sessionStorage.removeItem(REDIRECT_KEY);
        return;
    }
    sessionStorage.setItem(REDIRECT_KEY, target);
}

export function consumeRedirectPath() {
    const path = sessionStorage.getItem(REDIRECT_KEY);
    sessionStorage.removeItem(REDIRECT_KEY);
    return (path && withoutAuthContext(path)) || '/';
}
