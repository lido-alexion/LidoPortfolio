import React, { useCallback, useEffect, useRef, useState } from 'react';
import { getToastAutoDismissMs } from './toast';
import { Navigate, Route, Routes, useLocation } from 'react-router-dom';
import { isLocalSellLocation } from './utils/localSellActivity';
import { recordRouteView } from './telemetry/lidoTelemetry';
import AppHeader from './components/AppHeader';
import PageChrome from './components/navigation/PageChrome';
import Sidebar from './components/sidebar/Sidebar';
import ErrorBoundary from './components/ErrorBoundary';
import BootErrorBanner, { clearBootError } from './components/BootErrorBanner';
import { hideBootPanel } from './utils/bootPanel';
import { useAuth } from './context/AuthContext';
import { SidebarProvider } from './context/SidebarContext';
import { NotificationProvider } from './context/NotificationContext';
import CriticalNotificationBanner from './components/CriticalNotificationBanner';
import RightUtilityRail from './components/navigation/RightUtilityRail';
import DashboardPage from './pages/DashboardPage';
import HoldingsPage from './pages/HoldingsPage';
import StockPricesPage from './pages/StockPricesPage';
import TransactionsPage from './pages/TransactionsPage';
import CorporateActionPage from './pages/CorporateActionPage';
import ClosedTransactionsPage from './pages/ClosedTransactionsPage';
import SettingsPage from './pages/SettingsPage';
import ProfilePage from './pages/ProfilePage';
import SyncLogsPage from './pages/SyncLogsPage';
import UniversePriceSyncPage from './pages/UniversePriceSyncPage';
import DataQualityCenterPage from './pages/DataQualityCenterPage';
import IndicatorRegistryPage from './pages/IndicatorRegistryPage';
import IndicatorRegistryDetailPage from './pages/IndicatorRegistryDetailPage';
import ScreenerRegistryPage from './pages/ScreenerRegistryPage';
import ScreenerRegistryDetailPage from './pages/ScreenerRegistryDetailPage';
import StrategyRegistryPage from './pages/StrategyRegistryPage';
import StrategyRegistryDetailPage from './pages/StrategyRegistryDetailPage';
import GapFillFailuresPage from './pages/GapFillFailuresPage';
import IgnoredPriceGapsPage from './pages/IgnoredPriceGapsPage';
import CorporateActionHistoryPage from './pages/CorporateActionHistoryPage';
import UserManagementPage from './pages/UserManagementPage';
import StocksAdminPage from './pages/StocksAdminPage';
import StockClassificationAdminPage from './pages/StockClassificationAdminPage';
import AdminAlertsPage from './pages/AdminAlertsPage';
import AdminAuditExplorerPage from './pages/AdminAuditExplorerPage';
import FundamentalDataAdminPage from './pages/FundamentalDataAdminPage';
import MlScoringAdminPage from './pages/MlScoringAdminPage';
import ForwardDataAdminPage from './pages/ForwardDataAdminPage';
import VpsHealthAdminPage from './pages/VpsHealthAdminPage';
import AdminRoute from './components/AdminRoute';
import StockExplorerPage from './pages/StockExplorerPage';
import IndicesPage from './pages/IndicesPage';
import MarketDepthPage from './pages/MarketDepthPage';
import WatchlistPage from './pages/WatchlistPage';
import FundamentalInsightsPage from './pages/FundamentalInsightsPage';
import PatternGuidePage from './pages/PatternGuidePage';
import KnowledgeBoardPage from './pages/KnowledgeBoardPage';
import KnowledgeBoardTagsPage from './pages/KnowledgeBoardTagsPage';
import WikiPage from './pages/WikiPage';
import PublicWikiPage from './pages/PublicWikiPage';
import CalendarPage from './pages/CalendarPage';
import LoginPage from './pages/LoginPage';
import AcceptInvitePage from './pages/AcceptInvitePage';
import RequestAccountPage from './pages/RequestAccountPage';
import VerifyAccessRequestPage from './pages/VerifyAccessRequestPage';
import ResetPasswordPage from './pages/ResetPasswordPage';
import PortfoliosPage from './pages/PortfoliosPage';
import AlertPoliciesPage from './pages/AlertPoliciesPage';
import ScreenersPage from './pages/ScreenersPage';
import ScreenerEditorPage from './pages/ScreenerEditorPage';
import RecommendationsPage from './pages/RecommendationsPage';
import CandidatesPage from './pages/CandidatesPage';
import PortfolioSnapshotsPage from './pages/PortfolioSnapshotsPage';
import HistoricalHoldingsPage from './pages/HistoricalHoldingsPage';
import KiteHoldingsOnboardingPage from './pages/KiteHoldingsOnboardingPage';
import PortfolioComparePage from './pages/PortfolioComparePage';
import PerformanceTaxPage from './pages/PerformanceTaxPage';
import ReviewDashboardPage from './pages/ReviewDashboardPage';
import ReviewReportsListPage from './pages/ReviewReportsListPage';
import ReviewReportDetailPage from './pages/ReviewReportDetailPage';
import NotificationHistoryPage from './pages/NotificationHistoryPage';
import NotificationSettingsPage from './pages/NotificationSettingsPage';
import CashManagementPage from './pages/CashManagementPage';
import StrategyPage from './pages/StrategyPage';
import BacktestHistoryPage from './pages/BacktestHistoryPage';
import BacktestDetailPage from './pages/BacktestDetailPage';
import DocumentationPage from './pages/DocumentationPage';
import ArtifactLibraryPage from './pages/ArtifactLibraryPage';
import ArtifactLibraryDetailPage from './pages/ArtifactLibraryDetailPage';
import DeveloperOptions from './components/DeveloperOptions';
import { GuidedTourProvider } from './guidedTour/GuidedTourProvider';
import { KiteConnectionProvider } from './context/KiteConnectionContext';

