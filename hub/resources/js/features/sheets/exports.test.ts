import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { defaultDays, dropDraft, type ExportChoices, firstTarget, formValue, isComplete, keepDraft, knownTarget, moveColumn, readDraft, refreshEvery, savedAs, type SheetExport } from './exports';

/* Lo que se decide solo en «Guardar en una hoja» (0.90.0). */

const one = (more: Partial<SheetExport> = {}): SheetExport => ({
    id: 'shl_1',
    subject: 'leads',
    pipeline_id: null,
    form: null,
    form_id: null,
    form_key: null,
    what: 'Clientes interesados',
    file: { id: 'hoja', name: 'Clientes' },
    tab: 'Clientes interesados',
    url: 'https://docs.google.com/spreadsheets/d/hoja/edit#gid=0',
    columns: [],
    status: 'on',
    closed: false,
    problem: null,
    waiting: null,
    rows: 3,
    progress: null,
    written_at: '2026-12-24T10:00:00-05:00',
    since: '2026-12-01T00:00:00-05:00',
    ...more,
});

const choices: ExportChoices = {
    subjects: [
        { subject: 'leads', name: 'Clientes interesados', pipelines: [{ id: 'lpl_a', name: 'Ventas' }, { id: 'lpl_b', name: 'Soporte' }] },
        { subject: 'sales', name: 'Ventas', pipelines: [] },
        { subject: 'form', name: 'Formularios', pipelines: [] },
    ],
    forms: [{ form: 'ad', form_id: 'las_1', form_key: '998', name: 'Cotiza', where: null }],
};

describe('lo elegido de fábrica', () => {
    it('trae el plazo más corto que tenga algo; si no hay nada, empieza vacía', () => {
        expect(defaultDays({ 0: 0, 30: 4, 90: 9, 365: 20 })).toBe(30);
        expect(defaultDays({ 0: 2, 30: 0, 90: 0, 365: 20 })).toBe(365);
        expect(defaultDays({ 0: 2, 30: 0, 90: 0, 365: 0 })).toBe(0);
        expect(defaultDays({})).toBe(0);
    });

    it('empieza por lo primero que todavía no se guarda; los formularios, al final porque hay que decir cuál', () => {
        const [leads, sales] = [one(), one({ subject: 'sales' })];
        expect(firstTarget(choices, [])).toEqual({ subject: 'leads' });
        expect(firstTarget(choices, [leads])).toEqual({ subject: 'sales' });
        // Con uno solo no hay nada que preguntar; con varios, se pregunta.
        expect(firstTarget(choices, [leads, sales])).toEqual({ subject: 'form', form: 'ad', form_id: 'las_1', form_key: '998' });
        expect(firstTarget({ ...choices, forms: choices.forms.flatMap((f) => [f, { ...f, form_key: '999' }]) }, [leads, sales])).toEqual({ subject: 'form' });
        // Ya se guarda todo: lo primero, que dice en qué hoja está.
        expect(firstTarget(choices, [leads, sales, one({ subject: 'form', form: 'ad', form_id: 'las_1', form_key: '998' })])).toEqual({ subject: 'leads' });
        expect(firstTarget({ subjects: [], forms: [] }, [])).toBeNull();
    });
});

