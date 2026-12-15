/*
 * Comercio en el sitio (igr-w-commerce.js, M16 y M13): recomendaciones, «avísame»
 * (vuelve a tener stock o baja de precio), «Gana N puntos» y el banner por segmento.
 * Cada slot ya trae su espacio reservado; si no hay nada que mostrar, se recoge.
 * Las recomendaciones y los banners cuentan lo que se vio de verdad y lo que se tocó
 * (eventos v9, docs/eventos.md §4.1): con eso el hub mide sus ventas. Los botones, los
 * enlaces y el banner «marca» van con el color de la tienda (`storeCss`, W2). Desde la
 * 0.34.0 (W8), «Agregar al carrito» en cada tarjeta y «Llévalos juntos» en la ficha.
 */
import { CART_CSS, addButton, addToCart, woo } from './lib/cart';
import { storeCss } from './lib/color';
import { CARDS_CSS, collapse, h, money, overlayHost, productCard, register, safeUrl, shadow, uid } from './lib/dom';
import type { ConsentText, Ctx, IgrPush, Product } from './lib/types';

const CSS =
    CARDS_CSS +
    CART_CSS +
    '.bs{display:flex;flex-wrap:wrap;gap:8px;align-items:flex-end}.bs .f{flex:1 1 220px}.l{display:block;font-weight:600;font-size:14px;margin-bottom:4px}' +
    // `[hidden]`: la casilla sin texto del canal (`.ck` es flex y si no, se vería vacía).
    '.ck{display:flex;gap:8px;align-items:flex-start;font-size:13px;margin:8px 0 0}.pw{margin-top:8px}.ck input{margin-top:3px}.ok{color:#047857;font-weight:600}[hidden]{display:none!important}' +
    '.pts{margin:6px 0;color:#92400e;font-weight:600}.pts:before{content:"★ ";color:#b45309}' +
    '.bn{display:flex;flex-wrap:wrap;gap:8px 16px;align-items:center;justify-content:center;padding:12px 16px;border-radius:10px;background:var(--a);color:var(--at)}.bn p{margin:0}' +
    '.bn a{color:inherit;font-weight:700}.bn.vip{background:#111827;color:#fff}.bn.warning{background:#b45309;color:#fff}.bn.info{background:#1e40af;color:#fff}.bn.success{background:#047857;color:#fff}' +
    '.top{position:fixed;top:0;left:0;right:0;z-index:2147482999;border-radius:0;padding-right:52px}.x{position:absolute;right:8px;top:50%;transform:translateY(-50%);background:transparent;border:0;color:inherit;font-size:22px;padding:4px 10px}';

const TITLES: Record<string, string> = {
    para_ti: 'Recomendados para ti',
    bought_together: 'Se compran juntos con frecuencia',
    recently_viewed: 'Vistos recientemente',
    best_sellers_category: 'Lo más vendido',
    trending: 'En tendencia',
    complete_cart: 'Completa tu compra',
};
/** Tipos que dependen de la persona (van con `aid`, caché privada). */
const PERSONAL = ['para_ti', 'recently_viewed', 'complete_cart'];

/** Los estilos del paquete con el color de la tienda. */
const css = (x: Ctx): string => CSS + storeCss(x.theme);

function str(v: unknown): string | undefined {
    return v === undefined || v === null || v === '' ? undefined : String(v);
}

const WI = window as unknown as { igr?: { push: (c: unknown[]) => unknown } };

/** Un evento del navegador; `now` lo envía ya (el clic va antes de navegar). */
export function send(name: string, props: Record<string, unknown>, now?: boolean): void {
    try {
        WI.igr?.push(['track', name, props]);
        if (now) WI.igr?.push(['flush']);
    } catch {
        /* sin tracker */
    }
}

/**
 * Llama `fn` una sola vez, cuando la mitad del elemento (o media pantalla, si es más alto) está a la vista. Un bloque
 * que nadie bajó a ver no cuenta como visto. Sin `IntersectionObserver` no se cuenta.
 */
