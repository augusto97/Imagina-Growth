/* Conversión en la tienda (0.55.0, igr-w-store.js): barra de envío gratis, «sale hoy» y cuenta regresiva, botón de
 * compra fijo, sugeridos al agregar al carrito y popularidad real de la ficha. */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, overlay, renderer, tick } from './whelpers';
import { added, clock, fill, freeShip, popular, remaining, ship } from '../widgets/lib/store';
import type { Ctx, WidgetCfg } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    setUrl('https://tienda.co/producto/pintura/');
});
afterEach(() => {
    vi.useRealTimers();
});

/** Una hora de Bogotá (UTC−5) como instante. */
const bogota = (iso: string): number => Date.parse(iso + '-05:00');
const BOG = { tz: 'America/Bogota', off: ['2026-12-08'], ends: null };
const DAYS = [1, 2, 3, 4, 5];
const tracked = (pushed: unknown[][], name: string): unknown[] => pushed.filter((c) => c[0] === 'track' && c[1] === name).map((c) => c[2]);
const shownIds = (pushed: unknown[][]): unknown[] => tracked(pushed, 'widget.shown').map((p) => (p as { widget_id: string }).widget_id);
/** Intervalos y fecha falsos; `setTimeout` real para dejar que respondan las promesas. */
const fake = (now: number): void => {
    vi.useFakeTimers({ toFake: ['Date', 'setInterval', 'clearInterval'] });
    vi.setSystemTime(now);
};

async function load(w: WidgetCfg, extra: Record<string, unknown> = { platform: 'woocommerce' }): Promise<{ x: Ctx; out: unknown }> {
    const x = await ctx([w], extra);
    await import('../widgets/store');
    const out = renderer(w.kind)(null, x.live(w), x, {});
    return { x, out };
}

describe('cálculos (lib/store.ts)', () => {
    it('tiempo que falta y cuenta regresiva', () => {
        expect(remaining((2 * 60 + 15) * 6e4)).toBe('2 h 15 min');
        expect(remaining(15 * 6e4)).toBe('15 min');
        expect(remaining(120 * 6e4)).toBe('2 h');
        expect(remaining(10e3)).toBe('1 min');
        expect(clock(((2 * 24 + 3) * 3600 + 15 * 60 + 20) * 1e3)).toBe('2 d 03:15:20');
        expect(clock((3 * 3600 + 15 * 60 + 20) * 1e3)).toBe('03:15:20');
        expect(clock(400)).toBe('00:00:01');
        expect(fill('Te faltan {faltan} ({minimo}) {otra}', { faltan: 'A', minimo: 'B' })).toBe('Te faltan A (B) {otra}');
    });

    it('«sale hoy» en la hora del negocio: corte, fin de semana y festivos', () => {
        const at = (iso: string): ReturnType<typeof ship> => ship(bogota(iso), BOG.tz, '14:00', DAYS, BOG.off);
        expect(at('2026-12-10T11:45:00')).toEqual({ left: (2 * 60 + 15) * 6e4 }); // jueves
        expect(at('2026-12-10T14:00:00')).toEqual({ day: 'mañana' });
        expect(at('2026-12-11T15:30:00')).toEqual({ day: 'el lunes' }); // viernes después del corte
        expect(at('2026-12-12T09:00:00')).toEqual({ day: 'el lunes' }); // sábado
        expect(at('2026-12-13T09:00:00')).toEqual({ day: 'mañana' }); // domingo
        expect(at('2026-12-08T09:00:00')).toEqual({ day: 'mañana' }); // martes festivo
        expect(at('2026-12-07T16:00:00')).toEqual({ day: 'el miércoles' }); // lunes tarde y el martes es festivo
        // La hora del negocio, no la del visitante: 18:00 UTC son las 13:00 en Bogotá.
        expect(ship(Date.parse('2026-12-10T18:00:00Z'), BOG.tz, '14:00', DAYS, [])).toEqual({ left: 60 * 6e4 });
        expect(ship(bogota('2026-12-10T10:00:00'), 'Marte/Olympus', '14:00', DAYS, [])).toBeNull();
        expect(ship(bogota('2026-12-10T10:00:00'), BOG.tz, '25:00', DAYS, [])).toBeNull();
        expect(ship(bogota('2026-12-10T10:00:00'), BOG.tz, '14:00', [], [])).toBeNull();
    });

    it('envío gratis, popularidad y la cookie _igr_add', () => {
        expect(freeShip(99000, 150000)).toEqual({ left: 51000, pct: 66, done: false });
        expect(freeShip(150000, 150000)).toEqual({ left: 0, pct: 100, done: true });
        expect(freeShip(0.3, 0.1 + 0.2 + 1).left).toBe(1);
        expect(popular(5, 5)).toBe(5);
        expect(popular(4, 5)).toBeNull();
        expect(popular(3, 1)).toBe(3);
        expect(popular(2, 1)).toBeNull(); // nunca menos de 3
        expect(popular(null, 3)).toBeNull();
        expect(popular('12', 10)).toBe(12);
        const now = Date.parse('2026-12-10T15:00:00Z');
        expect(added('88.' + (now / 1e3 - 30), now)).toBe('88');
        expect(added('88.' + (now / 1e3 - 121), now)).toBeNull();
        expect(added('abc', now)).toBeNull();
        expect(added(null, now)).toBeNull();
    });
});

