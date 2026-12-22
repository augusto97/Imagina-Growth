import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, renderer, tick } from './whelpers';
import type { Ctx } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;

function slot(kind: string): HTMLElement {
    const s = document.createElement('div');
    s.className = 'igr-slot';
    s.setAttribute('data-igr-slot', kind);
    s.style.minHeight = '40px';
    document.body.append(s);
    return s;
}

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/producto/pintura/');
});

const product = { id: '91', name: 'Rodillo profesional', price: '25000.00', regular_price: '30000.00', sale_price: '25000.00', currency: 'COP', image: 'https://tienda.co/91.jpg', url: 'https://tienda.co/p/91', rating_avg: 4.5, rating_count: 12 };

describe('recomendaciones', () => {
    it('pide /reco con el tipo y el contexto, y pinta tarjetas accesibles', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        const calls = hubFetch({ '/reco': () => [200, { kind: 'para_ti', products: [product, { ...product, id: '92', url: 'javascript:alert(1)' }] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'para_ti', productId: '88', limit: 4 });
        await tick();
        const q = calls[0]?.url.searchParams;
        expect(calls[0]?.url.pathname).toBe('/p/pk_x/reco');
        expect(Object.fromEntries(q ?? [])).toEqual({ kind: 'para_ti', product_id: '88', aid: 'aid-12345678', limit: '4' });
        const root = s.shadowRoot as ShadowRoot;
        expect(root.querySelector('h2')?.textContent).toBe('Recomendados para ti');
        const cards = root.querySelectorAll('.pc');
        expect(cards).toHaveLength(2);
        expect(cards[0]?.querySelector('a')?.getAttribute('href')).toBe('https://tienda.co/p/91');
        expect(cards[1]?.querySelector('a')?.getAttribute('href')).toBe('#');
        expect(cards[0]?.querySelector('del')?.textContent).toContain('30.000');
        expect(cards[0]?.querySelector('[role=img]')?.getAttribute('aria-label')).toBe('4,5 de 5 estrellas, 12 reseñas');
    });

    it('sin productos se recoge el espacio; los tipos no personales no mandan aid', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        const calls = hubFetch({ '/reco': () => [200, { products: [] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'bought_together', productId: '88' });
        await tick();
        expect(calls[0]?.url.searchParams.get('aid')).toBeNull();
        expect(s.hidden).toBe(true);
        expect(s.style.minHeight).toBe('0');
    });
});

describe('avísame', () => {
    it('un campo para correo o WhatsApp, casilla de marketing opcional y POST /watch', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/watch': () => [200, { ok: true, message: 'Te avisaremos cuando vuelva.' }] });
        const x = await ctx([], { consents: [{ channel: 'email', label: 'Quiero recibir ofertas por correo.', version: 'v1' }] });
        await import('../widgets/commerce');
        const s = slot('bis');
        renderer('bis')(s, null, x, { productId: '88', kind: 'back_in_stock' });
        const root = s.shadowRoot as ShadowRoot;
        const open = root.querySelector('button') as HTMLButtonElement;
        expect(open.textContent).toBe('Avísame cuando vuelva');
        expect(open.getAttribute('aria-expanded')).toBe('false');
        open.click();
        const input = root.querySelector('input[type=text]') as HTMLInputElement;
        expect(root.querySelector('label[for="' + input.id + '"]')?.textContent).toBe('Tu correo o WhatsApp');
        const ck = root.querySelector('label.ck') as HTMLElement;
        expect(ck.hidden).toBe(true); // WhatsApp sin texto del hub: no hay casilla
        // `.ck` es flex: sin la regla de `[hidden]` la casilla vacía se veía igual.
        expect(Array.from(root.querySelectorAll('style')).map((st) => st.textContent).join('')).toContain('[hidden]{display:none!important}');
        input.value = 'ana@example.com';
        input.dispatchEvent(new Event('input'));
        expect(ck.hidden).toBe(false);
        expect((ck.querySelector('input') as HTMLInputElement).checked).toBe(false);
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(calls[0]?.body).toEqual({ anonymous_id: null, product_id: '88', kind: 'back_in_stock', consents: { email: false }, consent_version: 'v1', email: 'ana@example.com' });
        expect(root.querySelector('[role=status]')?.textContent).toBe('Te avisaremos cuando vuelva.');
    });
});

describe('puntos y banner', () => {
    it('«Gana N puntos» o se recoge si no hay programa', async () => {
        fakeTracker(true);
        hubFetch({ '/points': (u) => [200, u.searchParams.get('product_id') === '88' ? { points: 150, label: 'Gana 150 Puntos Pintor' } : { points: 0 }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const a = slot('points');
        const b = slot('points');
        renderer('points')(a, null, x, { productId: '88', price: '150000.00' });
        renderer('points')(b, null, x, { productId: '89' });
        await tick();
        expect(a.shadowRoot?.querySelector('.pts')?.textContent).toBe('Gana 150 Puntos Pintor');
        expect(b.hidden).toBe(true);
    });

    it('banner de Mi cuenta con el token; null se recoge', async () => {
        fakeTracker(true);
        W['igrUser'] = { token: 'abc.' + 'f'.repeat(64) };
        const calls = hubFetch({ '/banner': (u) => [200, { banner: u.searchParams.get('placement') === 'account' ? { text: 'Eres VIP: envío gratis este mes', cta: 'Ver beneficios', url: 'https://tienda.co/vip', style: 'vip' } : null }] });
        const x = await ctx();
        await import('../widgets/commerce');
        await import('../widgets/notice');
        const acc = slot('banner');
        const top = slot('banner');
        renderer('banner')(acc, null, x, { placement: 'account' });
        renderer('banner')(top, null, x, { placement: 'top' });
        await tick();
        expect(calls[0]?.url.searchParams.get('token')).toBe('abc.' + 'f'.repeat(64));
        expect(acc.shadowRoot?.querySelector('.bn.vip p')?.textContent).toBe('Eres VIP: envío gratis este mes');
        expect(top.hidden).toBe(true);
    });
});

/** `IntersectionObserver` de prueba: `fire(ratio)` avisa a todos los que observan. */
function fakeIo(): { fire: (ratio: number, height?: number) => void; count: () => number } {
    const all: { cb: IntersectionObserverCallback; els: Element[]; off: boolean }[] = [];
    class IO {
        private o: { cb: IntersectionObserverCallback; els: Element[]; off: boolean };
        constructor(cb: IntersectionObserverCallback) {
            this.o = { cb, els: [], off: false };
            all.push(this.o);
        }
        observe(el: Element): void {
            this.o.els.push(el);
        }
        disconnect(): void {
            this.o.off = true;
        }
    }
    vi.stubGlobal('IntersectionObserver', IO);
    return {
        fire: (ratio, height = 100) => {
            for (const o of all)
                if (!o.off)
                    o.cb(
                        o.els.map((target) => ({ target, intersectionRatio: ratio, isIntersecting: ratio > 0, intersectionRect: { height } }) as unknown as IntersectionObserverEntry),
                        o as unknown as IntersectionObserver,
                    );
        },
        count: () => all.filter((o) => !o.off).length,
    };
}

const tracked = (pushed: unknown[][], name: string): unknown[] => pushed.filter((c) => c[0] === 'track' && c[1] === name).map((c) => c[2]);

describe('lo que se ve y se toca (v9, W5)', () => {
    it('recomendaciones: la vista cuenta una vez y solo con la mitad a la vista; el clic lleva el producto y su lugar', async () => {
        const pushed = fakeTracker(true);
        const io = fakeIo();
        hubFetch({ '/reco': () => [200, { products: [product, { ...product, id: '92', url: 'https://tienda.co/p/92' }, { ...product, id: '93', url: 'https://tienda.co/p/93' }] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'trending', limit: 2 });
        await tick();
        io.fire(0.3, 120); // asomó un poco: no cuenta
        expect(tracked(pushed, 'recommendation.viewed')).toEqual([]);
        io.fire(0.6);
        io.fire(1);
        expect(tracked(pushed, 'recommendation.viewed')).toEqual([{ kind: 'trending', product_ids: ['91', '92'] }]);
        expect(io.count()).toBe(0);

        const links = (s.shadowRoot as ShadowRoot).querySelectorAll<HTMLAnchorElement>('.pc a');
        links[1]?.addEventListener('click', (e) => e.preventDefault());
        links[1]?.querySelector('span')?.dispatchEvent(new MouseEvent('click', { bubbles: true, composed: true, cancelable: true }));
        expect(tracked(pushed, 'recommendation.clicked')).toEqual([{ kind: 'trending', product_id: '92', position: 2 }]);
        // El clic sale ya, antes de navegar.
        expect(pushed.at(-1)).toEqual(['flush']);
        // Un clic fuera del enlace (las estrellas) no cuenta.
        (s.shadowRoot as ShadowRoot).querySelector('.pc [role=img]')?.dispatchEvent(new MouseEvent('click', { bubbles: true }));
        expect(tracked(pushed, 'recommendation.clicked')).toHaveLength(1);
    });

    it('un bloque más alto que la pantalla cuenta con media pantalla a la vista', async () => {
        const pushed = fakeTracker(true);
        const io = fakeIo();
        hubFetch({ '/reco': () => [200, { products: [product] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        renderer('reco')(slot('reco'), null, x, { kind: 'para_ti' });
        await tick();
        io.fire(0.3, window.innerHeight / 2);
        expect(tracked(pushed, 'recommendation.viewed')).toEqual([{ kind: 'para_ti', product_ids: ['91'] }]);
    });

    it('banner: vista y clic con su id; uno sin id del hub no se cuenta', async () => {
        const pushed = fakeTracker(true);
        const io = fakeIo();
        hubFetch({
            '/banner': (u) => [200, { banner: u.searchParams.get('placement') === 'account' ? { id: 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', text: 'Tienes 500 puntos', cta: 'Canjear', url: 'https://tienda.co/recompensas', style: 'brand' } : { id: 'x', text: 'Envío gratis' } }],
        });
        const x = await ctx();
        await import('../widgets/commerce');
        await import('../widgets/notice');
        const acc = slot('banner');
        renderer('banner')(acc, null, x, { placement: 'account' });
        renderer('banner')(slot('banner'), null, x, { placement: 'top' });
        await tick();
        io.fire(1);
        expect(tracked(pushed, 'banner.viewed')).toEqual([{ banner_id: 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', placement: 'account' }]);
        const a = acc.shadowRoot?.querySelector('a') as HTMLAnchorElement;
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        expect(tracked(pushed, 'banner.clicked')).toEqual([{ banner_id: 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', placement: 'account' }]);
        expect(pushed.at(-1)).toEqual(['flush']);
    });

    it('sin IntersectionObserver no inventa vistas', async () => {
        const pushed = fakeTracker(true);
        vi.stubGlobal('IntersectionObserver', undefined);
        hubFetch({ '/reco': () => [200, { products: [product] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        renderer('reco')(slot('reco'), null, x, { kind: 'trending' });
        await tick();
        expect(tracked(pushed, 'recommendation.viewed')).toEqual([]);
    });
});

describe('con el color de la tienda (W2)', () => {
    /** El contexto con el `theme` que manda `widgets.json`. */
    async function themed(theme?: Record<string, string>): Promise<Ctx> {
        W['igrConfig'] = { currency: 'COP' };
        W['__igrWidgets'] = { widgets: [], consents: [], theme };
        const rt = await import('../widgets/runtime');
        return rt.makeCtx(BASE);
    }
    const style = (el: HTMLElement): string => el.shadowRoot?.querySelector('style')?.textContent ?? '';

    it('«avísame» y el banner «marca» con el color de la marca del hub; los demás estilos siguen sólidos', async () => {
        fakeTracker(true);
        W['igrUser'] = { token: 'abc.' + 'f'.repeat(64) };
        hubFetch({ '/banner': () => [200, { banner: { id: 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', text: 'Envío gratis', style: 'brand' } }] });
        const x = await themed({ accent: '#7A1F1F', accent_text: '#FFFFFF' });
        expect(x.theme?.accent).toBe('#7A1F1F');
        await import('../widgets/commerce');
        await import('../widgets/notice');
        const b = slot('bis');
        const bn = slot('banner');
        renderer('bis')(b, null, x, { productId: '88' });
        renderer('banner')(bn, null, x, { placement: 'account' });
        await tick();
        expect(style(b)).toContain(':host{--a:#7A1F1F;--at:#FFFFFF}');
        expect(b.shadowRoot?.querySelector('button')?.textContent).toBe('Avísame cuando vuelva');
        expect(bn.shadowRoot?.querySelector('.bn.brand')).not.toBeNull();
        expect(style(bn)).toContain(':host{--a:#7A1F1F;--at:#FFFFFF}');
        expect(style(bn)).toContain('.bn.info{background:#1e40af;color:#fff}');
    });

    it('sin color en el hub usa el del tema del sitio; sin ninguno, el de siempre', async () => {
        fakeTracker(true);
        hubFetch({ '/reco': () => [200, { products: [product] }] });
        document.body.style.setProperty('--wp--preset--color--primary', '#0e7490');
        let x = await themed();
        expect(x.theme).toBeUndefined();
        await import('../widgets/commerce');
        const a = slot('reco');
        renderer('reco')(a, null, x, { kind: 'trending' });
        await tick();
        expect(style(a)).toContain(':host{--a:#0e7490;--at:#ffffff}');
        document.body.style.removeProperty('--wp--preset--color--primary');
        x = await themed();
        const c = slot('bis');
        renderer('bis')(c, null, x, { productId: '88' });
        expect(style(c)).toContain('--a:#1d4ed8');
        expect(style(c)).not.toContain('}:host{--a:');
    });
});

describe('tarjetas que venden (0.34.0, W8)', () => {
    const quick = { ...product, quick_add: true };
    function storeApi(): void {
        const l = document.createElement('link');
        l.rel = 'https://api.w.org/';
        l.href = 'https://tienda.co/wp-json/';
        document.head.append(l);
    }

    it('«Agregar al carrito» en las simples con stock: cuenta el clic y agrega con la Store API', async () => {
        const pushed = fakeTracker(true);
        storeApi();
        const calls = hubFetch({
            '/reco': () => [200, { products: [quick, { ...product, id: '92', url: 'https://tienda.co/p/92', quick_add: false }] }],
            '/wc/store/v1/cart': () => [200, {}],
            '/cart/add-item': () => [201, {}],
        });
        const x = await ctx([], { platform: 'woocommerce' });
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'trending' });
        await tick();
        const cards = (s.shadowRoot as ShadowRoot).querySelectorAll('.pc');
        const add = cards[0]?.querySelector('button.ad') as HTMLButtonElement;
        expect(add.textContent).toBe('Agregar al carrito');
        expect(cards[1]?.querySelector('button.ad')).toBeNull(); // con opciones: se elige en su ficha
        add.click();
        await tick();
        expect(tracked(pushed, 'recommendation.clicked')).toEqual([{ kind: 'trending', product_id: '91', position: 1 }]);
        const item = calls.find((c) => c.url.pathname.endsWith('/cart/add-item'));
        expect(item?.url.href).toBe('https://tienda.co/wp-json/wc/store/v1/cart/add-item');
        expect(item?.body).toEqual({ id: 91, quantity: 1 });
        expect(add.textContent).toBe('¡Agregado!');
        expect(add.disabled).toBe(true);
    });

    it('fuera de WooCommerce no hay botón', async () => {
        fakeTracker(true);
        hubFetch({ '/reco': () => [200, { products: [quick] }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'trending' });
        await tick();
        expect((s.shadowRoot as ShadowRoot).querySelector('button.ad')).toBeNull();
    });

    it('«Llévalos juntos»: el producto de la ficha y dos más, el total de lo marcado y un solo botón', async () => {
        const pushed = fakeTracker(true);
        storeApi();
        const calls = hubFetch({
            '/reco': () => [200, { products: [quick, { ...quick, id: '92', name: 'Bandeja', price: '12000.00', sale_price: null, regular_price: '12000.00' }, { ...quick, id: '93' }] }],
            '/wc/store/v1/cart': () => [200, {}],
            '/cart/add-item': () => [201, {}],
        });
        const x = await ctx([], { platform: 'woocommerce' });
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'bought_together', productId: '88', main: { id: '88', name: 'Pintura azul', price: '45000.00', image: null } });
        await tick();
        const box = (s.shadowRoot as ShadowRoot).querySelector('.bd') as HTMLElement;
        expect(box.getAttribute('role')).toBe('group');
        expect(box.querySelector('h3')?.textContent).toBe('Llévalos juntos');
        const rows = box.querySelectorAll('label.bi');
        expect(Array.from(rows).map((r) => r.querySelector('.bm')?.textContent)).toEqual(['Este producto: Pintura azul', 'Rodillo profesional', 'Bandeja']);
        const btn = box.querySelector(':scope > button') as HTMLButtonElement;
        expect(btn.textContent).toBe('Agregar los 3 al carrito');
        expect(box.querySelector('.bt b')?.textContent).toMatch(/82\.000/); // 45.000 + 25.000 + 12.000
        const cb = rows[1]?.querySelector('input') as HTMLInputElement;
        cb.checked = false;
        cb.dispatchEvent(new Event('change'));
        expect(btn.textContent).toBe('Agregar los 2 al carrito');
        expect(box.querySelector('.bt b')?.textContent).toMatch(/57\.000/);
        btn.click();
        await tick();
        expect(calls.filter((c) => c.url.pathname.endsWith('/cart/add-item')).map((c) => c.body)).toEqual([
            { id: 88, quantity: 1 },
            { id: 92, quantity: 1 },
        ]);
        // Solo los recomendados cuentan como clic en la recomendación, con su lugar.
        expect(tracked(pushed, 'recommendation.clicked')).toEqual([{ kind: 'bought_together', product_id: '92', position: 2 }]);
        expect(box.querySelector('[role=status]')?.textContent).toBe('¡Listo! Ya están en tu carrito.');
    });

    it('«Llévalos juntos»: al reintentar no repite el que ya había entrado (0.81.0)', async () => {
        fakeTracker(true);
        storeApi();
        // El primero ya estaba una vez en el carrito; el segundo falla en el primer intento.
        const cart: Record<string, number> = { '88': 1 };
        let fail = true;
        const calls = hubFetch({
            '/reco': () => [200, { products: [quick] }],
            '/wc/store/v1/cart': () => [200, { items: Object.entries(cart).map(([id, quantity]) => ({ id: Number(id), quantity })) }],
            '/cart/add-item': (_u, body) => {
                const id = String(body?.['id']);
                if (id !== '88' && fail) return [500, {}];
                cart[id] = (cart[id] ?? 0) + 1;
                return [201, {}];
            },
        });
        const x = await ctx([], { platform: 'woocommerce' });
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'bought_together', productId: '88', main: { id: '88', name: 'Pintura azul', price: '45000.00', image: null } });
        await tick();
        const box = (s.shadowRoot as ShadowRoot).querySelector('.bd') as HTMLElement;
        const btn = box.querySelector(':scope > button') as HTMLButtonElement;
        btn.click();
        await tick(10);
        expect(box.querySelector('[role=status]')?.textContent).toBe('No pudimos agregarlos. Inténtalo de nuevo.');
        fail = false;
        btn.click();
        await tick(10);
        expect(box.querySelector('[role=status]')?.textContent).toBe('¡Listo! Ya están en tu carrito.');
        expect(cart).toEqual({ '88': 2, [String(quick.id)]: 1 });
        expect(calls.filter((c) => c.url.pathname.endsWith('/cart/add-item'))).toHaveLength(3);
    });

    it('sin productos que se agreguen directo no hay «Llévalos juntos»', async () => {
        fakeTracker(true);
        hubFetch({ '/reco': () => [200, { products: [product] }] });
        const x = await ctx([], { platform: 'woocommerce' });
        await import('../widgets/commerce');
        const s = slot('reco');
        renderer('reco')(s, null, x, { kind: 'bought_together', productId: '88', main: { id: '88', name: 'Pintura', price: '45000.00' } });
        await tick();
        expect((s.shadowRoot as ShadowRoot).querySelector('.bd')).toBeNull();
        expect((s.shadowRoot as ShadowRoot).querySelectorAll('.pc')).toHaveLength(1);
    });
});
