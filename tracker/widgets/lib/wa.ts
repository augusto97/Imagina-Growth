/*
 * Enlace de WhatsApp con atribución (tracker/CLAUDE.md §5), compartido por el botón de WhatsApp (igr-w-wa.js) y el
 * «Seguir por WhatsApp» del chat de la web (igr-w-chat.js): el texto lleva `(ref: TOKEN)` y sale `cta.clicked` con
 * `wa_ref` antes de abrir WhatsApp, así el hub une ese chat con el mismo visitante.
 */
import type { Ctx, WaHours } from './types';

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

/**
 * El saludo del botón de WhatsApp según el horario del negocio (0.30.0, W9), en la hora del negocio: dentro del horario,
 * `open` («Te respondemos en minutos»); fuera, cuándo se abre: hoy, mañana o el día (`{d}`, su nombre en español).
 * Los festivos no abren. Vacío si no hay a dónde (sin días o con una zona horaria que el navegador no conoce).
 */
export function waGreeting(h: WaHours, now = Date.now()): string {
    try {
        const f = new Intl.DateTimeFormat('en-CA', { timeZone: h.tz, year: 'numeric', month: '2-digit', day: '2-digit', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' });
        for (let i = 0; i < 15; i++) {
            const t = now + i * 864e5;
            const p: Record<string, string> = {};
            for (const x of f.formatToParts(t)) p[x.type] = x.value;
            const day = p['year'] + '-' + p['month'] + '-' + p['day'];
            const min = i ? -1 : Number(p['hour']) * 60 + Number(p['minute']);
            if (h.days.indexOf(new Date(day).getUTCDay() || 7) >= 0 && h.off.indexOf(day) < 0 && min < h.end) {
                return min >= h.start ? h.open : (h.closed[i > 2 ? 2 : i] ?? '').replace('{d}', new Intl.DateTimeFormat('es', { weekday: 'long', timeZone: h.tz }).format(t));
            }
        }
    } catch {
        /* zona horaria desconocida */
    }
    return '';
}

/** El texto prellenado en la ficha de un producto (W9): `{producto}` y `{url}` (sin la consulta) con lo que trae `igrPage`. */
export function waProductText(tpl: string | null | undefined, page: { type?: string; product?: { name?: string } } | undefined, url: string): string {
    const name = page?.type === 'product' ? page.product?.name : '';
    return tpl && name ? tpl.split('{producto}').join(name).split('{url}').join(url) : '';
}
