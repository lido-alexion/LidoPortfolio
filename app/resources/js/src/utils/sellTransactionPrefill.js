/**
 * Build navigation state to prefill a sell transaction from a holdings row.
 *
 * @param {object} holding
 * @returns {object|null}
 */
export function buildSellPrefillFromHolding(holding) {
    const stock = holding?.stock;
    if (!stock?.symbol || !stock?.id) {
        return null;
    }

    const rawQty = Number(holding.quantity);
    if (!Number.isFinite(rawQty) || rawQty <= 0) {
        return null;
    }

    const quantity = Number.isInteger(rawQty) ? rawQty : Math.floor(rawQty);
    if (quantity < 1) {
        return null;
    }

    const summary = holding.stoploss_summary || holding.summary || {};
    const rawPrice = Object.hasOwn(holding, 'sell_price') ? holding.sell_price : summary.latest_close;
    const latestClose = rawPrice != null ? Number(rawPrice) : null;
    const price = Number.isFinite(latestClose) && latestClose > 0 ? latestClose : null;
    const ownerKey = holding.owner_key || (holding.is_unmanaged ? 'unmanaged' : null);

    return {
        stock: {
            id: stock.id,
            symbol: stock.symbol,
            name: stock.name || stock.symbol,
            exchange: stock.exchange || 'NSE',
            is_dual_listed: Boolean(stock.is_dual_listed),
        },
        quantity: holding.sell_venue?.status === 'mixed' ? '' : quantity,
        execution_exchange: holding.sell_venue?.execution_exchange || 'NSE',
        venue_status: holding.sell_venue?.status || 'unknown',
        price,
        owner_key: ownerKey,
        strategy_id: holding.strategy_id != null ? Number(holding.strategy_id) : null,
    };
}

/**
 * @param {string|null|undefined} ownerKey
 * @returns {string}
 */
export function ownerLabelFromKey(ownerKey) {
    if (!ownerKey || ownerKey === 'unmanaged') {
        return 'Unmanaged';
    }
    const match = /^strategy:(\d+)$/.exec(String(ownerKey));
    if (match) {
        return `Strategy ${match[1]}`;
    }
    return String(ownerKey);
}
