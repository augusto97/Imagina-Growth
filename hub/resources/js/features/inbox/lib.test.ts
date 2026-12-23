import type { TFunction } from 'i18next';
import { describe, expect, it } from 'vitest';
import {
    accountsNeedingAttention,
    aiChatState,
    aiKeepsAfterHandoff,
    applyQuickReply,
    chatWhen,
    composerMode,
    dayKey,
    draftFor,
    eventLine,
    formatDuration,
    formatLeft,
    handoffReasonKey,
    initials,
    keepDraft,
    matchQuickReplies,
    labelChoices,
    previewAuthor,
    quickReplyQuery,
    sellsOnline,
    textRoom,
    timeline,
    waitingMinutes,
    windowLeft,
} from './lib';
import type { ChatEvent, ChatMessage } from './types';

const envio = {
    id: 'qr_1',
    shortcut: 'envio',
    title: 'Envíos',
    body: 'Enviamos a todo el país en 2 a 4 días.',
};
const replies = [
    envio,
    {
        id: 'qr_2',
        shortcut: 'pago',
        title: 'Medios de pago',
        body: 'Recibimos PSE, Nequi y contraentrega.',
    },
];

describe('bandeja', () => {
    it('cuenta lo que le queda a la ventana de 24 h', () => {
        const now = new Date('2026-11-17T15:00:00Z');
        expect(windowLeft('2026-11-18T14:30:00Z', now)).toBe(23.5 * 3600_000);
        expect(windowLeft('2026-11-17T14:00:00Z', now)).toBe(0);
        expect(windowLeft(null, now)).toBe(0);
        expect(formatLeft(23.5 * 3600_000)).toEqual({ hours: 23, minutes: 30 });
    });

    it('formatea duraciones cortas y largas', () => {
        expect(formatDuration(45)).toBe('45 s');
        expect(formatDuration(120)).toBe('2 min');
        expect(formatDuration(5400)).toBe('1 h 30 min');
        expect(formatDuration(3 * 86400)).toBe('3 d');
        expect(formatDuration(null)).toBe('—');
    });

    it('respuestas rápidas con /atajo al final del texto', () => {
        expect(quickReplyQuery('Hola /env')).toBe('env');
        expect(quickReplyQuery('/')).toBe('');
        expect(quickReplyQuery('precio 1/2')).toBeNull();
        expect(matchQuickReplies(replies, 'env').map((r) => r.id)).toEqual(['qr_1']);
        expect(matchQuickReplies(replies, 'medios').map((r) => r.id)).toEqual(['qr_2']);
        expect(applyQuickReply('Claro. /env', envio)).toBe('Claro. Enviamos a todo el país en 2 a 4 días.');
    });

    it('etiquetas (0.81.0): las del chat primero, las del equipo después, y crear solo si no hay una igual', () => {
        expect(labelChoices(['vip'], ['mayorista', 'vip', 'garantía'], '')).toEqual({ options: ['vip', 'mayorista', 'garantía'], create: null });
        // Sin tildes ni mayúsculas: «Garantia» es la que ya existe.
        expect(labelChoices(['vip'], ['mayorista', 'garantía'], ' Garantia ')).toEqual({ options: ['garantía'], create: null });
        expect(labelChoices([], ['mayorista de Cali', 'mayorista'], 'mayorista').options[0]).toBe('mayorista');
        expect(labelChoices([], ['mayorista'], ' cliente   nuevo ')).toEqual({ options: [], create: 'cliente nuevo' });
    });

    it('quién escribió el último mensaje (0.81.0): «Tú» solo si fui yo', () => {
        const out = { direction: 'out' as const, text: 'Hola', at: null };
        expect(previewAuthor({ ...out, author: { kind: 'me', name: 'Ana Ríos' } })).toEqual({ key: 'inbox.list.you' });
        expect(previewAuthor({ ...out, author: { kind: 'user', name: 'Sofía Mejía' } })).toEqual({ name: 'Sofía' });
        expect(previewAuthor({ ...out, author: { kind: 'auto', name: null } })).toEqual({ key: 'inbox.list.byAuto' });
        expect(previewAuthor({ ...out, author: { kind: 'phone', name: null } })).toEqual({ key: 'inbox.list.byPhone' });
        expect(previewAuthor({ ...out, by: 'ai', author: null })).toEqual({ key: 'inbox.list.byAi' });
        // Sin saber quién fue, no se dice que fuiste tú.
        expect(previewAuthor(out)).toBeNull();
        expect(previewAuthor({ ...out, direction: 'in' })).toBeNull();
    });
});

