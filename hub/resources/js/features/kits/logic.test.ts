import { describe, expect, it } from 'vitest';
import { answersInput, chipsOn, countPart, currentValues, fillText, freeText, inList, kitsFor, missingBlanks, partMode, replyWith, segments, suggestedKit, tapChip } from './logic';
import type { KitBlank, KitItem, KitItemState, KitOption, KitPart, KitPartKey } from './types';

const option = (key: string, vertical: KitOption['vertical'], score = 0): KitOption => ({ key, name: key, icon: 'store', summary: '', vertical, fits: false, score });

const blank = (key: string, value = '', source: KitBlank['source'] = null): KitBlank => ({ key, label: `Dato ${key}`, question: `¿${key}?`, example: 'x', profile: 'offer', chips: [], value, source, note: null });

const item = (key: string, state: KitItemState, text = '', needs: string[] = []): KitItem => ({ key, title: key, state, detail: text === '' ? [] : [{ label: null, text }], needs, reason: null });

const part = (key: KitPartKey, items: KitItem[], blocked: string | null = null): KitPart => ({ key, group: 'agent', blocked, optional: false, notice: null, items });

describe('elegir el oficio', () => {
    const kits = [option('dental', 'health'), option('ropa', 'store'), option('spa', 'health', 2), option('restaurante', 'hospitality')];

    it('muestra los de su tipo de negocio, el que más se parece primero', () => {
        expect(kitsFor(kits, 'services', 'health').map((k) => k.key)).toEqual(['spa', 'dental']);
        expect(kitsFor(kits, 'store', 'health').map((k) => k.key)).toEqual(['ropa']);
        expect(kitsFor(kits, 'services', null)).toEqual([]);
    });

    it('quien vende productos y además presta servicios ve los dos, primero los de lo que hace', () => {
        expect(kitsFor(kits, 'both', 'hospitality').map((k) => k.key)).toEqual(['restaurante', 'ropa']);
        expect(kitsFor(kits, 'both', null).map((k) => k.key)).toEqual(['ropa']);
    });

    it('sugiere uno solo si se le parece en algo', () => {
        expect(suggestedKit(kitsFor(kits, 'services', 'health'))).toBe('spa');
        expect(suggestedKit([option('dental', 'health')])).toBeNull();
        expect(suggestedKit([])).toBeNull();
    });

    it('si dos se parecen igual, no marca uno al azar; entre un servicio y una tienda, el servicio', () => {
        expect(suggestedKit([option('spa', 'health', 1), option('veterinaria', 'health', 1)])).toBeNull();
        expect(suggestedKit([option('belleza', 'store', 1), option('spa', 'health', 1)])).toBe('spa');
        expect(suggestedKit([option('belleza', 'store', 2), option('spa', 'health', 1)])).toBe('belleza');
        expect(kitsFor([option('belleza', 'store', 1), option('spa', 'health', 1)], 'both', 'health').map((k) => k.key)).toEqual(['spa', 'belleza']);
    });
});

describe('lo que trae cada parte', () => {
    it('cuenta lo que se agrega y lo que ya está', () => {
        const c = countPart(part('labels', [item('a', 'new'), item('b', 'have'), item('c', 'have'), item('d', 'waiting'), item('e', 'ask'), item('f', 'full'), item('g', 'update')]));
        expect(c).toMatchObject({ total: 7, adds: 1, updates: 1, has: 2, waiting: 1, asks: 1, out: 1 });
    });

    it('se puede elegir solo si aplicarla cambia algo', () => {
        expect(partMode(part('labels', [item('a', 'have'), item('b', 'new')]))).toBe('choose');
        expect(partMode(part('faqs', [item('a', 'have'), item('b', 'waiting')]))).toBe('choose');
        expect(partMode(part('labels', [item('a', 'have'), item('b', 'asked')]))).toBe('done');
        expect(partMode(part('flows', [item('a', 'skip'), item('b', 'skip')]))).toBe('none');
        expect(partMode(part('labels', [item('a', 'full')]))).toBe('none');
        expect(partMode(part('agent', [item('a', 'new')], 'Tu plan no incluye el agente.'))).toBe('blocked');
    });
});

