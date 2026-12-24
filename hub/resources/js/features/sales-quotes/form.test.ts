import { describe, expect, it } from 'vitest';
import { blankLine, emptyForm, filled, formReducer, fromData, fromPaste, fromProposal, isBlank, pick, problems, type QuoteForm, readDiscount, rename, signature, toData, totalsOf } from './form';
import type { FoundItem, QuoteFormData } from './types';

const line = (more: Parameters<typeof blankLine>[0]) => blankLine({ name: 'Algo', price: '1000', ...more });
const form = (more: Partial<QuoteForm> = {}): QuoteForm => ({ ...emptyForm(), ...more });
const product: FoundItem = { kind: 'product', id: 'prd_1', name: 'Camiseta blanca', option: null, price: '45000.00', was: null, from: null, image: null, in_stock: true, options: false };

const saved: QuoteFormData = {
    title: 'Dotación', taxes: 'added', tax_rate: '19.00', deposit_type: 'percent', deposit: '50.00', terms: 'Pago a 30 días', valid_days: null, valid_until: '2027-01-20', verify: false,
    lines: [{ id: 'sqi_1', name: 'Camiseta blanca', detail: null, unit: 'und', quantity: '2.500', price: '45000.00', discount_type: 'percent', discount: null, tax_rate: null, optional: false, chosen: false, source: 'catalog', product_id: 'prd_1', service_id: null }],
};