describe('chatWhen (0.79.0): la hora de la pausa dice el día', () => {
    const words: Record<string, string> = { 'inbox.when.today': 'a las {{time}}', 'inbox.when.tomorrow': 'mañana a las {{time}}', 'inbox.when.date': 'el {{date}} a las {{time}}' };
    const t = ((key: string, o: Record<string, string>) => (words[key] ?? key).replace('{{time}}', o.time ?? '').replace('{{date}}', o.date ?? '')) as unknown as TFunction;
    const now = new Date('2026-12-22T19:20:00Z'); // 2:20 p. m. en Bogotá
    const when = (iso: string) => chatWhen(iso, 'es-CO', 'America/Bogota', now, t).replace(/\u00a0|\u202f/g, ' ');

    it('hoy, mañana (también a la misma hora) y otro día, en la zona del negocio', () => {
        expect(when('2026-12-22T21:17:00Z')).toBe('a las 4:17 p. m.');
        expect(when('2026-12-23T19:17:00Z')).toBe('mañana a las 2:17 p. m.');
        expect(when('2026-12-23T03:00:00Z')).toBe('a las 10:00 p. m.'); // en UTC ya es mañana
        expect(when('2026-12-24T19:17:00Z')).toMatch(/^el jue.* 24.*dic.* a las 2:17 p\. m\.$/);
    });
});

describe('composerMode (Messenger e Instagram, Fase 5)', () => {
    const now = new Date('2026-11-17T15:00:00Z');
    const inWindow = '2026-11-17T20:00:00Z';
    const past = '2026-11-16T15:00:00Z';

    it('dentro de la ventana se escribe libre en los tres canales', () => {
        for (const channel of ['whatsapp', 'messenger', 'instagram'] as const) {
            expect(composerMode({ channel, window_state: 'open', window_expires_at: inWindow }, now)).toBe('free');
        }
    });

    it('fuera de la ventana: plantilla en WhatsApp y solo una persona en Messenger e Instagram hasta 7 días', () => {
        expect(composerMode({ channel: 'whatsapp', window_state: 'closed', window_expires_at: past }, now)).toBe('template');
        expect(composerMode({ channel: 'messenger', window_state: 'human_agent', window_expires_at: past }, now)).toBe('human');
        expect(composerMode({ channel: 'messenger', window_state: 'closed', window_expires_at: past }, now)).toBe('none');
        expect(composerMode({ channel: 'instagram', window_state: 'human_agent', window_expires_at: past }, now)).toBe('human');
        expect(composerMode({ channel: 'instagram', window_state: 'closed', window_expires_at: past }, now)).toBe('none');
    });

    it('si la ventana vence con la pantalla abierta, cambia sin esperar al servidor', () => {
        expect(composerMode({ channel: 'messenger', window_state: 'open', window_expires_at: past }, now)).toBe('human');
        expect(composerMode({ channel: 'instagram', window_state: 'open', window_expires_at: past }, now)).toBe('human');
    });
});

describe('borradores del editor (celular: volver a la lista no pierde lo escrito)', () => {
    it('guardan el texto y el modo por conversación y olvidan los vacíos', () => {
        expect(draftFor('cnv_1')).toEqual({ text: '', mode: 'customer' });
        keepDraft('cnv_1', 'Hola, ¿te sirve la talla M?', 'customer');
        keepDraft('cnv_2', 'No le den más descuento', 'note');
        expect(draftFor('cnv_1')).toEqual({ text: 'Hola, ¿te sirve la talla M?', mode: 'customer' });
        expect(draftFor('cnv_2')).toEqual({ text: 'No le den más descuento', mode: 'note' });
        keepDraft('cnv_1', '   ', 'note');
        expect(draftFor('cnv_1')).toEqual({ text: '', mode: 'customer' });
        expect(draftFor('cnv_2').mode).toBe('note');
    });

    it('dice qué cuentas hay que reconectar, las iniciales del avatar y el día de cada mensaje', () => {
        const wa = { id: 'cha_1', channel: 'whatsapp' as const, name: 'WhatsApp', identity: '+57 300', status: 'active' as const };
        expect(accountsNeedingAttention([wa, { ...wa, id: 'cha_2', status: 'disconnected' }, { ...wa, id: 'cha_3', status: 'error' }]).map((a) => a.id)).toEqual(['cha_2', 'cha_3']);
        expect(accountsNeedingAttention(undefined)).toEqual([]);
        expect(initials('Luisa  Ortiz')).toBe('LO');
        expect(initials('ana')).toBe('A');
        expect(initials(null)).toBe('?');
        // 23:30 en Bogotá ya es el día siguiente en UTC: el chat separa por el día del negocio.
        expect(dayKey('2026-11-18T04:30:00Z', 'America/Bogota')).toBe('2026-11-17');
        expect(dayKey(null)).toBe('');
    });

    it('solo ofrece vender desde el chat a quien vende en línea', () => {
        const base = { abilities: [], modules: [], vertical: null };
        expect(sellsOnline({ ...base, business_type: 'store' })).toBe(true);
        expect(sellsOnline({ ...base, business_type: 'both' })).toBe(true);
        expect(sellsOnline({ ...base, business_type: 'services' })).toBe(false);
        expect(sellsOnline({ ...base, business_type: null })).toBe(true);
    });
});