describe('los datos por completar', () => {
    const blanks = [blank('pagos'), blank('horario', 'Lunes a viernes', 'hours'), blank('precios', 'Desde la revisión', 'profile')];

    it('faltan los que nadie ha escrito', () => {
        expect(missingBlanks(blanks).map((b) => b.key)).toEqual(['pagos']);
        expect(missingBlanks(blanks, { pagos: 'Efectivo' })).toEqual([]);
        expect(missingBlanks(blanks, { pagos: '   ', precios: '' }).map((b) => b.key)).toEqual(['pagos', 'precios']);
    });

    it('nombra en una lista los que ya se saben, sin dañar una sigla', () => {
        expect(['Formas de pago', 'EPS, seguros y convenios', 'Él mismo'].map(inList)).toEqual(['formas de pago', 'EPS, seguros y convenios', 'él mismo']);
    });

    it('manda solo lo que cambió, con lo que decía antes', () => {
        expect(answersInput(blanks, { pagos: ' Efectivo ', precios: 'Desde la revisión' })).toEqual({ answers: { pagos: 'Efectivo' }, shown: { pagos: '' } });
        expect(answersInput(blanks, { precios: 'Otros precios' })).toEqual({ answers: { precios: 'Otros precios' }, shown: { precios: 'Desde la revisión' } });
        expect(answersInput(blanks, {})).toEqual({});
    });

    it('pone el dato en medio de la frase como lo hará el servidor', () => {
        const values = currentValues(blanks, { pagos: 'Efectivo.\nTarjeta;\n\n Transferencia.' });
        const labels = { pagos: 'Formas de pago', precios: 'Precios desde', otro: 'Otro dato' };
        expect(fillText('Puedes pagar así: [pagos]. Y falta: [otro].', values, labels)).toBe('Puedes pagar así: Efectivo; Tarjeta; Transferencia. Y falta: Otro dato.');
        expect(segments('Así: [pagos]. Ver [otro].', values, labels)).toEqual([
            { text: 'Así: ' },
            { text: 'Efectivo; Tarjeta; Transferencia', blank: 'pagos', filled: true },
            { text: '. Ver ' },
            { text: 'Otro dato', blank: 'otro', filled: false },
            { text: '.' },
        ]);
        expect(segments('Sin espacios', values, labels)).toEqual([{ text: 'Sin espacios' }]);
        // Si el dato empieza la frase, va con mayúscula.
        expect(fillText('[pagos]. Y así: [pagos].', { pagos: 'efectivo y tarjeta.' }, labels)).toBe('Efectivo y tarjeta. Y así: efectivo y tarjeta.');
    });

    it('se responde con toques: cada uno se pone y se quita, en su orden', () => {
        const chips = ['efectivo', 'tarjeta', 'transferencia'];
        const tap = (text: string, chip: string) => tapChip(text, chip, chips, 'es-CO');
        expect(tap('', 'transferencia')).toBe('transferencia');
        expect(tap('transferencia', 'efectivo')).toBe('efectivo y transferencia');
        expect(tap('efectivo y transferencia', 'tarjeta')).toBe('efectivo, tarjeta y transferencia');
        expect(tap('efectivo, tarjeta y transferencia', 'tarjeta')).toBe('efectivo y transferencia');
        expect(tap('transferencia', 'transferencia')).toBe('');
        expect(chipsOn('Efectivo y transferencia', chips)).toEqual(['efectivo', 'transferencia']);
    });

    it('a lo que la persona escribió con sus palabras solo se le suma', () => {
        const chips = ['efectivo', 'tarjeta'];
        expect(freeText('efectivo y tarjeta', chips, 'es-CO')).toBe(false);
        expect(freeText('Efectivo, con descuento', chips, 'es-CO')).toBe(true);
        expect(freeText('  ', chips, 'es-CO')).toBe(false);
        expect(tapChip('En efectivo, con descuento. ', 'tarjeta', chips, 'es-CO')).toBe('En efectivo, con descuento, tarjeta');
        expect(tapChip('En efectivo, con descuento', 'efectivo', chips, 'es-CO')).toBe('En efectivo, con descuento');
    });

    it('muestra con qué pregunta de un cliente se usa cada dato', () => {
        const parts = [part('faqs', [item('¿Cómo pago?', 'waiting', 'Puedes pagar así: [pagos].', ['pagos'])]), part('quick_replies', [item('Horario', 'new', 'Atendemos así: [horario].', ['horario'])])];
        expect(replyWith(parts, 'pagos')).toEqual({ question: '¿Cómo pago?', text: 'Puedes pagar así: [pagos].' });
        expect(replyWith(parts, 'horario')).toEqual({ question: null, text: 'Atendemos así: [horario].' });
        expect(replyWith(parts, 'precios')).toBeNull();
    });
});
