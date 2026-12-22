/*
 * Conversión en la tienda (igr-w-store.js, 0.55.0, plugin 0.1.18; tracker/CLAUDE.md §8): la barra de envío gratis,
 * «sale hoy» o la cuenta regresiva (`store_bar`), el botón de compra fijo de la ficha (`sticky_buy`), los sugeridos al
 * agregar al carrito (`cart_suggest`) y la popularidad real de la ficha (`popularity`). No piden datos ni dan cupón.
 * La barra se ve al pintarse (el runtime cuenta su vista); los otros tres devuelven `false` («todavía no se ve») y
 * cuentan la suya cuando de verdad aparecen. Los cálculos van en lib/store.ts.
 */
import { addButton, woo } from './lib/cart';
import { h, linkUrl, loc, money, overlayHost, register, safeUrl, shadow, uid } from './lib/dom';
import { lift, low, pin } from './lib/pin';
import { added, buyButton, clock, cookie, fill, freeShip, popular, remaining, ship, toForm } from './lib/store';
import type { Ctx, Design, Live, Product } from './lib/types';

type JQ = (e: unknown) => { on: (ev: string, fn: (...a: unknown[]) => void) => unknown };
const WI = window as unknown as {
    igrPage?: { type?: string; product?: { id?: string | number; name?: string; price?: string; currency?: string; inStock?: boolean } };
    jQuery?: JQ;
    igr?: { push: (c: unknown[]) => unknown };
};

const CSS =
    // Barra, botón fijo y sugeridos con el fondo y el texto del tema; la barra de avance y los botones con el acento.
    '.br,.sb,.cs{position:fixed;z-index:2147482990;background:var(--b);color:var(--t);box-shadow:0 2px 14px rgba(0,0,0,.2)}' +
    '.br{left:0;right:0;display:flex;flex-wrap:wrap;gap:6px 14px;align-items:center;justify-content:center;padding:8px 48px 8px 16px;font-size:14px;text-align:center}' +
    '.top{top:0}.bottom{bottom:0;padding-bottom:calc(8px + env(safe-area-inset-bottom))}.br p{margin:0}' +
    '.pb{flex:0 1 160px;height:6px;border-radius:9px;background:rgba(128,128,128,.3);overflow:hidden}.pb i{display:block;width:0;height:100%;background:var(--a);transition:width .3s}' +
    '.go,a.ad{border-radius:8px;background:var(--a);color:var(--at);font-weight:600;text-decoration:none}.go{padding:5px 14px}' +
    '.x{position:absolute;right:6px;top:50%;transform:translateY(-50%);padding:2px 10px;border:0;background:none;color:inherit;font-size:22px;line-height:1}' +
    '@media (max-width:600px){.pb{flex-basis:100%}}' +
    // El botón fijo de la ficha: sube cuando el de la tienda quedó arriba, sin tapar la barra del sistema.
    '.sb{left:0;right:0;bottom:0;display:flex;align-items:center;gap:12px;padding:10px 16px calc(10px + env(safe-area-inset-bottom));transform:translateY(110%);visibility:hidden;transition:transform .2s,visibility .2s}' +
    '.sb.on{transform:none;visibility:visible}.sb p{flex:1;min-width:0;margin:0;line-height:1.3}.sb b{display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}.sb button{flex:none;padding:11px 18px;font-weight:600}' +
    // Los sugeridos: abajo a la derecha; en el celular, una hoja desde abajo.
    '.cs{z-index:2147482995;right:16px;bottom:16px;width:min(360px,calc(100% - 32px));max-height:70vh;overflow:auto;padding:16px;border-radius:14px;animation:igrs .25s ease-out}@keyframes igrs{from{opacity:0;transform:translateY(16px)}}' +
    '.cs .x{top:8px;transform:none}.cs h2{font-size:16px;margin:0 32px 8px 0}.cs ul{list-style:none;margin:0;padding:0}.cs li{display:flex;align-items:center;gap:10px;padding:8px 0;border-top:1px solid rgba(128,128,128,.25)}' +
    '.pl{flex:1;min-width:0;display:flex;align-items:center;gap:10px;color:inherit;text-decoration:none}.pl span{min-width:0}.pl img,.pi{flex:none;width:56px;height:56px;border-radius:8px;object-fit:cover;background:#f3f4f6}' +
    '.pl b{display:block;overflow:hidden;white-space:nowrap;text-overflow:ellipsis}.ad{flex:none;padding:6px 12px;font-size:14px}' +
    '@media (max-width:600px){.cs{right:0;bottom:0;width:100%;border-radius:16px 16px 0 0;padding-bottom:calc(16px + env(safe-area-inset-bottom))}}' +
    // La popularidad: una píldora sobria con los colores del tema (el borde con el acento: sobre un fondo blanco se ve igual).
    '.po{display:inline-block;margin:6px 0;padding:3px 12px;border:1px solid var(--a);border-radius:99px;background:var(--b);color:var(--t);font-size:14px;font-weight:600}';

