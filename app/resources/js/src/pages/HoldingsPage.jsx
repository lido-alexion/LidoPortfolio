import React, { useCallback, useEffect, useLayoutEffect, useMemo, useRef, useState, useSyncExternalStore } from 'react';
import LocalSellAdmission from '../components/LocalSellAdmission';
import { Link, useNavigate, useLocation } from 'react-router-dom';
import api from '../api';
import { outstandingOperationWork, subscribeOperationWork } from '../utils/operationRequests';
import { usePortfolio } from '../context/PortfolioContext';
import { useAuth } from '../context/AuthContext';
import { getActivePortfolioId } from '../portfolio/activePortfolioStorage';
import { PORTFOLIO_CHANGED } from '../utils/portfolioEvents';
import ComboButton from '../components/ComboButton';
import AnalyseStockButton from '../components/AnalyseStockButton';
import { DataTableColumnMenu, DataTableView, useDataTableController } from '../components/DataTable';
import SegmentToggle from '../components/SegmentToggle';
import { formatTransactionDateDisplay } from '../utils/transactionDate';
import { localSellPath, createLocalSellDraft, resolveLocalSellId } from '../utils/localSellActivity';
import LocalSellHoldingsSnapshot from '../components/LocalSellHoldingsSnapshot';
import { buildSellPrefillFromHolding } from '../utils/sellTransactionPrefill';
import {
    holdingOwnershipLabel,
    holdingOwnershipTypeLabel,
    ownershipEpisodeCount,
    siblingOwnershipNames,
} from '../utils/holdingOwnership';
import {
    protectionMenuItems,
    protectionStateLabel,
    protectionTypeLabel,
} from '../utils/positionProtection';
import {
    formatInrWhole,
    formatLtpDrawdownLabel,
    formatSignedPercent2,
    formatSignedTableMoney2,
    formatTableInteger,
    formatTableMoney2,
    ltpDrawdownColorClass,
    ltpDrawdownFromHighPercent,
    percentChangeColorClass,
} from '../utils/tableFormat';

const HOLDINGS_VIEW_KEY = 'portfolio_holdings_view';

const HOLDINGS_VIEW_OPTIONS = [
    { value: 'simple', label: 'Simple' },
    { value: 'complex', label: 'Complex' },
];

const HOLDINGS_COLUMN_ORDER = [
    'stock',
    'stock_name',
    'latest_close',
    'unrealized_profit',
    'invested_amount',
    'target_amount',
    'fees',
    'xirr',
    'highest_close',
    'quantity',
    'avg_buy_price',
    'trailing_stop',
    'realized_profit',
    'sell',
];

const HOLDINGS_DEFAULT_COLUMN_VISIBILITY = {
    stock_name: false,
    fees: false,
    realized_profit: false,
    target_amount: false,
};

function loadHoldingsViewMode() {
    try {
        return localStorage.getItem(HOLDINGS_VIEW_KEY) === 'simple' ? 'simple' : 'complex';
    } catch {
        return 'complex';
    }
}

function saveHoldingsViewMode(mode) {
    try {
        localStorage.setItem(HOLDINGS_VIEW_KEY, mode);
    } catch {
        // Quota or private mode — ignore.
    }
}

function isBelowTrailingStop(summary) {
    const latestCloseNum = Number(summary?.latest_close);
    const trailingStopNum = Number(summary?.trailing_stop_price);
    return !Number.isNaN(latestCloseNum)
        && !Number.isNaN(trailingStopNum)
        && latestCloseNum < trailingStopNum;
}

function feesPercentOfInvested(fees, invested) {
    const feeNum = Number(fees);
    const investedNum = Number(invested);
    if (Number.isNaN(feeNum) || Number.isNaN(investedNum) || investedNum <= 0) {
        return null;
    }
    return Math.round((feeNum / investedNum) * 1000) / 10;
}

function InvestedTransactionsIcon() {
    return (
        <svg viewBox="0 0 24 24" width="14" height="14" aria-hidden="true" focusable="false">
            <path
                d="M8 6h13M8 12h13M8 18h13M3 6h.01M3 12h.01M3 18h.01"
                fill="none"
                stroke="currentColor"
                strokeWidth="2"
                strokeLinecap="round"
            />
        </svg>
    );
}

// Keep request subscriptions below the table cell boundary. Rebuilding column
// render functions remounts every cell, including an open AI insight or menu.
function HoldingsSellButton(props) {
    const busy = useSyncExternalStore(subscribeOperationWork, outstandingOperationWork) > 0;
    return <ComboButton {...props} primaryDisabled={busy}
        title={busy ? 'Waiting for account changes to settle' : undefined} />;
}

