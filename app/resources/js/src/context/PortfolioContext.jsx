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
import { isLocalSellOpen } from '../utils/localSellActivity';
import { useAuth } from './AuthContext';
import {
    clearActivePortfolioId,
    getActivePortfolioId,
    setActivePortfolioId,
} from '../portfolio/activePortfolioStorage';
import {
    notifyPortfolioChanged,
    subscribePortfolioCrossTab,
} from '../utils/portfolioEvents';
import { registerPortfolioRecovery } from '../portfolio/portfolioRecovery';

const PortfolioContext = createContext(null);

export function PortfolioProvider({ children, initialBootstrap = null }) {
    const { isAuthenticated, user, loading: authLoading } = useAuth();
    const [portfolios, setPortfolios] = useState(initialBootstrap?.portfolios || []);
    const initialList = useRef(initialBootstrap?.portfolios || null);
    const [activePortfolioId, setActivePortfolioIdState] = useState(() => getActivePortfolioId());
    const [loading, setLoading] = useState(false);
    const ownerIdRef = useRef(user?.id ?? null);

    useEffect(() => {
        ownerIdRef.current = user?.id ?? null;
    }, [user?.id]);

    const resolveActiveId = useCallback((list, preferredId) => {
        if (!list.length) {
            return null;
        }
        const preferred = preferredId != null ? String(preferredId) : null;
        if (preferred && list.some((p) => String(p.id) === preferred)) {
            return preferred;
        }
        const defaultPortfolio = list.find((p) => p.is_default) ?? list[0];
        return defaultPortfolio ? String(defaultPortfolio.id) : null;
    }, []);

    const refreshPortfolios = useCallback(async () => {
        const ownerId = user?.id ?? null;
        if (initialList.current && (!isLocalSellOpen() || String(ownerId) !== String(initialBootstrap?.user?.id))) initialList.current = null;
        if (initialList.current) {
            const list = initialList.current;
            if (ownerIdRef.current === ownerId) setPortfolios(list);
            return list;
        }
        const res = await api.get('/portfolios', { skipErrorToast: true });
        const list = res.data?.data ?? [];
        if (ownerIdRef.current === ownerId) setPortfolios(list);
        return list;
    }, [user?.id]);

    const bootstrap = useCallback(async () => {
        setLoading(true);
        try {
            const list = await refreshPortfolios();
            if (ownerIdRef.current !== (user?.id ?? null)) return null;
            const stored = getActivePortfolioId();
            const fallback = user?.default_portfolio_id ?? null;
            const nextId = resolveActiveId(list, stored ?? fallback);
            const storedWasStale = stored != null && stored !== '' && stored !== nextId;
            if (nextId) {
                setActivePortfolioId(nextId);
                setActivePortfolioIdState(nextId);
                if (storedWasStale) {
                    notifyPortfolioChanged(nextId, user?.id);
                }
            } else {
                clearActivePortfolioId();
                setActivePortfolioIdState(null);
            }
            return nextId;
        } catch {
            if (ownerIdRef.current === (user?.id ?? null)) setPortfolios([]);
            return null;
        } finally {
            if (ownerIdRef.current === (user?.id ?? null)) setLoading(false);
        }
    }, [refreshPortfolios, resolveActiveId, user?.default_portfolio_id]);

    useEffect(() => {
        // A refresh begins with an unresolved session, not a confirmed logout.
        // Preserve this tab's selection until authentication has finished.
        if (authLoading) {
            return;
        }
        if (!isAuthenticated) {
            setPortfolios([]);
            setLoading(false);
            clearActivePortfolioId();
            setActivePortfolioIdState(null);
            return;
        }
        bootstrap();
    }, [authLoading, isAuthenticated, user?.id, bootstrap]);

    useEffect(() => {
        registerPortfolioRecovery(bootstrap);
        return () => registerPortfolioRecovery(null);
    }, [bootstrap]);

    useEffect(() => {
        if (!isAuthenticated) {
            return undefined;
        }
        return subscribePortfolioCrossTab(user?.id, (message) => {
            if (message?.type === 'deleted') {
                if (isLocalSellOpen()) {
                    const deleted = String(message.portfolioId);
                    if (initialList.current) initialList.current = initialList.current.filter(p => String(p.id) !== deleted);
                    setPortfolios(list => list.filter(p => String(p.id) !== deleted));
                    if (String(getActivePortfolioId()) === deleted) {
                        clearActivePortfolioId();
                        setActivePortfolioIdState(null);
                        notifyPortfolioChanged(null, user?.id);
                    }
                    return;
                }
                bootstrap();
            }
        });
    }, [isAuthenticated, user?.id, bootstrap]);

    useEffect(() => {
        if (!isAuthenticated) {
            return undefined;
        }
        const onVisible = () => {
            if (document.visibilityState === 'visible' && !isLocalSellOpen()) {
                bootstrap();
            }
        };
        document.addEventListener('visibilitychange', onVisible);
        return () => document.removeEventListener('visibilitychange', onVisible);
    }, [isAuthenticated, bootstrap]);

    const setActivePortfolio = useCallback((portfolioId) => {
        const id = portfolioId == null ? null : String(portfolioId);
        if (!id) {
            clearActivePortfolioId();
            setActivePortfolioIdState(null);
            return;
        }
        setActivePortfolioId(id);
        setActivePortfolioIdState(id);
        notifyPortfolioChanged(id, user?.id);
    }, [user?.id]);

    const activePortfolio = useMemo(
        () => portfolios.find((p) => String(p.id) === String(activePortfolioId)) ?? null,
        [portfolios, activePortfolioId],
    );

    const value = useMemo(() => ({
        portfolios,
        activePortfolio,
        activePortfolioId: activePortfolioId ? Number(activePortfolioId) : null,
        loading,
        refreshPortfolios,
        setActivePortfolio,
        bootstrap,
    }), [
        portfolios,
        activePortfolio,
        activePortfolioId,
        loading,
        refreshPortfolios,
        setActivePortfolio,
        bootstrap,
    ]);

    return (
        <PortfolioContext.Provider value={value}>
            {children}
        </PortfolioContext.Provider>
    );
}

export function usePortfolio() {
    const ctx = useContext(PortfolioContext);
    if (!ctx) {
        throw new Error('usePortfolio must be used within PortfolioProvider');
    }
    return ctx;
}

export default PortfolioContext;
