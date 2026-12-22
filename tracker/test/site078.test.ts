/* Los avisos del sitio que no estorban (0.78.0): barra de abajo, aviso por segmento, «Avísame» por opción y sin repetir. */
import { beforeEach, describe, expect, it, vi } from 'vitest';
import { needsVisitor, visitorMatch } from '../widgets/lib/targeting';
import type { WidgetCfg } from '../widgets/lib/types';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, overlay, renderer, tick } from './whelpers';

const W = window as unknown as Record<string, unknown>;
const html = document.documentElement;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    html.removeAttribute('style');
    delete W['jQuery'];
    document.querySelectorAll('igr-w').forEach((e) => e.remove());
    setUrl('https://tienda.co/producto/camiseta/');
});

function slot(kind: string, data: Record<string, unknown>, auto = false): HTMLElement {
    const s = document.createElement('div');
    s.setAttribute('data-igr-slot', kind);
    s.setAttribute('data-igr-ctx', JSON.stringify(data));
    if (auto) s.setAttribute('data-igr-auto', '1');
    s.style.minHeight = '44px';
    document.body.append(s);
    return s;
}

describe('solo para quien no ha comprado', () => {
    it('se decide en el navegador con visitor.json: a un comprador no se le muestra', () => {
        const w = { id: 'wg_1', kind: 'popup', targeting: { no_buyers: true } } as WidgetCfg;
        expect(needsVisitor(w)).toBe(true);
        expect(visitorMatch(w, { buyer: true })).toBe(false);
        expect(visitorMatch(w, { buyer: false })).toBe(true);
        // Sin saber, se muestra: la tienda lo comprueba al usar el cupón.
        expect(visitorMatch(w, {})).toBe(true);
        expect(visitorMatch({ ...w, targeting: {} } as WidgetCfg, { buyer: true })).toBe(true);
    });
});

describe('aviso por segmento arriba', () => {
    const notice = { id: 'bn_01JG2M7QABCDEFGHJKMNPQRSTV', text: 'Envío gratis hoy', cta: 'Ver', url: 'https://tienda.co/envios', style: 'info' };
    let now: Record<string, unknown> = notice;
    const open = async (analytics = true): Promise<HTMLElement | null> => {
        fakeTracker(analytics);
        document.cookie = '_igr_aid=anon-1; path=/';
        hubFetch({ '/banner': () => [200, { banner: now }] });
        const x = await ctx();
        await import('../widgets/notice');
        renderer('banner')(slot('banner', { placement: 'top' }), null, x, { placement: 'top' });
        await tick();
        return document.querySelector<HTMLElement>('[data-igr-w=banner]');
    };
    const close = (o: HTMLElement | null): void => (o?.shadowRoot?.querySelector('button.x') as HTMLButtonElement).click();

    beforeEach(() => {
        now = notice;
        vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(48);
    });

    it('empuja la página en vez de taparla y al cerrarlo la deja como estaba', async () => {
        const o = await open();
        expect(html.style.getPropertyValue('margin-top')).toBe('48px');
        close(o);
        expect(html.style.getPropertyValue('margin-top')).toBe('');
        expect(document.querySelector('[data-igr-w=banner]')).toBeNull();
    });

    it('cerrado no vuelve en una semana; si el aviso cambia o es otro, sí', async () => {
        close(await open());
        expect(await open()).toBeNull();
        // El negocio le cambió el texto: es otro aviso para quien lo cerró.
        now = { ...notice, text: 'Envío gratis hasta el viernes' };
        const changed = await open();
        expect(changed?.shadowRoot?.textContent).toContain('hasta el viernes');
        changed?.remove();
        now = { ...notice, id: 'bn_01JG2M7QZZZZZZZZZZZZZZZZZZ' };
        const other = await open();
        expect(other).not.toBeNull();
        other?.remove();
        // Pasada la semana, el mismo aviso vuelve.
        now = notice;
        const at = Date.now();
        vi.spyOn(Date, 'now').mockReturnValue(at + 8 * 864e5);
        expect(await open()).not.toBeNull();
    });

    it('sin consentimiento de analítica se recuerda solo en la sesión', async () => {
        close(await open(false));
        expect(localStorage.getItem('_igr_bn')).toBeNull();
        expect(sessionStorage.getItem('_igr_bn')).toContain(notice.id);
        expect(await open(false)).toBeNull();
    });
});

