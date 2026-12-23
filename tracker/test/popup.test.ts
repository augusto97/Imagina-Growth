/* Popup al nivel de Privy (0.30.0, revisión de módulos W2, W3 y W4): imagen según el diseño, «No, gracias», vencimiento,
 * «Aplicar a mi carrito» y «Recíbelo por WhatsApp». */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, ctx, fakeTracker, hubFetch, overlay, renderer, tick, tracked } from './whelpers';
import type { WidgetCfg } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    vi.restoreAllMocks();
    setUrl('https://tienda.co/');
});

const base: WidgetCfg = {
    id: 'wg_01',
    kind: 'popup',
    slot: null,
    variants: [{ key: 'a', weight: 100 }],
    design: { image: 'https://tienda.co/regalo.jpg', image_layout: 'image_left', accent: '#7c3aed', accent_text: '#ffffff' },
    content: {
        title: '10% en tu primera compra',
        body: 'Déjanos tu WhatsApp',
        fields: [{ key: 'phone', type: 'tel', required: true, label: 'Tu WhatsApp' }],
        consents: [],
        cta: 'Quiero mi cupón',
        success: '¡Listo! Tu cupón es {{codigo}}',
        decline: 'No, gracias',
    },
};

const submit = (root: ShadowRoot): void => {
    (root.querySelector('input[name=phone]') as HTMLInputElement).value = '3001234567';
    root.querySelector('form')?.dispatchEvent(new Event('submit', { cancelable: true }));
};

async function open(cfg: WidgetCfg, kind = 'popup', extra: Record<string, unknown> = {}): Promise<ShadowRoot> {
    const x = await ctx([cfg], extra);
    await import(kind === 'spin_wheel' ? '../widgets/wheel' : '../widgets/capture');
    renderer(kind)(null, x.live(cfg), x, {});
    return overlay(kind);
}