describe('barra de la tienda (store_bar)', () => {
    const fs = (o: Partial<WidgetCfg['content']> = {}, d: Record<string, unknown> = {}): WidgetCfg => ({
        id: 'wg_fs',
        kind: 'store_bar',
        content: { mode: 'free_shipping', text: 'Te faltan {faltan} para el envío gratis (desde {minimo})', done_text: '¡Tu pedido ya tiene envío gratis!', amount: '150000.00', ...o },
        design: { position: 'bottom', bg: '#111827', text: '#ffffff', accent: '#22c55e', accent_text: '#111827', ...d },
    });

    it('envío gratis: lo que falta y el avance con la cookie _igr_ct, al día cada 1,5 s y con los eventos de jQuery', async () => {
        fake(Date.now());
        fakeTracker(true);
        document.cookie = '_igr_ct=99000.00; Path=/';
        const handlers: Record<string, (...a: unknown[]) => void> = {};
        W['jQuery'] = () => ({ on: (ev: string, fn: (...a: unknown[]) => void) => ev.split(' ').forEach((e) => (handlers[e] = fn)) });
        const { out } = await load(fs());
        expect(out).toBe(true);
        const root = overlay('store_bar');
        const p = root.querySelector('p') as HTMLElement;
        expect(p.getAttribute('role')).toBe('status');
        expect(p.getAttribute('aria-live')).toBe('polite');
        expect(p.textContent).toMatch(/^Te faltan \$\s51\.000 para el envío gratis \(desde \$\s150\.000\)$/);
        const bar = root.querySelector('.pb i') as HTMLElement;
        expect(bar.style.width).toBe('66%');
        expect(root.querySelector('.br')?.getAttribute('style')).toContain('--b:#111827;--t:#ffffff;--a:#22c55e;--at:#111827;');
        expect(root.querySelector('.x')?.getAttribute('aria-label')).toBe('Cerrar');

        document.cookie = '_igr_ct=160000.00; Path=/';
        vi.advanceTimersByTime(1500);
        expect(p.textContent).toBe('¡Tu pedido ya tiene envío gratis!');
        expect(bar.style.width).toBe('100%');

        // Con jQuery no espera al siguiente turno: quitar un producto lo devuelve al momento.
        expect(Object.keys(handlers).sort()).toEqual(['added_to_cart', 'removed_from_cart', 'updated_cart_totals', 'wc_fragments_refreshed']);
        document.cookie = '_igr_ct=120000.00; Path=/';
        handlers['removed_from_cart']?.();
        expect(p.textContent).toMatch(/30\.000/);
        expect(bar.style.width).toBe('80%');
    });

    it('envío gratis: solo en WooCommerce y con un monto', async () => {
        fakeTracker(true);
        expect((await load(fs(), {})).out).toBe(false);
        expect(document.querySelector('[data-igr-w=store_bar]')).toBeNull();
        vi.resetModules();
        expect((await load(fs({ amount: null }))).out).toBe(false);
        expect(document.querySelector('[data-igr-w=store_bar]')).toBeNull();
    });

    it('arriba empuja la página; la X la quita, la devuelve y cuenta el cierre', async () => {
        const pushed = fakeTracker(true);
        await load(fs({}, { position: 'top' }));
        const de = document.documentElement;
        expect(de.style.getPropertyPriority('margin-top')).toBe('important');
        expect(overlay('store_bar').querySelector('.br.top')).not.toBeNull();
        (overlay('store_bar').querySelector('.x') as HTMLButtonElement).click();
        expect(document.querySelector('[data-igr-w=store_bar]')).toBeNull();
        expect(de.style.getPropertyValue('margin-top')).toBe('');
        expect(tracked(pushed, 'widget.closed')).toEqual([{ widget_id: 'wg_fs', variant: null, kind: 'store_bar' }]);
    });

    it('el botón solo con un enlace https o una ruta del sitio; su clic no cuenta como envío (no se dejan datos)', async () => {
        const pushed = fakeTracker(true);
        await load(fs({ cta: 'Ver carrito', url: '/carrito/' }));
        const a = overlay('store_bar').querySelector('a.go') as HTMLAnchorElement;
        expect(a.textContent).toBe('Ver carrito');
        expect(a.getAttribute('href')).toBe('/carrito/');
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        expect(tracked(pushed, 'widget.submitted')).toEqual([]);
        expect(localStorage.getItem('_igr_wf')).toBeNull(); // la barra vuelve a salir
        for (const url of ['javascript:alert(1)', '//otro.co/', '/\\otro.co']) {
            reset();
            vi.resetModules();
            fakeTracker(true);
            await load(fs({ cta: 'Ver', url }));
            expect(overlay('store_bar').querySelector('a')).toBeNull();
        }
    });

    it('«sale hoy»: el tiempo que falta cada 30 s y, pasado el corte, mañana', async () => {
        fake(bogota('2026-12-10T11:45:00')); // jueves
        fakeTracker(true);
        const w: WidgetCfg = {
            id: 'wg_st',
            kind: 'store_bar',
            store: BOG,
            content: { mode: 'ships_today', text: 'Pide en las próximas {tiempo} y sale hoy', done_text: 'Pide hoy y sale {dia}', cutoff: '14:00', ship_days: DAYS },
            design: { position: 'bottom' },
        };
        expect((await load(w)).out).toBe(true);
        const p = overlay('store_bar').querySelector('p') as HTMLElement;
        expect(p.textContent).toBe('Pide en las próximas 2 h 15 min y sale hoy');
        expect(overlay('store_bar').querySelector('.pb')).toBeNull();
        vi.advanceTimersByTime(30e3);
        expect(p.textContent).toBe('Pide en las próximas 2 h 15 min y sale hoy');
        vi.advanceTimersByTime(60e3);
        expect(p.textContent).toBe('Pide en las próximas 2 h 14 min y sale hoy');
        vi.setSystemTime(bogota('2026-12-10T14:00:10'));
        vi.advanceTimersByTime(30e3);
        expect(p.textContent).toBe('Pide hoy y sale mañana');

        // Viernes después del corte, sábado y antes de un festivo.
        for (const [iso, want] of [
            ['2026-12-11T16:00:00', 'Pide hoy y sale el lunes'],
            ['2026-12-12T10:00:00', 'Pide hoy y sale el lunes'],
            ['2026-12-07T16:00:00', 'Pide hoy y sale el miércoles'],
        ] as const) {
            reset();
            vi.resetModules();
            vi.clearAllTimers();
            fakeTracker(true);
            vi.setSystemTime(bogota(iso));
            await load(w);
            expect(overlay('store_bar').querySelector('p')?.textContent).toBe(want);
        }
        // Sin la zona del negocio no sale.
        reset();
        vi.resetModules();
        fakeTracker(true);
        expect((await load({ ...w, store: undefined })).out).toBe(false);
    });

    it('cuenta regresiva hasta el fin real: cada segundo, se quita en cero y sin fin no sale', async () => {
        const now = Date.parse('2026-12-15T15:00:00Z');
        fake(now);
        fakeTracker(true);
        const w = (ends: string | null): WidgetCfg => ({ id: 'wg_cd', kind: 'store_bar', store: { ...BOG, ends }, content: { mode: 'countdown', text: 'La promo termina en {tiempo}', done_text: '' }, design: { position: 'bottom' } });
        const ends = new Date(now + ((2 * 24 + 3) * 3600 + 15 * 60 + 20) * 1e3).toISOString();
        expect((await load(w(ends))).out).toBe(true);
        const p = overlay('store_bar').querySelector('p') as HTMLElement;
        expect(p.getAttribute('role')).toBe('timer');
        expect(p.textContent).toBe('La promo termina en 2 d 03:15:20');
        vi.advanceTimersByTime(1000);
        expect(p.textContent).toBe('La promo termina en 2 d 03:15:19');

        reset();
        vi.resetModules();
        vi.clearAllTimers();
        fakeTracker(true);
        await load(w(new Date(Date.now() + 2500).toISOString()));
        expect(overlay('store_bar').querySelector('p')?.textContent).toBe('La promo termina en 00:00:03');
        vi.advanceTimersByTime(3000);
        expect(document.querySelector('[data-igr-w=store_bar]')).toBeNull();

        // `clearAllTimers` vuelve el reloj falso a su inicio: lo vencido se mide desde la hora de ahora.
        for (const e of [null, new Date(Date.now() - 1000).toISOString()]) {
            reset();
            vi.resetModules();
            fakeTracker(true);
            expect((await load(w(e))).out).toBe(false);
            expect(document.querySelector('[data-igr-w=store_bar]')).toBeNull();
        }
    });
});