function AppRoutes() {
    return (
        <Routes>
            <Route path="/" element={<DashboardPage />} />
            <Route path="/transactions" element={<TransactionsPage />} />
            <Route path="/transactions/pending" element={<TransactionsPage />} />
            <Route path="/cash" element={<CashManagementPage />} />
            <Route path="/corporate-action" element={<CorporateActionPage />} />
            <Route path="/transactions/closed" element={<ClosedTransactionsPage />} />
            <Route path="/holdings" element={<HoldingsPage />} />
            <Route path="/holdings/:stockId/prices" element={<StockPricesPage />} />
            <Route path="/watchlist/:symbol?" element={<WatchlistPage />} />
            <Route path="/fundamentals/insights/:symbol?" element={<FundamentalInsightsPage />} />
            <Route path="/explorer" element={<StockExplorerPage />} />
            <Route path="/indices" element={<IndicesPage />} />
            <Route path="/market-depth" element={<MarketDepthPage />} />
            <Route path="/screeners" element={<ScreenersPage />} />
            <Route path="/screeners/registry" element={<ScreenerRegistryPage />} />
            <Route path="/screeners/registry/:id" element={<ScreenerRegistryDetailPage />} />
            <Route path="/screeners/:id" element={<ScreenerEditorPage />} />
            <Route path="/candidates" element={<CandidatesPage />} />
            <Route path="/evaluations" element={<Navigate to="/candidates" replace />} />
            <Route path="/recommendations" element={<RecommendationsPage />} />
            <Route path="/strategy/registry" element={<StrategyRegistryPage />} />
            <Route path="/strategy/registry/:id" element={<StrategyRegistryDetailPage />} />
            <Route path="/strategy" element={<StrategyPage />} />
            <Route path="/artifact-library" element={<ArtifactLibraryPage />} />
            <Route path="/artifact-library/:uuid" element={<ArtifactLibraryDetailPage />} />
            <Route path="/backtests" element={<BacktestHistoryPage />} />
            <Route path="/backtests/:id" element={<BacktestDetailPage />} />
            <Route path="/portfolio/historical-holdings" element={<HistoricalHoldingsPage />} />
            <Route path="/portfolio/kite-onboarding" element={<KiteHoldingsOnboardingPage />} />
            <Route path="/portfolio/compare" element={<PortfolioComparePage />} />
            <Route path="/portfolio/performance-tax" element={<PerformanceTaxPage />} />
            <Route path="/portfolio/snapshots" element={<PortfolioSnapshotsPage />} />
            <Route path="/review/reports/:id" element={<ReviewReportDetailPage />} />
            <Route path="/review/reports" element={<ReviewReportsListPage />} />
            <Route path="/review" element={<ReviewDashboardPage />} />
            <Route path="/notification-history" element={<NotificationHistoryPage />} />
            <Route path="/settings/notifications" element={<NotificationSettingsPage />} />
            <Route path="/patterns" element={<PatternGuidePage />} />
            <Route path="/knowledge-board" element={<KnowledgeBoardPage />} />
            <Route path="/knowledge-board/tags" element={<KnowledgeBoardTagsPage />} />
            <Route path="/knowledge-board/wiki/:pageId?" element={<WikiPage />} />
            <Route path="/calendar" element={<CalendarPage />} />
            <Route path="/profile" element={<ProfilePage />} />
            <Route path="/documentation" element={<DocumentationPage />} />
            <Route path="/portfolios" element={<PortfoliosPage />} />
            <Route path="/settings" element={<Navigate to="/settings/portfolio" replace />} />
            <Route path="/settings/global" element={<SettingsPage />} />
            <Route path="/settings/portfolio" element={<SettingsPage />} />
            <Route path="/settings/account" element={<SettingsPage />} />
            <Route path="/settings/alert-policies" element={<AlertPoliciesPage />} />
            <Route path="/settings/sync-logs" element={(
                <AdminRoute>
                    <SyncLogsPage />
                </AdminRoute>
            )} />
            <Route path="/settings/admin-alerts" element={(
                <AdminRoute>
                    <AdminAlertsPage />
                </AdminRoute>
            )} />
            <Route path="/settings/audit" element={(
                <AdminRoute>
                    <AdminAuditExplorerPage />
                </AdminRoute>
            )} />
            <Route path="/settings/universe-price-sync" element={(
                <AdminRoute>
                    <UniversePriceSyncPage />
                </AdminRoute>
            )} />
            <Route path="/settings/data-quality" element={(
                <AdminRoute>
                    <DataQualityCenterPage />
                </AdminRoute>
            )} />
            <Route path="/settings/data-quality/history" element={(
                <AdminRoute>
                    <CorporateActionHistoryPage />
                </AdminRoute>
            )} />
            <Route path="/settings/indicators" element={(
                <AdminRoute>
                    <IndicatorRegistryPage />
                </AdminRoute>
            )} />
            <Route path="/settings/indicators/:id" element={(
                <AdminRoute>
                    <IndicatorRegistryDetailPage />
                </AdminRoute>
            )} />
            <Route path="/settings/screener-registry" element={(
                <AdminRoute>
                    <ScreenerRegistryPage adminMode />
                </AdminRoute>
            )} />
            <Route path="/settings/screener-registry/:id" element={(
                <AdminRoute>
                    <ScreenerRegistryDetailPage adminMode />
                </AdminRoute>
            )} />
            <Route path="/settings/strategy-registry" element={(
                <AdminRoute>
                    <StrategyRegistryPage adminMode />
                </AdminRoute>
            )} />
            <Route path="/settings/strategy-registry/:id" element={(
                <AdminRoute>
                    <StrategyRegistryDetailPage adminMode />
                </AdminRoute>
            )} />
            <Route path="/settings/fundamentals" element={(
                <AdminRoute>
                    <FundamentalDataAdminPage />
                </AdminRoute>
            )} />
            <Route path="/settings/ml-scoring" element={(
                <AdminRoute>
                    <MlScoringAdminPage />
                </AdminRoute>
            )} />
            <Route path="/settings/forward-data" element={(
                <AdminRoute>
                    <ForwardDataAdminPage />
                </AdminRoute>
            )} />
            <Route path="/settings/vps-health" element={(
                <AdminRoute>
                    <VpsHealthAdminPage />
                </AdminRoute>
            )} />
            <Route path="/settings/universe-price-sync/gap-failures" element={(
                <AdminRoute>
                    <GapFillFailuresPage />
                </AdminRoute>
            )} />
            <Route path="/settings/universe-price-sync/ignored-gaps" element={(
                <AdminRoute>
                    <IgnoredPriceGapsPage />
                </AdminRoute>
            )} />
            <Route path="/settings/stocks" element={(
                <AdminRoute>
                    <StocksAdminPage />
                </AdminRoute>
            )} />
            <Route path="/settings/stock-classifications" element={(
                <AdminRoute>
                    <StockClassificationAdminPage />
                </AdminRoute>
            )} />
            <Route
                path="/settings/users"
                element={(
                    <AdminRoute>
                        <UserManagementPage />
                    </AdminRoute>
                )}
            />
        </Routes>
    );
}

