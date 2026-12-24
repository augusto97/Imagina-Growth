import { QueryClient, QueryClientProvider } from '@tanstack/react-query';
import { act, cleanup, renderHook } from '@testing-library/react';
import type { ReactNode } from 'react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import * as http from '@/lib/api';
import { forgetTab, recall } from '@/lib/tabMemory';
import { detail, input, lineData } from './fixtures';
import { blankLine, emptyForm, fromData, type LineDraft } from './form';
import type { QuoteDetail, QuoteFormData } from './types';
import { type DraftOptions, useQuoteDraft } from './useQuoteDraft';

/* Lo escrito no se pierde (0.92.0): guardado solo, sin red, respuestas que no llegan, otra persona y cerrar sin querer. */

interface Sent {
    method: string;
    path: string;
    body: QuoteFormData & { client_id?: string; revision?: number; chat?: string };
    keepalive: boolean;
}

let sent: Sent[] = [];
let answer: (s: Sent, n: number) => QuoteDetail | Error;

/** El hub: guarda lo que le mandan con su propio identificador por renglón. */
const kept = (s: Sent, more: Partial<QuoteDetail> = {}): QuoteDetail =>
    detail({ revision: (s.body.revision ?? 0) + 1, input: input({ ...s.body, lines: s.body.lines.map((l, i) => ({ ...l, id: l.id ?? `sqi_${i + 1}` })) }), ...more });

const wrapper = ({ children }: { children: ReactNode }) => <QueryClientProvider client={new QueryClient({ defaultOptions: { queries: { retry: false } } })}>{children}</QueryClientProvider>;

const start = (more: Partial<DraftOptions> = {}) =>
    renderHook(() => useQuoteDraft({ ws: 'ws_1', target: { chat: 'cnv_1' }, quote: null, initial: emptyForm(), explicit: false, memo: 'quote:cnv_1', ...more }), { wrapper });

const wait = (ms: number) => act(() => vi.advanceTimersByTimeAsync(ms));

beforeEach(() => {
    vi.useFakeTimers();
    sent = [];
    answer = (s) => kept(s);
    const run = (method: string, path: string, body: unknown, keepalive = false) => {
        const s = { method, path, body: body as Sent['body'], keepalive };
        sent.push(s);
        const reply = answer(s, sent.length);
        return reply instanceof Error ? Promise.reject(reply) : Promise.resolve({ quote: reply });
    };
    vi.spyOn(http.api, 'post').mockImplementation((path: string, body: unknown, o?: { keepalive?: boolean }) => run('POST', path, body, o?.keepalive));
    vi.spyOn(http, 'apiRequest').mockImplementation((path: string, o: http.RequestOptions = {}) => run(o.method ?? 'GET', path, o.body, o.keepalive));
});

afterEach(() => {
    cleanup();
    forgetTab();
    vi.useRealTimers();
    vi.restoreAllMocks();
});

type Hook = ReturnType<typeof start>['result'];
const write = (result: Hook, patch: Partial<LineDraft>, at = 0) => act(() => result.current.edit({ type: 'line', key: result.current.form.lines[at]?.key ?? '', patch }));