/** `IntersectionObserver` de prueba que avisa si el botón está a la vista o por dónde salió. */
function fakeIo(): (visible: boolean, bottom?: number) => void {
    const all: { cb: IntersectionObserverCallback; els: Element[] }[] = [];
    vi.stubGlobal(
        'IntersectionObserver',
        class {
            private o: { cb: IntersectionObserverCallback; els: Element[] };
            constructor(cb: IntersectionObserverCallback) {
                this.o = { cb, els: [] };
                all.push(this.o);
            }
            observe(el: Element): void {
                this.o.els.push(el);
            }
            disconnect(): void {
                /* nada */
            }
        },
    );
    return (visible, bottom = -20) => {
        for (const o of all) o.cb(o.els.map((target) => ({ target, isIntersecting: visible, intersectionRatio: visible ? 1 : 0, boundingClientRect: { bottom } }) as unknown as IntersectionObserverEntry), o as unknown as IntersectionObserver);
    };
}

describe('botón de compra fijo (sticky_buy)', () => {
    const w: WidgetCfg = { id: 'wg_sb', kind: 'sticky_buy', content: { cta: 'Agregar al carrito', show_price: true }, design: { bg: '#ffffff', text: '#111827', accent: '#7a1f1f', accent_text: '#ffffff' } };
    const page = (product: Record<string, unknown> = {}): void => {
        W['igrPage'] = { type: 'product', product: { id: '88', name: 'Pintura azul mate de 4 litros', price: '45000.00', currency: 'COP', inStock: true, ...product } };
    };

    it('aparece cuando el botón de la tienda quedó arriba, cuenta la vista una vez y hace clic en el nativo', async () => {
        const pushed = fakeTracker(true);
        const io = fakeIo();
        page();
        document.body.innerHTML = '<form class="cart"><button type="submit" class="single_add_to_cart_button button">Añadir al carrito</button></form>';
        const native = document.querySelector('.single_add_to_cart_button') as HTMLButtonElement;
        const clicks = vi.fn((e: Event) => e.preventDefault());
        native.addEventListener('click', clicks);
        const { out } = await load(w);
        expect(out).toBe(false);
        const root = overlay('sticky_buy');
        const box = root.querySelector('.sb') as HTMLElement;
        expect(box.classList.contains('on')).toBe(false);
        expect(box.querySelector('b')?.textContent).toBe('Pintura azul mate de 4 litros');
        expect(box.querySelector('p')?.textContent).toMatch(/45\.000$/);
        expect(root.querySelector('style')?.textContent).toContain('env(safe-area-inset-bottom)');
        expect(shownIds(pushed)).toEqual([]);

        io(false, 400); // abajo, todavía sin llegar: no sale
        expect(box.classList.contains('on')).toBe(false);
        io(false);
        expect(box.classList.contains('on')).toBe(true);
        io(true);
        expect(box.classList.contains('on')).toBe(false);
        io(false);
        expect(shownIds(pushed)).toEqual(['wg_sb']);
        expect(JSON.parse(localStorage.getItem('_igr_wf') ?? '{}')['wg_sb'].v).toBe(1);

        (box.querySelector('button') as HTMLButtonElement).click();
        expect(clicks).toHaveBeenCalledTimes(1);
        expect(tracked(pushed, 'widget.submitted')).toEqual([]);
    });

    it('con variaciones lleva al formulario (al centro, suave) en vez de hacer clic', async () => {
        fakeTracker(true);
        fakeIo();
        page();
        document.body.innerHTML = '<form class="variations_form cart"><select name="attribute_color"></select><button type="submit" class="single_add_to_cart_button disabled wc-variation-selection-needed">Añadir</button></form>';
        const form = document.querySelector('form') as HTMLFormElement;
        const scroll = vi.fn();
        form.scrollIntoView = scroll;
        const clicks = vi.fn();
        document.querySelector('button')?.addEventListener('click', clicks);
        await load(w);
        const box = overlay('sticky_buy').querySelector('.sb') as HTMLElement;
        expect(box.querySelector('p')?.textContent).toMatch(/Desde .*45\.000$/);
        (box.querySelector('button') as HTMLButtonElement).click();
        expect(clicks).not.toHaveBeenCalled();
        expect(scroll).toHaveBeenCalledWith({ behavior: 'smooth', block: 'center' });
    });

    it('sin precio si se apagó; no sale fuera de la ficha, sin stock, sin botón nativo ni IntersectionObserver', async () => {
        fakeTracker(true);
        fakeIo();
        page();
        document.body.innerHTML = '<div class="wp-block-add-to-cart-form"><form><button type="submit">Añadir</button></form></div>';
        await load({ ...w, content: { cta: 'Comprar', show_price: false } });
        const box = overlay('sticky_buy').querySelector('.sb') as HTMLElement;
        expect(box.querySelector('p')?.textContent).toBe('Pintura azul mate de 4 litros');
        expect(box.querySelector('button')?.textContent).toBe('Comprar');

        const cases: (() => void)[] = [
            () => (W['igrPage'] = { type: 'category' }),
            () => page({ inStock: false }),
            () => (document.body.innerHTML = '<p>Sin botón</p>'),
            () => vi.stubGlobal('IntersectionObserver', undefined),
        ];
        for (const setup of cases) {
            reset();
            vi.resetModules();
            fakeTracker(true);
            fakeIo();
            page();
            document.body.innerHTML = '<form class="cart"><button type="submit" class="single_add_to_cart_button">Añadir</button></form>';
            setup();
            expect((await load(w)).out).toBe(false);
            expect(document.querySelector('[data-igr-w=sticky_buy]')).toBeNull();
        }
    });
});

