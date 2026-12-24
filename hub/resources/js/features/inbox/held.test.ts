import { beforeEach, describe, expect, it, vi } from 'vitest';
import { beforeWritten, composerFree, returnToComposer } from './composerBack';
import type { ComposerFile } from './ComposerFiles';
import { clearHeld, composerItems, type Held, heldFile, heldIn, inOrder, patchHeld, putHeld, sameItems, suggestionItems, useHeldStore, withHeld } from './held';
import { DEFAULT_CHAT_PREFS, draftFor, keepDraft, optimisticMessage, parseChatPrefs, timeline } from './lib';
import { useChatPrefs } from './prefs';
import { inboxShortcutFor } from './shortcuts';
import type { ChatMessage, HeldItem, InboxUpload } from './types';

/* «Deshacer un envío» (0.88.0): qué sale con un clic y cómo se ve mientras se puede deshacer. */

const LIMITS = { max_text: 100, text_bytes: false, max_caption: 40 } as never;
const PLACE = { lat: 4.6, lng: -74, name: 'Sede norte', address: null };

function file(key: string, kind: ComposerFile['kind'], over: Partial<ComposerFile> = {}): ComposerFile {
    const upload: InboxUpload = { id: `up_${key}`, kind, name: `${key}.x`, mime: `${kind}/x`, size: 10 };
    return { key, kind, name: upload.name, size: 10, voice: false, preview: `blob:${key}`, file: null, upload, status: 'ready', ...over };
}
const short = (items: HeldItem[]) => items.map((i) => [i.type, i.upload?.id ?? i.location?.name ?? null, i.text, i.reply_to]);
const from = (items: HeldItem[]) => ({ items, clientId: items[0]?.client_id ?? '' });

function held(over: Partial<Held> = {}): Held {
    return { clientId: 'a', items: [{ type: 'text', client_id: 'a', text: 'Hola', reply_to: null, location: null, upload: null }], files: [], quote: null, after: null, keepAi: false, at: '2026-12-24T15:00:00.000Z', state: 'waiting', reason: null, kept: null, seen: null, ...over };
}
const message = (over: Partial<ChatMessage>): ChatMessage => ({ ...optimisticMessage('x', 'x'), id: 'msg_1', client_id: null, status: 'sent', ...over });

beforeEach(() => useHeldStore.setState({ chats: {} }));

describe('lo que sale con un clic', () => {
    it('el texto solo, con lo que cita', () => {
        expect(short(composerItems({ text: 'Hola', files: [], place: null, replyTo: 'msg_9' }))).toEqual([['text', null, 'Hola', 'msg_9']]);
    });

    it('lo escrito va como pie del primer archivo que lo admite, y la ubicación al final', () => {
        const items = composerItems({ text: 'Mira', files: [file('voz', 'audio'), file('foto', 'image'), file('pdf', 'document')], place: PLACE, replyTo: 'msg_9' });
        expect(short(items)).toEqual([
            ['media', 'up_voz', null, 'msg_9'],
            ['media', 'up_foto', 'Mira', null],
            ['media', 'up_pdf', null, null],
            ['location', 'Sede norte', null, null],
        ]);
        expect(new Set(items.map((i) => i.client_id)).size).toBe(4);
    });

    it('con solo audios, lo escrito sale después; una ubicación sola no cita', () => {
        expect(short(composerItems({ text: 'Te cuento', files: [file('voz', 'audio')], place: null, replyTo: null }))).toEqual([['media', 'up_voz', null, null], ['text', null, 'Te cuento', null]]);
        expect(short(composerItems({ text: '', files: [], place: PLACE, replyTo: 'msg_9' }))).toEqual([['location', 'Sede norte', null, null]]);
        expect(composerItems({ text: '', files: [], place: null, replyTo: null })).toEqual([]);
    });

    it('una sugerencia de la IA lleva sus archivos, o su nombre y el enlace donde no salen archivos', () => {
        const upload = file('pdf', 'document').upload;
        expect(short(suggestionItems('Aquí tienes', [{ upload, text: '' }, { upload: null, text: 'Catálogo: https://a.co/x' }]))).toEqual([
            ['text', null, 'Aquí tienes', null],
            ['media', 'up_pdf', null, null],
            ['text', null, 'Catálogo: https://a.co/x', null],
        ]);
    });

    it('repetir lo mismo se reconoce aunque cambie su identificador', () => {
        const a = composerItems({ text: 'Hola', files: [file('foto', 'image')], place: null, replyTo: null });
        const b = composerItems({ text: 'Hola', files: [file('foto', 'image')], place: null, replyTo: null });
        expect(sameItems(a, b)).toBe(true);
        expect(sameItems(a, composerItems({ text: 'Hola.', files: [file('foto', 'image')], place: null, replyTo: null }))).toBe(false);
        expect(sameItems(a, composerItems({ text: 'Hola', files: [file('otra', 'image')], place: null, replyTo: null }))).toBe(false);
    });
});

