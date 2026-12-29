import { outstandingOperationWork } from './operationRequests';
import { getPendingTransactionRequest } from './transactionRequestIdentity';

// Unsaved financial drafts stay in memory, outside browser history/storage.
// History holds an opaque handle. Only an explicit submission persists retry details.
export const localSellPath = (path, id) => `${path}?sell=${encodeURIComponent(id)}`;
export const sellIdFromSearch = (search = '') => {
    const params = new URLSearchParams(search);
    return params.has('sell') ? (params.get('sell') || 'expired-sell-draft') : null;
};
export const isSellRefreshDocument = () => typeof window !== 'undefined'
    && /\/(transactions|holdings)\/?$/.test(window.location.pathname)
    && new URLSearchParams(window.location.search).has('sell');
let draft = null;
const readers = new Set();
let entryId = null;
const activityListeners = new Set();
export const isLocalSellOpen = () => entryId !== null || readers.size > 0;
export function subscribeLocalSellActivity(listener) { activityListeners.add(listener); return () => activityListeners.delete(listener); }
function changed() { activityListeners.forEach(listener => listener(isLocalSellOpen())); }

export const getActiveLocalSellId = () => entryId || [...readers].at(-1)?.id || null;
export const resolveLocalSellId = (location) => location.state?.localSellExit ? null
    : (location.state?.localSellId || location.state?.localSellReturnId || sellIdFromSearch(location.search) || getActiveLocalSellId());
export const isLocalSellLocation = (location) =>
    ['/transactions', '/transactions/pending', '/holdings'].includes(location.pathname)
    && Boolean(resolveLocalSellId(location));
export function enterLocalSell(id) {
    if (!id || outstandingOperationWork() > 0) return false;
    entryId = id;
    changed();
    return true;
}
export function createLocalSellDraft(prefill, userId, portfolioId, holdings = null) {
    if (outstandingOperationWork() > 0) return null;
    const id = crypto.randomUUID();
    if (!enterLocalSell(id)) return null;
    draft = { id, prefill, userId: String(userId), portfolioId: String(portfolioId), holdings: holdings ? JSON.parse(JSON.stringify(holdings)) : null, capturedAt: new Date().toISOString() };
    return id;
}
export function readLocalSellDraft(id, userId, portfolioId) {
    // Only a previously submitted, scope-keyed request can survive reload.
    // Unsaved navigation/editing never writes browser storage.
    if ((!draft || draft.id !== id) && id && userId != null && portfolioId != null) {
        const pending = getPendingTransactionRequest(userId, portfolioId);
        const prefill = pending?.context?.sellPrefill;
        if (pending?.context?.localSellId === id && prefill?.stock
            && Number(prefill.stock.id) === Number(pending.payload?.stock_id)
            && prefill.owner_key === pending.payload?.owner_key) {
            draft = { id, prefill, userId: String(userId), portfolioId: String(portfolioId) };
        }
    }
    return draft && draft.id === id && draft.userId === String(userId) && draft.portfolioId === String(portfolioId)
        ? draft : null;
}
export function discardLocalSellDraft(id) {
    if (draft?.id === id) draft = null;
    if (entryId === id) { entryId = null; changed(); }
}
export function pauseForLocalSell(id = draft?.id) {
    const token = { id };
    readers.add(token);
    if (entryId === id) entryId = null;
    changed();
    return () => {
        readers.delete(token);
        // React StrictMode and route swaps can clean up/reinstall in one turn.
        queueMicrotask(changed);
    };
}

export function requireLocalSellRecovery(reason) {
    window.dispatchEvent(new CustomEvent('local-sell-recovery-required', { detail: { reason } }));
}
