import { beforeAll, describe, expect, it } from 'vitest';
import i18n from '@/lib/i18n';
import { keepTime } from '@/lib/intlCache';
import type { ClockContext } from '../teamStatus';
import { type BulkNames, type BulkRequest, type BulkResult, bulkText, keepsPicks, shortTime, undoText } from './results';

const clock = (): ClockContext => ({ t: i18n.t, locale: 'es-CO', timeZone: 'America/Bogota', now: new Date('2026-11-17T20:00:00Z') });
const result = (over: Partial<BulkResult> = {}): BulkResult => ({ done: 18, skipped: [], missing: [], undo: 'x', queued: 0, ...over });

describe('lo que dice el aviso al terminar', () => {
    beforeAll(async () => {
        await i18n.changeLanguage('es-CO');
    });

    it('dice qué pasó con cada acción, en singular y en plural', () => {
        const title = (request: BulkRequest, names: BulkNames, done = 18) => bulkText(request, result({ done }), names, clock()).title;
        expect(title({ action: 'close' }, {})).toBe('18 chats cerrados');
        expect(title({ action: 'close' }, {}, 1)).toBe('1 chat cerrado');
        expect(title({ action: 'close', outcome: 'sold' }, { name: 'Vendido' })).toBe('18 chats cerrados: Vendido');
        expect(title({ action: 'close', outcome: 'sold' }, { name: 'Vendido' }, 1)).toBe('1 chat cerrado: Vendido');
        expect(title({ action: 'assign', user_id: 'usr_1' }, { me: true, name: 'Laura' })).toBe('Te asignaste 18 chats');
        expect(title({ action: 'assign', user_id: 'usr_2' }, { name: 'Mateo' }, 1)).toBe('1 chat para Mateo');
        expect(title({ action: 'assign', user_id: null }, {})).toBe('18 chats quedaron sin asignar');
        expect(title({ action: 'assign', team_id: 'itm_1' }, { name: 'Logística' })).toBe('18 chats pasaron a Logística');
        expect(title({ action: 'labels', labels_add: ['VIP'], labels_remove: [] }, {})).toBe('Cambiaste las etiquetas de 18 chats');
        expect(title({ action: 'read' }, {})).toBe('18 chats marcados como leídos');
        expect(title({ action: 'give_back' }, {})).toBe('La IA vuelve a atender 18 chats');
        expect(title({ action: 'quick_reply', quick_reply_id: 'qrp_1' }, { name: 'Pedido demorado' })).toBe('Usaste «Pedido demorado» en 18 chats');
    });

    it('al posponer dice cuándo vuelven, en la hora del negocio', () => {
        expect(bulkText({ action: 'snooze', preset: 'tomorrow_9' }, result({ until: '2026-11-18T14:00:00+00:00' }), {}, clock()).title).toBe(keepTime('18 chats pospuestos: vuelven mañana a las 9:00 a. m.'));
        expect(bulkText({ action: 'snooze', preset: 'in_1h' }, result({ done: 1, until: '2026-11-17T21:00:00+00:00' }), {}, clock()).title).toBe(keepTime('1 chat pospuesto: vuelve a las 4:00 p. m.'));
    });

    it('en el menú, la hora corta: la de hoy sin el día', () => {
        expect(shortTime('2026-11-17T21:00:00+00:00', clock())).toBe(keepTime('4:00 p. m.'));
        expect(shortTime('2026-11-18T14:00:00+00:00', clock())).toBe(keepTime('mié 18, 9:00 a. m.'));
        // Ya es mañana en UTC, pero en el negocio sigue siendo hoy.
        expect(shortTime('2026-11-18T03:30:00+00:00', clock())).toBe(keepTime('10:30 p. m.'));
    });

    it('dice cuántos siguen igual y por qué, con uno o con varios motivos', () => {
        const detail = (skipped: BulkResult['skipped'], over: Partial<BulkResult> = {}) => bulkText({ action: 'close' }, result({ skipped, ...over }), { name: 'Logística' }, clock()).detail;
        expect(detail([])).toBeUndefined();
        expect(detail([{ reason: 'closed', count: 2 }])).toBe('2 siguen igual: ya estaban cerrados.');
        expect(detail([{ reason: 'taken', count: 1 }])).toBe('1 sigue igual: lo tomó otra persona.');
        expect(detail([{ reason: 'closed', count: 2 }, { reason: 'taken', count: 1 }])).toBe('3 siguen igual: 2 ya estaban cerrados y 1 lo tomó otra persona.');
        expect(detail([], { queued: 3 })).toBe('3 esperan en la cola de Logística: ahora nadie de ese equipo puede recibirlos.');
        expect(detail([], { missing: [{ text: 'No está en el embudo Ventas', count: 12 }] })).toBe('No está en el embudo Ventas (12 chats).');
    });

    it('si no cambió ninguno lo dice, con el motivo y sin «Deshacer» que valga', () => {
        const text = bulkText({ action: 'close' }, result({ done: 0, undo: null, skipped: [{ reason: 'closed', count: 2 }] }), {}, clock());
        expect(text).toEqual({ title: 'No cambió ningún chat', detail: 'Ya estaban cerrados.' });
        expect(keepsPicks({ action: 'close' }, { done: 0 })).toBe(true);
    });

    it('al deshacer dice cuántos volvieron y cuántos no', () => {
        expect(undoText({ undone: 18, kept: 0 }, clock())).toEqual({ title: '18 chats volvieron a como estaban', detail: undefined });
        expect(undoText({ undone: 16, kept: 2 }, clock())).toEqual({ title: '16 chats volvieron a como estaban', detail: '2 no: alguien ya los cambió.' });
        expect(undoText({ undone: 0, kept: 2 }, clock())).toEqual({ title: 'No se deshizo nada: alguien ya cambió esos chats.' });
    });

    it('etiquetar o marcar como leídos deja la selección para hacer algo más; lo demás la termina', () => {
        expect(keepsPicks({ action: 'labels', labels_add: ['VIP'], labels_remove: [] }, { done: 3 })).toBe(true);
        expect(keepsPicks({ action: 'read' }, { done: 3 })).toBe(true);
        expect(keepsPicks({ action: 'close' }, { done: 3 })).toBe(false);
        expect(keepsPicks({ action: 'assign', user_id: 'usr_1' }, { done: 3 })).toBe(false);
    });
});