function buildHoldingsColumns(complex, handleSell, handleCorporateAction, handleAdopt, protectionCtx) {
    return [
        {
            id: 'stock',
            accessorKey: 'stock.symbol',
            header: 'Stock',
            cell: ({ row }) => {
                const s = row.original.summary;
                const since = formatTransactionDateDisplay(s.first_buy_date);
                const belowTrailingStop = isBelowTrailingStop(s);
                const stockName = row.original.stock?.name || '';
                return (
                    <>
                        <span className="lido-stock-symbol-with-analyse">
                            <Link
                                className="lido-table-link"
                                to={`/holdings/${row.original.stock_id}/prices`}
                                title={stockName || undefined}
                            >
                                <strong className={belowTrailingStop ? 'text-danger' : undefined}>
                                    {row.original.stock?.symbol}
                                </strong>
                            </Link>
                            <AnalyseStockButton
                                stockId={row.original.stock_id || row.original.stock?.id}
                                symbol={row.original.stock?.symbol}
                                name={stockName}
                            />
                        </span>
                        <div className="text-muted small" title={holdingOwnershipTypeLabel(row.original)}>
                            {holdingOwnershipLabel(row.original)}
                            {row.original.strategy_status === 'archived' ? ' · Archived' : ''}
                        </div>
                        {row.original.same_stock_episode_count > 1 ? (
                            <div
                                className="text-muted small"
                                title={row.original.sibling_ownership_names?.length
                                    ? `Also held by ${row.original.sibling_ownership_names.join(', ')}`
                                    : 'This stock has multiple ownership episodes.'}
                            >
                                {row.original.same_stock_episode_count} ownership episodes
                            </div>
                        ) : null}
                        {!row.original.is_unmanaged && protectionCtx?.protectionByHoldingId?.[row.original.id] ? (
                            <div className="text-muted small">
                                {protectionTypeLabel(protectionCtx.protectionByHoldingId[row.original.id].protection_type)}
                                {' · '}
                                {protectionStateLabel(protectionCtx.protectionByHoldingId[row.original.id].state)}
                            </div>
                        ) : null}
                        {complex && since && (
                            <div className="text-muted small">Since {since}</div>
                        )}
                    </>
                );
            },
        },
        {
            id: 'stock_name',
            header: 'Name',
            accessorFn: (row) => row.stock?.name || '',
            cell: ({ getValue }) => {
                const name = getValue();
                if (!name) {
                    return <span className="text-muted">—</span>;
                }
                return <span className="small" title={name}>{name}</span>;
            },
        },
        {
            accessorKey: 'quantity',
            header: 'Qty',
            cell: ({ getValue }) => formatTableInteger(getValue()),
        },
        {
            accessorKey: 'avg_buy_price',
            header: 'Avg Buy',
            cell: ({ row, getValue }) => {
                const avg = formatTableMoney2(getValue());
                const s = row.original.summary || {};
                const fillCost = s.weighted_average_fill_cost != null
                    ? formatTableMoney2(s.weighted_average_fill_cost)
                    : null;
                const stopPrice = formatTableMoney2(s.stop_loss_price);
                return (
                    <>
                        {avg === '—' ? <span className="text-muted">—</span> : avg}
                        {complex && fillCost && fillCost !== '—' && fillCost !== avg && (
                            <div className="text-muted small">
                                Fill WAVG
                                {' '}
                                {fillCost}
                            </div>
                        )}
                        {complex && stopPrice !== '—' && s.stoploss_percent != null && (
                            <div className="text-muted small">
                                Stop-loss
                                {' '}
                                {stopPrice}
                                {' '}
                                (
                                {s.stoploss_percent}
                                %)
                            </div>
                        )}
                    </>
                );
            },
        },
        {
            id: 'latest_close',
            header: 'Latest Close',
            accessorFn: (row) => (
                complex
                    ? row.summary.daily_change_percent
                    : row.summary.latest_close
            ),
            sortUndefined: 'last',
            cell: ({ row }) => {
                const s = row.original.summary;
                const close = formatInrWhole(s.latest_close);
                const date = formatTransactionDateDisplay(s.latest_price_date);
                const dailyPct = s.daily_change_percent;
                const belowTrailingStop = isBelowTrailingStop(s);
                return (
                    <>
                        {close === '—' ? (
                            <span className="text-muted small">—</span>
                        ) : (
                            <div className="small fw-normal">
                                <span className={belowTrailingStop ? 'text-danger' : undefined}>
                                    {close}
                                </span>
                                {complex && dailyPct != null && !Number.isNaN(Number(dailyPct)) && (
                                    <>
                                        {' '}
                                        <span className={percentChangeColorClass(dailyPct)}>
                                            ({formatSignedPercent2(dailyPct)})
                                        </span>
                                    </>
                                )}
                            </div>
                        )}
                        {complex && date && (
                            <div className="text-muted small">{date}</div>
                        )}
                    </>
                );
            },
        },
        {
            id: 'unrealized_profit',
            header: 'Unrealized P/L',
            accessorFn: (row) => (
                complex
                    ? row.unrealized_gain_percent
                    : row.unrealized_profit
            ),
            sortUndefined: 'last',
            cell: ({ row }) => {
                const unrealized = row.original.unrealized_profit;
                const gainPct = row.original.unrealized_gain_percent;
                const formatted = formatSignedTableMoney2(unrealized);

                if (formatted === '—') {
                    return <span className="text-muted">—</span>;
                }

                return (
                    <>
                        <span className={percentChangeColorClass(unrealized)}>
                            {formatted}
                        </span>
                        {complex && gainPct != null && !Number.isNaN(Number(gainPct)) && (
                            <div className={`small fw-normal ${percentChangeColorClass(gainPct)}`}>
                                ({formatSignedPercent2(gainPct)})
                            </div>
                        )}
                    </>
                );
            },
        },
        {
            accessorKey: 'invested_amount',
            header: 'Invested',
            cell: ({ row, getValue }) => {
                const amount = formatTableMoney2(getValue());
                const stock = row.original.stock;
                const searchTerm = stock?.symbol || stock?.name || '';

                return (
                    <span className="lido-invested-cell d-inline-flex align-items-center gap-1">
                        <span>{amount}</span>
                        {searchTerm ? (
                            <Link
                                to="/transactions"
                                state={{ transactionSearch: searchTerm }}
                                className="lido-invested-tx-link"
                                title="View transactions"
                                aria-label="View transactions"
                            >
                                <InvestedTransactionsIcon />
                            </Link>
                        ) : null}
                    </span>
                );
            },
        },
        {
            id: 'target_amount',
            header: 'Target',
            meta: { columnMenuLabel: 'Position target / filled (OD-12)' },
            accessorFn: (row) => row.target_amount,
            cell: ({ row }) => {
                const target = formatTableMoney2(row.original.target_amount);
                const filled = formatTableMoney2(row.original.filled_amount);
                const remaining = formatTableMoney2(row.original.remaining_target_amount);
                if (target === '—') {
                    return <span className="text-muted">—</span>;
                }
                return (
                    <>
                        {target}
                        {complex && (
                            <>
                                <div className="text-muted small">
                                    Filled
                                    {' '}
                                    {filled}
                                </div>
                                <div className="text-muted small">
                                    Remaining
                                    {' '}
                                    {remaining}
                                </div>
                            </>
                        )}
                    </>
                );
            },
        },
        {
            id: 'fees',
            header: 'Fees',
            accessorFn: (row) => row.total_fees,
            cell: ({ row }) => {
                const fees = formatTableMoney2(row.original.total_fees);
                const pct = feesPercentOfInvested(row.original.total_fees, row.original.invested_amount);
                if (fees === '—') {
                    return <span className="text-muted">—</span>;
                }
                return (
                    <>
                        {fees}
                        {complex && pct != null && (
                            <div className="text-muted small">{pct}% of invested</div>
                        )}
                    </>
                );
            },
        },
        {
            id: 'xirr',
            header: 'XIRR',
            accessorFn: (row) => row.xirr,
            cell: ({ getValue }) => {
                const value = getValue();
                if (value === null || value === undefined || Number.isNaN(Number(value))) {
                    return <span className="text-muted">—</span>;
                }
                return `${Number(value).toFixed(2)}%`;
            },
        },
        {
            id: 'highest_close',
            header: 'Highest Close',
            meta: { columnMenuLabel: 'Highest Close' },
            accessorFn: (row) => (
                complex
                    ? ltpDrawdownFromHighPercent(
                        row.summary.latest_close,
                        row.summary.highest_close_since_buy,
                    )
                    : row.summary.highest_close_since_buy
            ),
            sortUndefined: 'last',
            cell: ({ row }) => {
                const s = row.original.summary;
                const value = formatTableMoney2(s.highest_close_since_buy);
                const ltpPct = ltpDrawdownFromHighPercent(s.latest_close, s.highest_close_since_buy);
                return (
                    <>
                        {value === '—' ? <span className="text-muted">—</span> : value}
                        {complex && ltpPct != null && (
                            <div className={`small fw-normal ${ltpDrawdownColorClass(ltpPct, s.stoploss_percent)}`}>
                                {formatLtpDrawdownLabel(ltpPct)}
                            </div>
                        )}
                        {complex && s.has_price_history === false && (
                            <div className="text-warning small">No price data</div>
                        )}
                    </>
                );
            },
        },
        {
            id: 'trailing_stop',
            header: 'Trailing Stop',
            accessorFn: (row) => row.summary.trailing_stop_price,
            cell: ({ row }) => {
                const s = row.original.summary;
                const price = formatTableMoney2(s.trailing_stop_price);
                const trailPct = s.portfolio_trailing_percent ?? null;
                return (
                    <>
                        {price === '—' ? <span className="text-muted">—</span> : price}
                        {complex && trailPct != null && (
                            <div className="text-muted small">
                                {trailPct}
                                % from peak close
                            </div>
                        )}
                    </>
                );
            },
        },
        {
            accessorKey: 'realized_profit',
            header: 'Realized P/L',
            cell: ({ getValue }) => formatTableMoney2(getValue()),
        },
        {
            id: 'sell',
            header: '',
            enableSorting: false,
            enableHiding: false,
            meta: { columnMenuLabel: 'Sell' },
            cell: ({ row }) => {
                const belowTrailingStop = isBelowTrailingStop(row.original.summary);
                return (
                    <HoldingsSellButton
                        label="Sell"
                        variant={belowTrailingStop ? 'danger' : 'outline-danger'}
                        onPrimaryClick={() => handleSell(row.original)}
                        menuItems={[
                            {
                                label: 'Split/Bonus',
                                onClick: () => handleCorporateAction(row.original),
                            },
                            ...(row.original.is_unmanaged && handleAdopt ? [{
                                label: 'Adopt',
                                onClick: () => handleAdopt(row.original),
                            }] : []),
                            ...protectionMenuItems({
                                executionMode: protectionCtx?.executionMode,
                                holding: row.original,
                                protection: protectionCtx?.protectionByHoldingId?.[row.original.id],
                                onPlaceTarget: () => protectionCtx?.onPlace?.(row.original, 'target'),
                                onPlaceStop: () => protectionCtx?.onPlace?.(row.original, 'stop'),
                                onCancel: () => protectionCtx?.onCancel?.(protectionCtx.protectionByHoldingId[row.original.id]),
                            }),
                        ]}
                    />
                );
            },
        },
    ];
}

