import { QueryClient } from '@tanstack/react-query';
import { act, render, screen } from '@testing-library/react';
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { applyInboxBatch, createEventBatcher, type InboxEventBatch, inboxKeys, REALTIME_THROTTLE_MS } from './api';
import { chatTime, dayKey } from './lib';
import { lazyDialog } from './lazyDialog';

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

    it('solo estados de mensajes: ni la lista ni otros chats', () => {
        const qc = new QueryClient();
        const keys = invalidated(qc);
        applyInboxBatch(qc, WS, { lists: false, allChats: false, chats: new Set(['cnv_2']) });
        expect(keys).toEqual([inboxKeys.detail(WS, 'cnv_2')]);
    });
});

describe('hora y día de los mensajes', () => {
    it('da lo mismo que el formateador de siempre', () => {
        const iso = '2026-12-14T20:05:00Z';
        const expected = new Date(iso).toLocaleTimeString('es-CO', { hour: 'numeric', minute: '2-digit', timeZone: 'America/Bogota' });
        expect(chatTime(iso, 'es-CO', 'America/Bogota')).toBe(expected);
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
