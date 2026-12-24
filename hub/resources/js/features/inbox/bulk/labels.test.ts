import { describe, expect, it } from 'vitest';
import { type LabelChange, labelCounts, labelsBody, labelState, nextChange } from './labels';

describe('etiquetar varios', () => {
    it('cuenta cuántos tienen cada una y lo dice la casilla', () => {
        const counts = labelCounts([{ labels: ['VIP', 'Demorado'] }, { labels: ['VIP'] }, { labels: [] }]);
        expect([...counts]).toEqual([['VIP', 2], ['Demorado', 1]]);
        expect(labelState(2, 2, undefined)).toBe(true);
        expect(labelState(1, 2, undefined)).toBe('mixed');
        expect(labelState(0, 2, undefined)).toBe(false);
        expect(labelState(0, 2, 'add')).toBe(true);
        expect(labelState(2, 2, 'remove')).toBe(false);
    });

    it('un toque cambia y volver a tocar deja como estaba; la que tienen algunos pasa por todos y por ninguno', () => {
        const taps = (count: number, times: number) => {
            let change: LabelChange | undefined;
            const seen = [];
            for (let i = 0; i < times; i++) seen.push((change = nextChange(count, 3, change)));
            return seen;
        };
        expect(taps(0, 2)).toEqual(['add', undefined]);
        expect(taps(3, 2)).toEqual(['remove', undefined]);
        expect(taps(1, 3)).toEqual(['add', 'remove', undefined]);
    });

    it('manda solo lo que cambió', () => {
        expect(labelsBody(new Map([['VIP', 'remove'], ['Nuevo', 'add'], ['Demorado', 'add']]))).toEqual({ labels_add: ['Nuevo', 'Demorado'], labels_remove: ['VIP'] });
    });
});