describe('cómo se ve', () => {
    it('una burbuja por mensaje y, en la última, en qué va', () => {
        const long = `${'a'.repeat(90)}\n\n${'b'.repeat(90)}`;
        const items = composerItems({ text: long, files: [file('foto', 'image')], place: PLACE, replyTo: 'msg_1' });
        const rows = withHeld([message({})], [held({ ...from(items), files: [file('foto', 'image')], quote: { id: 'msg_1', direction: 'in', text: '¿Precio?', type: 'text' } })], LIMITS);
        // El pie no cabe: la foto sale sola y el texto después, en dos.
        expect(rows.map((m) => [m.type, m.text?.slice(0, 1) ?? null, m.client_id])).toEqual([
            ['text', 'x', null],
            ['image', null, items[0]?.client_id],
            ['text', 'a', `${items[0]?.client_id}:2`],
            ['text', 'b', `${items[0]?.client_id}:3`],
            ['location', null, items[1]?.client_id],
        ]);
        expect(rows[1]?.attachments).toEqual([expect.objectContaining({ kind: 'image', name: 'foto.x', local: { preview: 'blob:foto', voice: false } })]);
        expect(rows[1]?.quoted?.text).toBe('¿Precio?');
        expect(rows.map((m) => m.held?.state)).toEqual([undefined, undefined, undefined, undefined, 'waiting']);
        expect(rows.at(-1)?.held?.send).toBe(items[0]?.client_id);
    });

    it('lo que el chat ya trae no se repite', () => {
        const items = suggestionItems('Aquí tienes', [{ upload: null, text: 'Enlace' }]);
        const shown = withHeld([message({ client_id: items[0]?.client_id })], [held({ ...from(items) })], LIMITS);
        expect(shown.map((m) => m.text)).toEqual(['x', 'Enlace']);
        expect(withHeld([message({ client_id: 'a' })], [held()], LIMITS)).toHaveLength(1);
    });

    it('queda después de lo último, también si el cliente escribió mientras tanto; si no salió, a la hora en que se supo', () => {
        const later = message({ id: 'msg_2', direction: 'in', at: '2026-12-24T15:00:03.000Z', text: '¿Hola?' });
        const order = (h: Held) => timeline(withHeld([later], [h], LIMITS), []).map((i) => (i.type === 'message' ? i.message.text : ''));
        expect(order(held())).toEqual(['¿Hola?', 'Hola']);
        expect(order(held({ state: 'failed', at: '2026-12-24T15:00:09.000Z' }))).toEqual(['¿Hola?', 'Hola']);
        expect(withHeld([], [held({ state: 'failed', reason: 'motivo' })], LIMITS)[0]).toMatchObject({ status: 'failed', held: { state: 'failed', reason: 'motivo' } });
    });

    it('lo que salió sigue a la vista hasta que el chat traiga otros mensajes', () => {
        const seen = [message({})];
        putHeld('cnv_1', held());
        patchHeld('cnv_1', 'a', { state: 'sent', seen });
        clearHeld('cnv_1', seen);
        expect(heldIn('cnv_1')).toHaveLength(1);
        clearHeld('cnv_1', [...seen]);
        expect(heldIn('cnv_1')).toEqual([]);
    });

    it('un archivo vuelve al editor con su vista previa; si se recargó la página, con lo que guardó el hub', () => {
        const own = file('foto', 'image');
        const upload = own.upload as InboxUpload;
        expect(heldFile(upload, [own])).toMatchObject({ key: 'foto', preview: 'blob:foto', status: 'ready' });
        expect(heldFile({ ...upload, library: 'lib_1' }, [])).toMatchObject({ key: 'up_foto', library: 'lib_1', preview: null, upload: { id: 'up_foto' }, status: 'ready' });
    });
});

