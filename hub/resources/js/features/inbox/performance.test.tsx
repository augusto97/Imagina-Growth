import { InfiniteQueryObserver, QueryClient, QueryObserver } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { api } from '@/lib/api';
import { keepTime } from '@/lib/intlCache';
import { applyInboxBatch, createEventBatcher, type InboxEventBatch, inboxKeys, type ListFilters, REALTIME_THROTTLE_MS, refreshLive } from './api';
import { chatTime, dayKey, type ListPages, mergeListPages, withFirstPage } from './lib';
import { lazyDialog } from './lazyDialog';
import type { ConversationList, ConversationSummary } from './types';

// Rendimiento de la bandeja (0.42.0, docs/rendimiento.md): el freno de los eventos en tiempo real, lo que pide de nuevo
// cada lote, la hora de los mensajes con el formateador reutilizado y los diálogos que se bajan al abrirse.

const WS = 'ws_1';

describe('freno de los eventos en tiempo real', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    it('el primer evento sale enseguida y los de la ventana se juntan en uno al final', () => {
        const batches: InboxEventBatch[] = [];
        const batcher = createEventBatcher((b) => batches.push(b));

        batcher.push({ conversation: 'cnv_1', reason: 'message' });
        expect(batches).toHaveLength(1);
        expect(batches[0]).toEqual({ lists: true, allChats: false, chats: new Set(['cnv_1']) });

        batcher.push({ conversation: 'cnv_2', reason: 'delivery' });
        batcher.push({ conversation: 'cnv_3', reason: 'delivery' });
        batcher.push({ conversation: 'cnv_2', reason: 'delivery' });
        expect(batches).toHaveLength(1);

        vi.advanceTimersByTime(REALTIME_THROTTLE_MS);
        expect(batches).toHaveLength(2);
        // Solo cambios de estado: la lista no se pide de nuevo, solo esos dos chats.
        expect(batches[1]).toEqual({ lists: false, allChats: false, chats: new Set(['cnv_2', 'cnv_3']) });
    });

    it('un evento sin conversación pide de nuevo las listas y todos los chats', () => {
        const batches: InboxEventBatch[] = [];
        const batcher = createEventBatcher((b) => batches.push(b));
        batcher.push({ conversation: 'cnv_1', reason: 'delivery' });
        batcher.push({});
        vi.advanceTimersByTime(REALTIME_THROTTLE_MS);
        expect(batches[1]).toMatchObject({ lists: true, allChats: true });
    });

    it('pasada la ventana, el siguiente evento vuelve a salir enseguida', () => {
        const batches: InboxEventBatch[] = [];
        const batcher = createEventBatcher((b) => batches.push(b));
        batcher.push({ conversation: 'cnv_1' });
        vi.advanceTimersByTime(REALTIME_THROTTLE_MS + 10);
        batcher.push({ conversation: 'cnv_2' });
        expect(batches).toHaveLength(2);
    });

    it('cancelar descarta lo pendiente (al salir de la bandeja)', () => {
        const flush = vi.fn();
        const batcher = createEventBatcher(flush);
        batcher.push({ conversation: 'cnv_1' });
        batcher.push({ conversation: 'cnv_2' });
        batcher.cancel();
        vi.advanceTimersByTime(REALTIME_THROTTLE_MS * 2);
        expect(flush).toHaveBeenCalledTimes(1);
    });
});

describe('lo que pide de nuevo un lote', () => {
    const invalidated = (qc: QueryClient) => {
        const keys: (readonly unknown[] | undefined)[] = [];
        vi.spyOn(qc, 'invalidateQueries').mockImplementation((filters) => {
            keys.push(filters?.queryKey);
            return Promise.resolve();
        });
        return keys;
    };

    it('un chat con mensajes nuevos: la lista y solo ese chat', () => {
        const qc = new QueryClient();
        const keys = invalidated(qc);
        applyInboxBatch(qc, WS, { lists: true, allChats: false, chats: new Set(['cnv_1']) });
        expect(keys).toEqual([inboxKeys.lists(WS), inboxKeys.detail(WS, 'cnv_1')]);
    });

    it('sin conversación: las listas y todos los chats guardados', () => {
        const qc = new QueryClient();
        const keys = invalidated(qc);
        applyInboxBatch(qc, WS, { lists: true, allChats: true, chats: new Set(['cnv_1']) });
        expect(keys).toEqual([inboxKeys.lists(WS), inboxKeys.details(WS)]);
    });

    it('lo programado del chat se pide de nuevo solo si cambió (0.84.0)', () => {
        const qc = new QueryClient();
        const keys = invalidated(qc);
        const batcher = createEventBatcher((b) => applyInboxBatch(qc, WS, b), 0);
        batcher.push({ conversation: 'cnv_1', reason: 'inbound' });
        expect(keys).not.toContainEqual(inboxKeys.later(WS, 'cnv_1'));
        keys.length = 0;
        batcher.push({ conversation: 'cnv_2', reason: 'scheduled' });
        expect(keys).toContainEqual(inboxKeys.later(WS, 'cnv_2'));
    });

    it('solo estados de mensajes: ni la lista ni otros chats', () => {
        const qc = new QueryClient();
        const keys = invalidated(qc);
        applyInboxBatch(qc, WS, { lists: false, allChats: false, chats: new Set(['cnv_2']) });
        expect(keys).toEqual([inboxKeys.detail(WS, 'cnv_2')]);
    });
});