describe('popup que convierte (W2 y W4)', () => {
    it('imagen al lado en el diálogo; arriba con image_top; ninguna con text_only; el botón principal es el ancho', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'BIENV-1' } }] });
        const root = await open(base);
        const dlg = root.querySelector('[role=dialog]') as HTMLElement;
        expect(dlg.classList.contains('il')).toBe(true);
        expect((dlg.children[1] as HTMLElement).tagName).toBe('IMG');
        expect(dlg.querySelector('.bdy h2')?.textContent).toBe('10% en tu primera compra');
        expect(dlg.querySelector('.bdy .ac [type=submit]')?.textContent).toBe('Quiero mi cupón');
        // La hoja inferior y la imagen pequeña en el celular, y el botón pegado abajo si no cabe.
        const css = Array.from(root.querySelectorAll('style')).map((s) => s.textContent).join('');
        expect(css).toContain('@media (max-width:600px){.bd:not(.fs){align-items:flex-end');
        expect(css).toContain('.dl .ac{position:sticky');
        submit(root);
        await tick();
        // El mensaje final va sin la imagen al lado.
        expect(dlg.classList.contains('il')).toBe(false);
        expect(dlg.querySelector('img')).toBeNull();
        expect(root.querySelector('[role=status] strong')?.textContent).toBe('BIENV-1');
    });

    it('image_top la pone arriba y text_only no la muestra', async () => {
        fakeTracker(true);
        const top = await open({ ...base, design: { ...base.design, image_layout: 'image_top' } });
        const dlg = top.querySelector('[role=dialog]') as HTMLElement;
        expect(dlg.classList.contains('il')).toBe(false);
        expect(dlg.querySelector('img.im + h2')).not.toBeNull();
        document.querySelector('[data-igr-w=popup]')?.remove();
        const plain = await open({ ...base, id: 'wg_02', design: { ...base.design, image_layout: 'text_only' } });
        expect(plain.querySelector('img')).toBeNull();
    });

    it('estilo de diseño (W11): las variables del hub van en el cuadro y el CSS las usa con la forma clásica de respaldo', async () => {
        fakeTracker(true);
        const vars = { '--r': '24px', '--br': '999px', '--ir': '999px', 'color': 'red' };
        const root = await open({ ...base, design: { ...base.design, vars } });
        const style = (root.querySelector('[role=dialog]') as HTMLElement).getAttribute('style') ?? '';
        expect(style).toContain('--r:24px;--br:999px;--ir:999px;');
        // Solo variables: una propiedad suelta no se cuela en el estilo.
        expect(style).not.toContain('color:red');
        const css = Array.from(root.querySelectorAll('style')).map((s) => s.textContent).join('');
        expect(css).toContain('border-radius:var(--r,14px)');
        expect(css).toContain('border-radius:var(--br,8px);text-transform:var(--tt,none)');
        document.querySelector('[data-igr-w=popup]')?.remove();
        // Sin estilo (el clásico o un hub anterior), ninguna variable de forma.
        const plain = await open({ ...base, id: 'wg_09' });
        expect((plain.querySelector('[role=dialog]') as HTMLElement).getAttribute('style')).not.toContain('--r:');
    });

    it('ajustes finos (0.59.0, plugin 0.1.21): ancho, fondo, letra y título centrado salen de variables con el valor de siempre', async () => {
        fakeTracker(true);
        const vars = { '--w': '520px', '--wi': '820px', '--ov': 'transparent', '--ff': 'Georgia,serif', '--ta': 'center' };
        const root = await open({ ...base, id: 'wg_10', design: { ...base.design, vars } });
        const style = (root.querySelector('[role=dialog]') as HTMLElement).getAttribute('style') ?? '';
        expect(style).toContain('--w:520px;--wi:820px;--ov:transparent;--ff:Georgia,serif;--ta:center;');
        // `--ov` se lee en el fondo que envuelve al cuadro.
        expect((root.querySelector('.bd') as HTMLElement).getAttribute('style')).toContain('--ov:transparent;');
        const css = Array.from(root.querySelectorAll('style')).map((s) => s.textContent).join('');
        expect(css).toContain('background:var(--ov,rgba(17,24,39,.55))');
        expect(css).toContain('max-width:var(--w,440px)');
        expect(css).toContain('max-width:var(--wi,720px)');
        expect(css).toContain('font-family:var(--ff,inherit)');
        expect(css).toContain('text-align:var(--ta,start)');
        document.querySelector('[data-igr-w=popup]')?.remove();
    });

    it('«No, gracias» cierra como la X: widget.closed y la frecuencia', async () => {
        const pushed = fakeTracker(true);
        const root = await open(base);
        const no = root.querySelector('button.no') as HTMLButtonElement;
        expect(no.textContent).toBe('No, gracias');
        no.click();
        expect(document.querySelector('[data-igr-w=popup]')).toBeNull();
        expect(tracked(pushed)).toEqual(['widget.closed']);
        expect(JSON.parse(localStorage.getItem('_igr_wf') ?? '{}')['wg_01'].c).toBeGreaterThan(0);
    });

    it('sin `decline` no hay «No, gracias», ni en el formulario incrustado', async () => {
        fakeTracker(true);
        const root = await open({ ...base, content: { ...base.content, decline: '' } });
        expect(root.querySelector('button.no')).toBeNull();
        const slot = document.createElement('div');
        document.body.append(slot);
        const x = await ctx([base]);
        renderer('form')(slot, x.live({ ...base, kind: 'embedded_form' }), x, {});
        expect(slot.shadowRoot?.querySelector('button.no')).toBeNull();
        expect(slot.shadowRoot?.querySelector('.il')).toBeNull();
    });

    it('cupón que vence pronto: cuenta regresiva (sin anunciar cada segundo); si no, la fecha', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'HOY-1', expires_at: '2026-12-12', expires_in: 3661 } }] });
        const root = await open(base);
        submit(root);
        await tick();
        const ok = root.querySelector('[role=status]') as HTMLElement;
        const live = ok.querySelector('[aria-hidden=true]') as HTMLElement;
        expect(live.textContent).toMatch(/^Vence en 1 h 1 min [01] s$/);
        expect(ok.querySelector('.sr')?.textContent).toMatch(/^Vence el 12 de diciembre/);

        document.querySelector('[data-igr-w=popup]')?.remove();
        hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'MES-1', expires_at: '2026-12-31', expires_in: 1728000 } }] });
        const r2 = await open({ ...base, id: 'wg_03' });
        submit(r2);
        await tick();
        expect(r2.querySelector('[role=status]')?.textContent).toMatch(/Vence el 31 de diciembre/);
        expect(r2.querySelector('[role=status] [aria-hidden=true]')).toBeNull();
    });

    it('«Aplicar a mi carrito» en WooCommerce: Store API con su Nonce y el carrito al día', async () => {
        fakeTracker(true);
        const link = document.createElement('link');
        link.rel = 'https://api.w.org/';
        link.href = 'https://tienda.co/wp-json/';
        document.head.append(link);
        document.cookie = '_igr_ct=120000; Path=/';
        const calls: { url: string; init?: RequestInit }[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((u: string, init?: RequestInit) => {
                calls.push({ url: String(u), init });
                if (String(u).endsWith('/submit')) return Promise.resolve(new Response(JSON.stringify({ ok: true, coupon: { code: 'BIENV-9' } }), { status: 200 }));
                if (String(u).endsWith('wc/store/v1/cart')) return Promise.resolve(new Response('{}', { status: 200, headers: { Nonce: 'n0nc3' } }));
                return Promise.resolve(new Response('{}', { status: 200 }));
            }),
        );
        const refresh = vi.fn();
        document.body.addEventListener('wc-blocks_added_to_cart', refresh);
        const root = await open(base, 'popup', { platform: 'woocommerce' });
        submit(root);
        await tick();
        const apply = Array.from(root.querySelectorAll<HTMLButtonElement>('[role=status] button')).find((b) => b.textContent === 'Aplicar a mi carrito') as HTMLButtonElement;
        apply.click();
        await tick();
        const post = calls.find((c) => c.url.endsWith('cart/apply-coupon'));
        expect(post?.url).toBe('https://tienda.co/wp-json/wc/store/v1/cart/apply-coupon');
        expect((post?.init?.headers as Record<string, string>)['Nonce']).toBe('n0nc3');
        expect(JSON.parse(String(post?.init?.body))).toEqual({ code: 'BIENV-9' });
        expect(post?.init?.credentials).toBe('same-origin');
        expect(root.querySelector('[role=status]')?.textContent).toContain('¡Listo! El descuento ya está en tu carrito.');
        expect(refresh).toHaveBeenCalled();
        expect(document.cookie).not.toContain('igr_cpn=');
    });

    it('carrito vacío: queda la cookie para que el plugin lo aplique después; un error de WooCommerce se muestra sin HTML', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'BIENV-8' } }] });
        const root = await open(base, 'popup', { platform: 'woocommerce' });
        submit(root);
        await tick();
        (Array.from(root.querySelectorAll<HTMLButtonElement>('[role=status] button')).find((b) => b.textContent === 'Aplicar a mi carrito') as HTMLButtonElement).click();
        await tick();
        expect(document.cookie).toContain('igr_cpn=BIENV-8');
        expect(root.querySelector('[role=status]')?.textContent).toContain('el descuento se aplica solo en tu carrito');

        const { applyNow } = await import('../widgets/lib/coupon');
        const link = document.createElement('link');
        link.rel = 'https://api.w.org/';
        link.href = 'https://tienda.co/?rest_route=/';
        document.head.append(link);
        document.cookie = '_igr_ct=5000; Path=/';
        vi.stubGlobal('fetch', vi.fn((u: string) => Promise.resolve(String(u).includes('apply-coupon') ? new Response(JSON.stringify({ message: 'El pedido mínimo es <strong>$50.000</strong>.' }), { status: 400 }) : new Response('{}', { status: 200 }))));
        expect(await applyNow('BIENV-8')).toEqual({ ok: false, message: 'El pedido mínimo es $50.000.' });
    });

    it('sin WooCommerce no hay «Aplicar a mi carrito»', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, { ok: true, coupon: { code: 'BIENV-7' } }] });
        const root = await open(base, 'popup', { platform: 'wordpress' });
        submit(root);
        await tick();
        expect(root.querySelector('[role=status]')?.textContent).not.toContain('Aplicar a mi carrito');
    });
});