describe('guardar mientras se escribe', () => {
    it('la crea una vez y después manda los cambios con su revisión; cada renglón conserva su identificador', async () => {
        const { result } = start();
        write(result, { name: 'Instalación', price: '100000' });
        write(result, { quantity: '2' });
        expect(sent).toHaveLength(0);
        await wait(900);
        expect(sent).toHaveLength(1);
        expect(sent[0]).toMatchObject({ method: 'POST', path: '/api/w/ws_1/sales-quotes', body: { chat: 'cnv_1', lines: [{ id: null, name: 'Instalación', quantity: '2', price: '100000' }] } });
        expect(sent[0]?.body.client_id).toMatch(/^[0-9a-f-]{36}$/);
        expect(result.current.state.kind).toBe('saved');
        write(result, { price: '120000' });
        await wait(900);
        expect(sent[1]).toMatchObject({ method: 'PUT', path: '/api/w/ws_1/sales-quotes/sqt_1', body: { revision: 1, lines: [{ id: 'sqi_1', price: '120000' }] } });
        await wait(60_000);
        expect(sent).toHaveLength(2);
        expect(recall('quote:cnv_1')).toBeNull();
    });

    it('lo que se propone no cuenta: sin tocar nada no queda un borrador, y al revisarla sí se guarda', async () => {
        const { result } = start();
        act(() => result.current.offer({ type: 'add', lines: [blankLine({ name: 'Pintura', price: '89900' })] }));
        await wait(5000);
        expect(sent).toHaveLength(0);
        expect(result.current.dirty).toBe(false);
        await act(async () => {
            await result.current.save();
        });
        expect(sent).toHaveLength(1);
        expect(result.current.quote?.id).toBe('sqt_1');
    });

    it('lo que se escribe mientras guarda va en la siguiente, de a una', async () => {
        let done: (() => void) | null = null;
        vi.spyOn(http.api, 'post').mockImplementation(async (path: string, body: unknown) => {
            const s = { method: 'POST', path, body: body as Sent['body'], keepalive: false };
            sent.push(s);
            await new Promise<void>((r) => (done = r));
            return { quote: kept(s) };
        });
        const { result } = start();
        write(result, { name: 'Uno', price: '1000' });
        await wait(900);
        expect(result.current.state.kind).toBe('saving');
        act(() => result.current.edit({ type: 'add', lines: [blankLine({ name: 'Dos', price: '2000' })] }));
        await wait(3000);
        expect(sent).toHaveLength(1);
        await act(() => Promise.resolve(done?.()));
        await wait(900);
        expect(sent).toHaveLength(2);
        expect(sent[1]?.body.lines.map((l) => [l.name, l.id])).toEqual([['Uno', 'sqi_1'], ['Dos', null]]);
    });

    it('con algo que no se entiende no guarda, y lo dice; al corregirlo sigue solo', async () => {
        const { result } = start();
        write(result, { name: 'Uno', price: 'mil' });
        await wait(5000);
        expect(sent).toHaveLength(0);
        expect([result.current.wrong.count, result.current.atRisk]).toEqual([1, true]);
        write(result, { price: '1000' });
        await wait(900);
        expect(sent).toHaveLength(1);
        expect(result.current.atRisk).toBe(false);
    });

    it('lo que rechaza el hub queda en su renglón y no se repite hasta que cambie', async () => {
        answer = () => new http.ApiError(422, 'validation', 'Revisa', { 'lines.1.price': 'Escribe el precio.', deposit: 'Muy alto.' });
        const { result } = start();
        write(result, { name: 'Uno', price: '1' });
        act(() => result.current.edit({ type: 'add', lines: [blankLine({ name: 'Dos', price: '2' })] }));
        await wait(900);
        const second = result.current.form.lines[1]?.key ?? '';
        expect(result.current.server).toEqual({ lines: { [second]: { price: 'Escribe el precio.' } }, fields: { deposit: 'Muy alto.' } });
        await wait(20_000);
        expect(sent).toHaveLength(1);
        answer = (s) => kept(s);
        write(result, { price: '3' }, 1);
        act(() => result.current.edit({ type: 'set', patch: { deposit: '10' } }));
        await wait(900);
        expect(sent).toHaveLength(2);
    });
});

describe('sin conexión', () => {
    const offline = () => new http.ApiError(0, 'network', 'Sin conexión');

    it('queda en la pestaña, se reintenta solo y no se crea dos veces', async () => {
        answer = (s, n) => (n === 1 ? offline() : kept(s));
        const { result } = start();
        write(result, { name: 'Uno', price: '1000' });
        await wait(900);
        expect(result.current.state.kind).toBe('offline');
        expect(recall('quote:cnv_1')).toMatchObject({ client: sent[0]?.body.client_id, form: { lines: [{ name: 'Uno' }] } });
        await wait(4000);
        expect(sent).toHaveLength(2);
        expect(sent[1]?.body.client_id).toBe(sent[0]?.body.client_id);
        expect(recall('quote:cnv_1')).toBeNull();
    });

    it('si la primera sí había llegado y ya se escribió otra cosa, lo nuevo no se pierde', async () => {
        const first = kept({ method: 'POST', path: '', keepalive: false, body: { ...input({ lines: [lineData({ id: null, name: 'Uno', price: '1000' })] }) } });
        answer = (s, n) => (n === 1 ? offline() : s.method === 'POST' ? first : kept(s));
        const { result } = start();
        write(result, { name: 'Uno', price: '1000' });
        await wait(900);
        write(result, { price: '2000' });
        await wait(4000);
        expect(sent.map((s) => s.method)).toEqual(['POST', 'POST', 'PUT']);
        expect(sent[2]?.body.lines[0]?.price).toBe('2000');
        expect(result.current.state.kind).toBe('saved');
    });

    it('un cambio que sí llegó, sin su respuesta, no es un conflicto', async () => {
        const opened = detail();
        const mine = kept({ method: 'PUT', path: '', keepalive: false, body: { ...input({ lines: [lineData({ price: '5000' })] }), revision: 1 } });
        answer = (_, n) => (n === 1 ? offline() : new http.ApiError(409, 'server', 'Otra persona la cambió', {}, { reason: 'conflict', quote: mine, changes: [] }));
        const { result } = start({ target: null, quote: opened, initial: fromData(opened.input), memo: 'quote:sqt_1' });
        write(result, { price: '5000' });
        await wait(900);
        await wait(4000);
        expect(sent).toHaveLength(2);
        expect(result.current.conflict).toBeNull();
        expect([result.current.state.kind, result.current.quote?.revision]).toEqual(['saved', 2]);
    });

    it('después de recargar vuelve lo que se estaba escribiendo', async () => {
        answer = offline;
        const before = start();
        write(before.result, { name: 'Uno', price: '1000' });
        await wait(900);
        const client = sent[0]?.body.client_id;
        before.unmount();
        sent = [];
        answer = (s) => kept(s);
        const { result } = start();
        expect(result.current.restored).toBe(true);
        expect(result.current.form.lines[0]?.name).toBe('Uno');
        await wait(900);
        expect(sent[0]?.body.client_id).toBe(client);
    });
});