/** Los colores del tema del widget (ya legibles desde el hub) como variables. */
const vars = (d: Design): string => (d.bg ? '--b:' + d.bg + ';' : '') + (d.text ? '--t:' + d.text + ';' : '') + (d.accent ? '--a:' + d.accent + ';' : '') + (d.accent_text ? '--at:' + d.accent_text + ';' : '');

/** Llama `fn` cada `ms` mientras la pestaña está visible. */
const every = (ms: number, fn: () => void): ReturnType<typeof setInterval> => setInterval(() => document.hidden || fn(), ms);

/** Un evento del navegador por la cola del tracker (respeta el consentimiento); `now` lo envía ya (antes de navegar). */
function send(name: string, props: Record<string, unknown>, now?: boolean): void {
    try {
        WI.igr?.push(['track', name, props]);
        if (now) WI.igr?.push(['flush']);
    } catch {
        /* sin tracker */
    }
}

/** Cuenta la vista (frecuencia y `widget.shown`) una sola vez, cuando el widget aparece de verdad. */
function once(x: Ctx, live: Live): () => void {
    let done = false;
    return () => {
        if (!done) {
            done = true;
            x.mark(live, 'view');
            x.track('widget.shown', live);
        }
    };
}

/** jQuery de WooCommerce, si el sitio lo tiene. */
function on(events: string, fn: (...a: unknown[]) => void): void {
    try {
        WI.jQuery?.(document.body).on(events, fn);
    } catch {
        /* sin jQuery */
    }
}

/**
 * La barra de la tienda, arriba (empuja la página como la de captación) o abajo, con su X. Envío gratis (solo en
 * WooCommerce, con el total de la cookie `_igr_ct`), «sale hoy» (en la hora del negocio, con sus festivos) o la cuenta
 * regresiva hasta el fin real del widget (al llegar a cero se quita). `false` si no tiene qué decir.
 */
function bar(live: Live, x: Ctx): boolean {
    const c = live.content;
    const st = live.raw.store || {};
    let read: () => [string, number?] | null;
    if (c.mode === 'free_shipping') {
        const amount = Number(c.amount);
        if (!woo() || !(amount > 0)) return false;
        read = () => {
            const f = freeShip(Number(cookie('_igr_ct')) || 0, amount);
            return [fill(f.done ? c.done_text : c.text, { faltan: money(f.left, x.currency), minimo: money(amount, x.currency) }), f.pct];
        };
    } else if (c.mode === 'ships_today') {
        read = () => {
            const s = ship(Date.now(), st.tz || '', c.cutoff || '14:00', c.ship_days || [1, 2, 3, 4, 5], st.off || []);
            return s && ['left' in s ? fill(c.text, { tiempo: remaining(s.left) }) : fill(c.done_text, { dia: s.day })];
        };
    } else if (c.mode === 'countdown') {
        const end = Date.parse(st.ends || '');
        read = () => {
            const left = end - Date.now();
            return left > 0 ? [fill(c.text, { tiempo: clock(left) })] : null;
        };
    } else return false;
    if (!read()) return false;
    const host = overlayHost('store_bar');
    const root = shadow(host, CSS);
    const top = live.design.position !== 'bottom';
    // El texto que cambia se anuncia con calma; la cuenta regresiva es un `timer` (no se lee cada segundo).
    const p = h('p', c.mode === 'countdown' ? { role: 'timer' } : { role: 'status', 'aria-live': 'polite' });
    const fillBar = h('i');
    const url = linkUrl(c.url);
    const go = c.cta && url ? h('a', { class: 'go', href: url }, c.cta) : null;
    const close = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
    const box = h('div', { class: 'br ' + (top ? 'top' : 'bottom'), role: 'region', 'aria-label': 'Aviso', style: vars(live.design) }, p, c.mode === 'free_shipping' && h('span', { class: 'pb', 'aria-hidden': 'true' }, fillBar), go, close);
    root.append(box);
    const undo = top ? pin(box) : low(box);
    let gone = false;
    let timer: ReturnType<typeof setInterval> | undefined;
    const end = (): void => {
        if (gone) return;
        gone = true;
        clearInterval(timer);
        host.remove();
        undo?.();
    };
    const paint = (): void => {
        if (gone) return;
        const r = read();
        if (!r) return end();
        if (p.textContent !== r[0]) p.textContent = r[0];
        if (r[1] != null) fillBar.style.width = r[1] + '%';
    };
    paint();
    timer = every(c.mode === 'countdown' ? 1e3 : c.mode === 'ships_today' ? 3e4 : 1500, paint);
    document.addEventListener('visibilitychange', paint);
    if (c.mode === 'free_shipping') on('added_to_cart removed_from_cart updated_cart_totals wc_fragments_refreshed', paint);
    close.addEventListener('click', () => {
        end();
        x.mark(live, 'close');
        x.track('widget.closed', live);
    });
    root.addEventListener('keydown', (e) => (e as KeyboardEvent).key === 'Escape' && close.click());
    // Sin `widget.submitted`: no se dejan datos (el perfil lo diría) y una vista con «envío» la escondería para siempre.
    return true;
}

