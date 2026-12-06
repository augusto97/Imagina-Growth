/*
 * Enlace de WhatsApp con atribución (tracker/CLAUDE.md §5), compartido por el botón de WhatsApp (igr-w-wa.js) y el
 * «Seguir por WhatsApp» del chat de la web (igr-w-chat.js): el texto lleva `(ref: TOKEN)` y sale `cta.clicked` con
 * `wa_ref` antes de abrir WhatsApp, así el hub une ese chat con el mismo visitante.
 */
import type { Ctx } from './types';

/** Token corto sin caracteres ambiguos, como el del tracker. */
export function shortToken(len = 5): string {
    const abc = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
    const b = new Uint8Array(len);
    crypto.getRandomValues(b);
    let s = '';
    for (const x of b) s += abc[x % 32];
    return s;
}

/**
 * Arma el enlace de `wa.me` con el texto y, si el comerciante dejó activa la atribución de los widgets, la referencia
 * corta; envía `cta.clicked` (con `wa_ref`) y devuelve el enlace para abrirlo.
 */
export function waLink(x: Ctx, number: string, text: string, label: string): string {
    const conf = x.waRef ?? {};
    let token: string | null = null;
    if ((conf.widgets ?? conf.enabled) !== false) {
        token = shortToken(5);
        text = (conf.format ?? '{text} (ref: {token})').replace('{text}', text).replace('{token}', token).trim();
    }
    const href = 'https://wa.me/' + number + (text ? '?text=' + encodeURIComponent(text) : '');
    const props: Record<string, unknown> = { kind: 'whatsapp', target: href.slice(0, 2048), label: label.slice(0, 300) };
    if (token) props['wa_ref'] = token;
    try {
        (window as unknown as { igr?: { push: (...c: unknown[]) => number } }).igr?.push(['track', 'cta.clicked', props]);
    } catch {
        /* sin tracker */
    }
    return href;
}