export function seen(el: Element, fn: () => void): void {
    if (typeof IntersectionObserver != 'function') return;
    const io = new IntersectionObserver(
        (es) => {
            for (const e of es)
                if (e.intersectionRatio >= 0.5 || e.intersectionRect.height >= innerHeight / 2) {
                    io.disconnect();
                    fn();
                    return;
                }
        },
        { threshold: [0.25, 0.5] },
    );
    io.observe(el);
}

export function reco(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    if (!host) return;
    const kind = TITLES[String(ctx['kind'])] ? String(ctx['kind']) : 'trending';
    const limit = Math.min(12, Math.max(1, Number(ctx['limit']) || 4));
    const cart = Array.isArray(ctx['cart']) ? (ctx['cart'] as unknown[]).map(String).join(',') : undefined;
    void x
        .get<{ products?: Product[] }>('reco', { kind, product_id: str(ctx['productId']), category_id: str(ctx['categoryId']), cart, aid: PERSONAL.indexOf(kind) >= 0 ? x.aid() : undefined, limit })
        .then((r) => {
            const ps = r.status === 200 && Array.isArray(r.data.products) ? r.data.products.filter((p) => p && p.url && p.name) : [];
            if (!ps.length) return collapse(host);
            const id = uid('r');
            const shown = ps.slice(0, limit);
            const ids = shown.map((p) => String(p.id).slice(0, 64));
            // El clic en «Agregar al carrito» cuenta como clic en la recomendación (así el hub mide lo agregado y la venta).
            const click = (at: number, now?: boolean): void => send('recommendation.clicked', { kind, product_id: ids[at], position: at + 1 }, now);
            const list = h('ul', { class: 'pg' }, ...shown.map((p, i) => productCard(p, x.currency, addButton(p, () => click(i, true)))));
            const main = kind === 'bought_together' ? (ctx['main'] as Product | undefined) : undefined;
            const sec = h('section', { 'aria-labelledby': id }, h('h2', { id }, str(ctx['title']) ?? TITLES[kind]), main ? together(main, shown, x.currency, click) : null, list);
            shadow(host, css(x)).append(sec);
            seen(sec, () => send('recommendation.viewed', { kind, product_ids: ids }));
            // Un solo oyente: el producto y su lugar (1 = el primero) antes de navegar.
            list.addEventListener('click', (e) => {
                const li = e.target instanceof Element ? e.target.closest('li') : null;
                const at = li && e.target instanceof Element && e.target.closest('a') ? Array.prototype.indexOf.call(list.children, li) : -1;
                if (at >= 0 && ids[at]) click(at, true);
            });
        });
}

/**
 * «Llévalos juntos» (W8): el producto de la ficha (`main`, solo si es simple y tiene stock: lo pone el plugin 0.1.12) y
 * hasta dos de los que se compran con él, marcados, con el total de lo marcado y un solo botón.
 */