/**
 * Botón de compra fijo abajo en la ficha: aparece cuando el botón nativo quedó arriba fuera de la pantalla y se esconde
 * cuando vuelve a verse. Con variaciones (o el botón deshabilitado) lleva al formulario; si no, hace clic en el nativo.
 */
function sticky(live: Live, x: Ctx): false {
    const pg = WI.igrPage;
    const pr = pg?.product;
    const btn = buyButton();
    if (pg?.type !== 'product' || !pr || pr.inStock === false || !btn || typeof IntersectionObserver != 'function') return false;
    const c = live.content;
    const shown = once(x, live);
    const go = h('button', { type: 'button' }, c.cta || 'Agregar al carrito');
    const price = c.show_price !== false && Number(pr.price) > 0 ? (document.querySelector('form.variations_form') ? 'Desde ' : '') + money(pr.price, pr.currency || x.currency) : null;
    const box = h('div', { class: 'sb', role: 'region', 'aria-label': 'Compra rápida', style: vars(live.design) }, h('p', null, h('b', null, String(pr.name || '').slice(0, 120)), price), go);
    shadow(overlayHost('sticky_buy'), CSS).append(box);
    new IntersectionObserver((es) => {
        for (const e of es) {
            const up = !e.isIntersecting && e.boundingClientRect.bottom <= 0;
            box.classList.toggle('on', up);
            lift();
            if (up) shown();
        }
    }).observe(btn);
    go.addEventListener('click', () => {
        if (!toForm(btn)) return btn.click();
        let still = false;
        try {
            still = matchMedia('(prefers-reduced-motion:reduce)').matches;
        } catch {
            /* sin matchMedia */
        }
        (document.querySelector('form.variations_form') || btn.closest('form') || btn).scrollIntoView({ behavior: still ? 'auto' : 'smooth', block: 'center' });
    });
    return false;
}

/** Lo último que se mostró de la cookie `_igr_add` (en la sesión: no se repite en la página siguiente). */
const SEEN = 'igr_add';
const KIND = 'bought_together';

/**
 * Sugeridos al agregar al carrito: con la cookie `_igr_add` del plugin (al cargar, si tiene 120 s o menos, y cada 1,5 s)
 * o el `added_to_cart` de jQuery, pide lo que se compra junto y lo muestra en un panel abajo a la derecha. Cuenta
 * `recommendation.viewed` al mostrarse y `recommendation.clicked` al tocar un producto. Nunca en el carrito.
 */