/** Un chat de la lista cuyo último mensaje fue a las 10 y tantos minutos. */
const chat = (id: string, minute: number) => ({ id, last_message_at: `2026-12-23T10:${String(minute).padStart(2, '0')}:00+00:00` }) as ConversationSummary;
const page = (data: ConversationSummary[], next: string | null): ConversationList => ({ data, next_before: next, counts: { mine: 0, unassigned: 0, unread: 0 } });
const ids = (list: ListPages | null) => (list ? mergeListPages(list).data.map((c) => c.id) : null);

describe('un aviso con varias páginas cargadas solo pide la primera (0.84.0)', () => {
    // Nueve chats de a tres por página, del más reciente (a) al más viejo (i).
    const list: ListPages = {
        pages: [page([chat('a', 59), chat('b', 58), chat('c', 57)], '1'), page([chat('d', 56), chat('e', 55), chat('f', 54)], '2'), page([chat('g', 53), chat('h', 52), chat('i', 51)], null)],
        pageParams: [null, '1', '2'],
    };

    it('el chat que sube no se repite y el que ya no cabe en la primera pasa a la segunda', () => {
        const next = withFirstPage(list, page([{ ...chat('h', 59), id: 'h', last_message_at: '2026-12-23T11:00:00+00:00' }, chat('a', 59), chat('b', 58)], '1b'), new Set(['h']));
        expect(ids(next)).toEqual(['h', 'a', 'b', 'c', 'd', 'e', 'f', 'g', 'i']);
        expect(next?.pageParams).toEqual(list.pageParams);
    });

    it('el que se cerró sale de la lista', () => {
        expect(ids(withFirstPage(list, page([chat('a', 59), chat('c', 57), chat('d', 56)], '1b'), new Set(['b'])))).toEqual(['a', 'c', 'd', 'e', 'f', 'g', 'h', 'i']);
    });

    it('si cambió uno de más abajo o entraron tantos que puede faltar alguno, se pide completa', () => {
        const same = page([chat('a', 59), chat('b', 58), chat('c', 57)], '1');
        expect(withFirstPage(list, same, new Set(['h']))).toBeNull();
        expect(withFirstPage(list, page([chat('x', 59), chat('y', 59), chat('z', 59)].map((c) => ({ ...c, last_message_at: '2026-12-23T11:00:00+00:00' })), '9'), new Set())).toBeNull();
        expect(withFirstPage({ pages: [same], pageParams: [null] }, same, new Set())).toBeNull();
    });

    it('si ya caben todos en una página, queda una', () => {
        expect(withFirstPage(list, page([chat('a', 59)], null), new Set())?.pages).toHaveLength(1);
    });

    it('un mensaje nuevo hace una petición, no una por página', async () => {
        const filters: ListFilters = { view: 'all', status: 'open', q: '', label: '', intent: '', channel: '' };
        let first = list.pages[0];
        const get = vi.spyOn(api, 'get').mockImplementation((path: string) => Promise.resolve((path.includes('before=1') ? list.pages[1] : path.includes('before=2') ? list.pages[2] : first) as never));
        const qc = new QueryClient();
        const observer = new InfiniteQueryObserver(qc, {
            queryKey: inboxKeys.list(WS, filters),
            queryFn: ({ pageParam }: { pageParam: string | null }) => api.get<ConversationList>(`/lista?${pageParam ? `before=${pageParam}` : ''}`),
            initialPageParam: null as string | null,
            getNextPageParam: (last: ConversationList) => last.next_before ?? undefined,
        });
        const stop = observer.subscribe(() => undefined);
        await vi.waitFor(() => expect(observer.getCurrentResult().isSuccess).toBe(true));
        await observer.fetchNextPage();
        await observer.fetchNextPage();
        get.mockClear();

        first = page([{ ...chat('g', 0), last_message_at: '2026-12-23T11:00:00+00:00' }, chat('a', 59), chat('b', 58)], '1b');
        applyInboxBatch(qc, WS, { lists: true, allChats: false, chats: new Set(['g']) });
        await vi.waitFor(() => expect(ids(observer.getCurrentResult().data as ListPages)?.[0]).toBe('g'));
        expect(get).toHaveBeenCalledTimes(1);

        // Se cerró uno de la tercera página: se piden las tres.
        get.mockClear();
        applyInboxBatch(qc, WS, { lists: true, allChats: false, chats: new Set(['h']) });
        await vi.waitFor(() => expect(get).toHaveBeenCalledTimes(4));
        stop();
        get.mockRestore();
    });
});