describe('el editor de una cotización', () => {
    it('lo que guarda el hub se edita y se vuelve a mandar igual', () => {
        const edited = fromData(saved, [{ now: '50000.00', moved: true, gone: false }]);
        expect(edited.lines[0]).toMatchObject({ quantity: '2.5', price: '45000', discount: '', now: '50000', moved: true });
        const back = toData(edited);
        expect(back.lines[0]).toMatchObject({ id: 'sqi_1', quantity: '2.5', price: '45000', discount: null, product_id: 'prd_1' });
        expect([back.taxes, back.tax_rate, back.deposit, back.valid_until, back.valid_days]).toEqual(['added', '19', '50', '2027-01-20', null]);
        expect(signature(edited)).toBe(signature(fromData({ ...saved, lines: saved.lines.map((l) => ({ ...l, id: 'otro' })) })));
    });

    it('un renglón en blanco no se manda, no es un error y no cuenta', () => {
        const f = form({ lines: [line({}), blankLine()] });
        expect(problems(f).count).toBe(0);
        expect(toData(f).lines).toHaveLength(1);
        expect(filled(f)).toHaveLength(1);
        expect(totalsOf(f, 'COP')).toMatchObject({ total: '1000.00', missing: 0, complete: true });
    });

    it('dice qué campo no se puede guardar', () => {
        const bad = line({ name: ' ', quantity: '0', price: 'mil', discount: 'x', tax_rate: '120' });
        const f = form({ lines: [bad, line({ price: '' })], taxes: 'added', tax_rate: '', deposit_type: 'percent', deposit: '0.5' });
        expect(problems(f)).toMatchObject({ lines: { [bad.key]: { name: 'name', quantity: 'quantity', price: 'price', discount: 'discount', tax_rate: 'rate' } }, tax_rate: 'rateNeeded', deposit: 'depositPercent', count: 7 });
        // Sin precio se guarda: solo no se puede mandar.
        expect(Object.keys(problems(f).lines)).toHaveLength(1);
        expect(totalsOf(f, 'COP').missing).toBe(2);
        expect(problems(form({ lines: [line({ quantity: '1.2345' })] })).count).toBe(1);
        // Son números, pero no caben: no se le pide que los escriba en números.
        const big = line({ quantity: '1000000', price: '10000000000', discount: '10000000000', discount_type: 'amount' });
        expect(problems(form({ lines: [big], deposit_type: 'amount', deposit: '10000000000' }))).toMatchObject({ lines: { [big.key]: { quantity: 'big', price: 'big', discount: 'big' } }, deposit: 'big', count: 4 });
        expect(problems(form({ lines: [line({ discount_type: 'percent', discount: '100' })], taxes: 'included', tax_rate: '' })).count).toBe(0);
    });

    it('el descuento se lee como se escriba, y uno mayor que 100 es plata', () => {
        expect(readDiscount('10', 'percent')).toEqual({ discount: '10', discount_type: 'percent' });
        expect(readDiscount('12,5 %', 'amount')).toEqual({ discount: '12.5', discount_type: 'percent' });
        expect(readDiscount('$20.000', 'percent')).toEqual({ discount: '20000', discount_type: 'amount' });
        expect(readDiscount('20.000', 'percent')).toEqual({ discount: '20000', discount_type: 'amount' });
        expect(readDiscount('20000', 'percent')).toEqual({ discount: '20000', discount_type: 'amount' });
        expect(readDiscount('5000', 'amount')).toEqual({ discount: '5000', discount_type: 'amount' });
        expect(readDiscount('', 'amount')).toEqual({ discount: '', discount_type: 'amount' });
        expect(readDiscount('nada', 'percent')).toBeNull();
    });

    it('elegir del catálogo pone su nombre y su precio, y deja la cantidad', () => {
        expect({ ...line({ quantity: '3', discount: '10' }), ...pick(product) }).toMatchObject({ name: 'Camiseta blanca', price: '45000', quantity: '3', discount: '10', source: 'catalog', product_id: 'prd_1', hint: null });
        // Con opciones no se inventa el precio: hay que elegir cuál.
        expect(pick({ ...product, price: null, from: '40000.00', options: true })).toMatchObject({ price: '', hint: 'options' });
        expect(pick({ ...product, id: 'prd_2', name: 'Camiseta', option: 'Roja, M', price: '47000.00' }, product)).toMatchObject({ name: 'Camiseta blanca - Roja, M', price: '47000', product_id: 'prd_2' });
        expect(pick({ ...product, id: 'prd_2', name: 'Camiseta blanca - M', option: 'M' }, product)).toMatchObject({ name: 'Camiseta blanca - M' });
    });

    it('si se escribe otra cosa encima, deja de ser ese producto', () => {
        const linked = { ...line({}), ...pick(product) };
        for (const same of ['C', 'Camiseta', 'Camiseta blanca bordada', 'camiseta azul', 'La camiseta']) expect(rename(linked, same)).toEqual({ name: same });
        for (const other of ['T', 'Transporte', '']) expect(rename(linked, other)).toMatchObject({ name: other, product_id: null, source: 'hand', linked: '' });
    });

    it('agregar llena los renglones en blanco del final; quitar el último deja uno donde escribir, y se puede deshacer', () => {
        const first = line({ name: 'Uno' });
        let f = formReducer(form({ lines: [first, blankLine()] }), { type: 'add', lines: [line({ name: 'Dos' }), line({ name: 'Tres' })] });
        expect(f.lines.map((l) => l.name)).toEqual(['Uno', 'Dos', 'Tres']);
        f = formReducer(f, { type: 'add', lines: [blankLine()], after: first.key });
        expect(f.lines.map((l) => l.name)).toEqual(['Uno', '', 'Dos', 'Tres']);
        const only = formReducer(form({ lines: [first] }), { type: 'remove', key: first.key });
        expect(only.lines).toHaveLength(1);
        expect(isBlank(only.lines[0] ?? first)).toBe(true);
        expect(formReducer(only, { type: 'restore', line: first, at: 0 }).lines).toEqual([first]);
    });

    it('se ordenan sin perder el que se está moviendo', () => {
        const [a, b, c] = [line({ name: 'A' }), line({ name: 'B' }), line({ name: 'C' })];
        const f = form({ lines: [a, b, c] });
        expect(formReducer(f, { type: 'move', key: a.key, to: 2 }).lines.map((l) => l.name)).toEqual(['B', 'C', 'A']);
        expect(formReducer(f, { type: 'move', key: c.key, to: -4 }).lines.map((l) => l.name)).toEqual(['C', 'A', 'B']);
        expect(formReducer(f, { type: 'move', key: b.key, to: 1 })).toBe(f);
    });

    it('nunca pasa de cien renglones', () => {
        const many = Array.from({ length: 120 }, (_, i) => line({ name: `R${i}` }));
        expect(formReducer(form({ lines: [line({})] }), { type: 'add', lines: many }).lines).toHaveLength(100);
    });

    it('al guardar, cada renglón toma su identificador aunque mientras tanto se haya movido o agregado otro', () => {
        const [a, b] = [line({ name: 'A' }), line({ name: 'B' })];
        const f = form({ lines: [b, blankLine(), a] });
        const after = formReducer(f, { type: 'saved', keys: [a.key, b.key], ids: ['sqi_a', 'sqi_b'], catalog: [{ now: '900.00', moved: true, gone: false }] });
        expect(after.lines.map((l) => [l.name, l.id, l.now])).toEqual([['B', 'sqi_b', null], ['', null, null], ['A', 'sqi_a', '900']]);
        expect(signature(after)).toBe(signature(f));
    });

    it('lo que cambió de precio desde que se guardó la plantilla se sigue diciendo al guardar, hasta que alguien lo corrija', () => {
        const old = line({ name: 'Silla', price: '90000', now: '100000', moved: true });
        const saved = (f: QuoteForm, catalog = { now: '100000.00', moved: false, gone: false }) => formReducer(f, { type: 'saved', keys: [old.key], ids: ['sqi_1'], catalog: [catalog] }).lines[0];
        // Para el hub, guardarlo así es aceptarlo; para quien la mira, todavía no: el aviso sigue.
        expect(saved(form({ lines: [old] }))).toMatchObject({ moved: true, now: '100000', price: '90000' });
        expect(saved(form({ lines: [{ ...old, price: '100000' }] }))?.moved).toBe(false);
        // Si el producto ya no está, también se dice.
        expect(saved(form({ lines: [old] }), { now: null as unknown as string, moved: false, gone: true })?.gone).toBe(true);
    });

    it('lo propuesto y lo pegado entran como renglones', () => {
        const [asked] = fromProposal([{ name: 'Pintura', detail: 'hueso', unit: null, quantity: '4.000', price: null, source: 'ai', product_id: null, service_id: null, hint: 'missing', similar: 0, search: 'pintura' }]);
        expect(asked).toMatchObject({ name: 'Pintura', detail: 'hueso', quantity: '4', price: '', source: 'ai', hint: 'missing', linked: '' });
        expect(fromPaste([{ name: 'Silla', detail: '', unit: '', quantity: '2', price: '150000' }])[0]).toMatchObject({ name: 'Silla', quantity: '2', price: '150000', source: 'hand' });
    });

    it('un descuento mayor que el precio deja el renglón en cero, sin restar de los demás', () => {
        const f = form({ lines: [line({ price: '10000', discount_type: 'amount', discount: '50000' }), line({ price: '5000' })] });
        expect(totalsOf(f, 'COP')).toMatchObject({ total: '5000.00', saved: '10000.00' });
    });
});
