import React, { useEffect, useState } from 'react';

interface LegacySeries {
    id: number;
    name: string;
    volume: number;
    publisher: string;
    owned: number;
    firstOwned: number | null;
    lastOwned: number | null;
    status: 'todo' | 'set' | 'none';
    start: number | null;
    suggestedStart: number | null;
}

type Change = { start: number | null } | { clear: true };

function request(url: string, init?: RequestInit) {
    return fetch(url, init).then(async res => {
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.error) throw new Error(data.error ?? `Request failed (${res.status})`);
        return data;
    });
}

const LegacyRow: React.FC<{ series: LegacySeries; onSave: (id: number, change: Change) => void }> = ({ series, onSave }) => {
    const [value, setValue] = useState(String(series.start ?? series.suggestedStart ?? ''));
    const label = `${series.name} Vol. ${series.volume}`;
    const start = /^[1-9]\d{0,4}$/.test(value.trim()) ? Number(value) : null;
    const example = series.lastOwned !== null && series.lastOwned > 0 ? series.lastOwned : 1;

    return (
        <tr>
            <td>
                {label}
                <div className="small text-muted">
                    You own {series.owned}
                    {series.firstOwned !== null && `, #${series.firstOwned} to #${series.lastOwned}`}
                </div>
            </td>
            <td>
                <input
                    className="form-control form-control-sm"
                    inputMode="numeric"
                    aria-label={`Legacy number of ${label} #1`}
                    value={value}
                    onChange={e => setValue(e.target.value)}
                />
                {series.status === 'todo' && series.suggestedStart !== null && (
                    <div className="small text-muted">Worked out from CLZ</div>
                )}
            </td>
            <td className="small">{start !== null && `#${example} = legacy #${start + example - 1}`}</td>
            <td>{{ todo: 'To do', set: 'Set', none: 'No legacy number' }[series.status]}</td>
            <td className="text-nowrap">
                <button
                    className="btn btn-primary btn-sm me-1"
                    disabled={start === null || start === series.start}
                    onClick={() => onSave(series.id, { start })}
                >
                    Save
                </button>
                {series.status === 'todo' ? (
                    <button className="btn btn-outline-secondary btn-sm" onClick={() => onSave(series.id, { start: null })}>Has none</button>
                ) : (
                    <button className="btn btn-outline-secondary btn-sm" onClick={() => onSave(series.id, { clear: true })}>Clear</button>
                )}
            </td>
        </tr>
    );
};

const LegacyNumbers: React.FC = () => {
    const [list, setList] = useState<LegacySeries[] | null>(null);
    const [showAll, setShowAll] = useState(false);
    const [error, setError] = useState('');

    const load = () => request('/legacy')
        .then(data => setList(data.series))
        .catch(e => setError(String(e.message ?? e)));

    useEffect(() => { load(); }, []);

    const handleSave = (id: number, change: Change) => {
        setError('');
        request(`/legacy/${id}`, {
            method: 'PUT',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(change),
        })
            .then(load)
            .catch(e => setError(String(e.message ?? e)));
    };

    const todo = list?.filter(series => series.status === 'todo') ?? [];
    const rows = showAll ? list ?? [] : todo;

    return (
        <div>
            <h4>Legacy numbers</h4>
            <p>
                For each series, enter the legacy number of its #1. The rest are counted from there.
                These are your Marvel and DC series from volume 2 on.
            </p>
            {error && <div className="alert alert-danger" role="alert">{error}</div>}
            {!list && !error && <p role="status">Loading…</p>}
            {list && (
                <>
                    <p>
                        {list.length - todo.length} of {list.length} done.{' '}
                        <label>
                            <input type="checkbox" className="me-1" checked={showAll} onChange={e => setShowAll(e.target.checked)} />
                            Show finished series too
                        </label>
                    </p>
                    {rows.length === 0 ? (
                        <p>Nothing left to do.</p>
                    ) : (
                        <table className="table align-middle">
                            <thead>
                                <tr>
                                    <th>Series</th>
                                    <th>#1 is legacy #</th>
                                    <th>Check</th>
                                    <th>Status</th>
                                    <th><span className="visually-hidden">Actions</span></th>
                                </tr>
                            </thead>
                            <tbody>
                                {rows.map(series => (
                                    <LegacyRow key={`${series.id}-${series.status}-${series.start}`} series={series} onSave={handleSave} />
                                ))}
                            </tbody>
                        </table>
                    )}
                </>
            )}
        </div>
    );
};

export default LegacyNumbers;
