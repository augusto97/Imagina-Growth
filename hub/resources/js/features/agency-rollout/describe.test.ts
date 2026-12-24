import { describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { AROUND, byPiece, near, sides } from './describe';
import { part } from './fixtures';
import type { ChangedPart } from './types';

const t = i18n.t.bind(i18n);
const say = (over: Partial<ChangedPart>) => sides(t, part(over));

describe('el antes y el después, con las palabras de cada editor', () => {
    it('un texto con sus variables por su nombre', () => {
        const { before, after } = say({ before: 'Hola {{ contact.first_name | default: "" }}', after: null });
        expect(before).toMatch(/^Hola \[[^\]{}]+\]$/);
        expect(after).toBeNull();
    });

    it('un ajuste del agente, opción por opción y solo las que cambian', () => {
        const base = { style: 'warm', address: 'tu', emojis: 'few', length: 'normal', greeting: null };
        const { before, after } = say({ show: 'setting', kind: 'personality', fields: ['address'], before: base, after: { ...base, address: 'usted' } });
        expect(before).toContain('Tú');
        expect(after).toContain('Usted');
        expect(`${before}${after}`).not.toMatch(/address|warm|usted:|tu:/);
    });

    it('un paso de una automatización como se lee en el lienzo', () => {
        const wait = (value: number) => ({ type: 'wait', config: { mode: 'duration', duration: { value, unit: 'hours' } } });
        const { before, after } = say({ show: 'step', key: 'n2', before: wait(2), after: wait(24) });
        expect(before).toContain('2 horas');
        expect(after).not.toBe(before);
    });

    it('lo que esta pantalla no conoce se queda en la frase, sin claves técnicas', () => {
        expect(say({ show: 'setting', kind: 'algo_nuevo', before: { x: 1 }, after: { x: 2 } })).toEqual({ before: null, after: null });
        expect(say({ show: 'step', before: { type: 'paso_de_otra_version', config: {} }, after: null })).toEqual({ before: null, after: null });
        expect(say({ show: 'goal', before: { event: 'evento_raro' }, after: null })).toEqual({ before: null, after: null });
        expect(say({ show: 'rule', before: null, after: { campo: 'desconocido' } }).before).toBeNull();
        expect(say({ show: 'none', before: 1, after: 2 })).toEqual({ before: null, after: null });
        // Un paso que sí conoce, con una opción de otra versión: sin su nombre, tampoco sale.
        const wait = (unit: string) => ({ type: 'wait', config: { mode: 'duration', duration: { value: 2, unit } } });
        expect(say({ show: 'step', before: wait('hours'), after: wait('lustros') })).toEqual({ before: expect.stringContaining('2 horas') as string, after: null });
    });

    it('si se lee igual no se repite', () => {
        expect(say({ before: 'Lo mismo', after: 'Lo mismo ' })).toEqual({ before: null, after: null });
    });
});

describe('textos largos y kits', () => {
    it('de un correo largo muestra solo lo que rodea a lo que cambia', () => {
        const long = 'a'.repeat(AROUND * 4);
        const [head, mid, tail] = near([
            { text: long, changed: false },
            { text: 'nuevo', changed: true },
            { text: long, changed: false },
        ]);
        expect(head?.text).toBe(`… ${'a'.repeat(AROUND)}`);
        expect(mid?.text).toBe('nuevo');
        expect(tail?.text).toBe(`${'a'.repeat(AROUND)} …`);
        expect(near([{ text: 'corto', changed: false }])).toEqual([{ text: 'corto', changed: false }]);
    });

    it('un kit va pieza por pieza y las que se agregan enteras, al final', () => {
        const groups = byPiece([
            part({ unit: 'p2', piece: 'Bienvenida', group: 'piece', key: 'p2', text: 'Se agrega «Bienvenida»' }),
            part({ unit: 'p1', piece: 'Carrito' }),
            part({ unit: 'p1', piece: 'Carrito', key: 'name' }),
        ]);
        expect(groups.map((g) => [g.piece, g.rows.length])).toEqual([
            ['Carrito', 2],
            [null, 1],
        ]);
        // Una sola pieza no lleva título: ya se sabe cuál es.
        expect(byPiece([part({ unit: 'main', piece: 'Recordatorio' })])[0]?.piece).toBeNull();
    });
});