describe('dos personas con la misma', () => {
    const theirs = detail({ revision: 7, input: input({ lines: [lineData({ name: 'Instalación completa', price: '90000.00' })] }) });
    const taken = () => new http.ApiError(409, 'server', 'Otra persona la cambió', {}, { reason: 'conflict', quote: theirs, changes: ['El total pasó de $90.000 a $120.000.'] });

    it('no guarda encima: dice qué cambiaría y, si se deja la mía, la manda con la revisión de ahora', async () => {
        const opened = detail();
        answer = taken;
        const { result } = start({ target: null, quote: opened, initial: fromData(opened.input), memo: 'quote:sqt_1' });
        write(result, { price: '120000' });
        await wait(900);
        expect(result.current.conflict?.changes).toEqual(['El total pasó de $90.000 a $120.000.']);
        await wait(60_000);
        expect(sent).toHaveLength(1);
        answer = (s) => kept(s);
        await act(() => {
            result.current.resolve('mine');
            return Promise.resolve();
        });
        expect(sent[1]?.body).toMatchObject({ revision: 7, lines: [{ price: '120000' }] });
        expect(result.current.conflict).toBeNull();
    });

    it('ver la suya cambia lo que se edita, y se puede volver a la mía', async () => {
        const opened = detail();
        answer = taken;
        const { result } = start({ target: null, quote: opened, initial: fromData(opened.input), memo: 'quote:sqt_1' });
        write(result, { price: '120000' });
        await wait(900);
        let back: (() => void) | undefined;
        act(() => {
            back = result.current.resolve('theirs');
        });
        expect(result.current.form.lines[0]).toMatchObject({ name: 'Instalación completa', price: '90000' });
        await wait(5000);
        expect(sent).toHaveLength(1);
        answer = (s) => kept(s);
        act(() => back?.());
        await wait(900);
        expect(sent[1]?.body).toMatchObject({ revision: 7, lines: [{ price: '120000' }] });
    });
});

describe('cerrar', () => {
    it('un borrador a medias se guarda solo, y avisa cómo quedó', async () => {
        const left = vi.fn();
        const { result, unmount } = start({ onLeft: left });
        write(result, { name: 'Uno', price: '1000' });
        unmount();
        await wait(0);
        expect(sent).toHaveLength(1);
        expect(sent[0]?.keepalive).toBe(true);
        expect(left).toHaveBeenCalledWith(expect.objectContaining({ id: 'sqt_1' }));
    });

    it('una que el cliente ya tiene no se guarda sola: se pregunta', async () => {
        const opened = detail({ state: 'sent', number: 1042 });
        const { result, unmount } = start({ target: null, quote: opened, initial: fromData(opened.input), memo: 'quote:sqt_1', explicit: true });
        expect(result.current.atRisk).toBe(false);
        write(result, { price: '120000' });
        await wait(20_000);
        expect(sent).toHaveLength(0);
        expect(result.current.atRisk).toBe(true);
        act(() => result.current.discard());
        unmount();
        await wait(0);
        expect(sent).toHaveLength(0);
        expect(recall('quote:sqt_1')).toBeNull();
    });
});
