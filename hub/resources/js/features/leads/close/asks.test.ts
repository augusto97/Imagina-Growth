import { describe, expect, it } from 'vitest';
import { ApiError } from '@/lib/api';
import { askDraft, askErrorKeys, askState, asksFrom, blankMusts, fillOf, firstBlank, listOf, withAsk } from './asks';
import type { AskField } from './types';

/* Los datos que pide cada etapa (0.92.0): leer lo que falta, el formulario ya escrito y lo que se manda. */

const field = (key: string, more: Partial<AskField> = {}): AskField => ({ key, label: key, type: 'text', options: [], must: true, value: null, at: null, quote: null, from: null, ...more });
const TZ = 'America/Bogota';
const NOW = new Date('2027-11-23T20:00:00Z');

describe('lo que falta para llegar a una etapa', () => {
    it('sale del 422 con `asks`; otro error no es una pregunta', () => {
        const asks = { stage: 'offer', label: 'Propuesta', kind: 'open' as const, fields: [field('value', { type: 'money' })] };
        expect(asksFrom(new ApiError(422, 'validation', 'Falta', { asks: 'Falta' }, { message: 'Falta', asks }))).toEqual(asks);
        expect(asksFrom(new ApiError(422, 'validation', 'Otro', { stage: 'Otro' }, { message: 'Otro' }))).toBeNull();
        expect(asksFrom(new ApiError(422, 'validation', 'Nada', {}, { asks: { ...asks, fields: [] } }))).toBeNull();
        expect(asksFrom(new Error('sin red'))).toBeNull();
    });

    it('el formulario sale escrito: el dinero sin decimales de sobra, sí o no, y el día del próximo paso en la zona del negocio', () => {
        const fields = [
            field('value', { type: 'money', value: '2500000.00' }),
            field('next_step', { type: 'step', value: 'Mandarle los colores', at: '2027-11-29T03:30:00Z' }),
            field('custom.mascota', { type: 'bool', value: false }),
            field('custom.metros', { type: 'number', value: 40.5 }),
            field('city'),
        ];
        expect(askDraft(fields, TZ, {}, NOW)).toEqual({ value: '2500000', next_step: 'Mandarle los colores', next_step_at: '2027-11-28', 'custom.mascota': 'no', 'custom.metros': '40.5', city: '' });
    });

    it('sin un día dicho, el próximo paso propone mañana; lo ya escrito manda', () => {
        expect(askDraft([field('next_step', { type: 'step' })], TZ, {}, NOW)).toEqual({ next_step: '', next_step_at: '2027-11-24' });
        expect(askDraft([field('city', { value: 'Cali' })], TZ, { city: 'Palmira' }, NOW)).toEqual({ city: 'Palmira' });
    });

    it('el foco va al obligatorio en blanco, luego a cualquiera en blanco, y a ninguno si todo viene escrito', () => {
        const fields = [field('need', { must: false }), field('city'), field('value', { type: 'money', value: '10' })];
        const draft = askDraft(fields, TZ, {}, NOW);
        expect(firstBlank(fields, draft)).toBe('city');
        expect(firstBlank(fields, { ...draft, city: 'Cali' })).toBe('need');
        expect(firstBlank(fields, { ...draft, city: 'Cali', need: 'Pintar' })).toBeNull();
        expect(blankMusts(fields, { ...draft, city: '  ' })).toEqual(['city']);
    });

    it('lo que se manda: cada dato con su clave, los propios aparte y en blanco como null', () => {
        const fields = [field('value', { type: 'money' }), field('next_step', { type: 'step' }), field('city', { must: false }), field('custom.mascota', { type: 'bool' }), field('custom.raza', { must: false })];
        expect(fillOf(fields, { value: '900000', next_step: 'Llamar', next_step_at: '2027-11-24', city: ' ', 'custom.mascota': 'yes', 'custom.raza': '' })).toEqual({
            value: '900000',
            next_step: 'Llamar',
            next_step_at: '2027-11-24',
            city: null,
            custom: { mascota: true, raza: null },
        });
        // Sin próximo paso no va su día, y sin nada escrito igual va: ya se vio y no se sabía.
        expect(fillOf([field('next_step', { type: 'step', must: false })], { next_step: '', next_step_at: '2027-11-24' })).toEqual({ next_step: null });
        // Dice cuáles se confirmaron tal como salieron; cambiarle el día al próximo paso es cambiarlo.
        const before = { value: '900000', next_step: 'Llamar', next_step_at: '2027-11-24', city: '' };
        const three = [field('value', { type: 'money' }), field('next_step', { type: 'step' }), field('city')];
        expect(fillOf(three, { ...before, city: 'Cali' }, before)).toEqual({ value: '900000', next_step: 'Llamar', next_step_at: '2027-11-24', city: 'Cali', offered: ['value', 'next_step'] });
        expect(fillOf(three, { ...before, value: '1', next_step_at: '2027-11-25' }, before)).not.toHaveProperty('offered');
        expect(askErrorKeys(fields)).toEqual(['fill.value', 'fill.next_step', 'fill.next_step_at', 'fill.city', 'fill.custom.mascota', 'fill.custom.raza']);
    });
});

describe('los datos de una etapa en los ajustes', () => {
    const order = ['value', 'service', 'city'];

    it('cada dato tiene tres estados y la lista conserva el orden', () => {
        const asks = [{ field: 'city', must: false }];
        expect(askState(asks, 'city')).toBe('maybe');
        expect(askState(asks, 'value')).toBe('off');
        const more = withAsk(asks, 'value', 'must', order);
        expect(more).toEqual([{ field: 'value', must: true }, { field: 'city', must: false }]);
        expect(askState(more, 'value')).toBe('must');
        expect(withAsk(more, 'city', 'off', order)).toEqual([{ field: 'value', must: true }]);
        expect(withAsk(more, 'value', 'maybe', order)).toEqual([{ field: 'value', must: false }, { field: 'city', must: false }]);
    });

    it('la lista se lee como una frase', () => {
        expect(listOf(['Valor', 'Ciudad', 'Presupuesto'], 'es-CO')).toBe('Valor, Ciudad y Presupuesto');
        expect(listOf(['Valor'], 'es-CO')).toBe('Valor');
    });
});