describe('en una ráfaga la lista no se congela (0.84.0)', () => {
    beforeEach(() => vi.useFakeTimers());
    afterEach(() => vi.useRealTimers());

    /** Una consulta que tarda `ms`, con lo que ya llegó al hub cuando salió la petición. */
    function slowList(ms: number) {
        const state = { arrived: 0, asked: 0, canceled: 0, seen: [] as number[] };
        const qc = new QueryClient();
        const observer = new QueryObserver(qc, {
            queryKey: inboxKeys.lists(WS),
            queryFn: ({ signal }) => {
                state.asked++;
                const value = state.arrived;
                return new Promise<number>((resolve, reject) => {
                    const timer = setTimeout(() => resolve(value), ms);
                    signal.addEventListener('abort', () => {
                        state.canceled++;
                        clearTimeout(timer);
                        reject(new DOMException('', 'AbortError'));
                    });
                });
            },
        });
        const stop = observer.subscribe((r) => {
            if (r.data !== undefined && state.seen[state.seen.length - 1] !== r.data) state.seen.push(r.data);
        });
        return { state, qc, stop };
    }

    it('con mensajes cada 0,4 s y un celular que tarda 0,9 s, se actualiza durante la ráfaga y termina al día', async () => {
        const { state, qc, stop } = slowList(900);
        const batcher = createEventBatcher((b) => applyInboxBatch(qc, WS, b));
        await vi.advanceTimersByTimeAsync(1000);
        for (let i = 1; i <= 20; i++) {
            state.arrived = i;
            batcher.push({ conversation: `cnv_${i}`, reason: 'inbound' });
            await vi.advanceTimersByTimeAsync(400);
        }
        expect(state.canceled).toBe(0);
        expect(state.seen.length).toBeGreaterThan(5);

        await vi.advanceTimersByTimeAsync(3000);
        expect(state.seen[state.seen.length - 1]).toBe(20);
        stop();
    });

    it('si ya venía una petición de antes del aviso, se pide otra al terminar; y una que nunca llega se suelta', async () => {
        const { state, qc, stop } = slowList(500);
        state.arrived = 1; // la primera carga salió antes
        void refreshLive(qc, inboxKeys.lists(WS));
        await vi.advanceTimersByTimeAsync(1100);
        expect(state.asked).toBe(2);
        expect(state.seen).toEqual([0, 1]);
        stop();

        const dead = slowList(3_600_000);
        void refreshLive(dead.qc, inboxKeys.lists(WS));
        await vi.advanceTimersByTimeAsync(20_100);
        expect(dead.state.canceled).toBeGreaterThan(0);
        dead.stop();
    });
});

describe('hora y día de los mensajes', () => {
    it('da lo mismo que el formateador de siempre, sin que la hora se parta', () => {
        const iso = '2026-12-14T20:05:00Z';
        const expected = new Date(iso).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: 'America/Bogota' });
        expect(chatTime(iso, 'es-CO', 'America/Bogota')).toBe(keepTime(expected));
        expect(dayKey(iso, 'America/Bogota')).toBe('2026-12-14');
        expect(dayKey('2026-12-15T03:00:00Z', 'America/Bogota')).toBe('2026-12-14');
    });

    it('sin fecha o con una fecha inválida no muestra nada', () => {
        expect(chatTime(null, 'es-CO')).toBe('');
        expect(chatTime('no es fecha', 'es-CO')).toBe('');
        expect(dayKey('no es fecha')).toBe('');
    });
});

describe('diálogos que se bajan al abrirse', () => {
    function Fake({ open }: { open: boolean; onOpenChange: (open: boolean) => void }) {
        return <p>{open ? 'abierto' : 'cerrado'}</p>;
    }

    it('cerrado no baja nada; al abrirse se baja una vez y queda montado', async () => {
        const load = vi.fn(() => Promise.resolve(Fake));
        const LazyFake = lazyDialog(load);
        const onOpenChange = vi.fn();
        const { rerender } = render(<LazyFake open={false} onOpenChange={onOpenChange} />);
        expect(load).not.toHaveBeenCalled();
        expect(screen.queryByText('cerrado')).toBeNull();

        rerender(<LazyFake open onOpenChange={onOpenChange} />);
        expect(await screen.findByText('abierto')).toBeInTheDocument();

        // Cerrado otra vez sigue montado (el cierre se anima) y no se vuelve a pedir el archivo.
        act(() => rerender(<LazyFake open={false} onOpenChange={onOpenChange} />));
        expect(screen.getByText('cerrado')).toBeInTheDocument();
        expect(load).toHaveBeenCalledTimes(1);
    });
});
