import { describe, expect, it } from 'vitest';
import { insertAt } from './emoji';
import {
    acceptFor,
    alertFor,
    attachmentView,
    composerMode,
    conversationInPath,
    DEFAULT_CHAT_PREFS,
    formatBytes,
    parseChatPrefs,
    previewKind,
    sendsOnKey,
    splitName,
    timeline,
    titleWithCount,
    uploadKind,
} from './lib';
import type { ChatMessage, ConversationNote } from './types';

/* Bandeja 0.9.0: WhatsApp no oficial sin ventana, archivos, notas en el chat, personalización y avisos. */

describe('WhatsApp no oficial', () => {
    it('no tiene ventana de 24 h: siempre se escribe libre', () => {
        const now = new Date('2026-11-20T12:00:00Z');
        expect(composerMode({ channel: 'whatsapp', window_state: 'closed', window_expires_at: null, no_window: true }, now)).toBe('free');
        expect(composerMode({ channel: 'whatsapp', window_state: 'closed', window_expires_at: null }, now)).toBe('template');
    });
});

describe('archivos del chat', () => {
    it('acepta solo lo que manda el número', () => {
        expect(acceptFor(['image', 'document'])).toBe('image/jpeg,image/png,image/webp,application/pdf');
        expect(acceptFor(undefined)).toBe('');
        expect(uploadKind('image/png', ['image', 'document'])).toBe('image');
        expect(uploadKind('application/pdf', ['image', 'document'])).toBe('document');
        expect(uploadKind('audio/ogg; codecs=opus', ['audio'])).toBe('audio');
        expect(uploadKind('video/mp4', ['image', 'document'])).toBeNull();
        expect(uploadKind('text/html', ['image', 'document', 'video', 'audio'])).toBeNull();
        expect(uploadKind('image/png', [])).toBeNull();
    });

    it('cómo se ve cada adjunto y su peso', () => {
        expect(attachmentView('image', 'image/jpeg')).toBe('image');
        expect(attachmentView('sticker', 'image/webp')).toBe('sticker');
        expect(attachmentView('audio', 'audio/ogg')).toBe('audio');
        expect(attachmentView('document', 'video/mp4')).toBe('video');
        expect(attachmentView('document', 'application/pdf')).toBe('document');
        expect(formatBytes(512)).toBe('512 B');
        expect(formatBytes(2048)).toBe('2 KB');
        expect(formatBytes(3.4 * 1024 * 1024)).toBe('3,4 MB');
        expect(formatBytes(null)).toBe('');
    });

    it('la lista dice qué archivo es cuando no hay texto', () => {
        expect(previewKind({ text: 'Hola' })).toBe('text');
        expect(previewKind({ text: null, type: 'image' })).toBe('image');
        expect(previewKind({ text: null, type: 'audio' })).toBe('audio');
        expect(previewKind({ text: null, type: 'location' })).toBe('none');
        expect(previewKind(null)).toBe('none');
    });
});

describe('notas internas en el chat', () => {
    it('van en su lugar entre los mensajes; las de antes de lo cargado no se muestran', () => {
        const msg = (id: string, at: string) => ({ id, at, direction: 'in', text: id }) as unknown as ChatMessage;
        const note = (id: string, at: string): ConversationNote => ({ id, body: id, author: 'Laura', at });
        const items = timeline([msg('a', '2026-11-18T14:00:00Z'), msg('b', '2026-11-18T16:00:00Z')], [], true, [note('n1', '2026-11-18T15:00:00Z'), note('n0', '2026-11-18T09:00:00Z')]);
        expect(items.map((i) => (i.type === 'note' ? i.note.id : i.type === 'message' ? i.message.id : 'e'))).toEqual(['a', 'n1', 'b']);
        expect(timeline([msg('a', '2026-11-18T14:00:00Z')], [], false, [note('n0', '2026-11-18T09:00:00Z')]).map((i) => i.type)).toEqual(['note', 'message']);
    });
});