describe('cuánto cabe en un mensaje del canal (0.84.0)', () => {
    it('calla mientras sobra espacio y cuenta desde el 80 %', () => {
        expect(textRoom('a'.repeat(79), { max_text: 100 })).toBeNull();
        expect(textRoom('a'.repeat(80), { max_text: 100 })).toBe(20);
        expect(textRoom('a'.repeat(100), { max_text: 100 })).toBe(0);
        expect(textRoom('a'.repeat(103), { max_text: 100 })).toBe(-3);
        // Los espacios de los lados no se envían, y un emoji es una letra.
        expect(textRoom(`  ${'a'.repeat(99)}😀  `, { max_text: 100 })).toBe(0);
        expect(textRoom('a'.repeat(5000), {})).toBeNull();
        expect(textRoom('a'.repeat(5000), null)).toBeNull();
    });

    it('en Instagram el tope es en bytes: dice cuántas letras hay que quitar', () => {
        const instagram = { max_text: 10, text_bytes: true };
        expect(textRoom('ñandú roj', instagram)).toBe(-1);
        expect(textRoom('ñandú ro', instagram)).toBe(0);
        expect(textRoom('hola 😀😀', instagram)).toBe(-1);
        expect(textRoom('hola mía', instagram)).toBe(1);
    });
});