describe('«Recíbelo por WhatsApp» (W3)', () => {
    const claim = { number: '573001112233', label: 'Recíbelo por WhatsApp', text: 'Hola, quiero mi cupón' };

    it('abre WhatsApp con el código y avisa al hub con keepalive; si no manda el mensaje, vuelve a salir después', async () => {
        const pushed = fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        const calls: { url: string; init?: RequestInit }[] = [];
        vi.stubGlobal(
            'fetch',
            vi.fn((u: string, init?: RequestInit) => {
                calls.push({ url: String(u), init });
                return Promise.resolve(new Response('{"ok":true}', { status: 202 }));
            }),
        );
        const root = await open({ ...base, content: { ...base.content, claim } });
        expect(root.querySelector('.or')?.textContent).toBe('o');
        const a = root.querySelector('a.wa') as HTMLAnchorElement;
        expect(a.textContent).toBe('Recíbelo por WhatsApp');
        expect(a.target).toBe('_blank');
        const m = /^https:\/\/wa\.me\/573001112233\?text=(.+)$/.exec(a.href);
        const text = decodeURIComponent(m?.[1] ?? '');
        expect(text).toMatch(/^Hola, quiero mi cupón \(ref: W[ACDEFGHJKMNPQRTUVWXY34679]{7}\)$/);
        const code = /ref: (W\w{7})/.exec(text)?.[1];
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        await tick();
        expect(calls[0]?.url).toBe(BASE + 'widgets/wg_01/whatsapp');
        expect(calls[0]?.init?.keepalive).toBe(true);
        expect(calls[0]?.init?.credentials).toBe('omit');
        expect(JSON.parse(String(calls[0]?.init?.body))).toEqual({ code, anonymous_id: 'aid-12345678', variant: 'a', page_url: 'https://tienda.co/' });
        const click = pushed.find((c) => c[1] === 'cta.clicked');
        expect(click?.[2]).toMatchObject({ kind: 'whatsapp', wa_ref: code, label: 'Recíbelo por WhatsApp' });
        expect(tracked(pushed)).toContain('widget.submitted');
        // Tocar no es enviar (0.84.0): cuenta como un cierre. Si el mensaje llega, el hub ya la reconoce y no se le muestra.
        const f = JSON.parse(localStorage.getItem('_igr_wf') ?? '{}')['wg_01'] as { s?: number; c?: number };
        expect(f.s).toBeUndefined();
        expect(f.c).toBeGreaterThan(0);
        const { freqAllows } = await import('../widgets/lib/targeting');
        expect(freqAllows(f, undefined, 'popup', Date.now())).toBe(false);
        expect(freqAllows(f, undefined, 'popup', Date.now() + 25 * 3600e3)).toBe(true);
        const ok = root.querySelector('[role=status]') as HTMLElement;
        expect(ok.textContent).toContain('Abrimos WhatsApp: envía el mensaje que preparamos y te llega tu cupón al instante.');
        expect((ok.querySelector('a.wa') as HTMLAnchorElement).href).toBe(a.href);
        // El título se queda (nombre accesible del diálogo).
        expect(root.querySelector('h2')?.textContent).toBe('10% en tu primera compra');
    });

    it('sin número no aparece; en la ruleta habla del premio', async () => {
        fakeTracker(true);
        const none = await open({ ...base, content: { ...base.content, claim: { number: '' } } });
        expect(none.querySelector('a.wa')).toBeNull();
        document.querySelector('[data-igr-w=popup]')?.remove();
        vi.stubGlobal('fetch', vi.fn(() => Promise.resolve(new Response('{}', { status: 202 }))));
        const spin: WidgetCfg = { ...base, id: 'wg_s', kind: 'spin_wheel', content: { ...base.content, slices: [{ key: '5', label: '5%' }], claim: { number: '573001112233', label: 'Recibe tu premio por WhatsApp', text: 'Hola, quiero girar la ruleta' } } };
        const root = await open(spin, 'spin_wheel');
        const a = root.querySelector('a.wa') as HTMLAnchorElement;
        expect(a.textContent).toBe('Recibe tu premio por WhatsApp');
        expect(root.querySelector('button.no')).not.toBeNull();
        a.addEventListener('click', (e) => e.preventDefault());
        a.click();
        expect(root.querySelector('[role=status]')?.textContent).toContain('te llega tu premio al instante');
    });
});

