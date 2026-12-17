import { beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { BASE, fakeTracker, hubFetch, tick, tracked } from './whelpers';

const W = window as unknown as Record<string, unknown>;

function boot(widgets: unknown[], fakes: Record<string, unknown>, page = 'home'): Promise<unknown> {
    W['igrPage'] = { type: page };
    W['igrConfig'] = { widgetsUrl: BASE + 'widgets.json', widgetsJs: 'https://tienda.co/a/igr-widgets.js?ver=1', currency: 'COP' };
    W['__igrWidgets'] = { widgets };
    W['__igrW'] = { r: fakes };
    return import('../widgets/runtime');
}

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    setUrl('https://tienda.co/');
});

describe('runtime de widgets', () => {
    it('popup inmediato: variante determinista, vista registrada y widget.shown', async () => {
        const pushed = fakeTracker(true);
        document.cookie = '_igr_aid=c3b0f4a2-1111-4b2b-9d3e-aaaaaaaaaaaa; Path=/';
        const popup = vi.fn();
        await boot([{ id: 'wg_1', kind: 'popup', slot: null, variants: [{ key: 'a', weight: 50, content: { title: 'A' } }, { key: 'b', weight: 50, content: { title: 'B' } }], content: { cta: 'Quiero' }, targeting: { trigger: { type: 'immediate' } } }], { popup });
        await tick(10);
        expect(popup).toHaveBeenCalledTimes(1);
        const live = popup.mock.calls[0]?.[1] as { variant: string; content: { title: string; cta: string } };
        expect(live.content.title).toBe(live.variant.toUpperCase());
        expect(live.content.cta).toBe('Quiero');
        expect(tracked(pushed)).toEqual(['widget.shown']);
        expect(pushed[0]?.[2]).toEqual({ widget_id: 'wg_1', variant: live.variant, kind: 'popup' });
        const f = JSON.parse(localStorage.getItem('_igr_wf') ?? '{}') as Record<string, { v: number; k: string }>;
        expect(f['wg_1']).toMatchObject({ v: 1, k: live.variant });
        expect(sessionStorage.getItem('_igr_wf')).toBeNull();
    });

    it('sin consentimiento de analítica la frecuencia vive solo en la sesión', async () => {
        fakeTracker(false);
        const popup = vi.fn();
        await boot([{ id: 'wg_1', kind: 'popup', targeting: { trigger: { type: 'immediate' } } }], { popup });
        await tick(10);
        expect(popup).toHaveBeenCalledTimes(1);
        expect(localStorage.getItem('_igr_wf')).toBeNull();
        expect(JSON.parse(sessionStorage.getItem('_igr_wf') ?? '{}')['wg_1'].v).toBe(1);
    });

    it('respeta la frecuencia guardada y nunca corre en el checkout', async () => {
        fakeTracker(true);
        localStorage.setItem('_igr_wf', JSON.stringify({ wg_1: { v: 1, s: Date.now() } }));
        const popup = vi.fn();
        await boot([{ id: 'wg_1', kind: 'popup' }, { id: 'wg_2', kind: 'bar' }], { popup, bar: popup });
        await tick(10);
        expect(popup.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_2']);

        reset();
        vi.resetModules();
        fakeTracker(true);
        const again = vi.fn();
        await boot([{ id: 'wg_3', kind: 'bar' }], { bar: again }, 'checkout');
        await tick(10);
        expect(again).not.toHaveBeenCalled();
    });

    it('sin reglas de visitante no pide visitor.json', async () => {
        fakeTracker(true);
        const calls = hubFetch({ 'visitor.json': () => [200, {}] });
        const bar = vi.fn();
        await boot([{ id: 'wg_1', kind: 'bar' }], { bar });
        await tick(10);
        expect(bar).toHaveBeenCalledTimes(1);
        expect(calls).toHaveLength(0);
    });

    it('pide visitor.json una vez cuando un widget usa país, segmento o suscripción', async () => {
        fakeTracker(true);
        document.cookie = '_igr_aid=aid-12345678; Path=/';
        const calls = hubFetch({ 'visitor.json': () => [200, { known: false, returning: false, subscribed: {}, country: 'CO', segments: [] }] });
        const shown = vi.fn();
        await boot([{ id: 'wg_co', kind: 'bar', targeting: { countries: ['CO'] } }, { id: 'wg_mx', kind: 'popup', targeting: { countries: ['MX'] } }], { bar: shown, popup: shown });
        await tick(20);
        expect(calls.map((c) => c.url.pathname + c.url.search)).toEqual(['/p/pk_x/visitor.json?aid=aid-12345678']);
        expect(shown.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_co']);
    });

    it('un solo modal a la vez; data-igr-open abre un widget de clic', async () => {
        fakeTracker(true);
        const popup = vi.fn();
        await boot(
            [
                { id: 'wg_a', kind: 'popup' },
                { id: 'wg_b', kind: 'popup' },
                { id: 'wg_c', kind: 'popup', targeting: { trigger: { type: 'click' } } },
            ],
            { popup },
        );
        await tick(10);
        expect(popup).toHaveBeenCalledTimes(1);
        const btn = document.createElement('button');
        btn.setAttribute('data-igr-open', 'wg_c');
        document.body.append(btn);
        // Cerrar el primero libera el turno.
        const rt = (W['__igrW'] as { x: { mark: (w: unknown, what: string) => void } }).x;
        rt.mark({ id: 'wg_a', kind: 'popup', variant: null }, 'close');
        btn.click();
        await tick(10);
        expect(popup.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_a', 'wg_c']);
    });

    it('slots: cada uno con su paquete y su contexto; un formulario que no existe se recoge', async () => {
        fakeTracker(true);
        const reco = vi.fn();
        const form = vi.fn();
        document.body.innerHTML =
            '<div class="igr-slot" data-igr-slot="reco" data-igr-ctx=\'{"kind":"bought_together","productId":"88","limit":4}\' style="min-height:320px"></div>' +
            '<div class="igr-slot" data-igr-slot="form" data-igr-ctx=\'{"widgetId":"wg_x"}\' style="min-height:280px"></div>' +
            '<div class="igr-slot" data-igr-slot="form" data-igr-ctx=\'{"widgetId":"wg_f"}\' style="min-height:280px"></div>';
        await boot([{ id: 'wg_f', kind: 'embedded_form', slot: 'form', content: { title: 'Suscríbete' } }], { reco, form });
        await tick(10);
        expect(reco.mock.calls[0]?.[3]).toEqual({ kind: 'bought_together', productId: '88', limit: 4 });
        const slots = document.querySelectorAll<HTMLElement>('[data-igr-slot="form"]');
        expect(slots[0]?.hidden).toBe(true);
        expect(form.mock.calls[0]?.[0]).toBe(slots[1]);
        expect((form.mock.calls[0]?.[1] as { content: { title: string } }).content.title).toBe('Suscríbete');
    });

    it('ruta, dispositivo y referido de la URL', async () => {
        fakeTracker(true);
        setUrl('https://tienda.co/tienda/pinturas/?ref=ANA7K2');
        const popup = vi.fn();
        await boot(
            [
                { id: 'wg_ref', kind: 'popup', targeting: { referral: true, pages: { include: ['/tienda/*'] } } },
                { id: 'wg_home', kind: 'bar', targeting: { pages: { include: ['/'] } } },
            ],
            { popup, bar: popup },
        );
        await tick(10);
        expect(popup.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_ref']);
        expect((W['__igrW'] as { x: { ref: () => string } }).x.ref()).toBe('ANA7K2');
    });

    it('chat de la web: sin frecuencia y una sola burbuja si trae WhatsApp dentro (docs/diseno/chat-web.md §2)', async () => {
        fakeTracker(true);
        localStorage.setItem('_igr_wf', JSON.stringify({ wg_chat: { v: 9, c: Date.now(), t: Date.now() } }));
        const chat = { id: 'wg_chat', kind: 'web_chat', content: { whatsapp: true }, chat: { whatsapp_number: '573001234567' }, targeting: { trigger: { type: 'immediate' } } };
        const wa = { id: 'wg_wa', kind: 'wa_widget', wa: { number: '573001234567' } };
        const web_chat = vi.fn();
        const wa_widget = vi.fn();
        await boot([chat, wa], { web_chat, wa_widget });
        await tick(10);
        // Un cierre o muchas vistas no esconden la burbuja; el botón de WhatsApp aparte no sale.
        expect(web_chat).toHaveBeenCalledTimes(1);
        expect(wa_widget).not.toHaveBeenCalled();

        // Sin WhatsApp dentro (o sin el número del negocio) los dos conviven.
        reset();
        vi.resetModules();
        fakeTracker(true);
        const chat2 = vi.fn();
        const wa2 = vi.fn();
        await boot([{ ...chat, chat: { whatsapp_number: null } }, wa], { web_chat: chat2, wa_widget: wa2 });
        await tick(10);
        expect(chat2).toHaveBeenCalledTimes(1);
        expect(wa2).toHaveBeenCalledTimes(1);

        // El paquete del chat es igr-w-chat.js.
        const rt = await import('../widgets/runtime');
        expect(rt.CHUNKS['web_chat']).toBe('chat');
    });
});

describe('la dirección de la página que llega al hub (0.67.0, G7)', () => {
    it('sin la clave del pedido, tokens ni correos; sin consentimiento, sin la consulta', async () => {
        setUrl('https://tienda.co/checkout/order-received/5/?key=wc_order_abc&utm_source=ig&token=x1&email=ana%40correo.co#pago');
        fakeTracker(true);
        const rt = (await boot([], {})) as typeof import('../widgets/runtime');
        const x = rt.makeCtx(BASE);
        const url = new URL(x.pageUrl());
        expect(url.pathname).toBe('/checkout/order-received/5/');
        expect(url.searchParams.get('utm_source')).toBe('ig');
        expect(x.pageUrl()).not.toMatch(/key=|token=|email=|wc_order/);

        fakeTracker(false);
        expect(x.pageUrl()).toBe('https://tienda.co/checkout/order-received/5/');
    });
});

describe('disparador «al hacer clic en un elemento» (0.26.1, E5)', () => {
    const clickEv = (el: Element): MouseEvent => {
        const ev = new MouseEvent('click', { bubbles: true, cancelable: true });
        el.dispatchEvent(ev);
        return ev;
    };
    const rt = (): { mark: (w: unknown, what: string) => void } => (W['__igrW'] as { x: { mark: (w: unknown, what: string) => void } }).x;

    it('el selector guardado abre el widget; un enlace «#» no navega y un botón de la tienda sigue con lo suyo', async () => {
        fakeTracker(true);
        document.body.innerHTML = '<a class="abrir-quiz" href="#"><span>Haz el quiz</span></a><button class="abrir-quiz" id="b">Agregar</button><a class="abrir-quiz" id="l" href="/tienda/">Ver</a>';
        const quiz = vi.fn();
        await boot([{ id: 'wg_q', kind: 'quiz', targeting: { trigger: { type: 'click', value: '.abrir-quiz' } } }], { quiz });
        await tick(10);
        expect(quiz).not.toHaveBeenCalled();
        // Sin botón flotante: la tienda ya tiene dónde hacer clic.
        expect(document.querySelector('[data-igr-w=launcher]')).toBeNull();

        const ev = clickEv(document.querySelector('a.abrir-quiz span') as Element);
        await tick(10);
        expect(quiz).toHaveBeenCalledTimes(1);
        expect(ev.defaultPrevented).toBe(true);

        // Cerrado el primero, otro clic lo vuelve a abrir (el disparador de clic no mira la frecuencia).
        rt().mark({ id: 'wg_q', kind: 'quiz', variant: null }, 'close');
        const ev2 = clickEv(document.getElementById('b') as Element);
        await tick(10);
        expect(quiz).toHaveBeenCalledTimes(2);
        expect(ev2.defaultPrevented).toBe(false);

        rt().mark({ id: 'wg_q', kind: 'quiz', variant: null }, 'close');
        const ev3 = clickEv(document.getElementById('l') as Element);
        await tick(10);
        expect(quiz).toHaveBeenCalledTimes(3);
        expect(ev3.defaultPrevented).toBe(false);
    });

    it('funciona aunque la frecuencia lo esconda y un selector inválido no rompe la página', async () => {
        fakeTracker(true);
        localStorage.setItem('_igr_wf', JSON.stringify({ wg_p: { v: 1, c: Date.now() }, wg_x: { v: 1, c: Date.now() } }));
        document.body.innerHTML = '<button data-promo>Promo</button>';
        const popup = vi.fn();
        await boot(
            [
                { id: 'wg_p', kind: 'popup', targeting: { trigger: { type: 'click', value: '[data-promo]' } } },
                { id: 'wg_x', kind: 'popup', targeting: { trigger: { type: 'click', value: '[[nada' } } },
            ],
            { popup },
        );
        await tick(10);
        clickEv(document.querySelector('[data-promo]') as Element);
        await tick(10);
        expect(popup.mock.calls.map((c) => (c[1] as { id: string }).id)).toEqual(['wg_p']);
    });

    it('el quiz de fábrica (clic sin selector) muestra un botón flotante con el color del widget', async () => {
        fakeTracker(true);
        const quiz = vi.fn();
        const w = { id: 'wg_q', kind: 'quiz', content: { title: '¿Qué producto es para ti?' }, design: { accent: '#7a1f1f', accent_text: '#ffffff' }, targeting: { trigger: { type: 'click', value: null } } };
        await boot([w], { quiz });
        await tick(10);
        const host = document.querySelector('[data-igr-w=launcher]') as HTMLElement;
        const b = host.shadowRoot?.querySelector('button') as HTMLButtonElement;
        expect(b.textContent).toBe('¿Qué producto es para ti?');
        expect(b.getAttribute('aria-haspopup')).toBe('dialog');
        expect(host.shadowRoot?.querySelector('style')?.textContent).toContain('background:#7a1f1f;color:#ffffff');
        expect(quiz).not.toHaveBeenCalled();
        b.click();
        await tick(10);
        expect(quiz).toHaveBeenCalledTimes(1);

        // Con un elemento propio `data-igr-open` no hace falta el botón; tampoco si la persona ya respondió.
        const setups = [
            (): void => void (document.body.innerHTML = '<a data-igr-open="wg_q" href="#">Quiz</a>'),
            (): void => localStorage.setItem('_igr_wf', JSON.stringify({ wg_q: { v: 1, s: Date.now() } })),
        ];
        for (const setup of setups) {
            reset();
            vi.resetModules();
            fakeTracker(true);
            setup();
            await boot([w], { quiz: vi.fn() });
            await tick(10);
            expect(document.querySelector('[data-igr-w=launcher]')).toBeNull();
        }
    });
});