export function together(main: Product, ps: Product[], currency: string, click: (at: number, now?: boolean) => void): HTMLElement | null {
    const extra = ps.filter((p) => p.quick_add).slice(0, 2);
    if (!extra.length || !main.id || !(Number(main.price) > 0) || !woo()) return null;
    const items = [main, ...extra];
    const on = items.map(() => true);
    const total = h('b');
    const btn = h('button', { type: 'button' });
    const out = h('p', { role: 'status' });
    const sync = (): void => {
        let sum = 0;
        let n = 0;
        items.forEach((p, i) => {
            if (on[i]) {
                sum += Number(p.price) || 0;
                n++;
            }
        });
        total.textContent = money(sum, currency);
        btn.textContent = n > 1 ? 'Agregar los ' + n + ' al carrito' : 'Agregar al carrito';
        btn.disabled = !n;
    };
    const tid = uid('t');
    const rows = items.map((p, i) => {
        const cb = h('input', { type: 'checkbox', checked: true });
        cb.addEventListener('change', () => {
            on[i] = cb.checked;
            sync();
        });
        const img = safeUrl(p.image);
        return h('label', { class: 'bi' }, cb, img ? h('img', { src: img, alt: '', loading: 'lazy', width: 44, height: 44 }) : h('span', { class: 'pi' }), h('span', { class: 'bm' }, i ? p.name : 'Este producto: ' + p.name), h('b', null, money(p.price, p.currency || currency)));
    });
    btn.addEventListener('click', () => {
        btn.disabled = true;
        const pick = items.filter((_, i) => on[i]);
        pick.forEach((p) => {
            const at = ps.indexOf(p);
            if (at >= 0) click(at, true);
        });
        void addToCart(pick.map((p) => p.id)).then((ok) => {
            out.textContent = ok ? '¡Listo! Ya están en tu carrito.' : 'No pudimos agregarlos. Inténtalo de nuevo.';
            btn.disabled = ok;
        });
    });
    sync();
    return h('div', { class: 'bd', role: 'group', 'aria-labelledby': tid }, h('h3', { id: tid }, 'Llévalos juntos'), ...rows, h('p', { class: 'bt' }, 'Total: ', total), btn, out);
}

/** «Avísame»: un campo (correo o WhatsApp) y, si el hub manda el texto, la casilla de marketing sin marcar. */
export function bis(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    const pid = str(ctx['productId']);
    if (!host || !pid) return;
    const kind = ctx['kind'] === 'price_drop' ? 'price_drop' : 'back_in_stock';
    const root = shadow(host, css(x));
    const fid = uid('w');
    const open = h('button', { type: 'button', 'aria-expanded': 'false', 'aria-controls': fid }, kind === 'price_drop' ? 'Avísame si baja de precio' : 'Avísame cuando vuelva');
    const inId = uid('i');
    const input = h('input', { id: inId, type: 'text', inputmode: 'email', autocomplete: 'email', required: true, 'aria-required': 'true', maxlength: 200 });
    const texts: Record<string, ConsentText> = {};
    for (const c of x.consents) texts[c.channel] = c;
    const cb = h('input', { type: 'checkbox' });
    const cbText = h('span');
    const ck = h('label', { class: 'ck', hidden: true }, cb, cbText);
    const channel = (): string => (input.value.indexOf('@') >= 0 ? 'email' : 'whatsapp');
    const sync = (): void => {
        const t = texts[channel()];
        ck.hidden = !t;
        cbText.textContent = t ? t.label : '';
    };
    input.addEventListener('input', sync);
    sync();
    const alert = h('p', { class: 'e', role: 'alert' });
    const send = h('button', { type: 'submit' }, 'Avisarme');
    const form = h('form', { id: fid, hidden: true, novalidate: true }, h('div', { class: 'bs' }, h('div', { class: 'f' }, h('label', { class: 'l', for: inId }, 'Tu correo o WhatsApp'), input), send), ck, alert);
    const post = (b: Record<string, unknown>, btn: HTMLButtonElement): Promise<void> =>
        x.post<{ ok?: boolean; message?: string }>('watch', { anonymous_id: x.aid(), product_id: pid, kind, consents: {}, ...b }).then((r) => {
            btn.disabled = false;
            if (r.status === 200) form.replaceWith(h('p', { class: 'ok', role: 'status' }, r.data.message || 'Te avisaremos.'));
            else alert.textContent = r.data.message || (r.status === 429 ? 'Demasiados intentos. Espera un momento.' : 'No pudimos guardar tu aviso. Inténtalo de nuevo.');
        });
    // «Avísame en este navegador» (0.57.0, plugin 0.1.20): `igr-push.js` pide el permiso dentro del toque y suscribe;
    // la vigilancia viaja con el `push_token` de la suscripción en lugar del correo o el WhatsApp.
    const P = (window as unknown as { igrPush?: IgrPush }).igrPush;
    if (P && P.available('watch')) {
        const pb = h('button', { type: 'button', class: 's pw' }, 'Avísame en este navegador');
        pb.addEventListener('click', () => {
            pb.disabled = true;
            void P.subscribe('watch', open.textContent + ': ' + pb.textContent).then((s) => {
                if (s) return post({ push_token: s.token }, pb);
                pb.disabled = false;
                alert.textContent = 'No pudimos activar los avisos en este navegador. Déjanos tu correo o WhatsApp.';
            });
        });
        form.insertBefore(pb, alert);
    }
    open.addEventListener('click', () => {
        form.hidden = false;
        open.hidden = true;
        open.setAttribute('aria-expanded', 'true');
        input.focus();
    });
    form.addEventListener('submit', (e) => {
        e.preventDefault();
        const v = input.value.trim();
        const ch = channel();
        if (ch === 'email' ? !/^[^@\s]+@[^@\s]+\.[^@\s]+$/.test(v) : v.replace(/\D/g, '').length < 7) {
            alert.textContent = 'Escribe un correo o un WhatsApp válido.';
            input.setAttribute('aria-invalid', 'true');
            input.focus();
            return;
        }
        input.setAttribute('aria-invalid', 'false');
        send.disabled = true;
        const t = texts[ch];
        const body: Record<string, unknown> = { consents: t ? { [ch]: cb.checked } : {}, consent_version: t?.version };
        body[ch === 'email' ? 'email' : 'phone'] = v.slice(0, 200);
        void post(body, send);
    });
    root.append(open, form);
}

