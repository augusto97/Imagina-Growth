import { create } from 'zustand';
import type { ComposerFile } from '../ComposerFiles';
import { textPlan, type SendPlan, type TextLimits } from '../textParts';
import type { ChatMessage, HeldItem, MailAddress, MailInfo, QuickReplyPlace, SendBody } from '../types';

/*
 * Lo que un correo lleva además del texto (0.96.0): a quién va en copia. Vive en memoria y por chat, como lo que se está escribiendo: al volver
 * al chat sigue ahí, y no deja en el navegador direcciones de otras personas.
 */

/** Los del hub: `MailCopies::MAX` y `MailDraft::MAX_BYTES`. */
export const MAX_COPIES = 10;
export const MAX_MAIL_BYTES = 15 * 1024 * 1024;

const NONE: MailAddress[] = [];

export const useMailDraftStore = create<{ chats: Record<string, MailAddress[]> }>()(() => ({ chats: {} }));

export const useMailCopies = (chat: string): MailAddress[] => useMailDraftStore((s) => s.chats[chat] ?? NONE);

export const mailCopies = (chat: string): MailAddress[] => useMailDraftStore.getState().chats[chat] ?? NONE;

export function setMailCopies(chat: string, cc: MailAddress[]): void {
    useMailDraftStore.setState((s) => ({ chats: { ...s.chats, [chat]: cc } }));
}

/** Lo que vuelve al deshacer o corregir un envío, con lo que ya se haya puesto. */
export function restoreCopies(chat: string, cc: readonly MailAddress[] | undefined): void {
    if (cc !== undefined && cc.length > 0) setMailCopies(chat, addPeople(cc, mailCopies(chat)));
}

const same = (a: MailAddress, b: MailAddress) => a.email.toLowerCase() === b.email.toLowerCase();

/** Una sola vez cada quien, y hasta el tope. */
export function addPeople(list: readonly MailAddress[], more: readonly MailAddress[]): MailAddress[] {
    const out = [...list];
    for (const person of more) if (!out.some((p) => same(p, person))) out.push(person);
    return out.slice(0, MAX_COPIES);
}

const ADDRESS = /^[^\s@<>"(),;:\\]+@[^\s@<>"(),;:\\]+\.[^\s@<>"(),;:\\.]{2,}$/u;

/**
 * Lo escrito o pegado en «Copia a»: direcciones solas o con su nombre («Ana Ruiz <ana@tienda.co>»), separadas por coma, punto y coma o renglón.
 * Un nombre puede traer comas, comillas y tildes. `bad`: lo que no parece un correo.
 */
export function readPeople(raw: string): { people: MailAddress[]; bad: string | null } {
    const parts = (raw.match(/(?:"(?:[^"\\]|\\.)*"|<[^>]*>|[^,;\n"<])+/gu) ?? []).map((p) => p.trim()).filter((p) => p !== '');
    const people: MailAddress[] = [];
    let before = '';
    for (const part of parts) {
        const named = /^(.*?)\s*<\s*([^<>\s]+)\s*>$/su.exec(part);
        const email = named?.[2] ?? part;
        if (!ADDRESS.test(email)) {
            // «Ruiz, Ana <ana@tienda.co>»: la coma es del nombre.
            before = before === '' ? part : `${before}, ${part}`;
            continue;
        }
        const own = (named?.[1] ?? '').trim();
        const name = (before === '' || named === null ? own : `${before}, ${own}`).replace(/^"(.*)"$/su, '$1').replace(/\\(.)/gu, '$1').replace(/\s+/gu, ' ').trim();
        if (before !== '' && named === null) return { people, bad: before };
        people.push(name === '' || name.toLowerCase() === email.toLowerCase() ? { email } : { email, name: name.slice(0, 200) });
        before = '';
    }
    return { people, bad: before === '' ? null : before };
}

/** Todo sale en un solo correo: la ubicación de una respuesta rápida va como texto, al final (`QuickReplyContent::locationText`). */
export function mailText(text: string, place: QuickReplyPlace | null): string {
    if (place === null) return text;
    const where = [place.name, place.address, `https://www.google.com/maps/search/?api=1&query=${String(place.lat)},${String(place.lng)}`].filter(Boolean).join('\n');
    return text === '' ? where : `${text}\n\n${where}`;
}

/** Un correo con lo escrito, sus archivos, su copia y a cuál responde. */
export function mailBody(text: string, uploads: readonly string[], cc: readonly MailAddress[], replyTo: string | null): Omit<SendBody, 'client_id'> {
    const [first, ...rest] = uploads;
    return {
        ...(first === undefined ? { type: 'text', text } : { type: 'media', upload_id: first, ...(text === '' ? {} : { text }), ...(rest.length > 0 ? { files: rest } : {}) }),
        ...(cc.length > 0 ? { cc: [...cc] } : {}),
        ...(replyTo === null ? {} : { reply_to: replyTo }),
    };
}

/** Lo mismo para un envío que se puede deshacer (`held.ts`). */
export function mailItem(base: HeldItem, text: string, files: readonly ComposerFile[], cc: readonly MailAddress[], replyTo: string | null): HeldItem {
    const [first = null, ...rest] = files.flatMap((f) => (f.upload ? [f.upload] : []));
    return { ...base, type: first === null ? 'text' : 'media', text: text === '' ? null : text, upload: first, uploads: rest, cc: [...cc], reply_to: replyTo };
}

/** Un correo nunca sale en varios: si no cabe, se dice cuánto sobra. */
export function mailPlan(text: string, limits: TextLimits): SendPlan {
    const plan = textPlan(text, { ...limits, max_caption: null });
    const over = plan.messages > 1 ? Math.max(1, Array.from(text.trim()).length - (limits?.max_text ?? 0)) : 0;
    return { messages: 1, over, split: over > 0, mail: true };
}

export const mailBytes = (files: readonly Pick<ComposerFile, 'size'>[]): number => files.reduce((sum, f) => sum + f.size, 0);

/** Lo que se ve en el chat de un correo que todavía va saliendo. */
export function ownMail(cc: MailAddress[] = []): MailInfo {
    return { subject: '', from: null, guest: false, proven: false, to: [], cc, others: [], signature: null, previous: null, only: null, original: false, download: false };
}

export const asOwnMail = (m: ChatMessage): ChatMessage => (m.mail || m.direction === 'in' ? m : { ...m, mail: ownMail() });
