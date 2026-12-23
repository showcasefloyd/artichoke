import React from 'react';
import { render, screen, fireEvent, waitFor } from '@testing-library/react';
import '@testing-library/jest-dom';
import LegacyNumbers from '../LegacyNumbers';

const series = (extra = {}) => ({
    id: 7, name: 'Robo Cat', volume: 3, publisher: 'Marvel Comics', owned: 4, firstOwned: 5, lastOwned: 10,
    status: 'todo', start: null, suggestedStart: null, ...extra,
});

let list: object[];
let saved: { url: string; body: any }[];

beforeEach(() => {
    saved = [];
    jest.spyOn(global, 'fetch').mockImplementation((url, init) => {
        if (init?.method === 'PUT') {
            saved.push({ url: String(url), body: JSON.parse(String(init.body)) });
            return Promise.resolve({ ok: true, json: () => Promise.resolve({ saved: true }) } as Response);
        }
        return Promise.resolve({ ok: true, json: () => Promise.resolve({ series: list }) } as Response);
    });
});

afterEach(() => jest.restoreAllMocks());

const input = () => screen.findByLabelText('Legacy number of Robo Cat Vol. 3 #1');

describe('LegacyNumbers', () => {
    it('shows an example while typing and saves the starting number', async () => {
        list = [series()];
        render(<LegacyNumbers />);
        const field = await input();
        expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();

        fireEvent.change(field, { target: { value: '416' } });
        expect(screen.getByText('#10 = legacy #425')).toBeInTheDocument();
        fireEvent.click(screen.getByRole('button', { name: 'Save' }));
        await waitFor(() => expect(saved).toEqual([{ url: '/legacy/7', body: { start: 416 } }]));
    });

    it('does not save something that is not a number', async () => {
        list = [series()];
        render(<LegacyNumbers />);
        fireEvent.change(await input(), { target: { value: '4x' } });
        expect(screen.getByRole('button', { name: 'Save' })).toBeDisabled();
    });

    it('fills in the number worked out from CLZ but waits for Save', async () => {
        list = [series({ suggestedStart: 416 })];
        render(<LegacyNumbers />);
        expect(await input()).toHaveValue('416');
        expect(screen.getByText('Worked out from CLZ')).toBeInTheDocument();
        expect(saved).toEqual([]);
        expect(screen.getByRole('button', { name: 'Save' })).toBeEnabled();
    });

    it('marks a series as having none', async () => {
        list = [series()];
        render(<LegacyNumbers />);
        fireEvent.click(await screen.findByRole('button', { name: 'Has none' }));
        await waitFor(() => expect(saved).toEqual([{ url: '/legacy/7', body: { start: null } }]));
    });

    it('hides finished series until asked, and can clear one', async () => {
        list = [series({ status: 'set', start: 416 })];
        render(<LegacyNumbers />);
        expect(await screen.findByText('Nothing left to do.')).toBeInTheDocument();
        expect(screen.getByText(/1 of 1 done/)).toBeInTheDocument();

        fireEvent.click(screen.getByLabelText('Show finished series too'));
        fireEvent.click(await screen.findByRole('button', { name: 'Clear' }));
        await waitFor(() => expect(saved).toEqual([{ url: '/legacy/7', body: { clear: true } }]));
    });
});
