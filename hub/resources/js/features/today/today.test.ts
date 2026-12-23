import { describe, expect, it } from 'vitest';
import texts from '@/locales/es-CO/today.json';
import { canSend, chatLink, groupByKind, kindLabelKey, lastMessageLine, missingKinds, MOST, neighbors, nextKey, pickKey, placeOf, telLink, totalItems, whenShort } from './logic';
import { TODAY_KINDS, type TodayItem, type TodayKind } from './types';

const LIMITS = Object.fromEntries(TODAY_KINDS.map((k) => [k, 5])) as Record<TodayKind, number>;

const item = (key: string, kind: TodayItem['kind']): TodayItem => ({ key, kind, since: null, due_at: null, days: null, overdue: false, lead: null, task: null, owner: null });

type Tree = { [key: string]: string | Tree };

function has(path: string): boolean {
    let node: string | Tree = texts;
    for (const part of path.split('.')) {
        if (typeof node !== 'object' || !(part in node)) return false;
        node = node[part] as string | Tree;
    }
    return typeof node === 'string';
}

describe('Hoy', () => {
    it('agrupa en el orden de urgencia y omite los grupos vacíos', () => {
        const groups = groupByKind([item('s', 'stale'), item('r', 'reply'), item('t', 'task'), item('r2', 'reply')], {}, { stale: 1, reply: 2, task: 1, no_show: 0 }, LIMITS);
        expect(groups.map((g) => g.kind)).toEqual(['reply', 'task', 'stale']);
        expect(groups[0]?.rows.map((i) => i.key)).toEqual(['r', 'r2']);
        expect(groups.every((g) => !g.loading)).toBe(true);
    });

    it('pide aparte solo los motivos que muestran más de lo que llegó (0.84.0)', () => {
        const here = [item('r', 'reply'), item('s', 'stale')];
        const counts = { reply: 60, stale: 1 };
        expect(missingKinds(here, counts, { ...LIMITS, reply: 1 })).toEqual([]);
        expect(missingKinds(here, counts, LIMITS)).toEqual([{ kind: 'reply', limit: 5 }]);
        expect(missingKinds(here, counts, { ...LIMITS, reply: 5000 })).toEqual([{ kind: 'reply', limit: MOST }]);
        const [reply] = groupByKind(here, {}, counts, LIMITS);
        expect(reply).toMatchObject({ total: 60, loading: true });
        expect(groupByKind(here, { reply: Array.from({ length: 5 }, (_, i) => item(`r${i}`, 'reply')) }, counts, LIMITS)[0]).toMatchObject({ loading: false, limit: 5 });
    });

    it('solo deja enviar con texto y con un canal disponible', () => {
        expect(canSend('Hola', 'text')).toBe(true);
        expect(canSend('   ', 'text')).toBe(false);
        expect(canSend('Hola', 'none')).toBe(false);
        expect(canSend('Hola', undefined)).toBe(false);
        expect(canSend('x'.repeat(1001), 'email')).toBe(false);
    });

    it('cuenta el total', () => {
        expect(totalItems({ reply: 1, first_contact: 2, task: 0, next_step: 3, stale: 1 })).toBe(7);
        expect(totalItems({ reply: 1, confirm_booking: 2, no_show: 1 })).toBe(4);
        expect(totalItems(undefined)).toBe(0);
    });

    it('tiene texto para cada tipo de ítem y cada camino de envío', () => {
        const missing = [...TODAY_KINDS.map(kindLabelKey), ...['text', 'template', 'email', 'none'].map((m) => `today.reach.${m}`)].filter((k) => !has(k));
        expect(missing).toEqual([]);
    });

    it('lleva al chat de la persona, llama solo a un número que se pueda marcar y dice qué escribió', () => {
        expect(chatLink('ws_1', 'ct_9')).toBe('/w/ws_1/bandeja?contacto=ct_9');
        expect(telLink('+57 300 123 4567')).toBe('tel:+573001234567');
        expect(telLink('300-123')).toBeNull();
        expect(telLink(null)).toBeNull();
        expect(lastMessageLine({ text: '¿Tienen cita el sábado?', type: 'text', at: null, channel: 'whatsapp' })).toEqual({ text: '¿Tienen cita el sábado?' });
        expect(lastMessageLine({ text: null, type: 'voice', at: null, channel: 'whatsapp' })).toEqual({ media: 'audio' });
        expect(lastMessageLine({ text: null, type: 'raro', at: null, channel: 'whatsapp' })).toEqual({ media: 'file' });
        expect(lastMessageLine(null)).toBeNull();
        const media = ['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts', 'file'].map((m) => `today.chat.media.${m}`).filter((k) => !has(k));
        expect(media).toEqual([]);
    });

    it('pone las citas en su lugar de urgencia', () => {
        const groups = groupByKind([item('n', 'no_show'), item('b', 'confirm_booking'), item('r', 'reply'), item('s', 'stale')], {}, { no_show: 1, confirm_booking: 1, reply: 1, stale: 1 }, LIMITS);
        expect(groups.map((g) => g.kind)).toEqual(['reply', 'confirm_booking', 'no_show', 'stale']);
    });
});

describe('plan del día (0.61.0)', () => {
    const list = [item('a', 'reply'), item('b', 'reply'), item('c', 'stale')];

    it('abre el elegido si sigue en la lista y si no el primero', () => {
        expect(pickKey(list, 'b')).toBe('b');
        expect(pickKey(list, 'zz')).toBe('a');
        expect(pickKey(list, null)).toBe('a');
        expect(pickKey([], null)).toBeNull();
    });

    it('al resolver uno pasa al de abajo, o al de arriba si era el último', () => {
        expect(nextKey(list, 'a')).toBe('b');
        expect(nextKey(list, 'c')).toBe('b');
        expect(nextKey([item('solo', 'task')], 'solo')).toBeNull();
        expect(nextKey(list, 'ya-no-esta')).toBe('a');
    });

    it('sabe el anterior y el siguiente', () => {
        expect(neighbors(list, 'b')).toEqual({ prev: 'a', next: 'c' });
        expect(neighbors(list, 'a')).toEqual({ prev: null, next: 'b' });
        expect(neighbors(list, null)).toEqual({ prev: null, next: null });
    });

    it('el lugar del abierto cuenta también lo que está plegado arriba (0.84.0)', () => {
        const groups = groupByKind([...['r1', 'r2'].map((k) => item(k, 'reply')), item('s1', 'stale')], {}, { reply: 20, stale: 30 }, { ...LIMITS, reply: 2, stale: 1 });
        expect(placeOf(groups, 'r2')).toBe(2);
        expect(placeOf(groups, 's1')).toBe(21);
        expect(placeOf(groups, 'ya-no-esta')).toBe(0);
        expect(placeOf(groups, null)).toBe(0);
    });

    it('la fecha corta dice el año solo si no es este', () => {
        const now = new Date('2026-12-23T15:00:00Z');
        expect(whenShort('2026-12-03T15:00:00Z', 'es-CO', 'America/Bogota', now)).toBe('3 de diciembre');
        expect(whenShort('2025-12-03T15:00:00Z', 'es-CO', 'America/Bogota', now)).toBe('3 de diciembre de 2025');
        // En la zona del negocio: a las 2 a. m. en UTC todavía es el día anterior.
        expect(whenShort('2026-12-03T02:00:00Z', 'es-CO', 'America/Bogota', now)).toBe('2 de diciembre');
        expect(whenShort(null, 'es-CO', 'America/Bogota', now)).toBe('');
    });
});