function AdminAppRoutes() {
    return (
        <Routes>
            <Route path="/" element={<Navigate to="/settings/users" replace />} />
            <Route path="/profile" element={<ProfilePage />} />
            <Route path="/documentation" element={<DocumentationPage />} />
            <Route path="/notification-history" element={<NotificationHistoryPage />} />
            <Route path="/settings/notifications" element={<NotificationSettingsPage />} />
            <Route path="/settings/users" element={<UserManagementPage />} />
            <Route path="/settings/stocks" element={<StocksAdminPage />} />
            <Route path="/settings/stock-classifications" element={<StockClassificationAdminPage />} />
            <Route path="/settings/sync-logs" element={<SyncLogsPage />} />
            <Route path="/settings/admin-alerts" element={<AdminAlertsPage />} />
            <Route path="/settings/audit" element={<AdminAuditExplorerPage />} />
            <Route path="/settings/universe-price-sync" element={<UniversePriceSyncPage />} />
            <Route path="/settings/universe-price-sync/gap-failures" element={<GapFillFailuresPage />} />
            <Route path="/settings/universe-price-sync/ignored-gaps" element={<IgnoredPriceGapsPage />} />
            <Route path="/settings/data-quality" element={<DataQualityCenterPage />} />
            <Route path="/settings/data-quality/history" element={<CorporateActionHistoryPage />} />
            <Route path="/settings/indicators" element={<IndicatorRegistryPage />} />
            <Route path="/settings/indicators/:id" element={<IndicatorRegistryDetailPage />} />
            <Route path="/settings/fundamentals" element={<FundamentalDataAdminPage />} />
            <Route path="/settings/ml-scoring" element={<MlScoringAdminPage />} />
            <Route path="/settings/vps-health" element={<VpsHealthAdminPage />} />
            <Route path="*" element={<Navigate to="/settings/users" replace />} />
        </Routes>
    );
}

