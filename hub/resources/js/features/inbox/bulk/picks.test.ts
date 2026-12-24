import { describe, expect, it } from 'vitest';
import type { ConversationSummary } from '../types';
import { canPickMore, chosenRows, hiddenPicks, isFull, MAX_PICKS, NO_PICKS, pickRows, type Picks, picksBody, pickThrough, togglePick } from './picks';

const row = (id: string, owner: string | null = null) => ({ id, assignee: owner === null ? null : { id: owner, name: owner }, labels: [] }) as unknown as ConversationSummary;
const many = (n: number) => Array.from({ length: n }, (_, i) => row(`c${i}`));
const ids = (p: Picks) => [...p.chats.keys()];

describe('los chats elegidos', () => {
    it('se elige y se suelta uno, y el último que se tocó queda de referencia', () => {
        const one = togglePick(NO_PICKS, row('a'));
        expect(ids(one)).toEqual(['a']);
        const two = togglePick(one, row('b'));
        expect(ids(two)).toEqual(['a', 'b']);
        const back = togglePick(two, row('a'));
        expect(ids(back)).toEqual(['b']);
        expect(back.anchor).toBe('a');
        expect(ids(NO_PICKS)).toEqual([]);
    });

    it('con Mayús se elige el tramo, hacia abajo o hacia arriba, sin soltar los de antes', () => {
        const rows = many(8);
        const start = togglePick(togglePick(NO_PICKS, row('c7')), row('c2'));
        const down = pickThrough(start, rows, 'c4');
        expect(ids(down)).toEqual(['c7', 'c2', 'c3', 'c4']);
        expect(ids(pickThrough(down, rows, 'c0'))).toEqual(['c7', 'c2', 'c3', 'c4', 'c1', 'c0']);
    });

    it('sin referencia, o si ya no se ve en la lista, Mayús elige ese chat', () => {
        const rows = many(4);
        expect(ids(pickThrough(NO_PICKS, rows, 'c2'))).toEqual(['c2']);
        expect(ids(pickThrough(togglePick(NO_PICKS, row('otro')), rows, 'c2'))).toEqual(['otro', 'c2']);
        expect(pickThrough(NO_PICKS, rows, 'nada')).toBe(NO_PICKS);
    });

    it('hasta 50: el siguiente no entra, y en un tramo entran los más cercanos a donde se empezó', () => {
        const rows = many(60);
        const all = pickRows(NO_PICKS, rows);
        expect(ids(all)).toEqual(rows.slice(0, MAX_PICKS).map((r) => r.id));
        expect(isFull(all)).toBe(true);
        expect(ids(togglePick(all, row('c55')))).toHaveLength(MAX_PICKS);
        const up = pickThrough(togglePick(NO_PICKS, row('c59')), rows, 'c0');
        expect(ids(up)).toHaveLength(MAX_PICKS);
        expect(ids(up)).toContain('c10');
        expect(ids(up)).not.toContain('c9');
    });

    it('un chat que cambió de dueño después de elegirlo va con quien lo tenía al elegirlo, y se ve como está ahora', () => {
        const picks = togglePick(togglePick(NO_PICKS, row('a')), row('b', 'usr_laura'));
        const now = [row('a', 'usr_mateo')];
        expect(picksBody(picks)).toEqual({ conversations: ['a', 'b'], seen: { a: null, b: 'usr_laura' } });
        expect(chosenRows(picks, now).map((r) => r.assignee?.id ?? null)).toEqual(['usr_mateo', 'usr_laura']);
        expect(hiddenPicks(picks, now)).toBe(1);
        // «Elegir todos» no cambia cómo se vio el que ya estaba.
        expect(picksBody(pickRows(picks, now)).seen.a).toBeNull();
    });

    it('el que lleva otra persona, donde solo la nombraron, no se elige de ninguna forma', () => {
        const named = { ...row('b', 'usr_laura'), mention: { note: 'cnn_1', by: 'Laura', at: '2026-12-24T15:00:00Z', seen: true, guest: true, until: '2027-01-23T15:00:00Z' } } as ConversationSummary;
        const rows = [row('a'), named, row('c')];
        expect(ids(togglePick(NO_PICKS, named))).toEqual([]);
        expect(ids(pickThrough(togglePick(NO_PICKS, row('a')), rows, 'c'))).toEqual(['a', 'c']);
        expect(ids(pickRows(NO_PICKS, rows))).toEqual(['a', 'c']);
        expect(canPickMore(pickRows(NO_PICKS, rows), rows)).toBe(false);
        expect(canPickMore(togglePick(NO_PICKS, row('a')), rows)).toBe(true);
    });
});
