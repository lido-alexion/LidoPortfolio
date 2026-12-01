import React, { useCallback, useEffect, useRef, useState } from 'react';
import api from '../api';
import { showToast } from '../toast';
import BootstrapOperationsPanel from './BootstrapOperationsPanel';

export default function FundamentalDataAdminPage() {
    const [status, setStatus] = useState(null);
    const [form, setForm] = useState({
        quarterly_freshness_months: 5,
        annual_freshness_months: 15,
        request_delay_ms: 750,
        max_attempts: 3,
        paused: false,
        nse_official_fallback_enabled: false,
        bse_official_fallback_enabled: false,
        nse_official_feed_url: '',
        bse_official_feed_url: '',
        ai_insights_primary_provider: '',
    });
    const [busy, setBusy] = useState(false);
    const [uploadForm, setUploadForm] = useState({ stock_symbol: '', exchange: '', statement_basis: '', confirm_company: false });
    const [uploadFile, setUploadFile] = useState(null);
    const [uploadBusy, setUploadBusy] = useState(false);
    const [skipSearch, setSkipSearch] = useState('');
    const uploadInputRef = useRef(null);

    const load = useCallback(async () => {
        const { data } = await api.get('/v1/admin/fundamentals');
        setStatus(data.data);
        if (data.data?.settings) {
            setForm({
                quarterly_freshness_months: data.data.settings.quarterly_freshness_months,
                annual_freshness_months: data.data.settings.annual_freshness_months,
                request_delay_ms: data.data.settings.request_delay_ms,
                max_attempts: data.data.settings.max_attempts,
                paused: Boolean(data.data.settings.paused),
                nse_official_fallback_enabled: Boolean(data.data.settings.nse_official_fallback_enabled),
                bse_official_fallback_enabled: Boolean(data.data.settings.bse_official_fallback_enabled),
                nse_official_feed_url: data.data.settings.nse_official_feed_url || data.data.exchange_fallbacks?.nse?.feed_url || '',
                bse_official_feed_url: data.data.settings.bse_official_feed_url || data.data.exchange_fallbacks?.bse?.feed_url || '',
                ai_insights_primary_provider: data.data.settings.ai_insights_primary_provider || '',
            });
        }
    }, []);

    useEffect(() => { load(); }, [load]);

    const save = async () => {
        setBusy(true);
        try {
            await api.put('/v1/admin/fundamentals/settings', {
                ...form,
                ai_insights_primary_provider: form.ai_insights_primary_provider || null,
            });
            showToast('Fundamental settings saved.', 'success');
            await load();
        } finally {
            setBusy(false);
        }
    };

    const uploadManualWorkbook = async (event) => {
        event.preventDefault();
        if (!uploadFile || !uploadForm.confirm_company) return;

        setUploadBusy(true);
        try {
            const payload = new FormData();
            payload.append('stock_symbol', uploadForm.stock_symbol.trim());
            payload.append('exchange', uploadForm.exchange);
            payload.append('statement_basis', uploadForm.statement_basis);
            payload.append('confirm_company', '1');
            payload.append('file', uploadFile);
            const { data } = await api.post('/v1/admin/fundamentals/manual-import', payload, {
                headers: { 'Content-Type': 'multipart/form-data' },
            });
            const result = data?.data?.import;
            showToast(`Imported ${result?.imported_rows || 0} facts from ${result?.company_name || 'the workbook'} into ${data?.data?.stock?.symbol || uploadForm.stock_symbol}; ${result?.ignored_rows || 0} unsupported rows skipped.`, 'success');
            setUploadFile(null);
            if (uploadInputRef.current) uploadInputRef.current.value = '';
            await load();
        } finally {
            setUploadBusy(false);
        }
    };

    const testAi = async (provider) => {
        setBusy(true);
        try {
            const { data } = await api.post('/v1/admin/fundamentals/ai-insights/test', { provider });
            if (data?.data?.ok) {
                showToast(`AI provider test succeeded (${data.data.provider || provider || 'chain'}).`, 'success');
            } else {
                showToast(data?.data?.error_message || 'AI provider test failed.', 'warning');
            }
            await load();
        } finally {
            setBusy(false);
        }
    };

    const run = async () => {
        setBusy(true);
        try {
            await api.post('/v1/admin/fundamentals/runs', { limit: 20, process_now: true });
            showToast('Fundamental update slice completed.', 'success');
            await load();
        } finally {
            setBusy(false);
        }
    };

    const clearYahooSkip = async (stockId) => {
        await api.delete(`/v1/admin/fundamentals/yahoo-no-data-skips/${stockId}`);
        showToast('Yahoo skip removed; the consecutive counter is zero.', 'success');
        await load();
    };

    const fetchSkippedYahoo = async (stockId) => {
        setBusy(true);
        try {
            const { data } = await api.post(`/v1/admin/fundamentals/yahoo-no-data-skips/${stockId}/fetch`);
            showToast(`Manual Yahoo fetch finished with status ${data?.data?.processed?.status || 'unknown'}. Skip remains until explicitly removed.`, 'success');
            await load();
        } finally { setBusy(false); }
    };

    return (
        <div className="container-fluid py-3">
            <div className="d-flex align-items-center justify-content-between mb-3">
                <div>
                    <h1 className="h3 mb-1">Fundamental Data</h1>
                    <div className="text-muted small">Provider status, freshness policy, coverage, and incremental update control.</div>
                </div>
                <button className="btn btn-primary" type="button" onClick={run} disabled={busy}>Run slice</button>
            </div>

            <BootstrapOperationsPanel />

            <div className="row g-3">
                <div className="col-lg-4">
                    <div className="card">
                        <div className="card-header">Freshness Policy</div>
                        <div className="card-body">
                            <label className="form-label">Quarterly freshness months</label>
                            <input className="form-control mb-3" type="number" min="1" max="36" value={form.quarterly_freshness_months} onChange={(e) => setForm({ ...form, quarterly_freshness_months: Number(e.target.value) })} />
                            <label className="form-label">Annual freshness months</label>
                            <input className="form-control mb-3" type="number" min="1" max="60" value={form.annual_freshness_months} onChange={(e) => setForm({ ...form, annual_freshness_months: Number(e.target.value) })} />
                            <label className="form-label">Request delay ms</label>
                            <input className="form-control mb-3" type="number" min="0" max="60000" value={form.request_delay_ms} onChange={(e) => setForm({ ...form, request_delay_ms: Number(e.target.value) })} />
                            <label className="form-label">Max attempts</label>
                            <input className="form-control mb-3" type="number" min="1" max="3" value={form.max_attempts} onChange={(e) => setForm({ ...form, max_attempts: Number(e.target.value) })} />
                            <label className="form-check">
                                <input className="form-check-input" type="checkbox" checked={form.paused} onChange={(e) => setForm({ ...form, paused: e.target.checked })} />
                                <span className="form-check-label">Pause updater</span>
                            </label>
                            <div className="border-top mt-3 pt-3">
                                <h2 className="h6">Historical bootstrap exchange fallbacks</h2>
                                <p className="small text-muted">Yahoo stays primary. NSE/BSE are tried only when Yahoo returns no usable facts.</p>
                                {['nse', 'bse'].map((exchange) => {
                                    const field = `${exchange}_official_fallback_enabled`;
                                    const urlField = `${exchange}_official_feed_url`;
                                    const route = status?.exchange_fallbacks?.[exchange];
                                    return <div className="mb-3" key={exchange}>
                                        <label className="form-label" htmlFor={urlField}>
                                            {exchange.toUpperCase()} approved normalized-feed URL
                                        </label>
                                        <input
                                            id={urlField}
                                            className="form-control"
                                            type="url"
                                            inputMode="url"
                                            autoComplete="off"
                                            placeholder={exchange === 'nse' ? 'https://approved-host.example/nse/fundamentals' : 'https://approved-host.example/bse/fundamentals'}
                                            value={form[urlField]}
                                            disabled={busy}
                                            onChange={(e) => setForm({ ...form, [urlField]: e.target.value })}
                                        />
                                        <div className="form-text">
                                            HTTPS only; the host must be approved in server settings. The endpoint must return normalized fundamental-fact JSON. Saving this URL does not contact it.
                                        </div>
                                        <label className="form-check mt-2">
                                            <input className="form-check-input" type="checkbox" checked={form[field]} disabled={busy || (!route?.configured && !form[field] && !form[urlField])} onChange={(e) => setForm({ ...form, [field]: e.target.checked })} />
                                            <span className="form-check-label">Enable {exchange.toUpperCase()} fallback <span className="text-muted small">({route?.configured ? `${route.route_mode} route configured` : 'no approved route configured'})</span></span>
                                        </label>
                                    </div>;
                                })}
                                <p className="small text-muted mb-0">
                                    Leave the NSE URL blank to use StoX’s built-in NSE filing search and XBRL parser when direct access is authorized on the server. The URL field is for an optional normalized JSON bridge. BSE currently supports the normalized JSON bridge only. Never put credentials or query parameters in these URLs.
                                </p>
                            </div>
                            <button className="btn btn-outline-primary mt-3" type="button" onClick={save} disabled={busy}>Save</button>
                        </div>
                    </div>
                    <div className="card mt-3">
                        <div className="card-header">Manual fundamentals upload</div>
                        <div className="card-body">
                            <p className="small text-muted">
                                Upload the version 2.1 Excel template. Only its <strong>Data Sheet</strong> tab is read.
                                Supported statement rows are added to the selected stock's fundamental history.
                            </p>
                            <form onSubmit={uploadManualWorkbook}>
                                <label className="form-label" htmlFor="manual-fundamentals-symbol">Stock symbol</label>
                                <input id="manual-fundamentals-symbol" className="form-control mb-3" maxLength="32" required
                                    value={uploadForm.stock_symbol}
                                    onChange={(e) => setUploadForm({ ...uploadForm, stock_symbol: e.target.value.toUpperCase() })}
                                    disabled={uploadBusy} placeholder="e.g. NH" />
                                <label className="form-label" htmlFor="manual-fundamentals-exchange">Exchange</label>
                                <select id="manual-fundamentals-exchange" className="form-select mb-3" value={uploadForm.exchange}
                                    onChange={(e) => setUploadForm({ ...uploadForm, exchange: e.target.value })} disabled={uploadBusy} required>
                                    <option value="">Choose an exchange</option>
                                    <option value="NSE">NSE</option>
                                    <option value="NSE+">NSE+</option>
                                    <option value="BSE">BSE</option>
                                </select>
                                <label className="form-label" htmlFor="manual-fundamentals-basis">Statement basis</label>
                                <select id="manual-fundamentals-basis" className="form-select mb-3" value={uploadForm.statement_basis}
                                    onChange={(e) => setUploadForm({ ...uploadForm, statement_basis: e.target.value })} disabled={uploadBusy} required>
                                    <option value="">Choose statement basis</option>
                                    <option value="consolidated">Consolidated</option>
                                    <option value="standalone">Standalone</option>
                                </select>
                                <label className="form-label" htmlFor="manual-fundamentals-file">Excel workbook (.xlsx, up to 5 MB)</label>
                                <input ref={uploadInputRef} id="manual-fundamentals-file" className="form-control mb-3" type="file"
                                    accept=".xlsx,application/vnd.openxmlformats-officedocument.spreadsheetml.sheet"
                                    onChange={(e) => setUploadFile(e.target.files?.[0] || null)} disabled={uploadBusy} required />
                                <div className="form-text mb-3">
                                    Financial amounts are interpreted as crore rupees and converted to rupees. Share counts are kept as share counts.
                                    Only explicitly supported rows are imported; gaps remain empty.
                                </div>
                                <label className="form-check mb-3">
                                    <input className="form-check-input" type="checkbox" checked={uploadForm.confirm_company}
                                        onChange={(e) => setUploadForm({ ...uploadForm, confirm_company: e.target.checked })} disabled={uploadBusy} required />
                                    <span className="form-check-label">I checked that the workbook company matches this stock symbol and exchange.</span>
                                </label>
                                <button type="submit" className="btn btn-outline-primary" disabled={uploadBusy || !uploadFile || !uploadForm.stock_symbol.trim() || !uploadForm.exchange || !uploadForm.statement_basis || !uploadForm.confirm_company}>
                                    {uploadBusy ? 'Uploading…' : 'Upload and import'}
                                </button>
                            </form>
                        </div>
                    </div>
                </div>
                <div className="col-lg-8">
                    <div className="card mb-3">
                        <div className="card-header">Fundamentals pipeline health</div>
                        <div className="card-body">
                            <div className="h5">{(status?.pipeline_health?.status || 'indeterminate').replaceAll('_', ' ')}</div>
                            <p className="small text-muted mb-2">Health uses observed company outcomes across recent runs. Data, valid no-data, retry-pending and exhausted errors are counted separately. No-data alone is indeterminate. A systemic outage requires at least 8 outcomes across 5 symbols, both quarterly and annual observations, and 2 consecutive sessions with at least 3 outcomes each and 80% genuine errors. First and second failures remain dashboard diagnostics while their next-day retries are pending.</p>
                            <div className="small">Symbols: {status?.pipeline_health?.distinct_symbols ?? 0} · Sessions: {status?.pipeline_health?.sessions_observed ?? 0} · Sufficient sample: {status?.pipeline_health?.sample_sufficient ? 'yes' : 'no'}</div>
                            <div className="small mt-1">Cadences: {(status?.pipeline_health?.distinct_cadences || []).join(', ') || 'none observed'}</div>
                            <pre className="small mb-0 mt-2">{JSON.stringify({ outcomes: status?.pipeline_health?.counts || {}, error_categories: status?.pipeline_health?.error_categories || {} }, null, 2)}</pre>
                        </div>
                    </div>
                    <div className="card mb-3">
                        <div className="card-header">Yahoo no-data skip list</div>
                        <div className="card-body">
                            <p className="small text-muted">{status?.yahoo_no_data_skip_threshold ?? 20} consecutive empty statement outcomes for a company symbol add it here. A manual fetch bypasses the skip but does not clear it. Removing a skip resets the counter to zero; {status?.yahoo_no_data_skip_threshold ?? 20} new observations are required. Use the existing manual workbook import for alternate data; automatic alternate imports are not supported.</p>
                            <input className="form-control mb-3" aria-label="Search Yahoo skip list" placeholder="Search symbol or exchange" value={skipSearch} onChange={(e) => setSkipSearch(e.target.value)} />
                            {(status?.yahoo_no_data_skips || []).filter((row) => `${row.symbol} ${row.exchange}`.toLowerCase().includes(skipSearch.toLowerCase())).length === 0 ? <div className="text-muted small">No matching skipped symbols.</div> : null}
                            {(status?.yahoo_no_data_skips || []).filter((row) => `${row.symbol} ${row.exchange}`.toLowerCase().includes(skipSearch.toLowerCase())).map((row) => <details className="border rounded p-2 mb-2" key={row.stock_id}>
                                <summary><strong>{row.symbol}</strong> ({row.exchange}) · {row.consecutive_no_data} consecutive no-data · skipped {row.skipped_at}</summary>
                                <div className="small text-muted mt-2">Reason: {row.skip_reason || '—'} · Last observation: {row.last_no_data_at || '—'}</div>
                                <div className="table-responsive mt-2"><table className="table table-sm"><thead><tr><th>Observed</th><th>Outcome</th><th>Cadence</th><th>Count</th><th>Details</th></tr></thead><tbody>{(row.history || []).map((event, index) => <tr key={`${event.observed_at}-${index}`}><td>{event.observed_at}</td><td>{event.outcome}</td><td>{event.cadences || '—'}</td><td>{event.consecutive_count}</td><td>{event.details || '—'}</td></tr>)}</tbody></table></div>
                                <div className="d-flex gap-2"><button className="btn btn-sm btn-outline-primary" type="button" disabled={busy} onClick={() => fetchSkippedYahoo(row.stock_id)}>Fetch Yahoo manually</button><button className="btn btn-sm btn-outline-danger" type="button" disabled={busy} onClick={() => clearYahooSkip(row.stock_id)}>Remove skip and reset</button></div>
                            </details>)}
                            <h3 className="h6 mt-4">Recent no-data observations</h3>
                            <div className="table-responsive"><table className="table table-sm"><thead><tr><th>Observed</th><th>Symbol</th><th>Exchange</th><th>Cadences</th><th>Consecutive</th></tr></thead><tbody>{(status?.yahoo_recent_no_data || []).filter((row) => `${row.symbol} ${row.exchange}`.toLowerCase().includes(skipSearch.toLowerCase())).map((row, index) => <tr key={`${row.symbol}-${row.observed_at}-${index}`}><td>{row.observed_at}</td><td>{row.symbol}</td><td>{row.exchange}</td><td>{row.cadences || '—'}</td><td>{row.consecutive_count}</td></tr>)}</tbody></table></div>
                        </div>
                    </div>
                    <div className="card mb-3">
                        <div className="card-header">AI insights providers (FEAT-062)</div>
                        <div className="card-body">
                            <p className="text-muted small">
                                Requires <code>FUNDAMENTALS_AI_INSIGHTS_ENABLED</code> and provider API keys in server env.
                                Primary order is persisted here; secrets stay server-side.
                            </p>
                            <div className="mb-3">
                                <span className="badge text-bg-secondary me-2">
                                    Enabled: {status?.ai_insights?.enabled ? 'yes' : 'no'}
                                </span>
                                <span className="badge text-bg-light border">
                                    Effective primary: {status?.ai_insights?.primary_provider || '—'}
                                    {' '}
                                    ({status?.ai_insights?.primary_provider_source || 'env'})
                                </span>
                            </div>
                            <label className="form-label">Primary provider override</label>
                            <select
                                className="form-select mb-3"
                                value={form.ai_insights_primary_provider}
                                onChange={(e) => setForm({ ...form, ai_insights_primary_provider: e.target.value })}
                            >
                                <option value="">Use env default ({status?.ai_insights?.primary_provider_source === 'env' ? (status?.ai_insights?.primary_provider || 'gemini') : 'gemini'})</option>
                                <option value="gemini">Gemini (primary)</option>
                                <option value="codex">Codex / OpenAI-compatible (primary)</option>
                            </select>
                            <table className="table table-sm mb-0">
                                <thead>
                                    <tr>
                                        <th>Provider</th>
                                        <th>Role</th>
                                        <th>Configured</th>
                                    </tr>
                                </thead>
                                <tbody>
                                    {(status?.ai_insights?.providers || []).map((row) => (
                                        <tr key={row.id}>
                                            <td className="text-capitalize">{row.id}</td>
                                            <td>{row.role}</td>
                                            <td>{row.configured ? 'Yes' : 'No'}</td>
                                        </tr>
                                    ))}
                                </tbody>
                            </table>
                            <div className="d-flex flex-wrap gap-2 mt-3">
                                <button type="button" className="btn btn-outline-secondary btn-sm" disabled={busy} onClick={() => testAi('gemini')}>
                                    Test Gemini
                                </button>
                                <button type="button" className="btn btn-outline-secondary btn-sm" disabled={busy} onClick={() => testAi('codex')}>
                                    Test Codex
                                </button>
                                <button type="button" className="btn btn-outline-secondary btn-sm" disabled={busy} onClick={() => testAi(null)}>
                                    Test failover chain
                                </button>
                            </div>
                            {status?.ai_insights?.usage ? (
                                <p className="text-muted small mt-2 mb-0">
                                    Today: {status.ai_insights.usage.today?.global_invocations ?? 0} invocations
                                    ({status.ai_insights.usage.today?.ok_invocations ?? 0} ok).
                                    Tokens in/out: {status.ai_insights.usage.today?.input_tokens ?? 0}
                                    / {status.ai_insights.usage.today?.output_tokens ?? 0}.
                                    Est. spend (USD):{' '}
                                    {typeof status.ai_insights.usage.today?.estimated_cost_usd === 'number'
                                        ? status.ai_insights.usage.today.estimated_cost_usd.toFixed(4)
                                        : '—'}.
                                    Limits: global {status.ai_insights.usage.limits?.daily_global_max || '∞'}
                                    / user {status.ai_insights.usage.limits?.daily_per_user_max || '∞'} per day.
                                </p>
                            ) : null}
                            <p className="text-muted small mt-2 mb-0">
                                Save freshness policy below to persist provider preference (same settings API).
                            </p>
                        </div>
                    </div>
                    <div className="card mb-3">
                        <div className="card-header">Latest Run</div>
                        <div className="card-body">
                            <pre className="mb-0 small">{JSON.stringify(status?.latest_run || {}, null, 2)}</pre>
                        </div>
                    </div>
                    <div className="card">
                        <div className="card-header">Coverage</div>
                        <div className="card-body">
                            <div className="row g-3">
                                {Object.entries(status?.coverage || {}).map(([cadence, row]) => (
                                    <div className="col-md-6" key={cadence}>
                                        <div className="border rounded p-3 h-100">
                                            <div className="fw-semibold text-capitalize">{cadence}</div>
                                            <div className="display-6">{row.stocks || 0}</div>
                                            <div className="small text-muted">Latest period: {row.latest_period_end || 'none'}</div>
                                            <div className="small text-muted">Latest available: {row.latest_availability_date || 'none'}</div>
                                        </div>
                                    </div>
                                ))}
                            </div>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    );
}
