import React, { useState } from 'react';

interface ImportReport {
    counts: {
        copies: number;
        comics: number;
        series: number;
        added: number;
        changed: number;
        removed: number;
        restored: number;
        unchanged: number;
    };
    samples: { added: string[]; changed: string[]; removed: string[]; restored: string[] };
    possibleDuplicates: string[][];
    skipped: { row: number; reason: string }[];
    largeRemoval: boolean;
}

interface Props {
    onImported: () => void;
}

const changes: { key: keyof ImportReport['samples']; label: string }[] = [
    { key: 'added', label: 'New' },
    { key: 'changed', label: 'Changed' },
    { key: 'removed', label: 'Removed' },
    { key: 'restored', label: 'Back again' },
];

function send(url: string, body: object): Promise<ImportReport> {
    return fetch(url, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify(body),
    }).then(async res => {
        const data = await res.json().catch(() => ({}));
        if (!res.ok || data.error) throw new Error(data.error ?? `Import failed (${res.status})`);
        return data;
    });
}

const ClzImport: React.FC<Props> = ({ onImported }) => {
    const [csv, setCsv] = useState('');
    const [report, setReport] = useState<ImportReport | null>(null);
    const [allowLargeRemoval, setAllowLargeRemoval] = useState(false);
    const [busy, setBusy] = useState(false);
    const [done, setDone] = useState(false);
    const [error, setError] = useState('');

    const run = (request: Promise<ImportReport>, onSuccess: (data: ImportReport) => void) => {
        setBusy(true);
        setError('');
        request
            .then(onSuccess)
            .catch(e => setError(String(e.message ?? e)))
            .then(() => setBusy(false));
    };

    const handleFile = (file: File | undefined) => {
        setCsv('');
        setReport(null);
        setDone(false);
        setAllowLargeRemoval(false);
        setError('');
        if (!file) return;
        run(
            file.text().then(text => {
                setCsv(text);
                return send('/import/clz/preview', { csv: text });
            }),
            setReport,
        );
    };

    const handleImport = () => {
        run(send('/import/clz', { csv, allowLargeRemoval }), data => {
            setReport(data);
            setDone(true);
            onImported();
        });
    };

    const nothingToDo = report !== null && changes.every(({ key }) => report.counts[key] === 0);

    return (
        <div>
            <h4>Import from CLZ</h4>
            <p>
                Choose a CSV export from CLZ Comics. You will see what would change before anything is saved.
                CLZ always wins, but your own comments and prices are kept.
            </p>
            <label className="form-label" htmlFor="clz-file">CLZ export file</label>
            <input
                id="clz-file"
                type="file"
                accept=".csv"
                className="form-control mb-3"
                disabled={busy}
                onChange={e => handleFile(e.target.files?.[0])}
            />

            {busy && <p role="status">Working…</p>}
            {error && <div className="alert alert-danger" role="alert">{error}</div>}

            {report && (
                <>
                    {done && <div className="alert alert-success" role="status">Import finished.</div>}
                    <p>
                        {report.counts.comics} comics ({report.counts.copies} copies) in {report.counts.series} series.{' '}
                        {report.counts.unchanged} unchanged.
                    </p>
                    {changes.filter(({ key }) => report.counts[key] > 0).map(({ key, label }) => (
                        <details key={key} className="mb-2">
                            <summary>{label}: {report.counts[key]}</summary>
                            <ul className="mb-0">
                                {report.samples[key].map((item, index) => <li key={index}>{item}</li>)}
                            </ul>
                            {report.counts[key] > report.samples[key].length && (
                                <p className="text-muted">…and {report.counts[key] - report.samples[key].length} more</p>
                            )}
                        </details>
                    ))}
                    {report.possibleDuplicates.length > 0 && (
                        <details className="mb-2">
                            <summary>Possible duplicates to check in CLZ: {report.possibleDuplicates.length}</summary>
                            <ul className="mb-0">
                                {report.possibleDuplicates.map((labels, index) => <li key={index}>{labels.join(' and ')}</li>)}
                            </ul>
                        </details>
                    )}
                    {report.skipped.length > 0 && (
                        <details className="mb-2">
                            <summary>Rows skipped: {report.skipped.length}</summary>
                            <ul className="mb-0">
                                {report.skipped.map(item => <li key={item.row}>Row {item.row}: {item.reason}</li>)}
                            </ul>
                        </details>
                    )}

                    {!done && report.largeRemoval && (
                        <div className="alert alert-warning">
                            <p>This would remove {report.counts.removed} comics. Is this your full collection?</p>
                            <label>
                                <input
                                    type="checkbox"
                                    className="me-2"
                                    checked={allowLargeRemoval}
                                    onChange={e => setAllowLargeRemoval(e.target.checked)}
                                />
                                Yes, remove them
                            </label>
                        </div>
                    )}
                    {!done && nothingToDo && <p>Everything already matches CLZ.</p>}
                    {!done && (
                        <button
                            className="btn btn-primary"
                            onClick={handleImport}
                            disabled={busy || (report.largeRemoval && !allowLargeRemoval)}
                        >
                            Import
                        </button>
                    )}
                </>
            )}
        </div>
    );
};

export default ClzImport;
