/*
 * El aviso por segmento (igr-w-notice.js, M16): el banner de Mi cuenta y el de arriba de la página. Va aparte de las
 * recomendaciones desde la 0.78.0: el de arriba está en todas las páginas y no debe traer el paquete de las tarjetas.
 *
 * Arriba empuja la página como las demás barras (lib/pin.ts), sin tapar el menú de la tienda. Al cerrarlo no vuelve en
 * una semana, y se recuerda por aviso: si el negocio lo cambia o pone otro, se ve de nuevo.
 */
import { storeCss } from './lib/color';
import { collapse, h, overlayHost, register, safeUrl, shadow } from './lib/dom';
import { pin } from './lib/pin';
import { seen, send } from './lib/seen';
import { hash } from './lib/targeting';
import type { Ctx } from './lib/types';

const CSS =
    '.bn{display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center;padding:12px 16px;border-radius:10px;background:var(--a);color:var(--at)}.bn p{margin:0}' +
    '.bn a{color:inherit;font-weight:700}.bn.vip{background:#111827;color:#fff}.bn.warning{background:#b45309;color:#fff}.bn.info{background:#1e40af;color:#fff}.bn.success{background:#047857;color:#fff}' +
    '.top{position:fixed;top:0;left:0;right:0;z-index:2147482999;border-radius:0;padding-right:52px}.x{position:absolute;right:4px;top:50%;transform:translateY(-50%);min-width:44px;height:44px;background:transparent;border:0;color:inherit;font-size:22px}';

/** Los avisos cerrados: `{id: [huella de lo que decía, cuándo]}`. */
const KEY = '_igr_bn';
const WEEK = 6048e5;
type Closed = Record<string, [number, number]>;

/** Con consentimiento de analítica, días (como la frecuencia de los widgets); sin él, solo en esta sesión. */
function closed(x: Ctx, save?: Closed): Closed {
    try {
        const s = x.aid() ? localStorage : sessionStorage;
        if (save) s.setItem(KEY, JSON.stringify(save));
        const all = JSON.parse(s.getItem(KEY) || '{}') as Closed | null;
        return all || {};
    } catch {
        return {};
    }
}

export function banner(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    if (!host) return;
    const placement = ctx['placement'] === 'account' ? 'account' : 'top';
    void x.get<{ banner?: { id?: string; text?: string; cta?: string; url?: string; style?: string } | null }>('banner', { placement, aid: x.aid(), token: x.token() }).then((r) => {
        const b = r.status === 200 ? r.data.banner : null;
        if (!b || !b.text) return collapse(host);
        const top = placement === 'top';
        const bid = /^bn_[A-Za-z0-9]{1,40}$/.test(String(b.id)) ? String(b.id) : '';
        const says = hash([b.text, b.cta, b.url].join('\n'));
        const was = closed(x)[bid];
        // Arriba va flotante y se puede cerrar: su espacio en la página se recoge.
        if (top) collapse(host);
        if (top && was && was[0] === says && Date.now() - was[1] < WEEK) return;
        const style = ['vip', 'warning', 'info', 'success'].indexOf(String(b.style)) >= 0 ? String(b.style) : 'brand';
        const url = safeUrl(b.url);
        // «Marca» (y cualquier estilo que no se conoce): el color de la tienda con su texto legible.
        const link = url ? h('a', { href: url }, b.cta || 'Ver más') : null;
        const box = h('div', { class: 'bn ' + style + (top ? ' top' : ''), role: 'region', 'aria-label': 'Aviso' }, h('p', null, b.text), link);
        if (bid) link?.addEventListener('click', () => send('banner.clicked', { banner_id: bid, placement }, true));
        const o = top ? overlayHost('banner') : host;
        shadow(o, CSS + storeCss(x.theme)).append(box);
        if (top) {
            const close = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
            box.append(close);
            const undo = pin(box);
            close.addEventListener('click', () => {
                undo();
                o.remove();
                closed(x, { ...closed(x), [bid]: [says, Date.now()] });
            });
        }
        if (bid) seen(box, () => send('banner.viewed', { banner_id: bid, placement }));
    });
}

register({ banner: (host, _w, x, ctx) => banner(host, x, ctx) });