describe('la IA en el chat (0.8.0)', () => {
    const event = (over: Partial<ChatEvent>): ChatEvent => ({ id: 1, kind: 'handoff', at: '2026-11-18T15:00:00Z', actor: { kind: 'ai', name: null }, data: {}, ...over });

    it('el estado del chat: traspaso y pausa del equipo mandan; con el agente apagado no hay IA', () => {
        expect(aiChatState({ ai_mode: 'off', ai_hold: 'handoff' }, true)).toBe('handoff');
        expect(aiChatState({ ai_mode: 'off', ai_hold: 'team' }, false)).toBe('team');
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null }, false)).toBe('agent_off');
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null }, true)).toBe('auto');
        expect(aiChatState({ ai_mode: 'assist', ai_hold: 'person' }, true)).toBe('assist');
        expect(aiChatState({ ai_mode: 'off', ai_hold: 'person' }, true)).toBe('off');
        // 0.81.0: cerrado, no lo atiende nadie, tampoco la IA.
        expect(aiChatState({ ai_mode: 'auto', ai_hold: null, status: 'closed' }, true)).toBe('closed');
    });

    it('los motivos del traspaso: los conocidos con su clave, los demás «otro»', () => {
        expect(handoffReasonKey('ready_to_buy')).toBe('ready_to_buy');
        expect(handoffReasonKey('intent:complaint')).toBe('complaint');
        expect(handoffReasonKey('queja inventada')).toBe('other');
        expect(handoffReasonKey(null)).toBe('other');
        expect(handoffReasonKey('empty_reply')).toBe('empty_reply');
    });

    it('la IA sigue respondiendo tras un traspaso por una falla suya (0.24.1)', () => {
        expect(aiKeepsAfterHandoff({ ai_hold: 'handoff', ai_mode: 'auto' })).toBe(true);
        expect(aiKeepsAfterHandoff({ ai_hold: 'handoff', ai_mode: 'off' })).toBe(false);
        expect(aiKeepsAfterHandoff({ ai_hold: null, ai_mode: 'auto' })).toBe(false);
    });

    it('la historia del chat en palabras', () => {
        expect(eventLine(event({ data: { reason: 'upset' } }))).toEqual({ key: 'inbox.timeline.handoffAi', values: { reason: 'upset' } });
        // 0.24.1: por una falla suya, la IA pide ayuda y sigue respondiendo.
        expect(eventLine(event({ data: { reason: 'unverified_numbers', ai_keeps: 1 } }))).toEqual({ key: 'inbox.timeline.handoffAiKeeps', values: { reason: 'unverified_numbers' } });
        // 0.77.0: con la IA caída no «sigue respondiendo».
        expect(eventLine(event({ data: { reason: 'ai_unavailable', ai_keeps: 1 } }))?.key).toBe('inbox.timeline.handoffAiOutage');
        expect(handoffReasonKey('ai_failed')).toBe('ai_failed');
        expect(eventLine(event({ kind: 'ai_mode', actor: { kind: 'user', name: 'Laura' }, data: { mode: 'off', reason: 'team' } }))).toEqual({ key: 'inbox.timeline.paused', values: { name: 'Laura' } });
        expect(eventLine(event({ kind: 'ai_mode', actor: { kind: 'phone', name: null }, data: { mode: 'off', reason: 'team' } }))?.key).toBe('inbox.timeline.pausedPhone');
        expect(eventLine(event({ kind: 'ai_mode', actor: { kind: 'system', name: null }, data: { mode: 'auto', reason: 'resumed' } }))?.key).toBe('inbox.timeline.resumed');
        expect(eventLine(event({ kind: 'ai_mode', actor: { kind: 'user', name: 'Laura' }, data: { mode: 'auto' } }))).toEqual({ key: 'inbox.timeline.mode_auto', values: { name: 'Laura' } });
        expect(eventLine(event({ kind: 'assigned', actor: { kind: 'user', name: 'Laura' }, data: { user: 'Laura' } }))?.key).toBe('inbox.timeline.took');
        expect(eventLine(event({ kind: 'assigned', actor: { kind: 'system', name: null }, data: { user: 'Pedro' } }))).toEqual({ key: 'inbox.timeline.assigned', values: { name: 'Pedro' } });
        expect(eventLine(event({ kind: 'status', actor: { kind: 'user', name: 'Laura' }, data: { to: 'closed' } }))?.key).toBe('inbox.timeline.closed');
        expect(eventLine(event({ kind: 'status', data: { to: 'open' } }))).toBeNull();
        // 0.84.0: volver a abrirlo también se cuenta; sin eso, «cerró el chat» salía dos veces seguidas.
        const laura = { kind: 'user', name: 'Laura' } as const;
        expect(eventLine(event({ kind: 'status', actor: laura, data: { from: 'closed', to: 'open' } }))).toEqual({ key: 'inbox.timeline.reopened', values: { name: 'Laura' } });
        expect(eventLine(event({ kind: 'status', actor: laura, data: { from: 'pending', to: 'open' } }))?.key).toBe('inbox.timeline.backToOpen');
        // Si se abrió porque el cliente escribió, su mensaje ya lo dice.
        expect(eventLine(event({ kind: 'status', actor: { kind: 'system', name: null }, data: { from: 'closed', to: 'open' } }))).toBeNull();
        // El agente avisó al equipo y siguió atendiendo (0.14.0).
        expect(eventLine(event({ kind: 'team_notified', actor: { kind: 'ai', name: null }, data: { what: 'sale' } }))?.key).toBe('inbox.timeline.notified_sale');
        expect(eventLine(event({ kind: 'team_notified', actor: { kind: 'ai', name: null }, data: { what: 'order_details' } }))?.key).toBe('inbox.timeline.notified_order_details');
        expect(eventLine(event({ kind: 'team_notified', actor: { kind: 'ai', name: null }, data: { what: 'callback' } }))?.key).toBe('inbox.timeline.notified_callback');
        expect(eventLine(event({ kind: 'team_notified', actor: { kind: 'ai', name: null }, data: { what: 'inventado' } }))?.key).toBe('inbox.timeline.notified_other');
    });

    it('mensajes y eventos en orden; los eventos de antes de lo cargado no se muestran', () => {
        const msg = (id: string, at: string) => ({ id, at, direction: 'in', text: id }) as unknown as ChatMessage;
        const items = timeline([msg('a', '2026-11-18T14:00:00Z'), msg('b', '2026-11-18T16:00:00Z')], [event({ at: '2026-11-18T15:00:00Z' }), event({ id: 2, at: '2026-11-18T10:00:00Z' })], true);
        expect(items.map((i) => (i.type === 'message' ? i.message.id : i.type === 'event' ? `e${i.event.id}` : `n${i.note.id}`))).toEqual(['a', 'e1', 'b']);
        expect(timeline([msg('a', '2026-11-18T14:00:00Z')], [event({ id: 2, at: '2026-11-18T10:00:00Z' })], false).map((i) => i.type)).toEqual(['event', 'message']);
    });

    it('cuánto lleva esperando a una persona (no cuenta si la IA lo atiende)', () => {
        const now = new Date('2026-11-18T15:30:00Z');
        const base = { awaiting_since: '2026-11-18T15:00:00Z', status: 'open' as const };
        expect(waitingMinutes({ ...base, ai_mode: 'off', ai_hold: 'handoff' }, now)).toBe(30);
        expect(waitingMinutes({ ...base, ai_mode: 'auto', ai_hold: null }, now)).toBeNull();
        expect(waitingMinutes({ ...base, ai_mode: 'assist', ai_hold: null }, now)).toBe(30);
        expect(waitingMinutes({ ...base, status: 'closed', ai_mode: 'off', ai_hold: null }, now)).toBeNull();
    });
});
