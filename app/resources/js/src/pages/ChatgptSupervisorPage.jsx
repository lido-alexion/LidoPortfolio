import React, { useCallback, useEffect, useRef, useState } from 'react';
import api from '../api';

const root = '/admin/chatgpt-supervisor';
const blank = { name: '', chat_url: '', message: '', interval_seconds: 3600 };
const when = value => value ? new Date(value.includes('T') ? value : `${value.replace(' ', 'T')}Z`).toLocaleString() : '—';
const errorText = error => error?.response?.data?.message || error?.response?.data?.error?.message
    || (typeof error?.response?.data?.error === 'string' ? error.response.data.error : null)
    || error?.message || 'Request failed';

export default function ChatgptSupervisorPage() {
    const [data, setData] = useState(null);
    const [form, setForm] = useState(blank);
    const [editing, setEditing] = useState(null);
    const [error, setError] = useState('');
    const [notice, setNotice] = useState('');
    const [busy, setBusy] = useState(false);
    const [control, setControl] = useState(null);
    const controlRef = useRef(null);
    const [frame, setFrame] = useState(null);
    const [input, setInput] = useState('');
    const [showInput, setShowInput] = useState(false);

    const refresh = useCallback(async () => {
        try { setData((await api.get(root)).data.data); }
        catch (e) { setError(errorText(e)); }
    }, []);

    useEffect(() => {
        refresh();
        const timer = setInterval(refresh, 10000);
        return () => clearInterval(timer);
    }, [refresh]);

    useEffect(() => {
        controlRef.current = control;
    }, [control]);

    useEffect(() => () => {
        if (controlRef.current) api.post(`${root}/control/close`, {}, { headers: { 'X-Chatgpt-Control': controlRef.current } }).catch(() => {});
    }, []);

    const act = async (method, path, payload, success) => {
        setBusy(true); setError(''); setNotice('');
        try {
            await api({ method, url: root + path, data: payload });
            if (success) setNotice(success);
            await refresh();
            return true;
        } catch (e) { setError(errorText(e)); }
        finally { setBusy(false); }
        return false;
    };

    const save = async event => {
        event.preventDefault();
        const url = editing ? `/schedules/${editing}` : '/schedules';
        const saved = await act(editing ? 'put' : 'post', url, { ...form, interval_seconds: Number(form.interval_seconds) }, 'Schedule saved disabled. Start it when ready.');
        if (saved) { setEditing(null); setForm(blank); }
    };

    const edit = row => {
        setEditing(row.id);
        setForm({ name: row.name, chat_url: row.chat_url, message: row.message, interval_seconds: row.interval_seconds });
        window.scrollTo({ top: 0, behavior: 'smooth' });
    };

    const open = async () => {
        setBusy(true); setError('');
        try {
            const response = await api.post(`${root}/control/open`);
            setControl(response.data.control_token); setFrame(null);
            setNotice('Manual control open. Scheduled sends are paused.');
            await refresh();
        } catch (e) { setError(errorText(e)); }
        finally { setBusy(false); }
    };

    const close = async () => {
        if (!control) return;
        try {
            await api.post(`${root}/control/close`, {}, { headers: { 'X-Chatgpt-Control': control } });
            setControl(null); setFrame(null); setInput(''); await refresh();
        } catch (e) { setError(errorText(e)); }
    };

    const panel = useCallback(async (path, payload = {}) => {
        if (!control) return null;
        try {
            const response = await api.post(`${root}/control/${path}`, payload, { headers: { 'X-Chatgpt-Control': control } });
            return response.data;
        } catch (e) {
            setError(errorText(e));
            if ([403, 409].includes(e?.response?.status)) {
                if (e?.response?.status === 409) {
                    await api.post(`${root}/control/close`, {}, { headers: { 'X-Chatgpt-Control': control } }).catch(() => {});
                }
                setControl(null); setFrame(null);
            }
            return null;
        }
    }, [control]);

    useEffect(() => {
        if (!control) return undefined;
        let live = true;
        const read = async () => { const result = await panel('frame'); if (live && result?.image) setFrame(result); };
        read();
        const timer = setInterval(read, 2000);
        return () => { live = false; clearInterval(timer); };
    }, [control, panel]);

    const sendInput = async () => {
        if (!input) return;
        await panel('input', { type: 'text', text: input });
        setInput('');
    };

    const clickFrame = event => {
        const rect = event.currentTarget.getBoundingClientRect();
        const x = Math.round((event.clientX - rect.left) * 1280 / rect.width);
        const y = Math.round((event.clientY - rect.top) * 800 / rect.height);
        panel('input', { type: 'click', x, y });
    };

    const reconcile = (row, outcome) => {
        if (!window.confirm(`I inspected ${row.name} in the private browser and confirmed this run was ${outcome === 'sent' ? 'sent' : 'not sent'}. Continue?`)) return;
        act('post', `/schedules/${row.id}/reconcile`, { outcome }, 'Uncertain run reconciled.');
    };

    return <main className="container-fluid py-4" style={{ maxWidth: 1500 }}>
        <div className="d-flex flex-wrap justify-content-between align-items-start gap-3 mb-3">
            <div><h1 className="h3">ChatGPT conversation schedules</h1>
                <p className="text-body-secondary mb-0">Private browser account for this StoX admin only. Each conversation has its own message and interval.</p></div>
            <button className="btn btn-outline-danger" type="button" disabled={busy || !data?.schedules?.length}
                onClick={() => act('post', '/stop-all', {}, 'All schedules stopped; queued manual runs cleared.')}>Stop all</button>
        </div>
        {error && <div role="alert" className="alert alert-danger">{error}</div>}
        {notice && <div role="status" className="alert alert-info">{notice}</div>}
        {!data ? <p>Loading schedules…</p> : <>
            <section className="card mb-4"><div className="card-body">
                <h2 className="h5">Private browser and sign-in</h2>
                <p className="mb-2">Status: <strong>{data.browser?.state?.replaceAll('_', ' ') || 'Unknown'}</strong>
                    {data.browser?.page_origin && <> · {data.browser.page_origin}</>}</p>
                {!data.configured && <p className="text-warning-emphasis">Setup required: configure the owner ID, private service token, companion service, and browser profile. See the operations guide.</p>}
                <p className="small text-body-secondary">Open the panel to sign in or complete verification yourself. StoX does not save your ChatGPT password. Browser screenshots and typed text pass through your authenticated admin session; keep this session private. Supported login pages: ChatGPT, OpenAI, Google, Microsoft, Apple. Uploads, downloads, and other login providers are unavailable in this panel.</p>
                {!control ? <button className="btn btn-primary" type="button" disabled={busy || !data.configured} onClick={open}>Open private browser control</button>
                    : <div>
                        <div className="d-flex flex-wrap gap-2 mb-2">
                            <button type="button" className="btn btn-outline-secondary" onClick={close}>Close control</button>
                            <button type="button" className="btn btn-outline-danger" onClick={async () => {
                                if (window.confirm('Reset the private browser profile? This signs out of ChatGPT and deletes its local session.')) {
                                    await panel('reset', { confirm: 'RESET SESSION' }); setFrame(null);
                                }
                            }}>Reset browser session</button>
                        </div>
                        <div className="border rounded overflow-hidden mb-2" style={{ maxWidth: 1280 }}>
                            {frame?.image ? <img src={`data:image/jpeg;base64,${frame.image}`} alt="Private browser view; click to interact" draggable="false"
                                onClick={clickFrame} style={{ display: 'block', width: '100%', cursor: 'crosshair' }} /> : <p className="p-3">Loading browser view…</p>}
                        </div>
                        {frame?.pages?.length > 1 && <div className="mb-2">Window: <select aria-label="Browser window" value={frame.active_page} onChange={e => panel('input', { type: 'page', page: Number(e.target.value) })}>
                            {frame.pages.map((origin, index) => <option key={`${origin}-${index}`} value={index}>{index + 1}: {origin}</option>)}
                        </select></div>}
                        <div className="d-flex flex-wrap gap-2 align-items-center mb-2">
                            <label htmlFor="browser-text">Type into focused browser field</label>
                            <input id="browser-text" className="form-control" style={{ maxWidth: 350 }} type={showInput ? 'text' : 'password'} value={input} autoComplete="off"
                                onChange={e => setInput(e.target.value)} onKeyDown={e => { if (e.key === 'Enter') { e.preventDefault(); sendInput(); } }} />
                            <button type="button" className="btn btn-outline-secondary" onClick={() => setShowInput(!showInput)}>{showInput ? 'Hide' : 'Show'}</button>
                            <button type="button" className="btn btn-primary" onClick={sendInput} disabled={!input}>Type</button>
                        </div>
                        <div className="d-flex flex-wrap gap-2 mb-2">
                            {['Tab', 'Enter', 'Escape', 'Backspace', 'ArrowUp', 'ArrowDown'].map(key => <button type="button" className="btn btn-outline-secondary btn-sm" key={key} onClick={() => panel('input', { type: 'key', key })}>{key}</button>)}
                            <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => panel('input', { type: 'scroll', delta: -500 })}>Scroll up</button>
                            <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => panel('input', { type: 'scroll', delta: 500 })}>Scroll down</button>
                        </div>
                    </div>}
            </div></section>
            <section className="card mb-4"><div className="card-body">
                <h2 className="h5">{editing ? 'Edit schedule' : 'New schedule'}</h2>
                <p className="small text-body-secondary">New and edited schedules are disabled. Minimum interval: 10 minutes. Manual run queues one explicit send at the next scheduler tick.</p>
                <form onSubmit={save}>
                    <div className="row g-3">
                        <div className="col-md-4"><label className="form-label" htmlFor="schedule-name">Name</label><input id="schedule-name" className="form-control" required maxLength="100" value={form.name} onChange={e => setForm({ ...form, name: e.target.value })} /></div>
                        <div className="col-md-6"><label className="form-label" htmlFor="chat-url">Conversation URL</label><input id="chat-url" className="form-control" required type="url" pattern="https://chatgpt[.]com/c/[A-Za-z0-9-]{8,80}" placeholder="https://chatgpt.com/c/…" value={form.chat_url} onChange={e => setForm({ ...form, chat_url: e.target.value })} /></div>
                        <div className="col-md-2"><label className="form-label" htmlFor="interval">Interval (minutes)</label><input id="interval" className="form-control" required type="number" min="10" max="10080" value={Number(form.interval_seconds) / 60} onChange={e => setForm({ ...form, interval_seconds: Number(e.target.value) * 60 })} /></div>
                        <div className="col-12"><label className="form-label" htmlFor="schedule-message">Message to send</label><textarea id="schedule-message" className="form-control" required rows="4" maxLength="10000" value={form.message} onChange={e => setForm({ ...form, message: e.target.value })} /></div>
                    </div>
                    <div className="d-flex gap-2 mt-3"><button type="submit" className="btn btn-primary" disabled={busy}>Save disabled schedule</button>
                        {editing && <button type="button" className="btn btn-outline-secondary" onClick={() => { setEditing(null); setForm(blank); }}>Cancel edit</button>}</div>
                </form>
            </div></section>
            <section className="card mb-4"><div className="card-body">
                <h2 className="h5">Schedules</h2>
                {!data.schedules.length ? <p>No schedules yet. Add one above; it will remain disabled until you start it.</p> :
                    <div className="table-responsive"><table className="table align-middle"><thead><tr><th>Name / conversation</th><th>Interval</th><th>State</th><th>Last / next</th><th>Actions</th></tr></thead><tbody>
                        {data.schedules.map(row => <tr key={row.id}><td><strong>{row.name}</strong><br /><a href={row.chat_url} target="_blank" rel="noopener noreferrer">{row.chat_url}</a></td>
                            <td>{row.interval_seconds / 60} min</td><td>{row.uncertain ? 'Uncertain: review required' : row.manual_due ? 'Manual run queued' : row.enabled ? 'Running' : 'Stopped'}
                                {row.last_status && <><br /><small>Last: {row.last_status}</small></>}{row.last_error && <><br /><small className="text-danger">{row.last_error}</small></>}</td>
                            <td>Last: {when(row.last_run_at)}<br />Next: {when(row.next_run_at)}</td>
                            <td><div className="d-flex flex-wrap gap-1">
                                <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => edit(row)}>Edit</button>
                                {control && <button type="button" className="btn btn-outline-secondary btn-sm" onClick={() => panel('input', { type: 'conversation', schedule_id: row.id })}>Open in private browser</button>}
                                {row.enabled ? <button type="button" className="btn btn-warning btn-sm" disabled={busy} onClick={() => act('post', `/schedules/${row.id}/stop`, {}, 'Schedule stopped.')}>Stop</button>
                                    : <button type="button" className="btn btn-success btn-sm" disabled={busy || control || data.browser?.manual_control || data.schedules.some(item => item.uncertain) || data.browser?.state !== 'signed_in'} onClick={() => act('post', `/schedules/${row.id}/start`, {}, 'Schedule started; first send after interval.')}>Start</button>}
                                <button type="button" className="btn btn-outline-primary btn-sm" disabled={busy || control || data.browser?.manual_control || data.schedules.some(item => item.uncertain) || row.manual_due || data.browser?.state !== 'signed_in'} onClick={() => act('post', `/schedules/${row.id}/run`, {}, 'Manual send queued for next scheduler tick.')}>Run once</button>
                                <button type="button" className="btn btn-outline-danger btn-sm" disabled={busy || row.uncertain} onClick={() => {
                                    if (window.confirm(`Delete ${row.name} and its history?`)) act('delete', `/schedules/${row.id}`, {}, 'Schedule deleted.');
                                }}>Delete</button>
                                {row.uncertain && <><button type="button" className="btn btn-outline-warning btn-sm" onClick={() => reconcile(row, 'sent')}>Confirm sent</button>
                                    <button type="button" className="btn btn-outline-warning btn-sm" onClick={() => reconcile(row, 'not_sent')}>Confirm not sent</button></>}
                            </div></td></tr>)}
                    </tbody></table></div>}
            </div></section>
            <section className="card"><div className="card-body"><h2 className="h5">Recent run history</h2>
                {!data.history.length ? <p>No runs yet.</p> : <div className="table-responsive"><table className="table table-sm"><thead><tr><th>Started</th><th>Schedule</th><th>Trigger</th><th>Status</th><th>Detail</th></tr></thead><tbody>
                    {data.history.map(run => <tr key={run.id}><td>{when(run.started_at)}</td><td>{data.schedules.find(row => row.id === run.schedule_id)?.name || `Deleted #${run.schedule_id}`}</td><td>{run.trigger}</td><td>{run.status}</td><td>{run.detail || '—'}</td></tr>)}
                </tbody></table></div>}
            </div></section>
        </>}
    </main>;
}