describe('una barra de abajo sube los botones flotantes', () => {
    /** `ResizeObserver` de prueba: avisa al observar y con `fire`. */
    let fire: () => void = () => undefined;
    beforeEach(() => {
        const all: (() => void)[] = [];
        class RO {
            constructor(private cb: () => void) {
                all.push(cb);
            }
            observe(): void {
                this.cb();
            }
            disconnect(): void {}
        }
        vi.stubGlobal('ResizeObserver', RO);
        fire = () => all.forEach((f) => f());
        vi.spyOn(HTMLElement.prototype, 'offsetHeight', 'get').mockReturnValue(60);
    });

    it('la barra de la tienda abajo, mientras está; arriba no mueve nada', async () => {
        fakeTracker(true);
        const cfg = { id: 'wg_b', kind: 'store_bar', content: { mode: 'free_shipping', amount: '100000', text: 'Te faltan {faltan}', done_text: 'Listo' }, design: { position: 'bottom' } } as unknown as WidgetCfg;
        const x = await ctx([cfg]);
        (W['igrConfig'] as Record<string, unknown>)['platform'] = 'woocommerce';
        await import('../widgets/store');
        renderer('store_bar')(null, x.live(cfg), x, {});
        expect(html.style.getPropertyValue('--igb')).toBe('60px');
        (overlay('store_bar').querySelector('button.x') as HTMLButtonElement).click();
        fire(); // El navegador avisa cuando el elemento sale de la página.
        expect(html.style.getPropertyValue('--igb')).toBe('0px');

        const top = { ...cfg, id: 'wg_t', design: { position: 'top' } } as unknown as WidgetCfg;
        renderer('store_bar')(null, x.live(top), x, {});
        fire();
        expect(html.style.getPropertyValue('--igb')).not.toBe('60px');
    });

    it('el botón de compra fijo, solo mientras se ve', async () => {
        fakeTracker(true);
        let see: (up: boolean) => void = () => undefined;
        class IO {
            constructor(cb: (es: unknown[]) => void) {
                see = (up) => cb([{ isIntersecting: !up, boundingClientRect: { bottom: up ? -10 : 200 } }]);
            }
            observe(): void {}
        }
        vi.stubGlobal('IntersectionObserver', IO);
        document.body.innerHTML = '<form class="cart"><button class="single_add_to_cart_button">Agregar</button></form>';
        W['igrPage'] = { type: 'product', product: { id: '70', name: 'Camiseta', price: '50000', inStock: true } };
        const cfg = { id: 'wg_s', kind: 'sticky_buy', content: {}, design: {} } as unknown as WidgetCfg;
        const x = await ctx([cfg]);
        await import('../widgets/store');
        renderer('sticky_buy')(null, x.live(cfg), x, {});
        see(true);
        expect(html.style.getPropertyValue('--igb')).toBe('60px');
        see(false);
        expect(html.style.getPropertyValue('--igb')).toBe('0px');
    });

    it('la barra de captación abajo también, y el chat, WhatsApp y las demás burbujas la usan', async () => {
        fakeTracker(true);
        const bar = { id: 'wg_c', kind: 'bar', content: { title: 'Hola', url: 'https://tienda.co/oferta', cta: 'Ver' }, design: { position: 'bottom' } } as unknown as WidgetCfg;
        const x = await ctx([bar]);
        await import('../widgets/capture');
        renderer('bar')(null, x.live(bar), x, {});
        expect(html.style.getPropertyValue('--igb')).toBe('60px');

        const fs = await import('node:fs');
        for (const f of ['chat', 'wa', 'capture', 'loyalty', 'runtime']) expect(fs.readFileSync('widgets/' + f + '.ts', 'utf8'), f).toContain('var(--igb');
    });
});

