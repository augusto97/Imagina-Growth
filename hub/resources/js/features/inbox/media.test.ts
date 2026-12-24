import { describe, expect, it } from 'vitest';
import { insertAt } from './emoji';
import {
    acceptFor,
    alertFor,
    attachmentView,
    composerMode,
    conversationInPath,
    DEFAULT_CHAT_PREFS,
    emptyBubbleLabel,
    eventTouchesList,
    formatBytes,
    mapsUrl,
    openLinkKey,
    OPTIMISTIC_PREFIX,
    optimisticMessage,
    parseChatPrefs,
    clampFontSize,
    FONT_SIZE,
    messageTextStyle,
    previewKind,
    sendsOnKey,
    sharedKind,
    splitName,
    timeline,
    titleWithCount,
    uploadKind,
    waMeUrl,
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
        expect(previewKind({ text: null, type: 'location' })).toBe('location');
        expect(previewKind({ text: null, type: 'contacts' })).toBe('contacts');
        expect(previewKind({ text: null, type: 'poll' })).toBe('none');
        expect(previewKind(null)).toBe('none');
    });

    it('lo compartido en Instagram y Messenger se nombra en la lista y en el chat (0.71.1)', () => {
        // Antes la lista decía «—» y el chat «Ver adjunto» para todo.
        expect(previewKind({ text: null, type: 'share' })).toBe('share');
        expect(previewKind({ text: null, type: 'story_mention' })).toBe('story_mention');
        expect(previewKind({ text: null, type: 'ephemeral' })).toBe('ephemeral');
        expect(previewKind({ text: null, type: 'other' })).toBe('other');
        expect(previewKind({ text: 'Me encanta', type: 'story_reply' })).toBe('text');
        expect(openLinkKey('share')).toBe('openPost');
        expect(openLinkKey('story_reply')).toBe('openStory');
        expect(openLinkKey('story_mention')).toBe('openStory');
        expect(openLinkKey('image')).toBe('openAttachment');
        expect(openLinkKey('other')).toBe('openAttachment');
        // Mientras se guarda, se nombra por lo que es y no como «Documento».
        expect(sharedKind('share')).toBe('post');
        expect(sharedKind('story_reply')).toBe('story');
        expect(sharedKind('other')).toBe('other');
        expect(sharedKind('image')).toBeNull();
        expect(attachmentView('share', 'image/jpeg')).toBe('image');
        expect(attachmentView('story_reply', 'video/mp4')).toBe('video');
    });
});