describe('lo que pide una pantalla', () => {
    it('vale si este negocio lo puede guardar', () => {
        expect(knownTarget({ subject: 'leads', pipeline_id: 'lpl_b' }, choices)).toEqual({ subject: 'leads', pipeline_id: 'lpl_b' });
        expect(knownTarget({ subject: 'leads', pipeline_id: 'lpl_que_ya_no_existe' }, choices)).toEqual({ subject: 'leads', pipeline_id: null });
        expect(knownTarget({ subject: 'charges' }, choices)).toBeNull();
        expect(knownTarget(null, choices)).toBeNull();
    });

    it('un formulario tiene que existir y decir cuál', () => {
        const form = { subject: 'form', form: 'ad', form_id: 'las_1', form_key: '998' } as const;
        expect(knownTarget(form, choices)).toEqual(form);
        expect(knownTarget({ ...form, form_key: '999' }, choices)).toEqual({ subject: 'form' });
        expect(knownTarget({ subject: 'form' }, choices)).toEqual({ subject: 'form' });
        // De una lista que junta varios formularios de anuncios: con uno solo, es ese.
        expect(knownTarget({ subject: 'form', form: 'ad' }, choices)).toEqual(form);
        const two = { ...choices, forms: [...choices.forms, { form: 'ad' as const, form_id: 'las_1', form_key: '777', name: 'Otro', where: null }] };
        expect(knownTarget({ subject: 'form', form: 'ad' }, two)).toEqual({ subject: 'form' });
        // Una página que ya no está no se cambia por otra.
        expect(knownTarget({ subject: 'form', form: 'landing', form_id: 'lp_borrada' }, choices)).toEqual({ subject: 'form' });
        expect(isComplete(form)).toBe(true);
        expect(isComplete({ subject: 'form' })).toBe(false);
        expect(isComplete({ subject: 'sales' })).toBe(true);
        expect(formValue(form)).toBe('las_1/998');
        expect(formValue({ form_id: 'lnd_1', form_key: null })).toBe('lnd_1');
    });

    it('dice si ya se guarda: una en pausa o llena no cuenta', () => {
        expect(savedAs([one()], { subject: 'leads' })?.id).toBe('shl_1');
        expect(savedAs([one()], { subject: 'leads', pipeline_id: 'lpl_a' })).toBeUndefined();
        expect(savedAs([one({ status: 'off' }), one({ closed: true })], { subject: 'leads' })).toBeUndefined();
        expect(savedAs([one({ status: 'broken' })], { subject: 'leads' })?.id).toBe('shl_1');
    });
});

describe('las columnas', () => {
    it('se mueven de a un lugar y en la orilla se quedan', () => {
        expect(moveColumn(['a', 'b', 'c'], 'b', -1)).toEqual(['b', 'a', 'c']);
        expect(moveColumn(['a', 'b', 'c'], 'b', 1)).toEqual(['a', 'c', 'b']);
        expect(moveColumn(['a', 'b'], 'a', -1)).toEqual(['a', 'b']);
        expect(moveColumn(['a', 'b'], 'b', 1)).toEqual(['a', 'b']);
        expect(moveColumn(['a', 'b'], 'x', 1)).toEqual(['a', 'b']);
    });
});

describe('cada cuánto se ponen al día', () => {
    it('seguido mientras una se llena, de vez en cuando si espera su primera fila, y nunca si no falta nada', () => {
        expect(refreshEvery([one(), one({ progress: { done: 3, total: 90 } })])).toBe(5_000);
        expect(refreshEvery([one({ written_at: null })])).toBe(20_000);
        expect(refreshEvery([one(), one({ status: 'off', written_at: null }), one({ status: 'broken', progress: { done: 1, total: 5 } })])).toBe(false);
        expect(refreshEvery([])).toBe(false);
    });
});

describe('lo que quedó a medias', () => {
    beforeEach(() => vi.useFakeTimers({ now: new Date('2026-12-24T10:00:00-05:00') }));
    afterEach(() => {
        dropDraft('ws_1');
        vi.useRealTimers();
    });

    it('espera una hora a que la persona vuelva de Google, solo en su negocio', () => {
        const draft = { target: { subject: 'leads', pipeline_id: 'lpl_b' }, columns: ['name', 'phone'], days: 90, from: '/w/ws_1/leads?pipeline=lpl_b' } as const;
        keepDraft('ws_1', { ...draft, columns: [...draft.columns] });
        expect(readDraft('ws_1')).toEqual(draft);
        expect(readDraft('ws_2')).toBeNull();
        vi.advanceTimersByTime(59 * 60_000);
        expect(readDraft('ws_1')).not.toBeNull();
        vi.advanceTimersByTime(2 * 60_000);
        expect(readDraft('ws_1')).toBeNull();
    });
});