function suggest(live: Live, x: Ctx): false {
    if (x.pageType === 'cart') return false;
    const c = live.content;
    const limit = Math.min(4, Math.max(1, Number(c.limit) || 3));
    const shown = once(x, live);
    let last: string | null = null;
    try {
        last = sessionStorage.getItem(SEEN);
    } catch {
        /* sin almacenamiento */
    }
    let cur = '';
    // Lo que se agrega desde el panel no abre otro panel encima.
    const mine: string[] = [];
    let host: HTMLElement | null = null;
    const close = (): void => {
        if (!host) return;
        host.remove();
        host = null;
        x.mark(live, 'close');
        x.track('widget.closed', live);
    };
    const paint = (ps: Product[]): void => {
        host?.remove();
        host = overlayHost('cart_suggest');
        const ids = ps.map((p) => String(p.id).slice(0, 64));
        const click = (i: number): void => send('recommendation.clicked', { kind: KIND, product_id: ids[i], position: i + 1 }, true);
        const t = uid('s');
        const xb = h('button', { type: 'button', class: 'x', 'aria-label': 'Cerrar' }, '×');
        xb.addEventListener('click', close);
        const list = h(
            'ul',
            null,
            ...ps.map((p, i) => {
                const url = safeUrl(p.url) || '#';
                const img = safeUrl(p.image);
                const add = addButton(
                    p,
                    () => {
                        mine.push(ids[i] as string);
                        click(i);
                    },
                    c.cta || 'Agregar',
                );
                return h(
                    'li',
                    null,
                    h('a', { class: 'pl', href: url }, img ? h('img', { src: img, alt: '', loading: 'lazy', width: 56, height: 56 }) : h('span', { class: 'pi' }), h('span', null, h('b', null, p.name), money(p.price, p.currency || x.currency))),
                    add || h('a', { class: 'ad', href: url }, 'Ver producto'),
                );
            }),
        );
        // Un solo oyente para los enlaces (el botón «Agregar» cuenta su clic antes de agregar).
        list.addEventListener('click', (e) => {
            const li = e.target instanceof Element && e.target.closest('a') ? e.target.closest('li') : null;
            const at = li ? Array.prototype.indexOf.call(list.children, li) : -1;
            if (at >= 0) click(at);
        });
        shadow(host, CSS).append(h('div', { class: 'cs', role: 'dialog', 'aria-modal': 'false', 'aria-labelledby': t, style: vars(live.design) }, xb, h('h2', { id: t }, c.title || 'Combínalo con'), list));
        shown();
        send('recommendation.viewed', { kind: KIND, product_ids: ids });
    };
    const open = (id: string): void => {
        if (!id || id === cur || mine.indexOf(id) >= 0) return;
        cur = id;
        void x.get<{ products?: Product[] }>('reco', { kind: KIND, product_id: id, limit }).then((r) => {
            const ps = r.status === 200 && Array.isArray(r.data.products) ? r.data.products.filter((p) => p && p.url && p.name && String(p.id) !== id).slice(0, limit) : [];
            if (ps.length && id === cur) paint(ps);
        });
    };
    // Un valor nuevo de la cookie (el mismo no se repite, tampoco en la página siguiente) de algo recién agregado.
    const check = (): void => {
        const v = cookie('_igr_add');
        if (!v || v === last) return;
        last = v;
        try {
            sessionStorage.setItem(SEEN, v);
        } catch {
            /* sin almacenamiento */
        }
        open(added(v, Date.now()) || '');
    };
    check();
    every(1500, check);
    on('added_to_cart', (...a) => {
        const b = a[3] as { attr?: (k: string) => unknown } | undefined;
        check();
        open(String((b && b.attr && b.attr('data-product_id')) || ''));
    });
    document.addEventListener('keydown', (e) => e.key === 'Escape' && close());
    return false;
}

/**
 * Popularidad real de la ficha: unidades vendidas (pedidos pagados) o vistas de la ficha, del hub. Solo con la cifra
 * ≥ `min` (nunca menos de 3), después del precio o, si no hay, antes del formulario del carrito.
 */
function popularity(live: Live, x: Ctx): false {
    const pg = WI.igrPage;
    const id = pg?.type === 'product' ? pg.product?.id : null;
    const c = live.content;
    if (id == null || id === '' || !c.text) return false;
    const m = c.metric === 'sold_7d' || c.metric === 'views_30d' ? c.metric : 'sold_30d';
    void x.get<Record<string, unknown>>('popularity', { product_id: String(id) }).then((r) => {
        const n = r.status === 200 ? popular(r.data[m], c.min) : null;
        let at: Element | null = null;
        for (const s of ['.summary .price', '.wp-block-woocommerce-product-price', '.product .price']) at = at || document.querySelector(s);
        const before = !at;
        at = at || document.querySelector('form.cart');
        if (n == null || !at) return;
        const host = document.createElement('igr-w');
        host.setAttribute('data-igr-w', 'popularity');
        at.insertAdjacentElement(before ? 'beforebegin' : 'afterend', host);
        shadow(host, CSS).append(h('p', { class: 'po', style: vars(live.design) }, fill(c.text, { n: new Intl.NumberFormat(loc()).format(n) })));
        once(x, live)();
    });
    return false;
}

register({
    store_bar: (_h, live, x) => !!live && bar(live, x),
    sticky_buy: (_h, live, x) => !!live && sticky(live, x),
    cart_suggest: (_h, live, x) => !!live && suggest(live, x),
    popularity: (_h, live, x) => !!live && popularity(live, x),
});