describe('ubicación, contactos y reacciones (0.10.2)', () => {
    const base = { type: 'text', text: null, attachments: [], template: null, media_url: null, location: null, contacts: null };

    it('abre la ubicación en el mapa y el teléfono del contacto en WhatsApp', () => {
        expect(mapsUrl({ lat: 5.068912, lng: -75.5174 })).toBe('https://www.google.com/maps/search/?api=1&query=5.068912,-75.5174');
        expect(waMeUrl('+57 310 555 1234')).toBe('https://wa.me/573105551234');
        expect(waMeUrl('(604) 555-12')).toBe('https://wa.me/60455512');
        expect(waMeUrl('123')).toBeNull();
        expect(waMeUrl('1234567890123456')).toBeNull();
    });

    it('nunca deja una burbuja vacía: dice qué compartió o que se mira en la app', () => {
        expect(emptyBubbleLabel({ ...base, type: 'location' })).toBe('location');
        expect(emptyBubbleLabel({ ...base, type: 'contacts' })).toBe('contacts');
        expect(emptyBubbleLabel({ ...base, type: 'reaction' })).toBe('reaction');
        expect(emptyBubbleLabel({ ...base, type: 'poll' })).toBe('unsupported');
        // Con algo que mostrar, no hace falta.
        expect(emptyBubbleLabel({ ...base, type: 'location', location: { lat: 1, lng: 2 } })).toBeNull();
        expect(emptyBubbleLabel({ ...base, type: 'contacts', contacts: [{ name: 'Carlos', phones: [] }] })).toBeNull();
        expect(emptyBubbleLabel({ ...base, text: 'Hola' })).toBeNull();
        expect(emptyBubbleLabel({ ...base, type: 'template', template: 'carrito' })).toBeNull();
        expect(emptyBubbleLabel({ ...base, type: 'image', attachments: [{ kind: 'image', mime: 'image/jpeg', caption: null }] })).toBeNull();
        // Los que ya tienen su propio aviso tampoco.
        expect(emptyBubbleLabel({ ...base, type: 'revoked' })).toBeNull();
        expect(emptyBubbleLabel({ ...base, type: 'story_mention' })).toBeNull();
        // La foto o el video temporal de Instagram tiene su propia línea (0.71.1).
        expect(emptyBubbleLabel({ ...base, type: 'ephemeral' })).toBeNull();
        expect(emptyBubbleLabel({ ...base, type: 'other', media_url: 'https://cdn.example/x' })).toBeNull();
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
        expect(parseChatPrefs(JSON.stringify({ wallpaper: 'warm', bubble: 'rojo', fontSize: 16, lineHeight: 'doble', enterSends: false, sound: 'sí' }))).toEqual({
            ...DEFAULT_CHAT_PREFS,
            wallpaper: 'warm',
            fontSize: 16,
            enterSends: false,
        });
    });

    it('tamaño de la letra entre 12 y 18 px, entero; interlineado y separación de una lista (0.25.1)', () => {
        expect(DEFAULT_CHAT_PREFS).toMatchObject({ fontSize: 14, lineHeight: 'normal', spacing: 'normal' });
        expect(parseChatPrefs(JSON.stringify({ fontSize: 40 })).fontSize).toBe(FONT_SIZE.max);
        expect(parseChatPrefs(JSON.stringify({ fontSize: 3 })).fontSize).toBe(FONT_SIZE.min);
        expect(parseChatPrefs(JSON.stringify({ fontSize: 15.6 })).fontSize).toBe(16);
        expect(parseChatPrefs(JSON.stringify({ fontSize: '15' })).fontSize).toBe(14);
        expect(parseChatPrefs(JSON.stringify({ lineHeight: 'relaxed', spacing: 'roomy' }))).toMatchObject({ lineHeight: 'relaxed', spacing: 'roomy' });
        expect(clampFontSize(Number.NaN)).toBe(14);
        expect(messageTextStyle({ fontSize: 17, lineHeight: 'tight' })).toEqual({ fontSize: '17px', lineHeight: 1.3 });
    });

    it('lo guardado hasta la 0.25.0 se traduce: los tres tamaños a px y «Mensajes más juntos» a «Juntos»', () => {
        expect(parseChatPrefs(JSON.stringify({ size: 'sm', compact: true }))).toMatchObject({ fontSize: 13, spacing: 'compact' });
        expect(parseChatPrefs(JSON.stringify({ size: 'md', compact: false }))).toMatchObject({ fontSize: 14, spacing: 'normal' });
        expect(parseChatPrefs(JSON.stringify({ size: 'lg' })).fontSize).toBe(16);
        // Lo nuevo manda sobre lo viejo si están los dos.
        expect(parseChatPrefs(JSON.stringify({ size: 'lg', fontSize: 12, compact: true, spacing: 'roomy' }))).toMatchObject({ fontSize: 12, spacing: 'roomy' });
        expect(parseChatPrefs(JSON.stringify({ size: 'lg' }))).not.toHaveProperty('size');
        expect(parseChatPrefs(JSON.stringify({ compact: true }))).not.toHaveProperty('compact');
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
        // Lo que la IA le pregunta al equipo (0.87.0); que ya no espere respuesta no avisa.
        expect(alertFor({ conversation: 'cnv_1', reason: 'question', assignee: me }, me, false, null)).toBe('question');
        expect(alertFor({ conversation: 'cnv_1', reason: 'question', assignee: 'usr_OTRO' }, me, true, null)).toBeNull();
        expect(alertFor({ conversation: 'cnv_1', reason: 'question_done', assignee: me }, me, false, null)).toBeNull();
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

describe('envío al instante (0.10.3)', () => {
    it('el texto se ve en el chat como «Enviando»', () => {
        const m = optimisticMessage('abc', 'Hola', new Date('2026-12-04T15:00:00Z'));
        expect(m).toMatchObject({ id: `${OPTIMISTIC_PREFIX}abc`, client_id: 'abc', direction: 'out', status: 'sending', text: 'Hola', at: '2026-12-04T15:00:00.000Z', attachments: [] });
    });

    it('un cambio de estado de un mensaje solo pide ese chat; lo demás, también la lista', () => {
        expect(eventTouchesList('delivery')).toBe(false);
        expect(eventTouchesList('inbound')).toBe(true);
        expect(eventTouchesList('reaction')).toBe(true);
        expect(eventTouchesList(undefined)).toBe(true);
    });
});