export function points(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    if (!host) return;
    void x.get<{ points?: number; label?: string }>('points', { product_id: str(ctx['productId']), price: str(ctx['price']), cart_total: str(ctx['cartTotal']) }).then((r) => {
        const n = Number(r.data.points);
        if (r.status !== 200 || !(n > 0)) return collapse(host);
        shadow(host, CSS).append(h('p', { class: 'pts' }, r.data.label || 'Gana ' + n + ' puntos'));
    });
}

export function banner(host: HTMLElement | null, x: Ctx, ctx: Record<string, unknown>): void {
    if (!host) return;
    const placement = ctx['placement'] === 'account' ? 'account' : 'top';
    void x.get<{ banner?: { id?: string; text?: string; cta?: string; url?: string; style?: string } | null }>('banner', { placement, aid: x.aid(), token: x.token() }).then((r) => {
        const b = r.status === 200 ? r.data.banner : null;
        if (!b || !b.text) return collapse(host);
        const style = ['vip', 'warning', 'info', 'success'].indexOf(String(b.style)) >= 0 ? String(b.style) : 'brand';
        const url = safeUrl(b.url);
        // «Marca» (y cualquier estilo que no se conoce): el color de la tienda con su texto legible (`css`).
        const bid = /^bn_[A-Za-z0-9]{1,40}$/.test(String(b.id)) ? String(b.id) : '';
        const link = url ? h('a', { href: url }, b.cta || 'Ver más') : null;
        const box = h(
            'div',
            { class: 'bn ' + style + (placement === 'top' ? ' top' : ''), role: 'region', 'aria-label': 'Aviso' },
            h('p', null, b.text),
            link,
        );
        if (bid) link?.addEventListener('click', () => send('banner.clicked', { banner_id: bid, placement }, true));
        if (placement === 'top') {
            // Arriba va flotante (sin empujar la página) y se puede cerrar.
            collapse(host);
            const close = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
            const o = overlayHost('banner');
            close.addEventListener('click', () => o.remove());
            box.append(close);
            shadow(o, css(x)).append(box);
        } else shadow(host, css(x)).append(box);
        if (bid) seen(box, () => send('banner.viewed', { banner_id: bid, placement }));
    });
}

register({
    reco: (host, _w, x, ctx) => reco(host, x, ctx),
    bis: (host, _w, x, ctx) => bis(host, x, ctx),
    points: (host, _w, x, ctx) => points(host, x, ctx),
    banner: (host, _w, x, ctx) => banner(host, x, ctx),
});
