import { create } from 'zustand';
import type { AfterSend } from './bulk/afterSend';
import type { ComposerQuote } from './chatBus';
import type { ComposerFile } from './ComposerFiles';
import { newClientId, optimisticMessage } from './lib';
import { arrivedIds, partId } from './sending';
import { type TextLimits, textPlan } from './textParts';
import { mailItem, mailText, ownMail } from './mail/mailDraft';
import type { ChatMessage, HeldItem, HeldState, InboxUpload, MailAddress, QuickReplyPlace } from './types';
import { mediaSendPlan } from './voiceNote';

/*
 * «Deshacer un envío» en la pantalla (0.88.0, docs/diseno/equipo-en-orden.md §8): lo que se manda desde el editor se guarda en el hub
 * (`HeldSends`) y se ve en el chat con «Enviando… Deshacer»; a los 5 o 10 segundos sale. Aquí está lo que se ve y en qué va cada envío;
 * su recorrido (guardarlo, soltarlo, deshacerlo) está en `heldSends.ts`. Vive en memoria y fuera del editor, como `unsent.ts`: sigue
 * aunque se abra otro chat, y no deja en el navegador lo que se le escribe a un cliente.
 */

export interface Held {
    /** El de su primera parte: con él lo conoce el hub. */
    clientId: string;
    items: HeldItem[];
    /** Los archivos como estaban en el editor, con su vista previa: al deshacer vuelven así. */
    files: ComposerFile[];
    /** El mensaje al que responde. */
    quote: ComposerQuote | null;
    /** Se mandó con «La IA sigue» puesto. */
    keepAi: boolean;
    /** Lo que la respuesta rápida que se usó hace con el chat cuando salga (`bulk/afterSend.ts`). */
    after: AfterSend | null;
    at: string;
    state: HeldState;
    reason: string | null;
    /** ¿Lo tiene el hub? Null: no se sabe (se cortó la conexión). */
    kept: boolean | null;
    /** Los mensajes que tenía el chat cuando salió: falta que los traiga de nuevo. */
    seen: readonly ChatMessage[] | null;
}

const NONE: Held[] = [];

export const useHeldStore = create<{ chats: Record<string, Held[]> }>()(() => ({ chats: {} }));

export const useHeld = (conversationId: string): Held[] => useHeldStore((s) => s.chats[conversationId] ?? NONE);

export const heldIn = (conversationId: string): Held[] => useHeldStore.getState().chats[conversationId] ?? NONE;

export const heldOf = (conversationId: string, clientId: string): Held | undefined => heldIn(conversationId).find((h) => h.clientId === clientId);

function change(conversationId: string, next: (list: Held[]) => Held[]): void {
    useHeldStore.setState((s) => ({ chats: { ...s.chats, [conversationId]: next(s.chats[conversationId] ?? NONE) } }));
}

/** Lo pone de último; si ya estaba, baja al final. */
export function putHeld(conversationId: string, item: Held): void {
    change(conversationId, (list) => [...list.filter((h) => h.clientId !== item.clientId), item]);
}

export function patchHeld(conversationId: string, clientId: string, over: Partial<Held>): void {
    change(conversationId, (list) => list.map((h) => (h.clientId === clientId ? { ...h, ...over } : h)));
}

/** Lo quita. `free`: también suelta las vistas previas de sus archivos (al volver al editor se siguen usando). */
export function dropHeld(conversationId: string, clientId: string, free = true): void {
    const item = heldOf(conversationId, clientId);
    if (!item) return;
    if (free) freePreviews(item.files);
    change(conversationId, (list) => list.filter((h) => h.clientId !== clientId));
}

export function freePreviews(files: readonly ComposerFile[]): void {
    files.forEach((f) => (f.preview ? URL.revokeObjectURL(f.preview) : undefined));
}