describe('el cupón que la tienda no alcanzó a crear (S2, 0.84.0)', () => {
    const CPN = 'cpn_01JG2M7QABCDEFGHJKMNPQRSTV';
    const wait = (by: string | null): Record<string, unknown> => ({ ok: true, message: 'Estamos creando tu cupón.', pending: { coupon: CPN, sent_by: by } });
    const freq = (id = 'wg_01'): Record<string, unknown> => (JSON.parse(localStorage.getItem('_igr_wf') ?? '{}') as Record<string, Record<string, unknown>>)[id] ?? {};
    const go = (ms: number): Promise<unknown> => vi.advanceTimersByTimeAsync(ms);
    const text = (root: ShadowRoot): string => root.querySelector('[role=status]')?.textContent ?? '';

    beforeEach(() => void vi.useFakeTimers({ toFake: ['setTimeout', 'clearTimeout'] }));
    afterEach(() => void vi.useRealTimers());

    it('pregunta unos segundos más y, si la tienda lo creó, sale ahí mismo para copiarlo', async () => {
        const pushed = fakeTracker(true);
        let asked = 0;
        const calls = hubFetch({
            '/submit': () => [200, wait('whatsapp')],
            ['/coupons/' + CPN]: () => (++asked < 3 ? [200, { status: 'pending' }] : [200, { status: 'ready', message: '¡Listo! Tu cupón es BIENV-9', coupon: { code: 'BIENV-9', description: '10 %' } }]),
        });
        const root = await open(base);
        submit(root);
        await go(20);
        expect(text(root)).toBe('Estamos creando tu cupón.');
        expect(tracked(pushed)).toEqual(['widget.submitted']);
        await go(6500);
        expect(calls.filter((c) => c.url.pathname.includes('/coupons/'))).toHaveLength(3);
        expect(root.querySelector('[role=status] strong')?.textContent).toBe('BIENV-9');
        expect(text(root)).toContain('¡Listo! Tu cupón es BIENV-9');
        expect(freq()['s']).toBeGreaterThan(0);
        // Ya lo tiene: no se pregunta más ni se cuenta otro envío.
        await go(20000);
        expect(asked).toBe(3);
        expect(tracked(pushed)).toEqual(['widget.submitted']);
    });

    it('si le llega por WhatsApp o correo cuenta como enviado; se pregunta pocas veces y nunca con el popup cerrado', async () => {
        fakeTracker(true);
        let asked = 0;
        hubFetch({ '/submit': () => [200, wait('email')], ['/coupons/' + CPN]: () => [200, (++asked, { status: 'pending' })] });
        const root = await open(base);
        submit(root);
        await go(20);
        expect(freq()['s']).toBeGreaterThan(0);
        await go(60000);
        expect(asked).toBe(5);

        asked = 0;
        const other = await open({ ...base, id: 'wg_02' });
        const box = Array.from(document.querySelectorAll('[data-igr-w=popup]')).pop() as HTMLElement;
        submit(box.shadowRoot as ShadowRoot);
        await go(20);
        (box.shadowRoot?.querySelector('.x') as HTMLButtonElement).click();
        await go(60000);
        expect(asked).toBe(0);
        expect(other).toBeTruthy();
    });

    it('si no hay por dónde mandárselo, el popup le vuelve a salir, aunque ya sea suscriptor', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, wait(null)], ['/coupons/' + CPN]: () => [200, { status: 'pending' }] });
        const root = await open(base);
        submit(root);
        await go(20);
        expect(freq()['s']).toBeUndefined();
        (root.querySelector('.x') as HTMLButtonElement).click();
        const { freqAllows } = await import('../widgets/lib/targeting');
        expect(freqAllows(freq() as never, { frequency: { max_views: 1, cooldown_days: 30 } }, 'popup', Date.now())).toBe(true);

        // En la página siguiente sale con su disparador, sin mirar si ya está suscrito.
        vi.resetModules();
        const again = vi.fn();
        hubFetch({ 'visitor.json': () => [200, { subscribed: { whatsapp: true } }] });
        W['igrPage'] = { type: 'home' };
        W['igrConfig'] = { widgetsUrl: BASE + 'widgets.json', widgetsJs: 'x' };
        W['__igrWidgets'] = { widgets: [{ ...base, targeting: { trigger: { type: 'immediate' }, hide_for_subscribers: true, frequency: { max_views: 1, cooldown_days: 30 } } }] };
        W['__igrW'] = { r: { popup: again } };
        await import('../widgets/runtime');
        await go(50);
        expect(again).toHaveBeenCalledTimes(1);

        // Si esta vez lo cierra, vuelve a la frecuencia de siempre.
        (W['__igrW'] as { x: { mark: (w: unknown, what: string) => void } }).x.mark({ id: 'wg_01', kind: 'popup', variant: 'a' }, 'close');
        expect(freqAllows(freq() as never, { frequency: { max_views: 1, cooldown_days: 30 } }, 'popup', Date.now())).toBe(false);
    });

    it('si ya no se va a poder, lo dice y lo puede pedir otra vez; igual si el hub responde sin cupón (`retry`)', async () => {
        fakeTracker(true);
        hubFetch({ '/submit': () => [200, wait('email')], ['/coupons/' + CPN]: () => [200, { status: 'failed' }] });
        const root = await open(base);
        submit(root);
        await go(2100);
        expect(text(root)).toBe('No pudimos crear tu cupón. Inténtalo de nuevo más tarde.');
        expect(freq()['s']).toBeUndefined();
        expect(freq()['r']).toBe(1);

        localStorage.clear();
        document.querySelectorAll('igr-w').forEach((e) => e.remove());
        hubFetch({ '/submit': () => [200, { ok: true, message: 'No pudimos generar tu cupón en este momento.', retry: true }] });
        const next = await open(base);
        submit(next);
        await go(20);
        expect(text(next)).toBe('No pudimos generar tu cupón en este momento.');
        expect(freq()['r']).toBe(1);
    });

    it('la ruleta gira al premio y después muestra el cupón que llegó mientras tanto', async () => {
        fakeTracker(true);
        hubFetch({
            '/submit': () => [200, { ...wait('whatsapp'), prize: { key: '10', label: '10 % de descuento' } }],
            ['/coupons/' + CPN]: () => [200, { status: 'ready', message: 'Ganaste', coupon: { code: 'RUL-1' } }],
        });
        const root = await open({ ...base, id: 'wg_s', kind: 'spin_wheel', content: { ...base.content, slices: [{ key: '5', label: '5 %' }, { key: '10', label: '10 %' }] } }, 'spin_wheel');
        submit(root);
        await go(2500);
        expect(root.querySelector('[role=status]')).toBeNull();
        await go(3000);
        expect(root.querySelector('[role=status] strong')?.textContent).toBe('RUL-1');
        expect(root.querySelector('[role=status] h3')?.textContent).toBe('10 % de descuento');
    });
});