describe('sugeridos al agregar al carrito (cart_suggest)', () => {
    const w: WidgetCfg = { id: 'wg_cs', kind: 'cart_suggest', content: { title: 'Combínalo con', cta: 'Agregar', limit: 2 }, design: { bg: '#ffffff', text: '#111827', accent: '#7a1f1f', accent_text: '#ffffff' } };
    const prod = (id: string, more: Record<string, unknown> = {}): Record<string, unknown> => ({ id, name: 'Producto ' + id, price: '12000.00', currency: 'COP', image: 'https://tienda.co/' + id + '.jpg', url: 'https://tienda.co/p/' + id, ...more });
    const sec = (): number => Math.floor(Date.now() / 1e3);

    it('con la cookie _igr_add nueva pide lo que se compra junto, muestra el panel y cuenta la vista y el clic', async () => {
        fake(Date.parse('2026-12-15T15:00:00Z'));
        const pushed = fakeTracker(true);
        const calls = hubFetch({ '/reco': () => [200, { products: [prod('91'), prod('88'), prod('92', { quick_add: true }), prod('93')] }] });
        const { out } = await load(w);
        expect(out).toBe(false);
        expect(calls).toHaveLength(0);

        const value = '88.' + sec();
        document.cookie = '_igr_add=' + value + '; Path=/';
        vi.advanceTimersByTime(1500);
        await tick();
        expect(Object.fromEntries(calls[0]?.url.searchParams ?? [])).toEqual({ kind: 'bought_together', product_id: '88', limit: '2' });
        const root = overlay('cart_suggest');
        const box = root.querySelector('.cs') as HTMLElement;
        expect(box.getAttribute('role')).toBe('dialog');
        expect(root.getElementById(box.getAttribute('aria-labelledby') ?? '')?.textContent).toBe('Combínalo con');
        // Sin el producto que se acaba de agregar y hasta `limit`.
        const items = box.querySelectorAll('li');
        expect(Array.from(items).map((li) => li.querySelector('b')?.textContent)).toEqual(['Producto 91', 'Producto 92']);
        expect(items[0]?.querySelector('img')?.getAttribute('src')).toBe('https://tienda.co/91.jpg');
        expect(items[0]?.textContent).toMatch(/12\.000/);
        expect((items[0]?.querySelector('a.ad') as HTMLAnchorElement).textContent).toBe('Ver producto');
        expect(items[1]?.querySelector('button.ad')?.textContent).toBe('Agregar');
        expect(tracked(pushed, 'recommendation.viewed')).toEqual([{ kind: 'bought_together', product_ids: ['91', '92'] }]);
        expect(shownIds(pushed)).toEqual(['wg_cs']);

        const link = items[0]?.querySelector('a.pl') as HTMLAnchorElement;
        link.addEventListener('click', (e) => e.preventDefault());
        link.querySelector('b')?.dispatchEvent(new MouseEvent('click', { bubbles: true, cancelable: true }));
        expect(tracked(pushed, 'recommendation.clicked')).toEqual([{ kind: 'bought_together', product_id: '91', position: 1 }]);
        expect(pushed.at(-1)).toEqual(['flush']);

        // El mismo valor de la cookie no se repite.
        vi.advanceTimersByTime(4500);
        await tick();
        expect(calls).toHaveLength(1);
        expect(sessionStorage.getItem('igr_add')).toBe(value);

        // Esc cierra el panel y cuenta el cierre.
        document.dispatchEvent(new KeyboardEvent('keydown', { key: 'Escape' }));
        expect(document.querySelector('[data-igr-w=cart_suggest]')).toBeNull();
        expect(tracked(pushed, 'widget.closed')).toHaveLength(1);
    });

    it('al cargar cuenta una cookie de 120 s o menos (formularios que recargan), no una vieja ni una ya vista', async () => {
        fake(Date.parse('2026-12-15T15:00:00Z'));
        fakeTracker(true);
        let calls = hubFetch({ '/reco': () => [200, { products: [prod('91')] }] });
        document.cookie = '_igr_add=88.' + (sec() - 100) + '; Path=/';
        await load(w);
        await tick();
        expect(calls.map((c) => c.url.searchParams.get('product_id'))).toEqual(['88']);
        expect(overlay('cart_suggest').querySelectorAll('li')).toHaveLength(1);

        for (const setup of [() => (document.cookie = '_igr_add=88.' + (sec() - 200) + '; Path=/'), () => sessionStorage.setItem('igr_add', '88.' + sec()), () => (W['igrPage'] = { type: 'cart' })]) {
            reset();
            vi.resetModules();
            vi.clearAllTimers();
            fakeTracker(true);
            calls = hubFetch({ '/reco': () => [200, { products: [prod('91')] }] });
            document.cookie = '_igr_add=88.' + sec() + '; Path=/';
            setup();
            await load(w);
            vi.advanceTimersByTime(3000);
            await tick();
            expect(calls).toHaveLength(0);
            expect(document.querySelector('[data-igr-w=cart_suggest]')).toBeNull();
        }
    });

    it('con el evento added_to_cart de jQuery; sin productos no sale', async () => {
        fakeTracker(true);
        const handlers: Record<string, (...a: unknown[]) => void> = {};
        W['jQuery'] = () => ({ on: (ev: string, fn: (...a: unknown[]) => void) => (handlers[ev] = fn) });
        const calls = hubFetch({ '/reco': (u) => [200, { products: u.searchParams.get('product_id') === '77' ? [prod('91')] : [] }] });
        await load(w);
        const $button = { attr: (k: string) => (k === 'data-product_id' ? '55' : undefined) };
        handlers['added_to_cart']?.({}, {}, 'hash', $button);
        await tick();
        expect(calls.map((c) => c.url.searchParams.get('product_id'))).toEqual(['55']);
        expect(document.querySelector('[data-igr-w=cart_suggest]')).toBeNull();
        handlers['added_to_cart']?.({}, {}, 'hash', { attr: () => '77' });
        await tick();
        expect(overlay('cart_suggest').querySelectorAll('li')).toHaveLength(1);
    });

    it('«Agregar» usa la Store API y lo que se agrega desde el panel no abre otro', async () => {
        fake(Date.parse('2026-12-15T15:00:00Z'));
        const pushed = fakeTracker(true);
        const l = document.createElement('link');
        l.rel = 'https://api.w.org/';
        l.href = 'https://tienda.co/wp-json/';
        document.head.append(l);
        const calls = hubFetch({ '/reco': () => [200, { products: [prod('92', { quick_add: true })] }], '/wc/store/v1/cart': () => [200, {}], '/cart/add-item': () => [201, {}] });
        document.cookie = '_igr_add=88.' + sec() + '; Path=/';
        await load(w);
        await tick();
        const add = overlay('cart_suggest').querySelector('button.ad') as HTMLButtonElement;
        add.click();
        await tick();
        expect(calls.find((c) => c.url.pathname.endsWith('/cart/add-item'))?.body).toEqual({ id: 92, quantity: 1 });
        expect(add.textContent).toBe('¡Agregado!');
        expect(tracked(pushed, 'recommendation.clicked')).toEqual([{ kind: 'bought_together', product_id: '92', position: 1 }]);
        // El plugin deja la cookie del producto agregado desde el panel: no se piden sus sugeridos.
        document.cookie = '_igr_add=92.' + sec() + '; Path=/';
        vi.advanceTimersByTime(1500);
        await tick();
        expect(calls.filter((c) => c.url.pathname.endsWith('/reco'))).toHaveLength(1);
    });
});

