import React, { useEffect, useLayoutEffect, useState } from 'react';
import { useLocation, useNavigate } from 'react-router-dom';
import { useAuth } from '../context/AuthContext';
import { usePortfolio } from '../context/PortfolioContext';
import { getActivePortfolioId } from '../portfolio/activePortfolioStorage';
import { PORTFOLIO_CHANGED } from '../utils/portfolioEvents';
import { localSellPath, pauseForLocalSell, readLocalSellDraft } from '../utils/localSellActivity';
import { ownerLabelFromKey } from '../utils/sellTransactionPrefill';

// Cancellation must not remount the recalculating Holdings GET. This is deliberately
// a labelled, non-actionable snapshot, never a reconstructed current projection.
export default function LocalSellHoldingsSnapshot({ id }) {
    const { user } = useAuth();
    const { activePortfolioId } = usePortfolio();
    const location = useLocation();
    const navigate = useNavigate();
    const [invalidated, setInvalidated] = useState(false);
    useLayoutEffect(() => pauseForLocalSell(id), [id]);
    useLayoutEffect(() => {
        if (location.state?.localSellReturnId !== id || location.search !== `?sell=${encodeURIComponent(id)}`) {
            navigate(localSellPath('/holdings', id), { replace: true, state: { localSellReturnId: id } });
        }
    }, [id, location.search, location.state?.localSellReturnId, navigate]);
    useEffect(() => {
        const invalidate = () => setInvalidated(true);
        window.addEventListener(PORTFOLIO_CHANGED, invalidate);
        return () => window.removeEventListener(PORTFOLIO_CHANGED, invalidate);
    }, []);
    const draft = !invalidated && String(getActivePortfolioId()) === String(activePortfolioId)
        ? readLocalSellDraft(id, user?.id, activePortfolioId) : null;
    return <section aria-label="Holdings snapshot">
        <h2>Previously loaded holdings</h2>
        <p role="status">This is a local snapshot from before Sell was opened. It has not been refreshed and may be out of date. No current balances or availability are asserted here.</p>
        {draft?.saved && <p>The sale was recorded. This snapshot does not include its effects.</p>}
        {draft?.holdings ? <>
            <p>Snapshot captured: {draft.capturedAt}</p>
            <div className="table-responsive"><table className="table">
                <thead><tr><th>Stock</th><th>Owner</th><th>Quantity before sale</th></tr></thead>
                <tbody>{draft.holdings.map((holding) => <tr key={holding.id}>
                    <td>{holding.stock?.symbol}</td>
                    <td>{ownerLabelFromKey(holding.owner_key || (holding.strategy_id != null ? `strategy:${holding.strategy_id}` : 'unmanaged'))}</td>
                    <td>{holding.quantity}</td>
                </tr>)}</tbody>
            </table></div>
        </> : <p>The snapshot is unavailable in this account or browser session.</p>}
        <p>Finish this workflow to resume ordinary application reads and live views. Any unconfirmed submission keeps its exact retry details.</p>
        <div className="d-flex gap-2 mb-3">
            <button type="button" className="btn btn-outline-secondary" onClick={() => navigate('/holdings', { replace: true, state: { localSellExit: true } })}>Finish and open Holdings</button>
            <button type="button" className="btn btn-outline-secondary" onClick={() => navigate('/transactions', { replace: true, state: { localSellExit: true } })}>Finish and open Transactions</button>
        </div>
        {draft && <button type="button" className="btn btn-outline-secondary" onClick={() => {
            if (String(getActivePortfolioId()) === String(activePortfolioId)) {
                navigate(localSellPath('/transactions', id), { state: { localSellId: id } });
            }
        }}>Return to sale</button>}
    </section>;
}
