import { afterEach, expect, it } from 'vitest';
import { createLocalSellDraft, discardLocalSellDraft, readLocalSellDraft } from '../../../resources/js/src/utils/localSellActivity';
import { clearPendingTransactionRequest, getOrCreateTransactionRequest } from '../../../resources/js/src/utils/transactionRequestIdentity';

afterEach(() => clearPendingTransactionRequest(7, 1));
it('restores only the submitted scope and history handle, preserving original stock/owner metadata', () => {
    const prefill = { stock: { id: 42, symbol: 'ABC', exchange: 'BSE', is_dual_listed: false }, quantity: 4, price: 125, owner_key: 'strategy:9' };
    const id = createLocalSellDraft(prefill, 7, 1);
    const payload = { stock_id: 42, type: 'sell', owner_key: 'strategy:9', quantity: 2, price: 127, notes: 'Original notes' };
    getOrCreateTransactionRequest(7, 1, payload, { localSellId: id, sellPrefill: prefill });
    discardLocalSellDraft(id); // Models loss of in-memory state across reload.
    expect(readLocalSellDraft(id, 8, 1)).toBeNull();
    expect(readLocalSellDraft(id, 7, 2)).toBeNull();
    expect(readLocalSellDraft('different-history-entry', 7, 1)).toBeNull();
    expect(readLocalSellDraft(id, 7, 1)?.prefill).toEqual(prefill);
    discardLocalSellDraft(id);
});
it('does not persist an unsaved draft', () => {
    const before = JSON.stringify({ ...sessionStorage });
    const id = createLocalSellDraft({ stock: { id: 42 }, owner_key: 'unmanaged' }, 7, 1);
    expect(JSON.stringify({ ...sessionStorage })).toBe(before);
    discardLocalSellDraft(id);
    expect(readLocalSellDraft(id, 7, 1)).toBeNull();
});
