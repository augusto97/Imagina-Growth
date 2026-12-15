/* Avisos del navegador en la tienda (igr-push.js, 0.57.0, plugin 0.1.20) y «Avísame en este navegador». */
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest';
import { reset, setUrl } from './helpers';
import { ctx, fakeTracker, hubFetch, renderer, tick } from './whelpers';
import type { IgrPush } from '../widgets/lib/types';

const W = window as unknown as Record<string, unknown>;
const N = navigator as unknown as Record<string, unknown>;
const AID = 'c3b0f4a2-1111-4b2b-9d3e-aaaaaaaaaaaa';
// Una llave pública P-256 sin comprimir (65 bytes) en base64url, como la manda el hub.
const RAW = Uint8Array.from({ length: 65 }, (_, i) => (i * 7 + 4) % 256);
const KEY = Buffer.from(RAW).toString('base64url');
const SUBSCRIBE = 'https://hub.test/p/pk_x/push/subscribe';
const PROMPT = { title: '¿Te avisamos?', body: 'Te mandamos un aviso si tu carrito se queda esperando o si baja el precio de lo que viste.', accept: 'Sí, avísame', dismiss: 'Ahora no' };
const PUSH = { key: KEY, ask: { cart: true, watch: true }, prompt: PROMPT, subscribe: SUBSCRIBE };
const ENDPOINT = 'https://fcm.googleapis.com/fcm/send/abc123';
const SCOPE = 'https://tienda.co/igr-push/';

interface Fake {
    N: { permission: string; requestPermission: ReturnType<typeof vi.fn> };
    sw: { register: ReturnType<typeof vi.fn>; getRegistration: ReturnType<typeof vi.fn> };
    reg: { scope: string; active: unknown; installing: unknown; waiting: unknown; pushManager: { subscribe: ReturnType<typeof vi.fn>; getSubscription: ReturnType<typeof vi.fn> } };
    sub: { endpoint: string; toJSON: () => unknown; unsubscribe: ReturnType<typeof vi.fn> };
}

/** Un navegador con service workers, Push API y Notification simulados. */
function browser(o: { answer?: string; permission?: string; registered?: boolean; existing?: boolean; regScope?: string } = {}): Fake {
    const sub = { endpoint: ENDPOINT, toJSON: () => ({ endpoint: ENDPOINT, expirationTime: null, keys: { p256dh: 'BNcRdreALRFX', auth: 'tBHItJI5svbpez7KI4CCXg' } }), unsubscribe: vi.fn(() => Promise.resolve(true)) };
    const pushManager = { subscribe: vi.fn(() => Promise.resolve(sub)), getSubscription: vi.fn(() => Promise.resolve(o.existing ? sub : null)) };
    const reg = { scope: o.regScope ?? SCOPE, active: {}, installing: null, waiting: null, pushManager };
    const sw = { register: vi.fn(() => Promise.resolve(reg)), getRegistration: vi.fn(() => Promise.resolve(o.registered ? reg : undefined)) };
    const Notif = {
        permission: o.permission ?? 'default',
        requestPermission: vi.fn(() => {
            Notif.permission = o.answer ?? 'granted';
            return Promise.resolve(Notif.permission);
        }),
    };
    Object.defineProperty(navigator, 'serviceWorker', { configurable: true, value: sw });
    W['PushManager'] = function PushManager() {};
    W['Notification'] = Notif;
    return { N: Notif, sw, reg, sub };
}

function consent(analytics = true): void {
    W['igr'] = { consent: () => ({ analytics, marketing: false }), push: () => 0 };
    if (analytics) document.cookie = '_igr_aid=' + AID + '; path=/';
}

function page(type: string, url = 'https://tienda.co/carrito/'): void {
    setUrl(url);
    W['igrPage'] = { type };
    W['igrConfig'] = { widgetsUrl: 'https://hub.test/p/pk_x/widgets.json', pushSw: 'https://tienda.co/?igr_sw=1' };
}

function routes(push: unknown = PUSH, subscribe: [number, unknown] = [201, { id: 'sps_01JF0PUSH', token: 'sps_01JF0PUSH.0123abcd' }]): ReturnType<typeof hubFetch> {
    return hubFetch({ '/widgets.json': () => [200, { widgets: [], push }], '/push/subscribe': () => subscribe });
}

const card = (): ShadowRoot | null => (document.querySelector('igr-push') as HTMLElement | null)?.shadowRoot ?? null;
const igrPush = (): IgrPush => W['igrPush'] as IgrPush;