describe('guardarlos de a uno', () => {
    it('en el orden de los clics, aunque uno falle, y sin mezclar los chats', async () => {
        const done: string[] = [];
        let free: () => void = () => undefined;
        const first = inOrder('cnv_1', () => new Promise<void>((_, reject) => (free = () => reject(new Error('sin red')))).finally(() => done.push('uno')));
        const second = inOrder('cnv_1', () => Promise.resolve(done.push('dos')));
        await inOrder('cnv_2', () => Promise.resolve(done.push('otro chat')));
        expect(done).toEqual(['otro chat']);
        free();
        await expect(first).rejects.toThrow('sin red');
        await second;
        expect(done).toEqual(['otro chat', 'uno', 'dos']);
    });
});

describe('volver al editor', () => {
    it('va antes de lo que ya se está escribiendo', () => {
        expect(beforeWritten('Hola', '')).toBe('Hola');
        expect(beforeWritten('Hola ', 'Te cuento')).toBe('Hola\nTe cuento');
        expect(beforeWritten('', 'Te cuento')).toBe('Te cuento');
    });

    it('con el chat cerrado queda en su borrador, salvo que haya una nota a medias', () => {
        const back = { text: 'Hola', files: [], place: null, quote: null, after: null };
        keepDraft('cnv_b1', 'Te cuento', 'customer');
        expect(returnToComposer('cnv_b1', back)).toBe(true);
        expect(draftFor('cnv_b1')).toMatchObject({ text: 'Hola\nTe cuento', mode: 'customer' });
        keepDraft('cnv_b2', 'Ojo con este cliente', 'note');
        expect(composerFree('cnv_b2')).toBe(false);
        expect(returnToComposer('cnv_b2', back)).toBe(false);
        expect(draftFor('cnv_b2')).toMatchObject({ text: 'Ojo con este cliente', mode: 'note' });
    });
});

describe('cuánto espera', () => {
    it('5 segundos de fábrica; se guarda con las demás preferencias y un valor raro vuelve al de fábrica', () => {
        expect(DEFAULT_CHAT_PREFS.undoSeconds).toBe(5);
        expect(parseChatPrefs(null).undoSeconds).toBe(5);
        expect(parseChatPrefs('{"undoSeconds":0}').undoSeconds).toBe(0);
        expect(parseChatPrefs('{"undoSeconds":10}').undoSeconds).toBe(10);
        expect(parseChatPrefs('{"undoSeconds":60}').undoSeconds).toBe(5);
        const before = useChatPrefs.getState().undoSeconds;
        useChatPrefs.getState().set({ undoSeconds: 10 });
        expect(JSON.parse(window.localStorage.getItem('igr-inbox-prefs') ?? '{}')).toMatchObject({ state: { undoSeconds: 10 } });
        useChatPrefs.getState().set({ undoSeconds: before });
    });

    it('⌘Z deshace el envío solo si no se está escribiendo o la caja está vacía', () => {
        const z = { key: 'z', metaKey: true, ctrlKey: false, altKey: false, shiftKey: false };
        expect(inboxShortcutFor(z, false)).toBe('undoSend');
        expect(inboxShortcutFor({ ...z, metaKey: false, ctrlKey: true }, true, true)).toBe('undoSend');
        expect(inboxShortcutFor(z, true)).toBeNull();
        expect(inboxShortcutFor({ ...z, shiftKey: true }, false)).toBeNull();
        expect(inboxShortcutFor({ ...z, metaKey: false }, false)).toBeNull();
    });
});

vi.stubGlobal('URL', Object.assign(URL, { createObjectURL: vi.fn(() => 'blob:x'), revokeObjectURL: vi.fn() }));
