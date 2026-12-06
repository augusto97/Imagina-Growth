import { describe, expect, it } from 'vitest';
import { foldMarks, foldRuns } from './fold';

type Row = { id: string; system: boolean; day: string };
const row = (id: string, system: boolean, day = 'd1'): Row => ({ id, system, day });
const opts = { isSystem: (r: Row) => r.system, id: (r: Row) => r.id, split: (a: Row, b: Row) => a.day !== b.day };

describe('eventos del sistema plegados', () => {
    it('pliega tres o más seguidos y deja sueltos los demás', () => {
        const out = foldRuns([row('m1', false), row('e1', true), row('e2', true), row('e3', true), row('m2', false), row('e4', true), row('e5', true)], opts);
        expect(out.map((f) => (f.type === 'fold' ? `fold:${f.id}:${f.items.length}` : f.item.id))).toEqual(['m1', 'fold:e1:3', 'm2', 'e4', 'e5']);
    });

    it('no junta eventos de días distintos', () => {
        const out = foldRuns([row('e1', true), row('e2', true), row('e3', true, 'd2'), row('e4', true, 'd2')], opts);
        expect(out.every((f) => f.type === 'item')).toBe(true);
    });

    it('recuerda las corridas abiertas', () => {
        const out = foldRuns([row('e1', true), row('e2', true), row('e3', true)], { ...opts, open: new Set(['e1']) });
        expect(out).toHaveLength(1);
        expect(out[0]).toMatchObject({ type: 'fold', id: 'e1', open: true });
    });

    it('lo que escribe la gente nunca se pliega', () => {
        const out = foldRuns([row('m1', false), row('m2', false), row('m3', false)], opts);
        expect(out.every((f) => f.type === 'item')).toBe(true);
    });

    it('marca cada evento plegado con su corrida para una lista que no se arma de nuevo', () => {
        const marks = foldMarks([row('m1', false), row('e1', true), row('e2', true), row('e3', true)], opts);
        expect(marks.get('m1')).toBeUndefined();
        expect(marks.get('e1')).toEqual({ id: 'e1', count: 3, open: false, first: true });
        expect(marks.get('e3')).toEqual({ id: 'e1', count: 3, open: false, first: false });
    });
});