describe('«Avísame» de la opción elegida', () => {
    type Fn = (e: { type: string; target: Element }, v?: unknown) => void;
    /** Lo mínimo de jQuery y del formulario de variaciones de WooCommerce. */
    function woo(pid: string): { pick: (v: unknown, form?: Element) => void; clear: () => void; asked: string[] } {
        const form = document.createElement('form');
        form.className = 'variations_form cart';
        form.setAttribute('data-product_id', pid);
        document.body.append(form);
        const on: Record<string, Fn[]> = {};
        const asked: string[] = [];
        W['jQuery'] = () => ({
            on: (evs: string, fn: Fn) => evs.split(' ').forEach((e) => (on[e] = (on[e] ?? []).concat(fn))),
            trigger: (e: string) => asked.push(e),
        });
        const send = (type: string, target: Element, v?: unknown): void => (on[type] ?? []).forEach((f) => f({ type, target }, v));
        return { pick: (v, f = form) => send('found_variation', f, v), clear: () => send('reset_data', form), asked };
    }
    const boot = async (options: string): Promise<{ s: HTMLElement; calls: ReturnType<typeof hubFetch>; w: ReturnType<typeof woo> }> => {
        fakeTracker(true);
        const calls = hubFetch({ '/watch': () => [200, { ok: true, message: 'Listo. Te avisaremos cuando vuelva.' }] });
        const x = await ctx();
        const w = woo('70');
        await import('../widgets/commerce');
        const data = { productId: '70', kind: 'back_in_stock', options };
        const s = slot('bis', data, true);
        renderer('bis')(s, null, x, data);
        return { s, calls, w };
    };
    const button = (s: HTMLElement): HTMLButtonElement | null | undefined => (s.hidden ? null : s.shadowRoot?.querySelector<HTMLButtonElement>('button[aria-expanded]'));

    it('sale solo al elegir una agotada, guarda esa y no la que tiene stock', async () => {
        const { s, calls, w } = await boot('wait');
        expect(button(s) ?? null).toBeNull();
        expect(w.asked).toEqual(['check_variations']); // la que ya venía elegida
        w.pick({ variation_id: 71, is_in_stock: true });
        expect(button(s) ?? null).toBeNull();
        w.pick({ variation_id: 72, is_in_stock: false });
        button(s)?.click();
        const root = s.shadowRoot as ShadowRoot;
        const input = root.querySelector('input') as HTMLInputElement;
        input.value = 'ana@ejemplo.com';
        // WooCommerce repite el evento con la misma opción: no se borra lo escrito.
        w.pick({ variation_id: 72, is_in_stock: false });
        expect((root.querySelector('input') as HTMLInputElement).value).toBe('ana@ejemplo.com');
        root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
        await tick();
        expect(calls.map((c) => c.body?.['product_id'])).toEqual(['72']);
        expect(root.querySelector('.ok')?.textContent).toContain('Te avisaremos');
        // Otra talla agotada: se puede pedir también; otra con stock o ninguna: se esconde.
        w.pick({ variation_id: 73, is_in_stock: false });
        expect(root.querySelector('.ok')).toBeNull();
        expect(button(s)).not.toBeNull();
        w.clear();
        expect(s.hidden).toBe(true);
        // El formulario de otro producto (vista rápida) no lo cambia.
        const other = document.createElement('form');
        other.className = 'variations_form';
        other.setAttribute('data-product_id', '99');
        w.pick({ variation_id: 100, is_in_stock: false }, other);
        expect(s.hidden).toBe(true);
    });

    it('con todo agotado se ve desde el principio y es del producto hasta que se elige una opción', async () => {
        const { s, calls, w } = await boot('any');
        const ask = async (): Promise<void> => {
            const root = s.shadowRoot as ShadowRoot;
            (root.querySelector('input') as HTMLInputElement).value = 'ana@ejemplo.com';
            root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
            await tick();
        };
        expect(button(s)).toBeTruthy();
        await ask();
        w.pick({ variation_id: 72, is_in_stock: false });
        await ask();
        expect(calls.map((c) => c.body?.['product_id'])).toEqual(['70', '72']);
    });
});

describe('lo que el plugin pone solo no sale dos veces', () => {
    it('si el negocio ya lo puso a la vista, se recoge el del plugin', async () => {
        fakeTracker(true);
        const calls = hubFetch({ '/points': () => [200, { points: 150 }] });
        const x = await ctx();
        await import('../widgets/commerce');
        const data = { productId: '88', price: '1000.00' };
        const auto = slot('points', data, true);
        const own = slot('points', { productId: '88' });
        const visible = vi.spyOn(own, 'getClientRects').mockReturnValue([{}] as unknown as DOMRectList);
        const run = (s: HTMLElement): void => void renderer('points')(s, null, x, data);
        run(auto);
        run(own);
        await tick();
        expect(auto.hidden).toBe(true);
        expect(own.shadowRoot?.textContent).toContain('Gana 150 puntos');
        expect(calls).toHaveLength(1);

        // Uno escondido (una sección solo para computador) no cuenta, ni el de otro producto.
        visible.mockReturnValue([] as unknown as DOMRectList);
        const again = slot('points', data, true);
        const other = slot('points', { productId: '99' });
        vi.spyOn(other, 'getClientRects').mockReturnValue([{}] as unknown as DOMRectList);
        run(again);
        await tick();
        expect(again.hidden).toBe(false);
    });
});
