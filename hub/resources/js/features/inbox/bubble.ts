/*
 * El chat como lo ve el cliente (0.27.0, revisión de módulos C2), sin React: qué se puede citar, cómo se resume una cita
 * y qué tarjetas se pintan. Las piezas están en `Bubble.tsx`; las pruebas en `bubble.test.ts`.
 */
import type { ComposerQuote } from './chatBus';
import { OPTIMISTIC_PREFIX } from './lib';
import type { ChatCard, ChatMessage, ChatQuoted } from './types';

/** Lo que no se puede citar: lo que aún se envía, lo borrado y los marcadores del historial. */
const NOT_QUOTABLE = new Set(['revoked', 'erased', 'media_placeholder', 'reaction']);

/** La cita que el editor manda como `reply_to`, o null si ese mensaje no se puede citar. */
export function toComposerQuote(m: Pick<ChatMessage, 'id' | 'direction' | 'text' | 'type' | 'status'>): ComposerQuote | null {
    if (m.id.startsWith(OPTIMISTIC_PREFIX) || NOT_QUOTABLE.has(m.type) || m.status === 'failed') return null;
    return { id: m.id, direction: m.direction, text: m.text, type: m.type };
}

/** Lo que se ve de la cita: el texto en una línea (los saltos como espacios) o null si no tiene texto. */
export function quotePreview(q: Pick<ChatQuoted, 'text'> | Pick<ComposerQuote, 'text'>, max = 140): string | null {
    const text = (q.text ?? '').replace(/\s+/gu, ' ').trim();
    if (text === '') return null;
    return text.length > max ? `${text.slice(0, max - 1).trimEnd()}…` : text;
}

/** De quién es lo citado: del cliente, del negocio o no se sabe (un mensaje que no está en la bandeja). */
export function quoteAuthor(q: Pick<ChatQuoted, 'direction'>): 'customer' | 'business' | 'unknown' {
    if (q.direction === null) return 'unknown';
    return q.direction === 'in' ? 'customer' : 'business';
}

/** Lo que se cita sin texto se nombra por lo que es («Imagen», «Nota de voz»); null: un mensaje sin texto que nombrar. */
const QUOTED_KINDS = new Set(['image', 'audio', 'video', 'document', 'sticker', 'location', 'contacts']);

export function quoteKind(q: Pick<ChatQuoted, 'type'>): string | null {
    return q.type !== null && QUOTED_KINDS.has(q.type) ? q.type : null;
}

/** Solo enlaces http y https (nunca `javascript:` ni `data:`): lo demás no se pinta como enlace. */
export function safeHref(url: string | null | undefined): string | null {
    if (!url) return null;
    try {
        const parsed = new URL(url);
        return parsed.protocol === 'https:' || parsed.protocol === 'http:' ? parsed.toString() : null;
    } catch {
        return null;
    }
}

/** Las tarjetas que se pintan: con un enlace seguro, y la foto solo si es https (como en el chat de la web). */
export function visibleCards(cards: ChatCard[] | undefined): ChatCard[] {
    return (cards ?? [])
        .filter((c) => safeHref(c.url) !== null)
        .map((c) => (c.kind === 'product' && c.image && !c.image.startsWith('https://') ? { ...c, image: undefined } : c));
}