beforeEach(() => {
    reset();
    vi.resetModules();
    vi.unstubAllGlobals();
    delete N['serviceWorker'];
    delete N['userAgent'];
    delete N['standalone'];
    delete W['PushManager'];
    delete W['Notification'];
    delete W['igrPush'];
});

afterEach(() => {
    document.querySelectorAll('igr-push').forEach((e) => e.remove());
});

describe('tarjeta del carrito y del pago', () => {
    it('pide widgets.json, muestra la tarjeta con los textos del hub y nunca pide el permiso al cargar', async () => {
        const f = browser();
        page('cart');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls[0]?.url.href).toBe('https://hub.test/p/pk_x/widgets.json?page_type=cart&path=%2Fcarrito%2F');
        expect(f.sw.getRegistration).toHaveBeenCalledWith(SCOPE);
        expect(f.N.requestPermission).not.toHaveBeenCalled();
        expect(f.sw.register).not.toHaveBeenCalled();
        const root = card() as ShadowRoot;
        const box = root.querySelector('.c') as HTMLElement;
        expect(box.getAttribute('role')).toBe('dialog');
        expect(root.querySelector('#' + box.getAttribute('aria-labelledby'))?.textContent).toBe('¿Te avisamos?');
        const body = root.querySelector('#' + box.getAttribute('aria-describedby')) as HTMLElement;
        expect(body.textContent).toBe(PROMPT.body);
        expect(body.getAttribute('role')).toBe('status');
        expect(Array.from(root.querySelectorAll('button')).map((b) => b.textContent)).toEqual(['Sí, avísame', 'Ahora no']);
    });

    it('«Sí, avísame» pide el permiso dentro del toque, registra el service worker con el scope /igr-push/ y suscribe', async () => {
        const f = browser();
        page('cart');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        const root = card() as ShadowRoot;
        (root.querySelector('button') as HTMLButtonElement).click();
        // Sin esperar nada: el permiso y el registro salen en el mismo toque.
        expect(f.N.requestPermission).toHaveBeenCalledTimes(1);
        expect(f.sw.register).toHaveBeenCalledWith('https://tienda.co/?igr_sw=1', { scope: SCOPE });
        await tick();
        const opts = f.reg.pushManager.subscribe.mock.calls[0]?.[0] as { userVisibleOnly: boolean; applicationServerKey: Uint8Array };
        expect(opts.userVisibleOnly).toBe(true);
        expect(Array.from(opts.applicationServerKey)).toEqual(Array.from(RAW));
        const post = calls.find((c) => c.url.href === SUBSCRIBE);
        expect(post?.body).toEqual({
            endpoint: ENDPOINT,
            keys: { p256dh: 'BNcRdreALRFX', auth: 'tBHItJI5svbpez7KI4CCXg' },
            source: 'cart',
            aid: AID,
            page_url: 'https://tienda.co/carrito/',
            text: '¿Te avisamos? ' + PROMPT.body,
        });
        const init = (vi.mocked(fetch).mock.calls.find((c) => String(c[0]) === SUBSCRIBE)?.[1] ?? {}) as RequestInit;
        expect(init.method).toBe('POST');
        expect(init.credentials).toBe('omit');
        expect((init.headers as Record<string, string>)['Content-Type']).toBe('text/plain;charset=UTF-8');
        expect(root.querySelector('[role=status]')?.textContent).toBe('Listo: te avisaremos en este navegador.');
        expect(root.querySelectorAll('button')).toHaveLength(0);
    });

    it('«Ahora no» la esconde 30 días: en la página siguiente ni siquiera pide widgets.json', async () => {
        browser();
        page('cart');
        consent();
        routes();
        await import('../widgets/push');
        await tick();
        (card()?.querySelectorAll('button')[1] as HTMLButtonElement).click();
        expect(card()).toBeNull();
        expect(Number(localStorage.getItem('igr_push_later'))).toBeGreaterThan(Date.now() - 5000);

        vi.resetModules();
        const again = routes();
        await import('../widgets/push');
        await tick();
        expect(again).toHaveLength(0);
        expect(card()).toBeNull();

        // Pasados los 30 días vuelve a salir.
        localStorage.setItem('igr_push_later', String(Date.now() - 31 * 86400000));
        vi.resetModules();
        routes();
        await import('../widgets/push');
        await tick();
        expect(card()).not.toBeNull();
    });

    it('si dice que no en el aviso del navegador, la tarjeta se va y no vuelve en 30 días', async () => {
        const f = browser({ answer: 'denied' });
        page('checkout', 'https://tienda.co/finalizar-compra/');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls[0]?.url.searchParams.get('page_type')).toBe('checkout');
        (card()?.querySelector('button') as HTMLButtonElement).click();
        await tick();
        expect(f.reg.pushManager.subscribe).not.toHaveBeenCalled();
        expect(calls.some((c) => c.url.href === SUBSCRIBE)).toBe(false);
        expect(card()).toBeNull();
        expect(localStorage.getItem('igr_push_later')).not.toBeNull();
    });

    it('si el hub no la acepta, lo dice y no insiste', async () => {
        browser();
        page('cart');
        consent();
        routes(PUSH, [404, { ok: false, error: { code: 'not_available' } }]);
        await import('../widgets/push');
        await tick();
        (card()?.querySelector('button') as HTMLButtonElement).click();
        await tick();
        expect(card()?.querySelector('[role=status]')?.textContent).toBe('No pudimos activar los avisos ahora.');
    });

    it('no sale si este navegador ya está suscrito; el service worker de otra app del sitio no cuenta', async () => {
        browser({ registered: true, existing: true });
        page('cart');
        consent();
        routes();
        await import('../widgets/push');
        await tick();
        expect(card()).toBeNull();

        // Una PWA con scope `/` responde a getRegistration('/igr-push/'), pero no es la de la tienda.
        vi.resetModules();
        browser({ registered: true, existing: true, regScope: 'https://tienda.co/' });
        routes();
        await import('../widgets/push');
        await tick();
        expect(card()).not.toBeNull();
    });

    it('sin consentimiento de analítica (sin aid), fuera del carrito y del pago o sin ask.cart no hace nada', async () => {
        browser();
        page('cart');
        consent(false);
        let calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(0);
        expect(card()).toBeNull();

        vi.resetModules();
        page('product', 'https://tienda.co/producto/pintura/');
        consent();
        calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(0);

        vi.resetModules();
        page('cart');
        calls = routes({ ...PUSH, ask: { cart: false, watch: true } });
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(1);
        expect(card()).toBeNull();
    });

    it('sin push en widgets.json (hub apagado o plugin viejo) no hay tarjeta ni API disponible', async () => {
        browser();
        page('cart');
        consent();
        routes(null);
        await import('../widgets/push');
        await tick();
        expect(card()).toBeNull();
        expect(igrPush().available()).toBe(false);
        await expect(igrPush().subscribe('cart', 'x')).resolves.toBeNull();
    });

    it('espera a que el service worker nuevo se active antes de suscribir', async () => {
        const f = browser();
        const worker = Object.assign(new EventTarget(), { state: 'installing' });
        f.reg.active = null;
        f.reg.installing = worker;
        page('cart');
        consent();
        routes();
        await import('../widgets/push');
        await tick();
        (card()?.querySelector('button') as HTMLButtonElement).click();
        await tick();
        expect(f.reg.pushManager.subscribe).not.toHaveBeenCalled();
        worker.state = 'activated';
        worker.dispatchEvent(new Event('statechange'));
        await tick();
        expect(f.reg.pushManager.subscribe).toHaveBeenCalledTimes(1);
        expect(card()?.querySelector('[role=status]')?.textContent).toBe('Listo: te avisaremos en este navegador.');
    });

    it('una suscripción vieja con otra llave se cambia por una nueva', async () => {
        const f = browser({ registered: true, existing: true });
        f.reg.pushManager.subscribe.mockImplementationOnce(() => Promise.reject(new DOMException('otra llave', 'InvalidStateError')));
        page('cart');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        // Con una suscripción ya hecha la tarjeta no sale: se prueba la API directamente.
        expect(card()).toBeNull();
        const res = igrPush().subscribe('prompt', 'Avisos');
        await tick();
        await expect(res).resolves.toEqual({ id: 'sps_01JF0PUSH', token: 'sps_01JF0PUSH.0123abcd' });
        expect(f.sub.unsubscribe).toHaveBeenCalledTimes(1);
        expect(f.reg.pushManager.subscribe).toHaveBeenCalledTimes(2);
        expect(calls.find((c) => c.url.href === SUBSCRIBE)?.body?.['source']).toBe('prompt');
    });
});

