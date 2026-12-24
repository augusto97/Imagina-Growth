import { beforeAll, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { type BulkSend, endText, pollEvery, progressOf, sendTime, stripOf } from './sends';

/* Cómo se dice en qué va una respuesta rápida que se mandó a varios chats (0.88.0). */

const send = (over: Partial<BulkSend> = {}): BulkSend => ({
    id: 'ibs_1', status: 'done', title: 'Se demora', total: 15, to: 12, sent: 12, waiting: 0, not: [], missing: [], created_at: '2026-12-10T15:00:00Z', finished_at: '2026-12-10T15:00:20Z', ...over,
});

beforeAll(async () => {
    await i18n.changeLanguage('es-CO');
});

describe('el envío a varios chats', () => {
    it('está a la vista mientras sale y, al terminar, solo si algo no salió y no se ha visto', () => {
        expect(stripOf(null, null)).toBeNull();
        expect(stripOf(send({ status: 'running', sent: 3, waiting: 9, finished_at: null }), null)).toBe('running');
        expect(stripOf(send({ status: 'stopped', sent: 3, waiting: 1, finished_at: null }), null)).toBe('stopping');
        expect(stripOf(send(), null)).toBeNull();
        expect(stripOf(send({ sent: 11 }), null)).toBe('missed');
        expect(stripOf(send({ sent: 11 }), 'ibs_1')).toBeNull();
        expect(stripOf(send({ missing: [{ text: 'Mateo ya no está en el equipo', count: 12 }] }), 'ibs_0')).toBe('missed');
    });

    it('cuenta los que ya pasaron, también los que no salieron', () => {
        expect(progressOf(send({ status: 'running', sent: 6, waiting: 5, finished_at: null }))).toEqual({ done: 7, to: 12 });
    });

    it('pregunta seguido mientras sale, un rato más por si el canal lo rechaza después, y para', () => {
        const end = Date.parse('2026-12-10T15:00:20Z');
        expect(pollEvery(send({ finished_at: null }), end)).toBe(2000);
        expect(pollEvery(send(), end + 5_000)).toBe(10_000);
        expect(pollEvery(send(), end + 90_000)).toBe(false);
        expect(pollEvery(null, end)).toBe(false);
    });

    it('al terminar dice a cuántos salió, si lo pararon y lo que faltó', () => {
        const text = (over: Partial<BulkSend>) => endText(send(over), i18n.t);
        expect(text({})).toEqual({ title: 'Listo: el mensaje salió a 12 chats', ok: true });
        expect(text({ to: 1, sent: 1 })).toEqual({ title: 'Listo: el mensaje salió a 1 chat', ok: true });
        expect(text({ sent: 11 })).toEqual({ title: 'El mensaje salió a 11 de 12 chats', ok: false });
        expect(text({ sent: 0 })).toEqual({ title: 'El mensaje no salió a ningún chat', ok: false });
        expect(text({ status: 'stopped', sent: 4 })).toEqual({ title: 'Lo paraste: el mensaje salió a 4 de 12 chats', ok: false });
        expect(text({ status: 'stopped', sent: 0 })).toEqual({ title: 'Lo paraste: no salió ningún mensaje', ok: false });
        // «Parar» cuando ya iba saliendo el último: salieron todos.
        expect(text({ status: 'stopped' })).toEqual({ title: 'Listo: el mensaje salió a 12 chats', ok: true });
        expect(text({ missing: [{ text: 'Mateo ya no está en el equipo', count: 12 }] })).toEqual({ title: 'El mensaje salió a 12 chats, pero faltó algo', ok: false });
    });

    it('dice cuánto tarda sin ponerse exacto', () => {
        expect(sendTime(3, i18n.t)).toBe('unos segundos');
        expect(sendTime(12, i18n.t)).toBe('unos 20 segundos');
        expect(sendTime(50, i18n.t)).toBe('unos 50 segundos');
        expect(sendTime(55, i18n.t)).toBe('un minuto');
        expect(sendTime(100, i18n.t)).toBe('unos 2 minutos');
    });
});