describe('popularidad (popularity)', () => {
    const w = (content: Record<string, unknown> = {}): WidgetCfg => ({ id: 'wg_po', kind: 'popularity', content: { metric: 'sold_30d', min: 5, text: 'Se vendieron {n} en los últimos 30 días', ...content }, design: { bg: '#fef3c7', text: '#78350f' } });
    const stats = { sold_7d: 4, sold_30d: 12, views_30d: 1234 };
    const html = '<div class="product"><div class="summary"><h1>Pintura</h1><p class="price">$45.000</p><form class="cart"></form></div></div>';
    beforeEach(() => {
        W['igrPage'] = { type: 'product', product: { id: '88', name: 'Pintura', price: '45000.00' } };
    });

    it('después del precio de la ficha, con la cifra del hub formateada', async () => {
        const pushed = fakeTracker(true);
        document.body.innerHTML = html;
        const calls = hubFetch({ '/popularity': () => [200, stats] });
        const { out } = await load(w());
        expect(out).toBe(false);
        await tick();
        expect(calls[0]?.url.href).toBe(BASE + 'popularity?product_id=88');
        const host = document.querySelector('.summary .price')?.nextElementSibling as HTMLElement;
        expect(host.getAttribute('data-igr-w')).toBe('popularity');
        const p = host.shadowRoot?.querySelector('p') as HTMLElement;
        expect(p.textContent).toBe('Se vendieron 12 en los últimos 30 días');
        expect(p.getAttribute('style')).toContain('--b:#fef3c7;--t:#78350f;');
        expect(shownIds(pushed)).toEqual(['wg_po']);

        reset();
        vi.resetModules();
        fakeTracker(true);
        W['igrPage'] = { type: 'product', product: { id: '88' } };
        document.body.innerHTML = html;
        hubFetch({ '/popularity': () => [200, stats] });
        await load(w({ metric: 'views_30d', min: 100, text: '{n} visitas en los últimos 30 días' }));
        await tick();
        expect(document.querySelector('[data-igr-w=popularity]')?.shadowRoot?.querySelector('p')?.textContent).toBe('1.234 visitas en los últimos 30 días');
    });

    it('nunca por debajo del mínimo ni de 3; sin precio, antes del formulario; sin ninguno, nada', async () => {
        const pushed = fakeTracker(true);
        document.body.innerHTML = html;
        hubFetch({ '/popularity': () => [200, stats] });
        await load(w({ metric: 'sold_7d' })); // 4 < 5
        await tick();
        expect(document.querySelector('[data-igr-w=popularity]')).toBeNull();
        expect(shownIds(pushed)).toEqual([]);

        const cases: [Record<string, unknown>, Record<string, unknown>, string, (host: Element | null) => boolean][] = [
            [{ sold_30d: 2 }, { min: 1 }, html, (host) => host === null],
            [{ sold_30d: 3 }, { min: 1 }, html, (host) => host !== null],
            [{ sold_30d: null }, {}, html, (host) => host === null],
            [stats, {}, '<form class="cart"></form>', (host) => host?.nextElementSibling === document.querySelector('form.cart')],
            [stats, {}, '<div class="wp-block-woocommerce-product-price">$45.000</div>', (host) => host?.previousElementSibling?.className === 'wp-block-woocommerce-product-price'],
            [stats, {}, '<p>Nada</p>', (host) => host === null],
        ];
        for (const [data, content, body, ok] of cases) {
            reset();
            vi.resetModules();
            fakeTracker(true);
            W['igrPage'] = { type: 'product', product: { id: '88' } };
            document.body.innerHTML = body;
            hubFetch({ '/popularity': () => [200, data] });
            await load(w(content));
            await tick();
            expect(ok(document.querySelector('[data-igr-w=popularity]'))).toBe(true);
        }

        // Fuera de la ficha ni siquiera pregunta.
        reset();
        vi.resetModules();
        fakeTracker(true);
        W['igrPage'] = { type: 'category' };
        const calls = hubFetch({ '/popularity': () => [200, stats] });
        expect((await load(w())).out).toBe(false);
        expect(calls).toHaveLength(0);
    });
});