describe('cuándo no hace nada', () => {
    it('sin service workers, Push API o Notification', async () => {
        page('cart');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(0);
        expect(igrPush().available()).toBe(false);
    });

    it('con el permiso ya negado', async () => {
        browser({ permission: 'denied' });
        page('cart');
        consent();
        const calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(0);
    });

    it('en iPhone o iPad fuera del modo app; con la tienda en la pantalla de inicio, sí', async () => {
        browser();
        Object.defineProperty(navigator, 'userAgent', { configurable: true, value: 'Mozilla/5.0 (iPhone; CPU iPhone OS 17_4 like Mac OS X) AppleWebKit/605.1.15 Mobile/15E148' });
        page('cart');
        consent();
        let calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(0);
        expect(igrPush().available()).toBe(false);

        vi.resetModules();
        Object.defineProperty(navigator, 'standalone', { configurable: true, value: true });
        calls = routes();
        await import('../widgets/push');
        await tick();
        expect(calls).toHaveLength(1);
        expect(card()).not.toBeNull();
    });
});

describe('«Avísame en este navegador»', () => {
    async function watchForm(push: unknown = PUSH): Promise<ShadowRoot> {
        fakeTracker(true);
        const x = await ctx();
        (W['__igrWidgets'] as Record<string, unknown>)['push'] = push;
        W['igrPage'] = { type: 'product' };
        await import('../widgets/push');
        await import('../widgets/commerce');
        const s = document.createElement('div');
        s.setAttribute('data-igr-slot', 'bis');
        document.body.append(s);
        renderer('bis')(s, null, x, { productId: '88', kind: 'back_in_stock' });
        const root = s.shadowRoot as ShadowRoot;
        (root.querySelector('button') as HTMLButtonElement).click();
        return root;
    }
    const pushButton = (root: ShadowRoot): HTMLButtonElement | undefined => Array.from(root.querySelectorAll('button')).find((b) => b.textContent === 'Avísame en este navegador');

    beforeEach(() => setUrl('https://tienda.co/producto/pintura/'));

    it('suscribe en el toque y manda la vigilancia con el push_token, sin correo ni WhatsApp', async () => {
        const f = browser();
        const calls = hubFetch({
            '/push/subscribe': () => [201, { id: 'sps_01JF0PUSH', token: 'sps_01JF0PUSH.0123abcd' }],
            '/watch': () => [200, { ok: true, message: 'Listo. Te avisaremos cuando vuelva.' }],
        });
        const root = await watchForm();
        const btn = pushButton(root) as HTMLButtonElement;
        expect(btn.getAttribute('type')).toBe('button');
        expect(btn.closest('form')).not.toBeNull();
        btn.click();
        expect(f.N.requestPermission).toHaveBeenCalledTimes(1);
        expect(btn.disabled).toBe(true);
        await tick();
        expect(calls.find((c) => c.url.pathname.endsWith('/push/subscribe'))?.body).toMatchObject({ source: 'watch', text: 'Avísame cuando vuelva: Avísame en este navegador' });
        expect(calls.find((c) => c.url.pathname.endsWith('/watch'))?.body).toEqual({ anonymous_id: null, product_id: '88', kind: 'back_in_stock', consents: {}, push_token: 'sps_01JF0PUSH.0123abcd' });
        expect(root.querySelector('[role=status]')?.textContent).toBe('Listo. Te avisaremos cuando vuelva.');
    });

    it('si no se pudo, lo dice y deja el correo o el WhatsApp', async () => {
        browser({ answer: 'denied' });
        const calls = hubFetch({ '/watch': () => [200, { ok: true }] });
        const root = await watchForm();
        const btn = pushButton(root) as HTMLButtonElement;
        btn.click();
        await tick();
        expect(calls).toHaveLength(0);
        expect(btn.disabled).toBe(false);
        expect(root.querySelector('[role=alert]')?.textContent).toBe('No pudimos activar los avisos en este navegador. Déjanos tu correo o WhatsApp.');
        expect(root.querySelector('input[type=text]')).not.toBeNull();
    });

    it('sin ask.watch, sin push del hub o sin igr-push.js, el formulario queda como antes', async () => {
        browser();
        hubFetch({});
        expect(pushButton(await watchForm({ ...PUSH, ask: { cart: true, watch: false } }))).toBeUndefined();
        document.body.innerHTML = '';
        vi.resetModules();
        expect(pushButton(await watchForm(null))).toBeUndefined();

        // Sin el paquete de push (plugin anterior o `ps` apagado).
        document.body.innerHTML = '';
        vi.resetModules();
        fakeTracker(true);
        const x = await ctx();
        await import('../widgets/commerce');
        const s = document.createElement('div');
        document.body.append(s);
        delete W['igrPush'];
        renderer('bis')(s, null, x, { productId: '88', kind: 'price_drop' });
        expect(pushButton(s.shadowRoot as ShadowRoot)).toBeUndefined();
    });
});