/** Quita lo que ya salió, cuando el chat trae otros mensajes que los que tenía. */
export function clearHeld(conversationId: string, messages: readonly ChatMessage[]): void {
    heldIn(conversationId)
        .filter((h) => h.state === 'sent' && h.seen !== messages)
        .forEach((h) => dropHeld(conversationId, h.clientId));
}

/*
 * Guardar un envío va de a uno por chat, en el orden de los clics: sin esto, con mala señal el segundo le podía ganar al primero. Lo que
 * no espera (una plantilla, un producto) también aguarda a que quede guardado lo que se escribió antes.
 */
const queues = new Map<string, Promise<unknown>>();

export function inOrder<T>(conversationId: string, run: () => Promise<T>): Promise<T> {
    const before = queues.get(conversationId);
    const mine = before ? before.then(run) : run();
    const tail = mine.then(
        () => undefined,
        () => undefined,
    );
    queues.set(conversationId, tail);
    void tail.then(() => (queues.get(conversationId) === tail ? queues.delete(conversationId) : false));
    return mine;
}

/** Hay algo de este chat guardándose: una promesa que termina cuando queda (o no se pudo). */
export const beingSaved = (conversationId: string): Promise<unknown> | undefined => queues.get(conversationId);

/* ---- Lo que sale con un clic ---- */

function part(over: Partial<HeldItem> & Pick<HeldItem, 'type'>): HeldItem {
    return { client_id: newClientId(), text: null, reply_to: null, location: null, upload: null, ...over };
}

const textItem = (text: string): HeldItem => part({ type: 'text', text });

/**
 * Lo que hay en la caja, en el orden en que sale: los archivos, con lo escrito como pie del primero que lo admite (si son audios, sale
 * después), y al final la ubicación de una respuesta rápida. La cita va con el primero. Un correo (`cc`, 0.96.0) sale en uno solo.
 */
export function composerItems({
    text,
    files,
    place,
    replyTo,
    cc,
}: {
    text: string;
    files: readonly ComposerFile[];
    place: QuickReplyPlace | null;
    replyTo: string | null;
    cc?: readonly MailAddress[] | undefined;
}): HeldItem[] {
    if (cc) {
        const mail = mailItem(part({ type: 'text' }), mailText(text, place), files, cc, replyTo);
        return mail.text === null && mail.upload === null ? [] : [mail];
    }
    const captioned = files.find((f) => mediaSendPlan(f.kind, text).caption !== undefined)?.key ?? null;
    const items = [
        ...files.flatMap((f) => (f.upload ? [part({ type: 'media', upload: f.upload, text: f.key === captioned ? text : null })] : [])),
        ...(captioned === null && text !== '' ? [textItem(text)] : []),
        ...(place ? [part({ type: 'location', location: place })] : []),
    ];
    return items.map((item, n) => (n === 0 && item.type !== 'location' ? { ...item, reply_to: replyTo } : item));
}

/** Una respuesta que sugiere la IA: el texto y, detrás, sus archivos (0.87.0); donde no salen archivos, su nombre y el enlace. */
export function suggestionItems(text: string, files: readonly { upload: InboxUpload | null; text: string }[]): HeldItem[] {
    return [textItem(text), ...files.map((f) => (f.upload ? part({ type: 'media', upload: f.upload }) : textItem(f.text)))];
}

/** La misma en un correo (0.96.0): uno solo, con sus archivos adentro y sin copia para nadie. */
export function mailSuggestion(id: string, text: string, files: readonly { upload: InboxUpload | null; text: string }[]): HeldItem {
    const [first = null, ...rest] = files.flatMap((f) => (f.upload ? [f.upload] : []));
    const links = files.flatMap((f) => (f.upload ? [] : [f.text]));
    return part({ type: first === null ? 'text' : 'media', text: [text, ...links].join('\n\n'), upload: first, uploads: rest, cc: [], draft_id: id });
}

/** Los archivos de una parte: uno, o los de un correo. */
export const uploadsOf = (i: HeldItem) => [...(i.upload ? [i.upload] : []), ...(i.uploads ?? [])];

