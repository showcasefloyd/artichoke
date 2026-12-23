import React from 'react';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import '@testing-library/jest-dom';
import ClzImport from '../ClzImport';

const report = (counts = {}, extra = {}) => ({
    counts: { copies: 3, comics: 2, series: 1, added: 0, changed: 0, removed: 0, restored: 0, unchanged: 0, ...counts },
    samples: { added: ['Robo Cat #1'], changed: [], removed: [], restored: [] },
    possibleDuplicates: [],
    skipped: [],
    largeRemoval: false,
    ...extra,
});

let replies: object[];
let sent: { url: string; body: any }[];

beforeEach(() => {
    sent = [];
    jest.spyOn(global, 'fetch').mockImplementation((url, init) => {
        sent.push({ url: String(url), body: JSON.parse(String(init?.body)) });
        return Promise.resolve({ ok: true, json: () => Promise.resolve(replies.shift()) } as Response);
    });
});

afterEach(() => jest.restoreAllMocks());

const chooseFile = () => {
    const file = Object.assign(new File(['x'], 'export.csv'), { text: () => Promise.resolve('the csv') });
    fireEvent.change(screen.getByLabelText('CLZ export file'), { target: { files: [file] } });
};
const importButton = () => screen.findByRole('button', { name: 'Import' });

describe('ClzImport', () => {
    it('previews first and imports only when asked', async () => {
        replies = [report({ added: 2 }), report({ added: 2 })];
        const onImported = jest.fn();
        render(<ClzImport onImported={onImported} />);
        chooseFile();

        const button = await importButton();
        expect(screen.getByText('New: 2')).toBeInTheDocument();
        expect(sent).toEqual([{ url: '/import/clz/preview', body: { csv: 'the csv' } }]);
        expect(onImported).not.toHaveBeenCalled();

        await waitFor(() => expect(button).toBeEnabled());
        fireEvent.click(button);
        expect(await screen.findByText('Import finished.')).toBeInTheDocument();
        expect(sent[1]).toEqual({ url: '/import/clz', body: { csv: 'the csv', allowLargeRemoval: false } });
        expect(onImported).toHaveBeenCalledTimes(1);
        expect(screen.queryByRole('button', { name: 'Import' })).not.toBeInTheDocument();
    });

    it('asks before a large removal', async () => {
        replies = [report({ removed: 40 }, { largeRemoval: true })];
        render(<ClzImport onImported={jest.fn()} />);
        chooseFile();

        const button = await importButton();
        expect(button).toBeDisabled();
        fireEvent.click(await screen.findByLabelText('Yes, remove them'));
        await waitFor(() => expect(button).toBeEnabled());
    });

    it('shows why a file was refused', async () => {
        replies = [{ error: 'This does not look like a CLZ export.' }];
        render(<ClzImport onImported={jest.fn()} />);
        chooseFile();

        expect(await screen.findByRole('alert')).toHaveTextContent('This does not look like a CLZ export.');
        expect(screen.queryByRole('button', { name: 'Import' })).not.toBeInTheDocument();
    });
});
