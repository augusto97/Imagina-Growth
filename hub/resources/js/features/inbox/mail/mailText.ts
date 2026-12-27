import { type ChatPiece, chatPieces } from '@/features/agent/chatText';

/*
 * El texto de un correo, sin React (0.96.0, docs/diseno/correo-que-entra.md §4). Lo que escribe un cliente no lleva el formato de WhatsApp: un
 * asterisco es un asterisco. Solo las direcciones se pueden tocar, y se ve a qué sitio van.
 */

export interface MailPiece {
    text: string;
    /** A dónde lleva; sin esto es texto. */
    url?: string;
}

/** Lo que escribe el equipo: el formato de siempre y, además, enlaces con palabras (`[palabras](https://…)`). */
export type OwnPiece = ChatPiece & { url?: string };

export function ownMailPieces(text: string): OwnPiece[] {
    const out: OwnPiece[] = [];
    let last = 0;
    for (const m of text.matchAll(/\[([^\]\n]+)\]\((https?:\/\/[^\s()]+)\)/giu)) {
        out.push(...chatPieces(text.slice(last, m.index)), { kind: 'link', text: m[1] ?? '', url: m[2] ?? '' });
        last = m.index + m[0].length;
    }
    return [...out, ...(last < text.length ? chatPieces(text.slice(last)) : [])];
}

/** El mismo texto en un renglón, para la lista de chats: del enlace quedan sus palabras. */
export const plainMail = (text: string): string => text.replace(/\[([^\]\n]+)\]\(https?:\/\/[^\s()]+\)/giu, '$1');

/** Una dirección más larga que esto se muestra cortada (el sitio siempre se ve entero). */
const SHOWN = 56;

/** Desde aquí un correo se pliega: lo de más abajo se abre con «Ver todo». */
const LONG_CHARS = 1600;
const LONG_LINES = 22;

/** `https://tienda.co/pedido/8f2…`: el sitio entero y el comienzo de lo demás. */
export function shortUrl(url: string): string {
    const bare = url.replace(/^https?:\/\/(?:www\.)?/iu, '').replace(/\/$/u, '');
    if (bare.length <= SHOWN) return bare;
    const host = /^[^/?#]*/u.exec(bare)?.[0] ?? '';
    return `${bare.slice(0, Math.max(host.length + 1, SHOWN - 1))}…`;
}

export function mailPieces(text: string): MailPiece[] {
    const out: MailPiece[] = [];
    let last = 0;
    for (const m of text.matchAll(/https?:\/\/[^\s<>"«»]+/giu)) {
        let url = m[0].replace(/[.,;:!?'*_]+$/u, '');
        // «palabras (https://…)»: el paréntesis que cierra no es de la dirección, si adentro no se abrió otro.
        while (url.endsWith(')') && url.split('(').length < url.split(')').length) url = url.slice(0, -1).replace(/[.,;:!?]+$/u, '');
        if (m.index > last) out.push({ text: text.slice(last, m.index) });
        out.push({ text: shortUrl(url), url });
        last = m.index + url.length;
    }
    if (last < text.length) out.push({ text: text.slice(last) });
    return out;
}

export function isLongMail(text: string): boolean {
    return text.length > LONG_CHARS || text.split('\n').length > LONG_LINES;
}

/** «Ana Ruiz» o, sin nombre, su correo. */
export const personName = (p: { email: string; name?: string }): string => p.name ?? p.email;
