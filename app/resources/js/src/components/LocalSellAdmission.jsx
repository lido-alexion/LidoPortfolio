import React, { useLayoutEffect, useState, useSyncExternalStore } from 'react';
import { Link } from 'react-router-dom';
import { pauseForLocalSell } from '../utils/localSellActivity';
import { outstandingOperationWork, subscribeOperationWork } from '../utils/operationRequests';

// Route/history entry cannot assume that writes/session transitions have settled.
// Pause new reads immediately; earlier ordinary GETs may finish independently.
// Once admitted, the form owns its explicit submission (which itself is tracked).
export default function LocalSellAdmission({ id, children }) {
    const outstanding = useSyncExternalStore(subscribeOperationWork, outstandingOperationWork);
    const [admitted, setAdmitted] = useState(() => !id || outstanding === 0);
    useLayoutEffect(() => id ? pauseForLocalSell(id) : undefined, [id]);
    useLayoutEffect(() => { if (outstanding === 0) setAdmitted(true); }, [outstanding]);
    if (id && !admitted) return <section aria-label="Preparing sale">
        <h1>Add Transaction</h1>
        <p role="status">Waiting for earlier account changes to finish. The sale form is not ready, and no transaction has been submitted by this navigation.</p>
        <Link to="/transactions" replace state={{ localSellExit: true }}>Finish sale workflow</Link>
    </section>;
    return children;
}
