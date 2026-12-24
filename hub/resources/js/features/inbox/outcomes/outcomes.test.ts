import { describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import { DEFAULT_FILTERS } from '../ConversationListPane';
import { listQuery } from '../api';
import { lacksOutcome, outcomeOf, statFilters, statRows } from './outcomes';
import type { CloseSettings, OutcomeStats } from './types';

/* Cerrar con un resultado (0.88.0, docs/diseno/equipo-en-orden.md §4): la lógica pura. */

const stats: OutcomeStats = {
    from: '2026-11-25',
    to: '2026-12-24',
    since: null,
    total: 20,
    outcomes: [
        { key: 'sold', name: 'Vendido', color: 'green', archived: false },
        { key: 'quoted', name: 'Cotizado', color: 'blue', archived: false },
        { key: 'resolved', name: 'Resuelto', color: 'purple', archived: false },
        { key: 'expensive', name: 'Muy caro', color: 'orange', archived: true },
    ],
    people: [
        { id: 'usr_1', name: 'Laura Gómez' },
        { id: 'usr_2', name: null },
        { id: 'ai', name: null },
    ],
    channels: ['whatsapp', 'web'],
    cells: [
        { outcome: 'quoted', by: 'usr_1', channel: 'whatsapp', chats: 6 },
        { outcome: 'quoted', by: 'usr_1', channel: 'web', chats: 2 },
        { outcome: 'sold', by: 'usr_1', channel: 'whatsapp', chats: 4 },
        { outcome: null, by: 'usr_2', channel: 'whatsapp', chats: 3 },
        { outcome: 'expensive', by: 'ai', channel: 'web', chats: 5 },
    ],
};

describe('«Cómo terminaron los chats»', () => {
    it('todos juntos, en el orden de la lista y con los que no lo dicen al final', () => {
        expect(statRows(stats, 'all')).toEqual([
            {
                id: '',
                chats: 20,
                bars: [
                    { outcome: 'sold', chats: 4, share: 0.2 },
                    { outcome: 'quoted', chats: 8, share: 0.4 },
                    { outcome: 'expensive', chats: 5, share: 0.25 },
                    { outcome: null, chats: 3, share: 0.15 },
                ],
            },
        ]);
    });

    it('por persona y por canal suman lo mismo que el total', () => {
        for (const by of ['people', 'channels'] as const) expect(statRows(stats, by).reduce((n, r) => n + r.chats, 0)).toBe(stats.total);
        expect(statRows(stats, 'people').map((r) => [r.id, r.bars.map((b) => b.chats)])).toEqual([
            ['usr_1', [4, 8]],
            ['usr_2', [3]],
            ['ai', [5]],
        ]);
        expect(statRows(stats, 'channels').map((r) => [r.id, r.chats])).toEqual([
            ['whatsapp', 13],
            ['web', 7],
        ]);
    });

    it('cada cifra abre la lista con esos mismos chats', () => {
        const open = (...args: Parameters<typeof statFilters>) => listQuery({ ...DEFAULT_FILTERS, ...statFilters(...args) });
        const days = 'closed_from=2026-11-25&closed_to=2026-12-24';
        expect(open(stats, 'all', '', 'quoted')).toBe(`?status=all&outcome=quoted&${days}`);
        expect(open(stats, 'all', '', null)).toBe(`?status=all&outcome=none&${days}`);
        expect(open(stats, 'people', 'usr_1', 'sold')).toBe(`?status=all&outcome=sold&closed_by=usr_1&${days}`);
        expect(open(stats, 'people', 'ai')).toBe(`?status=all&closed_by=ai&${days}`);
        expect(open(stats, 'channels', 'web', 'quoted')).toBe(`?status=all&channel=web&outcome=quoted&${days}`);
        // Con qué nombrarlos encima de la lista.
        expect(statFilters(stats, 'people', 'usr_1', 'sold')).toMatchObject({ outcomeName: 'Vendido', closedByName: 'Laura Gómez' });
        expect(statFilters(stats, 'people', 'usr_2')).not.toHaveProperty('closedByName');
    });
});

describe('los resultados', () => {
    const close: CloseSettings = { mode: 'ask', outcomes: [{ key: 'sold', name: 'Vendido', color: 'green' }], archived: [{ key: 'expensive', name: 'Muy caro', color: 'orange' }] };

    it('se encuentran por su clave, también uno archivado', () => {
        expect(outcomeOf(close, 'expensive')?.name).toBe('Muy caro');
        expect(outcomeOf(close, 'otro')).toBeNull();
        expect(outcomeOf(undefined, 'sold')).toBeNull();
    });

    it('solo falta decir cómo terminó si el hub lo dice de ese campo', () => {
        expect(lacksOutcome(new ApiError(422, 'validation', 'Elige…', { outcome: 'Elige…' }))).toBe(true);
        expect(lacksOutcome(new ApiError(422, 'validation', 'Otra', { status: 'Otra' }))).toBe(false);
        expect(lacksOutcome(new ApiError(403, 'forbidden', 'No'))).toBe(false);
        expect(lacksOutcome(new Error('sin red'))).toBe(false);
    });
});
