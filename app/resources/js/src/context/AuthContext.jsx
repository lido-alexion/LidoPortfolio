import React, {
    createContext,
    useCallback,
    useContext,
    useEffect,
    useMemo,
    useRef,
    useState,
} from 'react';
import api from '../api';
import { isLocalSellOpen, requireLocalSellRecovery } from '../utils/localSellActivity';
import { ensureCsrfCookie, resetCsrfCookie } from '../auth/csrf';
import { consumeRedirectPath, saveRedirectPath } from '../auth/redirect';
import { clearDashboardCachesForUser } from '../utils/dashboardCache';
import { getAuthSessionContext, setAuthSessionUserId } from '../auth/sessionContext';
import { beginAuthTransition, isAuthTransitionLeaseExpired, isCurrentAuthTransition, publishAuthTransitionCommitted } from '../auth/transition';

const AuthContext = createContext(null);

export function AuthProvider({ children, initialBootstrap = null }) {
    const [user, setUser] = useState(initialBootstrap?.user || null);
    const [loading, setLoading] = useState(!initialBootstrap);
    const [sessionExpired, setSessionExpired] = useState(false);
    const userRef = useRef(null);
    const identityGeneration = useRef(0);
    userRef.current = user;

    const refreshUser = useCallback(async () => {
        const generation = identityGeneration.current;
        try {
            const res = await api.get('/auth/me');
            if (generation !== identityGeneration.current) return null;
            const observedUser = res.data.user || null;
            const previousUserId = userRef.current?.id;
            if (previousUserId != null && String(observedUser?.id ?? '') !== String(previousUserId)) {
                // The shared role cookie was replaced in another tab. Do not
                // adopt that principal into this tab's existing page state.
                identityGeneration.current += 1;
                setUser(null);
                setAuthSessionUserId(null);
                setSessionExpired(true);
                return null;
            }
            setUser(observedUser);
            setAuthSessionUserId(observedUser?.id);
            setSessionExpired(false);
            return observedUser;
        } catch (error) {
            if (generation !== identityGeneration.current) return null;
            if (error?.response?.status === 401) {
                setUser(null);
                setAuthSessionUserId(null);
            }
            return null;
        }
    }, []);

    useEffect(() => {
        localStorage.removeItem('portfolio_token');

        let cancelled = false;

        (async () => {
            if (initialBootstrap) {
                setAuthSessionUserId(initialBootstrap.user.id);
                return;
            }
            try {
                await ensureCsrfCookie();
            } catch {
                // Login will retry with force=true
            }
            await refreshUser();
            if (!cancelled) {
                setLoading(false);
            }
        })();

        const onUnauthorized = () => {
            if (isLocalSellOpen()) requireLocalSellRecovery('authentication');
            identityGeneration.current += 1;
            setAuthSessionUserId(null);
            const wasLoggedIn = Boolean(userRef.current);
            setUser(null);
            if (wasLoggedIn) {
                setSessionExpired(true);
                saveRedirectPath(window.location.pathname);
            }
        };

        window.addEventListener('portfolio-unauthorized', onUnauthorized);

        const onAuthTransitionCommitted = (event) => {
            if (event.key !== `stox_auth_transition_commit_${getAuthSessionContext()}`) return;
            identityGeneration.current += 1;
            resetCsrfCookie();
            if (userRef.current) {
                setSessionExpired(true);
                saveRedirectPath(window.location.pathname);
            }
            if (isLocalSellOpen()) {
                requireLocalSellRecovery('authentication');
                setUser(null);
                setAuthSessionUserId(null);
                return;
            }
            void refreshUser();
        };
        window.addEventListener('storage', onAuthTransitionCommitted);

        return () => {
            cancelled = true;
            window.removeEventListener('portfolio-unauthorized', onUnauthorized);
            window.removeEventListener('storage', onAuthTransitionCommitted);
        };
    }, [refreshUser]);

    const login = useCallback(async ({ email, password, remember = false }) => {
        const generation = ++identityGeneration.current;
        if (isAuthTransitionLeaseExpired()) await ensureCsrfCookie({ force: true, transition: true });
        const transition = await beginAuthTransition();
        setSessionExpired(false);

        const attempt = async () => {
            await ensureCsrfCookie({ force: true, transition: true });
            return api.post('/auth/login', { email, password, remember, ...transition });
        };

        try {
            const res = await attempt();
            if (generation !== identityGeneration.current || !isCurrentAuthTransition(transition)) return null;
            identityGeneration.current += 1;
            setUser(res.data.user);
            setAuthSessionUserId(res.data.user?.id);
            publishAuthTransitionCommitted();
            return res.data.user;
        } catch (error) {
            if (error?.response?.status === 419) {
                resetCsrfCookie();
                const res = await attempt();
                if (generation !== identityGeneration.current || !isCurrentAuthTransition(transition)) return null;
                identityGeneration.current += 1;
                setUser(res.data.user);
                setAuthSessionUserId(res.data.user?.id);
                publishAuthTransitionCommitted();
                return res.data.user;
            }
            throw error;
        }
    }, []);

    const register = useCallback(async () => {
        throw new Error('Registration is invite-only. Use the link from your administrator.');
    }, []);

    const acceptGoogleLogin = useCallback((nextUser) => {
        identityGeneration.current += 1;
        setUser(nextUser);
        setAuthSessionUserId(nextUser?.id);
        setSessionExpired(false);
        publishAuthTransitionCommitted();
        return nextUser;
    }, []);

    const logout = useCallback(async () => {
        const generation = ++identityGeneration.current;
        if (isAuthTransitionLeaseExpired()) await ensureCsrfCookie({ force: true, transition: true });
        const transition = await beginAuthTransition({ authenticated: true });
        const previousUserId = userRef.current?.id;
        try {
            await api.post('/auth/logout', transition, { skipErrorToast: true });
        } catch (error) {
            if (generation !== identityGeneration.current) return false;
            // A 401 means there is no authenticated session left to end.
            if (error?.response?.status !== 401) {
                throw error;
            }
        }
        if (generation !== identityGeneration.current || !isCurrentAuthTransition(transition)) return false;
        resetCsrfCookie();
        clearDashboardCachesForUser(previousUserId);
        setAuthSessionUserId(null);
        setUser(null);
        setSessionExpired(false);
        publishAuthTransitionCommitted();
        return true;
    }, []);

    const value = useMemo(() => ({
        user,
        loading,
        isAuthenticated: Boolean(user),
        sessionExpired,
        login,
        acceptGoogleLogin,
        register,
        logout,
        refreshUser,
        consumeRedirectPath,
    }), [user, loading, sessionExpired, login, acceptGoogleLogin, register, logout, refreshUser]);

    return (
        <AuthContext.Provider value={value}>
            {children}
        </AuthContext.Provider>
    );
}

export function useAuth() {
    const ctx = useContext(AuthContext);
    if (!ctx) {
        throw new Error('useAuth must be used within AuthProvider');
    }
    return ctx;
}

export default AuthContext;