function AuthenticatedShell({ user, isDocumentationRoute }) {
    return (
        <KiteConnectionProvider user={user}>
        <NotificationProvider>
            <SidebarProvider>
                <GuidedTourProvider user={user}>
                <DeveloperOptions key={user.id} />
                <div className={`lido-app-frame${isDocumentationRoute ? ' lido-app-frame--docs' : ''}`}>
                    <AppHeader user={user} showSidebarToggle={!isDocumentationRoute} />
                    <CriticalNotificationBanner />
                    <div className={`lido-shell${isDocumentationRoute ? ' lido-shell--docs' : ''}`}>
                        {!isDocumentationRoute && <Sidebar />}
                        <div className="lido-main">
                            {!isDocumentationRoute && <PageChrome />}
                            {user.is_admin ? <AdminAppRoutes /> : <AppRoutes />}
                        </div>
                        {!isDocumentationRoute && !user.is_admin && <RightUtilityRail user={user} />}
                    </div>
                </div>
                </GuidedTourProvider>
            </SidebarProvider>
        </NotificationProvider>
        </KiteConnectionProvider>
    );
}

function App() {
    const { user, isAuthenticated, loading } = useAuth();
    const location = useLocation();
    const { pathname } = location;
    const localSellRoute = isLocalSellLocation(location);
    const [toast, setToast] = useState(null);
    const dismissTimerRef = useRef(null);
    const isDocumentationRoute = pathname === '/documentation' || pathname.startsWith('/documentation/');
    const isPublicWikiRoute = pathname.startsWith('/wiki/shared/');

    useEffect(() => {
        if (!localSellRoute) recordRouteView(pathname);
    }, [pathname, localSellRoute]);

    const dismissToast = useCallback(() => {
        if (dismissTimerRef.current) {
            clearTimeout(dismissTimerRef.current);
            dismissTimerRef.current = null;
        }
        setToast(null);
    }, []);

    useEffect(() => {
        if (!loading) {
            clearBootError();
            hideBootPanel();
            window.dispatchEvent(new CustomEvent('lido-boot-cleared'));
            if (typeof window.__lidoBootSuccess === 'function') {
                window.__LIDO_APP_BOOTED = true;
                window.__lidoBootSuccess();
            }
        }
    }, [loading]);

    useEffect(() => {
        const handler = (event) => {
            if (dismissTimerRef.current) {
                clearTimeout(dismissTimerRef.current);
            }
            const detail = event.detail;
            setToast(detail);
            const duration = getToastAutoDismissMs(detail?.variant);
            dismissTimerRef.current = setTimeout(() => {
                setToast(null);
                dismissTimerRef.current = null;
            }, duration);
        };
        window.addEventListener('portfolio-toast', handler);
        return () => {
            window.removeEventListener('portfolio-toast', handler);
            if (dismissTimerRef.current) {
                clearTimeout(dismissTimerRef.current);
            }
        };
    }, []);

    if (loading) {
        return (
            <div className="contentPane">
                <BootErrorBanner />
                <AppHeader user={null} />
                <div className="container py-5 text-center">
                    <div className="spinner-border text-info" role="status" />
                    <p className="text-muted mt-3 mb-0">Restoring your session…</p>
                </div>
            </div>
        );
    }

    if (isPublicWikiRoute) {
        return <ErrorBoundary><Routes><Route path="/wiki/shared/:token" element={<PublicWikiPage />} /></Routes></ErrorBoundary>;
    }

    return (
        <ErrorBoundary>
            <div className="contentPane">
                <BootErrorBanner />
                {!isAuthenticated && <AppHeader user={null} />}

                {toast && (
                    <div
                        className={`alert alert-${toast.variant} position-fixed top-0 end-0 m-3 shadow d-flex align-items-start gap-2 lido-toast`}
                        style={{ zIndex: 2100, maxWidth: 'min(420px, calc(100vw - 1.5rem))' }}
                        role="alert"
                    >
                        <span className="flex-grow-1">{toast.message}</span>
                        <button
                            type="button"
                            className="btn-close flex-shrink-0"
                            aria-label="Close notification"
                            onClick={dismissToast}
                        />
                    </div>
                )}

                {!isAuthenticated ? (
                    <Routes>
                        <Route path="/invite/:token" element={<AcceptInvitePage />} />
                        <Route path="/request-account" element={<RequestAccountPage />} />
                        <Route path="/request-account/verify/:token" element={<VerifyAccessRequestPage />} />
                        <Route path="/reset-password/:token" element={<ResetPasswordPage />} />
                        <Route
                            path="/documentation"
                            element={(
                                <div className="lido-main">
                                    <DocumentationPage />
                                </div>
                            )}
                        />
                        <Route path="*" element={<LoginPage />} />
                    </Routes>
                ) : (
                    <AuthenticatedShell user={user} isDocumentationRoute={isDocumentationRoute} />
                )}
            </div>
        </ErrorBoundary>
    );
}

export default App;