describe('runtime con los widgets de la tienda', () => {
    async function boot(widgets: unknown[], fakes: Record<string, unknown>): Promise<void> {
        W['igrPage'] = { type: 'product' };
        W['igrConfig'] = { widgetsUrl: BASE + 'widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP' };
        W['__igrWidgets'] = { widgets };
        W['__igrW'] = { r: fakes };
        await import('../widgets/runtime');
    }

    it('un renderizador que devuelve false no cuenta la vista ni manda widget.shown', async () => {
        const pushed = fakeTracker(true);
        const later = vi.fn(() => false);
        const now = vi.fn(() => undefined);
        await boot(
            [
                { id: 'wg_sb', kind: 'sticky_buy' },
                { id: 'wg_bar', kind: 'store_bar' },
            ],
            { sticky_buy: later, store_bar: now },
        );
        await tick(10);
        expect(later).toHaveBeenCalledTimes(1);
        expect(now).toHaveBeenCalledTimes(1);
        expect(shownIds(pushed)).toEqual(['wg_bar']);
        expect(Object.keys(JSON.parse(localStorage.getItem('_igr_wf') ?? '{}'))).toEqual(['wg_bar']);
        const rt = await import('../widgets/runtime');
        expect(['store_bar', 'sticky_buy', 'cart_suggest', 'popularity'].map((k) => rt.CHUNKS[k])).toEqual(['store', 'store', 'store', 'store']);
    });

    it('la regla por ciudad pide visitor.json y compara sin tildes ni mayúsculas', async () => {
        fakeTracker(true);
        const calls = hubFetch({ 'visitor.json': () => [200, { country: 'CO', city: 'bogota' }] });
        const bar = vi.fn();
        await boot(
            [
                { id: 'wg_bog', kind: 'store_bar', targeting: { cities: [' Bogotá'] } },
                { id: 'wg_med', kind: 'store_bar', targeting: { cities: ['Medellín'] } },
            ],
            { store_bar: bar },
        );
        await tick(20);
        expect(calls).toHaveLength(1);
        expect(bar.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_bog']);
    });
});