/** ¿Dice y lleva lo mismo? Repetir lo que no se supo si llegó es el mismo envío, y el hub no lo manda dos veces. */
export function sameItems(a: readonly HeldItem[], b: readonly HeldItem[]): boolean {
    const what = (items: readonly HeldItem[]) => JSON.stringify(items.map((i) => [i.type, i.text ?? '', i.reply_to ?? '', i.location, uploadsOf(i).map((u) => u.id), (i.cc ?? []).map((p) => p.email)]));
    return what(a) === what(b);
}

/** El archivo como lo usa el editor: el que ya tenía, con su vista previa, o uno a partir de lo que guardó el hub. */
export function heldFile(upload: NonNullable<HeldItem['upload']>, files: readonly ComposerFile[]): ComposerFile {
    const own = files.find((f) => f.upload?.id === upload.id);
    if (own) return { ...own, status: 'ready' };
    return {
        key: upload.id, kind: upload.kind, name: upload.name, size: upload.size, voice: upload.voice === true, preview: null, file: null, upload, status: 'ready',
        ...(upload.library !== undefined ? { library: upload.library } : {}),
    };
}

/* ---- Cómo se ve en el chat ---- */

function sentFile(h: Held, file: InboxUpload): ChatMessage['attachments'][number] {
    const own = h.files.find((f) => f.upload?.id === file.id);
    return { kind: file.kind, mime: file.mime, caption: null, name: file.name, size: file.size, local: { preview: own?.preview ?? null, voice: file.voice === true } };
}

/** Las burbujas de una parte: un texto que no cabe en un mensaje se ve en los que va a salir, como en `withSending`. */
function rowsOf(h: Held, item: HeldItem, limits: TextLimits): ChatMessage[] {
    const row = (n: number, text: string, over: Partial<ChatMessage> = {}): ChatMessage => ({
        ...optimisticMessage(partId(item.client_id, n), text, new Date(h.at)),
        text: text === '' ? null : text,
        status: h.state === 'failed' ? 'failed' : 'sending',
        ...over,
    });
    const quoted = item.reply_to !== null && h.quote ? { id: h.quote.id, direction: h.quote.direction, type: h.quote.type, text: h.quote.text } : null;
    if (item.type === 'location') return [row(0, '', { type: 'location', location: item.location, quoted })];
    if (item.cc !== undefined || item.uploads !== undefined) {
        return [row(0, item.text ?? '', { type: item.type, quoted, attachments: uploadsOf(item).map((u) => sentFile(h, u)), mail: ownMail(item.cc) })];
    }
    const file = item.upload;
    const plan = textPlan(item.text ?? '', limits, file?.kind ?? null);
    if (file === null) return plan.parts.map((text, n) => row(n, text, n === 0 ? { quoted } : {}));
    const media: Partial<ChatMessage> = { type: file.kind, quoted, attachments: [sentFile(h, file)] };
    // Si lo escrito no cabe en el pie, el archivo sale solo y el texto después (`SendTextParts` del hub).
    return plan.messages === 1 ? [row(0, plan.parts[0] ?? '', media)] : [row(0, '', media), ...plan.parts.map((text, n) => row(n + 1, text))];
}

/** Los mensajes del chat y, después, lo que se puede deshacer, va saliendo o no salió. La última burbuja de cada envío dice en qué va. */
export function withHeld(messages: ChatMessage[], held: Held[], limits: TextLimits): ChatMessage[] {
    if (held.length === 0) return messages;
    const arrived = arrivedIds(messages);
    const going = held.flatMap((h) => {
        const rows = h.items.flatMap((item) => rowsOf(h, item, limits)).filter((m) => !arrived.has(m.client_id ?? ''));
        return rows.map((m, n) => (n === rows.length - 1 ? { ...m, held: { send: h.clientId, state: h.state, reason: h.reason } } : m));
    });
    return going.length === 0 ? messages : [...messages, ...going];
}