describe('personalización', () => {
    it('lo guardado se limpia: lo que falta o no vale vuelve al valor de fábrica', () => {
        expect(parseChatPrefs(null)).toEqual(DEFAULT_CHAT_PREFS);
        expect(parseChatPrefs('no es json')).toEqual(DEFAULT_CHAT_PREFS);
        expect(parseChatPrefs('[1,2]')).toEqual(DEFAULT_CHAT_PREFS);
        expect(parseChatPrefs(JSON.stringify({ wallpaper: 'warm', bubble: 'rojo', size: 'lg', enterSends: false, sound: 'sí' }))).toEqual({
            ...DEFAULT_CHAT_PREFS,
            wallpaper: 'warm',
            size: 'lg',
            enterSends: false,
        });
    });

    it('Enter o Ctrl+Enter envía según la preferencia; Shift y los acentos nunca', () => {
        const key = (k: Partial<{ key: string; shiftKey: boolean; ctrlKey: boolean; metaKey: boolean; isComposing: boolean }>) => ({ key: 'Enter', shiftKey: false, ctrlKey: false, metaKey: false, ...k });
        expect(sendsOnKey(key({}), true)).toBe(true);
        expect(sendsOnKey(key({ shiftKey: true }), true)).toBe(false);
        expect(sendsOnKey(key({ isComposing: true }), true)).toBe(false);
        expect(sendsOnKey(key({}), false)).toBe(false);
        expect(sendsOnKey(key({ ctrlKey: true }), false)).toBe(true);
        expect(sendsOnKey(key({ metaKey: true }), false)).toBe(true);
        expect(sendsOnKey(key({ key: 'a' }), true)).toBe(false);
    });

    it('el emoji entra donde está el cursor', () => {
        expect(insertAt('Hola mundo', '👋', 4, 4)).toEqual({ text: 'Hola👋 mundo', cursor: 6 });
        expect(insertAt('Hola', '😊', null, null)).toEqual({ text: 'Hola😊', cursor: 6 });
        expect(insertAt('Hola mundo', '🙌', 5, 10)).toEqual({ text: 'Hola 🙌', cursor: 7 });
    });

    it('nombre y apellido para editar; un número no es un nombre', () => {
        expect(splitName('Ana María Restrepo')).toEqual({ first: 'Ana María', last: 'Restrepo' });
        expect(splitName('Ana Restrepo')).toEqual({ first: 'Ana', last: 'Restrepo' });
        expect(splitName('Moisés')).toEqual({ first: 'Moisés', last: '' });
        expect(splitName('+57 300 123 4567')).toEqual({ first: '', last: '' });
        expect(splitName('+57 300 *** **67')).toEqual({ first: '', last: '' });
        expect(splitName(null)).toEqual({ first: '', last: '' });
    });
});

describe('avisos con la app abierta', () => {
    const me = 'usr_ME';
    it('avisa de lo suyo o, sin dueño, a quien ve todo; nunca del chat que está mirando', () => {
        expect(alertFor({ conversation: 'cnv_1', reason: 'inbound', assignee: me }, me, false, null)).toBe('message');
        expect(alertFor({ conversation: 'cnv_1', reason: 'inbound', assignee: 'usr_OTRO' }, me, true, null)).toBeNull();
        expect(alertFor({ conversation: 'cnv_1', reason: 'inbound', assignee: null }, me, true, null)).toBe('message');
        expect(alertFor({ conversation: 'cnv_1', reason: 'inbound', assignee: null }, me, false, null)).toBeNull();
        expect(alertFor({ conversation: 'cnv_1', reason: 'handoff', assignee: me }, me, false, null)).toBe('handoff');
        expect(alertFor({ conversation: 'cnv_1', reason: 'inbound', assignee: me }, me, false, 'cnv_1')).toBeNull();
        expect(alertFor({ conversation: 'cnv_1', reason: 'outbound', assignee: me }, me, false, null)).toBeNull();
        expect(alertFor({ reason: 'inbound', assignee: me }, me, false, null)).toBeNull();
    });

    it('el número de chats sin leer en la pestaña', () => {
        expect(titleWithCount('Imagina Growth', 3)).toBe('(3) Imagina Growth');
        expect(titleWithCount('(3) Imagina Growth', 5)).toBe('(5) Imagina Growth');
        expect(titleWithCount('(5) Imagina Growth', 0)).toBe('Imagina Growth');
        expect(titleWithCount('Imagina Growth', 150)).toBe('(99+) Imagina Growth');
        expect(titleWithCount('(99+) Imagina Growth', 2)).toBe('(2) Imagina Growth');
    });

    it('el chat abierto en la ruta', () => {
        expect(conversationInPath('/w/ws_1/bandeja/cnv_01JX0000000000000000000000')).toBe('cnv_01JX0000000000000000000000');
        expect(conversationInPath('/w/ws_1/bandeja')).toBeNull();
        expect(conversationInPath('/w/ws_1/bandeja/agente')).toBeNull();
    });
});
