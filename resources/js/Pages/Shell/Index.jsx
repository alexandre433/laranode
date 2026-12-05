import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head } from '@inertiajs/react';
import { useCallback, useEffect, useRef, useState } from 'react';
import { Terminal } from '@xterm/xterm';
import { FitAddon } from '@xterm/addon-fit';
import '@xterm/xterm/css/xterm.css';
import { TbTerminal2 } from 'react-icons/tb';
import { b64ToBytes, csrfHeaders } from './shellClient';

const card = 'shadow-md rounded-lg bg-white dark:bg-gray-950 p-6 text-gray-700 dark:text-gray-300';

export default function Index({ nodes, idleSeconds, reauthSeconds, recent }) {
    const nodeKeys = Object.keys(nodes || {});
    const [node, setNode] = useState(nodeKeys[0] || '');
    const [password, setPassword] = useState('');
    const [state, setState] = useState('idle'); // idle | opening | open | ended
    const [message, setMessage] = useState('');
    const termEl = useRef(null);
    const term = useRef(null);
    const session = useRef(null);
    const stop = useRef(false);

    useEffect(() => () => { stop.current = true; term.current?.dispose(); }, []);

    const end = useCallback((text) => {
        setState('ended');
        setMessage(text);
    }, []);

    const poll = useCallback(async (id) => {
        let offset = 0;
        while (!stop.current && session.current === id) {
            try {
                const r = await fetch(route('shell.output', { session: id }) + '?offset=' + offset, { headers: csrfHeaders(), credentials: 'same-origin' });
                if (!r.ok) { end('Connection lost.'); return; }
                const j = await r.json();
                if (j.data) term.current?.write(b64ToBytes(j.data));
                offset = j.offset;
                if (j.done) { end('Session ended: ' + j.done); return; }
            } catch (e) {
                await new Promise((res) => setTimeout(res, 1000));
            }
        }
    }, [end]);

    const open = async (e) => {
        e.preventDefault();
        setState('opening'); setMessage('');
        const h = { ...csrfHeaders(), 'Content-Type': 'application/json' };
        const re = await fetch(route('shell.reauth'), { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ password }) });
        setPassword('');
        if (!re.ok) { setState('idle'); setMessage('Wrong password.'); return; }
        const r = await fetch(route('shell.open'), { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ node }) });
        const j = await r.json().catch(() => ({}));
        if (!r.ok) { setState('idle'); setMessage(j.message || 'Could not open shell.'); return; }

        term.current?.dispose();
        const t = new Terminal({ cursorBlink: true, convertEol: false, fontSize: 14, theme: { background: '#0b0f19' } });
        const fit = new FitAddon();
        t.loadAddon(fit);
        t.open(termEl.current);
        fit.fit();
        term.current = t;
        session.current = j.id;
        stop.current = false;
        let inputChain = Promise.resolve();
        t.onData((data) => {
            // serialized: concurrent POSTs could reorder keystrokes (a typed sudo password)
            inputChain = inputChain.then(() => fetch(route('shell.input', { session: j.id }), { method: 'POST', headers: h, credentials: 'same-origin', body: JSON.stringify({ data }) })).catch(() => {});
        });
        setState('open');
        t.focus();
        poll(j.id);
    };

    const close = async () => {
        const id = session.current;
        session.current = null;
        if (id) await fetch(route('shell.close', { session: id }), { method: 'DELETE', headers: csrfHeaders(), credentials: 'same-origin' });
        end('Session closed.');
    };

    return (
        <AuthenticatedLayout>
            <Head title="Shell" />
            <div className="max-w-6xl mx-auto py-6 px-4 space-y-4">
                <div className={card}>
                    <h1 className="text-xl font-semibold flex items-center gap-2"><TbTerminal2 /> Shell</h1>
                    <p className="text-sm mt-2">
                        Non-root login on the chosen machine. Root steps ask for the sudo password in the terminal, every time.
                        Opening a shell needs your panel password. Idle for {Math.round(idleSeconds / 60)} min closes it. Every session is logged (who, machine, start, end).
                    </p>
                    {nodeKeys.length === 0 ? (
                        <p className="mt-4 text-amber-700 dark:text-amber-300" data-testid="no-nodes">No machine is configured for the shell.</p>
                    ) : (
                        <form onSubmit={open} className="mt-4 flex flex-wrap gap-3 items-end">
                            <label className="text-sm">Machine
                                <select value={node} onChange={(e) => setNode(e.target.value)} disabled={state === 'open' || state === 'opening'} className="block mt-1 rounded border-gray-300 dark:bg-gray-900" data-testid="node">
                                    {nodeKeys.map((k) => <option key={k} value={k}>{nodes[k]}</option>)}
                                </select>
                            </label>
                            <label className="text-sm">Your panel password (valid {reauthSeconds}s)
                                <input type="password" autoComplete="current-password" value={password} onChange={(e) => setPassword(e.target.value)} required disabled={state === 'open' || state === 'opening'} className="block mt-1 rounded border-gray-300 dark:bg-gray-900" data-testid="password" />
                            </label>
                            <button type="submit" disabled={state === 'open' || state === 'opening'} className="px-4 py-2 rounded bg-indigo-700 text-white disabled:opacity-50" data-testid="open">Open shell</button>
                            {state === 'open' && <button type="button" onClick={close} className="px-4 py-2 rounded bg-red-700 text-white" data-testid="close">Close</button>}
                        </form>
                    )}
                    {message && <p className="mt-3 text-sm" data-testid="msg">{message}</p>}
                </div>
                <div className={card} style={{ display: state === 'idle' ? 'none' : 'block' }}>
                    <div ref={termEl} style={{ height: 420 }} data-testid="term" />
                </div>
                <div className={card}>
                    <h2 className="font-semibold mb-2">Recent sessions</h2>
                    <table className="w-full text-sm" data-testid="recent">
                        <thead><tr className="text-left"><th>Who</th><th>Machine</th><th>Start</th><th>End</th><th>Why</th></tr></thead>
                        <tbody>
                            {(recent || []).map((s, i) => (
                                <tr key={i}><td>{s.user}</td><td>{s.node}</td><td>{s.started_at}</td><td>{s.ended_at || 'open'}</td><td>{s.end_reason}</td></tr>
                            ))}
                        </tbody>
                    </table>
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