export default function HoldingsPage() {
    const location = useLocation();
    const sale = useRef(resolveLocalSellId(location));
    if (location.state?.localSellExit) sale.current = null;
    if (location.state?.localSellReturnId) sale.current = location.state.localSellReturnId;
    return sale.current ? <LocalSellAdmission key={sale.current} id={sale.current}><LocalSellHoldingsSnapshot id={sale.current} /></LocalSellAdmission> : <LiveHoldingsPage />;
}

function LiveHoldingsPage() {
    const navigate = useNavigate();
    const { activePortfolio, activePortfolioId } = usePortfolio();
    const { user } = useAuth();
    const committedScope = useRef(null);
    const [eventRevision, setEventRevision] = useState(0);
    const loadSequence = useRef(0);
    const adoptOperation = useRef(0);
    const protectionOperation = useRef(0);
    const adoptSession = useRef(null);
    const protectionSession = useRef(null);
    const mounted = useRef(false);
    const [holdings, setHoldings] = useState([]);
    const [loading, setLoading] = useState(true);
    const [viewMode, setViewMode] = useState(loadHoldingsViewMode);
    const [adoptHolding, setAdoptHolding] = useState(null);
    const [adoptDialogSession, setAdoptDialogSession] = useState(null);
    const [adoptStrategies, setAdoptStrategies] = useState([]);
    const [adoptStrategyId, setAdoptStrategyId] = useState('');
    const [adoptBusy, setAdoptBusy] = useState(false);
    const [adoptError, setAdoptError] = useState('');
    const [executionMode, setExecutionMode] = useState('manual');
    const [executionCodeLabel, setExecutionCodeLabel] = useState('StoX execution code — Authenticator app');
    const [protections, setProtections] = useState([]);
    const [protectionPrompt, setProtectionPrompt] = useState(null);
    const [protectionTotp, setProtectionTotp] = useState('');
    const [protectionBusy, setProtectionBusy] = useState(false);
    const [protectionError, setProtectionError] = useState('');

    const scopeKey = activePortfolio && user?.id != null
        ? `${user.id}:${activePortfolioId}:${eventRevision}` : null;
    const currentScope = useCallback(() => mounted.current
        && activePortfolioId != null
        && activePortfolio != null
        && String(getActivePortfolioId()) === String(activePortfolioId)
        && committedScope.current === scopeKey, [activePortfolio, activePortfolioId, scopeKey]);
    const handleCorporateAction = useCallback((holding) => {
        if (!currentScope()) return;
        const stockRow = holding.stock || {};
        navigate('/corporate-action', {
            state: {
                corporateActionStock: {
                    stock_id: holding.stock_id,
                    symbol: stockRow.symbol || '',
                    name: stockRow.name || '',
                    exchange: stockRow.exchange || 'NSE',
                },
            },
        });
    }, [currentScope, navigate]);

    const handleAdopt = useCallback(async (holding) => {
        if (!currentScope()) return;
        const scope = scopeKey;
        const session = { scope, operation: ++adoptOperation.current };
        adoptSession.current = session;
        setAdoptHolding(holding);
        setAdoptDialogSession(session);
        setAdoptStrategies([]);
        setAdoptBusy(false);
        setAdoptError('');
        setAdoptStrategyId('');
        try {
            const res = await api.get('/v1/strategy-registry');
            if (!currentScope() || committedScope.current !== scope || adoptSession.current !== session) return;
            const rows = res.data?.data || [];
            const enabled = rows.filter((row) => {
                const meta = row.metadata || {};
                return meta.is_enabled || row.status === 'active' || meta.status === 'active';
            });
            setAdoptStrategies(enabled);
            const firstId = enabled[0]?.metadata?.legacy_id || enabled[0]?.legacy_id || enabled[0]?.id;
            if (firstId) {
                setAdoptStrategyId(String(firstId));
            }
        } catch {
            if (!currentScope() || committedScope.current !== scope || adoptSession.current !== session) return;
            setAdoptStrategies([]);
            setAdoptError('Could not load strategies.');
        }
    }, [currentScope, scopeKey]);

    const closeAdoption = useCallback(() => {
        adoptOperation.current += 1; adoptSession.current = null;
        setAdoptHolding(null); setAdoptDialogSession(null); setAdoptStrategies([]); setAdoptStrategyId(''); setAdoptBusy(false); setAdoptError('');
    }, []);

    const handleSell = useCallback((holding) => {
        if (!currentScope() || loading || outstandingOperationWork() > 0) return;
        const prefill = buildSellPrefillFromHolding(holding);
        if (!prefill) {
            return;
        }
        const localSellId = createLocalSellDraft(prefill, user.id, activePortfolioId, holdings);
        if (!localSellId) return;
        navigate(localSellPath('/transactions', localSellId), { state: { localSellId } });
    }, [currentScope, navigate, loading, user?.id, activePortfolioId, holdings]);

    const handleViewModeChange = useCallback((mode) => {
        setViewMode(mode);
        saveHoldingsViewMode(mode);
    }, []);

    const load = useCallback(async () => {
        if (!currentScope()) return;
        const scope = scopeKey;
        const request = ++loadSequence.current;
        const isLatest = () => mounted.current && currentScope() && committedScope.current === scope && loadSequence.current === request;
        setLoading(true);
        try {
            const holdingsRes = await api.get('/holdings');
            if (!isLatest()) return;
            setHoldings(holdingsRes.data.data || []);
            const [modeResult, protectionsResult] = await Promise.allSettled([
                api.get('/v1/execution/mode'), api.get('/v1/protections'),
            ]);
            if (!isLatest()) return;
            if (modeResult.status === 'fulfilled' && protectionsResult.status === 'fulfilled') {
                setExecutionMode(modeResult.value.data?.data?.execution_mode || 'manual');
                setExecutionCodeLabel(modeResult.value.data?.data?.execution_code_label || 'StoX execution code — Authenticator app');
                setProtections(protectionsResult.value.data?.data || []);
            } else {
                setExecutionMode('manual'); setExecutionCodeLabel('StoX execution code — Authenticator app'); setProtections([]);
            }
        } catch {
            // Keep the existing presentation on a failed holdings read.
        } finally {
            if (isLatest()) setLoading(false);
        }
    }, [currentScope, scopeKey]);

    const handleAdoptConfirm = useCallback(async () => {
        if (!adoptHolding || !adoptStrategyId || !currentScope()) {
            return;
        }
        const scope = scopeKey; const session = adoptDialogSession;
        if (!session || session !== adoptSession.current || session.scope !== scope) return;
        const operation = ++adoptOperation.current; session.operation = operation;
        setAdoptBusy(true);
        setAdoptError('');
        try {
            if (!currentScope() || committedScope.current !== scope || adoptSession.current !== session || session.operation !== operation) return;
            await api.post(`/holdings/${adoptHolding.id}/adopt`, {
                strategy_id: Number(adoptStrategyId),
            });
            if (!currentScope() || committedScope.current !== scope || adoptSession.current !== session || session.operation !== operation) return;
            closeAdoption();
            await load();
        } catch (e) {
            if (!currentScope() || committedScope.current !== scope || adoptSession.current !== session || session.operation !== operation) return;
            const msg = e?.response?.data?.errors?.strategy_id?.[0]
                || e?.response?.data?.errors?.holding_id?.[0]
                || e?.response?.data?.message
                || 'Adoption failed.';
            setAdoptError(msg);
        } finally {
            if (mounted.current && currentScope() && committedScope.current === scope && adoptSession.current === session && session.operation === operation) setAdoptBusy(false);
        }
    }, [adoptDialogSession, adoptHolding, adoptStrategyId, closeAdoption, currentScope, load, scopeKey]);

    const protectionByHoldingId = useMemo(() => {
        const map = {};
        protections.forEach((row) => {
            if (row.holding_id && ['pending', 'active', 'synchronizing', 'needs_attention'].includes(row.state)) {
                map[row.holding_id] = row;
            }
        });
        return map;
    }, [protections]);

    const openProtectionPrompt = useCallback((action, holding, protection) => {
        if (!currentScope()) return;
        const session = { scope: scopeKey, operation: ++protectionOperation.current };
        protectionSession.current = session;
        setProtectionError('');
        setProtectionTotp('');
        setProtectionBusy(false);
        setProtectionPrompt({ action, holding, protection, session });
    }, [currentScope, scopeKey]);

    const closeProtection = useCallback(() => {
        protectionOperation.current += 1; protectionSession.current = null;
        setProtectionPrompt(null); setProtectionTotp(''); setProtectionBusy(false); setProtectionError('');
    }, []);

    const handleProtectionConfirm = useCallback(async () => {
        if (!protectionPrompt || !currentScope()) {
            return;
        }
        const scope = scopeKey; const session = protectionPrompt.session;
        if (!session || session !== protectionSession.current || session.scope !== scope) return;
        const operation = ++protectionOperation.current; session.operation = operation;
        setProtectionBusy(true);
        setProtectionError('');
        try {
            if (!currentScope() || committedScope.current !== scope || protectionSession.current !== session || session.operation !== operation) return;
            const body = { totp: protectionTotp || undefined };
            if (protectionPrompt.action === 'cancel') {
                await api.post(`/v1/protections/${protectionPrompt.protection.id}/cancel`, body);
            } else {
                await api.post('/v1/protections', {
                    holding_id: protectionPrompt.holding.id,
                    type: protectionPrompt.action,
                    totp: protectionTotp || undefined,
                });
            }
            if (!currentScope() || committedScope.current !== scope || protectionSession.current !== session || session.operation !== operation) return;
            closeProtection();
            await load();
        } catch (e) {
            if (!currentScope() || committedScope.current !== scope || protectionSession.current !== session || session.operation !== operation) return;
            setProtectionError(
                e?.response?.data?.error?.message
                || e?.response?.data?.message
                || 'Could not update broker protection.',
            );
        } finally {
            if (mounted.current && currentScope() && committedScope.current === scope && protectionSession.current === session && session.operation === operation) setProtectionBusy(false);
        }
    }, [protectionPrompt, protectionTotp, closeProtection, currentScope, load, scopeKey]);

    useLayoutEffect(() => {
        mounted.current = true;
        return () => { mounted.current = false; loadSequence.current += 1; adoptOperation.current += 1; protectionOperation.current += 1; adoptSession.current = null; protectionSession.current = null; };
    }, []);
    useLayoutEffect(() => {
        const next = activePortfolioId == null || !activePortfolio || user?.id == null ? null : scopeKey;
        if (committedScope.current === next) return;
        committedScope.current = next; loadSequence.current += 1; adoptOperation.current += 1; protectionOperation.current += 1; adoptSession.current = null; protectionSession.current = null;
        setHoldings([]); setExecutionMode('manual'); setExecutionCodeLabel('StoX execution code — Authenticator app'); setProtections([]);
        setAdoptHolding(null); setAdoptStrategies([]); setAdoptStrategyId(''); setAdoptBusy(false); setAdoptError('');
        setAdoptDialogSession(null);
        setProtectionPrompt(null); setProtectionTotp(''); setProtectionBusy(false); setProtectionError(''); setLoading(next !== null);
    }, [activePortfolio, activePortfolioId, scopeKey, user?.id]);
    useEffect(() => {
        const onChanged = (event) => {
            const requested = event.detail?.portfolioId == null ? null : String(event.detail.portfolioId);
            if (requested !== String(getActivePortfolioId())) return;
            committedScope.current = null;
            loadSequence.current += 1; adoptOperation.current += 1; protectionOperation.current += 1; adoptSession.current = null; protectionSession.current = null;
            setHoldings([]); setProtections([]); setExecutionMode('manual'); setAdoptHolding(null); setAdoptStrategies([]); setAdoptStrategyId(''); setAdoptBusy(false); setAdoptError('');
            setAdoptDialogSession(null);
            setProtectionPrompt(null); setProtectionTotp(''); setProtectionBusy(false); setProtectionError(''); setLoading(true);
            setEventRevision((revision) => revision + 1);
        };
        window.addEventListener(PORTFOLIO_CHANGED, onChanged);
        return () => window.removeEventListener(PORTFOLIO_CHANGED, onChanged);
    }, [user?.id]);
    useEffect(() => { if (currentScope()) load(); }, [currentScope, load]);

    const tableData = useMemo(() => holdings.map((h) => ({
        ...h,
        summary: h.stoploss_summary || {},
        same_stock_episode_count: ownershipEpisodeCount(h, holdings),
        sibling_ownership_names: siblingOwnershipNames(h, holdings),
    })), [holdings]);

    const adoptionDestination = useMemo(() => {
        if (!adoptHolding || !adoptStrategyId) {
            return null;
        }

        return holdings.find((row) => (
            row.id !== adoptHolding.id
            && Number(row.stock_id) === Number(adoptHolding.stock_id)
            && Number(row.strategy_id) === Number(adoptStrategyId)
            && !row.is_unmanaged
        )) || null;
    }, [adoptHolding, adoptStrategyId, holdings]);

    const adoptionSiblings = useMemo(() => {
        if (!adoptHolding) {
            return [];
        }

        return siblingOwnershipNames(adoptHolding, holdings)
            .filter((name) => name !== holdingOwnershipLabel(adoptionDestination));
    }, [adoptHolding, adoptionDestination, holdings]);

    const protectionCtx = useMemo(() => ({
        executionMode,
        protectionByHoldingId,
        onPlace: (holding, type) => openProtectionPrompt(type, holding, protectionByHoldingId[holding.id]),
        onCancel: (protection) => {
            if (protection) {
                const holding = holdings.find((h) => h.id === protection.holding_id);
                openProtectionPrompt('cancel', holding, protection);
            }
        },
    }), [executionMode, protectionByHoldingId, openProtectionPrompt, holdings]);

    const complexColumns = useMemo(
        () => buildHoldingsColumns(true, handleSell, handleCorporateAction, handleAdopt, protectionCtx),
        [handleSell, handleCorporateAction, handleAdopt, protectionCtx],
    );
    const simpleColumns = useMemo(
        () => buildHoldingsColumns(false, handleSell, handleCorporateAction, handleAdopt, protectionCtx),
        [handleSell, handleCorporateAction, handleAdopt, protectionCtx],
    );

    const sharedTableProps = useMemo(() => ({
        data: tableData,
        defaultColumnOrder: HOLDINGS_COLUMN_ORDER,
        defaultColumnVisibility: HOLDINGS_DEFAULT_COLUMN_VISIBILITY,
    }), [tableData]);

    const complexController = useDataTableController({
        ...sharedTableProps,
        columns: complexColumns,
        storageKey: 'holdings',
        tableClassName: 'table table-sm mb-0 datatable-table',
    });

    const simpleController = useDataTableController({
        ...sharedTableProps,
        columns: simpleColumns,
        storageKey: 'holdings-simple',
        tableClassName: 'table table-sm mb-0 datatable-table',
    });

    const activeController = viewMode === 'simple' ? simpleController : complexController;
    const emptyMessage = 'No open holdings. Add a buy transaction first.';

    return (
        <div data-tour="holdings-main">
            <div className="mb-3">
                <h1 className="h3 mb-1">Portfolio</h1>
                <p className="text-muted small mb-0">
                    Manage existing holdings — allocation, returns, stops, and position actions.
                    Research belongs on{' '}
                    <Link to="/watchlist">Watchlist</Link>
                    {' '}and{' '}
                    <Link to="/explorer">Stock Explorer</Link>.
                </p>
            </div>
        <div className="card">
            <div className="card-header d-flex justify-content-between align-items-center gap-2">
                <div className="mb-0">
                    Holdings
                    {!loading ? (
                        <span className="lido-card-title-count">({tableData.length})</span>
                    ) : null}
                </div>
                <div className="d-flex align-items-center gap-2 ms-auto">
                    <SegmentToggle
                        compact
                        value={viewMode}
                        onChange={handleViewModeChange}
                        options={HOLDINGS_VIEW_OPTIONS}
                        ariaLabel="Holdings table view"
                    />
                    <DataTableColumnMenu controller={activeController} />
                </div>
            </div>
            <div className="card-body">
                <div className={viewMode === 'complex' ? '' : 'd-none'} aria-hidden={viewMode !== 'complex'}>
                    <DataTableView
                        controller={complexController}
                        loading={loading}
                        emptyMessage={emptyMessage}
                    />
                </div>
                <div className={viewMode === 'simple' ? '' : 'd-none'} aria-hidden={viewMode !== 'simple'}>
                    <DataTableView
                        controller={simpleController}
                        loading={loading}
                        emptyMessage={emptyMessage}
                    />
                </div>
            </div>
        </div>
            {adoptHolding ? (
                <div className="modal d-block" tabIndex={-1} role="dialog" aria-labelledby="holding-adoption-title" style={{ background: 'rgba(0,0,0,0.4)' }}>
                    <div className="modal-dialog">
                        <div className="modal-content">
                            <div className="modal-header">
                                <h5 id="holding-adoption-title" className="modal-title">
                                    Adopt
                                    {' '}
                                    {adoptHolding.stock?.symbol || 'holding'}
                                </h5>
                                <button
                                    type="button"
                                    className="btn-close"
                                    aria-label="Close"
                                    onClick={closeAdoption}
                                    disabled={adoptBusy}
                                />
                            </div>
                            <div className="modal-body">
                                {adoptionDestination ? (
                                    <p className="small text-muted">
                                        This stock is already owned by {holdingOwnershipLabel(adoptionDestination)}.
                                        The unmanaged quantity will merge into that strategy&apos;s existing ownership
                                        episode using the accepted weighted-average basis rules. Holdings owned by
                                        other strategies are not changed.
                                    </p>
                                ) : (
                                    <p className="small text-muted">
                                        Move this unmanaged position into one strategy. Entry history and risk
                                        windows stay continuous.
                                    </p>
                                )}
                                {adoptionSiblings.length > 0 ? (
                                    <p className="small text-muted mb-3">
                                        Another strategy also owns this stock. That ownership episode remains
                                        separate and is not affected by this adoption.
                                    </p>
                                ) : null}
                                <label className="form-label" htmlFor="adopt-strategy">
                                    Destination strategy
                                </label>
                                <select
                                    id="adopt-strategy"
                                    className="form-select"
                                    value={adoptStrategyId}
                                    onChange={(e) => setAdoptStrategyId(e.target.value)}
                                    disabled={adoptBusy || adoptStrategies.length === 0}
                                >
                                    {adoptStrategies.length === 0 ? (
                                        <option value="">No enabled strategies</option>
                                    ) : adoptStrategies.map((row) => {
                                        const id = row.metadata?.legacy_id ?? row.legacy_id ?? row.id;
                                        return (
                                            <option key={String(id)} value={String(id)}>
                                                {row.name || `Strategy #${id}`}
                                            </option>
                                        );
                                    })}
                                </select>
                                {adoptError ? (
                                    <div className="alert alert-danger mt-3 mb-0 py-2 small" role="alert">{adoptError}</div>
                                ) : null}
                            </div>
                            <div className="modal-footer">
                                <button
                                    type="button"
                                    className="btn btn-outline-secondary"
                                    onClick={closeAdoption}
                                    disabled={adoptBusy}
                                >
                                    Cancel
                                </button>
                                <button
                                    type="button"
                                    className="btn btn-primary"
                                    onClick={handleAdoptConfirm}
                                    disabled={adoptBusy || !adoptStrategyId}
                                >
                                    {adoptBusy ? 'Adopting…' : 'Adopt'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}
            {protectionPrompt ? (
                <div className="modal d-block" tabIndex={-1} role="dialog" style={{ background: 'rgba(0,0,0,0.4)' }}>
                    <div className="modal-dialog">
                        <div className="modal-content">
                            <div className="modal-header">
                                <h5 className="modal-title">
                                    {protectionPrompt.action === 'cancel'
                                        ? 'Cancel broker protection'
                                        : protectionPrompt.action === 'target'
                                            ? 'Place GTT Target'
                                            : 'Place GTT Stop-Loss'}
                                </h5>
                                <button
                                    type="button"
                                    className="btn-close"
                                    aria-label="Close"
                                    onClick={closeProtection}
                                    disabled={protectionBusy}
                                />
                            </div>
                            <div className="modal-body">
                                <p className="small text-muted">
                                    {protectionPrompt.action === 'cancel'
                                        ? 'Cancels the broker GTT. This is not a fill and does not change the holding.'
                                        : 'Uses the Strategy target or stop already shown for this position. Only one of Target or Stop-Loss can be active; placing one replaces the other.'}
                                </p>
                                <label className="form-label" htmlFor="protection-totp">{executionCodeLabel}</label>
                                <input
                                    id="protection-totp"
                                    className="form-control"
                                    inputMode="numeric"
                                    autoComplete="one-time-code"
                                    value={protectionTotp}
                                    onChange={(e) => setProtectionTotp(e.target.value)}
                                    disabled={protectionBusy}
                                />
                                {protectionError ? (
                                    <div className="alert alert-danger mt-3 mb-0 py-2 small">{protectionError}</div>
                                ) : null}
                            </div>
                            <div className="modal-footer">
                                <button
                                    type="button"
                                    className="btn btn-outline-secondary"
                                    onClick={closeProtection}
                                    disabled={protectionBusy}
                                >
                                    Back
                                </button>
                                <button
                                    type="button"
                                    className="btn btn-primary"
                                    onClick={handleProtectionConfirm}
                                    disabled={protectionBusy}
                                >
                                    {protectionBusy ? 'Submitting…' : 'Confirm'}
                                </button>
                            </div>
                        </div>
                    </div>
                </div>
            ) : null}
        </div>
    );
}
